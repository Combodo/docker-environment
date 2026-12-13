🔙 [Back to readme page](../../readme.md)
# Known gaps

Known differences between the requirements described in [AGENTS.md](../../AGENTS.md) and what the environment actually does. This page is mostly for contributors and AI agents; when a gap has a visible symptom, it is also explained for users in the [troubleshooting](troubleshooting.md) page.

- **Before changing a feature**, read its gaps below: don't make them worse.
- **Don't block an unrelated change** because of them: each one is to fix in its own pull request.
- **A change that fixes a gap removes it** from this page; a mismatch found between AGENTS.md / REVIEW.md and the code is added here if it isn't fixed right away.

## Web servers

- **nginx automatic mode falls back silently to `php82`** without the `X-PHP-Version` header, while the rule is to fail rather than run a PHP version the user didn't choose (see [AGENTS.md](../../AGENTS.md#web-servers-and-entry-points)). Left as is for now.
- **Apache automatic mode fails with an unclear error** without the header: `500` after about 8 s with `DNS lookup failure for: php`, instead of a message saying that the header is missing. Accepted as is. User side: [troubleshooting](troubleshooting.md#dns-lookup-failure-for-php).

## Configuration

- **Some variables have no default in `docker-compose.yml`**, contrary to the [configuration model](../../AGENTS.md#configuration-model): `CONF_FOLDER`, `DATA_FOLDER`, `HTML_FOLDER`, `DB_ROOT_PASSWORD`, `COMBODO_SMTP_TEST_PASSWORD`, `MAILPIT_FORWARD_USER`, `MAILPIT_RELAY_MATCHING`, `PHP_COVERAGE_OUTPUT_FOLDER`, `PHP_PROFILE_OUTPUT_FOLDER`, `WEB_SVN_USERNAME`, `WEB_SVN_PASSWORD` and `WEB_SVN_REPOSITORY`. An `.env.local` older than one of them gets an empty value (wrong mount path, empty password...) only when `docker compose up` is run without `auto-update.sh`, which adds the missing variables first. Accepted as is; new variables still get a default.

## Script Server

- **STOP on the CRON runner after the CRON has already ended** exits silently with code `1` instead of saying that the process couldn't be found: `pgrep` finds nothing and `set -e` stops the cleanup. Low priority, accepted as is for now.
- **The deploy runner drops the database through `bash -c`**, with `db_host` used as container and client name (a value with a port or an IP fails) and the database name unquoted (a name such as `itop-dev` fails), after the files are replaced. Low priority, accepted as is for now.

\
\
🔙 [Back to readme page](../../readme.md)
