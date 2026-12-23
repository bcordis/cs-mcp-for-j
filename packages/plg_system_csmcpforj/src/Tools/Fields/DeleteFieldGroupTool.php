<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Fields;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\User\User;

final class DeleteFieldGroupTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'delete_field_group'; }

	public function getDescription(): string
	{
		return 'Delete a custom-field group. Required: id, confirm (must be true). Any fields '
			. 'currently assigned to the group will have their group_id reset to 0 (unassigned — '
			. 'they\'ll appear under the generic "Fields" tab in the article editor). The fields '
			. 'themselves are NOT deleted. Use delete_custom_field for that.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['id', 'confirm'],
			'properties' => [
				'id'      => ['type' => 'integer'],
				'confirm' => ['type' => 'boolean', 'description' => 'Must be true. Refuses otherwise.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$id = $this->requirePositiveInt($arguments, 'id');
		if (!($arguments['confirm'] ?? false)) {
			return ToolResult::error('Refusing to delete field group ' . $id . ' without confirm=true. Pass confirm:true to proceed.');
		}

		$model = $this->getModel('com_fields', 'Group');
		$existing = $model->getItem($id);
		$this->requireCoreItem($actor, $existing && !empty($existing->id) ? strtolower(explode('.', (string) $existing->context, 2)[0]) : '', 'field group ' . $id, 'delete');

		// #45: Delete on the group's asset (GroupModel::canDelete()), and Edit
		// State too when it has to be trashed first.
		$asset = strtolower(explode('.', (string) $existing->context, 2)[0]) . '.fieldgroup.' . $id;
		$this->requireCoreAction($actor, 'core.delete', $asset, 'delete this field group');
		if ((int) $existing->state !== -2) {
			$this->requireCoreAction($actor, 'core.edit.state', $asset, 'trash this field group (Joomla deletes only trashed groups)');
		}

		// com_fields' GroupModel inherits AdminModel::canDelete() which refuses
		// unless state=-2 (trashed). Joomla's UI does this as two phases (trash,
		// then Empty Trash); we wrap both phases here so the tool's "delete" verb
		// matches user expectation (one call = gone).
		if ((int) $existing->state !== -2) {
			$trashIds = [$id];
			if (!$model->publish($trashIds, -2)) {
				return ToolResult::error('com_fields refused to trash the field group before hard-delete: ' . ($model->getError() ?: 'unknown error from publish'));
			}
			$this->requireAllTrashed('#__fields_groups', 'state', [$id], 'com_fields');
		}

		$warning = $this->coreDeleteForGood($actor, $model, '#__fields_groups', 'state', [$id], 'com_fields');

		return ToolResult::json(['ok' => true, 'id' => $id, 'deleted' => true] + $warning);
	}
}
