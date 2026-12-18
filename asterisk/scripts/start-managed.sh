#!/bin/sh
set -eu
if [ "${SIP_APPLY_ENABLED:-false}" = true ]; then
    python3 -c 'import sys; sys.path.insert(0,"/opt"); import sip_worker; sip_worker.prepare()'
    python3 /opt/sip_worker.py &
fi
exec /bin/sh /usr/local/bin/asterisk-entrypoint.sh "$@"
