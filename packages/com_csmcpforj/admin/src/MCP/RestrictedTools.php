<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\User\User;

/**
 * The restricted tier (#10, since 2.17.0): tools that can do lasting damage
 * (uninstalling extensions first) work only after a person switches them on
 * in the Joomla admin. An argument such as confirm: true is something the AI
 * app sets itself; this is not.
 *
 * Two independent conditions, both checked by the server before the tool
 * runs (Server::callTool()), so a new restricted tool can't forget them:
 *   1. the capability's switch in Options → Restricted tools is on
 *      (allow_<privilege>, default off), and
 *   2. the user may use restricted tools: csmcpforj.privileged on the
 *      component. Super Users always pass Joomla permission checks, so for
 *      them the switch is what counts.
 *
 * MCP for J can't change its own Options apart from the allowlist in
 * OwnOptions (set_mcp_for_j_options; no allow_* switch is in it, see
 * tests/own-options-test.php), set_component_params refuses com_csmcpforj,
 * and the permission tools refuse csmcpforj.privileged, so the AI app cannot
 * open the gate for itself.
 *
 * A tool opts in with a public requiresPrivilege(): ?string, checked with
 * method_exists() so add-ons built for older versions keep working.
 */
final class RestrictedTools
{
	public const ACTION = 'csmcpforj.privileged';

	/** Capabilities with a switch in Options → Restricted tools. */
	public const PRIVILEGES = [
		'install'       => 'Install extensions',
		'uninstall'     => 'Uninstall extensions',
		'update_sites'  => 'Change update sites',
		'global_config' => 'Change Global Configuration',
		'mass_mail'     => 'Send mass mail',
	];

	public const SELF_GRANT_REFUSAL = 'Refused: the restricted-tools permission (csmcpforj.privileged) is granted by a '
		. 'person in the Joomla admin, never over MCP. This cannot be enabled by the AI.';

	public static function privilegeOf(ToolInterface $tool): ?string
	{
		if (!method_exists($tool, 'requiresPrivilege')) {
			return null;
		}

		$privilege = $tool->requiresPrivilege();

		return is_string($privilege) && $privilege !== '' ? $privilege : null;
	}

	public static function switchedOn(string $privilege): bool
	{
		return (bool) (int) ComponentHelper::getParams('com_csmcpforj')->get('allow_' . $privilege, 0);
	}

	public static function allows(ToolInterface $tool, User $actor): bool
	{
		$privilege = self::privilegeOf($tool);

		return $privilege === null || (self::switchedOn($privilege) && $actor->authorise(self::ACTION, 'com_csmcpforj'));
	}

	/** What to tell the AI app, so it reports back instead of looking for a way round. */
	public static function refusal(ToolInterface $tool, User $actor): string
	{
		$privilege = (string) self::privilegeOf($tool);
		$label     = self::PRIVILEGES[$privilege] ?? $privilege;

		if (!self::switchedOn($privilege)) {
			return 'Refused: ' . $tool->getName() . ' is a restricted tool and "' . $label . '" is switched off on this site. '
				. 'A Super User must switch it on in Components → MCP for J → Options → Restricted tools (and switch it off '
				. 'again afterwards). This cannot be enabled by the AI: tell the user.';
		}

		return 'Refused: ' . $tool->getName() . ' is a restricted tool and your account lacks the "Use restricted tools" '
			. 'permission (Components → MCP for J → Options → Permissions). This cannot be granted by the AI: tell the user.';
	}

	/** The tools/list description, so the app can explain why the tool won't run. */
	public static function describe(ToolInterface $tool, string $description): string
	{
		$privilege = self::privilegeOf($tool);

		if ($privilege === null || self::switchedOn($privilege)) {
			return $description;
		}

		return '[RESTRICTED, switched off on this site: a Super User must switch on "' . (self::PRIVILEGES[$privilege] ?? $privilege)
			. '" in MCP for J → Options → Restricted tools] ' . $description;
	}
}
