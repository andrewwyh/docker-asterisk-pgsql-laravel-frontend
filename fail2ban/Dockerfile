FROM debian:trixie

RUN apt-get update \
    && apt-get install -y --no-install-recommends fail2ban nftables \
    && rm -rf /usr/lib/python3/dist-packages/fail2ban/tests \
    && rm -rf /var/lib/apt/lists/*

ENTRYPOINT ["fail2ban-server", "-f", "--logtarget=STDOUT"]
