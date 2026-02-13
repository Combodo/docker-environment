#!/bin/bash

set -euo pipefail

# Combodo/iTop repository URL
GIT_REPOSITORY_URL="https://github.com/Combodo/iTop.git"

# List remote branches, cleanup their names and return them
git ls-remote --heads "$GIT_REPOSITORY_URL" \
  | awk '{print $2}' \
  | sed 's|refs/heads/||g'
