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

run "hardens_instance_metadata" {
  command = apply

  assert {
    condition     = aws_instance.runnerdeck.metadata_options[0].http_endpoint == "enabled"
    error_message = "The EC2 metadata endpoint must remain enabled for token-authenticated requests."
  }

  assert {
    condition     = aws_instance.runnerdeck.metadata_options[0].http_tokens == "required"
    error_message = "The EC2 instance must require IMDSv2 tokens."
  }

  assert {
    condition     = aws_instance.runnerdeck.metadata_options[0].http_put_response_hop_limit == 1
    error_message = "The EC2 metadata response hop limit must prevent container access."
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
