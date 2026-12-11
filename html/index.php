<?php
/**
 * Docker environment dashboard
 *
 * Shows what the Docker environment provides and where to reach it:
 * - the PHP version running this page,
 * - the projects of the HTML folder, with links for each web server entry point (PHP version),
 * - the tools, databases and web server entry points, with their reachability.
 *
 * Services configuration comes from the DOCKER_ENV_* variables that docker-compose.yml passes to the PHP containers.
 * Fonts come from addons/dashboard/fonts, mounted in the PHP containers and served by this page (?font=...) so it works offline.
 * After changing .env.local, recreate the containers (`docker compose --env-file .env.local up -d`) to update this page.
 *
 * The theme follows the system setting by default, with optional light/dark overrides.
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
const ASSETS_FOLDER = '/opt/docker-environment/dashboard';
const FONTS = ['sans' => 'Geist-Variable.woff2', 'mono' => 'GeistMono-Variable.woff2'];
const FONTS_CACHE_SECONDS = 604800;
// Theme choice, kept in a cookie as cookies are shared by every port of the host (unlike localStorage)
const THEME_COOKIE = 'docker_env_theme';
const THEME_COOKIE_MAX_AGE_SECONDS = 31536000;
const DEFAULT_THEME = 'system';
// The dark theme stylesheet applies when its media query matches: following the system, never or always
const THEMES = [
	'system' => ['label' => 'System', 'icon' => 'monitor', 'dark_media' => '(prefers-color-scheme: dark)'],
	'light' => ['label' => 'Light', 'icon' => 'sun', 'dark_media' => 'not all'],
	'dark' => ['label' => 'Dark', 'icon' => 'moon', 'dark_media' => 'all'],
];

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
function get_theme(): string
{
	$theme = $_COOKIE[THEME_COOKIE] ?? null;

	return (is_string($theme) && array_key_exists($theme, THEMES)) ? $theme : DEFAULT_THEME;
}

$theme = get_theme();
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

// Status of a service, fetched by the page for each one once displayed: a stopped service takes about 4 s to fail (name resolution)
if (isset($_GET['status'])) {
	serve_status($_GET['status'], array_merge(...array_column($healthItems, 'probes')));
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
		}
		@media (prefers-reduced-motion: reduce) {
			a.card { transition: none; }
			a.card:hover { transform: none; }
			.dot.is-checking { animation: none; }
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
			--aurora-1: radial-gradient(900px 560px at 6% -8%, rgba(124, 58, 237, .38), transparent 62%);
			--aurora-2: radial-gradient(760px 520px at 100% 4%, rgba(14, 165, 233, .22), transparent 60%);
			--aurora-3: radial-gradient(820px 600px at 55% 115%, rgba(219, 39, 119, .2), transparent 62%);
		}
	</style>
</head>
<body>
<div class="wrap">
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

		<div class="compose">Changed .env.local? Run<br><code><span>docker compose</span> <span>--env-file .env.local</span> <span>up -d</span></code></div>

		<div class="theme">
			<span id="theme-label">Theme</span>
			<div class="theme-switch" role="group" aria-labelledby="theme-label" data-cookie="<?= escape(THEME_COOKIE) ?>" data-cookie-max-age="<?= THEME_COOKIE_MAX_AGE_SECONDS ?>" data-default-theme="<?= escape(DEFAULT_THEME) ?>">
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

		<section aria-labelledby="projects-title">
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
				<div class="grid">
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
</div>

<p class="sr-only" aria-live="polite" id="copy-feedback"></p>
<p class="toast" role="alert" id="copy-error" hidden></p>
<template id="icon-check"><?= render_icon('check', 16) ?></template>
<template id="icon-cross"><?= render_icon('cross', 16) ?></template>
<script>
	(function () {
		// Project links follow the selected entry point (PHP version)
		var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab[data-base]'));
		var projectLinks = Array.prototype.slice.call(document.querySelectorAll('a[data-project]'));
		var projectsHint = document.getElementById('projects-hint');
		tabs.forEach(function (tab) {
			tab.addEventListener('click', function () {
				tabs.forEach(function (otherTab) {
					otherTab.setAttribute('aria-pressed', (otherTab === tab) ? 'true' : 'false');
				});
				projectLinks.forEach(function (link) {
					var url = tab.dataset.base + encodeURIComponent(link.dataset.project) + '/';
					link.href = url;
					link.querySelector('.project-url').textContent = url.replace(/^http:\/\//, '');
				});
				projectsHint.textContent = tab.dataset.hint;
			});
		});

		// Theme switch: the dark theme stylesheet follows the chosen option, kept in a cookie for every port of the host (removed for the default one)
		var darkTheme = document.getElementById('dark-theme');
		var themeSwitch = document.querySelector('.theme-switch');
		var themeOptions = Array.prototype.slice.call(themeSwitch.querySelectorAll('.theme-option'));
		themeOptions.forEach(function (option) {
			option.addEventListener('click', function () {
				var theme = option.dataset.theme;
				var maxAge = (theme === themeSwitch.dataset.defaultTheme) ? 0 : themeSwitch.dataset.cookieMaxAge;
				darkTheme.media = option.dataset.darkMedia;
				document.cookie = themeSwitch.dataset.cookie + '=' + theme + '; Path=/; Max-Age=' + maxAge + '; SameSite=Lax';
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
		var copyFeedback = document.getElementById('copy-feedback');
		var copyError = document.getElementById('copy-error');
		var copyErrorTimeout = null;

		function showCopyError(message) {
			clearTimeout(copyErrorTimeout);
			copyError.hidden = false;
			copyError.textContent = message;
			copyErrorTimeout = setTimeout(function () {
				copyError.hidden = true;
			}, 5000);
		}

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
					copyFeedback.textContent = 'Copied ' + button.dataset.copy;
				}, function () {
					// Clipboard denied or unavailable: the address is selected so that it can be copied by hand
					var range = document.createRange();
					range.selectNodeContents(button.parentNode.querySelector('code'));
					window.getSelection().removeAllRanges();
					window.getSelection().addRange(range);
					showResult('is-failed', crossIcon);
					showCopyError('Couldn\'t copy ' + button.dataset.copy + ', it is selected: copy it with Ctrl+C (⌘C on macOS)');
				});
			});
		});
	})();
</script>
</body>
</html>
