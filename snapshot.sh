#!/usr/bin/env bash
# Read-only snapshot of each package's PR branch (git archive; never touches the repos' working trees).
# With CI=true: shallow-clone the branch from github.com/elgiborsolution instead of local clones.
set -euo pipefail
cd "$(dirname "$0")"; rm -rf pkgs; mkdir -p pkgs; : > pkgs/SHAS.txt
while read -r repo branch; do
  if [ -n "${CI:-}" ]; then
    git clone -q --depth 1 -b "${branch#origin/}" "https://github.com/elgiborsolution/$repo" pkgs/$repo
    echo "$repo $branch $(git -C pkgs/$repo rev-parse --short HEAD)" >> pkgs/SHAS.txt; rm -rf pkgs/$repo/.git; continue
  fi
  src=~/work/esol/$repo; ref=$branch
  git -C "$src" rev-parse -q --verify "$ref" >/dev/null || ref=origin/$branch
  mkdir -p pkgs/$repo; git -C "$src" archive "$ref" | tar -x -C pkgs/$repo
  echo "$repo $branch $(git -C "$src" rev-parse --short "$ref")" >> pkgs/SHAS.txt
done < packages.txt
cat pkgs/SHAS.txt
