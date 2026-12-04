variable "subscription_id" {
  description = "Azure subscription id."
  type        = string
}

variable "location" {
  description = "Azure region."
  type        = string
  default     = "eastus"
}

variable "vm_size" {
  description = "Azure VM size."
  type        = string
  default     = "Standard_B2s"
}

variable "admin_username" {
  description = "SSH user created on the VM."
  type        = string
  default     = "azureuser"
}

variable "ssh_public_key" {
  description = "SSH public key for admin_username."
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
