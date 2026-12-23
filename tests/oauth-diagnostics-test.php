<?php

/**
 * Offline tests for 2.19.0's connection fixes and Diagnostics: RefreshRetry
 * (a renewal sent twice no longer ends the connection), AuthHeaderCheck (does
 * the Authorization header reach PHP?) and ConnectionDiagnostics' analysis
 * and report. No Joomla needed.
 *
 * Run: php tests/oauth-diagnostics-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$admin  = dirname(__DIR__) . '/packages/com_csmcpforj/admin/src';
$plugin = dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php';

require $admin . '/OAuth/RefreshRetry.php';
require $admin . '/OAuth/OAuthServer.php';
require $admin . '/Helper/AuthHeaderCheck.php';
require $admin . '/Helper/ConnectionDiagnostics.php';

use Cybersalt\Component\Csmcpforj\Administrator\Helper\AuthHeaderCheck;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\ConnectionDiagnostics as D;
use Cybersalt\Component\Csmcpforj\Administrator\OAuth\RefreshRetry;

$fail  = 0;
$pass  = 0;
$check = static function (string $name, bool $ok) use (&$fail, &$pass): void {
	if ($ok) {
		$pass++;

		return;
	}

	$fail++;
	fwrite(STDERR, "FAIL: $name\n");
};

// --- RefreshRetry -------------------------------------------------------------
$now = 1_800_000_000;
$g   = RefreshRetry::GRACE_SECONDS;

$check('retry: unknown rotation time (pre-2.19.0 or ended otherwise) is refused', !RefreshRetry::allowed(null, $now, 1, 1));
$check('retry: same second is answered', RefreshRetry::allowed($now, $now, 1, 1));
$check('retry: within grace is answered', RefreshRetry::allowed($now - $g, $now, 1, 1));
$check('retry: after grace is refused', !RefreshRetry::allowed($now - $g - 1, $now, 1, 1));
$check('retry: connection ended (no live successor) is refused', !RefreshRetry::allowed($now - 2, $now, 0, 1));
$check('retry: cap on answers', RefreshRetry::allowed($now - 2, $now, 2, RefreshRetry::MAX_ANSWERS - 1) && !RefreshRetry::allowed($now - 2, $now, 3, RefreshRetry::MAX_ANSWERS));
$check('retry: rotation in the future (clock jump) is refused', !RefreshRetry::allowed($now + 60, $now, 1, 1));
$check('retry: grace stays short (at most a minute)', $g > 0 && $g <= 60 && RefreshRetry::MAX_ANSWERS <= 5);

// The token endpoint must still end the family on reuse outside the window,
// write the new pair before ending the old token, and record the rotation time.
$src = (string) file_get_contents($admin . '/OAuth/OAuthServer.php');
$fn  = substr($src, (int) strpos($src, 'private static function grantRefreshToken'), 9000);
$refuse = substr($src, (int) strpos($src, 'private static function refuseRefreshReuse'), 1200);
$check('grantRefreshToken: reuse outside the window still ends the family', str_contains($fn, 'self::refuseRefreshReuse($row);')
	&& str_contains($refuse, "self::revokeWhere(['family' => (string) \$row->family]);") && str_contains($refuse, "'Refresh token was already used. Sign in again.'"));
$check('grantRefreshToken: new pair written before the old token is ended', strpos($fn, 'issueTokens(') !== false && strpos($fn, 'issueTokens(') < strpos($fn, "->set(\$db->quoteName('revoked') . ' = 1')"));
$check('grantRefreshToken: rotation records last_used', str_contains($fn, "->set(\$db->quoteName('last_used') . ' = ' . \$db->quote(self::sqlDate()))"));
$check('grantRefreshToken: race loser excludes its own pair', str_contains($fn, 'refreshRetryAllowed($row, $ownHash)'));
$check('grantRefreshToken: user and password checked before any new pair', strpos($fn, 'loadActiveUser') < strpos($fn, 'issueTokens('));

// --- AuthHeaderCheck ----------------------------------------------------------
$nonce = AuthHeaderCheck::nonce();
$get   = [AuthHeaderCheck::QUERY_KEY => AuthHeaderCheck::QUERY_VALUE, 'nonce' => $nonce];

$check('header: nonce is 32 hex', (bool) preg_match('/^[a-f0-9]{32}$/', $nonce));
$check('header: is a check request only on POST with the key', AuthHeaderCheck::isRequest($get, 'post') && !AuthHeaderCheck::isRequest($get, 'GET') && !AuthHeaderCheck::isRequest([], 'POST'));
$check('header: other values of the key are not the check', !AuthHeaderCheck::isRequest([AuthHeaderCheck::QUERY_KEY => 'x'], 'POST'));

$a = AuthHeaderCheck::answer(['HTTP_AUTHORIZATION' => AuthHeaderCheck::headerValue($nonce)], $get);
$check('header: received + intact via HTTP_AUTHORIZATION', $a['received'] && $a['intact'] && $a['via'] === 'HTTP_AUTHORIZATION');

$a = AuthHeaderCheck::answer(['REDIRECT_HTTP_AUTHORIZATION' => AuthHeaderCheck::headerValue($nonce)], $get);
$check('header: REDIRECT_ variant counts', $a['received'] && $a['intact'] && $a['via'] === 'REDIRECT_HTTP_AUTHORIZATION');

$a = AuthHeaderCheck::answer([], $get);
$check('header: missing', !$a['received'] && !$a['intact'] && $a['via'] === '');

$a = AuthHeaderCheck::answer(['HTTP_AUTHORIZATION' => 'Bearer something-else'], $get);
$check('header: changed', $a['received'] && !$a['intact']);

$a = AuthHeaderCheck::answer(['HTTP_AUTHORIZATION' => AuthHeaderCheck::headerValue($nonce)], [AuthHeaderCheck::QUERY_KEY => AuthHeaderCheck::QUERY_VALUE, 'nonce' => 'not-hex']);
$check('header: bad nonce is never intact', $a['received'] && !$a['intact']);

$secret = 'Bearer c2hhMjU2OjQwODpzZWNyZXQtam9vbWxhLXRva2Vu';
$json   = json_encode(AuthHeaderCheck::answer(['HTTP_AUTHORIZATION' => $secret, 'HTTP_X_JOOMLA_TOKEN' => 'abc'], $get));
$check('header: the answer never echoes a header value', !str_contains($json, 'c2hhMjU2') && !str_contains($json, 'abc'));
$check('header: X-Joomla-Token presence only', str_contains($json, '"x_joomla_token_received":true'));

$check('verdict: ok', AuthHeaderCheck::verdict(200, json_encode(['check' => 'auth-header', 'received' => true, 'intact' => true])) === 'ok');
$check('verdict: missing', AuthHeaderCheck::verdict(200, json_encode(['check' => 'auth-header', 'received' => false, 'intact' => false])) === 'missing');
$check('verdict: changed', AuthHeaderCheck::verdict(200, json_encode(['check' => 'auth-header', 'received' => true, 'intact' => false])) === 'changed');
$check('verdict: firewall page', AuthHeaderCheck::verdict(403, '<html>Forbidden</html>') === 'unexpected');
$check('verdict: old version answers 401', AuthHeaderCheck::verdict(401, '{"jsonrpc":"2.0"}') === 'unexpected');

$plug = (string) file_get_contents($plugin);
$check('plugin: header check answered before the OAuth block', strpos($plug, 'AuthHeaderCheck::isRequest') !== false && strpos($plug, 'AuthHeaderCheck::isRequest') < strpos($plug, '// OAUTH (#36). Only when'));

// --- ConnectionDiagnostics: wording the counts rely on ------------------------
// Each LIKE pattern must match a summary MCP for J actually writes.
$sources = $src . $plug;
$literal = [
	'signins'          => 'Issued access and refresh tokens',
	'renewals'         => "'Renewed tokens for",
	'refresh_retry'    => 'the app sent the same renewal twice',
	'refresh_reuse'    => 'Refresh token was already used',
	'refresh_expired'  => 'the refresh token expired',
	'refresh_user'     => 'refresh refused,',
	'token_expired'    => 'The access token expired',
	'token_address'    => 'site URL changed',
	'no_credentials'   => "'auth.challenge'",
];

foreach ($literal as $kind => $text) {
	$check('pattern ' . $kind . ' matches the code\'s own wording', stripos($sources, $text) !== false && isset(D::PATTERNS[$kind]));
}

$check('invalid_client: tokenError writes "(invalid_client)"', str_contains($src, "'Token request refused (' . \$error . '): '") && str_contains($src, "self::tokenError('invalid_client'"));

$check('like: middle match', D::likeMatches('%already used%', 'Token request refused (invalid_grant): Refresh token was ALREADY USED (renewed 90 s earlier)'));
$check('like: prefix match', D::likeMatches('Renewed tokens for%', 'Renewed tokens for "Claude" (admin).') && !D::likeMatches('Renewed tokens for%', 'x Renewed tokens for'));
$check('like: regex characters are literal', D::likeMatches('%(invalid_client)%', 'refused (invalid_client): x') && !D::likeMatches('%(invalid_client)%', 'refused invalid_client x'));

$row = static fn (string $source, string $event, string $status, string $summary): array => compact('source', 'event', 'status', 'summary');
$check('classify: reuse', D::classify($row('oauth', 'oauth.token', 'warning', 'Token request refused (invalid_grant): Refresh token was already used (renewed 75 s earlier, ...)')) === 'refresh_reuse');
$check('classify: retry', D::classify($row('oauth', 'oauth.token', 'warning', 'Renewed tokens for "Claude" (admin) again: the app sent the same renewal twice, 0 s apart')) === 'refresh_retry');
$check('classify: expired access token', D::classify($row('auth', 'auth.token', 'warning', 'OAuth access token refused at the MCP endpoint: The access token expired at 2026-12-21 10:00:00 UTC; ...')) === 'token_expired');
$check('classify: other refusal at the endpoint', D::classify($row('auth', 'auth.token', 'warning', 'OAuth access token refused at the MCP endpoint: The access token was revoked')) === 'token_refused');
$check('classify: server error', D::classify($row('oauth', 'oauth.token', 'error', 'Exception')) === 'server_errors');
$check('classify: unrelated', D::classify($row('mcp', 'tools/call', 'warning', 'x')) === '');

// --- connectionStatus ---------------------------------------------------------
$t = static fn (int $offset): string => gmdate('Y-m-d H:i:s', $now + $offset);
$check('status: active', D::connectionStatus(['access_until' => $t(600), 'refresh_until' => $t(86400)], $now) === 'active');
$check('status: renewable', D::connectionStatus(['access_until' => $t(-5), 'refresh_until' => $t(86400)], $now) === 'renewable');
$check('status: renewable with no live access row', D::connectionStatus(['access_until' => null, 'refresh_until' => $t(86400)], $now) === 'renewable');
$check('status: ended', D::connectionStatus(['access_until' => $t(-5), 'refresh_until' => null], $now) === 'ended');
$check('status: disconnected wins', D::connectionStatus(['client_revoked' => 1, 'access_until' => $t(600), 'refresh_until' => $t(86400)], $now) === 'disconnected');

// --- htaccess -----------------------------------------------------------------
$check('htaccess: Joomla rule', D::htaccessPassesAuth("RewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"));
$check('htaccess: CGIPassAuth', D::htaccessPassesAuth("CGIPassAuth On\r\n"));
$check('htaccess: commented out does not count', !D::htaccessPassesAuth("# RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteEngine On\n"));

// --- findings -----------------------------------------------------------------
$base = [
	'settings'     => ['oauth_enabled' => true, 'access_ttl' => 3600, 'refresh_days' => 30, 'log_level' => 'all', 'site_url' => 'https://example.org', 'mcp_url' => 'https://example.org/api/index.php/v1/mcp', 'live_site' => false, 'sef_rewrite' => true],
	'versions'     => ['php_sapi' => 'fpm-fcgi'],
	'htaccess'     => ['exists' => true, 'auth_rule' => true],
	'clock_skew_s' => 0,
	'firewalls'    => '',
	'unclaimed'    => 0,
	'counts'       => array_fill_keys(array_keys(D::PATTERNS), 0),
	'connections'  => [],
	'addresses'    => [['resource' => 'https://example.org/api/index.php/v1/mcp', 'tokens' => 4]],
	'problems'     => [],
	'header_check' => ['verdict' => 'ok', 'ok' => true, 'detail' => 'Gets through.'],
];
$keys = static fn (array $facts): array => array_column(D::findings($facts), 'key');

$check('findings: all good', $keys($base) === ['ALL_GOOD']);

$f = $base;
$f['header_check'] = ['verdict' => 'missing'];
$f['htaccess']     = ['exists' => true, 'auth_rule' => false];
$check('findings: header missing first, then the .htaccess hint', array_slice($keys($f), 0, 2) === ['HEADER_MISSING', 'HTACCESS_NO_RULE']);

$f = $base;
$f['header_check'] = null;
$check('findings: check not run is said', in_array('HEADER_NOT_RUN', $keys($f), true));

$f = $base;
$f['counts']['refresh_reuse'] = 3;
$found = D::findings($f);
$check('findings: refresh reuse is a warning with count and grace', $found[0]['key'] === 'REFRESH_REUSE' && $found[0]['level'] === 'warning' && $found[0]['args'] === [3, RefreshRetry::GRACE_SECONDS]);

$f = $base;
$f['addresses'][] = ['resource' => 'http://www.example.org/api/index.php/v1/mcp', 'tokens' => 2];
$k = $keys($f);
$check('findings: tokens for another address + Live Site hint', in_array('ADDRESS_OTHER', $k, true) && in_array('LIVE_SITE', $k, true));

$f = $base;
$f['addresses'] = [['resource' => 'https://EXAMPLE.org:443/api/index.php/v1/mcp/', 'tokens' => 2]];
$check('findings: same address written differently is not flagged', $keys($f) === ['ALL_GOOD']);

$f = $base;
$f['clock_skew_s'] = -400;
$check('findings: clock', in_array('CLOCK', $keys($f), true));

$f = $base;
$f['counts']['no_credentials'] = 50;
$f['counts']['signins']        = 1;
$f['connections']              = [['status' => 'active']];
$check('findings: many calls without credentials while connected', in_array('NO_CREDENTIALS', $keys($f), true));
$f['counts']['no_credentials'] = 3;
$check('findings: a few calls without credentials are normal', !in_array('NO_CREDENTIALS', $keys($f), true));

$f = $base;
$f['counts']['refresh_retry'] = 2;
$check('findings: retries alone are info, still all good', $keys($f) === ['ALL_GOOD', 'REFRESH_RETRY']);

$f = $base;
$f['settings']['log_level'] = 'off';
$check('findings: log off is a warning', in_array('LOG_OFF', $keys($f), true) && !in_array('ALL_GOOD', $keys($f), true));

// --- report: nothing secret ---------------------------------------------------
$f = $base;
$f['connections'] = [[
	'client_name' => 'Claude', 'username' => 'brentadmin', 'status' => 'renewable', 'first_seen' => '2026-12-20 10:00:00',
	'last_issued' => '2026-12-21 10:00:00', 'last_used' => '2026-12-21 10:05:00', 'access_until' => '2026-12-21 11:00:00',
	'refresh_until' => '2027-01-20 10:00:00', 'renewals' => 7,
]];
$f['problems'] = [[
	'created' => '2026-12-21 11:00:02', 'status' => 'warning', 'event' => 'oauth.token', 'kind' => 'refresh_reuse', 'username' => 'brentadmin',
	'summary' => 'Token request refused (invalid_grant): Refresh token was already used by brentadmin; token mcpj_rt_' . str_repeat('ab', 32) . ' from owner@example.com hash ' . hash('sha256', 'x'),
]];
$report = D::report($f, D::findings($f));

$check('report: user name shortened everywhere', !str_contains($report, 'brentadmin') && str_contains($report, 'br***'));
$check('report: no token, e-mail or hash', !str_contains($report, str_repeat('ab', 32)) && !str_contains($report, 'owner@example.com') && !str_contains($report, hash('sha256', 'x')));
$check('report: says what support needs', str_contains($report, 'https://example.org/api/index.php/v1/mcp') && str_contains($report, 'refresh_reuse') && str_contains($report, 'Authorization header check: ok'));
$check('report: token addresses listed', str_contains($report, 'Token addresses: https://example.org/api/index.php/v1/mcp (4)'));
// Review of the 2.19.0 RC (22 Dec): IPs, base64 tokens and typed user names.
$f2 = $base;
$f2['connections'] = $f['connections'];
$f2['problems'] = [[
	'created' => '2026-12-21 11:00:03', 'status' => 'warning', 'event' => 'auth.login', 'kind' => 'other', 'user_id' => 0,
	'summary' => 'Sign-in refused for "typedname" from 203.0.113.7 and 2001:db8::1:2 with token c2hhMjU2OjY4OTpkZWFkYmVlZmRlYWRiZWVmZGVhZGJlZWY= for "Claude" at 11:00:03',
]];
$r2 = D::report($f2, D::findings($f2));
$check('report: IPv4 removed', !str_contains($r2, '203.0.113.7'));
$check('report: IPv6 removed', !str_contains($r2, '2001:db8::1:2'));
$check('report: base64 token removed', !str_contains($r2, 'c2hhMjU2OjY4OTpkZWFkYmVlZmRlYWRiZWVm'));
$check('report: typed user name shortened on a line with no user', !str_contains($r2, 'typedname') && str_contains($r2, '"ty***"'));
$check('report: connected app name kept', str_contains($r2, 'for "Claude"'));
$check('report: times kept', str_contains($r2, 'at 11:00:03'));
// Retired spare branches: their access tokens end too, and no retry window.
$retire2 = substr($src, (int) strpos($src, 'private static function retireOtherBranches'), 3500);
$check('retireOtherBranches: spare branches get no window', str_contains($retire2, "quoteName('last_used') . ' = NULL'"));
$check('retireOtherBranches: their access tokens are ended', str_contains($retire2, "quote('access')") && str_contains($retire2, "quoteName('created'), \$created"));
// Renewals and endings of a connection take the same lock.
$check('grantRefreshToken: takes the connection lock and reloads the row', str_contains($fn, 'self::lockFamilies([(string) $row->family], 10);') && str_contains($fn, '$row = self::loadToken((int) $row->id) ?? $row;'));
$check('grantRefreshToken: lock released in finally', (bool) preg_match('/finally \{\s*self::unlockFamilies\(\$lock\);/', $fn));
$revoke = substr($src, (int) strpos($src, 'private static function revokeWhere'), 2600);
$check('revokeWhere: takes the connection locks', str_contains($revoke, 'self::lockFamilies($families, 5)') && str_contains($revoke, 'self::unlockFamilies($lock);'));
$check('revokeWhere: locks only live connections (none crowded out)', str_contains($revoke, '// out of the 100.') && substr_count($revoke, "quoteName('revoked') . ' = 0'") >= 2);
$check('lockFamilies: fixed order', str_contains($src, 'sort($names);'));

// lockFamilies() itself, against a database that locks, is busy, or has no GET_LOCK.
if (preg_match('/private static function lockFamilies\(.*?\n\t\}/s', $src, $m1) && preg_match('/private static function unlockFamilies\(.*?\n\t\}/s', $src, $m2)) {
	eval('final class LockProbe { public static $db; private static function db() { return self::$db; } ' . str_replace('private static', 'public static', $m1[0] . $m2[0]) . ' }');

	$lockDb = static fn (array $answers): object => new class ($answers) {
		public array $log = [];
		private string $sql = '';

		public function __construct(private array $answers) {}
		public function quote($s) { return "'" . $s . "'"; }
		public function setQuery($sql) { $this->sql = $sql; $this->log[] = strtok(substr($sql, 7), '('); return $this; }

		public function loadResult()
		{
			if (str_contains($this->sql, 'RELEASE_LOCK')) {
				return 1;
			}

			$a = array_shift($this->answers);

			return $a instanceof \Throwable ? throw $a : $a;
		}
	};

	LockProbe::$db = $lockDb([1, 1]);
	$check('locks taken: both names held', count(LockProbe::lockFamilies(['a', 'b'], 5) ?? []) === 2);
	LockProbe::$db = $lockDb([1, 0]);
	$check('another request holds one: null, and the first is given back', LockProbe::lockFamilies(['a', 'b'], 5) === null && LockProbe::$db->log === ['GET_LOCK', 'GET_LOCK', 'RELEASE_LOCK']);
	LockProbe::$db = $lockDb([new \RuntimeException('GET_LOCK is not supported')]);
	$check('no GET_LOCK in this database: goes ahead without a lock', LockProbe::lockFamilies(['a'], 5) === []);
	LockProbe::$db = $lockDb([null]);
	$check('GET_LOCK answers NULL: goes ahead without a lock', LockProbe::lockFamilies(['a'], 5) === []);
	LockProbe::$db = $lockDb([1, null]);
	$check('NULL for the second name: the first is given back', LockProbe::lockFamilies(['a', 'b'], 5) === [] && end(LockProbe::$db->log) === 'RELEASE_LOCK');
} else {
	$check('lockFamilies() and unlockFamilies() found', false);
}
$check('maskNames: whole words only', D::maskNames('Renewed for "Claude" (al) already; al.', ['al' => 'a***']) === 'Renewed for "Claude" (a***) already; a***.');
$check('maskNames: no regex or $ surprises', D::maskNames('user $1x signed in', ['$1x' => '$1***']) === 'user $1*** signed in');
$check('grantRefreshToken: a normal renewal retires other live branches', str_contains($fn, 'self::retireOtherBranches((string) $row->family, $ownHash);'));
$retire = substr($src, (int) strpos($src, 'private static function retireOtherBranches'), 1400);
$check('retireOtherBranches: only refresh tokens older than the window, never its own', str_contains($retire, "quote('refresh')") && str_contains($retire, '-RefreshRetry::GRACE_SECONDS') && str_contains($retire, "' <> :own'"));
$check('grantRefreshToken: every retry re-checked after its pair is written', str_contains($fn, 'if ($retry && !self::refreshRetryAllowed($row, $ownHash)) {'));
$check('plugin: refused access tokens are logged with their user', str_contains($plug, "'user_id' => method_exists(OAuthServer::class, 'rejectionUserId') ? OAuthServer::rejectionUserId(\$bearer) : 0,"));
$check('mask: short names', D::maskName('ab') === 'a***' && D::maskName('') === '?' && D::maskName('x') === 'x***');

// --- Plural forms (seconds / days) -------------------------------------------
// Each language pack's localise.php getPluralSuffixes() (official Joomla 5 packs).
$suffixRules = [
	'en-GB' => static fn (int $n): array => $n === 0 ? ['0'] : ($n === 1 ? ['ONE', '1'] : ['OTHER', 'MORE']),
	'cs-CZ' => static fn (int $n): array => $n === 0 ? ['0'] : ($n === 1 ? ['ONE', '1'] : ($n >= 2 && $n <= 4 ? ['FEW'] : ['OTHER', 'MORE'])),
	'pl-PL' => static fn (int $n): array => $n === 0 ? ['0'] : ($n === 1 ? ['ONE', '1'] : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20) ? ['FEW'] : ['OTHER', 'MORE'])),
	'ru-RU' => static fn (int $n): array => $n === 0 ? ['0'] : [($n % 10 === 1 && $n % 100 !== 11 ? '1' : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20) ? '2' : 'MORE'))],
];
$langDir = dirname(__DIR__) . '/packages/com_csmcpforj/admin/language';
$pick    = static function (string $tag, string $key, int $n) use ($suffixRules, $langDir): string {
	static $ini = [];
	$ini[$tag] ??= parse_ini_file($langDir . '/' . $tag . '/com_csmcpforj.ini', false, INI_SCANNER_RAW);
	$k = D::pluralKey('COM_CSMCPFORJ_DIAG_' . $key, $n, $suffixRules[$tag]($n), static fn (string $x): bool => isset($ini[$tag][$x]));

	return sprintf($ini[$tag][$k], $n);
};
$check('pluralKey: KEY_<n> first for n != 1, then suffixes, else KEY', D::pluralKey('K', 12, ['OTHER', 'MORE'], static fn ($k) => in_array($k, ['K_12', 'K_MORE'], true)) === 'K_12'
	&& D::pluralKey('K', 1, ['ONE', '1'], static fn ($k) => $k === 'K_1') === 'K_1'
	&& D::pluralKey('K', 5, ['OTHER', 'MORE'], static fn ($k) => false) === 'K');
$check('plural en-GB: 1 second / 60 seconds', $pick('en-GB', 'CLOCK_VALUE', 1) === '1 second apart' && $pick('en-GB', 'CLOCK_VALUE', 60) === '60 seconds apart');
$check('plural cs-CZ: sekundu / sekundy / sekund', str_ends_with($pick('cs-CZ', 'LIFETIME_ACCESS', 1), '1 sekundu') && str_ends_with($pick('cs-CZ', 'LIFETIME_ACCESS', 3), '3 sekundy') && str_ends_with($pick('cs-CZ', 'LIFETIME_ACCESS', 22), '22 sekund'));
$check('plural pl-PL: dzień / dni, sekundę / sekundy / sekund', str_ends_with($pick('pl-PL', 'LIFETIME_REFRESH', 1), '1 dzień') && str_ends_with($pick('pl-PL', 'LIFETIME_REFRESH', 30), '30 dni')
	&& str_ends_with($pick('pl-PL', 'LIFETIME_ACCESS', 22), '22 sekundy') && str_ends_with($pick('pl-PL', 'LIFETIME_ACCESS', 12), '12 sekund'));
$check('plural ru-RU: 21 секунду / 3 секунды / 11 секунд, 1 день / 2 дня / 30 дней', str_ends_with($pick('ru-RU', 'LIFETIME_ACCESS', 21), '21 секунду') && str_ends_with($pick('ru-RU', 'LIFETIME_ACCESS', 3), '3 секунды')
	&& str_ends_with($pick('ru-RU', 'LIFETIME_ACCESS', 11), '11 секунд') && str_ends_with($pick('ru-RU', 'LIFETIME_REFRESH', 1), '1 день')
	&& str_ends_with($pick('ru-RU', 'LIFETIME_REFRESH', 2), '2 дня') && str_ends_with($pick('ru-RU', 'LIFETIME_REFRESH', 30), '30 дней'));
$f = $base;
$f['counts']['refresh_reuse']   = 3;
$f['counts']['refresh_expired'] = 1;
$f['clock_skew_s']              = -400;
$byKey = array_column(D::findings($f), null, 'key');
$check('findings: the count is the number of times; days have their own sentence; clock skew unsigned', ($byKey['REFRESH_REUSE']['count'] ?? null) === 0 && ($byKey['REFRESH_EXPIRED']['count'] ?? null) === 0
	&& ($byKey['REFRESH_EXPIRED']['then'] ?? null) === ['key' => 'REFRESH_LIFETIME', 'args' => [30], 'count' => 0]
	&& ($byKey['CLOCK']['count'] ?? null) === 0 && $byKey['CLOCK']['args'] === [400] && !isset($byKey['HEADER_NOT_RUN']['count']));

// Every finding with a number, in every language: one form for 1, one for more,
// and no "(s)" left. 1 and 5 also cover the languages with more forms.
$counted = ['REFRESH_REUSE' => [60], 'ADDRESS_REFUSED' => ['https://example.org/api/index.php/v1/mcp'], 'SERVER_ERRORS' => [], 'UNCLAIMED' => [],
	'REFRESH_RETRY' => [], 'REFRESH_EXPIRED' => [], 'USER_CHANGED' => [], 'INVALID_CLIENT' => []];
$check('the retry window is 60 s (the wording of REFRESH_REUSE is written for 60)', \Cybersalt\Component\Csmcpforj\Administrator\OAuth\RefreshRetry::GRACE_SECONDS === 60);
$finding = static function (string $tag, string $key, int $n, array $more = []) use ($suffixRules, $langDir): string {
	static $ini = [];
	$ini[$tag] ??= parse_ini_file($langDir . '/' . $tag . '/com_csmcpforj.ini', false, INI_SCANNER_RAW);
	$rule = $suffixRules[$tag] ?? static fn (int $n): array => $n === 1 ? ['ONE', '1'] : ['OTHER', 'MORE'];

	return sprintf($ini[$tag][D::pluralKey('COM_CSMCPFORJ_DIAG_FINDING_' . $key, $n, $rule($n), static fn (string $x): bool => isset($ini[$tag][$x]))], $n, ...$more);
};

foreach (glob($langDir . '/*', GLOB_ONLYDIR) as $dir) {
	$tag = basename($dir);
	$bad = [];

	foreach ($counted as $key => $more) {
		foreach ([1, 2, 5, 21] as $n) {
			$text = strip_tags($finding($tag, $key, $n, $more));

			if (preg_match('~\p{L}\((?:s|es|en|er|ar|r|n|ões)\)|\p{L}/\p{L}{1,}(?=[\s,.])~u', (string) preg_replace('~https?://\S+~', '', $text)) || !str_contains($text, (string) $n)) {
				$bad[] = $key . ' ' . $n . ': ' . $text;
			}
		}
	}

	$check('counted findings read right in ' . $tag, $bad === [], implode(' | ', $bad));
}

$check('en-GB: 1 time / 3 times, 1 sign-in was / 2 sign-ins were', str_starts_with($finding('en-GB', 'REFRESH_REUSE', 1, [60]), '<strong>1 time, an app') && str_starts_with($finding('en-GB', 'REFRESH_REUSE', 3, [60]), '<strong>3 times, an app')
	&& str_starts_with($finding('en-GB', 'UNCLAIMED', 1), '1 sign-in was allowed') && str_starts_with($finding('en-GB', 'UNCLAIMED', 2), '2 sign-ins were allowed'));
$check('sv-SE: 1 gång / 2 gånger', str_starts_with($finding('sv-SE', 'USER_CHANGED', 1), '1 gång avslutades') && str_starts_with($finding('sv-SE', 'USER_CHANGED', 2), '2 gånger avslutades'));
$check('pl-PL and ru-RU: days in their own sentence', str_contains($finding('pl-PL', 'REFRESH_LIFETIME', 1), '1 dzień') && str_contains($finding('ru-RU', 'REFRESH_LIFETIME', 3), '3 дня') && str_contains($finding('ru-RU', 'REFRESH_LIFETIME', 30), '30 дней'));

// The report for support uses the same sentences.
$f['settings']['refresh_days'] = 1;
$text = D::report($f, D::findings($f), static fn (string $key, array $args, ?int $count = null): string => $finding('en-GB', $key, (int) ($args[$count ?? 0] ?? 0), array_slice($args, 1)));
$check('report: "1 renewal came … Refresh tokens last 1 day", "3 times", "refresh token 1 day,"', str_contains($text, '1 renewal came after the refresh token had expired, so the app had to sign in again. Refresh tokens last 1 day (')
	&& str_contains($text, '3 times, an app sent') && str_contains($text, 'refresh token 1 day, log level') && !str_contains($text, '(s)'), $text);

// --- Discovery answered as Apache's error page (DreamHost) ---------------------
// Apache refused the request (403) and ran index.php as the error page: a 200
// needs an explicit Status line, or PHP-FPM sends none and the 403 stays.
$sl = [\Cybersalt\Component\Csmcpforj\Administrator\OAuth\OAuthServer::class, 'errorDocumentStatusLine'];
$check('status line: 200 after an Apache 403 is sent explicitly', $sl(200, ['REDIRECT_STATUS' => '403']) === 'Status: 200 OK');
$check('status line: 404 error page with our 400', $sl(400, ['REDIRECT_STATUS' => '404']) === 'Status: 400');
$check('status line: an ordinary rewrite (REDIRECT_STATUS 200) sends none', $sl(200, ['REDIRECT_STATUS' => '200']) === null && $sl(404, ['REDIRECT_STATUS' => '200']) === null);
$check('status line: no REDIRECT_STATUS (mod_php, nginx) sends none', $sl(200, []) === null);
$check('status line: same code as Apache sends none', $sl(403, ['REDIRECT_STATUS' => '403']) === null);
$check('sendJson uses the status line', str_contains(substr($src, (int) strpos($src, 'private static function sendJson'), 400), 'self::errorDocumentStatusLine($status, $_SERVER)'));

echo "oauth-diagnostics: $pass passed, $fail failed\n";

exit($fail === 0 ? 0 : 1);
