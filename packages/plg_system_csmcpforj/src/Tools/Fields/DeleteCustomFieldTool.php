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

final class DeleteCustomFieldTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'delete_custom_field'; }

	public function getDescription(): string
	{
		return 'Delete a custom field. Required: id, confirm (must be true). Calls com_fields\' '
			. 'FieldModel::delete() so every value of the field across every article (or other '
			. 'content item in the field\'s context) is also removed from #__fields_values. '
			. 'Destructive and not reversible — if you just want to hide the field, '
			. 'update_custom_field(state=0) is the non-destructive alternative.';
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
			return ToolResult::error('Refusing to delete custom field ' . $id . ' without confirm=true. Pass confirm:true to proceed.');
		}

		$model = $this->getModel('com_fields', 'Field');
		$existing = $model->getItem($id);
		$this->requireCoreItem($actor, $existing && !empty($existing->id) ? strtolower(explode('.', (string) $existing->context, 2)[0]) : '', 'custom field ' . $id, 'delete');

		// #45: Delete on the field's asset (FieldModel::canDelete()), and Edit
		// State too when it has to be trashed first.
		$asset = strtolower(explode('.', (string) $existing->context, 2)[0]) . '.field.' . $id;
		$this->requireCoreAction($actor, 'core.delete', $asset, 'delete this custom field');
		if ((int) $existing->state !== -2) {
			$this->requireCoreAction($actor, 'core.edit.state', $asset, 'trash this custom field (Joomla deletes only trashed fields)');
		}

		// com_fields' FieldModel::canDelete() refuses unless state=-2 (trashed) —
		// verified in administrator/components/com_fields/src/Model/FieldModel.php ~line 831.
		// Joomla's UI is a two-phase delete: trash first ("State → Trashed"), then
		// "Empty Trash" hard-deletes. Replicate that here so the tool's "delete" verb
		// behaves like the user expects (one call = gone) instead of leaving the field
		// in a half-trashed state.
		if ((int) $existing->state !== -2) {
			$trashIds = [$id];
			if (!$model->publish($trashIds, -2)) {
				return ToolResult::error('com_fields refused to trash the field before hard-delete: ' . ($model->getError() ?: 'unknown error from publish'));
			}
			$this->requireAllTrashed('#__fields', 'state', [$id], 'com_fields');
		}

		$warning = $this->coreDeleteForGood($actor, $model, '#__fields', 'state', [$id], 'com_fields');

		return ToolResult::json(['ok' => true, 'id' => $id, 'deleted' => true] + $warning);
	}
}
