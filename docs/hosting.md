# Hosting (TLS reverse proxy)

> **Warnings when this is not localhost.** The dashboard, Settings, and
> login page show banners if the Host is a real hostname or the request
> is HTTPS: missing TLS, TOTP as the only gate, `php -S` instead of
> php-fpm, and `RUNNERDECK_TRUST_PROXY` from a non-loopback client.
> Loopback HTTP (`127.0.0.1` / `localhost`) stays quiet. Settings also
> has a **This host** card with those facts even on localhost.
> `php app/bin/doctor.php` warns on a non-loopback bind, and on a loopback
> bind that has neither an allowlist nor mTLS.

RunnerDeck is still a **single-user operator UI** for runners on **this
machine**. “Cloud hosting” here means: a VPS or home server where Caddy,
nginx, Traefik, or Apache APISIX terminates TLS and PHP serves `public/`
on loopback.
It is not multi-tenant SaaS, not a load-balanced farm, and it is not a
substitute for `gh` + runner binaries on that same host.

## Required together

1. **TOTP login** — Settings → Login, or `php app/bin/setup-totp.php`.
2. **TLS on the public hostname** — the proxy holds the certificate.
   RunnerDeck itself stays plain HTTP.
3. **Do not publish PHP on the internet.** Keep php-fpm on
   `127.0.0.1:9000` or `./run.sh` on `127.0.0.1:8090`. Docker’s compose
   file similarly maps `127.0.0.1:8090:8090` unless you change it.
4. **Do not leave TOTP as the only gate on 443.** PHP now 403s a public
   Host unless Settings/env has an IP allowlist match or verified mTLS.
   Prefer no public 443 (Tailscale, WireGuard, SSH tunnel). Proxy
   allowlist/mTLS examples remain defense in depth — see
   [Beyond TOTP](#beyond-totp-on-443).

Skipping login or TLS while the UI is reachable beyond loopback means
anyone who can hit the port can start and stop runners.

## Built-in server (`./run.sh`)

`php -S` is PHP’s development server. `run.sh` starts it with four
workers (`PHP_CLI_SERVER_WORKERS`, overridable). A live log is a
Server-Sent Events stream that holds one of those workers for about
30 minutes (`app/public/log_stream.php`). There is no php-fpm process
isolation. That is fine for **one operator on this machine**. It is
not a load-balanced service.

For a TLS hostname, use php-fpm below. Proxying `php -S` still works
(see [Proxying the built-in server](#proxying-the-built-in-server))
and keeps the four-worker limit.

## php-fpm (TLS hostname)

php-fpm runs as **the same account that owns `gh` auth and the runner
pool** — not `www-data`. The auto-restart loop is a separate process;
php-fpm does not start it.

```
Internet --443/TLS--> Caddy or nginx  -->  127.0.0.1:9000  php-fpm
                                         php app/bin/watch-auto-restart.php
```

1. Install `php-fpm` (Fedora: `dnf install php-fpm`; Debian/Ubuntu:
   `apt install php-fpm`).
2. Edit paths in [deploy/php-fpm.conf](../deploy/php-fpm.conf),
   [deploy/runnerdeck-php-fpm.service](../deploy/runnerdeck-php-fpm.service),
   and [deploy/runnerdeck-watch.service](../deploy/runnerdeck-watch.service).
   Point `ExecStart` at your `php-fpm` binary (`/usr/sbin/php-fpm` or
   `/usr/sbin/php-fpm8.x`).
3. `systemctl --user enable --now runnerdeck-php-fpm runnerdeck-watch`
   and `loginctl enable-linger "$USER"`.
4. Point Caddy or nginx at `public/` and FastCGI `127.0.0.1:9000`:
   - [deploy/Caddyfile.php-fpm](../deploy/Caddyfile.php-fpm)
   - [deploy/nginx-php-fpm.conf.example](../deploy/nginx-php-fpm.conf.example)
   - Public 443: [deploy/Caddyfile.restricted](../deploy/Caddyfile.restricted)
     or [deploy/nginx-restricted.conf.example](../deploy/nginx-restricted.conf.example)

The pool is `ondemand` with 16 children. A live log still occupies one
worker for up to 30 minutes; `max_execution_time` and
`request_terminate_timeout` are 2100 seconds so php-fpm does not kill
that stream at the default 30-second PHP limit. `health.php` is an
uptime probe, not a signal that you should put this behind a pool of
frontends.

**Session cookies:** `Secure` is set when the request is HTTPS,
including `X-Forwarded-Proto: https` from a proxy whose `REMOTE_ADDR`
is loopback (`127.0.0.1` / `::1`).

## Proxying the built-in server

```
Internet --443/TLS--> Caddy or nginx  -->  127.0.0.1:8090  php ./run.sh
```

Examples (same four-worker / SSE limits as local `./run.sh`):

- [deploy/Caddyfile](../deploy/Caddyfile) — automatic HTTPS
- [deploy/nginx.conf.example](../deploy/nginx.conf.example) — bring your own certs
- [deploy/apisix.yaml](../deploy/apisix.yaml) — APISIX 3.17+, with a per-IP limit

Live logs use Server-Sent Events for about 30 minutes; those examples
disable proxy buffering / set a long read timeout so the stream is not
cut off. `run.sh` does not change bind address for this.

The APISIX file is the one that rate-limits. Login and TOTP confirm are
10 requests per 5 minutes per client IP. Other pages and API calls are
300 per minute, which leaves room for the dashboard’s 5-second poll.
`/health.php` and `/metrics.php` are not counted. A new live-log stream
is 30 per minute, with buffering off. PHP’s own lockout still applies
on top: five wrong codes lock every login for 5 minutes. Uncomment the
allowlist in that file so health and metrics are not public.

## Beyond TOTP on 443

The dashboard is another way to drive this machine’s `gh` token, runner
directories, and `_work`. Root on the VPS is GitHub org/repo admin for
whatever that token can do. TOTP stops strangers who find the hostname;
it does not replace network policy.

**Best:** do not publish 443. Put the host on a tailnet (Tailscale,
Headscale, WireGuard) and open the UI only there. SSH remains how you
recover a lost authenticator.

PHP enforces that extra gate on pages, login, and the API when the Host
is public or the client IP is public. `http://127.0.0.1` and `localhost`
from loopback or a private address (the Docker bridge included) skip it,
so you can recover over SSH at `http://127.0.0.1:8090/`. Tailscale
`100.64.0.0/10` and IPv6 `fd00::/8` skip it too. A same-machine reverse
proxy does not: PHP takes the last address in `X-Forwarded-For` (the hop
the proxy added) and 403s unless that IP is on the allowlist or mTLS
verifies. Set the header to the connecting client by overwriting it — never append
(`$proxy_add_x_forwarded_for`) or pass through a client-supplied header —
(`proxy_set_header X-Forwarded-For $remote_addr` in nginx, or
`fastcgi_param HTTP_X_FORWARDED_FOR $remote_addr` with php-fpm). A `Host:
localhost` request from a public IP is also refused. LAN Wi-Fi that
uses the machine's own address is not skipped — add `192.168.0.0/16`
(or your prefix) to the allowlist. `RUNNERDECK_TRUST_PROXY` still uses
the left-most `X-Forwarded-For` hop for a non-loopback proxy; it is not
a bypass. `health.php` and `metrics.php` use that same extra gate and
still skip TOTP, so a local probe on `127.0.0.1` keeps working and a
public hostname does not answer unless the allowlist or mTLS matches.

Set the allowlist or “Require verified client certificate” on
**Settings → Access**, or:

```bash
export RUNNERDECK_IP_ALLOWLIST=203.0.113.10,192.168.0.0/16
export RUNNERDECK_REQUIRE_MTLS=1
```

Env wins over Settings. Empty allowlist + mTLS off on a public Host is
403, including when the proxy is on loopback.

**If 443 is on the internet**, also uncomment an IP allowlist and/or
mTLS in the proxy (defense in depth). For mTLS, pass
`SSL_CLIENT_VERIFY` into PHP:

- [deploy/Caddyfile.restricted](../deploy/Caddyfile.restricted)
- [deploy/nginx-restricted.conf.example](../deploy/nginx-restricted.conf.example)
- [deploy/apisix.yaml](../deploy/apisix.yaml) — per-IP limit, allowlist, mTLS

Allowlist your home/office/VPN egress, not `0.0.0.0/0`. mTLS means a
client cert you issue (one operator):

```bash
openssl req -x509 -newkey rsa:2048 -nodes -days 825 \
  -keyout operator.key -out operator.crt \
  -subj "/CN=runnerdeck-operator"
# trust operator.crt in Caddy/nginx (runnerdeck-clients.pem)
# curl --cert operator.crt --key operator.key https://runnerdeck.example.com/
```

A CDN/WAF (Cloudflare and similar) can sit in front as well. That is
an extra hop you configure there; this repo does not ship WAF rules.
If PHP then sees a non-loopback proxy, set `RUNNERDECK_TRUST_PROXY=1`
only for that hop.

## Proxy not on loopback

If PHP sees a non-loopback client (nginx in another container, a load
balancer, Cloudflare → origin), set:

```bash
export RUNNERDECK_TRUST_PROXY=1
```

Only do this when you trust the hop that sets `X-Forwarded-Proto` and
`X-Forwarded-For`. Anyone who can talk to PHP directly could then forge
those headers (including the allowlist IP). Prefer keeping PHP on
loopback so random clients never reach it. The flag does not skip the
extra gate.

## Health check

`GET /health.php` returns `{"ok":true}` without TOTP and without the
version string. Use it for a local uptime probe, not as a fingerprint
of which release you run. On a public hostname it returns 403 until the
IP allowlist or mTLS matches.

`GET /metrics.php` is Prometheus text (pool size, pressure, queue cache,
webhook outbox). It skips TOTP and does not call GitHub or fire
webhooks. It uses the same extra gate as health, so scrape it from
loopback or from an address on the allowlist. Anyone who can open the
URL can read slot names, CPU, and disk, so do not publish it on a
hostname without that gate.

A Grafana dashboard is in [`deploy/grafana/runnerdeck.json`](../deploy/grafana/runnerdeck.json).
Import it in Grafana and point it at the Prometheus datasource that
scrapes this host. A scrape job is in
[`deploy/prometheus.yml.example`](../deploy/prometheus.yml.example), and
two alert rules (a slot down, maintenance left on) are in
[`deploy/prometheus-alerts.yml`](../deploy/prometheus-alerts.yml).

## Docker

The image still uses `./run.sh` (`php -S` inside the container) and
requires TOTP because it binds `0.0.0.0`. For a public hostname, put
Caddy/nginx on the host and keep the host publish as loopback, or set
`RUNNERDECK_TRUST_PROXY=1` if the published port is only reachable
through that TLS proxy.

See [Security & safety](security-and-safety.md) and [Docker](docker.md).
