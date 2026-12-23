<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP\Security;

\defined('_JEXEC') or die;

/**
 * Changes a Super User's AI connection may not make, because each one hands
 * lasting control of the site to someone else, or hides what was done:
 *
 *  - set_component_permission: granting site-wide admin rights on the root
 *    asset, or granting anything there to Public, Guest or Registered, or
 *    granting anything on MCP for J itself (who may use MCP);
 *  - set_component_params on com_users: making new or guest users members of
 *    a group with admin rights;
 *  - set_extension_enabled: switching off sign-in, two-factor or action log
 *    plugins.
 *
 * Creating a user, or adding one to a group, stays possible for a Super User:
 * that is visible in the Users list, and is what create_user is for.
 *
 * Each is still possible in the Joomla admin, where a person sees it. The
 * rules are pure (Joomla lookups come in as callables) so
 * tests/privilege-guard-test.php can check them offline.
 */
final class PrivilegeGuard
{
	public const ROOT_ASSET = 'root.1';

	/** Site-wide rights never granted on the root asset through MCP. */
	public const ROOT_ADMIN_ACTIONS = ['core.admin', 'core.manage', 'core.login.admin', 'core.login.api', 'core.api'];

	/** Groups nothing is granted to on the root asset through MCP. */
	public const BASE_GROUPS = [1 => 'Public', 9 => 'Guest', 2 => 'Registered'];

	/**
	 * Components whose admin screens install code, edit templates or
	 * plugins, change sign-in or logging, or print admin HTML: Access
	 * Administration Interface or Options on them are not granted through MCP.
	 */
	public const CODE_COMPONENTS = [
		'com_installer', 'com_templates', 'com_plugins', 'com_joomlaupdate', 'com_users', 'com_config',
		'com_languages', 'com_modules', 'com_scheduler', 'com_actionlogs', 'com_csmcpforj',
	];

	/** Admin-type rights on a component asset. */
	public const COMPONENT_ADMIN_ACTIONS = ['core.admin', 'core.manage', 'core.options'];

	/**
	 * A group holding any of these on the root asset is an admin group. Web
	 * Services Login and API access count too: a base group moved under such a
	 * group (or new users put in it) would get the site's API.
	 */
	public const ADMIN_GROUP_ACTIONS = ['core.admin', 'core.manage', 'core.login.admin', 'core.login.api', 'core.api'];

	/** com_users options that name the group new or guest users get. */
	public const USER_GROUP_OPTIONS = ['new_usertype' => 2, 'guest_usergroup' => 1];

	/** What the Users options screen shows for a two-factor option that was never saved (config.xml), key in lower case. */
	private const USERS_MFA_DEFAULTS = ['forcemfausergroups' => '', 'nevermfausergroups' => '', 'mfaonsilent' => '0',
		'silentresponses' => 'cookie, passwordless', 'mfatrycount' => '10', 'mfatrytime' => '1'];

	/** com_users two-factor options (lower-case) that are not changed through MCP. */
	public const USERS_MFA_OPTIONS = ['forcemfausergroups', 'nevermfausergroups', 'mfaonsilent', 'silentresponses', 'mfatrycount', 'mfatrytime'];

	/** Plugin folders whose plugins are never switched off through MCP. */
	public const KEEP_ON_FOLDERS = [
		'authentication'  => 'it is a sign-in plugin',
		'multifactorauth' => 'it is a two-factor authentication method',
		'actionlog'       => 'it records actions in the User Actions Log',
	];

	/** Single plugins never switched off through MCP, folder/element. */
	public const KEEP_ON_PLUGINS = [
		'system/actionlogs' => 'it keeps the User Actions Log',
	];

	private const ADMIN_HINT = ' Tell the user: a Super User can do this in the Joomla admin, where the change is visible.';

	/**
	 * The groups new users and guests join, from com_users' options (as
	 * stored, else Joomla's defaults).
	 *
	 * @param array<string, mixed> $usersOptions
	 * @return list<int>
	 */
	public static function joinGroups(array $usersOptions): array
	{
		$ids = [];

		foreach (self::USER_GROUP_OPTIONS as $key => $default) {
			$ids = array_merge($ids, self::groupIds($usersOptions[$key] ?? $default));
		}

		return array_values(array_unique($ids));
	}

	/** Lower-case and trim a name the way the database compares it. */
	public static function name(string $value): string
	{
		return strtolower(trim($value));
	}

	/**
	 * Why a change to one cell of an asset's rules is refused, or null.
	 *
	 * On the root asset a change grants a right when it sets Allowed, or when
	 * it removes an explicit Denied (which can let an Allowed from the group
	 * or a parent group through). Setting Denied, or removing an Allowed,
	 * never grants anything.
	 *
	 * On any asset, admin-type rights are never granted to Public, Guest,
	 * Registered or the groups new users and guests join; on the components
	 * in CODE_COMPONENTS, Access Administration Interface and Options are
	 * never granted to any group.
	 *
	 * @param int|null  $value       1 Allowed, 0 Denied, null Inherited (cell removed)
	 * @param int|null  $before      the cell as stored now, same meaning
	 * @param list<int> $extraBase   more groups treated like Public/Guest/Registered
	 *                               (com_users new_usertype and guest_usergroup, and
	 *                               the groups above them, whose rights they inherit)
	 */
	public static function permissionRefusal(string $asset, int $groupId, string $permission, ?int $value, ?int $before, array $extraBase = []): ?string
	{
		$grants = $value === 1 || ($value === null && $before === 0);

		// Setting a cell to what it already is changes nothing.
		if (!$grants || $value === $before) {
			return null;
		}

		$asset  = self::name($asset);
		$action = self::name($permission);
		$base   = self::BASE_GROUPS[$groupId] ?? (in_array($groupId, array_map('intval', $extraBase), true) ? 'a group new users or guests get their rights from' : null);

		// Who may use MCP, and write through it, is for a person to decide, not
		// for the app that is connected through it.
		if (explode('.', $asset)[0] === 'com_csmcpforj' || str_starts_with($action, 'csmcpforj.')) {
			return 'Refused: rights on MCP for J (' . $action . ' on ' . $asset . ') decide who may use and write through MCP, '
				. 'so MCP does not grant them to any group.' . self::ADMIN_HINT;
		}

		if ($asset !== self::ROOT_ASSET) {
			$component = explode('.', $asset)[0];

			if ($base !== null && (in_array($action, self::ROOT_ADMIN_ACTIONS, true) || $action === 'core.options')) {
				return 'Refused: ' . $action . ' on ' . $asset . ' for ' . $base . ' (group ' . $groupId . ') would give '
					. 'every visitor or every registered user admin rights there, so MCP does not grant it.' . self::ADMIN_HINT;
			}

			if ($component === $asset && in_array($component, self::CODE_COMPONENTS, true)
				&& in_array($action, self::COMPONENT_ADMIN_ACTIONS, true)) {
				return 'Refused: ' . $action . ' on ' . $component . ' lets a group install code, edit templates or plugins, '
					. 'or change sign-in or logging, so MCP does not grant it to any group.' . self::ADMIN_HINT;
			}

			return null;
		}

		if (in_array($action, self::ROOT_ADMIN_ACTIONS, true)) {
			return 'Refused: ' . $action . ' on root.1 (Global Configuration permissions) gives a group control of the '
				. 'whole site, so MCP does not grant it to any group.' . self::ADMIN_HINT;
		}

		if ($base !== null) {
			return 'Refused: a right granted on root.1 to ' . $base . ' (group ' . $groupId . ') '
				. 'applies to every visitor or every registered user on the site, so MCP does not grant it.' . self::ADMIN_HINT;
		}

		return null;
	}

	/**
	 * Why a com_users options patch is refused, or null. A patch may not make
	 * new users or guests members of an admin group, nor switch on
	 * registration while new users would join one, nor change who must or
	 * need not use two-factor authentication, or how it can be skipped or retried.
	 *
	 * @param array<string, mixed>   $stored         the options as saved now
	 * @param array<string, mixed>   $patch          what the caller sends; null removes a key
	 * @param callable(int): bool    $isAdminGroup   true for a group with ADMIN_GROUP_ACTIONS on the root asset
	 */
	public static function userOptionsRefusal(array $stored, array $patch, callable $isAdminGroup): ?string
	{
		// An option sent with the value it already has changes nothing: AI apps
		// often send back everything they read.
		foreach ($patch as $key => $value) {
			$default = self::USERS_MFA_DEFAULTS[strtolower((string) $key)] ?? null;

			if (self::sameOption($stored[$key] ?? $default, $value) || ($default === '' && $value === [] && empty($stored[$key]))) {
				unset($patch[$key]);
			}
		}

		foreach (array_keys($patch) as $key) {
			if (in_array(strtolower((string) $key), self::USERS_MFA_OPTIONS, true)) {
				return 'Refused: com_users option ' . $key . ' decides who must use two-factor authentication or how it can be '
					. 'skipped, so it is not changed through MCP.' . self::ADMIN_HINT;
			}
		}

		$after = $stored;

		foreach ($patch as $key => $value) {
			if ($value === null) {
				unset($after[$key]);
			} else {
				$after[$key] = $value;
			}
		}

		foreach (self::USER_GROUP_OPTIONS as $key => $default) {
			if (!array_key_exists($key, $patch)) {
				continue;
			}

			foreach (self::groupIds($after[$key] ?? $default) as $groupId) {
				if ($isAdminGroup($groupId)) {
					return 'Refused: ' . $key . ' would put ' . ($key === 'new_usertype' ? 'every new user' : 'every visitor')
						. ' in user group ' . $groupId . ', which has administrator or Web Services Login rights on this site.' . self::ADMIN_HINT;
				}
			}
		}

		if (array_key_exists('allowUserRegistration', $patch) && self::isOn($after['allowUserRegistration'] ?? 0)) {
			foreach (self::groupIds($after['new_usertype'] ?? self::USER_GROUP_OPTIONS['new_usertype']) as $groupId) {
				if ($isAdminGroup($groupId)) {
					return 'Refused: switching on registration while new users join user group ' . $groupId
						. ' would let anyone sign up with administrator or Web Services Login rights. Set new_usertype to an ordinary group first.'
						. self::ADMIN_HINT;
				}
			}
		}

		return null;
	}

	/**
	 * Why moving a user group under $newParentId is refused, or null. A move
	 * under a group with admin rights is refused when the moved subtree holds
	 * Public, Guest, Registered or a group new users or guests join: every
	 * visitor or every new user would inherit those rights.
	 *
	 * @param list<int>           $subtree      the moved group and its descendants
	 * @param list<int>           $extraBase    com_users new_usertype and guest_usergroup
	 * @param callable(int): bool $isAdminGroup
	 */
	public static function groupMoveRefusal(array $subtree, int $newParentId, array $extraBase, callable $isAdminGroup): ?string
	{
		$protected = array_unique(array_merge(array_keys(self::BASE_GROUPS), array_map('intval', $extraBase)));
		$hit       = array_values(array_intersect(array_map('intval', $subtree), $protected));

		if ($hit === [] || !$isAdminGroup($newParentId)) {
			return null;
		}

		return 'Refused: moving this group under group ' . $newParentId . ', which has administrator or Web Services Login rights, would give '
			. 'those rights to group ' . implode(', ', $hit) . ' (every visitor, every registered user or every new user).'
			. self::ADMIN_HINT;
	}

	/** Why switching this extension off is refused, or null. */
	public static function disableRefusal(string $type, string $folder, string $element): ?string
	{
		if (self::name($type) === 'component' && self::name($element) === 'com_actionlogs') {
			return 'Refused: com_actionlogs is not switched off through MCP: it keeps the User Actions Log.' . self::ADMIN_HINT;
		}

		if (self::name($type) !== 'plugin') {
			return null;
		}

		$folder  = self::name($folder);
		$element = self::name($element);
		$why     = self::KEEP_ON_PLUGINS[$folder . '/' . $element] ?? self::KEEP_ON_FOLDERS[$folder] ?? null;

		if ($why === null) {
			return null;
		}

		return 'Refused: plugin ' . $folder . '/' . $element . ' is not switched off through MCP: ' . $why
			. '. Switching it off weakens sign-in or hides what was done.' . self::ADMIN_HINT;
	}

	/**
	 * Why removing this extension through MCP is refused, or null: the same
	 * plugins disableRefusal() keeps on. Worded to follow "must not be removed: ".
	 */
	public static function uninstallRefusal(string $type, string $folder, string $element): ?string
	{
		if (self::name($type) !== 'plugin') {
			return null;
		}

		$folder  = self::name($folder);
		$element = self::name($element);
		$why     = self::KEEP_ON_PLUGINS[$folder . '/' . $element] ?? self::KEEP_ON_FOLDERS[$folder] ?? null;

		return $why === null ? null : $why . '; a Super User can remove it in Extensions → Manage, where the change is visible';
	}

	/**
	 * Why changing this plugin's options is refused, or null: the sign-in,
	 * two-factor and action log plugins (the same lists as disableRefusal)
	 * keep their settings out of MCP's reach.
	 */
	public static function pluginParamsRefusal(string $folder, string $element): ?string
	{
		$folder  = self::name($folder);
		$element = self::name($element);
		$why     = self::KEEP_ON_PLUGINS[$folder . '/' . $element] ?? self::KEEP_ON_FOLDERS[$folder] ?? null;

		if ($why === null) {
			return null;
		}

		return 'Refused: the options of plugin ' . $folder . '/' . $element . ' are not changed through MCP: ' . $why
			. '. Changing them can weaken sign-in or hide what was done.' . self::ADMIN_HINT;
	}

	/** Components whose options are not changed through MCP, with why. */
	public const KEEP_OPTIONS_COMPONENTS = [
		'com_actionlogs' => 'its options decide which actions the User Actions Log records',
	];

	/** The same option value, whether stored as text, number, true/false or a list in another order. */
	private static function sameOption(mixed $a, mixed $b): bool
	{
		$plain = static function (mixed $v) use (&$plain): mixed {
			if (is_array($v)) {
				$v = array_map($plain, $v);

				if (array_is_list($v)) {
					sort($v);
				}

				return $v;
			}

			return is_bool($v) ? ($v ? '1' : '0') : (is_scalar($v) ? (string) $v : $v);
		};

		return $plain($a) === $plain($b);
	}

	/** @return list<int> */
	private static function groupIds(mixed $value): array
	{
		$ids = [];

		$list = is_array($value) ? $value : [$value];

		// Every number in it counts, however deep.
		array_walk_recursive($list, static function (mixed $item) use (&$ids): void {
			if (is_scalar($item) && (int) $item > 0) {
				$ids[] = (int) $item;
			}
		});

		return $ids;
	}

	private static function isOn(mixed $value): bool
	{
		if (is_bool($value)) {
			return $value;
		}

		return is_scalar($value) && !in_array(self::name((string) $value), ['', '0', 'false', 'no', 'off'], true);
	}
}
