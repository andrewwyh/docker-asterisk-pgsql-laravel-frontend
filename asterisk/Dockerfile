
FROM debian:trixie AS builder

ARG DEBIAN_FRONTEND=noninteractive
ARG ASTERISK_VERSION=22.11.0

ENV ASTERISK_VERSION=${ASTERISK_VERSION}

# Build dependencies
RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential \
    ca-certificates \
    wget \
    curl \
    pkg-config \
    libedit-dev \
    libjansson-dev \
    libsqlite3-dev \
    uuid-dev \
    libxml2-dev \
    libncurses-dev \
    libssl-dev \
    libcurl4-openssl-dev \
    libnewt-dev \
    libspandsp-dev \
    libspeexdsp-dev \
    libogg-dev \
    libvorbis-dev \
    libopus-dev \
    libpq-dev \
    libsrtp2-dev \
    liburiparser-dev \
    python3 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /usr/src

# Prefer a host-provided release without storing the tarball in an image layer.
RUN --mount=type=bind,source=downloads,target=/downloads \
    set -eu; \
    archive="asterisk-${ASTERISK_VERSION}.tar.gz"; \
    if [ -f "/downloads/$archive" ]; then \
        tar xzf "/downloads/$archive"; \
    else \
        wget -O "$archive" "https://downloads.asterisk.org/pub/telephony/asterisk/releases/$archive"; \
        tar xzf "$archive"; \
        rm "$archive"; \
    fi; \
    test -x "asterisk-${ASTERISK_VERSION}/configure"

WORKDIR /usr/src/asterisk-${ASTERISK_VERSION}

# Configure Asterisk
RUN ./configure \
    --with-pjproject-bundled \
    --with-jansson-bundled \
    --with-postgres

# Generate default menuselect options
RUN make menuselect.makeopts

# Select required modules
RUN menuselect/menuselect \
    --enable chan_pjsip \
    --enable res_pjsip \
    --enable res_pjsip_authenticator_digest \
    --enable res_pjsip_endpoint_identifier_ip \
    --enable res_pjsip_registrar \
    --enable res_pjsip_session \
    --enable res_config_pgsql \
    --enable cdr_csv \
    --enable pbx_config \
    --enable pbx_realtime \
    menuselect.makeopts

# Compile and install
RUN make -j$(nproc) \
    && make install \
    && ldconfig

# Only ship installed artifacts, leaving build tools and test keys in the builder.
FROM debian:trixie
ARG ASTERISK_VERSION=22.11.0
ENV ASTERISK_VERSION=${ASTERISK_VERSION}

RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates libcurl4t64 libedit2 libogg0 libpq5 libspandsp2t64 \
    libsqlite3-0 libsrtp2-1 libssl3t64 liburiparser1 libuuid1 \
    libvorbisenc2 libvorbisfile3 libxml2 python3-psycopg \
    && rm -rf /var/lib/apt/lists/*

COPY --from=builder /usr/sbin/asterisk /usr/sbin/asterisk
COPY --from=builder /usr/lib/libasterisk*.so* /usr/lib/
COPY --from=builder /usr/lib/asterisk/ /usr/lib/asterisk/
COPY --from=builder /var/lib/asterisk/ /var/lib/asterisk/
RUN ldconfig && asterisk -V

# Create Asterisk user
RUN groupadd --system asterisk \
    && useradd --system \
       --gid asterisk \
       --home-dir /var/lib/asterisk \
       --shell /usr/sbin/nologin \
       asterisk

# Create runtime directories and set permissions
RUN mkdir -p \
    /var/lib/asterisk \
    /var/log/asterisk \
    /var/spool/asterisk \
    /var/run/asterisk \
    /etc/asterisk \
    && chown -R asterisk:asterisk \
       /var/lib/asterisk \
       /var/log/asterisk \
       /var/spool/asterisk \
       /var/run/asterisk \
       /etc/asterisk

WORKDIR /var/lib/asterisk

USER asterisk:asterisk

STOPSIGNAL SIGTERM

COPY scripts/start-managed.sh scripts/sip_worker.py scripts/sip_store.py /opt/
COPY scripts/monthly-log-rotate.sh /usr/local/bin/monthly-log-rotate.sh
COPY scripts/entrypoint.sh /usr/local/bin/asterisk-entrypoint.sh
ENTRYPOINT ["/bin/sh", "/usr/local/bin/asterisk-entrypoint.sh"]
CMD ["asterisk", "-f", "-U", "asterisk", "-G", "asterisk", "-vvv"]

