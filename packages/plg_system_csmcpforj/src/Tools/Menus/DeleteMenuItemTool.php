<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Menus;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

final class DeleteMenuItemTool extends AbstractTool
{
	use MenuAclTrait;

	public function getName(): string { return 'delete_menu_item'; }

	public function getDescription(): string { return 'Trash or permanently delete menu item(s). Default: trash.'; }

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'id'        => ['type' => 'integer'],
				'ids'       => ['type' => 'array', 'items' => ['type' => 'integer']],
				'permanent' => ['type' => 'boolean'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$ids = [];
		if (isset($arguments['id'])) { $ids[] = (int) $arguments['id']; }
		if (isset($arguments['ids']) && is_array($arguments['ids'])) {
			foreach ($arguments['ids'] as $i) { $ids[] = (int) $i; }
		}
		$ids = array_values(array_unique(array_filter($ids, fn ($i) => $i > 0)));
		if ($ids === []) {
			return ToolResult::error('Provide id or ids[].');
		}

		// #45: Edit State to trash, Delete to delete, on each item's own menu
		// (ItemModel::canEditState() / canDelete()), checked for every item
		// before anything changes.
		$action = !empty($arguments['permanent']) ? 'core.delete' : 'core.edit.state';
		$menus  = $this->menuTypesOfItems($ids);
		$this->requireMenuItems($actor, $ids, $menus, $action === 'core.delete' ? 'delete' : 'trash');
		foreach (array_unique($menus) as $menutype) {
			$this->requireMenuAction($actor, $action, $menutype, $action === 'core.delete' ? 'delete menu items' : 'trash menu items');
		}

		$model = $this->getModel('com_menus', 'Item');

		if (!empty($arguments['permanent'])) {
			$this->requireInTrash('#__menu', 'published', $ids, 'menu item');
			$warning = $this->coreDeleteForGood($actor, $model, '#__menu', 'published', $ids, 'com_menus');
			return ToolResult::json(['ok' => true, 'deleted' => $ids, 'permanent' => true] + $warning);
		}

		$idsCopy = $ids;
		if (!$model->publish($idsCopy, -2)) {
			return ToolResult::error('Trash rejected: ' . $model->getError());
		}
		return ToolResult::json(self::coreTrashResult($ids, $idsCopy));
	}
}
