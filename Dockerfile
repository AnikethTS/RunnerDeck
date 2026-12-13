# gh is cross-compiled on the build machine, so an arm64 image does not run Go
# under emulation.
FROM --platform=$BUILDPLATFORM golang:1.27.5-alpine@sha256:116c17d8c68fa18fe4d06e6701246279c4640780f2b45d91282fa33b3bc8e3b1 AS gh
ARG TARGETOS
ARG TARGETARCH
RUN apk add --no-cache git curl ca-certificates
COPY tools/ci/build-gh.sh /tmp/build-gh.sh
RUN GOOS="${TARGETOS}" GOARCH="${TARGETARCH}" sh /tmp/build-gh.sh /out/gh

# Debian, not Alpine. GitHub's runner is a glibc .NET program: config.sh
# fails on Alpine looking for ld-linux-x86-64.so.2 and libicu.
FROM php:8.6.0-cli-bookworm@sha256:2f60422782f43c2c09507de56c8e9085aebcde8c8316b32332520383802115c4

RUN apt-get update \
    && apt-get install -y --no-install-recommends --only-upgrade \
        linux-libc-dev=6.1.194-1 \
        bsdutils=1:2.38.1-5+deb12u4 \
        libblkid1=2.38.1-5+deb12u4 \
        libmount1=2.38.1-5+deb12u4 \
        libsmartcols1=2.38.1-5+deb12u4 \
        libuuid1=2.38.1-5+deb12u4 \
        mount=2.38.1-5+deb12u4 \
        util-linux=2.38.1-5+deb12u4 \
        util-linux-extra=2.38.1-5+deb12u4 \
        libpam0g libpam-modules libpam-modules-bin libpam-runtime \
        libzstd1 \
    && apt-get install -y --no-install-recommends \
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
