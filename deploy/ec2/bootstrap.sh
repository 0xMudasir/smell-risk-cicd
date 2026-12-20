#!/usr/bin/env bash
# Prepare a fresh Ubuntu 24.04 host: Docker Engine with Compose, git, and Ansible.
# Safe to run again. Run as a user with sudo rights: bash bootstrap.sh
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
USER_NAME="$(id -un)"

# --- Docker from its official apt repository (https://docs.docker.com/engine/install/ubuntu/) ---
sudo apt-get update -qq
sudo apt-get install -y -qq ca-certificates curl git python3 pipx
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
. /etc/os-release
sudo tee /etc/apt/sources.list.d/docker.sources >/dev/null <<SOURCES
Types: deb
URIs: https://download.docker.com/linux/ubuntu
Suites: ${UBUNTU_CODENAME:-$VERSION_CODENAME}
Components: stable
Architectures: $(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/docker.asc
SOURCES
sudo apt-get update -qq
sudo apt-get install -y -qq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo systemctl enable --now docker
sudo usermod -aG docker "$USER_NAME"   # takes effect at the next login

# --- 2 GB of swap on hosts with less than 2 GB of RAM. A t3.small reports slightly less than 2 GB. ---
if [ "$(awk '/MemTotal/ {print int($2 / 1024)}' /proc/meminfo)" -lt 2048 ] && [ ! -f /swapfile ]; then
  sudo fallocate -l 2G /swapfile
  sudo chmod 600 /swapfile
  sudo mkswap /swapfile >/dev/null
  sudo swapon /swapfile
  echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab >/dev/null
fi

# --- Ansible for the container automation (ansible/) ---
command -v "$HOME/.local/bin/ansible-playbook" >/dev/null || pipx install ansible-core >/dev/null
"$HOME/.local/bin/ansible-galaxy" collection install community.docker >/dev/null

echo "--- Versions"
. /etc/os-release && echo "$PRETTY_NAME"
sudo docker --version
sudo docker compose version
git --version
python3 --version
"$HOME/.local/bin/ansible" --version 2>/dev/null | head -1
"$HOME/.local/bin/ansible-galaxy" collection list community.docker 2>/dev/null | grep community.docker
free -m | awk '/^(Mem|Swap)/ {print $1, $2, "MB"}'
