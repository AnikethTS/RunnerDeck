resource "google_compute_firewall" "runnerdeck_ssh" {
  name    = "runnerdeck-ssh"
  network = "default"

  allow {
    protocol = "tcp"
    ports    = ["22"]
  }

  source_ranges = [var.ssh_cidr]
  target_tags   = ["runnerdeck"]
}

resource "google_compute_instance" "runnerdeck" {
  name         = "runnerdeck"
  machine_type = var.machine_type
  tags         = ["runnerdeck"]

  boot_disk {
    initialize_params {
      image = "ubuntu-os-cloud/ubuntu-2204-lts"
      size  = 30
    }
  }

  network_interface {
    network = "default"
    # The public IP is required for operator SSH; private networking is tracked separately.
    #trivy:ignore:AVD-GCP-0031
    access_config {}
  }

  metadata = {
    ssh-keys  = "ubuntu:${var.ssh_public_key}"
    user-data = file("${path.module}/../cloud-init.yaml")
  }
}
