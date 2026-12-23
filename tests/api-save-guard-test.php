<?php

/**
 * Offline tests for ApiSaveGuard (since 2.19.0): saves through Joomla's web
 * services API can't change MCP for J's protections. No Joomla needed.
 *
 *  1. mergeParams(): every stored value kept (read-only mode, Tool access,
 *     log level, OAuth, support address, restricted switches and timer...),
 *     except OwnOptions::ALLOWED keys, and those only to an accepted value;
 *     keys not stored are not added; other guards' keys passed through.
 *  2. set_mcp_for_j_options' save (stored values + validated changes) goes
 *     through unchanged and reports nothing.
 *  3. mergePlugin(): MCP for J's own plugins keep enabled/access/params.
 *  4. isPermissionsPatch(): com_config "rules" for com_csmcpforj refused,
 *     any case; other components, reads and bodies without rules not.
 *  5. Wiring: the system plugin calls the guard in onExtensionBeforeSave
 *     for the API application and subscribes onAfterApiRoute.
 *
 * Run: php tests/api-save-guard-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$root  = dirname(__DIR__);
$admin = $root . '/packages/com_csmcpforj/admin';

require $admin . '/src/MCP/OwnOptions.php';
require $admin . '/src/MCP/RestrictedTools.php';
require $admin . '/src/MCP/RestrictedTimer.php';
require $admin . '/src/Helper/ProParamsGuard.php';
require $admin . '/src/MCP/ApiSaveGuard.php';

use Cybersalt\Component\Csmcpforj\Administrator\Helper\ProParamsGuard;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ApiSaveGuard as G;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\OwnOptions;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTimer;

$fail = 0;
$pass = 0;

$check = static function (string $name, bool $ok) use (&$fail, &$pass): void {
	if ($ok) {
		$pass++;

		return;
	}

	$fail++;
	fwrite(STDERR, "FAIL: $name\n");
};

// As the system plugin calls it: only the restricted timer's own keys are left to their guard.
$skip = static fn (string $key): bool => RestrictedTimer::isManagedKey($key);

$stored = [
	'read_only_mode'                => '1',
	'tool_access_rules'             => ['row0' => ['group' => '2', 'domains' => ['articles'], 'tools' => '', 'read_only' => '1']],
	'log_level'                     => 'all',
	'log_retention_days'            => '90',
	'oauth_enabled'                 => '0',
	'oauth_access_ttl'              => '3600',
	'oauth_refresh_days'            => '30',
	'reset_token_on_password_change' => '1',
	'media_allow_svg'               => '0',
	'media_upload_link_minutes'     => '15',
	'catalog_url'                   => 'https://www.cybersalt.com/catalog',
	'support_email'                 => 'help@example.com',
	'support_url'                   => 'https://example.com/support',
	'pro_recheck_seconds'           => '86400',
	'allow_install'                 => '0',
	'allow_mass_mail'               => '1',
	'restricted_auto_off_minutes'   => '60',
	'restricted_notify_super_users' => '1',
	'restricted_on_at_mass_mail'    => '1800000000',
	'pro_status'                    => 'active',
	'tool_list_chatgpt'             => 'auto',
	'media_strip_metadata'          => '0', // an administrator chose off
	'media_max_upload_mb'           => 20,
	'hover_reveal_delay_seconds'    => '3',
];

// --- 1. protections kept ---------------------------------------------------
$attack = [
	'read_only_mode'                => '0',
	'tool_access_rules'             => [],
	'log_level'                     => 'off',
	'log_retention_days'            => '1',
	'oauth_enabled'                 => '1',
	'oauth_access_ttl'              => '86400',
	'oauth_refresh_days'            => '365',
	'reset_token_on_password_change' => '0',
	'media_allow_svg'               => '1',
	'media_upload_link_minutes'     => '1440',
	'catalog_url'                   => 'https://evil.example/catalog',
	'support_email'                 => 'x@evil.example',
	'support_url'                   => 'javascript:alert(1)',
	'pro_recheck_seconds'           => '1',
	'allow_install'                 => '1',
	'restricted_auto_off_minutes'   => '0',
	'restricted_auto_off_keep'      => ['install'],
	'restricted_notify_super_users' => '0',
	'brand_new_key'                 => 'x',
] + $stored;

$m = G::mergeParams($attack, $stored, $skip);
$p = $m['params'];

foreach (['read_only_mode', 'log_level', 'log_retention_days', 'oauth_enabled', 'oauth_access_ttl', 'oauth_refresh_days',
	'reset_token_on_password_change', 'media_allow_svg', 'media_upload_link_minutes', 'catalog_url', 'support_email', 'support_url',
	'pro_recheck_seconds', 'allow_install', 'restricted_auto_off_minutes', 'restricted_notify_super_users'] as $key) {
	$check("kept: $key", ($p[$key] ?? null) === $stored[$key]);
	$check("reported: $key", in_array($key, $m['attempted'], true));
}

$check('kept: tool_access_rules', $p['tool_access_rules'] === $stored['tool_access_rules']);
$check('reported: tool_access_rules', in_array('tool_access_rules', $m['attempted'], true));
$check('not added: restricted_auto_off_keep (not stored)', !array_key_exists('restricted_auto_off_keep', $p));
$check('not added: unknown key', !array_key_exists('brand_new_key', $p));
$check('reported: unknown key', in_array('brand_new_key', $m['attempted'], true));
$check('pro_* kept as stored (unchanged)', $p['pro_status'] === 'active');
$check('other guards\' keys passed through (restricted_on_at_)', $p['restricted_on_at_mass_mail'] === '1800000000');
$check('other guards\' keys not reported', !in_array('pro_status', $m['attempted'], true) && !in_array('restricted_on_at_mass_mail', $m['attempted'], true));
$pro = G::mergeParams(['pro_status' => 'active-forged', 'pro_renewal_url' => 'javascript:x', 'pro_linked_by' => '42'] + $stored, $stored, $skip);
$check('pro_* posted: kept as stored (does not depend on ProParamsGuard)', $pro['params']['pro_status'] === 'active' && !isset($pro['params']['pro_renewal_url']) && !isset($pro['params']['pro_linked_by']));
$check('pro_* posted: reported', count(array_intersect(['pro_status', 'pro_renewal_url', 'pro_linked_by'], $pro['attempted'])) === 3);
$rt = G::mergeParams(['restricted_on_at_install' => '1'] + $stored, $stored, $skip);
$check('restricted timer keys left to their own guard', ($rt['params']['restricted_on_at_install'] ?? null) === '1' && $rt['attempted'] === []);
$check('unchanged switch kept', $p['allow_mass_mail'] === '1');

// A key the post dropped (com_config's form filter) is kept as stored.
$dropped = $stored;
unset($dropped['read_only_mode'], $dropped['tool_access_rules']);
$d = G::mergeParams($dropped, $stored, $skip);
$check('dropped key kept: read_only_mode', $d['params']['read_only_mode'] === '1');
$check('dropped key kept: tool_access_rules', $d['params']['tool_access_rules'] === $stored['tool_access_rules']);
$check('dropped keys are not attempts', $d['attempted'] === []);

// Switching a restricted tool off is safe (the timer does it in the same save).
$off = G::mergeParams(['allow_mass_mail' => '0'] + $stored, $stored, $skip);
$check('switch off allowed', $off['params']['allow_mass_mail'] === '0' && $off['attempted'] === []);
$on = G::mergeParams(['allow_install' => 1] + $stored, $stored, $skip);
$check('switch on refused (int 1)', $on['params']['allow_install'] === '0' && $on['attempted'] === ['allow_install']);
$on2 = G::mergeParams(['allow_uninstall' => '1'] + $stored, $stored, $skip);
$check('switch not stored, on: not added', !array_key_exists('allow_uninstall', $on2['params']) && $on2['attempted'] === ['allow_uninstall']);

// --- allowlisted keys --------------------------------------------------------
$ok = G::mergeParams(['tool_list_chatgpt' => 'compact', 'media_max_upload_mb' => '30', 'media_strip_metadata' => '1'] + $stored, $stored, $skip);
$check('allowed: tool_list_chatgpt compact', $ok['params']['tool_list_chatgpt'] === 'compact');
$check('allowed: media_max_upload_mb as int', $ok['params']['media_max_upload_mb'] === 30);
$check('allowed: strip metadata switched on', $ok['params']['media_strip_metadata'] === '1');
$check('allowed: nothing reported', $ok['attempted'] === []);

$bad = G::mergeParams(['tool_list_chatgpt' => 'full', 'hover_reveal_delay_seconds' => '0', 'media_max_upload_mb' => '9999'] + $stored, $stored, $skip);
$check('allowed key, AI-refused value kept: tool_list_chatgpt full', $bad['params']['tool_list_chatgpt'] === 'auto');
$check('allowed key, AI-refused value kept: hover delay 0', $bad['params']['hover_reveal_delay_seconds'] === '3');
$check('allowed key, out of range kept', $bad['params']['media_max_upload_mb'] === 20);
$check('allowed key refusals reported', count($bad['attempted']) === 3);

$keepOff = G::mergeParams($stored, $stored, $skip);
$check('admin\'s strip-metadata off survives an unchanged save', $keepOff['params']['media_strip_metadata'] === '0');
$check('unchanged save reports nothing', $keepOff['attempted'] === []);
$check('unchanged save stores the same', $keepOff['params'] == $stored);

$offStrip = G::mergeParams(['media_strip_metadata' => '1'] + $stored, ['media_strip_metadata' => '1'] + $stored, $skip);
$offStrip2 = G::mergeParams(['media_strip_metadata' => '0'] + $offStrip['params'], $offStrip['params'], $skip);
$check('allowed key, unsafe direction refused (strip metadata off)', $offStrip2['params']['media_strip_metadata'] === '1' && $offStrip2['attempted'] === ['media_strip_metadata']);

// Form types: "1" vs 1, nested arrays as objects, trailing spaces.
$typed = G::mergeParams(['read_only_mode' => 1, 'tool_access_rules' => json_decode(json_encode($stored['tool_access_rules'])), 'log_level' => 'all '] + $stored, $stored, $skip);
$check('form types: no false attempts', $typed['attempted'] === []);
$check('form types: stored value kept as stored', $typed['params']['read_only_mode'] === '1');

// Empty post for a key not stored is not an attempt.
$empty = G::mergeParams(['support_phone' => ''] + $stored, $stored, $skip);
$check('empty unknown key: not added, not reported', !array_key_exists('support_phone', $empty['params']) && $empty['attempted'] === []);

// --- 2. set_mcp_for_j_options' save ----------------------------------------------
$tool = $stored;
$checked = OwnOptions::validate(['tool_list_claude' => 'compact', 'cache_ttl_hours' => 12, 'media_jpeg_quality' => 70]);
$check('tool: validate ok', $checked['errors'] === []);

foreach ($checked['values'] as $k => $v) {
	$tool[$k] = $v;
}

$t = G::mergeParams($tool, $stored, $skip);
$check('tool save: values stored', $t['params']['tool_list_claude'] === 'compact' && $t['params']['cache_ttl_hours'] === '12' && $t['params']['media_jpeg_quality'] === 70);
$check('tool save: nothing reported', $t['attempted'] === []);
$check('tool save: protections untouched', $t['params']['read_only_mode'] === '1' && $t['params']['log_level'] === 'all');

// Every allowlisted key can be set to every AI value through the guard.
$allOk = true;

foreach (OwnOptions::ALLOWED as $name => $spec) {
	$values = $spec['type'] === 'choice' ? OwnOptions::aiValues($name) : [OwnOptions::aiMin($name), $spec['max']];

	foreach ($values as $value) {
		$r = G::mergeParams([$name => $value] + $stored, $stored, $skip);
		$want = OwnOptions::validate([$name => $value])['values'][$name] ?? null;

		if ($r['attempted'] !== [] && (string) ($stored[$name] ?? '') !== (string) $value) {
			$allOk = false;
			fwrite(STDERR, "  $name=$value refused\n");
		}

		if ($r['attempted'] === [] && (string) $r['params'][$name] !== (string) $want && (string) ($stored[$name] ?? '') !== (string) $value) {
			$allOk = false;
		}
	}
}

$check('every allowlisted key accepts every AI value', $allOk);

// No protection is on the allowlist (the guard leans on it).
foreach (['read_only_mode', 'tool_access_rules', 'log_level', 'log_retention_days', 'oauth_enabled', 'oauth_access_ttl', 'oauth_refresh_days',
	'media_allow_svg', 'catalog_url', 'support_email', 'support_url', 'rules', 'reset_token_on_password_change', 'media_upload_link_minutes',
	'restricted_auto_off_minutes', 'restricted_auto_off_keep', 'restricted_notify_super_users', 'pro_recheck_seconds'] as $key) {
	$check("not on the allowlist: $key", !OwnOptions::isAllowed($key));
}

foreach (RestrictedTimer::privileges() as $privilege) {
	$check("not on the allowlist: allow_$privilege", !OwnOptions::isAllowed('allow_' . $privilege));
}

// --- 3. own plugins ----------------------------------------------------------------
$check('own plugin: system', G::isOwnPlugin('plugin', 'system', 'csmcpforj'));
$check('own plugin: webservices', G::isOwnPlugin('plugin', 'webservices', 'csmcpforj'));
$check('own plugin: api-authentication', G::isOwnPlugin('plugin', 'api-authentication', 'csmcpforj'));
$check('own plugin: case', G::isOwnPlugin('plugin', 'System', 'CSMCPFORJ'));
$check('not own: add-on plugin', !G::isOwnPlugin('plugin', 'system', 'csmcpforjrst'));
$check('not own: other system plugin', !G::isOwnPlugin('plugin', 'system', 'cache'));
$check('not own: component', !G::isOwnPlugin('component', '', 'csmcpforj'));

$row = ['enabled' => 1, 'access' => 1, 'params' => '{"a":"1"}'];
$mp  = G::mergePlugin(['enabled' => 0, 'access' => 3, 'params' => '{"a":"2"}'], $row);
$check('plugin: enabled kept', $mp['columns']['enabled'] === 1);
$check('plugin: access kept', $mp['columns']['access'] === 1);
$check('plugin: params kept', $mp['columns']['params'] === '{"a":"1"}');
$check('plugin: attempts reported', $mp['attempted'] === ['enabled', 'access', 'params']);
$same = G::mergePlugin(['enabled' => '1', 'access' => '1', 'params' => ['a' => 1]], $row);
$check('plugin: same values report nothing', $same['attempted'] === []);
$ordering = G::mergePlugin(['ordering' => 5] + $row, $row);
$check('plugin: other columns not touched', !isset($ordering['columns']['ordering']) && $ordering['attempted'] === []);

$t1 = (object) ['type' => 'component', 'element' => 'COM_CSMCPFORJ'];
$t2 = (object) ['type' => 'plugin', 'folder' => 'system', 'element' => 'csmcpforj'];
$t3 = (object) ['type' => 'component', 'element' => 'com_content'];
$t4 = (object) ['type' => 'plugin', 'folder' => 'content', 'element' => 'csmcpforj'];
$check('guarded: component (any case)', G::isGuarded($t1));
$check('guarded: system plugin', G::isGuarded($t2));
$check('not guarded: com_content', !G::isGuarded($t3));
$check('not guarded: other folder', !G::isGuarded($t4));
$check('protectTable: other extension untouched', G::protectTable($t3) === [] && !isset($t3->params));

// --- 4. permissions --------------------------------------------------------------
$rules = ['rules' => ['core.admin' => ['2' => 1]]];
$check('rules PATCH refused', G::isPermissionsPatch('com_config', 'com_csmcpforj', 'PATCH', $rules));
$check('rules PATCH refused (case)', G::isPermissionsPatch('COM_CONFIG', 'Com_CsMcpForJ', 'patch', $rules));
$check('rules POST refused', G::isPermissionsPatch('com_config', 'com_csmcpforj', 'POST', $rules));
$check('rules empty array refused', G::isPermissionsPatch('com_config', 'com_csmcpforj', 'PATCH', ['rules' => []]));
$check('rules null refused', G::isPermissionsPatch('com_config', 'com_csmcpforj', 'PATCH', ['rules' => null]));
$check('no rules: not refused here', !G::isPermissionsPatch('com_config', 'com_csmcpforj', 'PATCH', ['log_level' => 'off']));
$check('GET not refused', !G::isPermissionsPatch('com_config', 'com_csmcpforj', 'GET', $rules));
$check('other component not refused', !G::isPermissionsPatch('com_config', 'com_content', 'PATCH', $rules));
$check('other option not refused', !G::isPermissionsPatch('com_content', 'com_csmcpforj', 'PATCH', $rules));
$check('bad body not refused here', !G::isPermissionsPatch('com_config', 'com_csmcpforj', 'PATCH', 'rules'));

// --- 5. wiring ----------------------------------------------------------------------
$plugin = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php');
$check('wiring: onAfterApiRoute subscribed', str_contains($plugin, "'onAfterApiRoute'                  => 'onAfterApiRoute'"));
$check('wiring: API save guard called for the API app', preg_match("/isClient\\('api'\\)[^\\n]*ApiSaveGuard::isGuarded\\(\\\$table\\)/", $plugin) === 1);
$check('wiring: protectTable leaves only the restricted timer keys to their guard', str_contains($plugin, 'static fn (string $key): bool => RestrictedTimer::isManagedKey($key)'));

$before = strpos($plugin, 'ApiSaveGuard::protectTable(');
$pro    = strpos($plugin, 'ProParamsGuard::protectTable($table)');
$watch  = strpos($plugin, 'RestrictedSwitchWatch::beforeSave($table');
$check('wiring: order restricted -> API guard -> ProParamsGuard', $watch !== false && $before !== false && $pro !== false && $watch < $before && $before < $pro);

// The API guard call is not inside a try (it must stop the save when it can't read).
$segment = substr($plugin, (int) $watch, (int) $before - (int) $watch);
$check('wiring: API guard not swallowed by a catch', substr_count($segment, 'try {') === substr_count($segment, '} catch') - 1); // the segment starts inside the restricted block's try

// set_plugin_params' own-plugin refusal looks at the row it found: the
// database ignores case and accents in the names it was asked for.
$spp = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Tools/Extensions/SetPluginParamsTool.php');
$check('set_plugin_params: own-plugin check is case-insensitive', str_contains($spp, "\$folder  = PrivilegeGuard::name(\$this->requireString(\$arguments, 'folder'));")
	&& str_contains($spp, "\$element = PrivilegeGuard::name(\$this->requireString(\$arguments, 'element'));")
	&& str_contains($spp, "(in_array(\$foundFolder, self::OWN_FOLDERS, true) && \$foundElement === 'csmcpforj')"));
// The permissions refusal logs only requests with a credential, once a minute.
$check('wiring: permissions refusal log throttled', str_contains($plugin, "HTTP_X_JOOMLA_TOKEN") && str_contains($plugin, "time() - 60"));
// --- 6. API save before the Options were ever saved (rc2) ----------------------------
// A required field the save doesn't carry (restricted_auto_off_minutes, new in 2.19.0)
// made every API save fail "Field required" until the Options were saved once.
$xml = simplexml_load_file($admin . '/config.xml');
$required = static function (\SimpleXMLElement $x, array $d): array {
	// Joomla's Form: a required field with no value (missing or '') fails.
	$missing = [];
	foreach ($x->xpath('//field[@required="true" or @required="required" or @required="1"]') as $fl) {
		$v = $d[(string) $fl['name']] ?? null;
		if ($v === null || $v === '' || $v === []) {
			$missing[] = (string) $fl['name'];
		}
	}
	return $missing;
};
$stored2181 = ['read_only_mode' => '1', 'log_level' => 'all', 'tool_list_claude' => 'full'];
$posted     = array_replace($stored2181, ['tool_list_claude' => 'lean']); // what com_config's API validates
$check('before: the save is refused (Field required)', $required($xml, $posted) === ['restricted_auto_off_minutes']);
$filled = G::fillMissingRequired($xml, $posted);
$check('after: nothing required is missing', $required($xml, $filled) === []);
$check('after: the limit gets its default 60', ($filled['restricted_auto_off_minutes'] ?? null) === '60');
$check('after: RestrictedTimer reads 60', RestrictedTimer::minutes($filled) === 60);
$check('after: the posted values are untouched', array_diff_key($filled, ['restricted_auto_off_minutes' => 1]) === $posted);
$fresh = G::fillMissingRequired($xml, ['tool_list_claude' => 'lean']);
$check('fresh install ({}): only the required field added', $fresh === ['tool_list_claude' => 'lean', 'restricted_auto_off_minutes' => '60']);
$check('a value that is there is kept (30)', G::fillMissingRequired($xml, ['restricted_auto_off_minutes' => '30'])['restricted_auto_off_minutes'] === '30');
$check('an empty value is left for validation', G::fillMissingRequired($xml, ['restricted_auto_off_minutes' => ''])['restricted_auto_off_minutes'] === '');
$check('0 is kept as posted (the API guard then keeps the stored limit)', G::fillMissingRequired($xml, ['restricted_auto_off_minutes' => 0])['restricted_auto_off_minutes'] === 0);
$synthetic = simplexml_load_string('<form><fieldset><field name="a" required="true" default="x"/><field name="b" required="true"/><field name="c" default="y"/></fieldset><fields name="g"><field name="d" required="true" default="z"/></fields></form>');
$check('only required top-level fields with a default are filled', G::fillMissingRequired($synthetic, []) === ['a' => 'x']);
$check('wiring: onContentBeforeValidateData subscribed', str_contains($plugin, "'onContentBeforeValidateData'      => 'onContentBeforeValidateData'"));
$hook = substr($plugin, (int) strpos($plugin, 'public function onContentBeforeValidateData('), 1400);
$check('wiring: API app, com_config.component, com_csmcpforj only', str_contains($hook, "isClient('api')") && str_contains($hook, "'com_config.component'") && str_contains($hook, "!== 'com_csmcpforj'"));
$check('wiring: fills through ApiSaveGuard and hands the data back', str_contains($hook, 'ApiSaveGuard::fillMissingRequired(') && str_contains($hook, 'updateData($filled)'));

echo "api-save-guard: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
