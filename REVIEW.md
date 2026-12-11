# REVIEW.md

Guidelines to review a change to this repository, human or AI reviewer. They derive from the purpose and requirements of each feature described in [AGENTS.md](AGENTS.md): read it first.

Remember the context: this is a **local development environment, never used in production**. Review for what breaks users' installations, leaks a secret or defeats a feature's purpose, not for production hardening (see [Intentional dev-only choices](#intentional-dev-only-choices)).

## Blocking issues

A change must not be merged if it:

- **Commits a secret** or a real value: `.env` holds placeholders only; `.env.local`, `conf/` and `data/` content (except Script Server scripts) are never versioned.
- **Passes a secret to the dashboard**: `x-dashboard-env` only carries flags and ports, never `DB_ROOT_PASSWORD`, `COMBODO_SMTP_TEST_PASSWORD`, `WEB_SVN_PASSWORD` or the like.
- **Touches the users' applications**: in `html/`, only `index.php` and `phpinfo.php` belong to the environment.
- **Breaks an existing installation**, for example:
  - a new variable without a default in `docker-compose.yml` (`${VAR:-default}`) and in `.env`;
  - a renamed or removed variable still set in users' `.env.local`, without a fallback;
  - a configuration change made in `conf/` only, instead of `build/default_configuration/` (lost at the next update);
  - a change that requires users to edit `.env` or another tracked file;
  - a volume moved or removed so that `data/` (databases, mails, dumps, profiles) is lost or no longer used.
- **Makes the update procedure destructive** without asking first, or with an unsafe default answer.
- **Lets emails leave Mailpit automatically** to recipients the user didn't list in `MAILPIT_RELAY_MATCHING`.
- **Breaks PHP 7.4 compatibility** of the PHP code shipped in `html/`: no `match`, nullsafe operator `?->`, named arguments, union or `mixed` types, constructor promotion, enums, `readonly`, `never`, `str_contains()` / `str_starts_with()`... Check with `docker exec php7.4 php -l`.
- **Makes the dashboard depend on the network** (CDN, web fonts, analytics) or on a slow service (see below).

## Consistency checks

Most features are declared in several places. When a change touches one of them, check the others:

| The change touches | Also check |
|---|---|
| A feature or a behavior (added, removed or modified) | The matching section of `AGENTS.md` (purpose, requirements, checklists), and this file if it changes a check, a decision already made or a known gap |
| A PHP version | Compose service, Apache and nginx ports, `httpd-vhosts.conf` and `app.conf` blocks, `.env`, `x-dashboard-env`, browser extension `php_version_installed`, `itop_run_cron.json`, readme ([checklist](AGENTS.md#add-a-php-version)) |
| An entry point (port, virtual host, automatic mode) | **Both** `apache/httpd-vhosts.conf` and `nginx/app.conf`, the dashboard, the readme |
| A service | `ENABLE_*` flag and ports in `.env` and compose, `x-dashboard-env` and `html/index.php` if users reach it, readme ([checklist](AGENTS.md#add-a-service)) |
| A variable | Same name in compose, `.env` and, for the dashboard, `DOCKER_ENV_<same name>` in `x-dashboard-env` |
| A host port | It may be a port or `address:port`; the readme's default ports; no collision with `88` and `443` (automatic mode) |
| A service configuration | Lives in `build/default_configuration/`; `how_to.md` if users are expected to edit it |
| A shell script | LF line endings, executable bit, `\r` stripped when reading `.env` files |
| The documentation | English, links back to the readme, describes the new setting or procedure |

## Dashboard (`html/index.php`)

- Single file, PHP 7.4, no Composer dependency; JavaScript without a build step.
- **Offline**: no URL to another host; assets come from `addons/dashboard` through `?font=`.
- **Never slowed by a service**: no connection or DNS lookup to a service while rendering the page. Statuses are fetched by the browser, one request per service, through `?status=<host>:<port>`.
- **`?status=` accepts only the services shown on the page** (whitelist). It must not become a way to probe arbitrary hosts or ports from the Docker network.
- Every value printed goes through `escape()`, including values coming from environment variables and `$_SERVER`.
- Reads configuration only from `DOCKER_ENV_*` variables.
- Test the configurations it must reflect:
  - Apache only, nginx only, both with different ports (project tabs follow the server serving the page);
  - a custom port, and an address binding such as `127.0.0.1:81`;
  - access through `localhost` and through another host name or IP (WSL);
  - a new version port (for example `DOCKER_ENV_APACHE_PORT_86`) shown without code change;
  - no `DOCKER_ENV_*` variable at all (containers not recreated): projects still listed, notice shown;
  - a stopped service: page displays at once, the service ends up "down".
- Light, dark and system themes, the choice kept in the `docker_env_theme` cookie.
- Layout: no scrolling at about 1920×940, no horizontal scrolling down to 320 px.
- Accessibility: status given in text, not only by color; copy buttons report failures; interactive elements reachable with the keyboard.
- No PHP notice or warning (PHP displays them on the page) and no browser console error.

## Web servers

- Test with **Apache and nginx**, by version port and in automatic mode (`X-PHP-Version` header) on `88` and `443`.
- nginx automatic mode resolves `php$http_x_php_version` without a `resolver` thanks to the static `fastcgi_pass phpXX:9000` of each version block: removing one of those blocks requires adding a `resolver`.

## Script Server

- Scripts find iTop instances themselves and only offer PHP versions that exist.
- A long-running script traps `SIGINT` / `SIGTERM` and stops what it started in other containers when the user clicks STOP.
- Scripts use `set -euo pipefail`, read `html/` through the read-only `/host_html` mount, and give clear error messages to non-technical users.

## Update procedure (`auto-update.sh`)

- Test both installation types: Git clone and unzipped release.
- Test with an existing `.env.local` (including CRLF line endings): its values are kept, only missing variables are appended.
- Every question has a safe default; nothing in `data/` is touched.

## Intentional dev-only choices

Don't report these as issues, they are deliberate:

- Placeholder passwords in `.env` (`DB_ROOT_PASSWORD`, `COMBODO_SMTP_TEST_PASSWORD`), meant to be changed in `.env.local`.
- PHP displays all errors, OPcache is disabled, limits are large.
- Xdebug is installed in every PHP container (started on trigger only).
- Mailpit accepts any SMTP authentication over plain connections.
- Database TLS is optional (`require_secure_transport = OFF`) and certificates aren't verified (`ssl-verify-server-cert = false`, Adminer `'verify' => false`); the web server certificate is self-signed.
- Script Server has no authentication and mounts the Docker socket, so it can run commands in the other containers.
- Host ports listen on all interfaces by default; users can bind them to an address (`127.0.0.1:81`).

## Decisions already made

Settled, don't reopen them in a review:

- **`html/index.php` lives in `html/`** on purpose, so it's served at the root of every entry point. An update may overwrite a user's own `html/index.php`: accepted.
- **nginx automatic mode needs no `resolver`** (see [Web servers](#web-servers)).
- **Dashboard statuses are fetched by the browser** rather than probed in parallel by PHP: simpler to maintain, and the page never waits.
- **Dashboard theme is kept in a cookie**, not `localStorage`, so that it is shared by all the ports of a host.

## Known gaps

Real issues, to fix in their own pull request. Don't block an unrelated change because of them, but don't make them worse:

- Apache automatic mode has no fallback without the `X-PHP-Version` header: it answers `500` after about 4 s (`DNS lookup failure for: php`), where nginx falls back to `php82`.
- `SCRIPT_SERVER_PORT` defaults to `5000` in `docker-compose.yml` but to `8090` in `.env`.
- `WEB_SVN_PORT` is used by `docker-compose.yml` but missing from `.env`.
- `itop_run_cron.json` doesn't offer PHP 8.5.
- `itop_unlock_setup.sh` runs its command in the `apache` container, so it fails when only nginx is enabled.
- The readme presents nginx as the default web server (Apache is) and its image as `nginx:alpine` (`build/nginx` uses `nginx:latest`).
