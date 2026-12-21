# Owner actions

Things only you can do. The capstone itself is complete; item 2 matters for cost.

| # | Action | Needed? |
|---|---|---|
| 1 | Done: AWS access works. Optionally fix the saved region, which reads "Pakistan": `aws configure set region ap-south-1` | optional |
| 2 | **Stop or terminate the EC2 instance after grading.** It is billed by the hour. See below | **yes** |
| 3 | Delete the empty file `C:\Windows\Temp\x`. A mistyped command created it during C2, and the rules forbid deleting files outside the repo | optional |
| 4 | Take a screenshot of the red and green checks on [pull request #8](https://github.com/0xMudasir/smell-risk-cicd/pull/8), the failure demo | optional |
| 5 | Take screenshots of the live site, http://ec2-13-126-11-53.ap-south-1.compute.amazonaws.com | optional |
| 6 | Upload `docs/paper/overleaf-upload.zip` to Overleaf (New project, Upload project). It is on this machine only. If the figures time out there, use the committed `docs/paper/paper.pdf` | optional |
| 7 | Before submitting the paper, add what only the authors know. See below | before submission |

## 1. AWS region

`aws configure` saved the region as "Pakistan", which AWS does not know. The scripts work around it, but a plain `aws`
command in your terminal fails until you run `aws configure set region ap-south-1`.

## 2. Stop or remove the EC2 instance

**A running instance costs money every hour**, and so do its disk and its public IPv4 address. Set a billing alarm in
the AWS console.

Find the instance (instance ID `i-0a0870b9a650b47ab`, region `ap-south-1`):

```bash
aws --region ap-south-1 ec2 describe-instances --filters Name=tag:Project,Values=smell-risk-capstone --query "Reservations[].Instances[].[InstanceId,State.Name,PublicDnsName]" --output table
```

Pause it. The disk is still billed, and the public address changes at the next start:

```bash
aws --region ap-south-1 ec2 stop-instances --instance-ids <instance-id>
```

Remove everything for good. This deletes the server and its prediction history:

```bash
aws --region ap-south-1 ec2 terminate-instances --instance-ids <instance-id>
aws --region ap-south-1 ec2 wait instance-terminated --instance-ids <instance-id>
aws --region ap-south-1 ec2 delete-security-group --group-name smell-risk-sg
aws --region ap-south-1 ec2 delete-key-pair --key-name smell-risk-ec2
```

## 7. Before submitting the paper

- Ali Javeed Pirzada's affiliation, and an email address for the corresponding author.
- The journal's statements: author contributions, competing interests, funding, and the use of AI tools. Elsevier asks
  authors to declare AI assistance in writing.
- More related work from after 2018. The paragraph on quality gates has no citation yet.
