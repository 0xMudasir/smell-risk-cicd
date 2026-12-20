#!/usr/bin/env bash
# Update the app on the EC2 host to the latest main: bash deploy/ec2/update.sh
set -euo pipefail
cd "$(dirname "$0")/../.."
export PATH="$HOME/.local/bin:$PATH"

git pull --ff-only
if docker compose pull --quiet; then
  docker compose up -d --no-build --wait
else
  echo "The images could not be pulled. Building them here instead (slower)."
  docker compose up -d --build --wait
fi
docker image prune -f

# Packages that Ansible installed are gone from every recreated container, so install them again.
cd ansible
ansible-galaxy collection install -r requirements.yml
ansible-playbook install_monitoring.yml
