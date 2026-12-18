"""Apply a trusted, typed Realtime export to the local PBX."""
import json
import os
from pathlib import Path
import re
import socket
import struct
import subprocess
import sys
import time

import sip_store as store

BASE = Path('/var/lib/asterisk/sip-managed')
CONTROL = Path('/run/sip-control')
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
    data = dict(revision=revision, result=result, states=states, checked=int(time.time()))
    tmp = CONTROL / 'report.tmp'
    tmp.write_text(json.dumps(data))
    tmp.chmod(0o644)
    tmp.replace(CONTROL / 'report.json')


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


def accept(connection):
    uid = struct.unpack('3i', connection.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))[1]
    if uid != 33:
        return None
    connection.settimeout(4)
    raw = connection.makefile('rb').readline(1048577)
    if len(raw) > 1048576:
        raise ValueError('size')
    bundle = json.loads(raw)
    if not isinstance(bundle['revision'], int):
        raise ValueError('manifest')
    store.index(bundle['rows'])
    report('applying')
    connection.sendall(b'accepted\n')
    return bundle


def main():
    os.umask(0o077)
    path = CONTROL / 'apply.sock'
    path.unlink(missing_ok=True)
    result = 'ready'
    with socket.socket(socket.AF_UNIX) as server:
        server.bind(str(path))
        path.chmod(0o666)  # Only www-data is authorized via SO_PEERCRED.
        server.listen(2)
        server.settimeout(10)
        while True:
            try:
                report(result)
                try:
                    connection, _ = server.accept()
                except socket.timeout:
                    continue
                with connection:
                    bundle = accept(connection)
                if bundle:
                    result = deploy(bundle)
            except Exception as error:
                print('SIP worker:', type(error).__name__, file=sys.stderr, flush=True)
                result = 'error'
                time.sleep(1)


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
