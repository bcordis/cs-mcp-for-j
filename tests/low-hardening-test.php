<?php

/**
 * 2.19.2 hardening: small source-level checks for the low-severity fixes
 * (each section names the tool or class it covers). They read the source,
 * so they need no Joomla install.
 *
 * Run: php tests/low-hardening-test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function src(string $rel): string
{
	global $root;

	$path = $root . '/' . $rel;

	if (!is_file($path)) {
		echo "FAIL: missing $rel\n";

		return '';
	}

	return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

/** Both texts are present and $first comes before $second. */
function before(string $haystack, string $first, string $second): bool
{
	$a = strpos($haystack, $first);
	$b = strpos($haystack, $second);

	return $a !== false && $b !== false && $a < $b;
}

function check(bool $ok, string $what): void
{
	global $pass, $fail;

	if ($ok) {
		$pass++;
	} else {
		$fail++;
		echo "FAIL: $what\n";
	}
}

$tools = 'packages/plg_system_csmcpforj/src/Tools/';
$admin = 'packages/com_csmcpforj/admin/src/';

// get_private_message: the sender's email only for a Super User.
$s = src($tools . 'PrivateMessages/GetPrivateMessageTool.php');
check(str_contains($s, "unset(\$row['from_email'])"), 'get_private_message drops from_email');
check((bool) preg_match("/if \\(!\\\$actor->authorise\\('core\\.admin'\\)\\) \\{\\s*unset\\(\\\$row\\['from_email'\\]\\)/", $s), 'get_private_message keeps from_email for Super Users only');

// Template style + file writes: the com_templates screen's permissions.
foreach ([
	'Templates/UpdateTemplateStyleTool.php'     => "'core.edit', 'com_templates'",
	'Templates/SetDefaultTemplateStyleTool.php' => "'core.edit.state', 'com_templates'",
	'Templates/WriteTemplateFileTool.php'       => "'core.edit', 'com_templates'",
] as $file => $needle) {
	$s = src($tools . $file);
	check(str_contains($s, 'use CoreAclTrait;'), "$file uses CoreAclTrait");
	check(str_contains($s, '$this->requireCoreAction($actor, ' . $needle), "$file asks for $needle");
	// The check runs before anything is read or written.
	$run = substr($s, (int) strpos($s, 'protected function run('));
	check(str_contains($run, 'requireCoreAction') && (before($run, 'requireCoreAction', '$this->db') || !str_contains($run, '$this->db')), "$file checks first");
}

// install_extension: https only, public hosts only (SafeFetch::publicAddresses()).
if (!defined('_JEXEC')) {
	define('_JEXEC', 1);
}
require_once $root . '/' . $admin . 'Helper/SafeFetch.php';
$sf = \Cybersalt\Component\Csmcpforj\Administrator\Helper\SafeFetch::class;
foreach (['127.0.0.1', '10.1.2.3', '192.168.0.1', '169.254.169.254', '[::1]', '0.0.0.0', '[64:ff9b::a00:1]'] as $h) {
	$refused = false;
	try {
		$sf::publicAddresses($h);
	} catch (\RuntimeException $e) {
		$refused = true;
	}
	check($refused, "publicAddresses refuses $h");
}
check($sf::publicAddresses('8.8.8.8') === ['8.8.8.8'], 'publicAddresses keeps a public IP');
$s = src($tools . 'Extensions/InstallExtensionTool.php');
check(str_contains($s, "\$scheme !== 'https'"), 'install_extension: https only');
check(str_contains($s, 'SafeFetch::publicAddresses('), 'install_extension: public host check');
check(before($s, 'SafeFetch::publicAddresses(', 'InstallerHelper::downloadPackage('), 'install_extension: host checked before download');
$d = substr($s, (int) strpos($s, 'private function downloadPackage('));
check(before($d, "dispatch('onInstallerBeforePackageDownload', \$event)", 'SafeFetch::get($url'), 'install_extension: installer plugins (download keys) run before the download');
check(str_contains($d, "if (!function_exists('curl_init') || \$this->throughProxy()) {") && substr_count($s, 'InstallerHelper::downloadPackage($url)') === 1, 'install_extension: Joomla\'s own download only without curl or behind a proxy');
$fetch = static fn (string $method, mixed ...$args): mixed => (new \ReflectionMethod($sf, $method))->invoke(null, ...$args);
check($fetch('bareHost', 'https://WWW.Example.com/x') === $fetch('bareHost', 'https://example.com:443/y') && $fetch('bareHost', 'https://cdn.example.com/x') !== $fetch('bareHost', 'https://example.com/x')
	&& $fetch('bareHost', 'https://example.com:8443/x') !== $fetch('bareHost', 'https://example.com/x'), 'SafeFetch: headers go to the same host and port, www. or not');
foreach (['//cdn.example.com/x.zip' => 'https://cdn.example.com/x.zip', '?t=1' => 'https://dl.example.com/a/get?t=1', 'file.zip' => 'https://dl.example.com/a/file.zip',
	'../b.zip' => 'https://dl.example.com/a/../b.zip', 'https://other.example.com/x' => 'https://other.example.com/x', 'ftp://x/y' => 'ftp://x/y'] as $to => $want) {
	check($fetch('absolute', $to, 'https://dl.example.com/a/get?id=5') === $want, "SafeFetch: redirect to $to");
}
check($fetch('absolute', 'b.zip', 'https://example.com') === 'https://example.com/b.zip', 'SafeFetch: relative redirect from a bare host');
check($fetch('normalise', ' https://example.com/my file.zip?n=é#part ') === 'https://example.com/my%20file.zip?n=%C3%A9', 'SafeFetch: spaces and accents encoded, fragment dropped, %20 kept');
check($fetch('normalise', 'https://example.com/a%20b?x=1&y=[2]') === 'https://example.com/a%20b?x=1&y=[2]', 'SafeFetch: an ordinary address is left alone');
check($fetch('normalise', 'https://example.com:/a') === 'https://example.com/a' && $fetch('normalise', 'https://[2606:4700::1111]/a') === 'https://[2606:4700::1111]/a', 'SafeFetch: an empty port and an IPv6 address');
foreach (['https://exa%6dple.com/x', "https://exa\u{2024}mple.com\u{0}/x", 'https://a b.com/x'] as $u) {
	$refused = false;
	try {
		$refused = !str_starts_with($fetch('normalise', $u), 'https://exa') && false;
	} catch (\RuntimeException $e) {
		$refused = true;
	}
	check($refused, 'SafeFetch refuses host ' . json_encode($u));
}
check($fetch('absolute', '/b.zip', 'https://example.com:8443/a') === 'https://example.com:8443/b.zip' && $fetch('absolute', '/b.zip', 'https://example.com/a') === 'https://example.com/b.zip', 'SafeFetch: a relative redirect keeps host and port');
$f = src($admin . 'Helper/SafeFetch.php');
check(str_contains($f, "\$same   = self::bareHost(\$url) === \$home;") && str_contains($f, "(\$same ? \$options : array_diff_key(\$options, ['headers' => 1]))"), 'SafeFetch: no headers for another host');
foreach (['http://example.com/a.zip' => [], 'https://u:p@example.com/a.zip' => [], 'https://example.com:8443/a.zip' => [], 'https://127.0.0.1:8443/a.zip' => ['any_port' => true], 'https://10.0.0.1/a.zip' => ['any_port' => true]] as $u => $o) {
	$refused = false;
	try {
		$fetch('fetchOnce', $u, 1000, $o);
	} catch (\RuntimeException $e) {
		$refused = true;
	}
	check($refused, "SafeFetch refuses $u");
}

// clear_cache: System → Clear Cache's own gate.
$s = src($tools . 'System/ClearCacheTool.php');
check(before($s, "\$this->requireCoreAction(\$actor, 'core.manage', 'com_cache'", '$this->cleanStore('), 'clear_cache asks for the Clear Cache screen\'s permission');

// Modules assigned to no page are never on the site.
check(str_contains(src($tools . 'Modules/ListModulesTool.php'), "->where('EXISTS (SELECT 1 FROM ' . \$this->db->quoteName('#__modules_menu', 'mm')") && str_contains(src($tools . 'Modules/GetModuleTool.php'), '&& $this->moduleHasPage((int) $row[\'id\'])'), 'modules: an unassigned module is not shown as a site module');

// Permissions: groups above the ones new users join count too.
$s = src($tools . 'Permissions/SetComponentPermissionTool.php');
check(str_contains($s, '$this->joinGroupsAndParents()') && str_contains($s, "\$db->quoteName('p.lft') . ' <= ' . \$db->quoteName('g.lft')"), 'permissions: parents of the join groups are checked');
check(str_contains(src($admin . 'Helper/SafeFetch.php'), '$ips  = self::publicAddresses($host);'), 'SafeFetch downloads use the same check');

// get_user include_profile: other plugins' credentials are redacted.
$s = src($tools . 'Users/GetUserTool.php');
check(preg_match("/private const SECRET_PROFILE_KEY = '([^']+)';/", $s, $m) === 1, 'get_user has SECRET_PROFILE_KEY');
$re = $m[1] ?? '/^$/';
foreach (['joomlatoken.token', 'dpcalendar.private_token', 'foo.api_key', 'foo.apikey', 'foo.secret', 'foo.client_secret', 'foo.password', 'foo.passwd', 'foo.access_token', 'foo.refresh-token', 'foo.otp', 'foo.key'] as $k) {
	check(preg_match($re, $k) === 1, "get_user redacts $k");
}
// The two helpers, lifted out of the tool and run on their own.
$body = substr($s, (int) strpos($s, '	/** Whether a profile key names a credential, camelCase'));
$body = substr($body, 0, (int) strpos($body, "\n	/**\n	 * Returns all #__user_profiles rows"));
eval('final class ProfileProbe { private const SECRET_PROFILE_KEY = ' . var_export($re, true) . '; ' . $body . ' }');
foreach (['joomlatoken.token', 'x.googleApiKey', 'x.userToken', 'x.clientSecret', 'x.licenseKey', 'x.license', 'x.licence', 'x.token2', 'x.oauth', 'x.bearer', 'x.credentials', 'x.API_KEY'] as $k) {
	check(ProfileProbe::isSecretProfileKey($k), "get_user hides $k");
}
foreach (['joomlatoken.enabled', 'profile.address1', 'profile.aboutme', 'profile.website', 'foo.monkey', 'foo.keywords', 'profile.postal_code', 'foo.tokenized_name', 'x.favoriteColor', 'profile.dob'] as $k) {
	check(!ProfileProbe::isSecretProfileKey($k), "get_user keeps $k");
}
check(ProfileProbe::holdsSecret('{"google":{"accessToken":"abc"}}') && !ProfileProbe::holdsSecret('{"google":{"accessToken":""},"city":"Bowen"}') && !ProfileProbe::holdsSecret('"Bowen"') && !ProfileProbe::holdsSecret('[1,2]'), 'get_user looks inside JSON values');
check(str_contains($s, "\$key === 'joomlatoken.token' || self::isSecretProfileKey(\$key) || self::holdsSecret(\$value)"), 'get_user applies both');

// get_system_information phpInfo: wider secret redaction. The method is
// lifted out of the tool's source and run on its own.
$s = src($tools . 'System/GetSystemInformationTool.php');
if (preg_match('/(private static function redactRequestSecrets\(mixed \$value\): mixed\n\t\{.*?\n\t\})/s', $s, $m) === 1) {
	eval('final class RedactProbe { ' . str_replace('private static', 'public static', $m[1]) . ' }');
	$out = RedactProbe::redactRequestSecrets([
		'DATABASE_URL' => 'mysql://u:p@db/x', 'APP_DSN' => 'pgsql:host=db;password=x', 'DB_PWD' => 'x',
		'REDIS_URL' => 'redis://:pw@cache:6379', 'HTTP_AUTHORIZATION' => 'Bearer x',
		'CACHE_ADDR' => 'redis://default:hunter2@10.0.0.5:6379/0', 'HOME' => '/home/site', 'PATH' => '/usr/bin',
		'nested' => ['MAIL' => 'smtp://bob:pw@mail:25', 'SERVER_NAME' => 'example.org'],
	]);
	foreach (['DATABASE_URL', 'APP_DSN', 'DB_PWD', 'REDIS_URL', 'HTTP_AUTHORIZATION'] as $k) {
		check($out[$k] === '[removed]', "phpInfo removes $k");
	}
	check($out['CACHE_ADDR'] === 'redis://default:[removed]@10.0.0.5:6379/0', 'phpInfo masks a password inside a URL value');
	check($out['nested']['MAIL'] === 'smtp://bob:[removed]@mail:25', 'phpInfo masks nested URL passwords');
	check($out['HOME'] === '/home/site' && $out['PATH'] === '/usr/bin' && $out['nested']['SERVER_NAME'] === 'example.org', 'phpInfo keeps ordinary values');
} else {
	check(false, 'redactRequestSecrets found');
}

// ArgumentSecretGuard: keys and encoded forms of a session credential.
require_once $root . '/' . $admin . 'MCP/Security/ArgumentSecretGuard.php';
$guard  = \Cybersalt\Component\Csmcpforj\Administrator\MCP\Security\ArgumentSecretGuard::class;
$secret = 'c2hhMjU2OjQyOmFiY2RlZjAxMjM0NTY3ODk+/=x';
$refuses = static function (array $args) use ($guard, $secret): bool {
	try {
		$guard::assertNoSecretsIn($args, [$secret]);
	} catch (\RuntimeException $e) {
		return true;
	}

	return false;
};
check($refuses(['a' => 'x' . $secret . 'y']), 'secret guard: plain value');
check($refuses(['params' => [$secret => 'v']]), 'secret guard: array key');
check($refuses(['u' => 'https://x.test/?t=' . rawurlencode($secret)]), 'secret guard: rawurlencoded');
check($refuses(['u' => 'https://x.test/?t=' . urlencode($secret)]), 'secret guard: urlencoded');
check($refuses(['u' => 'https://x.test/?t=' . preg_replace_callback('/%[0-9A-F]{2}/', static fn ($m) => strtolower($m[0]), rawurlencode($secret))]), 'secret guard: lower-case percent encoding');
foreach (['', 'a', 'ab', 'abc'] as $lead) {
	$b = base64_encode($lead . 'Authorization: Bearer ' . $secret . ' end');
	check($refuses(['body' => $b]), 'secret guard: base64 with ' . strlen($lead) . ' lead bytes');
	check($refuses(['body' => rtrim(strtr($b, '+/', '-_'), '=')]), 'secret guard: base64url with ' . strlen($lead) . ' lead bytes');
}
check(!$refuses(['a' => 'ordinary text', 'b' => ['k' => base64_encode('nothing secret here at all')]]), 'secret guard: ordinary arguments pass');
$hmac  = str_repeat('ab12', 16);
$token = base64_encode('sha256:42:' . $hmac);
$hits  = static function (array $args) use ($guard, $token): bool {
	try {
		$guard::assertNoSecretsIn($args, [$token]);
	} catch (\RuntimeException $e) {
		return true;
	}

	return false;
};
check($hits(['a' => 'sha256:42:' . $hmac]) && $hits(['a' => "key $hmac"]) && $hits(['a' => bin2hex($token)]) && $hits(['a' => rawurlencode(rawurlencode($token . '='))]), 'secret guard: the decoded token, its key, hex and double percent-encoding');
check(!$hits(['a' => 'sha256:42:', 'b' => str_repeat('cd34', 16)]), 'secret guard: another hash passes');

// Admin messages: remote and exception text is escaped before the message queue.
$s = src($admin . 'Controller/DashboardController.php');
check(str_contains($s, "htmlspecialchars((string) (\$registerResult['error'] ?? ''), ENT_QUOTES, 'UTF-8')"), 'dashboard: register error escaped');
check(str_contains($s, "htmlspecialchars((string) \$e->getMessage(), ENT_QUOTES, 'UTF-8')"), 'dashboard: update-check exception escaped');
check(str_contains($s, "\$srvMessage = CatalogHtml::advisory("), 'dashboard: server message filtered');
check(str_contains($s, "htmlspecialchars((string) \$email, ENT_QUOTES, 'UTF-8')"), 'dashboard: email escaped');
$s = src($admin . 'Controller/SupportController.php');
check(str_contains($s, "htmlspecialchars((string) \$e->getMessage(), ENT_QUOTES, 'UTF-8')"), 'support: mailer exception escaped');
$s = src($admin . 'Controller/CatalogController.php');
check(substr_count($s, "htmlspecialchars((string) \$row['element'], ENT_QUOTES, 'UTF-8')") === 3, 'catalog: element escaped in toggle + uninstall messages');
check(!preg_match('/(setMessage|enqueueMessage)\([^;]*(?<!htmlspecialchars\(\(string\) )(?<!scrub\()\$e->getMessage\(\)/', implode('', array_map('src', [$admin . 'Controller/DashboardController.php', $admin . 'Controller/SupportController.php', $admin . 'Controller/CatalogController.php']))), 'no raw exception text in setMessage');

// JSON-RPC batches: at most MAX_BATCH messages, empty batches refused.
$s = src($admin . 'MCP/Server.php');
check(str_contains($s, 'private const MAX_BATCH = 10;'), 'Server: MAX_BATCH = 10');
$h = substr($s, (int) strpos($s, 'public function handle(mixed $message)'));
check(before($h, 'count($message) > self::MAX_BATCH', 'foreach ($message as $sub)'), 'Server: batch size checked before any message runs');
check(str_contains($h, "\$message === [] || count(\$message) > self::MAX_BATCH"), 'Server: empty batch refused');

// OAuth token check before sign-in: a database error means "not valid".
$s = src($admin . 'OAuth/OAuthServer.php');
check((bool) preg_match('/try \{\s*self::\$validated\[\$token\] = self::doValidate\(\$token\);\s*\} catch \(\\\\Throwable \$e\) \{\s*self::\$rejections\[[^\]]+\] = [^;]+;\s*self::\$validated\[\$token\] = null;/', $s), 'validateAccessToken catches failures and rejects');

// create_module answers with the title as saved.
$s = src($tools . 'Modules/CreateModuleTool.php');
check(str_contains($s, "'title'    => \$saved !== null ? (string) \$saved : \$data['title'],"), 'create_module returns the saved title');
check(before($s, '$this->saveAdminModel(', "->from(\$db->quoteName('#__modules'))"), 'create_module reads the title after the save');

// Upload links end with the connection: OAuth app named in the link, API token seed in the key.
$s = src($admin . 'Helper/MediaUploadLink.php');
check(str_contains($s, "'c' => self::requestOAuthClient((int) \$user->id),"), 'upload link names the OAuth app');
check(str_contains($s, "!OAuthServer::hasLiveGrant(\$client, (int) \$user->id)"), 'upload link checks the app is still connected');
$v = substr($s, (int) strpos($s, 'private static function verify('));
check(before($v, 'hash_equals(', 'hasLiveGrant('), 'upload link: signature checked before the grant lookup');
check(str_contains($s, ". '|' . self::apiTokenSeed((int) \$user->id), true);"), 'upload link key covers the API token seed');
check(str_contains($s, "\$db->quote('joomlatoken.token')"), 'upload link reads the joomlatoken seed');
$o = src($admin . 'OAuth/OAuthServer.php');
check(str_contains($o, 'public static function hasLiveGrant(string $clientId, int $userId): bool'), 'OAuthServer::hasLiveGrant exists');
$g = substr($o, (int) strpos($o, 'public static function hasLiveGrant('), 1800);
foreach (["'t.revoked') . ' = 0'", "'c.revoked') . ' = 0'", "'t.expires') . ' > :now'", "'t.user_id') . ' = :u'"] as $needle) {
	check(str_contains($g, $needle), "hasLiveGrant checks $needle");
}

// Activity log: wider redaction of tool arguments.
require_once $root . '/' . $admin . 'Log/ActivityLog.php';
require_once $root . '/' . $admin . 'Log/CallPrivacy.php';
$log = \Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog::class;
$r   = $log::redact([
	'license' => 'ABC-123', 'licence_key' => 'x', 'code' => 'authcode', 'auth_code' => 'x', 'authorization' => 'Basic x',
	'session_id' => 'x', 'passphrase' => 'x', 'smtp_pwd' => 'x', 'otp' => '123456',
	'fields' => [['name' => 'password', 'value' => 'hunter2'], ['name' => 'colour', 'value' => 'blue'], ['key' => 'api_key', 'value' => 'k']],
	'note' => 'use mcpj_at_0123456789abcdef please', 'text' => 'token c2hhMjU2OjQyOmFiY2RlZjAxMjM0NTY3ODlhYmNkZWY= end',
	'title' => 'Hello', 'author' => 'Jane', 'created_by_alias' => 'J', 'postal_code' => 'V0N', 'footprint' => 'f', 'profile_key' => 'profile.city',
]);
foreach (['license', 'licence_key', 'code', 'auth_code', 'authorization', 'session_id', 'passphrase', 'smtp_pwd', 'otp'] as $k) {
	check($r[$k] === '[redacted]', "log redacts $k");
}
check($r['fields'][0]['value'] === '[redacted]' && $r['fields'][2]['value'] === '[redacted]', 'log redacts secret name/value pairs');
check($r['fields'][1]['value'] === 'blue', 'log keeps ordinary name/value pairs');
check($r['note'] === 'use mcpj_at_[redacted] please', 'log masks MCP for J tokens in text');
check($r['text'] === 'token [redacted] end', 'log masks Joomla API tokens in text');
foreach (['title' => 'Hello', 'author' => 'Jane', 'created_by_alias' => 'J', 'postal_code' => 'V0N', 'footprint' => 'f', 'profile_key' => 'profile.city'] as $k => $v) {
	check($r[$k] === $v, "log keeps $k");
}

// Support form: log rows attached only when ticked, and masked.
$s = src('packages/com_csmcpforj/admin/tmpl/support/default.php');
check(str_contains($s, 'name="support_attach_log" value="1">'), 'support: attach-log box unticked by default');
$s = src($admin . 'Controller/SupportController.php');
check(str_contains($s, 'ConnectionDiagnostics::scrub($logs->getTextDump('), 'support: attached rows masked');

// OAuth app registration: each redirect URI is size-capped (registration and CIMD).
$s = src($admin . 'OAuth/OAuthServer.php');
check(str_contains($s, 'private const MAX_REDIRECT_URI_LENGTH = 2000;'), 'MAX_REDIRECT_URI_LENGTH = 2000');
check(substr_count($s, 'strlen($uri) > self::MAX_REDIRECT_URI_LENGTH') === 2, 'redirect URI length checked for registration and CIMD');

// Registrations nobody approved are removed after a while; approved ones stay.
$s = src($admin . 'OAuth/OAuthServer.php');
check(before($s, '$db->insertObject(self::T_CODES, $codeRow);', 'self::markApproved((string) $client->client_id);'), 'an approved app is marked when its code is made');
$p = substr($s, (int) strpos($s, 'private static function purgeUnapprovedClients()'), 1400);
check(str_contains($p, "\$db->quoteName('approved') . ' IS NULL'") && str_contains($p, '$none(self::T_CODES)') && str_contains($p, '$none(self::T_TOKENS)'), 'clean-up leaves apps that were approved or hold codes or tokens');
$i = src('script.php');
check(before($i, "ADD COLUMN `approved` datetime NULL DEFAULT ' . \$db->quote('2026-01-01 00:00:00')", 'ALTER COLUMN `approved` SET DEFAULT NULL') && str_contains($i, '$this->ensureApprovedColumn();'), 'apps registered before the update count as approved, new ones do not');

// Logs: the protection audit trail is deleted / cleared by Super Users only.
$s = src($admin . 'Controller/LogsController.php');
foreach (['auth.protection_changed', 'auth.protection_kept', 'auth.pro_values_kept', 'protections.api_kept', 'protections.api_refused', 'restricted', 'restricted.switched_on', 'restricted.auto_off', 'log.cleared', 'log.deleted'] as $e) {
	check(in_array($e, $log::AUDIT_EVENTS, true), "logs: $e is part of the audit trail");
}
$d = substr($s, (int) strpos($s, 'public function delete()'), 2500);
check((bool) preg_match('/if \(!self::isSuperUser\(\)\) \{\s*\$query->whereNotIn\(\$db->quoteName\(\'event\'\), ActivityLog::AUDIT_EVENTS, ParameterType::STRING\);/', $d), 'logs: delete keeps audit rows for non-Super Users');
check(before($d, 'AUDIT_EVENTS', '->execute()'), 'logs: audit filter added before the delete runs');
$p = substr($s, (int) strpos($s, 'public function purge()'), 900);
check(str_contains($p, 'if (!self::isSuperUser()) {') && before($p, 'isSuperUser', 'TRUNCATE'), 'logs: Clear All needs a Super User');
check(str_contains($s, "return \$user !== null && \$user->authorise('core.admin');"), 'logs: isSuperUser = global core.admin');
check(str_contains(src($admin . 'View/Logs/HtmlView.php'), "if (\$user->authorise('core.admin')) {\n\t\t\t\t\t\$toolbar->popupButton('clear-all'"), 'logs: Clear All button for Super Users only');

// Form filter: when the item's form can't load, strings still go through the user's Text Filters.
$s = src($admin . 'MCP/AbstractTool.php');
$f = substr($s, (int) strpos($s, 'protected function csmcpApplyFormTextFilters('), 2400);
check(str_contains($f, 'ComponentHelper::filterText($s)') && str_contains($f, 'FormDataFilter::cleanJsonText($value, $filter) ?? $filter($value);'), 'form filter: fallback is filterText, inside JSON text too');
check(str_contains($f, 'if (is_string($key) && FormDataFilter::isSecretName($key)) {') && str_contains($f, '$data[$key] = $noForm($value);'), 'form filter: fallback skips secret-named keys at any depth');
check((bool) preg_match('/if \(\$value === null && FormDataFilter::isSubform\(\$xml, \$path\)\) \{\s*\$value = \$noForm\(\[\'v\' => FormDataFilter::get\(\$work, \$path\)\]\)\[\'v\'\];/', $s), 'form filter: rows the form could not read are kept, text-filtered, not blanked');
check($log::isSecretKey('smtp_pass') && $log::isSecretKey('api_key') && !$log::isSecretKey('introtext'), 'isSecretKey is public and sane');
check(substr_count($f, 'return $noForm($data);') === 4, 'form filter: all four no-form exits use the fallback');
check(!preg_match('/\n\t\t\treturn \$data;\n\t\t\}(?!;)/', substr($f, 0, (int) strpos($f, 'FormDataFilter::decodeJsonGroups'))), 'form filter: no unfiltered early return');

// Scheduled tasks and users go through their form's filters before the save.
foreach ([
	'ScheduledTasks/SaveScheduledTaskTrait.php' => '$this->csmcpApplyFormTextFilters($model, $data, [\'type\' => $type]);',
	'Users/CreateUserTool.php'                  => '$this->csmcpApplyFormTextFilters($model, $data);',
	'Users/UpdateUserTool.php'                  => '$data = $this->csmcpApplyFormTextFilters($model, $data);',
] as $file => $needle) {
	$s = src($tools . $file);
	check(str_contains($s, $needle), "$file filters before saving");
	check(before($s, $needle, '$model->save($data)') && substr_count($s, '$model->save(') === 1, "$file has no unfiltered save");
	check(!str_starts_with($file, 'Users') || str_contains($s, 'return ToolResult::error(self::usernameRefusal());'), "$file refuses a username the filter would change");
}

// Options: the Install extensions switch names every tool it allows, in every language.
$langs = glob($root . '/packages/com_csmcpforj/admin/language/*/com_csmcpforj.ini') ?: [];
check(count($langs) === 17, 'Install switch: 17 language files');
foreach ($langs as $ini) {
	$strings = parse_ini_file($ini, false, INI_SCANNER_RAW) ?: [];
	$desc    = (string) ($strings['COM_CSMCPFORJ_CONFIG_ALLOW_INSTALL_DESC'] ?? '');
	foreach (['install_extension', 'install_discovered_extensions', 'apply_joomla_update', 'install_language_pack'] as $tool) {
		check(str_contains($desc, $tool), basename(dirname($ini)) . " Install switch names $tool");
	}
}

// set_custom_field_value: unpublished fields and hidden field groups, as the edit screen.
$s = src($tools . 'Fields/SetFieldValueTool.php');
check(str_contains($s, "\$this->db->quoteName(['g.state', 'g.access'], ['group_state', 'group_access'])"), 'field value: loads the group state + access');
check(str_contains($s, "(int) \$field['state'] === 1"), 'field value: unpublished field refused');
check(str_contains($s, "(int) \$field['group_state'] === 1 && in_array((int) \$field['group_access'], \$levels, true)"), 'field value: hidden group refused');
check(before($s, '!$this->fieldOpenTo($actor, $field)', '$this->requireCanEditFieldItem('), 'field value: checked before the item');

// Read rule: a legacy 0000-00-00 Finish Publishing date is open in lists as in single reads.
$s = src($tools . 'ReadAccessTrait.php');
check(str_contains($s, "' OR ' . \$down . ' < ' . \$db->quote('0001-01-01 00:00:00') . ')'"), 'read rule: list SQL treats a zero Finish date as open');
check(str_contains($s, "str_starts_with(\$down, '0000')"), 'read rule: single read treats a zero Finish date as open');

// Privilege guard: a group with Web Services Login / API access counts as an admin group.
require_once $root . '/' . $admin . 'MCP/Security/PrivilegeGuard.php';
$pg = \Cybersalt\Component\Csmcpforj\Administrator\MCP\Security\PrivilegeGuard::class;
check(in_array('core.login.api', $pg::ADMIN_GROUP_ACTIONS, true) && in_array('core.api', $pg::ADMIN_GROUP_ACTIONS, true), 'ADMIN_GROUP_ACTIONS includes API login + API access');
check(array_intersect(['core.admin', 'core.manage', 'core.login.admin'], $pg::ADMIN_GROUP_ACTIONS) === ['core.admin', 'core.manage', 'core.login.admin'], 'ADMIN_GROUP_ACTIONS keeps the admin rights');

// Contacts: schema and field-value readers follow the contact read rule.
$s = src($tools . 'ReadAccessTrait.php');
check(str_contains($s, 'private function contactIdReadable(User $actor, int $id): bool'), 'contactIdReadable exists');
$c = substr($s, (int) strpos($s, 'private function contactIdReadable('), 2400);
foreach (["readScope(\$actor, 'com_contact')", "'com_contact.category.'", "(int) \$row['published'] === 1", 'readInPublishWindow(', "readLevelAllowed(\$actor, \$row['category_access'])"] as $needle) {
	check(str_contains($c, $needle), "contactIdReadable uses $needle");
}
check(str_contains(src($tools . 'Fields/GetFieldValuesTool.php'), '!$this->contactIdReadable($actor, $itemId)'), 'get_custom_field_values checks contacts');
check(str_contains(src($tools . 'SchemaOrg/GetArticleSchemaTool.php'), "\$context === 'com_contact.contact' && !\$this->contactIdReadable(\$actor, \$itemId)"), 'get_article_schema checks contacts');

// com_users: two-factor enforcement options are not changed through MCP.
$noAdmin = static fn (int $g): bool => false;
foreach (['forceMFAUserGroups' => [8], 'neverMFAUserGroups' => [2], 'mfaonsilent' => 1, 'silentresponses' => 'cookie', 'mfatrycount' => 99, 'mfatrytime' => 0] as $k => $v) {
	check(is_string($pg::userOptionsRefusal([], [$k => $v], $noAdmin)), "com_users $k refused");
}
check($pg::userOptionsRefusal(['new_usertype' => 2], ['useractivation' => 1, 'mfaredirectonlogin' => 1, 'new_usertype' => 2], $noAdmin) === null, 'com_users ordinary options pass');

// Uninstall: sign-in, two-factor and action log plugins (or a package carrying one) stay.
foreach ([['plugin', 'authentication', 'ldap'], ['plugin', 'Authentication', 'thirdparty'], ['plugin', 'multifactorauth', 'yubikey'], ['plugin', 'actionlog', 'joomla']] as [$t, $fo, $el]) {
	check(is_string($pg::uninstallRefusal($t, $fo, $el)), "uninstall refused for $fo/$el");
}
check($pg::uninstallRefusal('plugin', 'content', 'foo') === null && $pg::uninstallRefusal('component', '', 'com_foo') === null, 'uninstall allowed for ordinary extensions');
$s = src($tools . 'Extensions/UninstallTrait.php');
check(str_contains($s, "PrivilegeGuard::uninstallRefusal((string) \$row['type'], (string) \$row['folder'], (string) \$row['element'])"), 'unRefusal uses uninstallRefusal');
check(str_contains($s, "\$db->quoteName('package_id') . ' = ' . (int) \$row['extension_id']"), 'unRefusal checks a package\'s plugins');

// update_template_style: changing the default style needs Edit State, as Joomla's form.
$s = src($tools . 'Templates/UpdateTemplateStyleTool.php');
$h = substr($s, (int) strpos($s, "if (array_key_exists('home', \$arguments)) {"), 400);
check(before($h, 'validateHome(', "requireCoreAction(\$actor, 'core.edit.state', 'com_templates'") && before($h, "if (\$home !== (string) \$row['home']) {", "requireCoreAction(\$actor, 'core.edit.state'"), 'update_template_style: a changed home needs Edit State');

// Uninstall: a package's plugins also come from its manifest's file list.
$s = src($tools . 'Extensions/UninstallTrait.php');
check(str_contains($s, "'/packages/' . basename((string) \$row['element']) . '.xml'"), 'uninstall: reads the package manifest');
check(str_contains($s, "xpath('//files/file[@type=\"plugin\"]')") && str_contains($s, 'LIBXML_NONET'), 'uninstall: manifest plugin entries, no network');
$xml = simplexml_load_string('<extension type="package"><files><file type="plugin" id="plg_authentication_foo" group="authentication">a.zip</file><file type="plugin" id="bar" group="multifactorauth">b.zip</file><file type="component" id="com_x">c.zip</file></files></extension>');
$found = [];
foreach ($xml->xpath('//files/file[@type="plugin"]') ?: [] as $file) {
	$found[] = (string) $file['group'] . '/' . preg_replace('/^plg_' . preg_quote((string) $file['group'], '/') . '_/i', '', (string) $file['id']);
}
check($found === ['authentication/foo', 'multifactorauth/bar'], 'uninstall: manifest ids resolve to folder/element');
check(is_string($pg::uninstallRefusal('plugin', 'authentication', 'foo')), 'uninstall: such a manifest entry is refused');

// Upload links: header fallback as the sign-in plugin, and no unbound link on an OAuth request.
$s = src($admin . 'Helper/MediaUploadLink.php');
check((bool) preg_match("/\\\$auth = \\(string\\) \\(\\\$_SERVER\\['HTTP_AUTHORIZATION'\\] \\?\\? ''\\);\\s*if \\(\\\$auth === ''\\) \\{\\s*\\\$auth = \\(string\\) \\(\\\$_SERVER\\['REDIRECT_HTTP_AUTHORIZATION'\\] \\?\\? ''\\);/", $s), 'upload link: empty Authorization falls back to REDIRECT_');
check(before(substr($s, (int) strpos($s, 'private static function requestOAuthClient(')), "(string) \$grant['client_id'] === ''", 'throw new \\RuntimeException('), 'upload link: OAuth request without a client is refused');

// Scheduled tasks: the type's options are filtered once (stCheckParams), not twice.
$s = src($tools . 'ScheduledTasks/SaveScheduledTaskTrait.php');
check(before($s, "unset(\$data['params']);", 'csmcpApplyFormTextFilters($model, $data') && before($s, 'csmcpApplyFormTextFilters($model, $data', "\$data['params'] = \$params;"), 'scheduled task: params skip the second filter pass');

// Review follow-ups: mixed-case percent escapes; narrow no-form skip list.
$mixed = rawurlencode($secret);
$n = 0;
$mixed = (string) preg_replace_callback('/%[0-9A-F]{2}/', static function ($m) use (&$n) { return ($n++ % 2) ? strtolower($m[0]) : $m[0]; }, $mixed);
check($refuses(['u' => 'x=' . $mixed]), 'secret guard: mixed-case percent escapes');
require_once $root . '/' . $admin . 'MCP/Security/FormDataFilter.php';
$secretName = static fn (string $n): bool => \Cybersalt\Component\Csmcpforj\Administrator\MCP\Security\FormDataFilter::isSecretName($n);
check($secretName('smtp_password') && $secretName('api_key') && $secretName('password2'), 'no-form skip: secrets kept as sent');
check(!$secretName('cookie_notice_text') && !$secretName('license_text') && !$secretName('session_title'), 'no-form skip: ordinary text still filtered');

// @sections

echo "low-hardening: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
