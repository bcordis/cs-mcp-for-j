<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\User\User;

final class PermissionHelper
{
	public const COMPONENT     = 'com_csmcpforj';
	public const ACTION_USE    = 'csmcpforj.use';
	public const ACTION_WRITE  = 'csmcpforj.write';

	/** Option: only Use / Write through MCP endpoint count (default No). */
	public const OPTION_OWN_ONLY = 'mcp_own_permissions_only';

	/**
	 * Access Administration Interface (core.manage) and Configure ACL &
	 * Options (core.admin) on MCP for J also pass the MCP gates, unless the
	 * site owner sets "Only MCP for J's own permissions count" to Yes. Then
	 * only Use / Write through MCP endpoint count, and a Denied always holds.
	 * Super Users pass either way (Joomla's authorise() allows them all).
	 *
	 * @return list<string>
	 */
	public static function gateActions(string $own): array
	{
		return self::ownPermissionsOnly() ? [$own] : [$own, 'core.manage', 'core.admin'];
	}

	public static function ownPermissionsOnly(): bool
	{
		return (string) ComponentHelper::getParams(self::COMPONENT)->get(self::OPTION_OWN_ONLY, '0') === '1';
	}

	/** Read-only / list operations. */
	public static function requireUse(User $user): void
	{
		self::requireAny($user, self::gateActions(self::ACTION_USE));
	}

	/** Mutating operations. */
	public static function requireWrite(User $user): void
	{
		self::requireAny($user, self::gateActions(self::ACTION_WRITE));
	}

	/** The read gate as a yes/no, for the OAuth sign-in page. */
	public static function mayUse(User $user): bool
	{
		if ($user->guest) {
			return false;
		}

		foreach (self::gateActions(self::ACTION_USE) as $action) {
			if ($user->authorise($action, self::COMPONENT)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Joomla 5.4.11 and 6.2.1 added Access Web Services (core.api): the API
	 * dispatcher refuses any non-public route unless the user has it on the
	 * component, with a 403 before MCP for J runs (#63).
	 */
	public static function joomlaChecksApiAccess(): bool
	{
		return version_compare(JVERSION, '6.2.1', '>=')
			|| (version_compare(JVERSION, '5.4.11', '>=') && version_compare(JVERSION, '6.0', '<'));
	}

	/** Access Web Services on MCP for J, where this Joomla version asks for it. */
	public static function hasApiAccess(User $user): bool
	{
		return !self::joomlaChecksApiAccess() || $user->authorise('core.api', self::COMPONENT);
	}

	private static function requireAny(User $user, array $actions): void
	{
		if ($user->guest) {
			throw new McpException(-32001, Text::_('COM_CSMCPFORJ_ERROR_AUTH_REQUIRED'));
		}

		foreach ($actions as $action) {
			if ($user->authorise($action, self::COMPONENT)) {
				return;
			}
		}

		throw new McpException(-32002, Text::_('COM_CSMCPFORJ_ERROR_FORBIDDEN'));
	}
}
