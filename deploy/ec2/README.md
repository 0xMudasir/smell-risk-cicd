# Deploy to AWS EC2

**Live deployment:** http://ec2-13-126-11-53.ap-south-1.compute.amazonaws.com (region `ap-south-1`).

One `t3.small` runs the same three containers as Docker Compose on a laptop. Only ports 22
(your IP address) and 80 (everyone) are open.

## Automated

You need the AWS CLI with working credentials (`aws sts get-caller-identity`). Run from the
repository root in Git Bash, WSL, Linux or macOS:

```bash
dns=$(bash deploy/ec2/provision.sh | tail -1)   # create or reuse the AWS resources
bash deploy/ec2/deploy.sh "$dns"                # install Docker, start the app, smoke test
```

| Script | Runs on | What it does |
|---|---|---|
| `provision.sh` | your machine | Key pair `smell-risk-ec2`, security group `smell-risk-sg`, one instance. All tagged `Project=smell-risk-capstone`. Running it again reuses them and updates the allowed SSH address |
| `deploy.sh` | your machine | Runs the next two scripts over SSH, then the smoke test |
| `bootstrap.sh` | EC2 | Docker Engine, Compose, git, Ansible, and swap on hosts under 2 GB |
| `update.sh` | EC2 | Latest `main`, latest images, and the Ansible playbook again |

## By hand

1. In the EC2 console, launch **Ubuntu Server 24.04 LTS**, type `t3.small`, 20 GB gp3, with a
   new key pair. Keep the `.pem` file in `~/.ssh`, never in the repository.
2. Create the security group `smell-risk-sg` with two inbound rules: SSH (22) from **My IP**, and
   HTTP (80) from anywhere, IPv4 and IPv6. Leave 5000 and 8000 closed.
3. Optional: attach an Elastic IP, so the address survives a stop and start.
4. Connect from WSL or Git Bash:
   ```bash
   chmod 400 ~/.ssh/smell-risk-ec2.pem
   ssh -i ~/.ssh/smell-risk-ec2.pem ubuntu@<public-dns>
   ```
5. On the server, install the tools, then log out and in again so the `docker` group applies:
   ```bash
   git clone https://github.com/0xMudasir/smell-risk-cicd.git && cd smell-risk-cicd
   bash deploy/ec2/bootstrap.sh && exit
   ```
6. Connect again, set up the environment, and start the app:
   ```bash
   cd smell-risk-cicd && cp .env.example .env
   nano .env    # UI_PORT=80, API_PORT=127.0.0.1:8000, APP_ENV=production
   docker compose pull && docker compose up -d --no-build --wait
   ```
   If the pull is refused, the GHCR packages are still private. Use
   `docker compose up -d --build --wait` instead.
7. From your own machine: `bash scripts/smoke.sh http://<public-dns>`, then open that address in
   a browser.

## Cost

A running instance, its disk and its public IPv4 address are all billed by the hour. Stop the
instance when you don't need it. Stopping it ends the instance and address charges, but not the
disk's. Terminate it after grading, and set a billing alarm. The exact commands are in
`docs/OWNER_ACTIONS.md`.

## Limits

HTTP only, because HTTPS needs a domain name. One host, so an update restarts the app for a few
seconds. Without an Elastic IP, the public DNS name changes after a stop and start.
