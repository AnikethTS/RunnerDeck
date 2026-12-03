output "public_ip" {
  value = azurerm_public_ip.runnerdeck.ip_address
}

output "ssh_tunnel" {
  value = "ssh -L 8090:127.0.0.1:8090 ${var.admin_username}@${azurerm_public_ip.runnerdeck.ip_address}"
}
