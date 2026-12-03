resource "azurerm_resource_group" "runnerdeck" {
  name     = "runnerdeck"
  location = var.location
}

resource "azurerm_virtual_network" "runnerdeck" {
  name                = "runnerdeck"
  resource_group_name = azurerm_resource_group.runnerdeck.name
  location            = azurerm_resource_group.runnerdeck.location
  address_space       = ["10.0.0.0/16"]
}

resource "azurerm_subnet" "runnerdeck" {
  name                 = "runnerdeck"
  resource_group_name  = azurerm_resource_group.runnerdeck.name
  virtual_network_name = azurerm_virtual_network.runnerdeck.name
  address_prefixes     = ["10.0.1.0/24"]
}

resource "azurerm_network_security_group" "runnerdeck" {
  name                = "runnerdeck"
  resource_group_name = azurerm_resource_group.runnerdeck.name
  location            = azurerm_resource_group.runnerdeck.location

  security_rule {
    name                       = "ssh"
    priority                   = 100
    direction                  = "Inbound"
    access                     = "Allow"
    protocol                   = "Tcp"
    source_port_range          = "*"
    destination_port_range     = "22"
    source_address_prefix      = var.ssh_cidr
    destination_address_prefix = "*"
  }
}

resource "azurerm_public_ip" "runnerdeck" {
  name                = "runnerdeck"
  resource_group_name = azurerm_resource_group.runnerdeck.name
  location            = azurerm_resource_group.runnerdeck.location
  allocation_method   = "Static"
  sku                 = "Standard"
}

resource "azurerm_network_interface" "runnerdeck" {
  name                = "runnerdeck"
  resource_group_name = azurerm_resource_group.runnerdeck.name
  location            = azurerm_resource_group.runnerdeck.location

  ip_configuration {
    name                          = "runnerdeck"
    subnet_id                     = azurerm_subnet.runnerdeck.id
    private_ip_address_allocation = "Dynamic"
    public_ip_address_id          = azurerm_public_ip.runnerdeck.id
  }
}

resource "azurerm_network_interface_security_group_association" "runnerdeck" {
  network_interface_id      = azurerm_network_interface.runnerdeck.id
  network_security_group_id = azurerm_network_security_group.runnerdeck.id
}

resource "azurerm_linux_virtual_machine" "runnerdeck" {
  name                = "runnerdeck"
  resource_group_name = azurerm_resource_group.runnerdeck.name
  location            = azurerm_resource_group.runnerdeck.location
  size                = var.vm_size
  admin_username      = var.admin_username
  network_interface_ids = [
    azurerm_network_interface.runnerdeck.id,
  ]
  custom_data                     = base64encode(file("${path.module}/../cloud-init.yaml"))
  disable_password_authentication = true

  admin_ssh_key {
    username   = var.admin_username
    public_key = var.ssh_public_key
  }

  os_disk {
    caching              = "ReadWrite"
    storage_account_type = "Standard_LRS"
    disk_size_gb         = 30
  }

  source_image_reference {
    publisher = "Canonical"
    offer     = "0001-com-ubuntu-server-jammy"
    sku       = "22_04-lts-gen2"
    version   = "latest"
  }
}
