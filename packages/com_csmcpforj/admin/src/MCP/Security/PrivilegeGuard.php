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
 *    asset, or granting anything there to Public, Guest or Registered;
 *  - set_component_params on com_users: making new or guest users members of
 *    a group with admin rights;
 *  - set_extension_enabled: switching off sign-in, two-factor or action log
 *    plugins.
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

	/** A group holding any of these on the root asset is an admin group. */
	public const ADMIN_GROUP_ACTIONS = ['core.admin', 'core.manage', 'core.login.admin'];

	/** com_users options that name the group new or guest users get. */
	public const USER_GROUP_OPTIONS = ['new_usertype' => 2, 'guest_usergroup' => 1];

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
	 * @param int|null $value  1 Allowed, 0 Denied, null Inherited (cell removed)
	 * @param int|null $before the cell as stored now, same meaning
	 */
	public static function permissionRefusal(string $asset, int $groupId, string $permission, ?int $value, ?int $before): ?string
	{
		if (self::name($asset) !== self::ROOT_ASSET) {
			return null;
		}

		$grants = $value === 1 || ($value === null && $before === 0);

		if (!$grants) {
			return null;
		}

		$action = self::name($permission);

		if (in_array($action, self::ROOT_ADMIN_ACTIONS, true)) {
			return 'Refused: ' . $action . ' on root.1 (Global Configuration permissions) gives a group control of the '
				. 'whole site, so MCP does not grant it to any group.' . self::ADMIN_HINT;
		}

		if (isset(self::BASE_GROUPS[$groupId])) {
			return 'Refused: a right granted on root.1 to ' . self::BASE_GROUPS[$groupId] . ' (group ' . $groupId . ') '
				. 'applies to every visitor or every registered user on the site, so MCP does not grant it.' . self::ADMIN_HINT;
		}

		return null;
	}

	/**
	 * Why a com_users options patch is refused, or null. A patch may not make
	 * new users or guests members of an admin group, nor switch on
	 * registration while new users would join one.
	 *
	 * @param array<string, mixed>   $stored         the options as saved now
	 * @param array<string, mixed>   $patch          what the caller sends; null removes a key
	 * @param callable(int): bool    $isAdminGroup   true for a group with ADMIN_GROUP_ACTIONS on the root asset
	 */
	public static function userOptionsRefusal(array $stored, array $patch, callable $isAdminGroup): ?string
	{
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
						. ' in user group ' . $groupId . ', which has administrator rights on this site.' . self::ADMIN_HINT;
				}
			}
		}

		if (array_key_exists('allowUserRegistration', $patch) && self::isOn($after['allowUserRegistration'] ?? 0)) {
			foreach (self::groupIds($after['new_usertype'] ?? self::USER_GROUP_OPTIONS['new_usertype']) as $groupId) {
				if ($isAdminGroup($groupId)) {
					return 'Refused: switching on registration while new users join user group ' . $groupId
						. ' would let anyone sign up with administrator rights. Set new_usertype to an ordinary group first.'
						. self::ADMIN_HINT;
				}
			}
		}

		return null;
	}

	/** Why switching this extension off is refused, or null. */
	public static function disableRefusal(string $type, string $folder, string $element): ?string
	{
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

	/** @return list<int> */
	private static function groupIds(mixed $value): array
	{
		$ids = [];

		foreach (is_array($value) ? $value : [$value] as $item) {
			if (is_scalar($item) && (int) $item > 0) {
				$ids[] = (int) $item;
			}
		}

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
