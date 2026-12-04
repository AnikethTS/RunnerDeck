mock_provider "aws" {}

variables {
  key_name = "runnerdeck-ci"
  ssh_cidr = "203.0.113.4/32"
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
