#!/usr/bin/env bash
# Push the current branch, open a pull request, wait for its checks and merge it with a merge commit.
# Usage: scripts/phase-pr.sh "<title>" <body-file>
set -euo pipefail

title="$1"; body="$2"
branch="$(git branch --show-current)"
[[ "$branch" != main ]] || { echo "Run this on a phase branch, not on main"; exit 1; }

git push -q -u origin "$branch" 2>&1 | grep -v "^remote" || true
gh pr view --json number >/dev/null 2>&1 || gh pr create --base main --title "$title" --body-file "$body"

# GitHub needs a moment to register the checks after a push.
for _ in $(seq 12); do
  [[ "$(gh pr checks --json name --jq length 2>/dev/null || echo 0)" -gt 0 ]] && break
  sleep 5
done
gh pr checks --watch --fail-fast --interval 10 >/dev/null || { gh pr checks; exit 1; }
gh pr checks
gh pr merge --merge --delete-branch
git switch -q main
git pull -q >/dev/null
git log --oneline -1
