#!/bin/bash

set -euo pipefail

# List the iTop instances of the HTML folder (folders with a `webservices/cron.php` file), relative to it (e.g. `itop/core-branches/feature/x`)
# - Instances are searched up to `SCRIPT_SERVER_ITOP_INSTANCES_DISCOVERY_MAX_DEPTH` levels below the HTML folder (set in `.env.local`, 6 by default),
#   which must cover the default path of the deploy runner (`itop/core-branches/<branch>`, Combodo's branch names having at most one `/`)
# - The search doesn't go inside an instance, as it never contains another one, which saves most of the time
#   (the time left comes from the folders that aren't instances, which are searched down to the maximum depth)
# - `*/` skips hidden folders (e.g. `.git`), and `nullglob` makes a folder without subfolder expand to nothing
MAX_DEPTH="${SCRIPT_SERVER_ITOP_INSTANCES_DISCOVERY_MAX_DEPTH:-6}"
shopt -s nullglob

search_instances() {
  local FOLDER="$1"
  local DEPTH="$2"
  local SUBFOLDER

  for SUBFOLDER in "${FOLDER}"/*/; do
    SUBFOLDER="${SUBFOLDER%/}"
    if [[ -f "${SUBFOLDER}/webservices/cron.php" ]]; then
      echo "${SUBFOLDER#/host_html/}"
    elif (( DEPTH < MAX_DEPTH )); then
      search_instances "${SUBFOLDER}" $((DEPTH + 1))
    fi
  done
}

search_instances /host_html 1 | sort
