<?php
/**
 * Docker environment dashboard
 *
 * Shows what the Docker environment provides and where to reach it:
 * - the PHP version running this page,
 * - the projects of the HTML folder, as its root folders or as a tree of the folders holding a project, with links for each web server entry point (PHP version),
 * - the tools, databases and web server entry points, with their reachability,
 * - a button restarting the environment (docker compose up) through the webhook container, when enabled.
 *
 * Services configuration comes from the DOCKER_ENV_* variables that docker-compose.yml passes to the PHP containers.
 * Fonts come from addons/dashboard/fonts, mounted in the PHP containers and served by this page (?font=...) so it works offline.
 * After changing .env.local, recreate the containers (`docker compose --env-file .env.local up -d`) to update this page.
 *
 * The theme follows the system setting by default, with optional light/dark overrides.
 * Projects starred in the tree view are shown in a favorites view, next to the root folders and tree views.
 * User preferences (theme, projects view, favorites) are kept in data/dashboard/preferences.json, mounted in the PHP containers.
 *
 * Note: Must stay compatible with the oldest PHP version of the environment (7.4).
 */

const ENV_PREFIX = 'DOCKER_ENV_';
const PROBE_TIMEOUT_SECONDS = 0.5;
const WEB_SERVER_AUTO_PORT = 88;
const WEB_SERVER_HTTPS_PORT = 443;
const PHP_FPM_PORT = 9000;
const DATABASE_PORT = 3306;
const MAILPIT_CONTAINER_SMTP_PORT = 1025;
// Webhook container restarting the environment, only reachable from the containers (no host port)
const WEBHOOK_HOST = 'webhook';
const WEBHOOK_PORT = 9000;
// Restarting may first download Docker Compose (once for each version)
const WEBHOOK_TIMEOUT_SECONDS = 120;
// Header the page sends to restart the environment: a cross-site request can't send it without a CORS preflight, which is never allowed
const RESTART_HEADER = 'X-Docker-Env-Restart';
const ASSETS_FOLDER = '/opt/docker-environment/dashboard';
const FONTS = ['sans' => 'Geist-Variable.woff2', 'mono' => 'GeistMono-Variable.woff2'];
const FONTS_CACHE_SECONDS = 604800;
const DEFAULT_THEME = 'system';
// The dark theme stylesheet applies when its media query matches: following the system, never or always
const THEMES = [
	'system' => ['label' => 'System', 'icon' => 'monitor', 'dark_media' => '(prefers-color-scheme: dark)'],
	'light' => ['label' => 'Light', 'icon' => 'sun', 'dark_media' => 'not all'],
	'dark' => ['label' => 'Dark', 'icon' => 'moon', 'dark_media' => 'all'],
];
// Projects views, in the order of the view switch: the favorites one is only offered when there are favorites
const DEFAULT_PROJECTS_VIEW = 'roots';
const PROJECTS_VIEWS = [
	'favorites' => ['label' => 'Favorites', 'icon' => 'star'],
	'roots' => ['label' => 'Root folders', 'icon' => 'grid'],
	'tree' => ['label' => 'Tree', 'icon' => 'tree'],
];
// Tree view: a project is a folder with one of these files, searched for up to PROJECTS_MAX_DEPTH levels below the HTML folder,
// without looking inside a project nor in the folders of dependencies (their demos and docs aren't projects)
const PROJECT_INDEX_FILES = ['index.php', 'index.html'];
const PROJECTS_MAX_DEPTH = 6;
const PROJECTS_IGNORED_FOLDERS = ['vendor', 'lib', 'node_modules'];
// User preferences (theme, projects view, favorite projects as paths below the HTML folder), in a file of data/dashboard mounted
// in the PHP containers, so that they survive updates and are the same for every browser, host name and port
const PREFERENCES_FOLDER = '/opt/docker-environment/dashboard-data';
const PREFERENCES_FILE = PREFERENCES_FOLDER.'/preferences.json';
const PREFERENCES_INVALID_MESSAGE = 'Preferences can\'t be read: data/dashboard/preferences.json isn\'t a JSON object whose favorites are a list of paths, fix or delete it';
const JSON_RESPONSE_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

/**
 * Sends one of the FONTS, mounted from addons/dashboard/fonts
 */
function serve_font(string $name): void
{
	$path = array_key_exists($name, FONTS) ? ASSETS_FOLDER.'/fonts/'.FONTS[$name] : null;
	if ($path === null || !is_file($path)) {
		http_response_code(404);

		return;
	}

	$etag = '"'.filesize($path).'-'.filemtime($path).'"';
	header('Cache-Control: public, max-age='.FONTS_CACHE_SECONDS);
	header('ETag: '.$etag);
	if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
		http_response_code(304);

		return;
	}

	header('Content-Type: font/woff2');
	header('Content-Length: '.filesize($path));
	readfile($path);
}

if (isset($_GET['font'])) {
	serve_font((string) $_GET['font']);
	exit;
}

/**
 * @param string $name Variable name, without the prefix
 * @param string|null $default
 *
 * @return string|null Value passed by docker-compose.yml, $default if missing
 */
function get_env_value(string $name, ?string $default = null): ?string
{
	$value = getenv(ENV_PREFIX.$name);

	return ($value === false || $value === '') ? $default : $value;
}

function is_service_enabled(string $name): bool
{
	return get_env_value('ENABLE_'.$name, '0') === '1';
}

/**
 * @param string $binding Port published by docker-compose.yml, with or without the host address it is bound to (e.g. "81", "127.0.0.1:81", "[::1]:81")
 *
 * @return int|null Host port, null if the binding isn't a single port (e.g. a range)
 */
function parse_port_binding(string $binding): ?int
{
	return (preg_match('/^(?:.*:)?(\d+)$/', $binding, $matches) === 1) ? (int) $matches[1] : null;
}

function get_env_port(string $name): ?int
{
	$value = get_env_value($name);

	return ($value !== null) ? parse_port_binding($value) : null;
}

/**
 * @param string $prefix Prefix of the variables, without ENV_PREFIX (e.g. "APACHE_PORT_")
 *
 * @return array<int, int> Host ports indexed by container ports, from the "<prefix><container port>" variables ("AUTO" being the automatic mode port).
 *                         Automatic mode in HTTPS first, then in HTTP, then PHP versions from the most recent.
 */
function get_env_ports(string $prefix): array
{
	$ports = [];
	foreach (getenv() as $name => $value) {
		$hostPort = parse_port_binding($value);
		if ($hostPort !== null && preg_match('/^'.preg_quote(ENV_PREFIX.$prefix, '/').'(AUTO|\d+)$/', $name, $matches) === 1) {
			$ports[($matches[1] === 'AUTO') ? WEB_SERVER_AUTO_PORT : (int) $matches[1]] = $hostPort;
		}
	}

	$getRank = function (int $port): array {
		return [[WEB_SERVER_HTTPS_PORT => 0, WEB_SERVER_AUTO_PORT => 1][$port] ?? 2, -$port];
	};
	uksort($ports, function (int $a, int $b) use ($getRank): int {
		return $getRank($a) <=> $getRank($b);
	});

	return $ports;
}

/**
 * @param int $containerPort Web server port named after the PHP version it serves (e.g. 81)
 *
 * @return string PHP version (e.g. "8.1")
 */
function format_php_version(int $containerPort): string
{
	return intdiv($containerPort, 10).'.'.($containerPort % 10);
}

/**
 * @param string $probe Service to probe, as "<container host>:<container port>"
 *
 * @return string "up" or "down"
 */
function probe_service(string $probe): string
{
	[$containerHost, $containerPort] = explode(':', $probe, 2);
	$socket = @fsockopen($containerHost, (int) $containerPort, $errorCode, $errorMessage, PROBE_TIMEOUT_SECONDS);
	if ($socket === false) {
		return 'down';
	}
	fclose($socket);

	return 'up';
}

/**
 * Sends the status of a service as JSON, only for the services shown on the page
 *
 * @param mixed $probe Requested service, as "<container host>:<container port>"
 * @param string[] $allowedProbes
 */
function serve_status($probe, array $allowedProbes): void
{
	if (!is_string($probe) || !in_array($probe, $allowedProbes, true)) {
		http_response_code(404);

		return;
	}

	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode(['status' => probe_service($probe)]);
}

function send_json(array $data, int $httpCode = 200): void
{
	http_response_code($httpCode);
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode($data);
}

/**
 * @param string $hook Hook ID, as in conf/webhook/hooks.json
 *
 * @return array{0: int, 1: string} HTTP status (0 if the webhook couldn't be reached) and output of the hook command
 */
function call_webhook(string $hook, bool $post): array
{
	$curl = curl_init('http://'.WEBHOOK_HOST.':'.WEBHOOK_PORT.'/hooks/'.$hook);
	curl_setopt_array($curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT => WEBHOOK_TIMEOUT_SECONDS,
		CURLOPT_POST => $post,
	]);
	if ($post) {
		curl_setopt($curl, CURLOPT_POSTFIELDS, '');
	}
	$output = curl_exec($curl);

	return ($output === false) ? [0, ''] : [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), trim((string) $output)];
}

/**
 * Starts the restart of the environment (docker compose --env-file .env.local up -d) and sends whether it started, as JSON.
 * With the "force" POST parameter set to "1", every container is recreated (--force-recreate), even if its configuration didn't change.
 */
function serve_restart(): void
{
	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_SERVER['HTTP_'.strtoupper(str_replace('-', '_', RESTART_HEADER))])) {
		send_json(['message' => 'The restart must be started from the dashboard.'], 403);

		return;
	}
	$force = $_POST['force'] ?? '0';
	if ($force !== '0' && $force !== '1') {
		send_json(['message' => 'Invalid "force" parameter, expected 0 or 1.'], 400);

		return;
	}

	// One hook for each mode: no value of the request reaches the webhook
	[$httpCode, $output] = call_webhook(($force === '1') ? 'restart-environment-force' : 'restart-environment', true);
	if ($httpCode === 200) {
		send_json(['message' => $output]);
	} elseif ($httpCode === 0) {
		send_json(['message' => 'The webhook container can\'t be reached: check that it is running.'], 502);
	} else {
		send_json(['message' => ($output !== '') ? $output : 'The webhook failed (HTTP '.$httpCode.').'], 500);
	}
}

/**
 * Sends the state of the last restart as JSON: "none", "running" or "exited" with its exit code, and the end of its output
 */
function serve_restart_status(): void
{
	[$httpCode, $output] = call_webhook('restart-environment-status', false);
	if ($httpCode !== 200) {
		send_json(['message' => ($httpCode === 0) ? 'The webhook container can\'t be reached.' : 'The webhook failed (HTTP '.$httpCode.').'], 502);

		return;
	}

	$lines = explode("\n", $output, 2);
	$state = trim($lines[0]);
	$details = ['state' => $state, 'output' => $lines[1] ?? ''];
	if (preg_match('/^exited (\d+)$/', $state, $matches) === 1) {
		$details['state'] = 'exited';
		$details['exit_code'] = (int) $matches[1];
	} elseif ($state !== 'none' && $state !== 'running') {
		send_json(['message' => 'Unexpected answer from the webhook: '.$state], 502);

		return;
	}
	send_json($details);
}

function is_https_request(): bool
{
	return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

/**
 * @return string Host used by the browser to reach this page (without port), so links work whatever it is (localhost, WSL IP, ...)
 */
function get_request_host(): string
{
	$host = $_SERVER['HTTP_HOST'] ?? '';

	return (preg_match('/^(\[[^\]]+\]|[^:]+)/', $host, $matches) === 1) ? $matches[1] : 'localhost';
}

function get_request_port(): int
{
	$host = $_SERVER['HTTP_HOST'] ?? '';

	return (preg_match('/:(\d+)$/', $host, $matches) === 1) ? (int) $matches[1] : (is_https_request() ? 443 : 80);
}

function build_url(string $host, int $port, bool $https = false): string
{
	$defaultPort = $https ? 443 : 80;

	return ($https ? 'https' : 'http').'://'.$host.(($port === $defaultPort) ? '' : ':'.$port).'/';
}

/**
 * @return string URL as displayed: without "http://" (but with "https://" to tell it apart)
 */
function format_url(string $url): string
{
	return (strpos($url, 'http://') === 0) ? substr($url, strlen('http://')) : $url;
}

/**
 * @return string Server name and version (e.g. "Apache 2.4.72" for "Apache/2.4.72 (Unix) OpenSSL/3.5.10")
 */
function format_server_software(string $serverSoftware): string
{
	return (preg_match('#^([^/\s]+)/(\S+)#', $serverSoftware, $matches) === 1) ? $matches[1].' '.$matches[2] : $serverSoftware;
}

function escape(string $value): string
{
	return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function render_icon(string $name, int $size = 20): string
{
	$paths = [
		'box' => '<path d="M12 2l9 5v10l-9 5-9-5V7z"/><path d="M3 7l9 5 9-5M12 12v10"/>',
		'folder' => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
		'arrow' => '<path d="M7 17L17 7M8 7h9v9"/>',
		'table' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 10h18M9 10v10"/>',
		'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
		'terminal' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M7 9l3 3-3 3M13 15h4"/>',
		'chart' => '<path d="M3 3v18h18"/><path d="M8 16v-5M13 16V7M18 16v-8"/>',
		'branch' => '<circle cx="6" cy="5" r="2"/><circle cx="6" cy="19" r="2"/><circle cx="18" cy="7" r="2"/><path d="M6 7v10M18 9c0 5-12 3-12 8"/>',
		'database' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
		'copy' => '<rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h8"/>',
		'check' => '<path d="M5 12l5 5 9-10"/>',
		'cross' => '<path d="M6 6l12 12M18 6L6 18"/>',
		'monitor' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
		'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
		'moon' => '<path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/>',
		'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
		'tree' => '<path d="M4 3v15a2 2 0 0 0 2 2h4M4 9h6"/><rect x="12" y="5" width="9" height="7" rx="1.5"/><rect x="12" y="15" width="9" height="7" rx="1.5"/>',
		'search' => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/>',
		'chevron' => '<path d="M9 6l6 6-6 6"/>',
		'star' => '<path d="M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 16.9l-5.2 2.7 1-5.8-4.3-4.1 5.9-.9z"/>',
		'restart' => '<path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/>',
	];

	return '<svg aria-hidden="true" width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'.$paths[$name].'</svg>';
}

/**
 * @param string $probe Service whose status the page fetches after loading ("checking" until then)
 */
function render_status(string $probe): string
{
	return '<span class="status is-checking" data-probe="'.escape($probe).'"><span class="dot is-checking"></span><span class="status-text">checking</span></span>';
}

/**
 * @param string $probe Service whose status the page fetches after loading ("checking" until then)
 */
function render_dot(string $probe): string
{
	return '<span class="dot is-checking" role="img" aria-label="checking" title="checking" data-probe="'.escape($probe).'"></span>';
}

function render_copy_button(string $value): string
{
	return '<button type="button" class="copy" data-copy="'.escape($value).'" aria-label="Copy '.escape($value).'">'.render_icon('copy', 16).'</button>';
}

/**
 * @return string Theme chosen with the theme switch, one of the THEMES keys
 */
function get_theme(array $preferences): string
{
	$theme = $preferences['theme'] ?? null;

	return (is_string($theme) && array_key_exists($theme, THEMES)) ? $theme : DEFAULT_THEME;
}

/**
 * @return string Projects view chosen with the view switch, one of the PROJECTS_VIEWS keys (the favorites one only when there are favorites)
 */
function get_projects_view(array $preferences, bool $hasFavorites): string
{
	$view = $preferences['projects_view'] ?? null;
	if (!is_string($view) || !array_key_exists($view, PROJECTS_VIEWS) || ($view === 'favorites' && !$hasFavorites)) {
		return DEFAULT_PROJECTS_VIEW;
	}

	return $view;
}

/**
 * Projects of the tree view: folders with one of the PROJECT_INDEX_FILES, without looking inside a project.
 * A folder with a single subfolder is merged with it ("behat/behat-for-itop/web"), so that the tree isn't deeper than needed.
 *
 * @param string $folder
 * @param int $level Level of the subfolders of $folder below the HTML folder
 *
 * @return array<int, array{name: string, children?: array}> Subfolders leading to a project, sorted by name, a project having no children
 */
function find_projects(string $folder, int $level = 1): array
{
	// Unreadable folder: skipped, as a warning would break the JSON response
	$entries = is_readable($folder) ? (scandir($folder) ?: []) : [];
	natcasesort($entries);
	$nodes = [];
	foreach ($entries as $entry) {
		$path = $folder.DIRECTORY_SEPARATOR.$entry;
		if ($entry[0] === '.' || in_array($entry, PROJECTS_IGNORED_FOLDERS, true) || !is_dir($path)) {
			continue;
		}

		foreach (PROJECT_INDEX_FILES as $indexFile) {
			if (is_file($path.DIRECTORY_SEPARATOR.$indexFile)) {
				$nodes[] = ['name' => $entry];
				continue 2;
			}
		}

		$children = ($level < PROJECTS_MAX_DEPTH) ? find_projects($path, $level + 1) : [];
		if (count($children) === 1) {
			// Subfolders are already merged, so merging once is enough
			$nodes[] = array_merge($children[0], ['name' => $entry.'/'.$children[0]['name']]);
		} elseif (count($children) > 1) {
			$nodes[] = ['name' => $entry, 'children' => $children];
		}
	}

	return $nodes;
}

/**
 * @param string[] $values
 *
 * @return string Values as code, separated by commas and $lastSeparator (e.g. "<code>a</code>, <code>b</code> and <code>c</code>")
 */
function render_code_list(array $values, string $lastSeparator): string
{
	$codes = array_map(function (string $value): string {
		return '<code>'.escape($value).'</code>';
	}, $values);
	$last = array_pop($codes);

	return (count($codes) > 0) ? implode(', ', $codes).' '.escape($lastSeparator).' '.$last : (string) $last;
}

/**
 * @param string $path Path below the HTML folder
 *
 * @return bool Whether $path is a folder of the HTML folder with one of the PROJECT_INDEX_FILES
 */
function is_project_folder(string $path): bool
{
	// Relative path without "." or ".." folders nor control characters, so that it stays in the HTML folder
	if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1 || count(array_intersect(explode('/', $path), ['', '.', '..'])) > 0) {
		return false;
	}
	foreach (PROJECT_INDEX_FILES as $indexFile) {
		if (is_file(__DIR__.'/'.$path.'/'.$indexFile)) {
			return true;
		}
	}

	return false;
}

/**
 * @return string|null Why preferences can't be saved, null if they can
 */
function get_preferences_problem(): ?string
{
	if (!is_dir(PREFERENCES_FOLDER)) {
		return 'Preferences (theme, projects view, favorites) can\'t be saved without the data/dashboard folder in the PHP containers: recreate them with docker compose --env-file .env.local up -d';
	}
	if (!is_writable(PREFERENCES_FOLDER) || (is_file(PREFERENCES_FILE) && !is_writable(PREFERENCES_FILE))) {
		return 'Preferences (theme, projects view, favorites) can\'t be saved: the PHP containers can\'t write in data/dashboard, make it belong to your user';
	}

	return null;
}

/**
 * @return array|null Preferences in $json, null if it isn't a JSON object whose favorites are a list of paths (an empty file has none)
 */
function decode_preferences(string $json): ?array
{
	$preferences = (trim($json) === '') ? [] : json_decode($json, true);
	if (!is_array($preferences) || (count($preferences) > 0 && array_values($preferences) === $preferences)) {
		return null;
	}
	$favorites = $preferences['favorites'] ?? [];
	if (!is_array($favorites) || array_values($favorites) !== $favorites || count(array_filter($favorites, 'is_string')) !== count($favorites)) {
		return null;
	}

	return $preferences;
}

/**
 * @return array|null Preferences of the preferences file, null if they can't be read (no file means no preference yet)
 */
function read_preferences(): ?array
{
	if (!is_file(PREFERENCES_FILE)) {
		return [];
	}

	return is_readable(PREFERENCES_FILE) ? decode_preferences((string) file_get_contents(PREFERENCES_FILE)) : null;
}

/**
 * @param string[] $favorites
 *
 * @return array<int, array{path: string, found: bool}> $favorites sorted the way the cards show them, by project name (last folder) then by path,
 *     each with whether it is still a project folder
 */
function describe_favorites(array $favorites): array
{
	$getName = function (string $path): string {
		$slash = strrpos($path, '/');

		return ($slash === false) ? $path : substr($path, $slash + 1);
	};
	usort($favorites, function (string $a, string $b) use ($getName): int {
		return strnatcasecmp($getName($a), $getName($b)) ?: strnatcasecmp($a, $b);
	});

	return array_map(function (string $path): array {
		return ['path' => $path, 'found' => is_project_folder($path)];
	}, $favorites);
}

/**
 * Changes one preference, with the preferences file locked meanwhile so that two pages don't overwrite each other's change
 *
 * @param mixed $request Decoded JSON request: {"theme": "dark"}, {"projects_view": "tree"} or {"favorite": "<path>", "starred": true|false},
 *     a path being added only if it is a project folder
 *
 * @return array Preferences once changed
 * @throws InvalidArgumentException|RuntimeException With a message for the user
 */
function change_preferences($request): array
{
	$isTheme = is_array($request) && (array_keys($request) === ['theme']) && is_string($request['theme']) && array_key_exists($request['theme'], THEMES);
	$isView = is_array($request) && (array_keys($request) === ['projects_view']) && is_string($request['projects_view']) && array_key_exists($request['projects_view'], PROJECTS_VIEWS);
	$isFavorite = is_array($request) && (count($request) === 2) && is_string($request['favorite'] ?? null) && is_bool($request['starred'] ?? null);
	if (!$isTheme && !$isView && !$isFavorite) {
		throw new InvalidArgumentException('Expected a JSON POST request with a "theme", a "projects_view", or a "favorite" path and a "starred" boolean');
	}
	if ($isFavorite && $request['starred'] && !is_project_folder($request['favorite'])) {
		throw new InvalidArgumentException($request['favorite'].' isn\'t a project folder of html/');
	}
	$problem = get_preferences_problem();
	if ($problem !== null) {
		throw new RuntimeException($problem);
	}

	$file = @fopen(PREFERENCES_FILE, 'c+');
	if ($file === false) {
		throw new RuntimeException('Couldn\'t open data/dashboard/preferences.json');
	}
	try {
		if (!flock($file, LOCK_EX)) {
			throw new RuntimeException('Couldn\'t lock data/dashboard/preferences.json');
		}
		// A file edited by hand into something else is left as is
		$preferences = decode_preferences((string) stream_get_contents($file));
		if ($preferences === null) {
			throw new RuntimeException(PREFERENCES_INVALID_MESSAGE);
		}
		if ($isFavorite) {
			$favorites = array_values(array_diff($preferences['favorites'] ?? [], [$request['favorite']]));
			if ($request['starred']) {
				$favorites[] = $request['favorite'];
			}
			$preferences['favorites'] = $favorites;
		} else {
			$preferences = array_merge($preferences, $request);
		}
		$json = json_encode((object) $preferences, JSON_PRETTY_PRINT | JSON_RESPONSE_FLAGS)."\n";
		if (!ftruncate($file, 0) || !rewind($file) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
			throw new RuntimeException('Couldn\'t write data/dashboard/preferences.json');
		}

		return $preferences;
	} finally {
		// Also releases the lock
		fclose($file);
	}
}

// Projects of the tree view, fetched by the page when the tree is shown: searching the HTML folder takes up to a second
if (isset($_GET['projects'])) {
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	echo json_encode(find_projects(__DIR__), JSON_RESPONSE_FLAGS);
	exit;
}

// Preference changed with the theme switch, the projects view switch or a star of the page. Only JSON is accepted: browsers ask before
// letting another site send JSON (CORS preflight), which this page doesn't answer, so that a page of another site can't change them.
if (isset($_GET['preferences'])) {
	header('Content-Type: application/json');
	header('Cache-Control: no-store');
	try {
		$isJsonPost = (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') && (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0);
		$preferences = change_preferences($isJsonPost ? json_decode((string) file_get_contents('php://input'), true) : null);
		echo json_encode(['favorites' => describe_favorites($preferences['favorites'] ?? [])], JSON_RESPONSE_FLAGS);
	} catch (Exception $exception) {
		http_response_code(($exception instanceof InvalidArgumentException) ? 400 : 500);
		echo json_encode(['error' => $exception->getMessage()], JSON_RESPONSE_FLAGS);
	}
	exit;
}

// User preferences, not saved when they can't be (the reason being given in a notice)
$preferencesProblem = get_preferences_problem();
$preferences = ($preferencesProblem === null) ? read_preferences() : [];
if ($preferences === null) {
	$preferencesProblem = PREFERENCES_INVALID_MESSAGE;
	$preferences = [];
}
$theme = get_theme($preferences);
$favorites = describe_favorites($preferences['favorites'] ?? []);
$isConfigurationAvailable = getenv(ENV_PREFIX.'ENABLE_APACHE') !== false;
$requestHost = get_request_host();
$requestPort = get_request_port();
$requestHttps = is_https_request();
$serverSoftware = format_server_software($_SERVER['SERVER_SOFTWARE'] ?? 'Unknown server');
$hasFonts = is_file(ASSETS_FOLDER.'/fonts/'.FONTS['sans']) && is_file(ASSETS_FOLDER.'/fonts/'.FONTS['mono']);

// Current PHP
$requestedPhpVersion = $_SERVER['HTTP_X_PHP_VERSION'] ?? '';
$xdebugMode = extension_loaded('xdebug') ? str_replace(',', ', ', (string) ini_get('xdebug.mode')) : null;
$hasPhpInfo = is_file(__DIR__.DIRECTORY_SEPARATOR.'phpinfo.php');

// Web servers, each port serves either the automatic mode or the PHP version it is named after (81 => PHP 8.1, "php81" container)
$webServers = [];
$phpContainerPorts = [];
foreach (['APACHE' => ['Apache', 'apache'], 'NGINX' => ['nginx', 'nginx']] as $envName => [$label, $containerHost]) {
	$enabled = is_service_enabled($envName);
	$entries = [];
	foreach (get_env_ports($envName.'_PORT_') as $containerPort => $hostPort) {
		$isHttps = ($containerPort === WEB_SERVER_HTTPS_PORT);
		$isAuto = $isHttps || ($containerPort === WEB_SERVER_AUTO_PORT);
		$protocol = $isHttps ? 'HTTPS' : 'HTTP';
		if (!$isAuto) {
			$phpContainerPorts[$containerPort] = true;
		}
		$entries[] = [
			'label' => $isAuto ? 'Automatic ('.$protocol.')' : 'PHP '.format_php_version($containerPort),
			'tab' => $isAuto ? 'auto ('.strtolower($protocol).')' : format_php_version($containerPort),
			'hint' => $isAuto
				? ($isHttps ? 'Links use HTTPS, PHP version from the X-PHP-Version header' : 'Links follow the X-PHP-Version header of the browser extension')
				: 'Links open with PHP '.format_php_version($containerPort),
			'url' => build_url($requestHost, $hostPort, $isHttps),
			'is_current' => ($hostPort === $requestPort) && ($isHttps === $requestHttps),
			'php_probe' => $isAuto ? null : 'php'.$containerPort.':'.PHP_FPM_PORT,
		];
	}
	$webServers[] = [
		'label' => $label,
		'container' => $containerHost,
		'env' => 'ENABLE_'.$envName,
		'enabled' => $enabled,
		'probe' => $containerHost.':'.WEB_SERVER_AUTO_PORT,
		'entries' => $entries,
	];
}
$enabledWebServers = array_values(array_filter($webServers, function (array $webServer): bool {
	return $webServer['enabled'] && count($webServer['entries']) > 0;
}));

// Projects, with links for each entry point of the web server serving the page (the first enabled one otherwise)
$projects = [];
foreach (scandir(__DIR__) ?: [] as $entry) {
	if ($entry[0] !== '.' && is_dir(__DIR__.DIRECTORY_SEPARATOR.$entry)) {
		$projects[] = $entry;
	}
}
natcasesort($projects);
$projectsView = (count($projects) > 0) ? get_projects_view($preferences, count($favorites) > 0) : DEFAULT_PROJECTS_VIEW;
$isTreeView = ($projectsView === 'tree');
$projectsWebServer = (count($enabledWebServers) > 0) ? $enabledWebServers[0] : null;
foreach ($enabledWebServers as $webServer) {
	if (count(array_filter(array_column($webServer['entries'], 'is_current'))) > 0) {
		$projectsWebServer = $webServer;
	}
}
$projectTabs = ($projectsWebServer !== null) ? $projectsWebServer['entries'] : [];
$currentTab = null;
foreach ($projectTabs as $tab) {
	if ($tab['is_current']) {
		$currentTab = $tab;
	}
}
$projectsBaseUrl = ($currentTab !== null) ? $currentTab['url'] : build_url($requestHost, $requestPort, $requestHttps);
$projectsHint = ($currentTab !== null) ? $currentTab['hint'] : 'Links open with PHP '.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

// Tools
$mailpitSmtpPort = get_env_port('MAILPIT_SMTP_PORT');
$tools = [];
foreach ([
	['Adminer', 'Browse and edit the databases', 'ADMINER', 'ADMINER_PORT', 'adminer', 8080, 'table', null],
	['Mailpit', 'Catches every email the applications send', 'MAILPIT', 'MAILPIT_WEB_PORT', 'mailpit', 8025, 'mail', 'SMTP '.$requestHost.':'.($mailpitSmtpPort ?? '?').' from the host, mailpit:'.MAILPIT_CONTAINER_SMTP_PORT.' from the containers'],
	['Script Server', 'Runs predefined scripts from a web UI', 'SCRIPT_SERVER', 'SCRIPT_SERVER_PORT', 'script_server', 5000, 'terminal', null],
	['kCacheGrind', 'Inspects Xdebug profiling reports', 'KCACHE_GRIND', 'KCACHE_GRIND_WEB_PORT', 'kcachegrind', 80, 'chart', null],
	['WebSVN', 'Browses an SVN repository', 'WEB_SVN', 'WEB_SVN_PORT', 'websvn', 80, 'branch', null],
] as [$label, $description, $envName, $portEnvName, $containerHost, $containerPort, $icon, $details]) {
	$hostPort = get_env_port($portEnvName);
	$tools[] = [
		'label' => $label,
		'description' => $description,
		'details' => $details,
		'icon' => $icon,
		'container' => $containerHost,
		'env' => 'ENABLE_'.$envName,
		'url' => ($hostPort !== null) ? build_url($requestHost, $hostPort) : null,
		'enabled' => is_service_enabled($envName),
		'probe' => $containerHost.':'.$containerPort,
	];
}
$enabledTools = array_values(array_filter($tools, function (array $tool): bool {
	return $tool['enabled'];
}));

// Databases (always enabled)
$databases = [];
foreach ([['MariaDB', 'MARIADB_PORT', 'mariadb'], ['MySQL', 'MYSQL_PORT', 'mysql']] as [$label, $portEnvName, $containerHost]) {
	$databases[] = [
		'label' => $label,
		'container' => $containerHost,
		'from_host' => $requestHost.':'.(get_env_port($portEnvName) ?? '?'),
		'from_containers' => $containerHost.':'.DATABASE_PORT,
		'probe' => $containerHost.':'.DATABASE_PORT,
	];
}

// Health of the enabled services, PHP-FPM containers being probed one by one
$healthItems = [];
$disabledServices = [];
foreach ($webServers as $webServer) {
	if ($webServer['enabled']) {
		$healthItems[] = ['label' => $webServer['label'], 'hint' => $webServer['container'], 'probes' => [$webServer['probe']]];
	} else {
		$disabledServices[] = ['label' => $webServer['label'], 'env' => $webServer['env']];
	}
}
ksort($phpContainerPorts);
$phpContainerNames = array_map(function (int $containerPort): string {
	return 'php'.$containerPort;
}, array_keys($phpContainerPorts));
if (count($phpContainerNames) > 0) {
	$healthItems[] = [
		'label' => 'PHP-FPM ×'.count($phpContainerNames),
		'hint' => $phpContainerNames[0].((count($phpContainerNames) > 1) ? '…'.end($phpContainerNames) : ''),
		'probes' => array_map(function (string $phpContainerName): string {
			return $phpContainerName.':'.PHP_FPM_PORT;
		}, $phpContainerNames),
	];
}
foreach ($databases as $database) {
	$healthItems[] = ['label' => $database['label'], 'hint' => $database['container'], 'probes' => [$database['probe']]];
}
foreach ($tools as $tool) {
	if ($tool['enabled']) {
		$healthItems[] = ['label' => $tool['label'], 'hint' => $tool['container'], 'probes' => [$tool['probe']]];
	} else {
		$disabledServices[] = ['label' => $tool['label'], 'env' => $tool['env']];
	}
}
$isWebhookEnabled = is_service_enabled('WEBHOOK');
if ($isWebhookEnabled) {
	$healthItems[] = ['label' => 'Webhook', 'hint' => WEBHOOK_HOST, 'probes' => [WEBHOOK_HOST.':'.WEBHOOK_PORT]];
} else {
	$disabledServices[] = ['label' => 'Webhook', 'env' => 'ENABLE_WEBHOOK'];
}

// Status of a service, fetched by the page for each one once displayed: a stopped service takes about 4 s to fail (name resolution)
if (isset($_GET['status'])) {
	serve_status($_GET['status'], array_merge(...array_column($healthItems, 'probes')));
	exit;
}

// Restart of the environment, through the webhook container
if (isset($_GET['restart']) || isset($_GET['restart_status'])) {
	if (!$isWebhookEnabled) {
		send_json(['message' => 'The webhook is disabled, set ENABLE_WEBHOOK=1 in .env.local.'], 404);
	} elseif (isset($_GET['restart'])) {
		serve_restart();
	} else {
		serve_restart_status();
	}
	exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="color-scheme" content="<?= ($theme === 'system') ? 'light dark' : escape($theme) ?>">
	<title>Docker environment</title>
	<style>
		<?php if ($hasFonts): ?>
		@font-face { font-family: "Geist"; src: url("?font=sans") format("woff2"); font-weight: 100 900; font-style: normal; font-display: swap; }
		@font-face { font-family: "Geist Mono"; src: url("?font=mono") format("woff2"); font-weight: 100 900; font-style: normal; font-display: swap; }
		<?php endif; ?>

		/* Light theme, overridden by the dark theme stylesheet below */
		:root {
			color-scheme: light;
			--font: "Geist", system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
			--mono: "Geist Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
			--bg: #f5f4fb;
			--surface: rgba(255, 255, 255, .66);
			--raised: rgba(255, 255, 255, .9);
			--border: rgba(30, 20, 60, .09);
			--edge: rgba(255, 255, 255, .7);
			--text: #17142a;
			--muted: #5c5975;
			--link: #6d28d9;
			--accent: #7c3aed;
			--up: #15803d;
			--up-glow: 0 0 0 3px rgba(21, 128, 61, .14);
			--down: #b91c1c;
			--down-glow: 0 0 0 3px rgba(185, 28, 28, .14);
			--off: #8a87a0;
			--current: rgba(124, 58, 237, .09);
			--hero: linear-gradient(135deg, #4c1d95 0%, #7e22ce 45%, #be185d 100%);
			--hero-muted: rgba(255, 255, 255, .84);
			--hero-border: transparent;
			--gradient: linear-gradient(135deg, #7c3aed, #db2777);
			--projects: #6d28d9;
			--projects-bg: rgba(124, 58, 237, .12);
			--tools: #be185d;
			--tools-bg: rgba(236, 72, 153, .12);
			--databases: #0e7490;
			--databases-bg: rgba(6, 182, 212, .13);
			--hover-ring: rgba(124, 58, 237, .45);
			--hover-shadow: 0 10px 30px rgba(124, 58, 237, .18);
			--notice: #92400e;
			--notice-bg: rgba(245, 158, 11, .14);
			--notice-border: rgba(245, 158, 11, .35);
			--star: #b45309;
			--aurora-1: radial-gradient(900px 560px at 6% -8%, rgba(167, 139, 250, .45), transparent 62%);
			--aurora-2: radial-gradient(760px 520px at 100% 4%, rgba(56, 189, 248, .3), transparent 60%);
			--aurora-3: radial-gradient(820px 600px at 55% 115%, rgba(244, 114, 182, .28), transparent 62%);
		}

		* { box-sizing: border-box; }
		body { margin: 0; min-height: 100vh; background: var(--aurora-1), var(--aurora-2), var(--aurora-3), var(--bg); color: var(--text); font: 15px/1.5 var(--font); -webkit-font-smoothing: antialiased; }
		a { color: var(--link); text-decoration: none; }
		a:hover { text-decoration: underline; }
		:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
		h1, h2 { margin: 0; font-weight: 800; letter-spacing: -.025em; line-height: 1.25; }
		h1 { font-size: 26px; }
		h2 { font-size: 20px; }
		code, .mono { font-family: var(--mono); }
		.muted { color: var(--muted); }
		.sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

		/* Layout: info column on the left, content on the right, stacked on narrow screens */
		.wrap { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 32px; max-width: 1760px; margin: 0 auto; padding: 24px 32px; }
		.side { display: flex; flex: 1 1 300px; flex-direction: column; gap: 20px; }
		.content { display: flex; flex: 999 1 640px; flex-direction: column; gap: 24px; min-width: 0; }
		/* Tools and Databases: in the content with the root folders view, in a column on the right with the tree view */
		.extras { display: flex; flex-direction: column; gap: 24px; min-width: 0; }
		.wrap > .extras { flex: 1 1 380px; }
		.wrap.is-tree-view .content { flex-basis: 560px; }
		[hidden] { display: none !important; }
		.side-cards { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 20px; }
		section { display: flex; flex-direction: column; gap: 12px; }
		.section-head { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 12px 16px; }
		.section-head p { margin: 0; color: var(--muted); font-size: 14px; }
		/* Column minimums capped to the available width, so that a narrow screen or a high zoom doesn't scroll horizontally */
		.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(280px, 100%), 1fr)); gap: 12px; }
		.grid-fit { grid-template-columns: repeat(auto-fit, minmax(min(240px, 100%), 1fr)); }
		.grid-databases { grid-template-columns: repeat(auto-fit, minmax(min(320px, 100%), 1fr)); }

		/* Glass cards */
		.card { border: 1px solid var(--border); border-radius: 18px; background: var(--surface); box-shadow: inset 0 1px 0 var(--edge); -webkit-backdrop-filter: blur(20px) saturate(150%); backdrop-filter: blur(20px) saturate(150%); }
		a.card { display: flex; color: var(--text); text-decoration: none; transition: border-color .15s, box-shadow .15s, transform .15s; }
		a.card:hover { border-color: var(--hover-ring); box-shadow: var(--hover-shadow), inset 0 1px 0 var(--edge); transform: translateY(-1px); }
		.icon { display: flex; flex: none; align-items: center; justify-content: center; width: 40px; height: 40px; border-radius: 12px; }
		.icon-brand { background: var(--hero); color: #fff; }
		.icon-projects { background: var(--projects-bg); color: var(--projects); }
		.icon-tools { background: var(--tools-bg); color: var(--tools); }
		.icon-databases { background: var(--databases-bg); color: var(--databases); }

		/* Status */
		.dot { flex: none; width: 8px; height: 8px; border-radius: 50%; background: var(--up); box-shadow: var(--up-glow); }
		.dot.is-down { background: var(--down); box-shadow: var(--down-glow); }
		.dot.is-off { border: 1px solid var(--off); background: transparent; box-shadow: none; }
		.status { display: inline-flex; align-items: center; gap: 6px; color: var(--up); font-size: 12px; font-weight: 600; white-space: nowrap; }
		.status.is-down { color: var(--down); }
		.status.is-off { color: var(--off); }
		.dot.is-checking { background: var(--off); box-shadow: none; animation: checking 1.2s ease-in-out infinite; }
		.status.is-checking { color: var(--muted); font-weight: 500; }
		@keyframes checking { 50% { opacity: .3; } }

		/* Info column */
		.brand { display: flex; align-items: center; gap: 12px; }
		.brand-name { font-size: 18px; font-weight: 800; line-height: 1.2; }
		.brand-details { color: var(--muted); font-size: 13px; }
		.hero { flex: 1 1 260px; padding: 22px; border: 1px solid var(--hero-border); border-radius: 22px; background: var(--hero); color: #fff; box-shadow: 0 18px 50px rgba(124, 58, 237, .35); }
		.hero-label { color: var(--hero-muted); font-size: 12px; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; }
		.hero-version { margin-top: 4px; font-size: 52px; font-weight: 800; letter-spacing: -.02em; line-height: 1.05; }
		.hero-full { color: var(--hero-muted); font: 14px var(--mono); }
		.facts { display: flex; flex-direction: column; gap: 4px; margin: 14px 0 0; font-size: 13px; }
		.facts div { display: flex; justify-content: space-between; gap: 12px; }
		.facts dt { color: var(--hero-muted); }
		.facts dd { margin: 0; font-family: var(--mono); text-align: right; }
		.hero a { display: inline-block; margin-top: 14px; color: #fff; font: 600 13px var(--mono); text-decoration: underline; }
		.health { display: flex; flex: 1 1 260px; flex-direction: column; gap: 10px; padding: 20px; }
		.health-head { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; }
		.health-head strong { font-weight: 800; }
		.health-head .status { font-size: 13px; }
		.services { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 6px 24px; margin: 0; padding: 0; font-size: 14px; list-style: none; }
		.services li { display: flex; align-items: center; gap: 10px; }
		.services .name { flex: 1 1 auto; }
		.services .hint { color: var(--muted); font: 12px var(--mono); }
		.disabled { display: flex; flex-direction: column; gap: 6px; padding-top: 10px; border-top: 1px solid var(--border); color: var(--muted); }
		.disabled-title { font-size: 12px; }
		.restart { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; }
		.restart-button { display: inline-flex; align-items: center; gap: 8px; min-height: 44px; padding: 0 16px; border: 0; border-radius: 12px; background: var(--gradient); color: #fff; font: 600 14px var(--font); cursor: pointer; box-shadow: 0 6px 20px rgba(219, 39, 119, .35); }
		.restart-button:hover { filter: brightness(1.08); }
		.restart-button:disabled { box-shadow: none; cursor: progress; opacity: .6; }
		.restart-option { display: flex; align-items: center; gap: 8px; color: var(--muted); font-size: 13px; cursor: pointer; }
		.restart-option .nowrap { white-space: nowrap; }
		.restart-option input { width: 16px; height: 16px; margin: 0; accent-color: var(--accent); cursor: pointer; }
		.restart-status { margin: 0; font-size: 13px; white-space: normal; }
		.restart-status[hidden] { display: none; }
		.restart-output { width: 100%; max-height: 180px; margin: 0; padding: 10px 12px; overflow: auto; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); color: var(--muted); font: 12px/1.45 var(--mono); white-space: pre-wrap; overflow-wrap: anywhere; }
		.compose { color: var(--muted); font: 12px var(--mono); }
		.compose code { color: var(--text); }
		.compose code span { white-space: nowrap; }
		.theme { display: flex; align-items: center; gap: 10px; color: var(--muted); font-size: 12px; }
		.theme-switch { display: flex; gap: 2px; padding: 3px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px); }
		.theme-option { display: flex; align-items: center; justify-content: center; width: 40px; height: 32px; border: 0; border-radius: 9px; background: transparent; color: var(--muted); cursor: pointer; }
		.theme-option:hover { background: var(--raised); color: var(--text); }
		.theme-option[aria-pressed="true"] { background: var(--raised); color: var(--accent); box-shadow: inset 0 0 0 1px var(--border); }
		.notice { padding: 12px 16px; border: 1px solid var(--notice-border); border-radius: 14px; background: var(--notice-bg); color: var(--notice); }

		/* Projects */
		.tabs { display: flex; flex-wrap: wrap; gap: 4px; padding: 4px; border: 1px solid var(--border); border-radius: 14px; background: var(--surface); -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px); }
		.tab { min-width: 52px; min-height: 44px; padding: 0 14px; border: 0; border-radius: 10px; background: transparent; color: var(--muted); font: 500 14px var(--mono); cursor: pointer; }
		.tab:hover { background: var(--raised); color: var(--text); }
		.tab[aria-pressed="true"] { background: var(--gradient); color: #fff; font-weight: 600; box-shadow: 0 6px 20px rgba(219, 39, 119, .35); }
		.project { align-items: center; gap: 14px; padding: 12px 16px; }
		.project-text { display: flex; flex: 1 1 auto; flex-direction: column; min-width: 0; }
		.project-name { font: 700 15px var(--mono); overflow-wrap: anywhere; }
		.project-url { overflow: hidden; color: var(--muted); font: 12px var(--mono); text-overflow: ellipsis; white-space: nowrap; }
		.arrow { flex: none; color: var(--muted); }
		.empty { margin: 0; color: var(--muted); }

		/* Projects view switch (root folders or tree), and the tree tools */
		.projects-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; }
		.view-switch { display: flex; gap: 2px; padding: 3px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); -webkit-backdrop-filter: blur(20px); backdrop-filter: blur(20px); }
		.view-option { display: flex; align-items: center; gap: 8px; min-height: 36px; padding: 0 14px; border: 0; border-radius: 9px; background: transparent; color: var(--muted); font: 500 14px var(--font); cursor: pointer; }
		.view-option:hover { background: var(--raised); color: var(--text); }
		.view-option[aria-pressed="true"] { background: var(--raised); color: var(--accent); font-weight: 600; box-shadow: inset 0 0 0 1px var(--border); }
		.tree-tools { display: flex; flex: 1 1 auto; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 8px; }
		.filter { display: flex; flex: 0 1 300px; align-items: center; gap: 8px; min-width: min(220px, 100%); height: 40px; padding: 0 12px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); color: var(--muted); }
		.filter:focus-within { border-color: var(--hover-ring); }
		.filter input { flex: 1 1 auto; min-width: 0; border: 0; background: transparent; color: var(--text); font: 14px var(--mono); outline: none; }
		.text-button { height: 40px; padding: 0 12px; border: 1px solid var(--border); border-radius: 12px; background: var(--surface); color: var(--text); font: 500 13px var(--font); white-space: nowrap; cursor: pointer; }
		.text-button:hover { border-color: var(--hover-ring); }

		/* Projects tree, as high as the screen as Tools and Databases are on its right */
		.tree-card { padding: 8px; }
		.tree-scroll { max-height: max(320px, calc(100vh - 240px)); overflow: auto; }
		.tree, .tree ul { margin: 0; padding: 0; list-style: none; }
		.tree ul { margin-left: 18px; padding-left: 12px; border-left: 1px solid var(--border); }
		.tree-row { display: flex; align-items: center; gap: 10px; width: 100%; min-height: 40px; padding: 4px 10px; border: 0; border-radius: 10px; background: transparent; color: var(--text); font: 14px var(--mono); text-align: left; text-decoration: none; cursor: pointer; }
		.tree-row:hover { background: var(--raised); text-decoration: none; }
		.chevron { display: flex; flex: none; color: var(--muted); transition: transform .15s; }
		.tree-group[aria-expanded="true"] .chevron { transform: rotate(90deg); }
		.tree-folder { display: flex; flex: none; color: var(--muted); }
		.tree-name { min-width: 0; overflow-wrap: anywhere; }
		.tree-group .tree-name { font-weight: 600; }
		.tree-app .tree-name { flex: 0 1 auto; font-weight: 700; }
		.tree-prefix { color: var(--muted); font-weight: 400; }
		.tree mark { border-radius: 3px; background: var(--projects-bg); color: var(--projects); font-weight: 700; }
		.count { flex: none; margin-left: auto; padding: 1px 9px; border-radius: 999px; background: var(--projects-bg); color: var(--projects); font: 600 12px var(--font); }
		.tree-app { padding-left: 36px; }
		.tree-url { flex: 1 1 auto; min-width: 0; overflow: hidden; color: var(--muted); font-size: 12px; text-align: right; text-overflow: ellipsis; white-space: nowrap; }
		.tree-app .arrow { opacity: .35; }
		.tree-app:hover .arrow, .tree-app:focus-visible .arrow { opacity: 1; }
		.tree-message { margin: 12px 10px; color: var(--muted); }
		.tree-note { margin: 8px 10px 4px; color: var(--muted); font-size: 12px; }
		.tree-note code { color: var(--text); }

		/* Favorites: starred in the tree, shown in the favorites view */
		.favorite { display: flex; align-items: center; gap: 4px; padding-right: 10px; transition: border-color .15s, box-shadow .15s, transform .15s; }
		.favorite:not(.is-missing):hover { border-color: var(--hover-ring); box-shadow: var(--hover-shadow), inset 0 1px 0 var(--edge); transform: translateY(-1px); }
		.favorite-link { display: flex; flex: 1 1 auto; align-items: center; gap: 14px; min-width: 0; padding: 12px 0 12px 16px; color: var(--text); text-decoration: none; }
		a.favorite-link:hover { text-decoration: none; }
		.favorite.is-missing .icon { opacity: .5; }
		.favorite.is-missing .project-name { color: var(--muted); }
		.star { display: flex; flex: none; align-items: center; justify-content: center; width: 36px; height: 36px; padding: 0; border: 0; border-radius: 10px; background: transparent; color: var(--muted); cursor: pointer; }
		.star:hover { background: var(--raised); color: var(--star); }
		.star[aria-pressed="true"] { color: var(--star); }
		.star[aria-pressed="true"] svg { fill: currentColor; }
		.star[aria-busy="true"] { cursor: progress; }
		.tree-leaf { display: flex; align-items: center; gap: 2px; border-radius: 10px; }
		.tree-leaf:hover { background: var(--raised); }
		.tree-leaf .tree-app { flex: 1 1 auto; min-width: 0; }
		.tree-leaf .tree-app:hover { background: transparent; }
		.tree-leaf .star[aria-pressed="false"] { opacity: .45; }
		.tree-leaf:hover .star, .tree-leaf .star:focus-visible { opacity: 1; }

		/* Tools */
		.tool { align-items: flex-start; gap: 14px; padding: 14px 16px; }
		.tool-text { display: flex; flex: 1 1 auto; flex-direction: column; gap: 2px; min-width: 0; }
		.tool-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; font-weight: 700; }
		.tool-description { color: var(--muted); font-size: 14px; }
		.tool-url { color: var(--link); font: 13px var(--mono); }
		.tool-details { color: var(--muted); font-size: 12px; }

		/* Databases */
		.database { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 24px; padding: 12px 16px; }
		.database-name { display: flex; align-items: center; gap: 12px; min-width: 150px; font-weight: 700; }
		.address { display: flex; align-items: center; gap: 8px; font-size: 13px; }
		.address-label { color: var(--muted); }
		.copy { display: flex; align-items: center; justify-content: center; width: 40px; height: 34px; border: 1px solid var(--border); border-radius: 10px; background: var(--raised); color: var(--text); cursor: pointer; }
		.copy:hover { border-color: var(--hover-ring); }
		.copy.is-copied { color: var(--up); }
		.copy.is-failed { border-color: var(--down); color: var(--down); }
		.toast { position: fixed; bottom: 24px; left: 50%; z-index: 10; max-width: calc(100% - 32px); margin: 0; padding: 10px 16px; border: 1px solid var(--border); border-radius: 12px; background: var(--bg); color: var(--text); font-size: 14px; box-shadow: 0 10px 30px rgba(0, 0, 0, .18); transform: translateX(-50%); }

		/* Entry points */
		.table-card { overflow-x: auto; }
		.entries { width: 100%; min-width: 560px; border-collapse: separate; border-spacing: 0; font-size: 14px; }
		.entries th, .entries td { padding: 7px 20px; border-bottom: 1px solid var(--border); text-align: left; white-space: nowrap; }
		.entries tbody tr:last-child > * { border-bottom: 0; }
		.entries thead th { color: var(--muted); font-size: 12px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; }
		.entries tbody th { font-weight: 700; }
		.entries .is-current > * { background: var(--current); }
		.entries a { font: 13px var(--mono); }
		.here { margin-left: 8px; padding: 2px 10px; border-radius: 999px; background: var(--gradient); color: #fff; font-size: 11px; font-weight: 600; }

		@media (max-width: 640px) {
			.wrap { gap: 24px; padding: 16px; }
			.tree ul { margin-left: 12px; padding-left: 8px; }
			.tree-url { display: none; }
			.view-option { gap: 6px; padding: 0 8px; }
		}
		@media (prefers-reduced-motion: reduce) {
			a.card { transition: none; }
			a.card:hover { transform: none; }
			.favorite { transition: none; }
			.favorite:not(.is-missing):hover { transform: none; }
			.dot.is-checking { animation: none; }
			.chevron { transition: none; }
		}
	</style>
	<style id="dark-theme" media="<?= escape(THEMES[$theme]['dark_media']) ?>">
		/* Dark theme, its media attribute follows the theme switch */
		:root {
			color-scheme: dark;
			--bg: #08070f;
			--surface: rgba(255, 255, 255, .05);
			--raised: rgba(255, 255, 255, .09);
			--border: rgba(255, 255, 255, .1);
			--edge: rgba(255, 255, 255, .07);
			--text: #eeedf7;
			--muted: #a3a1b8;
			--link: #c4b5fd;
			--accent: #a78bfa;
			--up: #4ade80;
			--up-glow: 0 0 0 3px rgba(74, 222, 128, .16), 0 0 12px rgba(74, 222, 128, .65);
			--down: #f87171;
			--down-glow: 0 0 0 3px rgba(248, 113, 113, .18), 0 0 12px rgba(248, 113, 113, .6);
			--off: #6e6c82;
			--current: rgba(167, 139, 250, .13);
			--hero-muted: rgba(255, 255, 255, .8);
			--hero-border: rgba(255, 255, 255, .18);
			--projects: #c4b5fd;
			--projects-bg: rgba(139, 92, 246, .18);
			--tools: #f9a8d4;
			--tools-bg: rgba(236, 72, 153, .16);
			--databases: #67e8f9;
			--databases-bg: rgba(34, 211, 238, .14);
			--hover-ring: rgba(167, 139, 250, .55);
			--hover-shadow: 0 10px 32px rgba(124, 58, 237, .28);
			--notice: #fcd34d;
			--notice-bg: rgba(245, 158, 11, .12);
			--notice-border: rgba(245, 158, 11, .3);
			--star: #fbbf24;
			--aurora-1: radial-gradient(900px 560px at 6% -8%, rgba(124, 58, 237, .38), transparent 62%);
			--aurora-2: radial-gradient(760px 520px at 100% 4%, rgba(14, 165, 233, .22), transparent 60%);
			--aurora-3: radial-gradient(820px 600px at 55% 115%, rgba(219, 39, 119, .2), transparent 62%);
		}
	</style>
</head>
<body<?= ($preferencesProblem === null) ? ' data-save-preferences' : '' ?>>
<div class="wrap<?= $isTreeView ? ' is-tree-view' : '' ?>">
	<aside class="side">
		<div class="brand">
			<span class="icon icon-brand"><?= render_icon('box', 22) ?></span>
			<div>
				<div class="brand-name">Docker environment</div>
				<div class="brand-details"><?= escape($requestHost) ?> · <?= escape($serverSoftware) ?></div>
			</div>
		</div>

		<div class="side-cards">
			<div class="hero">
				<div class="hero-label">Running on</div>
				<div class="hero-version">PHP <?= escape(PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION) ?></div>
				<div class="hero-full"><?= escape(PHP_VERSION) ?></div>
				<dl class="facts">
					<div><dt>Port</dt><dd><?= escape((string) $requestPort) ?><?= $requestHttps ? ' (HTTPS)' : '' ?></dd></div>
					<div><dt>X-PHP-Version</dt><dd><?= ($requestedPhpVersion !== '') ? escape($requestedPhpVersion) : 'not sent' ?></dd></div>
					<div><dt>Xdebug</dt><dd><?= ($xdebugMode !== null) ? escape($xdebugMode) : 'not loaded' ?></dd></div>
				</dl>
				<?php if ($hasPhpInfo): ?>
					<a href="./phpinfo.php">phpinfo() →</a>
				<?php endif; ?>
			</div>

			<?php if ($isConfigurationAvailable): ?>
				<div class="card health">
					<div class="health-head">
						<strong>Health</strong>
						<span class="status is-checking" id="health-count" aria-live="polite">checking…</span>
					</div>
					<ul class="services">
						<?php foreach ($healthItems as $item): ?>
							<li data-probe="<?= escape(implode(' ', $item['probes'])) ?>" data-hint="<?= escape($item['hint']) ?>"><span class="dot is-checking"></span><span class="name"><?= escape($item['label']) ?></span><span class="sr-only status-text">checking</span><span class="hint"><?= escape($item['hint']) ?></span></li>
						<?php endforeach; ?>
					</ul>
					<?php if (count($disabledServices) > 0): ?>
						<div class="disabled">
							<div class="disabled-title">Disabled, set in .env.local</div>
							<ul class="services">
								<?php foreach ($disabledServices as $service): ?>
									<li><span class="dot is-off"></span><span class="name"><?= escape($service['label']) ?></span><span class="hint"><?= escape($service['env']) ?></span></li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>

		<?php if ($isWebhookEnabled): ?>
			<div class="restart">
				<button type="button" class="restart-button" id="restart-button" data-confirm="Restart the environment with docker compose up? Containers whose configuration changed are recreated, which interrupts what they are running." data-confirm-force="Recreate every container of the environment (docker compose up --force-recreate)? Every service, databases included, is interrupted for a moment."><?= render_icon('restart', 18) ?>Restart environment</button>
				<label class="restart-option"><input type="checkbox" id="restart-force"><span>Recreate every container <span class="nowrap">(applies conf/ changes)</span></span></label>
				<p class="status restart-status" id="restart-status" role="status" hidden><span class="dot"></span><span class="restart-message"></span></p>
				<pre class="restart-output" id="restart-output" hidden></pre>
			</div>
		<?php endif; ?>

		<div class="compose">Changed .env.local? <?= $isWebhookEnabled ? 'Restart the environment, or run' : 'Run' ?><br><code><span>docker compose</span> <span>--env-file .env.local</span> <span>up -d</span></code></div>

		<div class="theme">
			<span id="theme-label">Theme</span>
			<div class="theme-switch" role="group" aria-labelledby="theme-label">
				<?php foreach (THEMES as $themeName => $themeOption): ?>
					<button type="button" class="theme-option" data-theme="<?= escape($themeName) ?>" data-dark-media="<?= escape($themeOption['dark_media']) ?>" aria-pressed="<?= ($themeName === $theme) ? 'true' : 'false' ?>" aria-label="<?= escape($themeOption['label']) ?>" title="<?= escape($themeOption['label']) ?>"><?= render_icon($themeOption['icon'], 16) ?></button>
				<?php endforeach; ?>
			</div>
		</div>
	</aside>

	<main class="content">
		<?php if (!$isConfigurationAvailable): ?>
			<div class="notice">
				Services configuration isn't available to PHP, so services and ports can't be listed.
				Recreate the containers to pass it: <code>docker compose --env-file .env.local up -d</code>
			</div>
		<?php endif; ?>
		<?php if ($preferencesProblem !== null): ?>
			<p class="notice"><?= escape($preferencesProblem) ?></p>
		<?php endif; ?>

		<section aria-labelledby="projects-title" id="projects" data-base="<?= escape($projectsBaseUrl) ?>">
			<div class="section-head">
				<div>
					<h1 id="projects-title">Projects</h1>
					<p id="projects-hint"><?= escape($projectsHint) ?></p>
				</div>
				<?php if (count($projectTabs) > 0 && count($projects) > 0): ?>
					<div class="tabs" role="group" aria-label="PHP version used by the project links">
						<?php foreach ($projectTabs as $tab): ?>
							<button type="button" class="tab" aria-pressed="<?= $tab['is_current'] ? 'true' : 'false' ?>" data-base="<?= escape($tab['url']) ?>" data-hint="<?= escape($tab['hint']) ?>"><?= escape($tab['tab']) ?></button>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>
			<?php if (count($projects) > 0): ?>
				<div class="projects-toolbar">
					<div class="view-switch" role="group" aria-label="Projects view" data-default-view="<?= escape(DEFAULT_PROJECTS_VIEW) ?>">
						<?php foreach (PROJECTS_VIEWS as $viewName => $viewOption): ?>
							<?php // The favorites view is offered once there are favorites ?>
							<button type="button" class="view-option" data-view="<?= escape($viewName) ?>" aria-pressed="<?= ($viewName === $projectsView) ? 'true' : 'false' ?>"<?= ($viewName === 'favorites' && count($favorites) === 0) ? ' hidden' : '' ?>><?= render_icon($viewOption['icon'], 16) ?><?= escape($viewOption['label']) ?></button>
						<?php endforeach; ?>
					</div>
					<div class="tree-tools" id="tree-tools"<?= $isTreeView ? '' : ' hidden' ?>>
						<label class="filter"><?= render_icon('search', 16) ?><span class="sr-only">Filter projects</span><input type="search" id="projects-filter" placeholder="Filter projects" autocomplete="off" spellcheck="false"></label>
						<button type="button" class="text-button" id="tree-expand">Expand all</button>
						<button type="button" class="text-button" id="tree-collapse">Collapse all</button>
					</div>
				</div>
				<div class="card tree-card" id="projects-tree"<?= $isTreeView ? '' : ' hidden' ?>>
					<div class="tree-scroll">
						<p class="tree-message" id="tree-message">Searching for projects…</p>
						<ul class="tree" id="tree-root"></ul>
					</div>
					<p class="tree-note"><span id="tree-count"></span>Folders with an <?= render_code_list(PROJECT_INDEX_FILES, 'or') ?>, up to <?= escape((string) PROJECTS_MAX_DEPTH) ?> levels below <code>html/</code>, skipping <?= render_code_list(PROJECTS_IGNORED_FOLDERS, 'and') ?>. Single subfolders are merged.<?= ($preferencesProblem === null) ? ' Starred projects are shown in the Favorites view.' : '' ?></p>
					<p class="sr-only" aria-live="polite" id="tree-live"></p>
				</div>
				<?php if ($preferencesProblem === null): ?>
					<?php // Favorite cards are rendered by the page, which renders them again once a star is clicked ?>
					<div class="grid" id="projects-favorites" data-favorites="<?= escape((string) json_encode($favorites, JSON_RESPONSE_FLAGS)) ?>"<?= ($projectsView === 'favorites') ? '' : ' hidden' ?>></div>
				<?php endif; ?>
				<div class="grid" id="projects-roots"<?= ($projectsView === 'roots') ? '' : ' hidden' ?>>
					<?php foreach ($projects as $project): ?>
						<?php $projectUrl = $projectsBaseUrl.rawurlencode($project).'/'; ?>
						<a class="card project" href="<?= escape($projectUrl) ?>" data-project="<?= escape($project) ?>">
							<span class="icon icon-projects"><?= render_icon('folder') ?></span>
							<span class="project-text">
								<span class="project-name"><?= escape($project) ?></span>
								<span class="project-url"><?= escape(format_url($projectUrl)) ?></span>
							</span>
							<span class="arrow"><?= render_icon('arrow', 18) ?></span>
						</a>
					<?php endforeach; ?>
				</div>
			<?php else: ?>
				<p class="empty">No project in the HTML folder yet.</p>
			<?php endif; ?>
		</section>

		<?php if ($isConfigurationAvailable): ?>
			<?php ob_start(); ?>
			<div class="extras" id="extras">
				<?php if (count($enabledTools) > 0): ?>
					<section aria-labelledby="tools-title">
						<h2 id="tools-title">Tools</h2>
						<div class="grid grid-fit">
							<?php foreach ($enabledTools as $tool): ?>
								<a class="card tool" href="<?= escape($tool['url'] ?? '#') ?>">
									<span class="icon icon-tools"><?= render_icon($tool['icon']) ?></span>
									<span class="tool-text">
										<span class="tool-head"><?= escape($tool['label']) ?> <?= render_status($tool['probe']) ?></span>
										<span class="tool-description"><?= escape($tool['description']) ?></span>
										<?php if ($tool['url'] !== null): ?>
											<span class="tool-url"><?= escape(rtrim(format_url($tool['url']), '/')) ?> ↗</span>
										<?php endif; ?>
										<?php if ($tool['details'] !== null): ?>
											<span class="tool-details"><?= escape($tool['details']) ?></span>
										<?php endif; ?>
									</span>
								</a>
							<?php endforeach; ?>
						</div>
					</section>
				<?php endif; ?>

				<section aria-labelledby="databases-title">
					<h2 id="databases-title">Databases</h2>
					<div class="grid grid-databases">
						<?php foreach ($databases as $database): ?>
							<div class="card database">
								<div class="database-name">
									<span class="icon icon-databases"><?= render_icon('database') ?></span>
									<?= escape($database['label']) ?>
									<?= render_dot($database['probe']) ?>
								</div>
								<div class="address"><span class="address-label">host</span><code><?= escape($database['from_host']) ?></code><?= render_copy_button($database['from_host']) ?></div>
								<div class="address"><span class="address-label">container</span><code><?= escape($database['from_containers']) ?></code><?= render_copy_button($database['from_containers']) ?></div>
							</div>
						<?php endforeach; ?>
					</div>
				</section>
			</div>
			<?php
			// Tools and Databases: under the projects with the root folders view, in a column on the right with the tree view
			$extras = (string) ob_get_clean();
			if (!$isTreeView) {
				echo $extras;
			}
			?>

			<?php foreach ($enabledWebServers as $webServer): ?>
				<section aria-labelledby="entries-<?= escape($webServer['container']) ?>-title">
					<div class="section-head">
						<h2 id="entries-<?= escape($webServer['container']) ?>-title">Web server (<?= escape($webServer['label']) ?>) entry points</h2>
						<p><?= escape($webServer['label']) ?><span data-probe="<?= escape($webServer['probe']) ?>" data-down-note hidden> (down)</span> · auto ports follow the X-PHP-Version header</p>
					</div>
					<div class="card table-card">
						<table class="entries">
							<thead>
								<tr>
									<th scope="col" style="width: 34%">Entry point</th>
									<th scope="col" style="width: 40%">URL</th>
									<th scope="col" style="width: 26%">PHP-FPM</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ($webServer['entries'] as $entry): ?>
									<tr<?= $entry['is_current'] ? ' class="is-current"' : '' ?>>
										<th scope="row"><?= escape($entry['label']) ?><?php if ($entry['is_current']): ?><span class="here">you are here</span><?php endif; ?></th>
										<td><a href="<?= escape($entry['url']) ?>"><?= escape(rtrim(format_url($entry['url']), '/')) ?></a></td>
										<td><?= ($entry['php_probe'] !== null) ? render_status($entry['php_probe']) : '<span class="muted">Chosen by the header</span>' ?></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</section>
			<?php endforeach; ?>
		<?php endif; ?>
	</main>
	<?php if ($isTreeView && isset($extras)) {
		echo $extras;
	} ?>
</div>

<p class="sr-only" aria-live="polite" id="live-feedback"></p>
<p class="toast" role="alert" id="error-toast" hidden></p>
<template id="icon-check"><?= render_icon('check', 16) ?></template>
<template id="icon-cross"><?= render_icon('cross', 16) ?></template>
<template id="icon-folder"><?= render_icon('folder', 18) ?></template>
<template id="icon-chevron"><?= render_icon('chevron', 16) ?></template>
<template id="icon-arrow"><?= render_icon('arrow', 16) ?></template>
<template id="icon-project"><?= render_icon('folder') ?></template>
<template id="icon-star"><?= render_icon('star', 18) ?></template>
<script>
	(function () {
		// Feedback for screen readers, and errors shown for a moment at the bottom of the page
		var liveFeedback = document.getElementById('live-feedback');
		var errorToast = document.getElementById('error-toast');
		var errorToastTimeout = null;

		function showError(message) {
			clearTimeout(errorToastTimeout);
			errorToast.hidden = false;
			errorToast.textContent = message;
			errorToastTimeout = setTimeout(function () {
				errorToast.hidden = true;
			}, 5000);
		}

		// Preferences (theme, projects view, favorites) are saved in a file of the environment, so that they are the same for every browser and port.
		// The page answers with the favorites.
		var canSavePreferences = document.body.hasAttribute('data-save-preferences');

		function savePreferences(change) {
			return fetch('?preferences', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(change), cache: 'no-store'})
				.then(function (response) {
					return response.json().then(function (result) {
						if (!response.ok || !result.favorites) {
							throw new Error(result.error || 'HTTP ' + response.status);
						}

						return result;
					}, function () {
						throw new Error('HTTP ' + response.status);
					});
				});
		}

		// The theme and the projects view change at once, a failure to save them is reported
		function savePreference(change, name) {
			if (canSavePreferences) {
				savePreferences(change).catch(function (error) {
					showError('Couldn\'t save the ' + name + ': ' + error.message);
				});
			}
		}

		// Project links follow the selected entry point (PHP version), in both views. data-project holds the project path below the HTML folder.
		var projectsSection = document.getElementById('projects');
		var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab[data-base]'));
		var projectsHint = document.getElementById('projects-hint');

		function updateProjectLink(link) {
			var url = projectsSection.dataset.base + link.dataset.project.split('/').map(encodeURIComponent).join('/') + '/';
			link.href = url;
			link.querySelector('.project-url').textContent = url.replace(/^http:\/\//, '');
		}

		tabs.forEach(function (tab) {
			tab.addEventListener('click', function () {
				tabs.forEach(function (otherTab) {
					otherTab.setAttribute('aria-pressed', (otherTab === tab) ? 'true' : 'false');
				});
				projectsSection.dataset.base = tab.dataset.base;
				Array.prototype.slice.call(document.querySelectorAll('a[data-project]')).forEach(updateProjectLink);
				projectsHint.textContent = tab.dataset.hint;
			});
		});

		// Projects view: favorites, root folders, or the tree of the folders holding a project, fetched once shown as searching the HTML folder takes up to a second
		var viewSwitch = document.querySelector('.view-switch');
		if (viewSwitch !== null) {
			var wrap = document.querySelector('.wrap');
			var extras = document.getElementById('extras');
			var viewOptions = Array.prototype.slice.call(viewSwitch.querySelectorAll('.view-option'));
			var rootsGrid = document.getElementById('projects-roots');
			var treeCard = document.getElementById('projects-tree');
			var treeTools = document.getElementById('tree-tools');
			var treeRoot = document.getElementById('tree-root');
			var treeMessage = document.getElementById('tree-message');
			var treeCount = document.getElementById('tree-count');
			var treeLive = document.getElementById('tree-live');
			var filter = document.getElementById('projects-filter');
			var folderIcon = document.getElementById('icon-folder').innerHTML;
			var chevronIcon = document.getElementById('icon-chevron').innerHTML;
			var arrowIcon = document.getElementById('icon-arrow').innerHTML;
			var projectIcon = document.getElementById('icon-project').innerHTML;
			var starIcon = document.getElementById('icon-star').innerHTML;
			var favoritesGrid = document.getElementById('projects-favorites');
			var favoritesOption = viewSwitch.querySelector('.view-option[data-view="favorites"]');
			var favoritePaths = [];
			var isTreeRequested = false;
			var groups = [];
			var branches = [];
			var leaves = [];
			var savedExpansion = null;

			var createElement = function (tagName, className, text) {
				var element = document.createElement(tagName);
				if (className) {
					element.className = className;
				}
				if (text !== undefined) {
					element.textContent = text;
				}

				return element;
			};

			var createIcon = function (className, icon) {
				var element = createElement('span', className);
				element.innerHTML = icon;

				return element;
			};

			var countProjects = function (node) {
				return node.children ? node.children.reduce(function (sum, child) { return sum + countProjects(child); }, 0) : 1;
			};

			// Name of a project: its merged parent folders in grey, then its own folder, the filter matches marked
			var renderName = function (container, name, query) {
				var cut = name.lastIndexOf('/') + 1;
				var lowerName = name.toLowerCase();
				var matches = [];
				for (var index = (query === '') ? -1 : lowerName.indexOf(query); index !== -1; index = lowerName.indexOf(query, index + query.length)) {
					matches.push([index, index + query.length]);
				}
				var cuts = [0, cut, name.length];
				matches.forEach(function (match) {
					cuts.push(match[0], match[1]);
				});
				cuts.sort(function (a, b) { return a - b; });

				container.textContent = '';
				var prefix = (cut > 0) ? container.appendChild(createElement('span', 'tree-prefix')) : null;
				for (var i = 0; i < cuts.length - 1; i++) {
					if (cuts[i] === cuts[i + 1]) {
						continue;
					}
					var text = name.slice(cuts[i], cuts[i + 1]);
					var isMatch = matches.some(function (match) { return cuts[i] >= match[0] && cuts[i] < match[1]; });
					((cuts[i] < cut) ? prefix : container).appendChild(isMatch ? createElement('mark', null, text) : document.createTextNode(text));
				}
			};

			// Star of a project, pressed when it is a favorite
			var setStar = function (star, isFavorite) {
				star.setAttribute('aria-pressed', isFavorite ? 'true' : 'false');
				star.title = isFavorite ? 'Remove from favorites' : 'Add to favorites';
			};

			var createStar = function (path) {
				var star = createElement('button', 'star');
				star.type = 'button';
				star.dataset.path = path;
				star.setAttribute('aria-label', 'Favorite ' + path);
				star.innerHTML = starIcon;
				setStar(star, favoritePaths.indexOf(path) !== -1);

				return star;
			};

			// Favorite cards, in the order of the page that sent them; a folder that is no longer a project stays until it is removed.
			// The favorites view is offered once there are favorites, and left for the root folders once the last one is removed.
			var renderFavorites = function (favorites) {
				favoritePaths = favorites.map(function (favorite) { return favorite.path; });
				favoritesGrid.textContent = '';
				favorites.forEach(function (favorite) {
					var cut = favorite.path.lastIndexOf('/') + 1;
					var card = favoritesGrid.appendChild(createElement('div', 'card favorite' + (favorite.found ? '' : ' is-missing')));
					var link = card.appendChild(createElement(favorite.found ? 'a' : 'span', 'favorite-link'));
					link.appendChild(createIcon('icon icon-projects', projectIcon));
					var text = link.appendChild(createElement('span', 'project-text'));
					text.appendChild(createElement('span', 'project-name', favorite.path.slice(cut)));
					text.appendChild(createElement('span', 'project-url', favorite.found ? '' : 'Not found in html/' + favorite.path.slice(0, cut)));
					if (favorite.found) {
						link.dataset.project = favorite.path;
						updateProjectLink(link);
					}
					card.appendChild(createStar(favorite.path));
				});
				favoritesOption.hidden = (favorites.length === 0);
				if (favorites.length === 0 && !favoritesGrid.hidden) {
					selectView(viewSwitch.dataset.defaultView);
				}
				leaves.forEach(function (leaf) {
					setStar(leaf.lastChild, favoritePaths.indexOf(leaf.lastChild.dataset.path) !== -1);
				});
			};

			// The star changes once the favorites are saved, so that it never shows a change that failed
			var changeFavorite = function (star) {
				var path = star.dataset.path;
				var isFavorite = (star.getAttribute('aria-pressed') !== 'true');
				if (star.getAttribute('aria-busy') === 'true') {
					return;
				}
				star.setAttribute('aria-busy', 'true');
				savePreferences({favorite: path, starred: isFavorite})
					.then(function (result) {
						renderFavorites(result.favorites);
						liveFeedback.textContent = path + (isFavorite ? ' added to the favorites' : ' removed from the favorites');
					})
					.catch(function (error) {
						showError('Couldn\'t ' + (isFavorite ? 'add ' + path + ' to' : 'remove ' + path + ' from') + ' the favorites: ' + error.message);
					})
					.then(function () {
						star.removeAttribute('aria-busy');
					});
			};

			var setExpanded = function (button, isExpanded) {
				button.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
				button.nextElementSibling.hidden = !isExpanded;
			};

			// Folders of the first level are expanded, the others collapsed
			var renderNodes = function (nodes, parentPath, depth, list) {
				nodes.forEach(function (node) {
					var path = (parentPath === '') ? node.name : parentPath + '/' + node.name;
					var item = list.appendChild(createElement('li'));
					if (node.children) {
						var count = countProjects(node);
						var button = item.appendChild(createElement('button', 'tree-row tree-group'));
						button.type = 'button';
						button.appendChild(createIcon('chevron', chevronIcon));
						button.appendChild(createIcon('tree-folder', folderIcon));
						button.appendChild(createElement('span', 'tree-name', node.name));
						button.appendChild(createElement('span', 'count', String(count))).appendChild(createElement('span', 'sr-only', (count === 1) ? ' project' : ' projects'));
						item.appendChild(createElement('ul'));
						setExpanded(button, depth === 0);
						groups.push(button);
						branches.push(item);
						renderNodes(node.children, path, depth + 1, item.lastChild);
					} else {
						item.className = 'tree-leaf';
						item.dataset.path = path.toLowerCase();
						var link = item.appendChild(createElement('a', 'tree-row tree-app'));
						link.dataset.project = path;
						link.dataset.name = node.name;
						link.appendChild(createIcon('tree-folder', folderIcon));
						renderName(link.appendChild(createElement('span', 'tree-name')), node.name, '');
						link.appendChild(createElement('span', 'tree-url project-url'));
						link.appendChild(createIcon('arrow', arrowIcon));
						updateProjectLink(link);
						if (favoritesGrid !== null) {
							item.appendChild(createStar(path));
						}
						leaves.push(item);
					}
				});
			};

			// Filter on the project path: matching projects are shown with their parent folders, expanded; the expansion is restored once cleared
			var applyFilter = function () {
				var query = filter.value.trim().toLowerCase();
				if (leaves.length === 0) {
					return;
				}
				if (query !== '' && savedExpansion === null) {
					savedExpansion = groups.map(function (button) { return button.getAttribute('aria-expanded') === 'true'; });
				}

				var matchCount = 0;
				leaves.forEach(function (leaf) {
					var isMatch = (query === '') || (leaf.dataset.path.indexOf(query) !== -1);
					var link = leaf.firstChild;
					leaf.hidden = !isMatch;
					matchCount += isMatch ? 1 : 0;
					renderName(link.querySelector('.tree-name'), link.dataset.name, isMatch ? query : '');
				});
				branches.forEach(function (branch) {
					var hasMatch = branch.querySelector('li:not([hidden]) > .tree-app') !== null;
					branch.hidden = !hasMatch;
					if (query !== '' && hasMatch) {
						setExpanded(branch.firstChild, true);
					}
				});
				if (query === '' && savedExpansion !== null) {
					groups.forEach(function (button, index) {
						setExpanded(button, savedExpansion[index]);
					});
					savedExpansion = null;
				}

				treeMessage.textContent = 'No project matches the filter.';
				treeMessage.hidden = (matchCount > 0);
				treeLive.textContent = (query === '') ? '' : matchCount + ((matchCount === 1) ? ' project matches' : ' projects match');
			};

			var loadTree = function () {
				if (isTreeRequested) {
					return;
				}
				isTreeRequested = true;
				fetch('?projects', {cache: 'no-store'})
					.then(function (response) {
						if (!response.ok) {
							throw new Error('HTTP ' + response.status);
						}

						return response.json();
					})
					.then(function (nodes) {
						var total = nodes.reduce(function (sum, node) { return sum + countProjects(node); }, 0);
						renderNodes(nodes, '', 0, treeRoot);
						treeCount.textContent = total + ((total === 1) ? ' project. ' : ' projects. ');
						treeMessage.textContent = 'No project found in the HTML folder.';
						treeMessage.hidden = (total > 0);
						applyFilter();
					})
					.catch(function (error) {
						// Tried again the next time the tree is shown
						isTreeRequested = false;
						treeMessage.textContent = 'Couldn\'t list the projects (' + error.message + ').';
					});
			};

			treeRoot.addEventListener('click', function (event) {
				var star = event.target.closest('.star');
				if (star !== null) {
					changeFavorite(star);

					return;
				}
				var button = event.target.closest('.tree-group');
				if (button !== null) {
					setExpanded(button, button.getAttribute('aria-expanded') !== 'true');
				}
			});
			document.getElementById('tree-expand').addEventListener('click', function () {
				groups.forEach(function (button) { setExpanded(button, true); });
			});
			document.getElementById('tree-collapse').addEventListener('click', function () {
				groups.forEach(function (button) { setExpanded(button, false); });
			});
			filter.addEventListener('input', applyFilter);

			// Tools and Databases go in a column on the right with the tree, as it takes the height of the screen
			var showView = function (view) {
				var isTree = (view === 'tree');
				viewOptions.forEach(function (option) {
					option.setAttribute('aria-pressed', (option.dataset.view === view) ? 'true' : 'false');
				});
				rootsGrid.hidden = (view !== 'roots');
				if (favoritesGrid !== null) {
					favoritesGrid.hidden = (view !== 'favorites');
				}
				treeCard.hidden = !isTree;
				treeTools.hidden = !isTree;
				wrap.classList.toggle('is-tree-view', isTree);
				if (extras !== null) {
					if (isTree) {
						wrap.appendChild(extras);
					} else {
						projectsSection.parentNode.insertBefore(extras, projectsSection.nextSibling);
					}
				}
				if (isTree) {
					loadTree();
				}
			};

			var selectView = function (view) {
				showView(view);
				savePreference({projects_view: view}, 'projects view');
			};

			viewOptions.forEach(function (option) {
				option.addEventListener('click', function () {
					selectView(option.dataset.view);
				});
			});
			if (favoritesGrid !== null) {
				favoritesGrid.addEventListener('click', function (event) {
					var star = event.target.closest('.star');
					if (star !== null) {
						changeFavorite(star);
					}
				});
				renderFavorites(JSON.parse(favoritesGrid.dataset.favorites));
			}
			if (!treeCard.hidden) {
				loadTree();
			}
		}

		// Theme switch: the dark theme stylesheet follows the chosen option, saved with the other preferences
		var darkTheme = document.getElementById('dark-theme');
		var themeSwitch = document.querySelector('.theme-switch');
		var themeOptions = Array.prototype.slice.call(themeSwitch.querySelectorAll('.theme-option'));
		themeOptions.forEach(function (option) {
			option.addEventListener('click', function () {
				darkTheme.media = option.dataset.darkMedia;
				savePreference({theme: option.dataset.theme}, 'theme');
				themeOptions.forEach(function (otherOption) {
					otherOption.setAttribute('aria-pressed', (otherOption === option) ? 'true' : 'false');
				});
			});
		});

		// Service statuses, fetched one by one once the page is displayed: a stopped service takes about 4 s to fail,
		// so it would otherwise delay the whole page. Elements list their services in data-probe ("host:port", space-separated).
		var statusElements = Array.prototype.slice.call(document.querySelectorAll('[data-probe]'));
		var healthItems = Array.prototype.slice.call(document.querySelectorAll('.health li[data-probe]'));
		var healthCount = document.getElementById('health-count');
		var statuses = {};

		function getProbes(elements) {
			var probes = [];
			elements.forEach(function (element) {
				element.dataset.probe.split(' ').forEach(function (probe) {
					if (probes.indexOf(probe) === -1) {
						probes.push(probe);
					}
				});
			});

			return probes;
		}

		// "down" as soon as one of the services is down, "up" once they all are
		function getStatus(probes) {
			if (probes.some(function (probe) { return statuses[probe] === 'down'; })) {
				return 'down';
			}

			return probes.every(function (probe) { return statuses[probe] === 'up'; }) ? 'up' : 'checking';
		}

		function setStatusClass(element, status) {
			element.classList.remove('is-checking', 'is-up', 'is-down');
			element.classList.add('is-' + status);
		}

		function renderStatuses() {
			statusElements.forEach(function (element) {
				var probes = getProbes([element]);
				var status = getStatus(probes);
				setStatusClass(element, status);
				Array.prototype.slice.call(element.querySelectorAll('.dot')).forEach(function (dot) {
					setStatusClass(dot, status);
				});
				var text = element.querySelector('.status-text');
				if (text !== null) {
					text.textContent = status;
				}
				if (element.getAttribute('role') === 'img') {
					element.title = status;
					element.setAttribute('aria-label', status);
				}
				if (element.hasAttribute('data-down-note')) {
					element.hidden = (status !== 'down');
				}
				if (element.dataset.hint !== undefined) {
					var downNames = probes.filter(function (probe) { return statuses[probe] === 'down'; }).map(function (probe) { return probe.split(':')[0]; });
					element.querySelector('.hint').textContent = (downNames.length > 0) ? downNames.join(', ') + ' down' : element.dataset.hint;
				}
			});

			if (healthCount !== null) {
				var healthProbes = getProbes(healthItems);
				var upCount = healthProbes.filter(function (probe) { return statuses[probe] === 'up'; }).length;
				var status = getStatus(healthProbes);
				var isChecking = healthProbes.some(function (probe) { return statuses[probe] === undefined; });
				setStatusClass(healthCount, isChecking ? 'checking' : status);
				healthCount.textContent = isChecking ? 'checking…' : upCount + '/' + healthProbes.length + ' up';
			}
		}

		getProbes(statusElements).forEach(function (probe) {
			fetch('?status=' + encodeURIComponent(probe), {cache: 'no-store'})
				.then(function (response) {
					return response.ok ? response.json() : {status: 'down'};
				})
				.catch(function () {
					return {status: 'down'};
				})
				.then(function (result) {
					statuses[probe] = (result.status === 'up') ? 'up' : 'down';
					renderStatuses();
				});
		});

		// Restart button: the webhook container runs docker compose up in a one-off container, whose result the page follows
		// before reloading. The page itself may not answer meanwhile, as its containers can be recreated.
		var restartButton = document.getElementById('restart-button');
		var restartStatus = document.getElementById('restart-status');
		var restartOutput = document.getElementById('restart-output');
		var restartForce = document.getElementById('restart-force');
		var RESTART_POLL_DELAY_MS = 2000;
		var RESTART_TIMEOUT_MS = 300000;

		function showRestart(status, message, output) {
			restartStatus.hidden = false;
			setStatusClass(restartStatus, status);
			setStatusClass(restartStatus.querySelector('.dot'), status);
			restartStatus.querySelector('.restart-message').textContent = message;
			restartOutput.textContent = output;
			restartOutput.hidden = (output === '');
		}

		function endRestart(status, message, output) {
			showRestart(status, message, output);
			restartButton.disabled = false;
			restartForce.disabled = false;
		}

		function readJson(response) {
			return response.json().catch(function () {
				return {};
			}).then(function (data) {
				return {ok: response.ok, data: data};
			});
		}

		// Any failure to answer is expected while the containers are recreated: polls again until the timeout
		function pollRestart(startTime, lastError) {
			if (Date.now() - startTime > RESTART_TIMEOUT_MS) {
				endRestart('down', 'No result after ' + (RESTART_TIMEOUT_MS / 60000) + ' minutes' + (lastError ? ' (' + lastError + ')' : '') + '. Check the containers with docker compose ps.', '');

				return;
			}
			setTimeout(function () {
				fetch('?restart_status', {cache: 'no-store'}).then(readJson).then(function (result) {
					var data = result.data;
					if (!result.ok || data.state === 'running') {
						pollRestart(startTime, result.ok ? lastError : data.message);
					} else if (data.state === 'exited' && data.exit_code === 0) {
						showRestart('up', 'Environment restarted, reloading the page…', '');
						setTimeout(function () {
							window.location.reload();
						}, 1000);
					} else if (data.state === 'exited') {
						endRestart('down', 'The restart failed (exit code ' + data.exit_code + '):', data.output || '');
					} else {
						endRestart('down', 'The restart wasn\'t found, it may have been removed. Try again.', '');
					}
				}, function () {
					pollRestart(startTime, lastError);
				});
			}, RESTART_POLL_DELAY_MS);
		}

		if (restartButton !== null) {
			restartButton.addEventListener('click', function () {
				var isForced = restartForce.checked;
				if (!window.confirm(isForced ? restartButton.dataset.confirmForce : restartButton.dataset.confirm)) {
					return;
				}
				restartButton.disabled = true;
				restartForce.disabled = true;
				showRestart('checking', (isForced ? 'Recreating every container…' : 'Restarting…') + ' services may not answer for a moment', '');
				var headers = {};
				headers['<?= RESTART_HEADER ?>'] = '1';
				var body = new URLSearchParams();
				body.append('force', isForced ? '1' : '0');
				fetch('?restart', {method: 'POST', headers: headers, body: body, cache: 'no-store'}).then(readJson).then(function (result) {
					if (result.ok) {
						pollRestart(Date.now(), null);
					} else {
						endRestart('down', result.data.message || 'The restart couldn\'t be started.', '');
					}
				}, function () {
					endRestart('down', 'The restart couldn\'t be started: the page didn\'t answer.', '');
				});
			});
		}

		// Copy buttons, with a fallback when the clipboard API isn't available (non secure context, e.g. WSL IP)
		function copyText(text) {
			if (navigator.clipboard && window.isSecureContext) {
				return navigator.clipboard.writeText(text);
			}

			return new Promise(function (resolve, reject) {
				var textArea = document.createElement('textarea');
				textArea.value = text;
				textArea.setAttribute('readonly', '');
				textArea.style.position = 'fixed';
				textArea.style.opacity = '0';
				document.body.appendChild(textArea);
				textArea.select();
				var isCopied = document.execCommand('copy');
				document.body.removeChild(textArea);
				isCopied ? resolve() : reject();
			});
		}

		var checkIcon = document.getElementById('icon-check').innerHTML;
		var crossIcon = document.getElementById('icon-cross').innerHTML;

		Array.prototype.slice.call(document.querySelectorAll('.copy[data-copy]')).forEach(function (button) {
			var copyIcon = button.innerHTML;
			var resetTimeout = null;

			// Shows the result on the button for a moment
			function showResult(className, icon) {
				clearTimeout(resetTimeout);
				button.classList.remove('is-copied', 'is-failed');
				button.classList.add(className);
				button.innerHTML = icon;
				resetTimeout = setTimeout(function () {
					button.classList.remove(className);
					button.innerHTML = copyIcon;
				}, 1500);
			}

			button.addEventListener('click', function () {
				copyText(button.dataset.copy).then(function () {
					showResult('is-copied', checkIcon);
					liveFeedback.textContent = 'Copied ' + button.dataset.copy;
				}, function () {
					// Clipboard denied or unavailable: the address is selected so that it can be copied by hand
					var range = document.createRange();
					range.selectNodeContents(button.parentNode.querySelector('code'));
					window.getSelection().removeAllRanges();
					window.getSelection().addRange(range);
					showResult('is-failed', crossIcon);
					showError('Couldn\'t copy ' + button.dataset.copy + ', it is selected: copy it with Ctrl+C (⌘C on macOS)');
				});
			});
		});
	})();
</script>
</body>
</html>
