#!/usr/bin/env bash
# Format-check, validate, and test the AWS, Google Cloud, and Azure modules.
# Does not run terraform apply, so no cloud account is used.
set -eu

cd "$(dirname "$0")/../.."

terraform fmt -check -recursive terraform

for dir in aws gcp azure; do
  terraform -chdir="terraform/${dir}" init -backend=false -input=false
  terraform -chdir="terraform/${dir}" validate
  terraform -chdir="terraform/${dir}" test
done
