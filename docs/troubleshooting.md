# Troubleshooting

Each entry is what you see, the command that confirms the cause, and the
fix. `runnerdeck doctor` checks PHP, `gh`, scope access, disk, and the
pool directory. `runnerdeck logs <runner>` shows that runner's own log.

## The runner will not register

The dashboard banner says `gh` is not signed in, or signed in but cannot
read runners. `runnerdeck doctor` fails **gh auth status** or
**GitHub API access**.

```bash
runnerdeck doctor
gh auth status
```

Org scope needs admin access to the org and the `admin:org` scope:

```bash
gh auth refresh -h github.com -s admin:org
```

Repo scope needs the `repo` scope, which `gh auth login` already grants
for a repo you own. A GitHub App in Settings replaces the personal login.
The token still has to be allowed to manage runners for that org or repo.

## A runner stays offline

The row says the local process is running, and GitHub still shows the
runner offline. Or the process is stopped.

```bash
runnerdeck status
runnerdeck logs runner-1 -n 80
```

If the log stops before `Listening for Jobs`, the runner did not finish
starting. On Linux, missing libraries are the usual cause. `runnerdeck doctor`
reports **runner OS libraries**. If sudo asks for a password, run the
command the start error printed, then start the slot again.

If GitHub shows the runner and the process is gone, the row is flagged.
Start it, or use **Force idle** when GitHub says busy and the process is
gone.

## A runner keeps crashing

The row says **crashed unexpectedly**, and auto-restart has stopped
retrying. **Crashes** lists the times.

```bash
runnerdeck logs runner-1 -n 120
```

Read the last error in that log. A full disk, a bad `_work` directory, or
a job that kills the runner all show up there. **Pause AR** holds
auto-restart for that slot while you read the log. Start the slot again
after the cause is gone. The crash flag clears after the runner stays
healthy.

## The disk is full

Starts are refused, and the banner or `runnerdeck doctor` says starts
will refuse. Doctor prints **headroom** and **slot disk**.

```bash
runnerdeck doctor
df -h
```

**Clear work** on a stopped runner deletes `_work` only. It refuses while
the process is running. Stop or drain the slot first. Old runner logs
rotate at 5 MB on the next start or stop.

## Login is locked

The sign-in page says `Too many attempts` and gives a wait. Five wrong
codes lock it for 5 minutes.

```bash
# packaged install; a source checkout uses storage/runnerdeck.log
tail -n 40 storage/runnerdeck.log
```

The app log records the lockout and the client address, never the code.
Wait for the lock to end, then sign in with a current authenticator code
or a recovery code. A recovery code works once.

## The port is already in use

`./run.sh` or `runnerdeck` exits, and the dashboard does not open.
The default port is 8090.

```bash
ss -ltn sport = :8090
```

Stop the process that already has the port, or start RunnerDeck on
another port: `./run.sh 8091` or `runnerdeck run 8091`.
