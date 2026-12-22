# REVIEW.md

Guidelines to review a change to this repository, human or AI reviewer. They derive from the purpose and requirements of each feature described in [AGENTS.md](AGENTS.md): read it first.

Remember the context: this is a **local development environment, never used in production**. Review for what breaks users' installations, leaks a secret or defeats a feature's purpose, not for production hardening (see [Intentional dev-only choices](#intentional-dev-only-choices)).

> [!IMPORTANT]
> **AI agents and reviewers: keep `AGENTS.md`, this file and the known gaps up to date.** A change that adds, removes or modifies a feature, a behavior, a requirement or a decision updates both files in the same change, without being asked (see [AGENTS.md](AGENTS.md#working-rules)). A mismatch found between these files and the code during a review is reported, and added to the [known gaps](addons/documentation/known_gaps.md) if the change doesn't fix it.

## Blocking issues

A change must not be merged if it:

- **Commits a secret** or a real value: `.env` holds placeholders only; `.env.local`, `conf/` and `data/` content (except Script Server scripts) are never versioned.
- **Passes a secret to the dashboard**: `x-dashboard-env` only carries flags and ports, never `DB_ROOT_PASSWORD`, `COMBODO_SMTP_TEST_PASSWORD`, `WEB_SVN_PASSWORD` or the like.
- **Touches the users' applications**: in `html/`, only `index.php` and `phpinfo.php` belong to the environment (the Script Server deploy runner is the one exception, and stays inside `html/`).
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
- **Leaves `AGENTS.md`, `REVIEW.md` or the known gaps out of date**: a feature, behavior, requirement or decision added, removed or changed by the pull request isn't reflected in them, a known gap it fixes is still listed, or a mismatch it reveals between these files and the code isn't added to the [known gaps](addons/documentation/known_gaps.md).

## Consistency checks

Most features are declared in several places. When a change touches one of them, check the others:

| The change touches | Also check |
|---|---|
| A feature or a behavior (added, removed or modified) | The matching section of `AGENTS.md` (purpose, requirements, checklists), this file if it changes a check or a decision already made, and the [known gaps](addons/documentation/known_gaps.md) if it fixes or reveals one |
| A PHP version | Compose service, Apache and nginx ports, `httpd-vhosts.conf` and `app.conf` blocks, `.env`, `x-dashboard-env`, browser extension `php_version_installed`, readme ([checklist](AGENTS.md#add-a-php-version)) |
| PHP 8.6's extension installer path | Build the PHP 8.6 image and confirm Xdebug, APCu, IMAP and the other required extensions load |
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
- **The projects tree stays bounded and on demand**: `?projects` takes no parameter, only lists folder names below `html/` (never reads a file), stops at a project, at `PROJECTS_MAX_DEPTH` and at the `vendor`, `lib` and `node_modules` folders, and is only fetched when the tree view is shown. Don't render the tree in PHP while displaying the page: searching `html/` can take more than a second.
- **`?preferences` is the dashboard's only write**: JSON `POST` only (no form nor `GET`, so that another site can't send it without a CORS preflight), one change per request with a known theme or view, a favorite added only if it is a relative path without empty, `.` or `..` folder nor control character that holds an `index.php` or `index.html` below `html/`; it writes only `data/dashboard/preferences.json` under `flock`, and never overwrites a file that isn't a JSON object whose favorites are a list of paths.
- **`?restart` only accepts a `POST` with the `X-Docker-Env-Restart` header** (no cross-site trigger), and only runs fixed hooks (one per mode, `force` being `0` or `1`): no value of the request reaches the webhook.
- Every value printed goes through `escape()`, including values coming from environment variables and `$_SERVER`.
- Reads configuration only from `DOCKER_ENV_*` variables.
- Test the configurations it must reflect:
  - Apache only, nginx only, both with different ports (project tabs follow the server serving the page);
  - a custom port, and an address binding such as `127.0.0.1:81`;
  - access through `localhost` and through another host name or IP (WSL);
  - a new version port (for example `DOCKER_ENV_APACHE_PORT_86`) shown without code change;
  - no `DOCKER_ENV_*` variable at all (containers not recreated): projects still listed, notice shown;
  - a stopped service: page displays at once, the service ends up "down".
- Light, dark and system themes, the choice kept in `data/dashboard/preferences.json` (same theme on another port).
- The three projects views (favorites, root folders, tree), the choice kept in `data/dashboard/preferences.json`; in the tree view, Tools and Databases in a column on the right, back under the projects with the other views.
- Favorites: star and unstar in the tree and in the favorites view, the favorites view offered only when there are favorites and left for the root folders once the last one is removed, links following the PHP tab, a favorite whose folder was removed shown as "Not found", and the notice when the containers weren't recreated (no mount), when `data/dashboard` isn't writable and when `preferences.json` isn't valid.
- Layout: at about 1920×940, the projects, Tools and Databases fit without scrolling in every view (the entry points may come below); no horizontal scrolling down to 320 px.
- Accessibility: status given in text, not only by color; copy buttons report failures; interactive elements reachable with the keyboard.
- No PHP notice or warning (PHP displays them on the page) and no browser console error.

## Web servers

- Test with **Apache and nginx**, by version port and in automatic mode (`X-PHP-Version` header) on `88` and `443`.
- nginx automatic mode resolves `php$http_x_php_version` without a `resolver` thanks to the static `fastcgi_pass phpXX:9000` of each version block: removing one of those blocks requires adding a `resolver`.

## Script Server

Requirements are in [AGENTS.md](AGENTS.md#script-server). Scripts run with the Docker socket and, for the deploy runner, can delete files in `html/`: review them for what they can destroy.

- Scripts find iTop instances themselves and only offer PHP versions that exist.
- The instance list opens fast (the runner's form waits for it) and, with the default `SCRIPT_SERVER_ITOP_INSTANCES_SEARCH_MAX_DEPTH`, still finds an instance deployed at the deploy runner's default path (`itop/core-branches/<branch>`).
- A long-running script traps `SIGINT` / `SIGTERM` and stops what it started in other containers when the user clicks STOP.
- Scripts use `set -euo pipefail` and give clear error messages to non-technical users.
- **A failure is never reported as a success**: check functions called in `if ! fn` or `fn || ...`, where `set -e` is disabled and only the last command's status counts (a final `shopt`, `echo`... hides a failed `rm`).
- **Paths are confined**: any value used to build a path under `/host_html` is validated (relative, no `..`, no control character), canonicalized with `realpath -m` and must be a strict subfolder of `/host_html`; the local and remote paths derive from the validated value. A deletion helper refuses a target outside `/host_html`. The unlock and CRON runners are an exception (see [Decisions already made](#decisions-already-made)).
- **No shell evaluation of values**: parameters and values read from a configuration file (database host or name...) never go through `bash -c`, `eval` or an unquoted expansion; `docker exec` is called directly with quoted arguments, and SQL identifiers are quoted.
- **Prerequisites are checked first**: the containers and files needed are verified before the first change, not after files are replaced.
- **Apache and nginx**: no hardcoded `apache` container; the script works when only nginx is enabled.
- A runner and its script stay in sync (option names, value formats such as `PHP 8.6` for PHP versions, defaults), and a script that is new or changed is committed even though `data/` is ignored (`git add -f` for a new file).
- Test a deployment with: a new path, an existing instance, an existing Git clone (including one whose `origin` is a fork and one with local commits), with and without file and database deletion, `.` / `../x` / a symbolic link as path, a branch with a special character, and only nginx enabled.

## Webhook

Requirements are in [AGENTS.md](AGENTS.md#webhook-restart-from-the-dashboard).

- No host port on the `webhook` service: only the dashboard reaches it, from the Docker network.
- Compose never runs in the webhook container itself, but in the detached one-off container, with the project at its host path and the host's Compose version.
- Test: a restart with nothing changed recreates nothing; a change of `.env.local` recreates only the containers it concerns and the page reloads; an invalid `.env.local` value shows Compose's error; a second click during a restart is refused; "Recreate every container" recreates them all (`Recreated` for each service); with `ENABLE_WEBHOOK=0`, no button and `?restart` answers `404`.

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
- The webhook mounts the Docker socket and has no authentication: it is only reachable from the containers, and only runs the fixed restart command.
- Host ports listen on all interfaces by default; users can bind them to an address (`127.0.0.1:81`).

## Decisions already made

Settled, don't reopen them in a review:

- **`html/index.php` lives in `html/`** on purpose, so it's served at the root of every entry point. An update may overwrite a user's own `html/index.php`: accepted.
- **nginx automatic mode needs no `resolver`** (see [Web servers](#web-servers)).
- **No silent PHP fallback in automatic mode**: without the `X-PHP-Version` header, a request fails rather than runs a PHP version the user didn't choose. Don't ask to add a fallback to Apache; its unclear error message is accepted, and nginx's fallback to `php82` is a [known gap](addons/documentation/known_gaps.md#web-servers).
- **`ENABLE_*` fallbacks are `0` in `docker-compose.yml`**, even when `.env` enables the service: a service only runs when the configuration enables it, `.env` holds the recommended values. Don't ask to align them (see [AGENTS.md](AGENTS.md#configuration-model)).
- **Dashboard statuses are fetched by the browser** rather than probed in parallel by PHP: simpler to maintain, and the page never waits.
- **Dashboard preferences (theme, projects view, favorites) are all kept in one file**, `data/dashboard/preferences.json`, written by the dashboard: not in MariaDB or MySQL (the dashboard would need the root password, which it must never receive, and a running database), nor in cookies or `localStorage` (lost with them, different for each browser and host name, and `localStorage` for each port), nor in a PHP session (each PHP version has its own container and sessions). The view isn't reset when the browser closes anymore: it is a preference like the others.
- **Favorites are a view of their own**, offered only when there are some, rather than shown above the root folders: both together made the page too busy.
- **The entry points may come below the first screen** at about 1920×940, in every view: the projects view switch takes the room, and the entry points are the least needed part of the page.
- **The projects tree skips `vendor`, `lib` and `node_modules`**: a project inside such a folder isn't listed. Accepted, as these folders mostly hold the demos, docs and coverage reports of dependencies.
- **Script Server deploy runner writes in `html/`** (the mount is writable) and may delete a folder's contents when asked: it is deliberate, as long as the path stays confined to `/host_html`.
- **Deploy runner only offers Combodo's branches** (`Combodo/iTop` on GitHub): forks and local branches are out of scope. An existing clone is never trusted: its remotes and local commits are ignored in favor of the official branch.
- **Unlock and CRON runners keep their code simple**: the instance and the PHP version come from the runners' lists, so they aren't validated (nor the configuration file checked for symbolic links). It's a development environment and no data is at stake.

## Known gaps

Real issues, to fix in their own pull request, are listed in [addons/documentation/known_gaps.md](addons/documentation/known_gaps.md). Don't block an unrelated change because of them, but don't make them worse. A change that fixes one removes it from the list.
