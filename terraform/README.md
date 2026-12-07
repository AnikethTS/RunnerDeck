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

The VM has no cloud permissions on purpose. A job runs arbitrary code, and
anything on the machine can call the metadata service. On AWS the instance
requires IMDSv2 and a hop limit of 1, so a request without a token fails and
a container on the host cannot reach metadata (including `user_data`). On
GCP the VM uses its own service account with no roles and no OAuth scopes,
not the project's default compute account. Azure has no managed identity.
If a workflow needs a cloud API, grant that permission to a role used only
for this VM. Do not attach the default compute service account.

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
