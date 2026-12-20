#!/bin/sh
# Generate a dedicated worker certificate and a shared secret for both .env files.
set -eu
umask 077
out=${1:?Specify a new output directory}
mkdir "$out"
cd "$out"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes \
    -keyout key.pem -out cert.pem -days 825 -subj '/CN=sip-worker' \
    -addext 'subjectAltName=DNS:sip-worker' -addext 'extendedKeyUsage=serverAuth'
openssl rand -hex 32 > token
chmod 644 cert.pem
chown 999:999 key.pem
chmod 711 .
