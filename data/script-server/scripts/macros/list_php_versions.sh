#!/bin/bash

set -euo pipefail

# List the PHP versions of the running PHP containers (`php7.4`, `php8.5`...), as shown to the user (`PHP 7.4`, `PHP 8.5`...)
# - A new PHP version appears by itself as soon as its container runs, no list to maintain
# - `sort -V` sorts versions by number, so `PHP 10.0` would come after `PHP 8.5`
docker ps --format '{{.Names}}' \
  | grep -E '^php[0-9]+\.[0-9]+$' \
  | sed 's/^php/PHP /' \
  | sort -V
