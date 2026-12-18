"""Transactional, ownership-checked writes to Asterisk Realtime."""
import configparser
import re
import psycopg
from psycopg import sql
from psycopg.rows import dict_row
from psycopg.types.json import Jsonb

TABLES = {
    'ps_auths': 'id auth_type username password',
    'ps_aors': 'id contact max_contacts remove_existing',
    'ps_endpoints': ('id context transport aors disallow allow direct_media rtp_symmetric force_rport '
                     'rewrite_contact identify_by auth outbound_auth from_user from_domain send_pai'),
    'ps_registrations': ('id endpoint line transport outbound_auth server_uri client_uri contact_user '
                         'retry_interval max_retries max_random_initial_delay'),
    'extensions': 'context exten priority app appdata',
}
TRUNK = r'(?:sipgw-[0-9]+|peer-[a-z0-9-]+)'
INBOUND = r'sip_in_[0-9]+'
LOCAL = r'[a-z][a-z0-9-]{0,31}'
APPS = {
    'Set': r'CALLERID\(num\)=\+?[0-9]+',
    'ExecIf': r'\$\["\$\{CHANNEL\(endpoint\)\}" = "[0-9]+_[a-z0-9-]+"\]\?Set\(CALLERID\(num\)=\+?[0-9]+\)',
    'NoOp': 'SIP outbound',
    'Hangup': '',
    'Dial': r'PJSIP/\+?\d*\$\{EXTEN:\d+\}@(' + TRUNK + r'),30,i',
    'Goto': '(' + LOCAL + r'),([0-9]+),1',
}


def connect():
    cfg = configparser.ConfigParser(interpolation=None, strict=False)
    cfg.read('/etc/asterisk/res_pgsql.conf')
    options = cfg['general']
    return psycopg.connect(host=options['hostname'], port=options.get('port', '5432'),
                           dbname=options['dbname'], user=options['user'], password=options['password'],
                           row_factory=dict_row, autocommit=True, connect_timeout=4)


def key(table, row):
    return (table, row['context'], row['exten'], row['priority']) if table == 'extensions' else (table, row['id'])


def index(rows):
    if set(rows) != set(TABLES):
        raise ValueError('tables')
    result = {}
    for table, columns in TABLES.items():
        for row in rows[table]:
            identity = key(table, row)
            if identity in result or set(row).difference(columns.split()):
                raise ValueError('unexpected or duplicate field')
            if table != 'extensions' and not re.fullmatch(TRUNK + ('-auth' if table == 'ps_auths' else ''), row['id']):
                raise ValueError('id')
            result[identity] = row
    return result


def validate(db, rows, kept):
    incoming = set()
    targets = set()
    outgoing = set()
    for (table, *_), row in rows.items():
        if table == 'ps_endpoints':
            if not re.fullmatch(INBOUND, row['context']) or row['aors'] != row['id']:
                raise ValueError('context')
            incoming.add(row['context'])
            if any(('ps_endpoints', r['id']) not in kept for r in
                   db.execute('SELECT id FROM ps_endpoints WHERE context=%s', (row['context'],))):
                raise ValueError('reserved context')
    for (table, *_), row in rows.items():
        if table != 'extensions':
            continue
        ctx, ext, app = row['context'], row['exten'], row['app']
        match = re.fullmatch(APPS[app], row['appdata'])
        if not match:
            raise ValueError('application')
        if ctx in incoming:
            if app == 'Goto':
                targets.add(match.groups())
            elif app != 'Hangup':
                raise ValueError('incoming application')
        else:
            if not re.fullmatch(LOCAL, ctx) or not re.fullmatch(r'_?[0-9][0-9X]*', ext) or app == 'Goto':
                raise ValueError('outgoing route')
            if app == 'Dial' and ('ps_endpoints', match[1]) not in rows:
                raise ValueError('trunk')
            outgoing.add((ctx, ext))
    for ctx in incoming:
        if any(('extensions', ctx, r['exten'], r['priority']) not in kept for r in
               db.execute('SELECT exten, priority FROM extensions WHERE context=%s', (ctx,))):
            raise ValueError('reserved extensions')
    for ctx, ext in targets:
        if ('extensions',ctx,ext,1) in kept or not db.execute(
                'SELECT 1 FROM extensions WHERE context=%s AND exten=%s AND priority=1', (ctx, ext)).fetchone():
            raise ValueError('missing local destination')
    for ctx, ext in outgoing:
        pattern = ext.lstrip('_').replace('X', '[0-9]')
        local = db.execute('SELECT exten, priority FROM extensions WHERE context=%s', (ctx,))
        if any(('extensions', ctx, r['exten'], r['priority']) not in kept and
               (r['exten'].startswith('_') or re.fullmatch(pattern, r['exten'])) for r in local):
            raise ValueError('local route conflict')


def state(db):
    return db.execute('SELECT * FROM sip_deployment WHERE singleton').fetchone()


def changes(old, new):
    touched = {k for k in old.keys() | new.keys() if old.get(k) != new.get(k)}
    removed = {k[1] for k in touched if k[0] == 'ps_registrations' and k not in new}
    changed = {k[1] for k in touched if k[0] == 'ps_registrations' and k in new}
    refresh = {k[1] for k, r in new.items() if k[0] == 'ps_registrations'
               and k not in touched and ('ps_auths', r['outbound_auth']) in touched}
    return changed, removed, refresh


def exchange(db, bundle=None, *, check=False):
    """Swap only managed rows. The caller holds the deployment advisory lock."""
    with db.transaction():
        db.execute("SET LOCAL lock_timeout='4s'")
        db.execute('SELECT pg_advisory_xact_lock(171117, 1)')
        db.execute('LOCK TABLE ps_endpoints, ps_auths, ps_aors, ps_registrations, extensions, sip_deployment IN SHARE ROW EXCLUSIVE MODE')
        current = state(db)
        restoring = bundle is None
        if restoring:
            bundle = current['recovery']
        elif current['recovery'] or (not check and bundle['revision'] <= current['revision']):
            raise ValueError('stale')
        new = index(bundle['rows'])
        old = {}
        backup = {table: [] for table in TABLES}
        for item in current['ownership']:
            identity = tuple(item['key'])
            table = identity[0]
            if table not in TABLES:
                raise ValueError('ownership')
            criteria = 'context=%s AND exten=%s AND priority=%s' if table == 'extensions' else 'id=%s'
            row = db.execute(f'SELECT * FROM {table} WHERE {criteria} AND xmin::text=%s',
                             (*identity[1:], item['version'])).fetchone()
            if not row:
                raise ValueError('external change')
            old[identity] = {field: row[field] for field in item['fields']}
            backup[table].append(old[identity])
            # Hold unchanged rows in place. Validation below excludes them via
            # temporary identity lists rather than modifying their versions.
        changed = changes(old, new)
        for identity, row in old.items():
            if new.get(identity) == row:
                continue
            table = identity[0]
            criteria = 'context=%s AND exten=%s AND priority=%s' if table == 'extensions' else 'id=%s'
            db.execute(f'DELETE FROM {table} WHERE {criteria}', identity[1:])
        kept = [item for item in current['ownership'] if old[tuple(item['key'])] == new.get(tuple(item['key']))]
        validate(db, new, {tuple(item['key']) for item in kept})
        for identity, row in new.items():
            if old.get(identity) == row:
                continue
            query = sql.SQL('INSERT INTO {} ({}) VALUES ({}) RETURNING xmin::text AS version').format(
                sql.Identifier(identity[0]), sql.SQL(',').join(map(sql.Identifier, row)),
                sql.SQL(',').join(sql.Placeholder() for _ in row))
            version = db.execute(query, tuple(row.values())).fetchone()['version']
            kept.append(dict(key=identity, fields=list(row), version=version))
        recovery = None if restoring else Jsonb(dict(revision=current['revision'], rows=backup))
        db.execute('UPDATE sip_deployment SET revision=%s, ownership=%s, recovery=%s WHERE singleton',
                   (bundle['revision'], Jsonb(kept), recovery))
        if check:
            raise psycopg.Rollback()
    return changed
