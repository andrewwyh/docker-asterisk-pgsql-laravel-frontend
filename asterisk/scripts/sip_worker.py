"""Apply a trusted, typed Realtime export to the local PBX."""
from concurrent.futures import ThreadPoolExecutor
import ipaddress
import hmac
import json
import os
from pathlib import Path
import re
import socket
import ssl
import subprocess
import sys
import time

import sip_store as store

BASE = Path('/var/lib/asterisk/sip-managed')
CONTEXTS = BASE / 'inbound.conf'


def cli(command):
    return subprocess.run(['asterisk', '-rx', command], timeout=6, check=True,
                          capture_output=True, text=True).stdout


def registrations():
    output = cli('pjsip show registrations')
    states = dict(re.findall(r'^\s*(sipgw-\d+)/\S+\s+\S+\s+(Registered|Unregistered|Rejected|Stopped)\b', output, re.M))
    aors = cli('pjsip show aors')
    for name in re.findall(r'^\s*Aor:\s+(peer-[a-z0-9-]+)\s+', aors, re.M):
        states[name] = 'Registered' if re.search(r'Contact:\s+' + re.escape(name) + '/', aors) else 'Unregistered'
    return states


def report(result):
    with store.connect() as db:
        state = store.state(db)
        revision = (state['recovery'] or state)['revision']
    try:
        states = registrations()
    except (OSError, subprocess.SubprocessError):
        states = {}
    return dict(revision=revision, result=result, states=states, checked=int(time.time()))


def contexts(db):
    # Only the names of inbound contexts are static. Their steps live in PostgreSQL.
    BASE.mkdir(mode=0o700, exist_ok=True)
    names = sorted({r['context'] for r in db.execute(
        "SELECT context FROM ps_endpoints WHERE context ~ '^sip_in_[0-9]+$'")})
    content = ''.join(f'[{c}]\nswitch => Realtime/{c}@extensions\n\n' for c in names)
    if CONTEXTS.exists() and CONTEXTS.read_text() == content:
        return False
    tmp = BASE / 'inbound.tmp'
    tmp.write_text(content)
    tmp.replace(CONTEXTS)
    return True


def lock(db):
    if not db.execute('SELECT pg_try_advisory_lock(171117, 2) AS acquired').fetchone()['acquired']:
        raise RuntimeError('concurrent deployment')


def prepare():
    os.umask(0o077)
    BASE.mkdir(exist_ok=True)
    with store.connect() as db:
        lock(db)
        if store.state(db)['recovery']:
            store.exchange(db)
        contexts(db)


def verify(db, changes):
    added, removed, refresh = changes
    if contexts(db):
        if 'reloaded' not in cli('dialplan reload').lower():
            raise RuntimeError('context')
    if not (added or removed or refresh):
        return
    if added or removed:
        # This observer loads new registrations and purges deleted states.
        response = cli('module reload res_pjsip_outbound_registration.so')
        if 'reloaded successfully' not in response.lower():
            raise RuntimeError('registration observer')
    for name in sorted(refresh):
        response = cli('pjsip send register ' + name)
        if re.search('unable|failed|no such', response, re.I):
            raise RuntimeError('credential refresh')
    time.sleep(2)
    deadline = time.monotonic() + 30
    while True:
        states = registrations()
        if removed.isdisjoint(states) and all(states.get(i) == 'Registered' for i in added | refresh):
            return
        if time.monotonic() >= deadline:
            raise RuntimeError('registration')
        time.sleep(1)


def deploy(bundle, check=False):
    with store.connect() as db:
        lock(db)
        if not check and bundle['revision'] <= store.state(db)['revision']:
            return 'stale'
        try:
            changes = store.exchange(db, bundle, check=check)
        except (ValueError, store.psycopg.IntegrityError, store.psycopg.DataError):
            return 'conflict'
        if check:
            return 'validated'
        try:
            verify(db, changes)
            db.execute('UPDATE sip_deployment SET recovery=NULL WHERE singleton')
            return 'applied'
        except Exception:
            try:
                verify(db, store.exchange(db))
            except Exception:
                return 'rollback_failed'
            return 'rolled_back'


def accept(connection, status, token):
    with connection.makefile('rb') as stream:
        if not hmac.compare_digest(stream.readline(258), token + b'\n'):
            return None
        raw = stream.readline(1048577)
    if len(raw) > 1048576 or not raw.endswith(b'\n'):
        raise ValueError('frame')
    bundle = json.loads(raw)
    if bundle == {'action': 'status'}:
        connection.sendall(json.dumps(status).encode() + b'\n')
        return None
    if status['result'] in ('applying', 'offline'):
        connection.sendall(b'busy\n')
        return None
    if type(bundle['revision']) is not int:
        raise ValueError('manifest')
    store.index(bundle['rows'])
    connection.sendall(b'accepted\n')
    return bundle


def refresh(bundle, result):
    if bundle:
        try:
            result = deploy(bundle)
        except Exception as error:
            print('SIP deployment:', type(error).__name__, file=sys.stderr, flush=True)
            result = 'error'
    return report(result)


def serve(server, context, token):
    # Only the listener updates the snapshot. Slow PBX checks run off-thread.
    status = {'result': 'offline'}
    server.settimeout(0.5)
    with ThreadPoolExecutor(max_workers=1) as executor:
        pending = executor.submit(refresh, None, 'ready')
        while True:
            if pending and pending.done():
                try:
                    status = pending.result()
                except Exception as error:
                    print('SIP report:', type(error).__name__, file=sys.stderr, flush=True)
                    status = {'result': 'offline'}
                pending = None
                next_check = time.monotonic() + 10
            if pending is None and time.monotonic() >= next_check:
                pending = executor.submit(refresh, None, status['result'] if status['result'] != 'offline' else 'ready')
            try:
                client, _ = server.accept()
            except socket.timeout:
                continue
            try:
                with client:
                    client.settimeout(4)
                    with context.wrap_socket(client, server_side=True) as connection:
                        bundle = accept(connection, status, token)
            except (OSError, ValueError, TypeError, KeyError, RecursionError):
                continue
            if bundle:
                status = dict(status, result='applying', checked=int(time.time()))
                pending = executor.submit(refresh, bundle, None)


def main():
    os.umask(0o077)
    address = ipaddress.IPv4Address(os.environ['PBX_PRIVATE_BIND_ADDRESS'])
    port = int(os.getenv('SIP_APPLY_PORT', '5000'))
    if address.is_unspecified or not 1 <= port <= 65535:
        raise ValueError('Invalid SIP worker address or port')
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain('/run/sip-tls/cert.pem', '/run/sip-tls/key.pem')
    token = os.environ['SIP_APPLY_TOKEN'].encode()
    if not re.fullmatch(rb'[!-~]{32,256}', token):
        raise ValueError('Invalid SIP_APPLY_TOKEN')
    with socket.create_server((str(address), port)) as server:
        serve(server, context, token)


if __name__ == '__main__':
    if len(sys.argv) == 1:
        main()
    else:
        try:
            result = deploy(json.load(sys.stdin), check=sys.argv[1] == 'check')
            print(result)
            sys.exit(0 if result in ('validated','applied') else 1)
        except Exception as error:
            sys.exit('Deployment failed: '+type(error).__name__)
