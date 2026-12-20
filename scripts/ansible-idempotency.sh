#!/usr/bin/env bash
# Run the Ansible playbook twice against the running containers and save both logs.
# Fails unless the second run changes nothing. Usage: scripts/ansible-idempotency.sh
set -euo pipefail
cd "$(dirname "$0")/.."
export PATH="$HOME/.local/bin:$PATH"
out=docs/evidence
mkdir -p "$out"

if command -v ansible-playbook >/dev/null; then
  echo "Using the installed Ansible"
  (cd ansible && ansible-galaxy collection install -r requirements.yml)
  playbook() { (cd ansible && ansible-playbook install_monitoring.yml); }
else
  echo "Ansible is not installed, so it runs in a container"
  docker build -q -t smell-risk-ansible ansible >/dev/null
  root="$(pwd -W 2>/dev/null || pwd)"   # a Windows path in Git Bash
  playbook() {
    MSYS_NO_PATHCONV=1 docker run --rm -v /var/run/docker.sock:/var/run/docker.sock \
      -v "$root:/repo" smell-risk-ansible ansible-playbook install_monitoring.yml
  }
fi

playbook 2>&1 | tee "$out/C7_ansible_run1.txt"
playbook 2>&1 | tee "$out/C7_ansible_run2.txt"

recap="$(sed -n '/^PLAY RECAP/,$p' "$out/C7_ansible_run2.txt" | grep ' ok=')"
hosts="$(wc -l <<<"$recap")"
clean="$(grep -cE 'changed=0 .*unreachable=0 .*failed=0 ' <<<"$recap" || true)"
if [[ "$hosts" -ne 3 || "$clean" -ne 3 ]]; then
  echo "NOT idempotent: $clean of $hosts hosts had changed=0 and failed=0 in the second run"
  exit 1
fi
echo "Idempotent: the second run changed nothing on all 3 hosts"
