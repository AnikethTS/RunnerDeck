# gh is cross-compiled on the build machine, so an arm64 image does not run Go
# under emulation.
FROM --platform=$BUILDPLATFORM golang:1.27.5-alpine@sha256:8a75a689dd0c842764e6df05ff6d8a06fd2c2824f3668352f747bef28e6b39fa AS gh
ARG TARGETOS
ARG TARGETARCH
RUN apk add --no-cache git curl ca-certificates
COPY tools/ci/build-gh.sh /tmp/build-gh.sh
RUN GOOS="${TARGETOS}" GOARCH="${TARGETARCH}" sh /tmp/build-gh.sh /out/gh

# Debian, not Alpine. GitHub's runner is a glibc .NET program: config.sh
# fails on Alpine looking for ld-linux-x86-64.so.2 and libicu.
FROM php:8.6.1-cli-bookworm@sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8

# Security updates are taken from Debian as they are published. APT_REFRESH
# changes on every CI and release build, so this layer is not reused from
# the image cache after Debian has shipped a newer package.
ARG APT_REFRESH=0
RUN printf 'apt refresh %s\n' "${APT_REFRESH}" \
    && apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get upgrade -y --no-install-recommends \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        bash ca-certificates curl tar git \
        libicu72 libkrb5-3 libssl3 zlib1g libsqlite3-0 \
        libsqlite3-dev \
        $PHPIZE_DEPS \
    && docker-php-ext-install pcntl posix pdo_sqlite \
    && apt-get purge -y --auto-remove libsqlite3-dev $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/*

COPY --from=gh /out/gh /usr/local/bin/gh

WORKDIR /app
COPY . .

ENV RUNNERDECK_POOL_DIR=/data/runners
ENV RUNNERDECK_SETTINGS_FILE=/data/storage/settings.json
ENV RUNNERDECK_HISTORY_FILE=/data/storage/db/history.sqlite
RUN groupadd --system --gid 1000 runnerdeck \
    && useradd --system --uid 1000 --gid runnerdeck --create-home \
        --home-dir /home/runnerdeck --shell /usr/sbin/nologin runnerdeck \
    && mkdir -p /data/runners /data/storage/db /home/runnerdeck/.config \
    && chown -R runnerdeck:runnerdeck /data /home/runnerdeck \
    && chmod 0755 /app/docker/entrypoint.sh

ENV HOME=/home/runnerdeck
ENV RUNNERDECK_BIND_HOST=0.0.0.0
USER runnerdeck

EXPOSE 8090
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["./run.sh"]
