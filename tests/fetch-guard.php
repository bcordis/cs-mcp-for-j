<?php

/**
 * Guard for fetch_rendered_url's same-site check (2.18.1). Offline: no
 * Joomla, no network (stubs below).
 *
 * Without a Live Site URL, Uri::root() comes from the request's Host header,
 * and on Apache and LiteSpeed so do SERVER_NAME and SERVER_PORT. So the tool
 * must never send the request where that header points: it goes to this
 * server's own address (SERVER_ADDR) on the standard port, pinned, with its
 * own redirect handling, only within the site's folder, never to a server
 * status page.
 *
 *  1. Static: FetchRenderedUrlTool never uses Joomla's HTTP client (it follows
 *     redirects and can't pin the address), turns curl's redirects off, pins
 *     the address, switches off environment proxies and HTTP/0.9, and checks
 *     the address it connected to.
 *  2. siteTarget() with spoofed HTTP_HOST / SERVER_NAME / SERVER_PORT /
 *     SERVER_ADDR, with and without a Live Site URL.
 *  3. sameSite(): host, port, scheme, user info, site folder, dot-segments,
 *     percent-encoding, server status pages.
 *  4. isLinkLocal(): every way to write 169.254.x.x and fe80::/10.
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
		"curl_setopt(\$ch, CURLOPT_PROXY, '');",
		"mb_scrub(\$absoluteUrl, 'UTF-8')",
		'CURLOPT_HTTP09_ALLOWED, false',
		'CURLINFO_PRIMARY_IP',
		'$this->sameSite($next, $target, true)',
	] as $needle) {
		$check('source has ' . $needle, str_contains($src, $needle));
	}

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

	// ---- 2. siteTarget(). [label, live_site, root a forged Host gives, SERVER_PORT, SERVER_ADDR, expect ip or null = refused]
	foreach ([
		['Host port 9200, SERVER_PORT copied from it', '', 'https://site.example:9200/', '9200', '203.0.113.5', null],
		['Host port 2087 (WHM)', '', 'https://site.example:2087/', '2087', '203.0.113.5', null],
		['Host 127.0.0.1:6379 behind a proxy', '', 'http://127.0.0.1:6379/', '6379', '127.0.0.1', null],
		['dev server on its own port, no Live Site URL', '', 'http://127.0.0.1:8332/', '8332', '127.0.0.1', null],
		['any public host: goes to this server, not there', '', 'https://www.joomla.org/', '443', '203.0.113.5', '203.0.113.5'],
		['metadata IP as Host: goes to this server', '', 'http://169.254.169.254/', '80', '203.0.113.5', '203.0.113.5'],
		['private IP as Host: goes to this server', '', 'http://10.1.2.3/', '80', '203.0.113.5', '203.0.113.5'],
		['behind a proxy on loopback (cPanel ea-nginx)', '', 'https://site.example/', '443', '127.0.0.1', '127.0.0.1'],
		['loopback server, Host = an IP', '', 'http://127.0.0.1/', '80', '127.0.0.1', null],
		['loopback server, Host = localhost', '', 'http://localhost/', '80', '127.0.0.1', null],
		['loopback server, Host = one-word name', '', 'http://admin/', '80', '127.0.0.1', null],
		['loopback server, Host = x.localhost', '', 'http://admin.localhost/', '80', '::1', null],
		['loopback server, Host = localhost. (trailing dot)', '', 'http://localhost./', '80', '127.0.0.1', null],
		['loopback server, Host = 127.0.0.1. (trailing dot)', '', 'http://127.0.0.1./', '80', '127.0.0.1', null],
		['loopback server, Host = x.local', '', 'http://admin.local/', '80', '127.0.0.1', null],
		['loopback server, Host = x.internal', '', 'http://db.internal/', '80', '127.0.0.1', null],
		['loopback server, Host = x.localdomain.', '', 'http://admin.localdomain./', '80', '127.0.0.1', null],
		['loopback server, Host = mylocal.example (not a suffix)', '', 'http://mylocal.example/', '80', '127.0.0.1', '127.0.0.1'],
		['loopback server, Host = site.example. (trailing dot)', '', 'https://site.example./', '443', '127.0.0.1', '127.0.0.1'],
		['SERVER_ADDR missing', '', 'https://site.example/', '443', '', null],
		['SERVER_ADDR link-local', '', 'https://site.example/', '443', '169.254.10.1', null],
		['SERVER_ADDR IPv6', '', 'https://site.example/', '443', '2001:db8::5', '2001:db8::5'],
		['Live Site URL trusted (private, other port)', 'http://10.9.9.9:8080', 'http://10.9.9.9:8080/', '443', '203.0.113.5', '10.9.9.9'],
		['Live Site URL to metadata refused', 'http://169.254.169.254', 'http://169.254.169.254/', '443', '203.0.113.5', null],
		['Live Site URL to IPv6 link-local refused', 'http://[fe80::1]', 'http://[fe80::1]/', '443', '203.0.113.5', null],
	] as [$label, $live, $root, $port, $addr, $want]) {
		$app->cfg['live_site']  = $live;
		$_SERVER['SERVER_PORT'] = $port;
		$_SERVER['SERVER_ADDR'] = $addr;
		$_SERVER['SERVER_NAME'] = (string) parse_url($root, PHP_URL_HOST);

		try {
			$got = $call('siteTarget', $root);
			$check('siteTarget: ' . $label, $want !== null && $got['ip'] === $want, json_encode($got));
		} catch (\RuntimeException $e) {
			$check('siteTarget: ' . $label, $want === null, $e->getMessage());
		}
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
		['https://site.example/status', $root, false, false],
		['https://site.example/Status?full', $root, false, false],
		['https://site.example/status/report', $root, false, true],
		['https://site.example/ping', $root, false, false],
		['https://site.example/stub_status', $root, false, false],
		['https://site.example/basic_status', $root, false, false],
		['https://site.example/../x', $root, false, false],
		['https://site.example/a%5Cb', $root, false, false],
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

	// ---- 4. isLinkLocal().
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

	echo "fetch-guard: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
