🔙 [Back to readme page](../../readme.md)
# Known gaps

Known differences between the requirements described in [AGENTS.md](../../AGENTS.md) and what the environment actually does. This page is mostly for contributors and AI agents; when a gap has a visible symptom, it is also explained for users in the [troubleshooting](troubleshooting.md) page.

- **Before changing a feature**, read its gaps below: don't make them worse.
- **Don't block an unrelated change** because of them: each one is to fix in its own pull request.
- **A change that fixes a gap removes it** from this page; a mismatch found between AGENTS.md / REVIEW.md and the code is added here if it isn't fixed right away.

## Web servers

- **Apache automatic mode has no fallback without the `X-PHP-Version` header**: it answers `500` after about 4 s (`DNS lookup failure for: php`), where nginx falls back to `php82`. User side: [troubleshooting](troubleshooting.md#dns-lookup-failure-for-php).

## Configuration

- **`SCRIPT_SERVER_PORT` defaults to `5000` in `docker-compose.yml` but to `8090` in `.env`.**
- **`WEB_SVN_PORT` is used by `docker-compose.yml` but missing from `.env`**, so users don't see it and `auto-update.sh` never adds it to their `.env.local`.

## Script Server

- **`itop_run_cron.json` doesn't offer PHP 8.5.**
- **`itop_unlock_setup.sh` runs its command in the `apache` container**, so it fails when only nginx is enabled.
- **`itop_run_cron.sh` and `itop_unlock_setup.sh` build their command in a string run through `bash -c`**, and don't validate the instance path they receive (see the [shared script requirements](../../AGENTS.md#requirements-shared-by-all-scripts)). For example, a CRON password with a space or a `$` is mangled.
- **Instances deployed by the deploy runner at its default path aren't listed by the other runners**: `macros/list_itop_instance_with_valid_cron.sh` only finds instance folders at most 2 levels below `html/` (e.g. `itop/dev-develop`), while the deploy runner uses `itop/core-branches/<branch>` by default. The runner descriptions mention a "scan max depth" setting that doesn't exist.
- **The deploy runner drops the database through `bash -c`**, with `db_host` used as container and client name (a value with a port or an IP fails) and the database name unquoted (a name such as `itop-dev` fails), after the files are replaced. Low priority, accepted as is for now.

\
\
🔙 [Back to readme page](../../readme.md)
