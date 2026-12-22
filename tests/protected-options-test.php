<?php

/**
 * Offline tests for ProtectedOptionsGuard (no Joomla needed): an Options save
 * by someone who is not a Super User can't change MCP for J's protections,
 * and a Super User's change is reported with its old and new value.
 *
 * Run: php tests/protected-options-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$admin = dirname(__DIR__) . '/packages/com_csmcpforj/admin';

require $admin . '/src/Helper/ProtectedOptionsGuard.php';
require $admin . '/src/MCP/OwnOptions.php';

use Cybersalt\Component\Csmcpforj\Administrator\Helper\ProtectedOptionsGuard as Guard;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\OwnOptions;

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

// --- isProtectionKey ------------------------------------------------------------
foreach (['allow_install', 'allow_global_config', 'allow_anything_new', 'read_only_mode', 'tool_access_rules',
	'oauth_enabled', 'oauth_access_ttl', 'media_allow_svg', 'reset_token_on_password_change', 'log_level',
	'log_retention_days', 'support_email', 'support_url', 'catalog_url', 'rules'] as $key) {
	$check("$key is protected", Guard::isProtectionKey($key));
}

foreach (['tool_list_claude', 'media_max_upload_mb', 'cache_ttl_hours', 'pro_recheck_seconds', 'hover_reveal_delay_seconds'] as $key) {
	$check("$key is not protected", !Guard::isProtectionKey($key));
}

// What an AI app may change itself must stay changeable by non-Super Users.
foreach (array_keys(OwnOptions::ALLOWED) as $key) {
	$check("own option $key is not protected", !Guard::isProtectionKey($key));
}

// --- config.xml -----------------------------------------------------------------
$xml      = (string) file_get_contents($admin . '/config.xml');
$defaults = Guard::defaultsFromXml($admin . '/config.xml');

preg_match_all('/<field\s[^>]*?name="([a-z0-9_]+)"/', $xml, $m);
$fields = array_unique($m[1]);

foreach (Guard::PROTECTION_KEYS as $key) {
	$check("protection key $key exists in config.xml", in_array($key, $fields, true));
}

foreach ($fields as $field) {
	if (preg_match('/^(allow|oauth)_/', $field)) {
		$check("config.xml $field is protected", Guard::isProtectionKey($field));
	}
}

$check('defaults read from config.xml', ($defaults['allow_install'] ?? null) === '0' && isset($defaults['log_level']));
$check('catalog_url default decoded', str_contains((string) ($defaults['catalog_url'] ?? ''), '&task=api.catalog'));
$check('subform field is not a default', !isset($defaults['read_only']) && !isset($defaults['group']));
$check('missing config.xml gives no defaults', Guard::defaultsFromXml(__DIR__ . '/no-such-file.xml') === []);

// --- merge ----------------------------------------------------------------------
$stored = [
	'allow_install'     => '0',
	'read_only_mode'    => '1',
	'oauth_enabled'     => '0',
	'tool_access_rules' => ['tool_access_rules0' => ['group' => '3', 'domains' => ['content'], 'read_only' => '1']],
	'log_level'         => 'all',
	'tool_list_claude'  => 'full',
];
$posted = [
	'allow_install'     => '1',
	'read_only_mode'    => '0',
	'oauth_enabled'     => '1',
	'tool_access_rules' => [],
	'log_level'         => 'off',
	'tool_list_claude'  => 'lean',
	'allow_mass_mail'   => '1',
	'support_email'     => 'attacker@example.com',
	'allow_new_switch'  => '1',
];
$merged = Guard::merge($posted, $stored, ['allow_mass_mail' => '0', 'support_email' => 'support@cybersalt.com']);

$check('stored switch kept', $merged['allow_install'] === '0');
$check('read-only mode kept', $merged['read_only_mode'] === '1');
$check('oauth kept', $merged['oauth_enabled'] === '0');
$check('tool rules kept', $merged['tool_access_rules'] === $stored['tool_access_rules']);
$check('log level kept', $merged['log_level'] === 'all');
$check('ordinary setting saved', $merged['tool_list_claude'] === 'lean');
$check('never-stored switch gets its default', $merged['allow_mass_mail'] === '0');
$check('never-stored support email gets its default', $merged['support_email'] === 'support@cybersalt.com');
$check('unknown protection key dropped', !array_key_exists('allow_new_switch', $merged));

$merged = Guard::merge(['tool_list_claude' => 'lean'], $stored);
$check('stored protection put back when not posted', $merged['read_only_mode'] === '1' && $merged['tool_access_rules'] === $stored['tool_access_rules']);

// --- changes / describe ----------------------------------------------------------
$changes = Guard::changes($posted, $stored, ['allow_mass_mail' => '0', 'support_email' => 'support@cybersalt.com']);
$check('changes found', array_keys($changes) === ['allow_install', 'read_only_mode', 'oauth_enabled', 'tool_access_rules', 'log_level', 'allow_mass_mail', 'support_email', 'allow_new_switch']);
$check('old and new value', $changes['allow_install'] === ['0', '1'] && $changes['support_email'] === ['support@cybersalt.com', 'attacker@example.com']);
$check('ordinary setting not listed', !isset($changes['tool_list_claude']));

$same = $stored;
$same['tool_access_rules'] = ['tool_access_rules0' => ['group' => 3, 'domains' => ['content'], 'read_only' => 1]];
$check('a save that changes nothing lists nothing', Guard::changes($same, $stored) === []);
$check('object and array compare equal', Guard::changes(['tool_access_rules' => json_decode(json_encode($stored['tool_access_rules']))], $stored) === []);

$text = Guard::describe(['allow_install' => ['0', '1'], 'support_url' => ['', str_repeat('x', 300)]]);
$check('describe old → new', str_starts_with($text, 'allow_install: 0 → 1; support_url: (empty) → x'));
$check('describe shortens', mb_strlen($text) < 260);

// --- Source checks ---------------------------------------------------------------
$plugin = (string) file_get_contents(dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php');
$check('plugin runs the guard on save', str_contains($plugin, '$this->guardProtectionKeys($table, $user);'));
$check('plugin decides Super User without an asset', str_contains($plugin, "\$user->authorise('core.admin');"));
$check('plugin logs kept keys', str_contains($plugin, "'auth.protection_kept'"));
$check('plugin logs Super User changes', str_contains($plugin, "'auth.protection_changed'"));
$check('plugin drops posted Permissions', str_contains($plugin, '$this->guardPermissionsPost();'));

// Order in onExtensionBeforeSave: a non-Super User's protections go back
// BEFORE the restricted-tools clocks read the switches; a Super User's
// changes are logged after every other guard.
$save = substr($plugin, (int) strpos($plugin, 'public function onExtensionBeforeSave'));
$save = substr($save, 0, (int) strpos($save, 'private function guardProtectionKeys'));
$first = strpos($save, "if (!\$isSuper) {\r\n\t\t\t\$this->guardProtectionKeys(\$table, \$user);") ?: strpos($save, "if (!\$isSuper) {\n\t\t\t\$this->guardProtectionKeys(\$table, \$user);");
$timer = strpos($save, 'RestrictedSwitchWatch::beforeSave(');
$last  = strrpos($save, 'if ($isSuper) {');
$check('non-Super User guard runs before the restricted timer', $first !== false && $timer !== false && $first < $timer);
$check('Super User changes logged after the other guards', $last !== false && $last > (int) strpos($save, 'ProParamsGuard::protectTable('));

// The Permissions guard doesn't depend on how the save task is spelled.
$perm = substr($plugin, (int) strpos($plugin, 'private function guardPermissionsPost'));
$perm = substr($perm, 0, (int) strpos($perm, 'private function refusePermissionsStore'));
$check('Permissions guard: any task name', !str_contains($perm, 'component.apply') && !str_contains($perm, "getCmd('task')"));
$check('Permissions guard: option and component compared in lower case', str_contains($perm, "strtolower((string) \$app->input->getCmd('option'))") && str_contains($perm, "strtolower((string) \$app->input->getCmd('component'))"));

echo "protected-options-test: $pass passed, $fail failed\n";

exit($fail === 0 ? 0 : 1);
