#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
usage() {
    echo "Usage: $0 build|scan|push|deploy|check TAG [all|pbx|admin]" >&2
    exit 2
}
[ "$#" -ge 2 ] && [ "$#" -le 3 ] || usage
export IMAGE_TAG="${2:?Missing image tag}"
scope=${3:-all}
case "$scope" in all|pbx|admin) ;; *) usage ;; esac
pbx() {
    if [ "${PBX_REMOTE:-false}" = true ]; then
        set -- -f docker-compose.remote.yml "$@"
    fi
    docker compose -f docker-compose.yml -f docker-compose.hub.yml "$@"
}
admin() {
    (cd laravel-admin && docker compose -f compose.yml -f compose.hub.yml "$@")
}
both() {
    if [ "$scope" != admin ]; then pbx "$@"; fi
    if [ "$scope" != pbx ]; then admin "$@"; fi
}
scan() {
    for service do
        image=$("$project" config --format json | python3 -c 'import json,sys; print(json.load(sys.stdin)["services"][sys.argv[1]]["image"])' "$service")
        python3 scripts/scan-image.py "${image:?Missing release image}"
    done
}
case "$1" in
    scan|push)
        if [ "$scope" != admin ]; then project=pbx scan asterisk fail2ban; fi
        if [ "$scope" != pbx ]; then project=admin scan app web; fi
        if [ "$1" = scan ]; then exit 0; fi
        ;;
esac
case "$1" in
    check) both config --images ;;
    build|push)
        if [ "$scope" != admin ]; then pbx "$1" asterisk fail2ban; fi
        if [ "$scope" != pbx ]; then admin "$1" app web; fi
        ;;
    deploy)
        both pull
        both up -d --no-build --pull never
        ;;
    *) usage ;;
esac
