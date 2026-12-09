FROM debian:bookworm-slim

RUN apt-get update && apt-get install -y --no-install-recommends bash ca-certificates gosu && rm -rf /var/lib/apt/lists/*
RUN useradd -r -s /bin/bash -u 1000 openemr && mkdir -p /app /app/openemr-extracted

WORKDIR /forge
COPY scripts /forge/scripts
COPY src /forge/src
COPY bin /forge/bin
COPY config /forge/config
COPY freebsd/router.php /forge/freebsd/router.php
COPY linux_amd64/docker-entrypoint.sh /forge/linux_amd64/docker-entrypoint.sh
COPY linux_amd64/docker-entrypoint-wrapper.sh /forge/linux_amd64/docker-entrypoint-wrapper.sh
COPY linux_amd64/openemr-*-linux-amd64 /usr/local/bin/openemr
COPY linux_amd64/php-cli-*-linux-amd64 /usr/local/bin/php
COPY linux_amd64/php-fpm-*-linux-amd64 /usr/local/bin/php-fpm
COPY linux_amd64/openemr-*.phar /usr/local/share/openemr.phar

RUN chmod +x /forge/bin/forge.php /forge/linux_amd64/docker-entrypoint*.sh /usr/local/bin/openemr /usr/local/bin/php /usr/local/bin/php-fpm && chown -R openemr:openemr /app

EXPOSE 8080
ENTRYPOINT ["/forge/linux_amd64/docker-entrypoint-wrapper.sh"]
