# Alerts

RunnerDeck can POST a notification when something on this host needs
attention. Paste one URL in **Settings → Notifications**. The same URL
receives every event below. Nothing is sent until that field is set
(syslog is separate and stays on the machine).

**Settings → Alerts → Email** can send those same events over SMTP.
Set the host, port, TLS, optional username and password, from address,
and recipient. **Test email** sends one message with the saved settings.
A username or password requires TLS (`starttls` or `tls`). The password
is stored in `settings.json`, printed as `set` by `runnerdeck config`,
and left out of a host bundle unless you ask for secrets. A failed send
is retried with the same backoff as the webhook. From a terminal,
`runnerdeck email test` sends the same test.

The dashboard also has **Notify me**. It is off until you turn it on,
and the browser asks for permission only then. While that tab is open
it shows one browser notification when a runner is flagged as crashed,
and one when a queued job passes the **Queue wait** threshold. There is
no push service. Closing the tab stops the notifications.

From a terminal, the same events go to the webhook. `runnerdeck webhook test`
checks that URL. `runnerdeck status` shows a crashed runner, and
`runnerdeck metrics` includes the queued-job count.

## What fires

Each of these is sent once when it starts, not on every dashboard poll.

| Event | When |
|---|---|
| `crash_loop` | Auto-restart has given up on a runner and the row is flagged |
| `crash_threshold` | A runner's crashes in the last 7 days first reach **Notify at N crashes** |
| `mismatch` | The local process and GitHub's status disagree for three polls |
| `queue_wait` | A job waiting on this pool's label has queued longer than **Queue wait** |
| `long_job` | A job running on a runner on this host has run longer than **Long job** |
| `disk_slot` | One slot's disk first reaches **Disk notify** |
| `disk_pool` | The pool's disk total first reaches that same threshold |
| `host_pressure` | Free disk or RAM is low enough that new runners will not start |
| `maintenance` | This host enters maintenance |
| `reboot_ready` | Safe reboot has drained the pool and is waiting for you |

A failed POST is kept and retried up to 8 times. The first retry waits 30
seconds, and each wait doubles, up to one hour. **Outbox** on the same
settings page lists what is still waiting. It shows the event and the
message, not the full URL.

## Try it

**Test** next to the URL sends `RunnerDeck: this is a test notification from Settings.`
to the address in the field. You do not have to save first.

The same call is `POST action=test_webhook` with `crash_webhook_url`.
See [API.md](../API.md).

From a terminal, save the URL and send the same kind of test. That message
says it came from the command line:

```bash
runnerdeck config set crash-webhook-url 'https://hooks.slack.com/services/...'
runnerdeck webhook test
runnerdeck webhook test 'https://api.telegram.org/bot<token>/sendMessage?chat_id=<id>'
```

## Slack

1. In Slack, open the channel, then **Integrations**, then **Incoming Webhooks**, and add the channel.
2. Copy the URL. It looks like `https://hooks.slack.com/services/T.../B.../...`.
3. Paste it into **Crash-loop webhook URL** and press **Test**.

The body is JSON `{"text":"..."}`. It is not signed.

## Discord

1. Open the channel's **Settings → Integrations → Webhooks → New Webhook**.
2. Copy the webhook URL (`https://discord.com/api/webhooks/...` or `discordapp.com`).
3. Paste it and press **Test**.

The body is JSON `{"content":"..."}`. It is not signed.

## ntfy

1. Pick a topic. On the public server the URL is `https://ntfy.sh/<topic>`. Treat the topic as a secret if anyone can subscribe to it.
2. Paste it and press **Test**.

A host of `ntfy.sh` (or a name ending in `.ntfy.sh`) is sent as plain text,
not JSON. The request sets `Title: RunnerDeck`. Crash and disk events use
`Priority: high`. Other events use `Priority: default`.

A ntfy server on any other hostname needs `RUNNERDECK_CRASH_WEBHOOK_NTFY=1`
as well as the URL. That variable is environment-only. The body stays
unsigned.

## Telegram

1. In Telegram, open [@BotFather](https://t.me/BotFather), send `/newbot`, and copy the token.
2. Open the bot and send it any message. For a group, add the bot to the group and send a message there.
3. Open `https://api.telegram.org/bot<token>/getUpdates` in a browser and copy `message.chat.id`. A group id is negative.
4. The webhook URL is `https://api.telegram.org/bot<token>/sendMessage?chat_id=<id>`.
5. Paste it and press **Test**.

The body is JSON `{"text":"..."}`. `chat_id` stays in the URL. The request
is not signed. The token is part of the URL and is stored in
`settings.json` (mode `0600`). The app log replaces
`/bot<token>` with `/bot[redacted]`.

A Telegram URL that is not `sendMessage` with a `chat_id` is sent the
generic JSON body instead.

## A server of your own

Any other `http://` or `https://` URL receives JSON:

```json
{"event":"crash_loop","message":"RunnerDeck: ...","time":"2026-12-14T00:00:00+00:00"}
```

Crash events can also include `runner`, `agent_name`, and
`crash_count_7d`. Disk events include `disk_kb` and `threshold_gb`.

Set **Webhook signing secret** (`RUNNERDECK_CRASH_WEBHOOK_SECRET`) to add
two headers. `X-RunnerDeck-Timestamp` is unix time. `X-RunnerDeck-Signature`
is `sha256=` plus HMAC-SHA256 of `timestamp + "." + raw body`, using that
secret. Read the raw body before parsing it, and reject a timestamp more
than a few minutes off. A retry signs again with a new timestamp. The
checker is in [Configuration](configuration.md). Slack, Discord, ntfy, and
Telegram do not get these headers.

The secret is saved in `settings.json`. `runnerdeck config` prints `set`,
never the secret, and the app log redacts it.
