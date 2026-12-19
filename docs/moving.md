# Moving to a new machine

A host bundle copies dashboard state. It does not copy the machine.
Install RunnerDeck on the new host, import the bundle, then start the
slots so they register again. Remove the old registrations after the new
runners are online.

## What a bundle carries

Settings → **Download host bundle**, or `runnerdeck bundle export`, writes
`runnerdeck-host-bundle.json`.
That file has:

- saved settings (scope, org or repo, label, pool options, alert thresholds)
- slot flags, including Pause AR
- the agent roster
- host mode (maintenance and reboot-ready)
- crash flags and the last 7 days of crash events

**Include crash webhook URL** adds the webhook URL and its signing secret.
A passphrase encrypts the whole file with AES-256-GCM. Import asks for
the same passphrase. RunnerDeck does not store the passphrase, so a lost
one cannot be recovered. Daily snapshots in `storage/bundles/` follow the
same rules.

## What you set up again

The bundle leaves these out:

- the TOTP secret and recovery codes
- `gh` credentials (`~/.config/gh`) and a GitHub App private key
- runner binaries
- each slot's `_work` directory

On the new machine, sign in with `gh auth login` or install the GitHub
App key again, and enroll TOTP with `php app/bin/setup-totp.php` or
`runnerdeck auth totp` before you bind off loopback.

## Steps

1. On the old machine, drain or stop the pool if jobs are running.
   Download the host bundle from Settings, or run
   `runnerdeck bundle export runnerdeck-host-bundle.json`. Add
   `--secrets` to include the webhook URL, and `--passphrase` to encrypt
   the file. Keep the passphrase if you set one.
2. Install RunnerDeck on the new machine. Finish first-run setup only if
   you are not importing yet. The import writes the saved scope, org or
   repo, and label.
3. Import the bundle from Settings, or run
   `runnerdeck bundle import runnerdeck-host-bundle.json`. Add
   `--passphrase` when the file is encrypted. Login on the new machine
   stays as it is. The import does not replace TOTP.
4. Start the slots. Empty slots download the runner and register with
   GitHub under the names in the bundle. `_work` starts empty.
5. When the new runners show online, remove the old registrations.
   `runnerdeck delete runner-1` on the old machine stops, deregisters,
   and deletes that slot. Do this only after the new host is the one
   taking jobs, or GitHub will have two runners with the same name.

`runnerdeck doctor` on the new machine should pass **gh auth status** and
**GitHub API access** before you start the slots.

The bundle export and import above were run against a fresh data
directory. The import restored the saved label and left TOTP alone.
