mock_provider "google" {}

variables {
  project        = "runnerdeck-ci"
  ssh_public_key = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICSYQqskCrkLeMoVheTEF8SJU7Okae2Xp+nIDOISTgxn runnerdeck-ci"
  ssh_cidr       = "203.0.113.4/32"
}

run "accepts_ipv4_limit" {
  command = plan

  variables {
    ssh_cidr = "10.0.0.0/16"
  }
}

run "accepts_ipv6_limit" {
  command = plan

  variables {
    ssh_cidr = "2001:db8::/48"
  }
}

run "uses_a_service_account_with_no_roles" {
  command = apply

  assert {
    condition     = google_compute_instance.runnerdeck.service_account[0].email == google_service_account.runnerdeck.email
    error_message = "The VM must use the dedicated RunnerDeck service account."
  }

  assert {
    condition     = length(google_compute_instance.runnerdeck.service_account[0].scopes) == 0
    error_message = "The RunnerDeck service account must have no OAuth scopes."
  }

  assert {
    condition     = google_service_account.runnerdeck.account_id == "runnerdeck"
    error_message = "The dedicated service account must be the RunnerDeck account."
  }
}

run "uses_dedicated_network" {
  command = apply

  assert {
    condition     = google_compute_network.runnerdeck.name == "runnerdeck"
    error_message = "RunnerDeck must use a dedicated VPC."
  }

  assert {
    condition     = google_compute_network.runnerdeck.auto_create_subnetworks == false
    error_message = "The dedicated VPC must use only explicitly configured subnets."
  }

  assert {
    condition     = google_compute_subnetwork.runnerdeck.ip_cidr_range == "10.0.0.0/24"
    error_message = "The RunnerDeck subnet must use the expected private CIDR."
  }

  assert {
    condition     = google_compute_subnetwork.runnerdeck.network == google_compute_network.runnerdeck.id
    error_message = "The subnet must belong to the dedicated RunnerDeck VPC."
  }

  assert {
    condition     = google_compute_firewall.runnerdeck_ssh.network == google_compute_network.runnerdeck.id
    error_message = "The SSH firewall rule must target the dedicated RunnerDeck VPC."
  }

  assert {
    condition     = google_compute_instance.runnerdeck.network_interface[0].subnetwork == google_compute_subnetwork.runnerdeck.id
    error_message = "The RunnerDeck VM must use the dedicated subnet."
  }
}

run "rejects_broad_ipv4" {
  command = plan

  variables {
    ssh_cidr = "0.0.0.0/1"
  }

  expect_failures = [var.ssh_cidr]
}

run "rejects_ipv4_above_limit" {
  command = plan

  variables {
    ssh_cidr = "10.0.0.0/15"
  }

  expect_failures = [var.ssh_cidr]
}

run "rejects_broad_ipv6" {
  command = plan

  variables {
    ssh_cidr = "::/32"
  }

  expect_failures = [var.ssh_cidr]
}

run "rejects_ipv6_above_limit" {
  command = plan

  variables {
    ssh_cidr = "2001:db8::/47"
  }

  expect_failures = [var.ssh_cidr]
}

run "rejects_invalid_cidr" {
  command = plan

  variables {
    ssh_cidr = "not-a-cidr"
  }

  expect_failures = [var.ssh_cidr]
}
