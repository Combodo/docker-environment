#!/bin/sh
# Reports the result of the last restart started by restart_environment.sh:
# - first line: "none", "running" or "exited <exit code>",
# - next lines: the end of the Compose output.
set -eu

JOB_NAME=docker_environment_restart
OUTPUT_LINES=40

if ! job_state=$(docker inspect --format '{{.State.Status}} {{.State.ExitCode}}' "$JOB_NAME" 2>/dev/null); then
	echo "none"
	exit 0
fi

case "$job_state" in
	"exited "*) echo "$job_state" ;;
	*) echo "running" ;;
esac
docker logs --tail "$OUTPUT_LINES" "$JOB_NAME" 2>&1
