#!/bin/sh
# Restarts the Docker environment (docker compose --env-file .env.local up -d), as asked from the dashboard.
# With --force-recreate, every container is recreated, even when its configuration didn't change (e.g. to apply a change of
# a file of conf/, which Compose doesn't detect).
#
# The command runs in a detached one-off container, outside the Compose project: Compose may recreate any container of the
# project, this one or the PHP container serving the dashboard included, which would otherwise stop the command halfway.
# The one-off container is named JOB_NAME and kept once ended, so that restart_environment_status.sh can report its result.
set -eu

JOB_NAME=docker_environment_restart
ENV_FILE_NAME=.env.local
# Leaves the dashboard time to receive the answer before Compose recreates its container
START_DELAY_SECONDS=2
# Docker Compose plugin, shared with the one-off container (named volume declared in docker-compose.yml)
COMPOSE_PLUGINS_VOLUME=docker_environment_webhook_compose_plugins
COMPOSE_PLUGINS_FOLDER=/root/.docker/cli-plugins
COMPOSE_RELEASES_URL=https://github.com/docker/compose/releases/download

fail() {
	echo "$1"
	exit 1
}

case "${1:-}" in
	"") force_option="" ;;
	--force-recreate) force_option="--force-recreate" ;;
	*) fail "Unknown option: $1" ;;
esac

# Installs the given Docker Compose version, unless already installed: another version than the host's would compute other
# configuration hashes, and recreate every container even when nothing changed
install_compose() {
	version="$1"
	if [ "$(docker compose version --short 2>/dev/null || true)" = "$version" ]; then
		return 0
	fi

	asset="docker-compose-linux-$(uname -m)"
	download="$COMPOSE_PLUGINS_FOLDER/docker-compose.download"
	expected_checksum=$(curl -fsSL "$COMPOSE_RELEASES_URL/v$version/$asset.sha256" | cut -d ' ' -f 1) \
		|| fail "Couldn't download the checksum of Docker Compose $version, check the Internet access of the webhook container."
	curl -fsSL -o "$download" "$COMPOSE_RELEASES_URL/v$version/$asset" \
		|| fail "Couldn't download Docker Compose $version, check the Internet access of the webhook container."
	if [ "$(sha256sum "$download" | cut -d ' ' -f 1)" != "$expected_checksum" ]; then
		rm -f "$download"
		fail "The downloaded Docker Compose $version doesn't match its checksum, try again."
	fi
	chmod +x "$download"
	mv "$download" "$COMPOSE_PLUGINS_FOLDER/docker-compose" || fail "Couldn't install Docker Compose $version."
}

job_status=$(docker inspect --format '{{.State.Status}}' "$JOB_NAME" 2>/dev/null || true)
if [ "$job_status" = "running" ] || [ "$job_status" = "created" ]; then
	fail "A restart is already in progress, wait for it to end."
fi

# Compose labels of this container, set by the host's Docker Compose:
# - the project folder, as Compose resolves relative paths (./conf, ./html...) from it and the Docker daemon then mounts them
#   from the host, so the one-off container must see the project at the same path as the host,
# - the Compose version.
self=$(hostname)
labels=$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.version"}}|{{.Image}}' "$self") \
	|| fail "Couldn't find the webhook container ($self)."
project_folder=${labels%%|*}
compose_version=${labels#*|}
compose_version=${compose_version%%|*}
image=${labels##*|}
if [ -z "$project_folder" ] || [ -z "$compose_version" ]; then
	fail "The webhook container wasn't started by Docker Compose, the project folder is unknown."
fi

install_compose "$compose_version"

if [ -n "$job_status" ]; then
	docker rm "$JOB_NAME" >/dev/null || fail "Couldn't remove the previous restart container ($JOB_NAME)."
fi

docker run --detach --name "$JOB_NAME" \
	--label "com.combodo.docker-environment.job=restart" \
	--volume /var/run/docker.sock:/var/run/docker.sock \
	--volume "$COMPOSE_PLUGINS_VOLUME:$COMPOSE_PLUGINS_FOLDER:ro" \
	--volume "$project_folder:$project_folder" \
	--workdir "$project_folder" \
	--entrypoint /bin/sh \
	"$image" \
	-c 'sleep "$1" && shift && exec "$@"' sh "$START_DELAY_SECONDS" \
	docker compose --project-directory "$project_folder" --env-file "$project_folder/$ENV_FILE_NAME" up --detach ${force_option:+"$force_option"} \
	>/dev/null || fail "Couldn't start the restart container ($JOB_NAME)."

echo "Restart started."
