resource "google_compute_network" "runnerdeck" {
  name                    = "runnerdeck"
  auto_create_subnetworks = false
}

resource "google_compute_subnetwork" "runnerdeck" {
  name          = "runnerdeck"
  ip_cidr_range = "10.0.0.0/24"
  region        = var.region
  network       = google_compute_network.runnerdeck.id
}

resource "google_compute_firewall" "runnerdeck_ssh" {
  name    = "runnerdeck-ssh"
  network = google_compute_network.runnerdeck.id

  allow {
    protocol = "tcp"
    ports    = ["22"]
  }

  source_ranges = [var.ssh_cidr]
  target_tags   = ["runnerdeck"]
}

resource "google_service_account" "runnerdeck" {
  account_id   = "runnerdeck-vm"
  display_name = "RunnerDeck VM"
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
    subnetwork = google_compute_subnetwork.runnerdeck.id
    # The public IP is required for operator SSH; private networking is tracked separately.
    #trivy:ignore:AVD-GCP-0031
    access_config {}
  }

  metadata = {
    ssh-keys  = "ubuntu:${var.ssh_public_key}"
    user-data = file("${path.module}/../cloud-init.yaml")
  }

  service_account {
    email  = google_service_account.runnerdeck.email
    scopes = []
  }
}
