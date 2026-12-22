# AGENTS.md

Guidance for anyone, human or AI agent, who changes this repository. It explains what each feature of the environment is for and the requirements a change must keep, so that the "business" intent survives future work. Any change to a feature must update this file (see [Working rules](#working-rules)).

Review guidelines derived from these requirements are in [REVIEW.md](REVIEW.md). User documentation is in [readme.md](readme.md) and [addons/documentation](addons/documentation).

> [!IMPORTANT]
> **AI agents: keep `AGENTS.md`, `REVIEW.md` and the known gaps up to date as you work, without being asked.**
> - Before changing a feature, read its [known gaps](addons/documentation/known_gaps.md).
> - As soon as you add, remove or change a feature, a behavior, a requirement or a decision, update the matching sections of `AGENTS.md` and `REVIEW.md` in the same change.
> - When you find a mismatch between these files and the code, fix whichever is wrong, or add it to the [known gaps](addons/documentation/known_gaps.md).
> - When you fix a known gap, remove it from the list.
>
> A change that leaves these files out of date is not finished.

## Purpose and users

This repository is a Docker environment to **develop and test iTop** (and other PHP web applications) locally, on any supported PHP version, with the services around it (web servers, databases, mail catcher, debugging tools...).

- It is for **development and testing only, never production**. Several defaults are deliberately insecure for convenience (see [REVIEW.md](REVIEW.md#intentional-dev-only-choices)).
- Its users are:
  - **developers** (Combodo and community) working on iTop core and extensions, on Windows (WSL2) or Linux;
  - **non-technical people** (POs, QAs) who need to open a project with a given PHP version or open a tool without knowing the configuration. The dashboard (`html/index.php`) exists for them.
- Main use cases:
  - run every project of `html/` with **any PHP version, at the same time**, without reconfiguring anything;
  - test iTop against **MariaDB and MySQL**;
  - catch and inspect **every email** the applications send;
  - **debug, profile and measure coverage** with Xdebug;
  - run common **iTop maintenance tasks** from a web UI (Script Server);
  - **restart the environment** after changing `.env.local`, from the dashboard (webhook);
  - **update** the environment without losing local settings and data.

## Repository map

| Path | Content | Versioned |
|---|---|---|
| `docker-compose.yml` | All services, PHP templates (`x-php`, `x-php-build`) and the variables passed to the dashboard (`x-dashboard-env`) | yes |
| `.env` | Default configuration (ports, service enablement, folders, placeholder passwords) | yes |
| `.env.local` | User's own configuration, a copy of `.env` they edit | **no** |
| `build/` | Dockerfiles (`php`, `apache`, `nginx`, `script-server`, `webhook`) | yes |
| `build/default_configuration/` | Default configuration of every service, copied to `conf/` | yes |
| `conf/` | Live configuration mounted in the containers | **no** |
| `data/` | Persistent data: databases, dumps, Mailpit, Xdebug outputs, Script Server scripts, dashboard preferences | partly (folder placeholders and Script Server scripts) |
| `html/` | **The users' web applications** (iTop clones...), mounted in web servers and PHP containers | **no**, except `index.php` (dashboard) and `phpinfo.php` |
| `addons/dashboard/` | Dashboard assets (fonts), mounted read-only at `/opt/docker-environment/dashboard` | yes |
| `addons/chrome_extension/` | Browser extension (Chrome and Firefox) setting the `X-PHP-Version` header | yes |
| `addons/documentation/` | User documentation (quick starts, how-to, troubleshooting...) and the known gaps between requirements and code (`known_gaps.md`) | yes |
| `addons/docker_scripts/` | Shortcut scripts (`up.sh`, `down.sh`...), to run from their own folder | yes |
| `auto-update.sh` | Update procedure | yes |
| `.github/workflows/` | Adds new issues and PRs to the Combodo project board | yes |

## Configuration model

These rules apply to every feature:

- **`.env` holds the defaults, `.env.local` the user's values.** Containers are started with `docker compose --env-file .env.local up -d`. Never require users to edit `.env` or a tracked file.
- **Every variable has a default in `docker-compose.yml`** (`${VAR:-default}`) and in `.env`, so that an older `.env.local` keeps working. `auto-update.sh` appends the variables missing from `.env.local`, taking their value from `.env`.
- **Optional services are enabled with `ENABLE_*` flags** (`0` or `1`), used as `deploy.replicas`. PHP containers, MariaDB and MySQL always run.
  - Their fallback in `docker-compose.yml` is always `0`, whatever `.env` says: a service only runs when the configuration enables it, and `.env` holds the recommended values (e.g. `ENABLE_APACHE=1`). A new service therefore stays off for an existing installation until `auto-update.sh` adds its flag to `.env.local`.
- **Host ports are configurable** (`*_PORT*` variables) because they may already be used on the host. A value can be a port (`81`) or an address and a port (`127.0.0.1:81`).
- **`conf/` is a copy of `build/default_configuration/`, overwritten at every update** (`cp -R` in `auto-update.sh`). A change meant for everyone goes in `build/default_configuration/`; a change made only in `conf/` is lost on the next update.
- **`data/` must survive updates and container rebuilds** (databases, mails, dumps, profiles, dashboard preferences).
- **Files created by containers belong to the host user**: images remap `www-data` / `nginx` to `UID` / `GID` (default 1000).
- **Line endings**: `.sh` files are LF (`.gitattributes`), and `.env` files edited on Windows may be CRLF, so scripts reading them strip `\r`.

## Features and their requirements

### PHP-FPM containers

**Purpose:** run the applications with every PHP version supported by iTop, side by side.

- One service per version: `php74`, `php80` to `php86` (container names `php7.4`, `php8.0`...), built from `build/php` with the version's official `php:X.Y-fpm` image and a compatible Xdebug version.
- Each container has: the extensions iTop needs (`gd`, `apcu`, `imap`, `mysqli`, `soap`, `zip`, `ldap`), Xdebug, Composer 2, `graphviz`, a MariaDB client and `msmtp`.
- PHP 8.6 uses the current `install-php-extensions` installer with Xdebug 3.6.0alpha1, APCu 5.2.0 and `sirlouen/imap` 1.1.2: PHP 8.6 images no longer include PECL, and its PECL IMAP release does not compile against PHP 8.6.
- Settings come from `conf/php/php.ini`, `xdebug.ini` and `client.cnf` (shared by all versions). Defaults favour development: all errors displayed, OPcache disabled, large limits.
- They join the `default` and `shared` networks (`shared-network`), so other Compose projects can reach them.
- Requirements:
  - old versions must keep building after their Debian release is archived (`build/php` switches APT to `archive.debian.org`);
  - the oldest supported version (currently 7.4) sets the minimum PHP syntax for the PHP code the environment ships in `html/` (dashboard, `phpinfo.php`).

### Web servers and entry points

**Purpose:** serve `html/` with a chosen PHP version, either by port or by request header.

- **Apache** (enabled by default) and **nginx** are interchangeable. Both can run together only if their host ports differ (see `how_to.md`).
- **One port per PHP version**, named after it: `74` → PHP 7.4, `80` → 8.0, ..., `86` → 8.6. The dashboard relies on this convention to deduce the version and the container (`86` → PHP 8.6 → `php86`).
- **Automatic mode**: port `88` (HTTP) and `443` (HTTPS, self-signed certificate in `certs/webserver`) pick the PHP container from the `X-PHP-Version` header (`84` → `php84`).
  - Without the header, a request must **fail rather than fall back** to a PHP version the user didn't choose, so that a developer never tests on PHP 8.2 while thinking they use another version.
  - Apache follows this rule: without the header it fails with `DNS lookup failure for: php` after about 8 s (documented in `troubleshooting.md`). The message is unclear, but accepted.
  - nginx doesn't: it falls back to `php82` without the header, left as is for now (see the [known gaps](addons/documentation/known_gaps.md#web-servers)). It needs no `resolver`: the variable target matches the upstreams implicitly declared by the static `fastcgi_pass phpXX:9000` of each version block. Keep one static block per version, or add a `resolver`.
- Requirements:
  - a change to entry points must be made in **both** `apache/httpd-vhosts.conf` and `nginx/app.conf`;
  - ports `88` and `443` are reserved for the automatic mode (a PHP 8.8 port would collide with `88`).

### Browser extension

**Purpose:** let anyone switch the PHP version of the automatic mode from the browser.

- `addons/chrome_extension` (Manifest V3, Chrome and Firefox, unsigned) sets `X-PHP-Version` on every request matching a URL filter (default `localhost`), including fetches.
- Requirement: its list of versions (`php_version_installed` in `background.js`) must follow the PHP containers.

### Databases

**Purpose:** test iTop against both supported engines, with persistent data.

- **MariaDB** (host port `3306`) and **MySQL** (host port `3307`), both `3306` inside the network. Root password: `DB_ROOT_PASSWORD`.
- Data in `data/mariadb` and `data/mysql`; dumps exchanged through `data/dbdump` (`/tmp/dbdump` in the containers).
- TLS is available (certificates in `certs/database`, shared with PHP and Adminer) but `require_secure_transport` is `OFF` by default.
- Requirement: never lose or reset database data on update or rebuild.

### Mail

**Purpose:** no email sent by an application ever reaches a real person by accident, and every email can be inspected.

- **Mailpit** catches the emails (web UI `8025`, SMTP `1025`, stored in `data/mailpit`).
- Applications can use SMTP (`mailpit:1025`) or PHP `mail()`: `sendmail_path` goes through `msmtp`, configured to deliver to Mailpit.
- Emails to the recipients matching `MAILPIT_RELAY_MATCHING` (test mailboxes only) are also relayed automatically to a real SMTP server (`mailpit/smtp_relay.yml`, password `COMBODO_SMTP_TEST_PASSWORD`). Every other email stays in Mailpit.
- Requirement: no email leaves Mailpit automatically, except to the recipients the user listed explicitly.

### Debugging, profiling and coverage

**Purpose:** debug and measure iTop from the IDE (PhpStorm, see `phpstorm.md`).

- Xdebug runs in every PHP container in `debug,coverage,profile` modes, **started on trigger only** (so it doesn't slow normal requests), connecting to `host.docker.internal`.
- Profiles go to `data/php/profile`, coverage to `data/php/coverage`.
- **kCacheGrind** (optional, `8088`) opens the profiles from `data/php/profile` in a web UI.

### Adminer

**Purpose:** browse and edit both databases from a browser (optional, `8080`), over TLS (`plugins-enabled/enable-ssl.php`).

### Script Server

**Purpose:** run common iTop maintenance tasks from a web UI, without a terminal (optional, `8090`).

- Runners (the form shown to the user) in `build/default_configuration/script-server/conf/runners`, scripts in `data/script-server/scripts`, lists of choices in `data/script-server/scripts/macros`. A runner and its script go together: the runner's `param` values are the script's options.
- `html/` is mounted at `/host_html` in the Script Server container, and is `/var/www/html` in the PHP and web server containers: scripts convert between both paths.
- Scripts read `html/` and execute commands in the PHP or web server containers through the Docker socket (`docker exec`). Only the deploy runner creates or deletes files in `html/`.
- The Script Server image provides `git`, `sudo` and the Docker CLI (`build/script-server`).
- Current runners: [run the iTop CRON](#run-cron-itop_run_cronsh), [unlock the iTop setup](#unlock-setup-itop_unlock_setupsh), [deploy an iTop core branch](#deploy-core-branch-itop_deploy_git_instancesh).

#### Requirements shared by all scripts

- **Users never type what the environment can find**: iTop instances come from a list built by a macro (`list_itop_instance_with_valid_cron.sh`, which searches up to `SCRIPT_SERVER_ITOP_INSTANCES_SEARCH_MAX_DEPTH` levels below `html/`, 6 by default, without going inside the instances found; the default must keep covering the deploy runner's default path `itop/core-branches/<branch>`); PHP versions come from the running PHP containers (`list_php_versions.sh`).
- **STOP must stop everything**: a long-running script traps `SIGINT` / `SIGTERM` and stops what it started in other containers, otherwise it keeps running there.
- **Clear errors for non-technical users**: `set -euo pipefail`, every failure explained in plain words and ending the script with a non-zero status. A failed step is **never reported as a success**, and a script doesn't carry on over a half-done step.
- **Check prerequisites before changing anything**: files, containers and parameters are validated first, so a failure doesn't leave a half-modified instance.
- **Any path is confined to `/host_html`**: a path coming from the user is validated (no `..`, relative, no control character), canonicalized with `realpath -m` and must be a strict subfolder of `/host_html`; both container paths are derived from the validated value, never from the raw input. The unlock and CRON runners are deliberate exceptions: they only use an instance picked in their list, so they keep its path as is (see [REVIEW.md](REVIEW.md#decisions-already-made)).
- **Values are never evaluated by a shell**: run `docker exec` directly with quoted arguments, never through `bash -c` on a string built from a parameter or a value read in a configuration file. Quote SQL identifiers.
- **Work with whichever web server is enabled** (Apache, nginx or both): don't hardcode the `apache` container.
- **Destructive actions ask for confirmation** and are opt-in parameters.
- Command options accept both `--option value` and `--option=value`.

#### Run CRON (`itop_run_cron.sh`)

**Purpose:** run the CRON of an iTop instance (notifications, backups, background tasks) with a chosen PHP version, to test it without setting up a scheduled task.

- Parameters: iTop instance (list), authentication user and password (default `admin` / `admin`), PHP version, verbose.
- Runs `webservices/cron.php` of the instance in the matching `phpX.Y` container, with `docker exec` called directly and each value passed as a single argument (a password may contain any character); the instance must have this file.
- STOP kills the PHP process in the container (found with `pgrep` on the CRON path).
- The PHP versions offered are those of the running `phpX.Y` containers, listed as `PHP X.Y` by the `list_php_versions.sh` macro: a new version appears by itself, without changing the runner. The script turns `PHP X.Y` into the container name, and only accepts this format, as it is always run from Script Server.

#### Unlock setup (`itop_unlock_setup.sh`)

**Purpose:** let a user run the iTop setup again, by making the `production` configuration file (`conf/production/config-itop.php`) writable, as iTop makes it read-only once installed.

- Parameters: iTop instance (list).
- Fails with a clear message if the configuration file doesn't exist.
- The `chmod` (`ug+w`, for the file owner, the host user) runs directly in the Script Server container (root, `html/` mounted writable), so it works with Apache, nginx or both, and without any web server running. It fails with a clear message if the file can't be changed.

#### Deploy core branch (`itop_deploy_git_instance.sh`)

**Purpose:** put a branch of the iTop core on disk, ready for the setup, without typing Git commands. It is the only script that writes in `html/` (see [Working rules](#working-rules)).

- Parameters:
  - **Core branch** (required): list of the branches of Combodo's `iTop` repository on GitHub; local and fork branches aren't offered.
  - **Deployment path** (optional): relative to `html/`; by default `itop/core-branches/<branch>`.
  - **Delete existing files**: removes everything in the deployment folder (configuration, extensions, customizations, backups) and starts from a fresh clone.
  - **Delete existing database**: drops the database named in the instance's configuration file, after asking for the root password.
- Only the iTop **core** files are deployed; extensions are left alone unless files are deleted.
- The deployment folder is **confined to `/host_html`**, and can't be `/host_html` itself nor leave it, even with `..` or a symbolic link; any character is accepted otherwise (a branch name may hold `°`...).
- Asks for confirmation before working in a non-empty folder, before deleting files and before dropping a database; refuses to delete outside `/host_html`.
- The fresh clone is prepared in a temporary folder before the deployment folder is touched; a deletion that fails stops the deployment.
- The deployed code is **always the exact Combodo branch**: an existing Git clone is updated by fetching from Combodo's URL (not from its own remotes) and forced to match it, so a fork remote, local commits and local changes to tracked files are discarded.
- The database is dropped in the container named after `db_host` in the instance's configuration (`mariadb` or `mysql`), with the client of the same name, after the files are replaced. Its limitations are listed in the [known gaps](addons/documentation/known_gaps.md#script-server).
- Everything it creates goes back to the owner of `/host_html` (the host user, which is also the user of the PHP and web server containers), with `chown` run directly in the Script Server container, so it works with Apache, nginx or both and needs no web server container: the parent folders it creates (e.g. `itop/core-branches`) right after creating them, the deployment folder at the end. Containers show this owner by its number (`1000`) or by their own name for it (`www-data`), the host by the user's name: it is the same user.
- Ends by making the instance's `conf` writable and telling the user to run the setup (and its URL).

### Webhook (restart from the dashboard)

**Purpose:** let anyone apply a change of `.env.local` or start the stopped services, with a button of the dashboard instead of a command line (optional, `ENABLE_WEBHOOK`, enabled by default).

- `webhook` service built from `build/webhook` (`almir/webhook` with the Docker CLI, running as root to use the Docker socket). Hooks and scripts in `build/default_configuration/webhook` (`hooks.json`, `restart_environment.sh`, `restart_environment_status.sh`), run with `/bin/sh` so they need no executable bit.
- **No host port**: only the containers reach it, the dashboard through its PHP container (`?restart`, `?restart_status`). The browser never calls it directly, so no CORS is needed and nothing outside the host can trigger it.
- The button runs `docker compose --env-file .env.local up --detach` on the project, exactly as the command the dashboard displays. It doesn't rebuild images (`--build`) and doesn't restart a running container whose configuration is unchanged.
- **Recreate every container** (checkbox, `--force-recreate`, hook `restart-environment-force`): recreates all the containers, to apply what Compose doesn't detect, such as a change of a file of `conf/` (Compose only compares the resolved service configuration, not the content of the mounted files).
- Requirements:
  - **the command runs in a detached one-off container** (`docker_environment_restart`, outside the Compose project, kept once ended for its result): Compose may recreate any container of the project, the webhook and the PHP container serving the dashboard included, which would stop a command run by them halfway. Only one restart runs at a time;
  - **the project is mounted at the same path as on the host** in the one-off container, read from the `com.docker.compose.project.working_dir` label of the webhook container: Compose resolves relative paths from it, and the Docker daemon mounts them from the host;
  - **Docker Compose runs in the host's version**, read from the `com.docker.compose.version` label and downloaded from the GitHub releases (checksum verified) the first time, in the `docker_environment_webhook_compose_plugins` volume shared with the one-off container: another version computes other configuration hashes and recreates every container even when nothing changed;
  - **a failure is reported in the dashboard** with the end of the Compose output, never as a success; the page follows the result through `?restart_status` and reloads once it succeeds, its own containers being possibly unavailable meanwhile;
  - `?restart` only accepts a `POST` with the `X-Docker-Env-Restart` header, which a cross-site request can't send without a CORS preflight, never allowed; its `force` parameter must be `0` or `1`;
  - **no value of the request reaches the webhook**: each mode has its own hook with fixed arguments, chosen by the dashboard;
  - the button asks for confirmation, as recreating a container interrupts what it runs, with a stronger warning when every container is recreated.

### WebSVN

**Purpose:** browse an SVN repository from a browser (optional, `8086`, `WEB_SVN_*` variables).

### Node.js

**Purpose:** a `node` container (`NODE_DOCKER_VERSION`, default 24) working in `html/`, for the front-end tooling of the projects.

### Dashboard (`html/index.php`)

**Purpose:** a landing page at the root of every entry point that shows, **from the actual configuration**, how to reach everything: projects for each PHP version, tools, databases, entry points, and the health of each service. Its main audience is non-technical people.

- It lives in `html/` **by design** (whitelisted in `html/.gitignore`), even though an update may overwrite a user's own `html/index.php`.
- It reads only the `DOCKER_ENV_*` variables of the `x-dashboard-env` block, each named after the `.env` variable it carries.
- **Projects** are shown in one of three views, chosen with a switch, in this order:
  - **Favorites**: the starred projects, as cards with a star to remove them, sorted by project name (last folder) then by path. Offered only when there are favorites; removing the last one goes back to the root folders view;
  - **Root folders** (default): the first-level folders of `html/`, as cards;
  - **Tree**: because applications are often deeper than the first level (`itop/core-branches/<branch>`), the folders holding a project, with a filter and expand/collapse buttons. A project is a folder with an `index.php` or `index.html`, searched for up to 6 levels below `html/` (`PROJECTS_MAX_DEPTH`), without looking inside a project nor in the dependency folders `vendor`, `lib` and `node_modules` (their demos and docs aren't projects). A folder with a single subfolder is merged with it (`behat/behat-for-itop/web`). In this view, Tools and Databases move to a column on the right, so that they stay visible next to the tree, which takes the height of the screen.
- **Favorites**: a star on each project of the tree view adds it to the favorites; a favorite whose folder no longer holds a project stays listed as "Not found" until it is removed.
- **User preferences** (theme, projects view, favorites) are kept in `data/dashboard/preferences.json`, a JSON object (`theme`, `projects_view`, `favorites` as a list of paths below `html/`), so that they survive updates and are the same for every browser, host name and port. They are read by PHP, so the page is displayed in the right theme and layout at once.
  - `data/dashboard` is mounted in the PHP containers at `/opt/docker-environment/dashboard-data` and versioned empty (its `.gitignore`), so that it belongs to the host user.
  - Each change sends `POST ?preferences` with one change: `{"theme": "..."}`, `{"projects_view": "..."}` or `{"favorite": "<path>", "starred": true|false}`; the page locks the file, changes it and returns the favorites. The theme and the view change at once, a star only once it is saved; a failure is shown in a message.
  - Without the mount (containers not recreated), with a folder PHP can't write in, or with a file that isn't a JSON object whose favorites are a list of paths, a notice explains what to do, the defaults are used and there are no stars; such a file is never overwritten.
- Requirements:
  - **single self-contained PHP file**, compatible with **PHP 7.4**, with no Composer dependency;
  - **works offline**: no CDN or external request; assets (Geist fonts, SIL OFL) come from `addons/dashboard`, served by `index.php?font=`;
  - **never receives a secret**: `DB_ROOT_PASSWORD`, `COMBODO_SMTP_TEST_PASSWORD` and the like must not be added to `x-dashboard-env`;
  - **writes only the preferences file**, through `?preferences`, which accepts only JSON `POST` requests (a page of another site can't send one without a CORS preflight, which the dashboard doesn't answer) and only adds a folder of `html/` holding a project;
  - **never waits on a service to display**: a stopped container takes about 4 s to fail (name resolution), so statuses are fetched by the browser, one request per service, through `?status=<host>:<port>`, which only accepts the services shown on the page;
  - **never waits on the projects tree either**: searching `html/` takes about 0.3 s, up to more than a second right after a start, so the tree is fetched by the browser through `?projects`, only when the tree view is shown;
  - shows the [restart button](#webhook-restart-from-the-dashboard) when the webhook is enabled, next to the command it runs;
  - **reflects any configuration**: Apache, nginx or both (project tabs follow the server serving the page), custom ports including address bindings, access through `localhost` or another host (WSL IP), new PHP versions discovered from their port name;
  - still lists the projects when the configuration isn't passed yet, with a notice explaining how to recreate the containers;
  - light, dark and system themes;
  - laid out for a 16:9 screen: on a 1920×1080 screen minus the browser bars (about 1920×940), the projects, Tools and Databases fit without scrolling in every view, the entry points may come below; it stays usable without horizontal scrolling down to 320 px;
  - accessible: statuses are given in text, not only by color; copy buttons report failures;
  - UI text in English; every value printed is escaped with `escape()`.

### Update procedure (`auto-update.sh`)

**Purpose:** bring any installation up to date in one command, whatever the way it was installed.

- Works for **Git clones** (`git pull --rebase`, offering a hard reset if there are local changes) and **unzipped releases** (downloads the latest GitHub release and copies it with `rsync`).
- Then adds new `.env` variables to `.env.local`, copies `build/default_configuration` to `conf/`, and optionally rebuilds and restarts the containers.
- Requirements:
  - never touch `.env.local` values or `data/`;
  - ask before any destructive step, with a safe default;
  - keep working from older versions (the how-to documents the upgrade path from before v0.3.0).

### Documentation and helper scripts

- User documentation is in English, in `readme.md` and `addons/documentation/*.md`, each page linking back to the readme.
- A new service or setting must be described in the readme (purpose, image, default ports) and, if it needs steps, in `how_to.md`.

## Checklists

### Add a PHP version

1. `docker-compose.yml`: a new `phpXY` service (container `phpX.Y`, image, Xdebug version compatible with it).
2. Apache and nginx: publish port `XY` in their services, add a `XY` virtual host / server block in `build/default_configuration/apache/httpd-vhosts.conf` and `nginx/app.conf` (nginx needs it for the automatic mode too).
3. `.env`: `APACHE_PORT_XY` and `NGINX_PORT_XY`.
4. `x-dashboard-env`: `DOCKER_ENV_APACHE_PORT_XY` and `DOCKER_ENV_NGINX_PORT_XY`.
5. Browser extension: `php_version_installed`.
6. Documentation: readme ports, `how_to.md` if the procedure changed.

### Add a service

1. Service in `docker-compose.yml` with `deploy.replicas: ${ENABLE_X:-0}` if optional, configurable host ports with defaults, configuration in `build/default_configuration/` and data in `data/` if needed.
2. `ENABLE_X` and its ports in `.env`.
3. If users should reach it, pass its flag and port to the dashboard (`x-dashboard-env`) and list it in `html/index.php`.
4. Document it in the readme.

## Working rules

- **Never modify the users' applications in `html/`**: only `html/index.php` and `html/phpinfo.php` belong to the environment. The single exception is the Script Server [deploy runner](#deploy-core-branch-itop_deploy_git_instancesh), which writes in the folder the user asked for, inside `html/`.
- **Never commit secrets**: `.env` contains placeholders only; `.env.local`, `conf/` and `data/` are not versioned.
- **Keep existing installations working**: every change must work with an existing `.env.local` and `conf/`, after `./auto-update.sh`.
- **Keep this file up to date**: a change that adds, removes or modifies a feature or a behavior updates the matching section of `AGENTS.md` (purpose, requirements, checklists) in the same pull request. It also updates [REVIEW.md](REVIEW.md) if it changes what a reviewer must check, a decision already made or a known gap. A mismatch found between these files and the code is fixed or added to the [known gaps](addons/documentation/known_gaps.md), and a fixed gap is removed from it. The next iterations, by humans or AI agents, rely on both files being accurate: AI agents do it on their own, without being asked.
- Commit messages start with a [gitmoji](https://gitmoji.dev) (`:sparkles:` feature, `:bug:` fix, `:memo:` documentation, `:hammer:` tooling...) or a Combodo ticket reference (`N°1234 - ...`).

## How to check a change

```bash
# Configuration is valid
docker compose --env-file .env.local config --quiet

# Containers pick up the change (environment, volumes, images)
docker compose --env-file .env.local up -d --build

# PHP code shipped by the environment runs on the oldest and newest versions
docker exec php7.4 php -l /var/www/html/index.php
docker exec php8.6 php -l /var/www/html/index.php

# Entry points answer, by port and in automatic mode
curl -s -o /dev/null -w "%{http_code}\n" http://localhost:81/
curl -s -o /dev/null -w "%{http_code}\n" -H "X-PHP-Version: 84" http://localhost:88/
curl -sk -o /dev/null -w "%{http_code}\n" -H "X-PHP-Version: 84" https://localhost/
```

When a change touches the web servers, check it with Apache and with nginx. When it touches the dashboard, check it in a browser, in light and dark themes, at 1920×940 and at a narrow width.
