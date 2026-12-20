# Ansible for machines that cannot run it natively, such as Windows. It reaches the application
# containers through the mounted Docker socket. scripts/ansible-idempotency.sh builds and uses it.
FROM python:3.13-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends docker-cli \
    && rm -rf /var/lib/apt/lists/* \
    && pip install --no-cache-dir ansible-core==2.22.1
COPY requirements.yml /tmp/requirements.yml
RUN ansible-galaxy collection install -r /tmp/requirements.yml
# A bind mount from Windows is world-writable, and Ansible ignores ansible.cfg in such a folder
# unless the path is given explicitly.
ENV ANSIBLE_CONFIG=/repo/ansible/ansible.cfg
WORKDIR /repo/ansible
