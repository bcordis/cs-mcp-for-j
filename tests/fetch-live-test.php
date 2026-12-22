<?php

/**
 * fetch_rendered_url end to end through curl (2.18.2): a throwaway PHP
 * built-in web server on 127.0.0.1 plays the site, with a Live Site URL
 * pointing at it (a Live Site URL is the site owner's own address, so
 * loopback is allowed there). Covers what tests/fetch-guard.php can't:
 * the pinned connection, redirects followed and refused, a redirect target
 * with raw spaces or control characters, the 1.5 MB cap, invalid UTF-8,
 * JSON-LD extraction, include_html given as text.
 *
 * Needs PHP's curl extension and proc_open; without them, or if the
 * built-in server won't start, it says SKIPPED and passes.
 *
 * Run: php tests/fetch-live-test.php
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
		public static function root(): string
		{
			return 'http://wrong.example/api/';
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

	if (!function_exists('curl_init') || !function_exists('proc_open')) {
		echo "fetch-live: SKIPPED (needs curl and proc_open)\n";
		exit(0);
	}

	$admin = dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/MCP';

	require $admin . '/ToolInterface.php';
	require $admin . '/McpException.php';
	require $admin . '/ToolResult.php';
	require $admin . '/AbstractTool.php';
	require dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Tools/System/FetchRenderedUrlTool.php';

	use Cybersalt\Plugin\System\Csmcpforj\Tools\System\FetchRenderedUrlTool;

	$dir = sys_get_temp_dir() . '/csmcpforj-fetch-live-' . getmypid();
	@mkdir($dir);
	@mkdir($dir . '/tmp');

	$pages = [
		'index.php'  => '<?php echo "<html><head><script type=\"application/ld+json\">{\"@context\":\"https://schema.org\",\"@type\":\"Article\"}</script></head><body>home</body></html>";',
		'redir.php'  => '<?php $n = (int) ($_GET["n"] ?? 0); header("Location: " . ($n > 0 ? "/redir.php?n=" . ($n - 1) : ($_GET["to"] ?? "/index.php")), true, 302); echo "r";',
		'raw.php'    => '<?php header("Location: /index.php x", true, 302); echo "r";',
		'big.php'    => '<?php echo str_repeat("x", 2000000);',
		'latin1.php' => '<?php header("Content-Type: text/html; charset=ISO-8859-1"); echo "Caf\xe9";',
	];

	foreach ($pages as $name => $code) {
		file_put_contents($dir . '/' . $name, $code);
	}

	// A free port.
	$sock = stream_socket_server('tcp://127.0.0.1:0');
	$port = (int) substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
	fclose($sock);

	$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $dir], [0 => ['pipe', 'r'], 1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']], $pipes);
	$up     = false;

	for ($i = 0; $i < 50 && !$up; $i++) {
		usleep(100000);
		$c  = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
		$up = $c !== false;

		if ($c) {
			fclose($c);
		}
	}

	$cleanup = static function () use ($server, $dir, $pages): void {
		proc_terminate($server);
		proc_close($server);

		foreach (array_keys($pages) as $name) {
			@unlink($dir . '/' . $name);
		}

		@unlink($dir . '/tmp/csmcpforj-fetch-rendered-url.lock');
		@unlink($dir . '/server.log');
		@rmdir($dir . '/tmp');
		@rmdir($dir);
	};

	if (!$up) {
		$cleanup();
		echo "fetch-live: SKIPPED (the built-in web server did not start)\n";
		exit(0);
	}

	$site = 'http://127.0.0.1:' . $port;
	$app  = new class ($site, $dir) {
		public array $cfg;

		public function __construct(string $site, string $dir)
		{
			$this->cfg = ['live_site' => $site, 'tmp_path' => $dir . '/tmp'];
		}

		public function get($key, $default = null)
		{
			return $this->cfg[$key] ?? $default;
		}
	};
	\Joomla\CMS\Factory::$application = $app;

	$class = FetchRenderedUrlTool::class;
	$tool  = (new ReflectionClass($class))->newInstanceWithoutConstructor();
	$user  = new \Joomla\CMS\User\User();
	$pass  = 0;
	$fail  = 0;

	$run = static function (array $args) use ($class, $tool, $user): array {
		$arr  = (new ReflectionMethod($class, 'run'))->invoke($tool, $args, $user)->toArray();
		$text = (string) ($arr['content'][0]['text'] ?? '');

		return [!empty($arr['isError']), $text, json_decode($text, true)];
	};

	$check = static function (string $name, bool $ok, string $got = '') use (&$pass, &$fail): void {
		if ($ok) {
			$pass++;

			return;
		}

		$fail++;
		fwrite(STDERR, "FAIL: $name (got: " . substr($got, 0, 300) . ")\n");
	};

	[$e, $t, $j] = $run(['path' => 'index.php', 'extract_jsonld' => true]);
	$check('page fetched, body + JSON-LD', !$e && ($j['status'] ?? 0) === 200 && str_contains($j['body'] ?? '', 'home') && ($j['jsonld_types'] ?? []) === ['Article'], $t);

	[$e, $t, $j] = $run(['path' => 'index.php', 'include_html' => 'false']);
	$check('include_html "false" as text leaves the body out', !$e && !isset($j['body']), $t);

	[$e, $t, $j] = $run(['url' => $site . '/index.php', 'include_html' => false]);
	$check('full URL on the site', !$e && ($j['status'] ?? 0) === 200, $t);

	[$e, $t, $j] = $run(['path' => 'redir.php?to=/index.php', 'include_html' => false]);
	$check('redirect within the site followed', !$e && ($j['status'] ?? 0) === 200 && count($j['redirects_followed'] ?? []) === 1, $t);

	[$e, $t, $j] = $run(['path' => 'redir.php?n=5', 'include_html' => false]);
	$check('more than 3 redirects stopped', !$e && str_contains($j['redirect']['why'] ?? '', 'More than 3'), $t);

	[$e, $t, $j] = $run(['path' => 'redir.php?to=' . rawurlencode('http://169.254.169.254/latest/'), 'include_html' => false]);
	$check('redirect off the site not followed, address hidden', !$e && ($j['redirect']['followed'] ?? null) === false && ($j['redirect']['to'] ?? '') === '(an address that is not public)/latest/', $t);

	[$e, $t, $j] = $run(['path' => 'redir.php?to=' . rawurlencode('http://127.0.0.1:1/x'), 'include_html' => false]);
	$check('redirect to another port not followed, address hidden', !$e && ($j['redirect']['followed'] ?? null) === false && !str_contains($j['redirect']['to'] ?? '', '127.0.0.1'), $t);

	[$e, $t, $j] = $run(['path' => 'raw.php', 'include_html' => false]);
	$check('redirect target with a raw space not followed', !$e && ($j['redirect']['followed'] ?? null) === false && str_contains($j['redirect']['why'] ?? '', 'spaces'), $t);

	[$e, $t, $j] = $run(['path' => 'redir.php?to=/server-status', 'include_html' => false]);
	$check('redirect to a server status page not followed', !$e && ($j['redirect']['followed'] ?? null) === false, $t);

	[$e, $t, $j] = $run(['path' => 'redir.php?to=/cacti/graphs', 'include_html' => false]);
	$check('redirect to a server tool name not followed, name given', !$e && ($j['redirect']['followed'] ?? null) === false && str_contains($j['redirect']['why'] ?? '', '"cacti"'), $t);

	[$e, $t, $j] = $run(['path' => 'big.php']);
	$check('1.5 MB cap', !$e && ($j['truncated'] ?? false) === true && ($j['bytes'] ?? 0) === 1500000, substr($t, 0, 200));

	[$e, $t, $j] = $run(['path' => 'latin1.php']);
	$check('page in another encoding: valid JSON', !$e && ($j['status'] ?? 0) === 200 && is_array($j), $t);

	[$e, $t, $j] = $run(['path' => 'server-status']);
	$check('server-status refused before any fetch', $e && str_contains($t, '"server-status", is also the name'), $t);

	$cleanup();

	echo "fetch-live: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
