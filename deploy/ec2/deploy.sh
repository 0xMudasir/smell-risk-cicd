#!/usr/bin/env bash
# Set up the EC2 host from this machine and start the app on it. Safe to run again.
# Usage: deploy/ec2/deploy.sh <public-dns>      (the last line that provision.sh prints)
set -euo pipefail
cd "$(dirname "$0")/../.."

HOST="${1:?Usage: deploy/ec2/deploy.sh <public-dns>}"
KEY="$HOME/.ssh/smell-risk-ec2.pem"
REPO_URL=https://github.com/0xMudasir/smell-risk-cicd.git
ssh_options=(-i "$KEY" -o BatchMode=yes -o StrictHostKeyChecking=accept-new
  -o UserKnownHostsFile=deploy/ec2/.known_hosts -o ConnectTimeout=15 -o ServerAliveInterval=30)
remote() { ssh "${ssh_options[@]}" "ubuntu@$HOST" "$@"; }

echo "== Bootstrap"
remote 'bash -s' < deploy/ec2/bootstrap.sh

# A new SSH session, so the docker group membership is active.
echo "== Application"
remote "REPO_URL=$REPO_URL bash -s" <<'REMOTE'
set -euo pipefail
[ -d smell-risk-cicd ] || git clone -q "$REPO_URL"
cd smell-risk-cicd
if [ ! -f .env ]; then
  cp .env.example .env
  # The API port stays on the host itself; visitors reach the API through nginx on port 80.
  sed -i -e 's/^UI_PORT=.*/UI_PORT=80/' -e 's/^API_PORT=.*/API_PORT=127.0.0.1:8000/' \
         -e 's/^APP_ENV=.*/APP_ENV=production/' .env
fi
bash deploy/ec2/update.sh
docker compose ps
REMOTE

echo "== Smoke test"
bash scripts/smoke.sh "http://$HOST"
