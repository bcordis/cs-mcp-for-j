<?php

/**
 * Guard for fetch_rendered_url's same-site check (2.18.2). Offline: no
 * Joomla, no network (stubs below).
 *
 * Without a Live Site URL, Uri::root() comes from the request's Host header,
 * on Apache and LiteSpeed so do SERVER_NAME and SERVER_PORT, and Joomla takes
 * "https" from an X-Forwarded-Proto header anyone can send. So the tool must
 * never send the request where those point: it goes to this server's own
 * address (SERVER_ADDR, never loopback) on the standard port of the scheme
 * the connection really used, pinned, with its own redirect handling, only
 * within the site's folder, never to a server status page.
 *
 *  1. Static: FetchRenderedUrlTool never uses Joomla's HTTP client (it follows
 *     redirects and can't pin the address), turns curl's redirects off, pins
 *     the address and checks that curl took the pin, switches off environment
 *     proxies and HTTP/0.9, and checks the address it connected to.
 *  2. siteTarget() with spoofed HTTP_HOST / SERVER_NAME / SERVER_PORT /
 *     SERVER_ADDR / HTTPS / REQUEST_SCHEME / X-Forwarded-Proto, with and
 *     without a Live Site URL.
 *  3. sameSite(): host, port, scheme, user info, site folder, dot-segments,
 *     percent-encoding, server status pages (also as nginx prefixes).
 *  4. isLinkLocal() / isMetadata(): every way to write them.
 *  5. shownAddress(): a refused redirect target never shows a private address.
 *  6. run() refusals before any fetch: argument types, other schemes, the
 *     lock (held elsewhere, or no lock file: fail closed).
 *
 * Run: php tests/fetch-guard.php
 */

declare(strict_types=1);

namespace Joomla\CMS {
	class Factory
	{
		public static $application;

		public static function getApplication()
		{
			return self::$application;
		}
	}
}

namespace Joomla\CMS\Uri {
	class Uri
	{
		public static string $root = '';

		public static function root(): string
		{
			return self::$root;
		}
	}
}

namespace Joomla\CMS\User {
	class User {}
}

namespace Joomla\Database {
	interface DatabaseInterface {}
}

namespace {
	define('_JEXEC', 1);

	$admin = dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/MCP';
	$file  = dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Tools/System/FetchRenderedUrlTool.php';

	require $admin . '/ToolInterface.php';
	require $admin . '/McpException.php';
	require $admin . '/ToolResult.php';
	require $admin . '/AbstractTool.php';
	require dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Helper/FetchProof.php';
	require $file;

	use Cybersalt\Plugin\System\Csmcpforj\Tools\System\FetchRenderedUrlTool;

	$pass = 0;
	$fail = 0;

	$check = static function (string $name, bool $ok, string $got = '') use (&$pass, &$fail): void {
		if ($ok) {
			$pass++;

			return;
		}

		$fail++;
		fwrite(STDERR, "FAIL: $name" . ($got !== '' ? " (got: $got)" : '') . "\n");
	};

	// ---- 1. Static.
	$src = (string) file_get_contents($file);

	foreach ([
		'CURLOPT_FOLLOWLOCATION => false',
		'CURLOPT_RESOLVE',
		'CURLOPT_CONNECT_TO',
		"\$set = curl_setopt(\$ch, CURLOPT_PROXY, '');",
		"mb_scrub(\$absoluteUrl, 'UTF-8')",
		'csmcpforj-fetch-rendered-url.lock',
		'const MAX_TIMEOUT = 20',
		'configuration.php',
		'$this->sameSite($absoluteUrl, $target, false)',
		"\$this->sameSite(\$next, \$target, \$this->liveSite() !== '')",
		'CURLOPT_HTTP09_ALLOWED, false',
		'CURLINFO_PRIMARY_IP',
		'if ($lock === null) {',
		'if (!$set) {',
		'0x073100',
		'REQUEST_SCHEME',
		'$this->shownAddress($next)',
	] as $needle) {
		$check('source has ' . $needle, str_contains($src, $needle));
	}

	$check('no message points to Global Configuration for the Live Site URL', !str_contains($src, 'Live Site URL in Global Configuration') && !str_contains($src, 'Live Site URL from Global Configuration'));
	$check('no Joomla HTTP client', preg_match('/HttpFactory|Joomla\\\\CMS\\\\Http\\\\/', $src) !== 1);

	// ---- Stand-ins.
	$app = new class {
		public array $cfg = [];

		public function get($key, $default = null)
		{
			return $this->cfg[$key] ?? $default;
		}
	};
	\Joomla\CMS\Factory::$application = $app;

	$class = FetchRenderedUrlTool::class;
	$tool  = (new ReflectionClass($class))->newInstanceWithoutConstructor();
	$call  = static function (string $method, ...$args) use ($class, $tool) {
		return (new ReflectionMethod($class, $method))->invoke($tool, ...$args);
	};

	$setServer = static function (string $root, string $port, string $addr, ?bool $https = null, string $reqScheme = '', string $forwarded = ''): void {
		$_SERVER['SERVER_PORT']            = $port;
		$_SERVER['SERVER_ADDR']            = $addr;
		$_SERVER['SERVER_NAME']            = (string) parse_url($root, PHP_URL_HOST);
		$_SERVER['HTTPS']                  = ($https ?? parse_url($root, PHP_URL_SCHEME) === 'https') ? 'on' : '';
		$_SERVER['REQUEST_SCHEME']         = $reqScheme;
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = $forwarded;
	};

	// ---- 2. siteTarget(). [label, live_site, root a forged Host gives, SERVER_PORT, SERVER_ADDR, expect ip or null = refused,
	//      HTTPS of the real connection (null = from the root's scheme), REQUEST_SCHEME ('' = not set), X-Forwarded-Proto]
	foreach ([
		['Host port 9200, SERVER_PORT copied from it', '', 'https://site.example:9200/', '9200', '203.0.113.5', null],
		['Host port 2087 (WHM)', '', 'https://site.example:2087/', '2087', '203.0.113.5', null],
		['Host 127.0.0.1:6379 behind a proxy', '', 'http://127.0.0.1:6379/', '6379', '127.0.0.1', null],
		['dev server on its own port, no Live Site URL', '', 'http://127.0.0.1:8332/', '8332', '127.0.0.1', null],
		['any public host: goes to this server, not there', '', 'https://www.joomla.org/', '443', '203.0.113.5', '203.0.113.5'],
		['real site name, http', '', 'http://site.example/', '80', '203.0.113.5', '203.0.113.5'],
		['metadata IP as Host: refused (IP Host)', '', 'http://169.254.169.254/', '80', '203.0.113.5', null],
		['private IP as Host: refused (IP Host)', '', 'http://10.1.2.3/', '80', '203.0.113.5', null],
		['this server IP as Host: refused (IP Host)', '', 'http://203.0.113.5/', '80', '203.0.113.5', null],
		['IPv6 as Host: refused (IP Host)', '', 'http://[2001:db8::7]/', '80', '203.0.113.5', null],
		['X-Forwarded-Proto https on an http connection', '', 'https://intranet.example/', '443', '203.0.113.5', null, false],
		['X-Forwarded-Proto https on an http connection, SERVER_PORT 80', '', 'https://intranet.example/', '80', '203.0.113.5', null, false],
		['HTTPS set from the header but REQUEST_SCHEME http', '', 'https://intranet.example/', '443', '203.0.113.5', null, true, 'http'],
		['https with REQUEST_SCHEME https', '', 'https://site.example/', '443', '203.0.113.5', '203.0.113.5', true, 'https'],
		['X-Forwarded-Proto present, no REQUEST_SCHEME (HTTPS from .htaccess)', '', 'https://intranet.example/', '443', '203.0.113.5', null, true, '', 'https'],
		['X-Forwarded-Proto present with a matching REQUEST_SCHEME', '', 'https://site.example/', '443', '203.0.113.5', '203.0.113.5', true, 'https', 'https'],
		['http root on an https connection', '', 'http://site.example/', '80', '203.0.113.5', null, true],
		['site on port 8080, Host without a port', '', 'http://site.example/', '8080', '203.0.113.5', null],
		['SERVER_PORT not given', '', 'http://site.example/', '', '203.0.113.5', '203.0.113.5'],
		['behind a proxy on loopback (cPanel ea-nginx): refused', '', 'https://site.example/', '443', '127.0.0.1', null],
		['loopback server, Host = an IP', '', 'http://127.0.0.1/', '80', '127.0.0.1', null],
		['loopback server, Host = localhost', '', 'http://localhost/', '80', '127.0.0.1', null],
		['loopback server, Host = one-word name', '', 'http://admin/', '80', '127.0.0.1', null],
		['loopback server, Host = x.localhost', '', 'http://admin.localhost/', '80', '::1', null],
		['loopback server, Host = localhost. (trailing dot)', '', 'http://localhost./', '80', '127.0.0.1', null],
		['loopback server, Host = 127.0.0.1. (trailing dot)', '', 'http://127.0.0.1./', '80', '127.0.0.1', null],
		['loopback server, Host = mylocal.example', '', 'http://mylocal.example/', '80', '127.0.0.1', null],
		['loopback server 127.0.0.2', '', 'http://site.example/', '80', '127.0.0.2', null],
		['SERVER_ADDR 0.0.0.0', '', 'http://site.example/', '80', '0.0.0.0', null],
		['SERVER_ADDR 0.1.2.3', '', 'http://site.example/', '80', '0.1.2.3', null],
		['SERVER_ADDR ::', '', 'http://site.example/', '80', '::', null],
		['SERVER_ADDR ::127.0.0.1', '', 'http://site.example/', '80', '::127.0.0.1', null],
		['SERVER_ADDR ::ffff:0.0.0.0', '', 'http://site.example/', '80', '::ffff:0.0.0.0', null],
		['SERVER_ADDR 10.0.0.5 (private, fine)', '', 'http://site.example/', '80', '10.0.0.5', '10.0.0.5'],
		['loopback server ::ffff:127.0.0.1', '', 'http://site.example/', '80', '::ffff:127.0.0.1', null],
		['SERVER_ADDR missing', '', 'https://site.example/', '443', '', null],
		['SERVER_ADDR not an address', '', 'https://site.example/', '443', 'localhost', null],
		['SERVER_ADDR link-local', '', 'https://site.example/', '443', '169.254.10.1', null],
		['SERVER_ADDR a metadata address', '', 'https://site.example/', '443', '100.100.100.200', null],
		['SERVER_ADDR IPv6', '', 'https://site.example/', '443', '2001:db8::5', '2001:db8::5'],
		['SERVER_ADDR IPv6 in brackets', '', 'https://site.example/', '443', '[2001:db8::5]', '2001:db8::5'],
		['Live Site URL trusted (private, other port)', 'http://10.9.9.9:8080', 'http://10.9.9.9:8080/', '443', '203.0.113.5', '10.9.9.9'],
		['Live Site URL on loopback trusted', 'http://127.0.0.1:8342', 'http://127.0.0.1:8342/', '8331', '127.0.0.1', '127.0.0.1'],
		['Live Site URL to metadata refused', 'http://169.254.169.254', 'http://169.254.169.254/', '443', '203.0.113.5', null],
		['Live Site URL to IPv6 link-local refused', 'http://[fe80::1]', 'http://[fe80::1]/', '443', '203.0.113.5', null],
		['Live Site URL to Alibaba metadata refused', 'http://100.100.100.200', 'http://100.100.100.200/', '443', '203.0.113.5', null],
		['Live Site URL to Azure WireServer refused', 'http://168.63.129.16', 'http://168.63.129.16/', '443', '203.0.113.5', null],
		['Live Site URL to AWS IPv6 metadata refused', 'http://[fd00:ec2:0::254]', 'http://[fd00:ec2:0::254]/', '443', '203.0.113.5', null],
		['Live Site URL to metadata as mapped IPv6 refused', 'http://[::ffff:100.100.100.200]', 'http://[::ffff:100.100.100.200]/', '443', '203.0.113.5', null],
		['Live Site URL to metadata as NAT64 refused', 'http://[64:ff9b::6464:64c8]', 'http://[64:ff9b::6464:64c8]/', '443', '203.0.113.5', null],
	] as $case) {
		[$label, $live, $root, $port, $addr, $want] = $case;
		$app->cfg['live_site'] = $live;
		$setServer($root, $port, $addr, $case[6] ?? null, $case[7] ?? '', $case[8] ?? '');

		try {
			$got = $call('siteTarget', $root);
			$check('siteTarget: ' . $label, $want !== null && $got['ip'] === $want, json_encode($got));
		} catch (\RuntimeException $e) {
			$check('siteTarget: ' . $label, $want === null, $e->getMessage());
		}
	}

	// Refusal texts name the right place for the Live Site URL and never the address it would have used.
	$app->cfg['live_site'] = '';
	$setServer('https://site.example:9200/', '9200', '203.0.113.5');

	try {
		$call('siteTarget', 'https://site.example:9200/');
		$check('refusal text', false, 'not refused');
	} catch (\RuntimeException $e) {
		$check('refusal text names $live_site in configuration.php', str_contains($e->getMessage(), '$live_site in the site\'s configuration.php'), $e->getMessage());
		$check('refusal text has no server address', !str_contains($e->getMessage(), '203.0.113.5'), $e->getMessage());
	}

	// siteRoot(): /api is the API application's folder, not a Live Site URL's.
	$app->cfg['live_site'] = '';
	\Joomla\CMS\Uri\Uri::$root = 'https://site.example/sub/api/';
	$check('siteRoot strips /api from Uri::root()', $call('siteRoot') === 'https://site.example/sub/');
	$app->cfg['live_site'] = 'https://site.example/api';
	$check('siteRoot keeps a Live Site URL\'s own /api folder', $call('siteRoot') === 'https://site.example/api/');

	// ---- 3. sameSite().
	$root = ['scheme' => 'https', 'host' => 'site.example', 'port' => 443, 'ip' => '203.0.113.5', 'path' => '/'];
	$sub  = ['path' => '/sub/'] + $root;

	foreach ([
		['https://site.example/about-us', $root, false, true],
		['https://site.example./about-us', $root, false, true],
		['https://SITE.example/about-us', $root, false, true],
		['https://site.example:443/x', $root, false, true],
		['https://site.example/index.php?option=com_content&view=article&id=1', $root, false, true],
		['http://site.example/x', $root, false, false],
		['http://site.example/x', $root, true, true],
		['https://site.example:8443/x', $root, true, false],
		['http://site.example:9200/', $root, true, false],
		['https://other.example/', $root, true, false],
		['https://user@site.example/', $root, false, false],
		['https://user:pw@site.example/', $root, false, false],
		['ftp://site.example/', $root, false, false],
		['https://site.example.evil.example/', $root, false, false],
		['https://site.example/server-status', $root, false, false],
		['https://site.example/Server-Status?auto', $root, false, false],
		['https://site.example/%73erver-status', $root, false, false],
		['https://site.example//server-status', $root, false, false],
		['https://site.example/x/../server-status', $root, false, false],
		['https://site.example/./whm-server-status', $root, false, false],
		['https://site.example/server-info/', $root, false, false],
		['https://site.example/nginx_status', $root, false, false],
		['https://site.example/fpm-status', $root, false, false],
		['https://site.example/server-statusx', $root, false, true],
		['https://site.example/server-information', $root, false, true],
		['https://site.example/server-status.json', $root, false, false],
		['https://site.example/server-status/x', $root, false, false],
		['https://site.example/server-status;x', $root, false, false],
		['https://site.example/nginx_statusx', $root, false, false],
		['https://site.example/stub_status2/x', $root, false, false],
		['https://site.example/php-fpm-statusx', $root, false, false],
		['https://site.example/statusx', $root, false, true],
		['https://site.example/statusboard', $root, false, true],
		['https://site.example/status-of-orders', $root, false, false],
		['https://site.example/status.php', $root, false, false],
		['https://site.example/pingx', $root, false, true],
		['https://site.example/pinging', $root, false, true],
		['https://site.example/ping-pong', $root, false, false],
		['https://site.example/ping/', $root, false, false],
		['https://site.example/sub/ping', $sub, false, true],
		['https://site.example/munin', $root, false, false],
		['https://site.example/munin/', $root, false, false],
		['https://site.example/Munin/index.html', $root, false, false],
		['https://site.example/%6Dunin/', $root, false, false],
		['https://site.example/muninx', $root, false, false],
		['https://site.example/cactus', $root, false, true],
		['https://site.example/phpsysinfo/', $root, false, false],
		['https://site.example/adminer.php', $root, false, false],
		['https://site.example/smokeping/', $root, false, false],
		['https://site.example/phpmyadmin2/', $root, false, false],
		['https://site.example/phppgadmin/', $root, false, false],
		['https://site.example/phpmyadmin/index.php', $root, false, false],
		['https://site.example/cacti/', $root, false, false],
		['https://site.example/nagios3/', $root, false, false],
		['https://site.example/icingaweb2/', $root, false, false],
		['https://site.example/zabbix/', $root, false, false],
		['https://site.example/sub/munin/', $sub, false, true],
		['https://site.example/statistics', $root, false, true],
		['https://site.example/my-status', $root, false, true],
		['https://site.example/status', $root, false, false],
		['https://site.example/Status?full', $root, false, false],
		['https://site.example/status/report', $root, false, false],
		['https://site.example/sub/status', $sub, false, true],
		['https://site.example/sub/nginx_statusx', $sub, false, false],
		['https://site.example/ping', $root, false, false],
		['https://site.example/stub_status', $root, false, false],
		['https://site.example/basic_status', $root, false, false],
		['https://site.example/../x', $root, false, false],
		['https://site.example/a%5Cb', $root, false, false],
		['https://site.example/a%00b', $root, false, false],
		['https://site.example/a%0Ab', $root, false, false],
		['https://site.example/sub/page', $sub, false, true],
		['https://site.example/sub', $sub, false, true],
		['https://site.example/subway/', $sub, false, false],
		['https://site.example/other-app/', $sub, false, false],
		['https://site.example/sub/../other-app/', $sub, false, false],
		['https://site.example/sub/%2e%2e/other-app/', $sub, false, false],
		['https://site.example/sub/server-status', $sub, false, false],
		['https://site.example/server-status', $sub, false, false],
	] as [$url, $target, $otherScheme, $want]) {
		$got = $call('sameSite', $url, $target, $otherScheme);
		$check('sameSite ' . $url . ' (root ' . $target['path'] . ($otherScheme ? ', redirect' : '') . ')', $got === $want, var_export($got, true));
	}

	// ---- 4. isLinkLocal() / isMetadata().
	foreach ([
		['169.254.169.254', true], ['169.254.0.1', true], ['fe80::1', true], ['FEBF::1', true],
		['::ffff:169.254.169.254', true], ['::169.254.169.254', true], ['::a9fe:a9fe', true],
		['64:ff9b::a9fe:a9fe', true], ['0064:ff9b::a9fe:a9fe', true], ['64:ff9b:1::a9fe:a9fe', true],
		['2002:a9fe:a9fe::1', true], ['2001:0:a9fe:a9fe::1', true], ['2001:0::5601:5601', true],
		['not-an-ip', true],
		['203.0.113.5', false], ['10.1.2.3', false], ['127.0.0.1', false], ['::1', false], ['2001:db8::5', false],
		['::ffff:10.0.0.1', false], ['fec0::1', false],
	] as [$ip, $want]) {
		$got = $call('isLinkLocal', $ip);
		$check('isLinkLocal ' . $ip, $got === $want, var_export($got, true));
	}

	foreach ([
		['100.100.100.200', true], ['168.63.129.16', true], ['fd00:ec2::254', true], ['FD00:EC2:0:0::254', true],
		['::ffff:168.63.129.16', true], ['64:ff9b::a83f:8110', true], ['2002:6464:64c8::1', true],
		['100.100.100.201', false], ['203.0.113.5', false], ['fd00:ec2::253', false], ['not-an-ip', false],
	] as [$ip, $want]) {
		$got = $call('isMetadata', $ip);
		$check('isMetadata ' . $ip, $got === $want, var_export($got, true));
	}

	// ---- 5. shownAddress(): a refused redirect target shows a backend's own address only as a path.
	foreach ([
		['https://www.example.com/x', 'https://www.example.com/x'],
		['http://127.0.0.1:8080/images/', '(an address that is not public)/images/'],
		['http://backend01.internal:8080/', '(an address that is not public)/'],
		['http://backend01/', '(an address that is not public)/'],
		['http://[fd00::1]/a', '(an address that is not public)/a'],
		['https://www.example.com:8443/', '(an address that is not public)/'],
		['http://nas.home.arpa/', '(an address that is not public)/'],
		['http://127.1/x', '(an address that is not public)/x'],
		['http://0x7f.1/x', '(an address that is not public)/x'],
		['http://10.1/', '(an address that is not public)/'],
		['http://169.254.169.254/latest/', '(an address that is not public)/latest/'],
		['https://face.cafe.example/', 'https://face.cafe.example/'],
	] as [$url, $want]) {
		$got = $call('shownAddress', $url);
		$check('shownAddress ' . $url, $got === $want, $got);
	}

	// resolveLocation(): relative forms keep this site's origin.
	foreach ([
		['https://site.example/a/b', '/x', 'https://site.example/x'],
		['https://site.example/a/b', 'c', 'https://site.example/a/c'],
		['https://site.example/a/b?q=1', '?q=2', 'https://site.example/a/b?q=2'],
		['https://site.example/a/b?q=1', '#f', 'https://site.example/a/b?q=1#f'],
		['https://site.example/a', '//other.example/x', 'https://other.example/x'],
		['https://site.example/a', 'http://169.254.169.254/', 'http://169.254.169.254/'],
	] as [$from, $loc, $want]) {
		$got = $call('resolveLocation', $from, $loc);
		$check('resolveLocation ' . $loc, $got === $want, $got);
	}

	// ---- 6. run(): refusals that come before any fetch (no network needed).
	$tmp = sys_get_temp_dir() . '/csmcpforj-fetch-guard-' . getmypid();
	@mkdir($tmp);
	$app->cfg = ['live_site' => '', 'tmp_path' => $tmp];
	\Joomla\CMS\Uri\Uri::$root = 'https://site.example/api/';
	$setServer('https://site.example/', '443', '203.0.113.5', true, 'https');
	$user = new \Joomla\CMS\User\User();
	$run  = static function (array $args) use ($class, $tool, $user): array {
		$arr = (new ReflectionMethod($class, 'run'))->invoke($tool, $args, $user)->toArray();

		return [!empty($arr['isError']), (string) ($arr['content'][0]['text'] ?? json_encode($arr))];
	};

	foreach ([
		['path as an array refused', ['path' => ['x']], 'path must be text'],
		['url as a number refused', ['url' => 5], 'url must be text'],
		['timeout as text refused', ['path' => 'x', 'timeout' => 'ten'], 'whole number'],
		['timeout as a fraction refused', ['path' => 'x', 'timeout' => 2.5], 'whole number'],
		['empty path refused', ['path' => ' '], 'path is required'],
		['space in path refused', ['path' => 'a b'], 'no spaces'],
		['backslash in path refused', ['path' => 'a\\b'], 'no spaces'],
		['//host refused', ['path' => '//169.254.169.254/'], 'Refusing to fetch'],
		['other scheme refused', ['path' => 'file:///etc/passwd'], 'Refusing to fetch'],
		['gopher scheme refused', ['url' => 'gopher://127.0.0.1:6379/'], 'Refusing to fetch'],
		['full URL to another host refused', ['url' => 'https://169.254.169.254/latest/'], 'not a page of this site'],
		['full URL to another port refused', ['url' => 'https://site.example:8443/'], 'not a page of this site'],
		['full URL, other scheme refused', ['url' => 'http://site.example/'], 'not a page of this site'],
		['full URL with user info refused', ['url' => 'https://u:p@site.example/'], 'not a page of this site'],
		['server-status refused, name shown', ['path' => 'server-status'], 'path, "server-status", is also the name'],
		['server tool refused, name shown', ['path' => 'Cacti/graphs'], 'path, "cacti", is also the name'],
		['server page via a full URL refused, name shown', ['url' => 'https://site.example/munin/'], '"munin"'],
		['nginx prefix refused', ['path' => 'nginx_statusx'], '"nginx_status"'],
		['../ above the root refused', ['path' => '../x'], 'not a page of this site'],
	] as [$label, $args, $needle]) {
		[$isErr, $text] = $run($args);
		$check('run: ' . $label, $isErr && str_contains($text, $needle), $text);
	}

	// Forged X-Forwarded-Proto: Joomla's Uri says https, the connection was http.
	\Joomla\CMS\Uri\Uri::$root = 'https://intranet.example/api/';
	$setServer('https://intranet.example/', '80', '203.0.113.5', false, 'http', 'https');
	[$isErr, $text] = $run(['path' => 'index.php']);
	$check('run: forged X-Forwarded-Proto refused', $isErr && str_contains($text, 'came through a proxy'), $text);

	// Loopback SERVER_ADDR refused.
	\Joomla\CMS\Uri\Uri::$root = 'https://site.example/api/';
	$setServer('https://site.example/', '443', '127.0.0.1', true, 'https');
	[$isErr, $text] = $run(['path' => 'index.php']);
	$check('run: loopback SERVER_ADDR refused', $isErr && str_contains($text, 'proxy on this server'), $text);

	// The lock: held by another handle → refused at once; no lock file → refused (fail closed).
	$setServer('https://site.example/', '443', '203.0.113.5', true, 'https');
	$holder = fopen($tmp . '/csmcpforj-fetch-rendered-url.lock', 'c');
	flock($holder, LOCK_EX);
	[$isErr, $text] = $run(['path' => 'index.php']);
	$check('run: lock held elsewhere refused', $isErr && str_contains($text, 'still running'), $text);
	flock($holder, LOCK_UN);
	fclose($holder);

	$app->cfg['tmp_path'] = $tmp . '/no-such-folder';
	[$isErr, $text] = $run(['path' => 'index.php']);
	$check('run: no lock file refused (fail closed)', $isErr && str_contains($text, 'Could not create or open the lock file'), $text);

	// Temp folder gone (a path left from a move): the site's tmp, then cache folder.
	define('JPATH_ROOT', $tmp . '/root');
	@mkdir($tmp . '/root');
	@mkdir($tmp . '/root/cache');
	[$isErr, $text] = $run(['path' => 'server-status']);
	$check('run: lock falls back to the site\'s cache folder', $isErr && str_contains($text, 'is also the name'), $text);
	$check('run: fallback lock file made', is_file($tmp . '/root/cache/csmcpforj-fetch-rendered-url.lock'));
	$holder = fopen($tmp . '/root/cache/csmcpforj-fetch-rendered-url.lock', 'c');
	flock($holder, LOCK_EX);
	[$isErr, $text] = $run(['path' => 'index.php']);
	$check('run: fallback lock held elsewhere refused', $isErr && str_contains($text, 'still running'), $text);
	flock($holder, LOCK_UN);
	fclose($holder);
	@unlink($tmp . '/root/cache/csmcpforj-fetch-rendered-url.lock');

	// A lock path in the temp folder that exists but can't be opened: refused,
	// never a second lock file in a fallback folder.
	@mkdir($tmp . '/bad');
	@mkdir($tmp . '/bad/csmcpforj-fetch-rendered-url.lock');
	$app->cfg['tmp_path'] = $tmp . '/bad';
	[$isErr, $text] = $run(['path' => 'server-status']);
	$check('run: unusable lock path refused, no fallback', $isErr && str_contains($text, 'lock file'), $text);
	$check('run: no fallback lock file made', !is_file($tmp . '/root/cache/csmcpforj-fetch-rendered-url.lock'));
	@rmdir($tmp . '/bad/csmcpforj-fetch-rendered-url.lock');
	@rmdir($tmp . '/bad');

	// Refused site setups (no Live Site URL) say so even while another fetch holds the lock.
	$app->cfg['tmp_path'] = $tmp;
	$holder = fopen($tmp . '/csmcpforj-fetch-rendered-url.lock', 'c');
	flock($holder, LOCK_EX);
	$setServer('https://site.example/', '443', '127.0.0.1', true, 'https');
	[$isErr, $text] = $run(['path' => 'index.php']);
	$check('run: loopback refusal shown before the lock', $isErr && str_contains($text, 'proxy on this server'), $text);
	$setServer('https://site.example/', '443', '203.0.113.5', true, 'https');
	flock($holder, LOCK_UN);
	fclose($holder);

	@rmdir($tmp . '/root/cache');
	@rmdir($tmp . '/root');

	// A Host that isn't valid UTF-8: the refusal text must still be valid UTF-8.
	\Joomla\CMS\Uri\Uri::$root = "https://si\xffte.example/api/";
	$setServer("https://si\xffte.example/", '443', '203.0.113.5', true, 'https');
	[$isErr, $text] = $run(['url' => 'https://other.example/']);
	$check('run: non-UTF-8 Host gives a valid UTF-8 refusal', $isErr && mb_check_encoding($text, 'UTF-8') && json_encode($text) !== false, bin2hex($text));

	// true/false arguments: "false" as text is false; anything else odd is refused.
	foreach ([
		[['include_html' => 'false'], false], [['include_html' => 'FALSE'], false], [['include_html' => '0'], false], [['include_html' => 0], false],
		[['include_html' => false], false], [['include_html' => 'true'], true], [['include_html' => 1], true], [[], true],
		[['include_html' => 'nope'], null], [['include_html' => 2], null], [['include_html' => []], null], [['include_html' => 1.5], null],
	] as [$args, $want]) {
		$got = $call('flag', $args, 'include_html', true);
		$check('flag ' . json_encode($args), $got === $want, var_export($got, true));
	}

	\Joomla\CMS\Uri\Uri::$root = 'https://site.example/api/';
	$setServer('https://site.example/', '443', '203.0.113.5', true, 'https');
	[$isErr, $text] = $run(['path' => 'index.php', 'include_html' => 'nope']);
	$check('run: include_html "nope" refused', $isErr && str_contains($text, 'true or false'), $text);

	// isLocal(): this machine, however it is written.
	foreach ([
		['127.0.0.1', true], ['127.1.2.3', true], ['0.0.0.0', true], ['0.1.2.3', true], ['::1', true], ['::', true],
		['::127.0.0.1', true], ['::ffff:127.0.0.1', true], ['::ffff:0.0.0.0', true], ['0:0:0:0:0:0:0:1', true],
		['203.0.113.5', false], ['10.0.0.5', false], ['2001:db8::5', false], ['not-an-ip', false],
	] as [$ip, $want]) {
		$got = $call('isLocal', $ip);
		$check('isLocal ' . $ip, $got === $want, var_export($got, true));
	}

	// A temp folder outside open_basedir (a path left from a move): no PHP
	// warning may be printed (it would land in front of the JSON-RPC answer).
	$warnings = [];
	set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
		if (error_reporting() & $no) {
			$warnings[] = $msg;
		}

		return true;
	});
	ini_set('open_basedir', $tmp . PATH_SEPARATOR . dirname(__DIR__));
	$app->cfg['tmp_path'] = dirname($tmp) . '/csmcpforj-outside-basedir';
	[$isErr, $text] = $run(['path' => 'server-status']);
	restore_error_handler();
	$check('run: temp folder outside open_basedir, no warning', $warnings === [], implode(' | ', $warnings));

	@unlink($tmp . '/csmcpforj-fetch-rendered-url.lock');
	@rmdir($tmp);

	echo "fetch-guard: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
