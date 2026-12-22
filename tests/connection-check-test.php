<?php

/**
 * The connection checks (Dashboard, Diagnostics) ask the site's own address.
 * Without a Live Site URL that address comes from the request's Host header,
 * so someone who is not a Super User gets a check of a normal public address
 * only, and never the text of another answer. Offline: a stand-in HTTP
 * client records every address asked.
 *
 * Run: php tests/connection-check-test.php
 */

declare(strict_types=1);

namespace Joomla\CMS {
	class Factory
	{
		public static $app;

		public static function getApplication()
		{
			return self::$app;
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

namespace Joomla\CMS\Language {
	class Text
	{
		public static function _($key)
		{
			return $key;
		}

		public static function sprintf($key, ...$args)
		{
			return $key . '|' . implode('|', $args);
		}
	}
}

namespace Joomla\CMS\Http {
	class HttpFactory
	{
		public static array $asked = [];
		public static $answer;

		public static function getHttp($options = [])
		{
			return new class {
				public function post($url, ...$rest)
				{
					HttpFactory::$asked[] = $url;

					return HttpFactory::$answer instanceof \Throwable ? throw HttpFactory::$answer : HttpFactory::$answer;
				}

				public function get($url, ...$rest)
				{
					return $this->post($url);
				}
			};
		}
	}
}

namespace {
	define('_JEXEC', 1);

	$root = dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/Helper/';
	require $root . 'AuthHeaderCheck.php';
	require $root . 'FirewallHelper.php';

	use Cybersalt\Component\Csmcpforj\Administrator\Helper\FirewallHelper;
	use Joomla\CMS\Factory;
	use Joomla\CMS\Http\HttpFactory;
	use Joomla\CMS\Uri\Uri;

	$pass = 0;
	$fail = 0;

	$check = static function (string $what, bool $ok, string $got = '') use (&$pass, &$fail): void {
		if ($ok) {
			$pass++;

			return;
		}

		$fail++;
		echo "FAIL: $what" . ($got !== '' ? " (got: $got)" : '') . "\n";
	};

	$answer = static fn (int $code, string $body, array $headers = []): object => new class ($code, $body, $headers) {
		public function __construct(private int $code, private string $body, private array $headers) {}
		public function getStatusCode() { return $this->code; }
		public function getBody() { return $this->body; }
		public function getHeaderLine($h) { return $this->headers[$h] ?? ''; }
	};

	$run = static function (string $address, string $liveSite, bool $super, mixed $reply): array {
		Factory::$app = new class ($liveSite, $super) {
			public function __construct(private string $live, private bool $super) {}
			public function get($k, $d = null) { return $k === 'live_site' ? $this->live : $d; }

			public function getIdentity()
			{
				return new class ($this->super) {
					public function __construct(private bool $super) {}
					public function authorise($a, $asset = null) { return $this->super && $asset === null; }
				};
			}
		};
		Uri::$root            = $address;
		HttpFactory::$asked   = [];
		HttpFactory::$answer  = $reply;
		$checks               = FirewallHelper::check(true);

		return [$checks, HttpFactory::$asked, (string) json_encode($checks)];
	};

	// 1. addressAllowed().
	foreach (['https://www.example.com/', 'http://example.com', 'https://example.com:443/', 'http://example.com:80/sub/', 'https://my-site.co.uk/', 'https://xn--bcher-kva.example/'] as $ok) {
		$check('public address: ' . $ok, FirewallHelper::addressAllowed($ok));
	}

	foreach (['https://example.com:8080/', 'http://example.com:443/', 'https://example.com:80/', 'http://127.0.0.1/', 'http://127.1/', 'http://0x7f.0x1/', 'http://2130706433/', 'http://[::1]/',
		'http://169.254.169.254/', 'http://10.0.0.5/', 'http://localhost/', 'http://intranet/', 'http://db.internal/', 'http://printer.local./', 'http://127.0.0.1./', 'ftp://example.com/', ''] as $bad) {
		$check('refused address: ' . $bad, !FirewallHelper::addressAllowed($bad));
	}

	// 2. Not a Super User, no Live Site URL.
	$secret = $answer(200, '<h1>SECRET internal page</h1>', ['Location' => 'http://10.0.0.1/']);
	[$checks, $asked] = $run('http://example.com:8080/', '', false, $secret);
	$check('other port: nothing is asked', $asked === [] && count($checks) === 1 && $checks[0]['detail'] === 'COM_CSMCPFORJ_CHECK_NEEDS_LIVE_SITE', json_encode($asked));
	$check('header check, other port: nothing is asked', FirewallHelper::authHeaderProbe()['verdict'] === 'unreachable' && HttpFactory::$asked === []);

	[$checks, $asked, $text] = $run('https://www.example.com/', '', false, $secret);
	$check('public address: all four checks run', count($checks) === 4 && count($asked) === 4);
	$check('public address: no text of another answer', !str_contains($text, 'SECRET'), $text);

	[, , $text] = $run('https://www.example.com/', '', false, $answer(302, '', ['Location' => 'http://10.0.0.1/secret']));
	$check('public address: no redirect target', !str_contains($text, '10.0.0.1'), $text);
	[, , $text] = $run('https://www.example.com/', '', false, new \RuntimeException('Failed to connect to 10.0.0.1 port 80'));
	$check('public address: no words of the HTTP client', !str_contains($text, '10.0.0.1') && str_contains($text, 'www.example.com'), $text);

	// 3. Super Users, and sites with a Live Site URL: as before.
	[$checks, $asked, $text] = $run('http://example.com:8080/', '', true, $secret);
	$check('Super User: any address, answer shown', count($asked) === 4 && str_contains($text, 'SECRET'));
	[, $asked, $text] = $run('http://example.com:8080/', 'http://example.com:8080', false, $secret);
	$check('Live Site URL set: the site\'s own address, answer shown', count($asked) === 4 && str_contains($text, 'SECRET'));
	[, , $text] = $run('https://www.example.com/', '', true, $answer(301, '', ['Location' => 'https://example.com/']));
	$check('Super User: redirect target shown', str_contains($text, 'CHECK_REDIRECT|301|https:\/\/example.com\/'), $text);

	// 4. A good answer stays good for everyone.
	[$checks] = $run('https://www.example.com/', '', false, $answer(401, '{}', ['WWW-Authenticate' => 'Bearer resource_metadata="x"']));
	$check('MCP for J answered: ok', $checks[0]['ok'] === true && $checks[0]['detail'] === 'COM_CSMCPFORJ_CHECK_OK_ENDPOINT');

	echo "connection-check: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
