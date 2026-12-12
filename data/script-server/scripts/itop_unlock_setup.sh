#!/bin/bash

set -euo pipefail

# Color variables
COLOR_DEFAULT='\033[0m'
COLOR_SUCCESS='\033[0;32m'
COLOR_ERROR='\033[0;31m'
COLOR_WARNING='\033[1;33m'
COLOR_INFO='\033[0;34m'

# Default parameters values
ITOP_INSTANCE_REL_PATH=""

print_default() {
  echo -e "${COLOR_DEFAULT}$1${COLOR_DEFAULT}"
}
print_success() {
  echo -e "${COLOR_SUCCESS}$1${COLOR_DEFAULT}"
}
print_error() {
  echo -e "${COLOR_ERROR}$1${COLOR_DEFAULT}"
}
print_warning() {
  echo -e "${COLOR_WARNING}$1${COLOR_DEFAULT}"
}
print_info() {
  echo -e "${COLOR_INFO}$1${COLOR_DEFAULT}"
}

# Parse arguments (handle both --arg=value and --arg value syntax)
while [[ $# -gt 0 ]]; do
  case "$1" in
    --itop-instance=*)
      ITOP_INSTANCE_REL_PATH="${1#*=}"
      shift
      ;;
    --itop-instance)
      ITOP_INSTANCE_REL_PATH="$2"
      shift 2
      ;;
    *)
      echo "❌ Unknown argument: $1"
      exit 1
      ;;
  esac
done

# Check parameters consistency
if [[ -z "${ITOP_INSTANCE_REL_PATH}" ]]; then
  print_error "Some required parameters are missing, make sure to pass --itop-instance."
  exit 1
fi

# Refine parameters
# - Build absolute path to iTop instance on script-server container
ITOP_INSTANCE_LOCAL_ABS_PATH="/host_html/${ITOP_INSTANCE_REL_PATH}"
# - Build absolute path to iTop instance on PHP and webserver containers, only to display it as users know it
#   Important: `/var/www/html/` is the webserver root path inside the PHP and webserver Docker containers
ITOP_INSTANCE_REMOTE_ABS_PATH="/var/www/html/${ITOP_INSTANCE_REL_PATH}"
# - Build absolute path to iTop configuration file (both local and remote)
ITOP_CONF_LOCAL_ABS_PATH="${ITOP_INSTANCE_LOCAL_ABS_PATH}/conf/production/config-itop.php"
ITOP_CONF_REMOTE_ABS_PATH="${ITOP_INSTANCE_REMOTE_ABS_PATH}/conf/production/config-itop.php"

# Display parameters before execution
print_default "About to unlock iTop setup with the following parameters:"
print_default "- iTop instance: ${ITOP_INSTANCE_REL_PATH} (=> ${ITOP_INSTANCE_REMOTE_ABS_PATH} in PHP and webserver containers)"
print_default "- iTop environment: production"
print_default ""

# Check if config file exists locally to determine if it exists remotely
if [[ ! -f "${ITOP_CONF_LOCAL_ABS_PATH}" ]]; then
  print_error "iTop conf. file could not be found in ${ITOP_CONF_REMOTE_ABS_PATH}"
  exit 1
else
   print_default "iTop conf. file found: ${ITOP_CONF_REMOTE_ABS_PATH}"
fi

# Make the configuration file writable again for its owner (the host user, which is also the user of the PHP containers)
# Note: Done directly in this container, which runs as root and has the HTML folder mounted writable, so it works whichever web server
#       is enabled (Apache, nginx or both) and without any of them running
print_default "Making iTop conf. file writable..."
if ! chmod ug+w -- "${ITOP_CONF_LOCAL_ABS_PATH}"; then
  print_error "Error while making the iTop conf. file writable (${ITOP_CONF_REMOTE_ABS_PATH}), the setup is still locked."
  exit 1
fi
print_default ""

print_success "iTop setup unlocked successfully"
