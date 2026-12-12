#!/bin/bash

set -euo pipefail

# Color variables
COLOR_DEFAULT='\033[0m'
COLOR_SUCCESS='\033[0;32m'
COLOR_ERROR='\033[0;31m'
COLOR_WARNING='\033[1;33m'
COLOR_INFO='\033[0;34m'

# Official iTop repository, the only source of deployed code
ITOP_REPOSITORY_URL="https://github.com/Combodo/iTop.git"

# HTML folder root paths
# - On the script-server container
HTML_FOLDER_LOCAL_ABS_PATH="/host_html"
# - On the webserver container (`/var/www/html/` is the webserver root path inside the `apache` Docker containers)
HTML_FOLDER_REMOTE_ABS_PATH="/var/www/html"

# Script variables
ITOP_CONFIG_FILE_ABS_PATH=""
ITOP_DB_HOST=""
ITOP_DB_NAME=""
IS_DEPLOYMENT_FOLDER_EMPTY=false
IS_DEPLOYMENT_FOLDER_CONTAINING_ITOP=false
IS_DEPLOYMENT_FOLDER_ITOP_GIT_CLONE=false
TMP_GIT_CLONE_FOLDER_ABS_FOLDER=""

# Default parameters values
ITOP_CORE_BRANCH=""
ITOP_DEPLOYMENT_PATH=""
DELETE_EXISTING_FILES=false
DELETE_EXISTING_DB=false

print_default() {
  echo -e "${COLOR_DEFAULT}$1${COLOR_DEFAULT}"
}
print_inline_default() {
  echo -n -e "${COLOR_DEFAULT}$1${COLOR_DEFAULT}"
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
print_inline_warning() {
  echo -n -e "${COLOR_WARNING}$1${COLOR_DEFAULT}"
}
print_info() {
  echo -e "${COLOR_INFO}$1${COLOR_DEFAULT}"
}

clear_dir_contents() {
  local target_dir="$1"
  # Safety net, independent from the path validation above: the target must be strictly inside the HTML folder
  # (the trailing `/` in the pattern rejects the HTML folder itself, an empty value or any other location)
  if [[ -z "${target_dir}" || "${target_dir}" != "${HTML_FOLDER_LOCAL_ABS_PATH}/"* ]]; then
    print_error "Refusing to delete the contents of '${target_dir}', it is not a subfolder of the HTML folder."
    return 1
  fi
  # Remove all contents, including dotfiles, but not the folder itself
  # Note: This is the last command so its exit status is the function one, as `set -e` is ignored when called from an `if`
  find "${target_dir}" -mindepth 1 -delete
}

# Parse arguments (handle both --arg=value and --arg value syntax)
while [[ $# -gt 0 ]]; do
  case "$1" in
    --itop-core-branch=*)
      ITOP_CORE_BRANCH="${1#*=}"
      shift
      ;;
    --itop-core-branch)
      ITOP_CORE_BRANCH="$2"
      shift 2
      ;;
    --itop-deployment-path=*)
      ITOP_DEPLOYMENT_PATH="${1#*=}"
      shift
      ;;
    --itop-deployment-path)
      ITOP_DEPLOYMENT_PATH="$2"
      shift 2
      ;;
    --delete-existing-files)
      DELETE_EXISTING_FILES=true
      shift
      ;;
    --delete-existing-db)
      DELETE_EXISTING_DB=true
      shift
      ;;
    *)
      print_error "❌ Unknown argument: $1"
      exit 1
      ;;
  esac
done

# Check parameters consistency
if [[ -z "$ITOP_CORE_BRANCH" ]]; then
  print_error "The --itop-core-branch parameter is missing, make sure to pass which Git branch you want to deploy."
  exit 1
fi

# Refine parameters
# - Map deployment path to branch name if not explicitly set
if [[ -z "$ITOP_DEPLOYMENT_PATH" ]]; then
  ITOP_DEPLOYMENT_PATH="itop/core-branches/${ITOP_CORE_BRANCH}"
fi
# - Ensure the deployment path stays inside the HTML folder, as files may be deleted from it
#   Raw value check: relative path, no parent folder reference, no control character (e.g. line break) nor backslash
#   - `== /*`: starts with a slash, so it is absolute
#   - `"/${...}/" == *"/../"*`: contains a `..` segment (the added slashes also catch it at the very start or end)
#   - `*[[:cntrl:]\\]*`: contains a control character or a backslash
if [[ "${ITOP_DEPLOYMENT_PATH}" == /* || "/${ITOP_DEPLOYMENT_PATH}/" == *"/../"* || "${ITOP_DEPLOYMENT_PATH}" == *[[:cntrl:]\\]* ]]; then
  print_error "Invalid deployment path '${ITOP_DEPLOYMENT_PATH}': it must be relative to the HTML folder, must not contain '..', control characters nor backslashes."
  exit 1
fi
#   Canonical check: resolves symlinks and redundant segments (`.`, `//`), the result must be a strict subfolder of the HTML folder
#   (`-m` accepts a folder that doesn't exist yet; the trailing `/` in the pattern rejects the HTML folder itself)
ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH=$(realpath -m -- "${HTML_FOLDER_LOCAL_ABS_PATH}/${ITOP_DEPLOYMENT_PATH}")
if [[ "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}" != "${HTML_FOLDER_LOCAL_ABS_PATH}/"* ]]; then
  print_error "Invalid deployment path '${ITOP_DEPLOYMENT_PATH}': it must be a subfolder of the HTML folder, not the HTML folder itself nor something outside of it."
  exit 1
fi
# - Use the canonical relative path from now on, both container paths derive from it
#   (`${VAR#prefix}` removes the prefix from the start of the value, here `/host_html/`, e.g. `/host_html/itop/x` => `itop/x`)
ITOP_DEPLOYMENT_PATH="${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH#"${HTML_FOLDER_LOCAL_ABS_PATH}/"}"
ITOP_DEPLOYMENT_FOLDER_REMOTE_ABS_PATH="${HTML_FOLDER_REMOTE_ABS_PATH}/${ITOP_DEPLOYMENT_PATH}"
# - Convert from boolean to integer (true => 1, false => 0)
DELETE_EXISTING_FILES_AS_INT=$([[ "${DELETE_EXISTING_FILES}" == true ]] && echo 1 || echo 0)
DELETE_EXISTING_DB_AS_INT=$([[ "${DELETE_EXISTING_DB}" == true ]] && echo 1 || echo 0)

# Display parameters before execution
print_default "About to deploy iTop core branch with the following parameters:"
print_default "- iTop core branch: ${ITOP_CORE_BRANCH}"
print_default "- Deployment path: ${ITOP_DEPLOYMENT_PATH} (=> ${ITOP_DEPLOYMENT_FOLDER_REMOTE_ABS_PATH} in webserver container)"
print_default "- Delete existing files: ${DELETE_EXISTING_FILES} (=> ${DELETE_EXISTING_FILES_AS_INT})"
print_default "- Delete existing DB: ${DELETE_EXISTING_DB} (=> ${DELETE_EXISTING_DB_AS_INT})"
print_default ""

# Step 1
print_default "+----------------------------------------+"
print_default "| Step 1/4 Check deployment folder state |"
print_default "+----------------------------------------+"

# Check if deployment folder is empty or not
if [ ! -d "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}" ]; then
  print_success "Deployment folder (${ITOP_DEPLOYMENT_FOLDER_REMOTE_ABS_PATH}) doesn't exist, it will be created."
  IS_DEPLOYMENT_FOLDER_EMPTY=true
else
  print_default "Deployment folder (${ITOP_DEPLOYMENT_FOLDER_REMOTE_ABS_PATH}) already exists."
  IS_DEPLOYMENT_FOLDER_EMPTY=false

  # Check if deployment folder contains an iTop instance or not (by looking for iTop config file)
  print_default ""
  print_default "Checking if iTop configuration file exists..."
  ITOP_CONFIG_FILE_ABS_PATH="${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}/conf/production/config-itop.php"
  if [ ! -f "${ITOP_CONFIG_FILE_ABS_PATH}" ]; then
    print_success "iTop configuration file not found, assuming there is no iTop instance in this folder."
    IS_DEPLOYMENT_FOLDER_CONTAINING_ITOP=false
  else
    print_default "iTop configuration file found, assuming there is an iTop instance in this folder."
    IS_DEPLOYMENT_FOLDER_CONTAINING_ITOP=true

    # Retrieve DB name from iTop configuration file if it exists
    print_default ""
    print_default "Retrieving configured DB host & name..."

    ITOP_DB_HOST=$(grep -E "['\"]db_host['\"]\s*=>\s*['\"]" "${ITOP_CONFIG_FILE_ABS_PATH}" | sed -E "s/.*['\"]db_host['\"]\s*=>\s*['\"]([^'\"]*)['\"].*/\1/")
    if [ -n "${ITOP_DB_HOST}" ]; then
      print_default "iTop DB host found: ${ITOP_DB_HOST}"
    else
      print_warning "iTop DB host NOT found, weird!"
    fi

    ITOP_DB_NAME=$(grep -E "['\"]db_name['\"]\s*=>\s*['\"]" "${ITOP_CONFIG_FILE_ABS_PATH}" | sed -E "s/.*['\"]db_name['\"]\s*=>\s*['\"]([^'\"]*)['\"].*/\1/")
    if [ -n "${ITOP_DB_NAME}" ]; then
      print_default "iTop DB name found: ${ITOP_DB_NAME}"
    else
      print_warning "iTop DB name NOT found, weird!"
    fi

    # Check if deployment folder is already a Git clone of iTop repository
    print_default ""
    print_default "Checking if iTop instance is a Git clone..."
    if [ -d "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}/.git" ]; then
      print_default "iTop instance is a Git clone."
      IS_DEPLOYMENT_FOLDER_ITOP_GIT_CLONE=true
    else
      print_default "iTop instance is NOT a Git clone."
      IS_DEPLOYMENT_FOLDER_ITOP_GIT_CLONE=false
    fi
  fi
fi
print_default ""

# Ensure user is willing to continue if deployment folder is not empty, to avoid accidental overwriting of existing files
if [ "${IS_DEPLOYMENT_FOLDER_EMPTY}" = false ]; then
  print_inline_warning "The deployment folder is not empty, do you want to continue? (y/n) [n] "
  read -r continue_deployment_answer
  continue_deployment_answer=${continue_deployment_answer:-n}
  if [[ "${continue_deployment_answer}" != "y" ]]; then
    print_error "Deployment aborted."
    exit 1
  fi
  print_default ""

  # Ensure user is willing to delete the existing files, to avoid accidental data loss
  if [ "${DELETE_EXISTING_FILES}" = true ]; then
    if [ "${IS_DEPLOYMENT_FOLDER_CONTAINING_ITOP}" = true ]; then
      print_warning "You have chosen to delete the existing files which include:"
      print_warning "- Configuration from /conf folder"
      print_warning "- Extensions from /extensions and /data/xxx-modules folders"
      print_warning "- Customizations from /data/xxx.delta.xml files"
      print_warning "- Backups from /data/backups folder"
    else
      print_warning "You have chosen to delete the existing files of a folder that is NOT an iTop instance:"
    fi
    print_inline_warning "Do you want to continue? (y/n) [n] "

    read -r continue_files_deletion_answer
    continue_files_deletion_answer=${continue_files_deletion_answer:-n}
    if [[ "${continue_files_deletion_answer}" != "y" ]]; then
      print_error "Deployment aborted."
      exit 1
    fi
    print_default ""
  fi
fi

# Ensure user is willing to delete the existing database, to avoid accidental data loss
if [ "${DELETE_EXISTING_DB}" = true ]; then
  if [ "${IS_DEPLOYMENT_FOLDER_CONTAINING_ITOP}" = true ]; then
    print_inline_warning "You have chosen to delete the existing database, do you want to continue? (y/n) [n] "
    read -r continue_db_deletion_answer
    continue_db_deletion_answer=${continue_db_deletion_answer:-n}
    if [[ "${continue_db_deletion_answer}" != "y" ]]; then
      print_error "Deployment aborted."
      exit 1
    fi
  else
    print_warning "You have chosen to delete the existing database, but there is no iTop instance in the deployment folder. This option will be ignored."
  fi

fi
print_default ""

# Step 2
print_default "+-----------------------------------+"
print_default "| Step 2/4 Retrieve iTop core files |"
print_default "+-----------------------------------+"

# Only update current git clone if we don't need to delete files, otherwise we will do a fresh clone and move files afterwards to ensure it's really clean
if [ "${IS_DEPLOYMENT_FOLDER_ITOP_GIT_CLONE}" = true ] && [ "${DELETE_EXISTING_FILES}" = false ]; then
  print_default "Updating existing files from GitHub..."

  # Note: The branch is always fetched from the official repository URL (not from the clone remotes) and the local branch is forced to match it,
  #       so forks and local commits can't alter the deployed code.

  # Download the branch from the official repository, the result is available as `FETCH_HEAD` (the remotes of the clone are ignored)
  if ! git -c safe.directory="${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}" -C "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}" fetch "${ITOP_REPOSITORY_URL}" "refs/heads/${ITOP_CORE_BRANCH}"; then
    print_error "Error during git fetch of branch ${ITOP_CORE_BRANCH}, aborting deployment."
    exit 1
  fi

  # Point the local branch (`-B` creates or resets it) to the downloaded commit, and `--force` discards local changes of tracked files
  # (replaces the former `reset --hard` + `pull --rebase`, which would have kept local commits)
  if ! git -c safe.directory="${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}" -C "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}" checkout --force -B "${ITOP_CORE_BRANCH}" FETCH_HEAD; then
    print_error "Error during git checkout of branch ${ITOP_CORE_BRANCH}, aborting deployment."
    exit 1
  fi
  print_default "Files updated."
else
  # Clone repository to a temporary folder in order to prepare everything before swapping folders
  TMP_GIT_CLONE_FOLDER_ABS_FOLDER="/tmp/itop-core-branch-clone-$(date +%Y%m%d%H%M%S)"

  if ! git clone --branch "${ITOP_CORE_BRANCH}" "${ITOP_REPOSITORY_URL}" "${TMP_GIT_CLONE_FOLDER_ABS_FOLDER}"; then
    print_error "Git clone failed, aborting deployment."
    exit 1
  else
    print_success "Git clone successful."
  fi
  print_default ""

  # Empty / create deployment folder if necessary
  if [ -d "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}" ]; then
    if [ "${DELETE_EXISTING_FILES}" = true ]; then
      print_default "Deleting files from ${ITOP_DEPLOYMENT_FOLDER_REMOTE_ABS_PATH}..."
      if ! clear_dir_contents "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}"; then
        print_error "Error during deletion of existing files, aborting deployment."
        exit 1
      else
        print_default "Files deleted."
      fi
      print_default ""
    fi
  else
    print_default "Creating deployment folder ${ITOP_DEPLOYMENT_FOLDER_REMOTE_ABS_PATH}..."
    # Find the first folder of the path that doesn't exist yet (e.g. `itop/core-branches` for `itop/core-branches/feature/x` when only `itop` exists),
    # as `mkdir -p` creates it and its subfolders as this container's user (root)
    # (the loop stops at the latest on the HTML folder, which exists, as the deployment path is a strict subfolder of it)
    FIRST_CREATED_FOLDER_LOCAL_ABS_PATH="${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}"
    while [ ! -d "$(dirname -- "${FIRST_CREATED_FOLDER_LOCAL_ABS_PATH}")" ]; do
      FIRST_CREATED_FOLDER_LOCAL_ABS_PATH=$(dirname -- "${FIRST_CREATED_FOLDER_LOCAL_ABS_PATH}")
    done
    if ! mkdir -p -- "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}"; then
      print_error "Error during creation of deployment folder, aborting deployment."
      exit 1
    fi
    # Give the created folders back to the owner of the HTML folder right away, so they don't stay owned by root even if the deployment fails later
    # (the first created folder didn't exist before, so it only contains the folders just created; the deployment folder content is handled at the end)
    if ! chown -R --reference="${HTML_FOLDER_LOCAL_ABS_PATH}" -- "${FIRST_CREATED_FOLDER_LOCAL_ABS_PATH}"; then
      print_error "Error while giving the created folders back to the owner of the HTML folder, aborting deployment."
      exit 1
    fi
    print_default "Deployment folder created."
    print_default ""
  fi

  # Copy tmp files to deployment folder
  print_default "Moving files from temp folder to deployment folder..."
  if ! cp -rp "${TMP_GIT_CLONE_FOLDER_ABS_FOLDER}/." "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}/"; then
    print_error "Error during moving of temporary files to deployment folder, aborting deployment."
    exit 1
  else
    print_default "Files moved to deployment folder."
  fi
fi
print_default ""

# Drop database if necessary
if [ "${IS_DEPLOYMENT_FOLDER_CONTAINING_ITOP}" = true ] && [ "${DELETE_EXISTING_DB}" = true ] && [ -n "${ITOP_DB_HOST}" ] && [ -n "${ITOP_DB_NAME}" ]; then
  print_default "Dropping existing database \`${ITOP_DB_NAME}\` on host \`${ITOP_DB_HOST}\`..."
  print_default "(You'll be prompted for the database password)"

  # Build command line
  DB_CONTAINER_NAME=${ITOP_DB_HOST}
  DB_BINARY=${ITOP_DB_HOST}
  DB_COMMAND=$(cat <<EOF
  docker exec -i ${DB_CONTAINER_NAME} ${DB_BINARY} -u root -p -e "DROP DATABASE IF EXISTS ${ITOP_DB_NAME};"
EOF
  )

  if ! bash -c "${DB_COMMAND}" ; then
    print_error "Error during dropping of existing database, aborting deployment."
    exit 1
  else
    print_default "Database dropped."
  fi
fi
print_default ""

# Step 3
print_default "+------------------+"
print_default "| Step 3/4 Cleanup |"
print_default "+------------------+"

if [ -d "${TMP_GIT_CLONE_FOLDER_ABS_FOLDER}" ]; then
  print_default "Cleaning up temporary files..."
  rm -rf "${TMP_GIT_CLONE_FOLDER_ABS_FOLDER}"
  print_default ""
fi

# Step 4
print_default "+----------------------------+"
print_default "| Step 4/4 Prepare for setup |"
print_default "+----------------------------+"

# Set permissions back
# Note: Files were written by this container's user (root), give them back to the owner of the HTML folder, which is the host user.
#       It is also the user of the PHP and web server containers (their images remap it to `UID` / `GID`), so it works whichever web server
#       is enabled (Apache, nginx or both) and without any of them running.
#       (`-R` doesn't follow symbolic links, so nothing outside the deployment folder is changed)
print_default "Set permissions correctly..."
if ! chown -R --reference="${HTML_FOLDER_LOCAL_ABS_PATH}" -- "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}"; then
  print_error "Error while giving the files back to the owner of the HTML folder, iTop may not be able to write in ${ITOP_DEPLOYMENT_FOLDER_REMOTE_ABS_PATH}."
  exit 1
fi
print_default ""

# Unlock configuration file if it exists
if [ -f "${ITOP_CONFIG_FILE_ABS_PATH}" ]; then
  print_default "Unlocking iTop configuration file..."
  chmod -R ug+w "${ITOP_DEPLOYMENT_FOLDER_LOCAL_ABS_PATH}/conf"
  print_default ""
fi

if [ "${IS_DEPLOYMENT_FOLDER_CONTAINING_ITOP}" = true ]; then
  print_success "Deployment complete! You should now run a setup to update datamodel and reset caches."
else
  print_success "Deployment complete! You should now run a setup to finish installation."
fi
print_success "👉 https://localhost/${ITOP_DEPLOYMENT_PATH}/setup"
