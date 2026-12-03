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
    condition     = can(cidrnetmask(var.ssh_cidr)) && var.ssh_cidr != "0.0.0.0/0"
    error_message = "ssh_cidr must be a CIDR and must not be 0.0.0.0/0."
  }
}
