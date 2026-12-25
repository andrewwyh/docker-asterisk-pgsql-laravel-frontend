#!/bin/sh
set -eu

port=${PJSIP_PORT:-5061}
public=${PBX_PUBLIC_ADDRESS:-}
start=${RTP_START:-10000}
end=${RTP_END:-12000}

validate_port() {
    case "$2" in
        ''|*[!0-9]*|??????*|0*) echo "Invalid $1" >&2; exit 1 ;;
    esac
    if [ "$2" -gt 65535 ]; then
        echo "Invalid $1" >&2
        exit 1
    fi
}

validate_port PJSIP_PORT "$port"
validate_port RTP_START "$start"
validate_port RTP_END "$end"
if [ "$start" -lt 1024 ] || [ "$start" -ge "$end" ]; then
    echo "Expected 1024 <= RTP_START < RTP_END <= 65535" >&2
    exit 1
fi
case "$public" in
    *[!a-zA-Z0-9.:-]*) echo "Invalid PBX_PUBLIC_ADDRESS" >&2; exit 1 ;;
esac

mkdir -p /var/log/asterisk/cdr-csv

{
    printf '[transport-udp]\ntype=transport\nprotocol=udp\nbind=0.0.0.0:%s\n' "$port"
    if [ -n "$public" ]; then
        printf 'external_media_address=%s\nexternal_signaling_address=%s\n' "$public" "$public"
    fi
} > /var/run/asterisk/pjsip-transport.conf

printf '[general]\nrtpstart=%s\nrtpend=%s\n' "$start" "$end" > /var/run/asterisk/rtp-ports.conf

exec "$@"
