variable "region" {
  description = "AWS region for the instance."
  type        = string
  default     = "us-east-1"
}

variable "instance_type" {
  description = "Instance size. A GitHub Actions runner needs more than a micro."
  type        = string
  default     = "t3.small"
}

variable "key_name" {
  description = "Name of an existing EC2 key pair."
  type        = string
}

variable "ssh_cidr" {
  description = "Your public IP in CIDR form, for SSH only. Example: 203.0.113.4/32."
  type        = string

  validation {
    condition     = can(cidrnetmask(var.ssh_cidr)) && var.ssh_cidr != "0.0.0.0/0"
    error_message = "ssh_cidr must be a CIDR and must not be 0.0.0.0/0."
  }
}
