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
    condition = can(cidrhost(var.ssh_cidr, 0)) && try(
      tonumber(split("/", var.ssh_cidr)[1]) >= (length(regexall(":", var.ssh_cidr)) > 0 ? 48 : 16),
      false
    )
    error_message = "ssh_cidr must be a valid IPv4 CIDR no broader than /16 or IPv6 CIDR no broader than /48."
  }
}
