# Terraform

These modules create one Ubuntu 22.04 virtual machine for RunnerDeck on AWS,
Google Cloud, or Azure. SSH is limited to the CIDR you pass in. Port 8090 is
not opened. Cloud-init installs PHP, `unzip`, and `curl`. Signing in to
GitHub and registering a runner still happen after you connect, because a
token is not written onto the VM.

macOS stays on a Mac or an EC2 Mac instance. These modules do not create an
EC2 Mac host.

```bash
cd terraform/aws    # or gcp, or azure
terraform init
terraform apply
```

AWS needs an existing key pair name. GCP and Azure need your SSH public key.
`ssh_cidr` is required on all three. It accepts IPv4 ranges no broader than
`/16` and IPv6 ranges no broader than `/48`.
IPv6 SSH on AWS requires the default VPC and subnet to already have IPv6
configured. The GCP and Azure modules create VMs with IPv4-only public
addresses, so use a source range that can reach that IPv4 endpoint (normally
an IPv4 CIDR).
The GCP module creates a dedicated custom-mode `runnerdeck` VPC and
`10.0.0.0/24` subnet, so firewall rules on the project's default network do
not apply to the VM. GCP's implied allow-egress rule lets the VM reach GitHub
and package repositories.

The VMs intentionally have no cloud permissions. The GCP module attaches a
dedicated service account with no IAM roles or OAuth scopes, and the AWS module
does not attach an IAM instance profile. If a workflow needs cloud access,
grant only the required permissions to a dedicated role or service account;
never reuse the project's default account.

`terraform output ssh_tunnel` prints the tunnel. Open
`http://127.0.0.1:8090/` after:

```bash
gh auth login
runnerdeck setup --org YOUR_ORG
runnerdeck add --label ec2
```

Use the label `gcp` or `azure` on those clouds. The rest of the setup is
[AWS EC2, Google Cloud, and Azure](../docs/cloud.md). Only attach this VM to
private repositories or a trusted organisation — see
[Which repositories are safe](../docs/security-and-safety.md#which-repositories-are-safe).
