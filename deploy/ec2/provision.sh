#!/usr/bin/env bash
# Create the EC2 host, or reuse it when it already exists: one key pair, one security group and
# one instance, all tagged Project=smell-risk-capstone. Prints the public DNS name on the last line.
# Needs the AWS CLI and working credentials (aws sts get-caller-identity).
set -euo pipefail
export MSYS_NO_PATHCONV=1   # Git Bash would rewrite the SSM parameter name as a Windows path

TAG=smell-risk-capstone
KEY_NAME=smell-risk-ec2
KEY_FILE="$HOME/.ssh/smell-risk-ec2.pem"
GROUP_NAME=smell-risk-sg
INSTANCE_TYPE=t3.small
REGION="${AWS_REGION:-$(aws configure get region || true)}"
export AWS_REGION="${REGION:-ap-south-1}" AWS_PAGER=""

tags() { echo "ResourceType=$1,Tags=[{Key=Project,Value=$TAG},{Key=Name,Value=smell-risk}]"; }
ec2() { aws ec2 "$@" --region "$AWS_REGION" --output text | tr -d '\r'; }
log() { echo "$*" >&2; }

log "Region $AWS_REGION"

# --- Key pair ---
key="$(ec2 describe-key-pairs --filters "Name=key-name,Values=$KEY_NAME" "Name=tag:Project,Values=$TAG" --query 'KeyPairs[0].KeyName')"
if [[ "$key" == "$KEY_NAME" ]]; then
  [[ -f "$KEY_FILE" ]] || { log "Key pair $KEY_NAME exists in AWS, but $KEY_FILE is missing here. Copy it from where it was created."; exit 1; }
  log "Key pair: reusing $KEY_NAME"
else
  [[ ! -e "$KEY_FILE" ]] || { log "$KEY_FILE exists, but the key pair does not. Not overwriting it."; exit 1; }
  mkdir -p "$HOME/.ssh"
  (umask 077; ec2 create-key-pair --key-name "$KEY_NAME" --key-type ed25519 \
    --tag-specifications "$(tags key-pair)" --query KeyMaterial > "$KEY_FILE")
  chmod 400 "$KEY_FILE"
  log "Key pair: created $KEY_NAME"
fi

# --- Security group: SSH from this machine only, HTTP from anywhere, nothing else ---
group="$(ec2 describe-security-groups --filters "Name=group-name,Values=$GROUP_NAME" "Name=tag:Project,Values=$TAG" --query 'SecurityGroups[0].GroupId')"
if [[ "$group" != sg-* ]]; then
  vpc="$(ec2 describe-vpcs --filters Name=is-default,Values=true --query 'Vpcs[0].VpcId')"
  [[ "$vpc" == vpc-* ]] || { log "Region $AWS_REGION has no default VPC"; exit 1; }
  group="$(ec2 create-security-group --group-name "$GROUP_NAME" --description "Smell Risk: SSH from owner, HTTP from anywhere" \
    --vpc-id "$vpc" --tag-specifications "$(tags security-group)" --query GroupId)"
  ec2 authorize-security-group-ingress --group-id "$group" --ip-permissions \
    'IpProtocol=tcp,FromPort=80,ToPort=80,IpRanges=[{CidrIp=0.0.0.0/0}],Ipv6Ranges=[{CidrIpv6=::/0}]' >/dev/null
  log "Security group: created $group"
else
  log "Security group: reusing $group"
fi

# Keep exactly one SSH rule, for the current address of this machine.
my_ip="$(curl -sSf -m 10 https://checkip.amazonaws.com | tr -d '\r\n')"
[[ "$my_ip" =~ ^[0-9]+(\.[0-9]+){3}$ ]] || { log "Could not find the public IPv4 address of this machine"; exit 1; }
found=no
for cidr in $(ec2 describe-security-groups --group-ids "$group" --query 'SecurityGroups[0].IpPermissions[?FromPort==`22`].IpRanges[].CidrIp'); do
  [[ "$cidr" != None ]] || continue
  if [[ "$cidr" == "$my_ip/32" ]]; then found=yes; continue; fi
  ec2 revoke-security-group-ingress --group-id "$group" --protocol tcp --port 22 --cidr "$cidr" >/dev/null
  log "SSH: removed an old address"
done
if [[ "$found" == no ]]; then
  ec2 authorize-security-group-ingress --group-id "$group" --protocol tcp --port 22 --cidr "$my_ip/32" >/dev/null
  log "SSH: allowed from this machine"
fi

# --- Instance ---
instance="$(ec2 describe-instances --filters "Name=tag:Project,Values=$TAG" \
  'Name=instance-state-name,Values=pending,running,stopping,stopped' --query 'Reservations[].Instances[].InstanceId | [0]')"
if [[ "$instance" != i-* ]]; then
  ami="$(aws ssm get-parameter --region "$AWS_REGION" --output text --query Parameter.Value \
    --name /aws/service/canonical/ubuntu/server/24.04/stable/current/amd64/hvm/ebs-gp3/ami-id | tr -d '\r')"
  # Standard credits: a busy t3 slows down instead of adding charges. IMDSv2 only.
  instance="$(ec2 run-instances --image-id "$ami" --instance-type "$INSTANCE_TYPE" --count 1 \
    --key-name "$KEY_NAME" --security-group-ids "$group" \
    --block-device-mappings 'DeviceName=/dev/sda1,Ebs={VolumeSize=20,VolumeType=gp3,DeleteOnTermination=true}' \
    --credit-specification CpuCredits=standard \
    --metadata-options HttpTokens=required,HttpEndpoint=enabled \
    --tag-specifications "$(tags instance)" "$(tags volume)" --query 'Instances[0].InstanceId')"
  log "Instance: created $instance ($INSTANCE_TYPE, Ubuntu 24.04, 20 GB gp3)"
else
  log "Instance: reusing $instance"
  if [[ "$(ec2 describe-instances --instance-ids "$instance" --query 'Reservations[0].Instances[0].State.Name')" != running ]]; then
    aws ec2 wait instance-stopped --region "$AWS_REGION" --instance-ids "$instance" 2>/dev/null || true
    ec2 start-instances --instance-ids "$instance" >/dev/null
    log "Instance: started it again"
  fi
fi

log "Waiting until the instance is ready (a few minutes after a first start)..."
aws ec2 wait instance-status-ok --region "$AWS_REGION" --instance-ids "$instance"
ec2 describe-instances --instance-ids "$instance" --query 'Reservations[0].Instances[0].PublicDnsName'
