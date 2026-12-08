data "aws_ami" "ubuntu" {
  most_recent = true
  owners      = ["099720109477"]

  filter {
    name   = "name"
    values = ["ubuntu/images/hvm-ssd/ubuntu-jammy-22.04-amd64-server-*"]
  }

  filter {
    name   = "virtualization-type"
    values = ["hvm"]
  }
}

resource "aws_security_group" "runnerdeck" {
  name        = "runnerdeck"
  description = "SSH from the operator. The dashboard stays on 127.0.0.1."

  ingress {
    description      = "SSH"
    from_port        = 22
    to_port          = 22
    protocol         = "tcp"
    cidr_blocks      = length(regexall(":", var.ssh_cidr)) == 0 ? [var.ssh_cidr] : []
    ipv6_cidr_blocks = length(regexall(":", var.ssh_cidr)) > 0 ? [var.ssh_cidr] : []
  }

  egress {
    from_port = 0
    to_port   = 0
    protocol  = "-1"
    # Runners need GitHub and action endpoints whose IP ranges can change.
    #trivy:ignore:AVD-AWS-0104
    cidr_blocks = ["0.0.0.0/0"]
  }
}

resource "aws_instance" "runnerdeck" {
  ami                    = data.aws_ami.ubuntu.id
  instance_type          = var.instance_type
  key_name               = var.key_name
  vpc_security_group_ids = [aws_security_group.runnerdeck.id]
  user_data              = file("${path.module}/../cloud-init.yaml")

  metadata_options {
    http_endpoint               = "enabled"
    http_tokens                 = "required"
    http_put_response_hop_limit = 1
  }

  root_block_device {
    volume_size = 30
    encrypted   = true
  }

  tags = {
    Name = "runnerdeck"
  }
}
