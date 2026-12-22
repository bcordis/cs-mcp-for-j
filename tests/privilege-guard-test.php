<?php

/**
 * Changes a Super User's AI connection may not make (Security\PrivilegeGuard):
 *  1. set_component_permission: no site-wide admin right granted on root.1,
 *     nothing granted there to Public / Guest / Registered; removing an
 *     explicit Denied counts as granting; Denied and revoking stay allowed;
 *     other assets are not affected.
 *  2. set_component_params on com_users: new_usertype / guest_usergroup may
 *     not name an admin group; registration may not be switched on while
 *     new users would join one.
 *  3. set_extension_enabled: authentication, multifactorauth and actionlog
 *     plugins, and System - Action Logs, are not switched off; names compared
 *     without case.
 *  4. Static: the tools call the guard, and set_plugin_params lower-cases
 *     folder/element and checks the row it found.
 *
 * Run: php tests/privilege-guard-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$root = dirname(__DIR__);
require $root . '/packages/com_csmcpforj/admin/src/MCP/Security/PrivilegeGuard.php';

use Cybersalt\Component\Csmcpforj\Administrator\MCP\Security\PrivilegeGuard;

$pass = 0;
$fail = 0;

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

// 1. Root permissions.
$p = static fn (string $asset, int $group, string $perm, ?int $value, ?int $before = null): bool
	=> PrivilegeGuard::permissionRefusal($asset, $group, $perm, $value, $before) !== null;

foreach (PrivilegeGuard::ROOT_ADMIN_ACTIONS as $action) {
	check($p('root.1', 6, $action, 1), "grant $action on root.1 to Manager refused");
	check($p('root.1', 8, $action, 1), "grant $action on root.1 to Super Users refused too");
}

check($p('root.1', 10, 'CORE.Admin', 1), 'permission name compared without case');
check($p(' ROOT.1 ', 10, 'core.admin', 1), 'asset name compared without case or spaces');

foreach ([1, 9, 2] as $group) {
	check($p('root.1', $group, 'core.create', 1), "grant core.create on root.1 to group $group refused");
	check($p('root.1', $group, 'core.edit', null, 0), "removing a Denied on root.1 for group $group refused");
	check(!$p('root.1', $group, 'core.create', 0), "Denied on root.1 for group $group allowed");
	check(!$p('root.1', $group, 'core.create', null, 1), "revoking an Allowed on root.1 for group $group allowed");
}

check($p('root.1', 6, 'core.manage', null, 0), 'removing a Denied core.manage on root.1 refused');
check(!$p('root.1', 6, 'core.manage', null, 1), 'revoking core.manage on root.1 allowed');
check(!$p('root.1', 6, 'core.admin', 0), 'Denied core.admin on root.1 for Manager allowed');
check(!$p('root.1', 6, 'core.manage', null, null), 'clearing an empty cell allowed');
check(!$p('root.1', 6, 'core.create', 1), 'core.create on root.1 for Manager allowed');
check(!$p('com_content', 2, 'core.create', 1), 'com_content rights for Registered allowed');
check(!$p('com_content', 6, 'core.admin', 1), 'component core.admin is not a root.1 grant');

// 2. com_users options.
$admin   = static fn (int $g): bool => in_array($g, [6, 7, 8], true);
$u       = static fn (array $stored, array $patch): bool => PrivilegeGuard::userOptionsRefusal($stored, $patch, $admin) !== null;
$stored  = ['allowUserRegistration' => '0', 'new_usertype' => '2', 'guest_usergroup' => '9'];

check($u($stored, ['new_usertype' => '8']), 'new_usertype Super Users refused');
check($u($stored, ['new_usertype' => 6]), 'new_usertype Manager (int) refused');
check($u($stored, ['new_usertype' => ['2', '7']]), 'a list naming an admin group refused');
check($u($stored, ['guest_usergroup' => '7']), 'guest_usergroup Administrator refused');
check(!$u($stored, ['new_usertype' => '3']), 'new_usertype Author allowed');
check(!$u($stored, ['new_usertype' => null]), 'removing new_usertype (default Registered) allowed');
check(!$u($stored, ['allowUserRegistration' => '1']), 'registration on with Registered as new group allowed');
check($u(['new_usertype' => '8'] + $stored, ['allowUserRegistration' => '1']), 'registration on while new users join Super Users refused');
check($u(['new_usertype' => '8'] + $stored, ['allowUserRegistration' => true]), 'registration on (true) refused');
check(!$u(['new_usertype' => '8'] + $stored, ['allowUserRegistration' => '0']), 'registration off allowed');
check(!$u(['new_usertype' => '8'] + $stored, ['allowUserRegistration' => '1', 'new_usertype' => '2']), 'registration on and new group fixed in the same call allowed');
check(!$u(['new_usertype' => '8'] + $stored, ['mail_to_admin' => '1']), 'unrelated options allowed even if stored state is odd');

// 3. Plugins kept on.
$d = static fn (string $type, string $folder, string $element): bool => PrivilegeGuard::disableRefusal($type, $folder, $element) !== null;

check($d('plugin', 'authentication', 'ldap'), 'authentication/ldap kept on');
check($d('plugin', 'Authentication', 'Cookie'), 'names compared without case');
check($d('plugin', 'multifactorauth', 'totp'), 'multifactorauth/totp kept on');
check($d('plugin', 'actionlog', 'joomla'), 'actionlog/joomla kept on');
check($d('plugin', 'system', 'actionlogs'), 'system/actionlogs kept on');
check(!$d('plugin', 'system', 'schemaorg'), 'system/schemaorg may be switched off');
check(!$d('plugin', 'user', 'profile'), 'user/profile may be switched off');
check(!$d('module', '', 'mod_login'), 'modules unaffected');
check(!$d('component', '', 'com_actionlogs'), 'only plugins');

// 4. Static wiring.
$tools = $root . '/packages/plg_system_csmcpforj/src/Tools';
$perm  = (string) file_get_contents($tools . '/Permissions/SetComponentPermissionTool.php');
check(str_contains($perm, 'PrivilegeGuard::permissionRefusal(') && strpos($perm, 'PrivilegeGuard::permissionRefusal(') < strpos($perm, '->update('), 'set_component_permission checks before writing');

$params = (string) file_get_contents($tools . '/Extensions/SetComponentParamsTool.php');
check(str_contains($params, "\$component === 'com_users'") && str_contains($params, 'PrivilegeGuard::userOptionsRefusal(')
	&& strpos($params, 'PrivilegeGuard::userOptionsRefusal(') < strpos($params, '$table->store()'), 'set_component_params checks com_users before the store');
check(str_contains($params, 'Access::checkGroup($groupId, $action)'), 'admin group found with Access::checkGroup on the root asset');

$enabled = (string) file_get_contents($tools . '/Extensions/SetExtensionEnabledTool.php');
check(str_contains($enabled, 'PrivilegeGuard::disableRefusal('), 'set_extension_enabled uses the guard');

$plugin = (string) file_get_contents($tools . '/Extensions/SetPluginParamsTool.php');
check(str_contains($plugin, "PrivilegeGuard::name(\$this->requireString(\$arguments, 'folder'))")
	&& str_contains($plugin, "PrivilegeGuard::name(\$this->requireString(\$arguments, 'element'))"), 'set_plugin_params lower-cases folder and element');
check(str_contains($plugin, "PrivilegeGuard::name((string) \$row['element'])") && str_contains($plugin, "'folder', 'element', 'protected'"), 'set_plugin_params checks the names of the row it found');

check(PrivilegeGuard::name("  System\t") === 'system', 'name() lower-cases and trims');

echo "privilege-guard-test: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
