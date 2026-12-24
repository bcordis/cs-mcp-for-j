<?php

/**
 * Offline tests for 2.19.3's sign-in: the two-factor step before Allow / Deny
 * (TwoFactorGate), the sign-in request that waits in the session (#82), the
 * login page address (#81) and Admin Tools' Super User login block (#83).
 * The parts that need Joomla are checked as source order.
 *
 * Run: php tests/two-factor-gate-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$admin  = dirname(__DIR__) . '/packages/com_csmcpforj/admin/src';
$plugin = dirname(__DIR__) . '/packages/plg_system_csmcpforj/src';

require $admin . '/Helper/TwoFactorGate.php';
require $admin . '/Helper/FirewallHelper.php';
require $admin . '/Helper/ConnectionDiagnostics.php';
require $admin . '/OAuth/OAuthServer.php';

use Cybersalt\Component\Csmcpforj\Administrator\Helper\ConnectionDiagnostics;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\FirewallHelper;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\TwoFactorGate;
use Cybersalt\Component\Csmcpforj\Administrator\OAuth\OAuthServer;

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

// The rule: checked, set-up demanded, account uses two-factor => pending.
foreach ([
	[false, false, false, false],
	[false, false, true, true],
	[true, false, true, false],
	[true, false, false, false],
	[true, true, false, true],
	[true, true, true, true],
	[false, true, false, true],
	[false, true, true, true],
] as [$checked, $demanded, $uses, $pending]) {
	$check(sprintf('pending(%d,%d,%d)', $checked, $demanded, $uses), TwoFactorGate::decide($checked, $demanded, static fn (): bool => $uses) === $pending);
}

$gate = (string) file_get_contents($admin . '/Helper/TwoFactorGate.php');
$check('a database error counts as pending', (bool) preg_match('/catch \(\\\\Throwable \$e\) \{\s*return true;/', $gate));
$check('still pending after Joomla\'s step is reported', str_contains($gate, 'return !self::isPending($app, $user);'));

// Order in handleAuthorize: signed in, two-factor, only then permission, consent and code.
$src  = (string) file_get_contents($admin . '/OAuth/OAuthServer.php');
$from = (int) strpos($src, 'function handleAuthorize(');
$fn   = substr($src, $from, (int) strpos($src, 'private static function keptRequests') - $from);
$at   = static fn (string $what): int => (int) (strpos($fn, $what) ?: PHP_INT_MAX);
$check('authorize: gate after the guest check', $at('$user->guest') < $at('TwoFactorGate::isPending('));
$check('authorize: gate before the MCP permission', $at('TwoFactorGate::isPending(') < $at('self::userMayUseMcp('));
$check('authorize: gate before the consent page', $at('TwoFactorGate::isPending(') < $at('self::renderConsent('));
$check('authorize: gate before the answer is read', $at('TwoFactorGate::isPending(') < $at("getCmd('decision'"));
$check('authorize: one gate, nothing drawn before it', substr_count($fn, 'renderConsent(') === 1);
$check('authorize: an answered request is forgotten before the code is made', $at('self::forgetRequest(') < $at("['code' => \$code"));

$token = (string) file_get_contents($plugin . '/Helper/TokenOnPasswordChange.php');
$check('token link: refused while two-factor is pending', strpos($token, 'TwoFactorGate::isPending(') !== false
	&& strpos($token, 'TwoFactorGate::isPending(') < strrpos($token, '->reset($userId)'));

$check('stale "must set up" flag is cleared only after Joomla let the account through', strpos($gate, 'isHandlingMultiFactorAuthentication();') < strpos($gate, "set('com_users.mandatory_mfa_setup', 0)")
	&& strpos($gate, "get('com_users.mfa_checked', 0) !== 0) {") < strpos($gate, "set('com_users.mandatory_mfa_setup', 0)"));

// Requests kept in the session (#82).
$check('authorize: size limit before anything is kept', $at('self::MAX_REQUEST_BYTES') < $at('self::keepRequest('));
$now  = 1800000000;
$good = ['t' => $now - 60, 'req' => ['client_id' => 'x']];
$live = OAuthServer::liveRequests([
	'a' => $good,
	'b' => ['t' => $now - 1800, 'req' => []],
	'c' => ['t' => $now + 5, 'req' => []],
	'd' => ['t' => $now],
	'e' => 'text',
	'f' => ['t' => $now, 'req' => 'text'],
	'g' => ['t' => $now, 'req' => []],
], $now);
$check('only fresh, well-formed requests are kept', array_keys($live) === ['a', 'g'] && $live['a'] === $good);
$check('nothing stored', OAuthServer::liveRequests(null, $now) === [] && OAuthServer::liveRequests('x', $now) === []);

// Joomla URL-decodes the return address after the two-factor step: it must survive that unchanged.
$resume = '&' . OAuthServer::REQUEST_KEY . '=' . bin2hex(random_bytes(16));
$check('resume address survives URL decoding', urldecode($resume) === $resume && !str_contains($resume, '=https'));
$check('login address carries the menu item (#81)', str_contains($src, "'&Itemid=' . (int) \$item->id"));
$check('login address never carries the whole request (#82)', !str_contains($fn, 'http_build_query('));

$system = (string) file_get_contents($plugin . '/Extension/Csmcpforj.php');
$route  = substr($system, (int) strpos($system, 'public function onAfterRoute('), 2500);
$check('plain login page is set after routing, on the site only', (bool) preg_match("/isClient\('site'\)\) \{\s*try \{\s*OAuthServer::plainSignInPage/", $route));

$check('plain login page stays out of the page cache', str_contains($system, "'onPageCacheIsExcluded'            => 'onPageCacheIsExcluded'") && OAuthServer::isPlainSignInPage() === false);

// Admin Tools (#83).
foreach (['{"nofesalogin":1}' => true, '{"nofesalogin":"1"}' => true, '{"nofesalogin":0}' => false, '{"nofesalogin":"0"}' => false, '{}' => false, '' => false, 'x' => false, '1' => false] as $json => $want) {
	$check('Admin Tools settings ' . $json, FirewallHelper::forbidsSuperUserLogin((string) $json) === $want);
}

$keys = static fn (array $facts): array => array_column(ConnectionDiagnostics::findings($facts), 'key');
$check('Diagnostics: finding when it blocks', in_array('SUPERLOGIN', $keys(['settings' => ['oauth_enabled' => true], 'super_login_blocked' => true]), true));
$check('Diagnostics: none with OAuth off', !in_array('SUPERLOGIN', $keys(['settings' => ['oauth_enabled' => false], 'super_login_blocked' => true]), true));
$check('Diagnostics: none when it allows', !in_array('SUPERLOGIN', $keys(['settings' => ['oauth_enabled' => true], 'super_login_blocked' => false]), true));

echo "two-factor-gate: $pass passed, $fail failed\n";

exit($fail === 0 ? 0 : 1);
