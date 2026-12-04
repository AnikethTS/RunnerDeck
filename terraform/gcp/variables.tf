variable "project" {
  description = "GCP project id."
  type        = string
}

variable "region" {
  description = "GCP region."
  type        = string
  default     = "us-central1"
}

variable "zone" {
  description = "GCP zone."
  type        = string
  default     = "us-central1-a"
}

variable "machine_type" {
  description = "Compute Engine machine type."
  type        = string
  default     = "e2-small"
}

variable "ssh_public_key" {
  description = "SSH public key for the ubuntu user. Example: ssh-ed25519 AAAA... you@host"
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
