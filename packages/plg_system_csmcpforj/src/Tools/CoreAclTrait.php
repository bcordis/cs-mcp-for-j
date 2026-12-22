<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Joomla\CMS\User\User;

/**
 * Joomla's own permissions for the core component tools added in 2.17.0
 * (Redirects, Contacts, Banners, …), the same rules as their admin screens,
 * as #45 does for articles. A tool model's save() / publish() don't check
 * these themselves when a tool calls them: the controllers do.
 *
 *   - reading:  core.manage on the component (the admin screen's own gate)
 *   - creating: core.create, editing: core.edit, state: core.edit.state,
 *               deleting: core.delete, Options: core.admin
 *   - every action also needs the screen gate (core.manage on the
 *     component), as Joomla's dispatcher asks for it first
 *
 * An item with its own asset (a contact, a newsfeed, …) is checked on that
 * asset, which inherits from its category and the component.
 *
 * Kept in a trait in the plugin, not on AbstractTool, because add-ons extend
 * AbstractTool and a new protected method there can clash with one of theirs.
 */
trait CoreAclTrait
{
	private static array $coreActionNames = [
		'core.manage'     => 'Access Administration Interface',
		'core.create'     => 'Create',
		'core.edit'       => 'Edit',
		'core.edit.own'   => 'Edit Own',
		'core.edit.state' => 'Edit State',
		'core.delete'     => 'Delete',
		'core.admin'      => 'Configure ACL & Options',
	];

	/**
	 * The permission each component's admin screen asks for before any
	 * action. Joomla's ComponentDispatcher asks for Access Administration
	 * Interface (core.manage); Privacy's own dispatcher asks for Configure
	 * ACL & Options instead.
	 */
	private static array $coreScreenActions = [
		'com_privacy' => 'core.admin',
	];

	/**
	 * @param string $what What the call would have done, for the message ("add redirects").
	 */
	private function requireCoreAction(User $actor, string $action, string $asset, string $what): void
	{
		// Joomla's admin dispatcher refuses anyone without the component's
		// screen permission before any task runs, so Create / Edit / Delete
		// alone are not enough. They matter: Joomla's default root rules give
		// Create, Edit, Edit State and Delete to Authors, Editors, Publishers
		// and Managers site-wide, and every component inherits them. Same rule
		// as UsersAclTrait::requireUsersRight().
		$component = $this->coreAclComponent($asset);

		if ($component !== '') {
			$screen = self::$coreScreenActions[$component] ?? 'core.manage';

			if ($action !== $screen && !$actor->authorise($screen, $component)) {
				throw new McpException(-32002, 'Permission denied: you may not ' . $what . '. That needs Joomla\'s '
					. (self::$coreActionNames[$screen] ?? $screen) . ' permission on ' . $component
					. ' as well as ' . (self::$coreActionNames[$action] ?? $action) . ', the same as in the Joomla admin.');
			}
		}

		if ($actor->authorise($action, $asset)) {
			return;
		}

		throw new McpException(-32002, 'Permission denied: you may not ' . $what . '. That needs Joomla\'s '
			. (self::$coreActionNames[$action] ?? $action) . ' permission on ' . $asset . ', the same as in the Joomla admin.');
	}

	/**
	 * The component an asset belongs to: "com_scheduler" for
	 * "com_scheduler.task.5". Empty for assets outside a component (root.1).
	 */
	private function coreAclComponent(string $asset): string
	{
		$component = strtolower(explode('.', $asset, 2)[0]);

		return preg_match('/^com_[a-z0-9_]+$/', $component) === 1 ? $component : '';
	}
}
