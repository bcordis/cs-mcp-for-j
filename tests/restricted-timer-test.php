<?php

/**
 * Offline tests for #79 (since 2.19.0): restricted-tools switches switch
 * themselves off after a set time. No Joomla needed.
 *
 *  1. RestrictedTimer: limit, due / not due, stays on, start the clock,
 *     switch off, and what an Options save stores (posted timer keys are
 *     never kept; a switch that went off while the page was open stays off).
 *  2. config.xml: the setting defaults to 60 minutes, no timer key is a
 *     form field (a field is postable), "Switches that stay on" lists every
 *     switch.
 *  3. The AI app can't change the timer: no restricted_* or allow_* key is
 *     in OwnOptions' allowlist.
 *  4. Every language string the code uses is in en-GB.
 *
 * Run: php tests/restricted-timer-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$root  = dirname(__DIR__);
$admin = $root . '/packages/com_csmcpforj/admin';

require $admin . '/src/MCP/RestrictedTools.php';
require $admin . '/src/MCP/RestrictedTimer.php';
require $admin . '/src/MCP/OwnOptions.php';
require $admin . '/src/Helper/ProParamsGuard.php';

use Cybersalt\Component\Csmcpforj\Administrator\Helper\ProParamsGuard;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\OwnOptions;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTimer as T;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTools;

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

$now = 1_800_000_000;

// --- 1. limit -------------------------------------------------------------
$check('limit: missing = 60', T::minutes([]) === 60);
$check('limit: empty string = 60', T::minutes([T::MINUTES_KEY => '']) === 60);
$check('limit: junk = 60', T::minutes([T::MINUTES_KEY => 'abc']) === 60);
$check('limit: 0 = never', T::minutes([T::MINUTES_KEY => '0']) === 0);
$check('limit: negative clamps to 0', T::minutes([T::MINUTES_KEY => -5]) === 0);
$check('limit: huge clamps to 30 days', T::minutes([T::MINUTES_KEY => 999999]) === 43200);
$check('limit: 15', T::minutes([T::MINUTES_KEY => '15']) === 15);

// --- due -----------------------------------------------------------------
$on = ['allow_install' => 1, T::ON_AT_PREFIX . 'install' => $now, T::ON_BY_PREFIX . 'install' => 42];
$check('due: not before the hour', T::due($on, $now + 3599) === []);
$check('due: at the hour', T::due($on, $now + 3600) === ['install']);
$check('due: long after', T::due($on, $now + 86400 * 9) === ['install']);
$check('expiresAt = on + 60 min', T::expiresAt($on, 'install') === $now + 3600);
$check('due: limit 0 never', T::due($on + [T::MINUTES_KEY => 0], $now + 86400 * 365) === []);
$check('due: kept switch never (array)', T::due($on + [T::KEEP_KEY => ['install']], $now + 86400 * 365) === []);
$check('due: kept switch never (string)', T::due($on + [T::KEEP_KEY => 'mass_mail, install'], $now + 86400) === []);
$check('due: keeping another switch does not keep this one', T::due($on + [T::KEEP_KEY => ['mass_mail']], $now + 3600) === ['install']);
$check('due: off switch never', T::due(['allow_install' => 0, T::ON_AT_PREFIX . 'install' => 1], $now) === []);
$check('due: shorter limit applies to a switch already on', T::due($on + [T::MINUTES_KEY => 15], $now + 900) === ['install']);
$check('due: start time far in the future counts as due', T::due(['allow_install' => 1, T::ON_AT_PREFIX . 'install' => $now + 86400], $now) === ['install']);
$check('due: start time a little ahead (clock skew) is not due', T::due(['allow_install' => 1, T::ON_AT_PREFIX . 'install' => $now + 60], $now) === []);
$check('due: no start time is not due (clock starts first)', T::due(['allow_install' => 1], $now + 999999) === []);
$check('due: string "1" counts as on', T::due(['allow_global_config' => '1', T::ON_AT_PREFIX . 'global_config' => (string) $now], $now + 3600) === ['global_config']);

// --- unstamped / stamp / switchOff ----------------------------------------
$legacy = ['allow_install' => 1, 'allow_mass_mail' => 1, 'allow_uninstall' => 0];
$check('unstamped: on switches with no time', T::unstamped($legacy) === ['install', 'mass_mail']);
$check('unstamped: a kept switch needs no clock', T::unstamped($legacy + [T::KEEP_KEY => ['mass_mail']]) === ['install']);
$check('unstamped: limit 0 needs no clock', T::unstamped($legacy + [T::MINUTES_KEY => 0]) === []);
$stamped = T::stamp($legacy, ['install', 'mass_mail', 'uninstall'], $now);
$check('stamp: clock starts now', T::onAt($stamped, 'install') === $now && T::onAt($stamped, 'mass_mail') === $now);
$check('stamp: off switch not stamped', !isset($stamped[T::ON_AT_PREFIX . 'uninstall']));
$check('stamp: keeps an existing time', T::onAt(T::stamp($on, ['install'], $now + 50), 'install') === $now);
$off = T::switchOff($on, ['install'], $now + 3600);
$check('switchOff: switch off', (int) $off['allow_install'] === 0);
$check('switchOff: start time removed', !isset($off[T::ON_AT_PREFIX . 'install']) && !isset($off[T::ON_BY_PREFIX . 'install']));
$check('switchOff: records when', T::offAt($off, 'install') === $now + 3600);
$check('switchOff: other params untouched', T::switchOff($on + ['x' => 'y'], ['install'], $now)['x'] === 'y');

// --- onSave ----------------------------------------------------------------
$r = T::onSave(['allow_install' => '1'], ['allow_install' => '0'], $now, 7);
$check('save: switching on starts the clock', T::onAt($r['params'], 'install') === $now && T::onBy($r['params'], 'install') === 7);
$check('save: reported as switched on', $r['turned_on'] === ['install'] && $r['kept_off'] === []);

$r = T::onSave(['allow_install' => '1', T::ON_AT_PREFIX . 'install' => $now + 86400 * 365, T::ON_BY_PREFIX . 'install' => 99], ['allow_install' => '0'], $now, 7);
$check('save: posted start time thrown away', T::onAt($r['params'], 'install') === $now && T::onBy($r['params'], 'install') === 7);

$r = T::onSave(['allow_install' => '1', T::ON_AT_PREFIX . 'install' => $now + 86400 * 365], $on, $now + 1800, 8);
$check('save: still on keeps the stored clock (no restart)', T::onAt($r['params'], 'install') === $now && T::onBy($r['params'], 'install') === 42);
$check('save: still on is not reported as switched on', $r['turned_on'] === []);

$r = T::onSave(['allow_install' => '1'], ['allow_install' => '1'], $now, 8);
$check('save: on with no stored time starts now, nobody named', T::onAt($r['params'], 'install') === $now && T::onBy($r['params'], 'install') === 0 && $r['turned_on'] === []);

$r = T::onSave(['allow_install' => '0', T::OFF_AT_PREFIX . 'install' => 5], $on, $now, 8);
$check('save: switching off drops the clock', !isset($r['params'][T::ON_AT_PREFIX . 'install']));
$check('save: posted off-time thrown away', !isset($r['params'][T::OFF_AT_PREFIX . 'install']));

$stOff = ['allow_install' => 0, T::OFF_AT_PREFIX . 'install' => $now];
$r     = T::onSave(['allow_install' => '1', T::LOADED_KEY => $now - 120], $stOff, $now + 30, 8);
$check('save: page opened before the auto-off leaves it off', (int) $r['params']['allow_install'] === 0 && $r['kept_off'] === ['install'] && $r['turned_on'] === []);
$check('save: kept-off keeps the off-time', T::offAt($r['params'], 'install') === $now);
$r = T::onSave(['allow_install' => '1', T::LOADED_KEY => $now + 10], $stOff, $now + 30, 8);
$check('save: page opened after the auto-off switches it on', (int) $r['params']['allow_install'] === 1 && $r['turned_on'] === ['install']);
$check('save: switching on again clears the off-time', !isset($r['params'][T::OFF_AT_PREFIX . 'install']));
$r = T::onSave(['allow_install' => '1'], $stOff, $now + 30, 8);
$check('save: no page time (API save) switches it on', $r['turned_on'] === ['install']);
$r = T::onSave(['allow_install' => '0'], $stOff, $now + 30, 8);
$check('save: still off keeps the last off-time for the refusal text', T::offAt($r['params'], 'install') === $now);
$check('save: page time is never stored', !array_key_exists(T::LOADED_KEY, T::onSave([T::LOADED_KEY => 5], [], $now, 1)['params']));
$check('save: other settings pass through', T::onSave(['tool_list_chatgpt' => 'lean'], [], $now, 1)['params']['tool_list_chatgpt'] === 'lean');

$r = T::onSave(['allow_install' => '1', 'allow_mass_mail' => '1', 'allow_uninstall' => '1'], $on + ['allow_mass_mail' => 0], $now + 60, 3);
$check('save: several switches at once', $r['turned_on'] === ['uninstall', 'mass_mail'] && T::onAt($r['params'], 'install') === $now);

// Same second: the page was opened by the request that switched it off, so it showed it off.
$r = T::onSave(['allow_install' => '1', T::LOADED_KEY => $now], $stOff, $now + 30, 8);
$check('save: page opened in the same second as the auto-off switches it on', $r['turned_on'] === ['install']);

// The page time tells "off already" from "off just after" within one second.
$check('page time: nothing went off this second', T::pageTime($on, $now + 60) === $now + 59 && T::pageTime($stOff, $now + 60) === $now + 59);
$check('page time: a switch went off this very second', T::pageTime($stOff, $now) === $now);
$r = T::onSave(['allow_install' => '1', T::LOADED_KEY => T::pageTime($on, $now)], $stOff, $now + 30, 8);
$check('save: opened just before the switch went off, same second: stays off', $r['kept_off'] === ['install'] && $r['turned_on'] === []);
$r = T::onSave(['allow_install' => '1', T::LOADED_KEY => T::pageTime($stOff, $now)], $stOff, $now + 30, 8);
$check('save: opened just after the switch went off, same second: can be switched on', $r['turned_on'] === ['install']);
$r = T::onSave(['allow_install' => '1', T::LOADED_KEY => T::pageTime($stOff, $now + 1)], $stOff, $now + 30, 8);
$check('save: opened a second after the switch went off: can be switched on', $r['turned_on'] === ['install']);

// The form was filled before the switch went off, or again after a failed save: it shows it on.
$r = T::onSave(['allow_install' => '1', T::LOADED_KEY => T::pageTime($stOff, $now, ['install'])], $stOff, $now + 30, 8);
$check('save: the page showed it on although it had just gone off: stays off', $r['kept_off'] === ['install']);
$r = T::onSave(['allow_install' => '1', T::LOADED_KEY => T::pageTime($stOff, $now + 500, ['install'])], $stOff, $now + 600, 8);
$check('save: an old "on" filled in again after a failed save: stays off', $r['kept_off'] === ['install']);
$check('page time: a switch shown on that is on changes nothing', T::pageTime($on, $now + 60, ['install']) === $now + 59);
$check('page time: a switch shown on that never went off by itself changes nothing', T::pageTime(['allow_uninstall' => 0], $now, ['uninstall']) === $now - 1);

// --- settings changes (log + email) ------------------------------------------
$check('changes: none', T::settingsChanges([T::MINUTES_KEY => 60], []) === []);
$check('changes: minutes', T::settingsChanges([T::MINUTES_KEY => 0], [T::MINUTES_KEY => 60]) === [T::MINUTES_KEY => [60, 0]]);
$check('changes: keep list', T::settingsChanges([T::KEEP_KEY => ['mass_mail', 'install']], []) === [T::KEEP_KEY => [[], ['install', 'mass_mail']]]);
$check('changes: keep list ignores unknown values', T::keptList([T::KEEP_KEY => ['bogus', 'install']]) === ['install']);
$check('changes: email off', T::settingsChanges([T::NOTIFY_KEY => '0'], []) === [T::NOTIFY_KEY => [1, 0]]);

// --- web services API saves keep the switches and timer settings ---------------
$stored = ['allow_install' => 0, T::MINUTES_KEY => 60, 'tool_list_chatgpt' => 'auto'];
$l      = T::lockFromApi(['allow_install' => 1, T::MINUTES_KEY => 0, T::KEEP_KEY => ['install'], 'allow_uninstall' => 1, 'tool_list_chatgpt' => 'lean'], $stored);
$check('api: switch stays as stored', (int) $l['params']['allow_install'] === 0);
$check('api: a switch not stored is not added', !isset($l['params']['allow_uninstall']));
$check('api: limit stays as stored', (int) $l['params'][T::MINUTES_KEY] === 60);
$check('api: keep list not added', !isset($l['params'][T::KEEP_KEY]));
$check('api: other settings still change', $l['params']['tool_list_chatgpt'] === 'lean');
$check('api: attempts reported', in_array('allow_install', $l['attempted'], true) && in_array(T::MINUTES_KEY, $l['attempted'], true));
$same = T::lockFromApi($on + [T::MINUTES_KEY => 60], $on + [T::MINUTES_KEY => 60]);
$check('api: same values (set_mcp_for_j_options) report nothing', $same['attempted'] === []);

$fresh = T::lockFromApi([T::MINUTES_KEY => '60', T::NOTIFY_KEY => '1', T::KEEP_KEY => [], 'allow_install' => '0'], []);
$check('api: form defaults for keys not stored yet are not reported', $fresh['attempted'] === [], implode(',', $fresh['attempted']));

// --- not a Super User: timer settings keep their stored values ---------------
$t = T::lockTimerSettings([T::MINUTES_KEY => 0, T::NOTIFY_KEY => '0', T::KEEP_KEY => ['install'], 'allow_install' => '1'], [T::MINUTES_KEY => 60]);
$check('non-super: limit kept', (int) $t['params'][T::MINUTES_KEY] === 60);
$check('non-super: email switch not added (stays default yes)', !isset($t['params'][T::NOTIFY_KEY]) && T::notifies($t['params']));
$check('non-super: keep list not added', !isset($t['params'][T::KEEP_KEY]));
$check('non-super: switches still work', (int) $t['params']['allow_install'] === 1);
$check('non-super: attempts reported', count($t['attempted']) === 3, implode(',', $t['attempted']));

// --- fail closed ------------------------------------------------------------
$fc = T::failClosed(['allow_install' => 1, 'allow_uninstall' => 1, T::ON_AT_PREFIX . 'install' => $now + 99999, T::LOADED_KEY => 1, 'x' => 'y'], $on);
$check('fail closed: switch on in both stays on', (int) $fc['allow_install'] === 1);
$check('fail closed: stored clock kept, posted one ignored', T::onAt($fc, 'install') === $now && T::onBy($fc, 'install') === 42);
$check('fail closed: switch the database has off stays off', (int) $fc['allow_uninstall'] === 0);
$check('fail closed: page time not stored', !isset($fc[T::LOADED_KEY]));
$check('fail closed: other settings pass', $fc['x'] === 'y');
$fc = T::failClosed(['allow_install' => 1, 'allow_mass_mail' => '1'], null);
$check('fail closed: nothing stored = every switch off', (int) $fc['allow_install'] === 0 && (int) $fc['allow_mass_mail'] === 0);

// Managed keys don't clash with ProParamsGuard's, and every switch is covered.
foreach (['restricted_on_at_install', 'restricted_on_by_install', 'restricted_auto_off_at_install', 'restricted_form_loaded'] as $key) {
	$check("managed: $key", T::isManagedKey($key) && !ProParamsGuard::isManagedKey($key));
}

foreach ([T::MINUTES_KEY, T::KEEP_KEY, T::NOTIFY_KEY, 'allow_install'] as $key) {
	$check("not managed: $key", !T::isManagedKey($key));
}

$check('privileges = RestrictedTools::PRIVILEGES', T::privileges() === array_keys(RestrictedTools::PRIVILEGES));

// --- 2. config.xml ----------------------------------------------------------
$xml    = simplexml_load_file($admin . '/config.xml');
$fields = [];

foreach ($xml->xpath('//fieldset[@name="restricted"]//field') as $field) {
	$fields[(string) $field['name']] = $field;
}

$check('config: limit field exists, default 60', isset($fields[T::MINUTES_KEY]) && (string) $fields[T::MINUTES_KEY]['default'] === '60');
$check('config: limit filtered as integer', isset($fields[T::MINUTES_KEY]) && (string) $fields[T::MINUTES_KEY]['filter'] === 'integer');
$check('config: limit required (an empty box would mean never)', isset($fields[T::MINUTES_KEY]) && (string) $fields[T::MINUTES_KEY]['required'] === 'true');
$check('config: notify field defaults to yes', isset($fields[T::NOTIFY_KEY]) && (string) $fields[T::NOTIFY_KEY]['default'] === '1');
$check('config: status field posts the page time', isset($fields[T::LOADED_KEY]) && (string) $fields[T::LOADED_KEY]['type'] === 'RestrictedStatus');

$keepValues = [];

foreach ($xml->xpath('//field[@name="' . T::KEEP_KEY . '"]/option') as $option) {
	$keepValues[] = (string) $option['value'];
}

sort($keepValues);
$privs = T::privileges();
sort($privs);
$check('config: "stay on" lists every switch', $keepValues === $privs);

foreach ($privs as $privilege) {
	$check("config: allow_$privilege defaults to off", isset($fields['allow_' . $privilege]) && (string) $fields['allow_' . $privilege]['default'] === '0');
}

foreach ($xml->xpath('//field') as $field) {
	$name = (string) $field['name'];

	if ($name !== T::LOADED_KEY && T::isManagedKey($name)) {
		$check("config: no form field for timer key $name", false);
	}
}

// --- 3. OwnOptions ----------------------------------------------------------
foreach (array_keys(OwnOptions::ALLOWED) as $name) {
	$check("own options: $name is not a restricted setting", !str_starts_with($name, 'restricted_') && !str_starts_with($name, 'allow_'));
}

// --- 4. language strings ------------------------------------------------------
$ini  = parse_ini_file($admin . '/language/en-GB/com_csmcpforj.ini', false, INI_SCANNER_RAW) ?: [];
$code = '';

foreach ([
	$admin . '/src/Helper/RestrictedStatus.php',
	$root . '/packages/plg_system_csmcpforj/src/Helper/RestrictedSwitchWatch.php',
	$admin . '/config.xml',
] as $file) {
	$code .= file_get_contents($file);
}

preg_match_all('/COM_CSMCPFORJ_(?:CONFIG_)?RESTRICTED_[A-Z_]+/', $code, $m);

foreach (array_unique($m[0]) as $key) {
	$check("language: $key in en-GB", isset($ini[$key]));
}

foreach ($privs as $privilege) {
	$key = 'COM_CSMCPFORJ_CONFIG_ALLOW_' . strtoupper($privilege) . '_LABEL';
	$check("language: $key in en-GB", isset($ini[$key]));
}

echo "restricted-timer-test: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
