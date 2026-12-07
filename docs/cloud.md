# Self-hosted GitHub Actions runners on AWS EC2, Google Cloud, and Azure

RunnerDeck is the dashboard for an on-demand self-hosted runner pool on an
Amazon EC2 instance, a Google Compute Engine VM (GCP), or a Microsoft Azure
VM. The runners it starts live on that machine, so a job can reach private
resources in the same network, and you pick the instance size. Idle runner
processes can be stopped from the dashboard. The VM stays yours: RunnerDeck
does not call the EC2, Compute Engine, or Azure APIs and does not store
cloud credentials.

| Runners | AWS EC2 | Google Cloud | Azure |
|---|---|---|---|
| Linux | Ubuntu instance | Ubuntu Compute Engine VM | Ubuntu VM |
| Windows | Windows instance, Windows installer | Windows VM, Windows installer | Windows VM, Windows installer |
| macOS | EC2 Mac instance, or any Mac | no macOS VMs | no macOS VMs |

Leave port 8090 closed on the cloud firewall. The dashboard binds to
`127.0.0.1`. Open it through an SSH tunnel, or follow
[Hosting](hosting.md) if you publish it on a hostname (TOTP, TLS, and an
IP allowlist or mTLS). Attach the pool only to private repositories or a
trusted organisation, never to public repositories accepting fork pull requests
— see [Which repositories are safe](security-and-safety.md#which-repositories-are-safe).

The commands below are for Ubuntu. Any Linux image with PHP 8.1+, `bash`,
`curl`, and `unzip` works the same way. See
[Getting started](getting-started.md).

## AWS EC2

Launch an Ubuntu instance. In the security group, allow SSH (port 22) from
your IP. Do not allow port 8090 from the internet. The instance needs
outbound HTTPS so it can reach GitHub and download the runner package.

On the instance:

```bash
sudo apt-get update
sudo apt-get install -y php-cli unzip curl
curl -fsSL https://github.com/AnikethTS/RunnerDeck/releases/latest/download/install.sh | sh
gh auth login
runnerdeck setup --org YOUR_ORG
runnerdeck add --label ec2
```

From your computer, tunnel the dashboard and open `http://127.0.0.1:8090/`:

```bash
ssh -i key.pem -L 8090:127.0.0.1:8090 ubuntu@EC2_DNS
```

Send jobs to that pool:

```yaml
runs-on: [self-hosted, linux, ec2]
```

### macOS on EC2

EC2 Mac instances run macOS, for `runs-on: macos` jobs. AWS keeps them on a
dedicated host. The install is the same macOS install as on a Mac you own
(`install.sh`, or Homebrew's `php`). The SSH user on Amazon's macOS image
is `ec2-user`:

```bash
ssh -i key.pem -L 8090:127.0.0.1:8090 ec2-user@EC2_DNS
```

```bash
runnerdeck add --label macos
```

```yaml
runs-on: [self-hosted, macOS, macos]
```

A Mac that is not in EC2 uses the same commands. Open the dashboard on that
Mac with `runnerdeck --open`, or tunnel to it the same way.

## Google Cloud (GCP)

Create an Ubuntu Compute Engine VM in a dedicated custom-mode VPC and subnet,
not the project's default network. Default networks commonly include
`default-allow-ssh` and `default-allow-rdp` rules open to the internet, which
can bypass a narrower SSH rule. In the dedicated VPC firewall, allow SSH
(tcp/22) from your IP. Do not allow tcp/8090 from the internet. The VM needs
outbound HTTPS to GitHub; GCP's implied allow-egress rule provides it unless
you replace that rule with a more restrictive policy. The Terraform module
creates the dedicated `runnerdeck` VPC and subnet automatically.

The install on the VM is the same as EC2. Use the label `gcp`:

```bash
sudo apt-get update
sudo apt-get install -y php-cli unzip curl
curl -fsSL https://github.com/AnikethTS/RunnerDeck/releases/latest/download/install.sh | sh
gh auth login
runnerdeck setup --org YOUR_ORG
runnerdeck add --label gcp
```

From your computer:

```bash
gcloud compute ssh INSTANCE --zone ZONE -- -L 8090:127.0.0.1:8090
```

Open `http://127.0.0.1:8090/`. Send jobs with:

```yaml
runs-on: [self-hosted, linux, gcp]
```

Google Cloud and Azure do not offer macOS virtual machines. macOS runners
stay on a Mac or an EC2 Mac instance.

## Microsoft Azure

Create an Ubuntu VM. In the network security group, allow SSH (port 22)
from your IP. Do not allow port 8090 from the internet. The VM needs
outbound HTTPS to GitHub.

The install on the VM is the same as EC2. Use the label `azure`:

```bash
sudo apt-get update
sudo apt-get install -y php-cli unzip curl
curl -fsSL https://github.com/AnikethTS/RunnerDeck/releases/latest/download/install.sh | sh
gh auth login
runnerdeck setup --org YOUR_ORG
runnerdeck add --label azure
```

From your computer, tunnel the dashboard and open `http://127.0.0.1:8090/`:

```bash
ssh -L 8090:127.0.0.1:8090 azureuser@PUBLIC_IP
```

Send jobs with:

```yaml
runs-on: [self-hosted, linux, azure]
```

## Terraform

[terraform/](../terraform/README.md) creates the Ubuntu VM on EC2, Google
Cloud, or Azure with SSH limited to your IP and port 8090 closed. The VM
has no cloud permissions: AWS requires a metadata token with a hop limit of
1, and GCP uses a service account with no roles. After
`terraform apply`, sign in to GitHub and add a runner over the SSH tunnel.
An EC2 Mac instance is not part of these modules.

## When the queue is empty

These settings are in the dashboard under Automation, or `runnerdeck config`:

| Setting | What it does on the VM |
|---|---|
| `runnerdeck add --ephemeral` | GitHub removes the runner after one job |
| `RUNNERDECK_IDLE_STOP_MINUTES` | Stops a runner that has been idle that long |
| `RUNNERDECK_SCALE_TO_QUEUE` | Starts a stopped slot when a job is waiting on this label |
| `RUNNERDECK_POOL_CAP` | Caps how many runners on this VM can run at once |

Stopping the runner processes does not stop the VM. Stop or delete the
instance in the EC2, Compute Engine, or Azure portal when you no longer
want to pay for it.
