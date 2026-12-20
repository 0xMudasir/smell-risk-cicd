# Owner actions

Things only you can do. Item 1 is the only one the capstone still needs.

| # | Action | Needed? |
|---|---|---|
| 1 | Give this machine access to AWS, so the app can go live on EC2. See below | **yes** |
| 2 | Stop or terminate the EC2 instance after grading. See below | yes, once it runs |
| 3 | Delete the empty file `C:\Windows\Temp\x`. A mistyped command created it during C2, and the rules forbid deleting files outside the repo | optional |
| 4 | Take a screenshot of the red and green checks on [pull request #8](https://github.com/0xMudasir/smell-risk-cicd/pull/8), the failure demo | optional |
| 5 | Take screenshots of the live site on EC2, once it runs | optional |
| 6 | Upload `docs/paper/overleaf-upload.zip` to Overleaf (New project, Upload project). It is on this machine only. If the figures time out there, use the committed `docs/paper/paper.pdf` | optional |
| 7 | Before submitting the paper, add what only the authors know. See below | before submission |

## 1. AWS access

1. Install the AWS CLI, then open a new terminal: `winget install Amazon.AWSCLI`
2. In the AWS console, create an access key for an IAM user with the policies `AmazonEC2FullAccess` and
   `AmazonSSMReadOnlyAccess`. Do not use the root account's key.
3. Run `aws configure`. Enter the key there, the region (for example `ap-south-1`) and `json`.
   Never paste the key into a chat or a file in this repository.
4. Check it with `aws sts get-caller-identity`, then say "AWS is ready". The rest of C6 is automatic.

## 2. Stop or remove the EC2 instance

**A running instance costs money every hour**, and so do its disk and its public IPv4 address. Set a billing alarm in
the AWS console.

Find the instance:

```bash
aws ec2 describe-instances --filters Name=tag:Project,Values=smell-risk-capstone --query "Reservations[].Instances[].[InstanceId,State.Name,PublicDnsName]" --output table
```

Pause it. The disk is still billed, and the public address changes at the next start:

```bash
aws ec2 stop-instances --instance-ids <instance-id>
```

Remove everything for good. This deletes the server and its prediction history:

```bash
aws ec2 terminate-instances --instance-ids <instance-id>
aws ec2 wait instance-terminated --instance-ids <instance-id>
aws ec2 delete-security-group --group-name smell-risk-sg
aws ec2 delete-key-pair --key-name smell-risk-ec2
```

## 7. Before submitting the paper

- Ali Javeed Pirzada's affiliation, and an email address for the corresponding author.
- The journal's statements: author contributions, competing interests, funding, and the use of AI tools. Elsevier asks
  authors to declare AI assistance in writing.
- More related work from after 2018. The paragraph on quality gates has no citation yet.
