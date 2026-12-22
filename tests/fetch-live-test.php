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
 * Then fetch() without a Live Site URL: content only when this Joomla
 * answered (FetchProof), otherwise the status and nothing else.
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
	require dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Helper/FetchProof.php';
	require dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Tools/System/FetchRenderedUrlTool.php';

	use Cybersalt\Plugin\System\Csmcpforj\Tools\System\FetchRenderedUrlTool;

	$dir = sys_get_temp_dir() . '/csmcpforj-fetch-live-' . getmypid();
	@mkdir($dir);
	@mkdir($dir . '/tmp');

	define('JPATH_ROOT', $dir);

	// A page as this Joomla sends it: the system plugin's answer, then the page.
	$ext    = var_export(str_replace('\\', '/', dirname(__DIR__)) . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php', true);
	$proof  = var_export(str_replace('\\', '/', dirname(__DIR__)) . '/packages/plg_system_csmcpforj/src/Helper/FetchProof.php', true);
	$joomla = static fn (string $folder, string $rest): string => '<?php define("_JEXEC", 1); require ' . $proof . ';'
		. ' $a = \\Cybersalt\\Plugin\\System\\Csmcpforj\\Helper\\FetchProof::answer($_SERVER["HTTP_X_CSMCPFORJ_FETCH"] ?? null, "test-secret", ' . var_export($folder . '|||', true) . ');'
		. ' if ($a !== null) { header("X-Csmcpforj-Fetch-Proof: " . $a); } ' . $rest;

	$pages = [
		'static.txt'   => 'SECRET static file',
		'j-page.php'   => $joomla($dir, 'echo "joomla page";'),
		'j-offline.php' => $joomla($dir, 'http_response_code(503); echo "offline";'),
		'j-redir.php'  => $joomla($dir, 'header("Location: /static.txt", true, 302); echo "r";'),
		'j-big.php'    => $joomla($dir, 'echo str_repeat("x", 2000000);'),
		'j-copy.php'   => $joomla($dir . '/staging', 'echo "SECRET copy of the site";'),
		'j-double.php' => $joomla($dir, 'header("X-Csmcpforj-Fetch-Proof: x", false); echo "SECRET two answers";'),
		// A server-level cache: the first answer is stored with the page and sent again.
		'cached.php'   => $joomla($dir, '$f = __DIR__ . "/tmp/cached"; if (is_file($f)) { header("X-Csmcpforj-Fetch-Proof: " . file_get_contents($f)); echo "SECRET cached"; } else { file_put_contents($f, $a); echo "first"; }'),
		'echo.php'     => '<?php header("X-Csmcpforj-Fetch-Proof: " . ($_SERVER["HTTP_X_CSMCPFORJ_FETCH"] ?? "")); echo "SECRET challenge:" . (isset($_SERVER["HTTP_X_CSMCPFORJ_FETCH"]) ? "yes" : "no");',
		// The real system plugin class, with stand-ins for the Joomla classes it extends.
		'plugin.php'   => '<?php namespace Joomla\\CMS\\Plugin { abstract class CMSPlugin {} } namespace Joomla\\Event { interface SubscriberInterface {} class Priority { const MIN = -3; } } namespace Joomla\\Database { trait DatabaseAwareTrait {} }'
			. ' namespace { define("_JEXEC", 1); define("JPATH_ROOT", ' . var_export($dir, true) . '); require ' . $proof . '; require ' . $ext . ';'
			. ' $c = \\Cybersalt\\Plugin\\System\\Csmcpforj\\Extension\\Csmcpforj::class; $p = (new ReflectionClass($c))->newInstanceWithoutConstructor();'
			. ' $app = new class { public function get($k, $d = null) { return $k === "secret" ? "test-secret" : $d; } };'
			. ' if (isset($_GET["late"])) { ini_set("display_errors", "1"); error_reporting(E_ALL); while (ob_get_level()) { ob_end_clean(); } echo "early "; flush(); }'
			. ' (new ReflectionMethod($c, "answerFetchChallenge"))->invoke($p, $app); echo "plugin page"; }',
		'other.php'    => '<?php http_response_code(404); header("X-Leak: SECRET"); header("Content-Type: text/x-secret"); echo "SECRET other listener";',
		'o-redir.php'  => '<?php header("Location: http://10.0.0.9/SECRET", true, 302); echo "SECRET";',
		'o-big.php'    => '<?php echo str_repeat("SECRET", 500000);',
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
		@unlink($dir . '/tmp/cached');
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

	// ---- With a Live Site URL nothing changes: no proof is asked for or needed.
	[$e, $t, $j] = $run(['path' => 'static.txt']);
	$check('Live Site URL: static file read as before', !$e && ($j['body'] ?? '') === 'SECRET static file' && !isset($j['content_withheld']), $t);

	[$e, $t, $j] = $run(['path' => 'echo.php']);
	$check('Live Site URL: no challenge sent', !$e && ($j['status'] ?? 0) === 200 && ($j['body'] ?? '') === 'SECRET challenge:no', $t);

	// ---- fetch() without a Live Site URL. run() refuses a loopback server and
	// any port but 80/443 there, so fetch() is called on its own; the whole tool
	// is tested on the J5/J6 sandboxes.
	$app->cfg['live_site'] = '';
	$app->cfg['secret']    = 'test-secret';
	$target = ['scheme' => 'http', 'host' => '127.0.0.1', 'port' => $port, 'ip' => '127.0.0.1', 'path' => '/'];
	$fetch  = static fn (string $page): array => (new ReflectionMethod($class, 'fetch'))->invoke($tool, $site . '/' . $page, $target, 10);

	$r = $fetch('j-page.php');
	$check('page this Joomla answered: content', !$r['withheld'] && $r['status'] === 200 && $r['body'] === 'joomla page', json_encode($r));

	$r = $fetch('j-offline.php');
	$check('offline page this Joomla answered: content', !$r['withheld'] && $r['status'] === 503 && $r['body'] === 'offline', json_encode($r));

	$r = $fetch('j-redir.php');
	$check('redirect this Joomla answered: address read', !$r['withheld'] && $r['status'] === 302 && $r['location'] === '/static.txt', json_encode($r));

	$r = $fetch('j-big.php');
	$check('big page this Joomla answered: 1.5 MB cap', !$r['withheld'] && $r['truncated'] && strlen($r['body']) === 1500000, (string) strlen($r['body']));

	$fetch('cached.php');

	foreach ([
		'static file'                           => ['static.txt', 200],
		'another listener'                      => ['other.php', 404],
		'redirect from another listener'        => ['o-redir.php', 302],
		'big page from another listener'        => ['o-big.php', 200],
		'cached page with an old answer'        => ['cached.php', 200],
		'challenge sent back as the answer'     => ['echo.php', 200],
		'two answers'                           => ['j-double.php', 200],
		'copy of the site in another folder'    => ['j-copy.php', 200],
	] as $label => [$page, $status]) {
		$r = $fetch($page);
		$check('withheld, status only: ' . $label, $r === ['status' => $status, 'body' => '', 'location' => '', 'content_type' => '', 'truncated' => false, 'withheld' => true], substr((string) json_encode($r), 0, 200));
	}

	// The system plugin itself.
	$r = $fetch('plugin.php');
	$check('the system plugin answers: content', !$r['withheld'] && $r['body'] === 'plugin page', json_encode($r));

	$r = $fetch('plugin.php?late=1');
	$check('output sent before the plugin could answer: withheld', $r['withheld'] && $r['body'] === '', json_encode($r));

	$head = static function (string $page, array $headers) use ($site): string {
		$ch = curl_init($site . '/' . $page);
		curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);

		return (string) curl_exec($ch);
	};
	$nonce = str_repeat('ab', 32);

	// The answer to a challenge this site signed, seen as headers and page.
	$signed = static fn (): array => ['X-Csmcpforj-Fetch: ' . \Cybersalt\Plugin\System\Csmcpforj\Helper\FetchProof::challenge('test-secret', $dir . '|||')];
	$out    = $head('plugin.php', $signed());
	$check('the system plugin answers a signed challenge once, and tells nginx not to cache it', substr_count($out, 'X-Csmcpforj-Fetch-Proof: ') === 1 && str_contains($out, "\r\nX-Accel-Expires: 0\r\n") && str_ends_with($out, "\r\n\r\nplugin page"), $out);

	$out = $head('plugin.php?late=1', $signed());
	$check('output already sent: no answer and no PHP warning in the page', str_ends_with($out, "\r\n\r\nearly plugin page") && stripos($out, 'csmcpforj') === false, $out);

	foreach (['no challenge' => [], 'a nonce' => ['X-Csmcpforj-Fetch: ' . $nonce], 'a made-up signature' => ['X-Csmcpforj-Fetch: 1.' . time() . '.' . $nonce . '.' . $nonce]] as $label => $h) {
		$out = $head('plugin.php', $h);
		$check('the system plugin gives a stranger nothing: ' . $label, str_ends_with($out, 'plugin page') && stripos($out, 'csmcpforj') === false && stripos($out, 'x-accel') === false, $out);
	}

	// The whole answer for withheld content.
	$out = (new ReflectionMethod($class, 'withheldResult'))->invoke($tool, "https://site.example/caf\xe9", 200, ['https://site.example/a']);
	$check('withheld answer: address, status, reason, redirects, nothing else', array_keys($out) === ['url', 'status', 'content_withheld', 'redirects_followed'] && json_encode($out) !== false && str_contains($out['content_withheld'], '$live_site in the site\'s configuration.php'), (string) json_encode($out, JSON_PARTIAL_OUTPUT_ON_ERROR));

	// ---- Raw answers a PHP page can't give. {P} = the right answer, sent by this Joomla.
	$raws = [
		// path => [raw response, content expected (null = withheld), status]
		'early-only'  => ["HTTP/1.1 103 Early Hints\r\nX-Csmcpforj-Fetch-Proof: {P}\r\n\r\nHTTP/1.1 200 OK\r\nContent-Length: 6\r\n\r\nSECRET", null, 200],
		'early-then'  => ["HTTP/1.1 103 Early Hints\r\nLink: </a>\r\n\r\nHTTP/1.1 200 OK\r\nX-Csmcpforj-Fetch-Proof: {P}\r\nContent-Length: 4\r\n\r\npage", 'page', 200],
		'early-loc'   => ["HTTP/1.1 103 Early Hints\r\nLocation: /x\r\n\r\nHTTP/1.1 302 Found\r\nX-Csmcpforj-Fetch-Proof: {P}\r\nContent-Length: 0\r\n\r\n", '', 302],
		'trailer'     => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nTrailer: X-Csmcpforj-Fetch-Proof\r\n\r\n6\r\nSECRET\r\n0\r\nX-Csmcpforj-Fetch-Proof: {P}\r\n\r\n", null, 200],
		'lower-case'  => ["HTTP/1.1 200 OK\r\nx-csmcpforj-fetch-proof: {P}\r\nContent-Length: 4\r\n\r\npage", 'page', 200],
		'folded-in'   => ["HTTP/1.1 200 OK\r\nX-Other: a\r\n X-Csmcpforj-Fetch-Proof: {P}\r\nContent-Length: 6\r\n\r\nSECRET", null, 200],
		'other-name'  => ["HTTP/1.1 200 OK\r\nX-Csmcpforj-Fetch-Proof-2: {P}\r\nContent-Length: 6\r\n\r\nSECRET", null, 200],
		'bad-chunks'  => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\nzz\r\nSECRET", null, 200],
		'cut-short'   => ["HTTP/1.1 200 OK\r\nContent-Length: 600\r\n\r\nSECRET", null, 200],
	];
	file_put_contents($dir . '/raw.php.txt', '<?php define("_JEXEC", 1); require ' . $proof . '; $raws = ' . var_export(array_map(static fn (array $r): string => $r[0], $raws), true) . ';'
		. ' $s = stream_socket_server("tcp://127.0.0.1:" . $argv[1]); while ($c = @stream_socket_accept($s, 60)) { $q = ""; while (!str_contains($q, "\r\n\r\n") && ($l = fread($c, 8192)) !== false && $l !== "") { $q .= $l; }'
		. ' preg_match("#^GET /([a-z-]*)#", $q, $m); preg_match("#X-Csmcpforj-Fetch: (\\S+)#i", $q, $h);'
		. ' $a = (string) \\Cybersalt\\Plugin\\System\\Csmcpforj\\Helper\\FetchProof::answer($h[1] ?? null, "test-secret", ' . var_export($dir . '|||', true) . ');'
		. ' fwrite($c, str_replace("{P}", $a, $raws[$m[1] ?? ""] ?? "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\n\r\n")); stream_socket_shutdown($c, STREAM_SHUT_WR); fclose($c); }');
	$sock2 = stream_socket_server('tcp://127.0.0.1:0');
	$port2 = (int) substr(strrchr(stream_socket_get_name($sock2, false), ':'), 1);
	fclose($sock2);
	$raw   = proc_open([PHP_BINARY, $dir . '/raw.php.txt', (string) $port2], [0 => ['pipe', 'r'], 1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']], $pipes2);

	for ($i = 0, $up = false; $i < 50 && !$up; $i++) {
		usleep(100000);
		$c  = @fsockopen('127.0.0.1', $port2, $errno, $errstr, 0.2);
		$up = $c !== false;

		if ($c) {
			fclose($c);
		}
	}

	$target2 = ['port' => $port2] + $target;

	foreach ($raws as $name => [, $want, $status]) {
		try {
			$r = (new ReflectionMethod($class, 'fetch'))->invoke($tool, 'http://127.0.0.1:' . $port2 . '/' . $name, $target2, 10);
		} catch (\RuntimeException $e) {
			$r = ['error' => $e->getMessage()];
		}

		$ok = $want === null
			? $r === ['status' => $status, 'body' => '', 'location' => '', 'content_type' => '', 'truncated' => false, 'withheld' => true]
			: ($r['withheld'] ?? true) === false && $r['body'] === $want && $r['status'] === $status && $r['location'] === '';
		$check('raw answer ' . $name . ($want === null ? ': withheld' : ': content'), $ok, (string) json_encode($r));
	}

	proc_terminate($raw);
	proc_close($raw);
	@unlink($dir . '/raw.php.txt');

	$app->cfg['secret'] = '';
	$r = $fetch('j-page.php');
	$check('no site secret: withheld', $r['withheld'] && $r['body'] === '', json_encode($r));

	$cleanup();

	echo "fetch-live: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
