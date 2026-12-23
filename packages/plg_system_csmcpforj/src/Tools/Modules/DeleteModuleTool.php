<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Modules;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\User\User;

final class DeleteModuleTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'delete_module'; }

	public function getDescription(): string { return 'Trash or permanently delete module(s). Default: trash.'; }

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

		// #45: Edit State to trash, Delete to delete, on each module's own
		// asset (ModuleModel::canEditState() / delete()), and Modules' Access
		// Administration Interface, checked for every module before anything
		// changes.
		$action = !empty($arguments['permanent']) ? 'core.delete' : 'core.edit.state';
		foreach ($ids as $moduleId) {
			$this->requireCoreAction($actor, $action, 'com_modules.module.' . $moduleId, ($action === 'core.delete' ? 'delete module ' : 'trash module ') . $moduleId);
		}

		$db      = $this->db;
		$found   = array_map('intval', $db->setQuery($db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName('#__modules'))
			->whereIn($db->quoteName('id'), $ids))->loadColumn() ?: []);
		$missing = array_values(array_diff($ids, $found));
		if ($missing !== []) {
			return ToolResult::error('Nothing was changed. No module with id ' . implode(', ', $missing) . '.');
		}

		$model = $this->getModel('com_modules', 'Module');

		if (!empty($arguments['permanent'])) {
			/*
			 * ModuleModel::delete() refuses anything not already trashed:
			 *
			 *     if (!$user->authorise('core.delete', ...) || $table->published != -2) {
			 *         ...enqueueMessage(JERROR_CORE_DELETE_NOT_PERMITTED, 'error');
			 *         return;
			 *     }
			 *
			 * Note it `return;`s — null, with NOTHING in $model->getError() — and
			 * pushes the reason onto the APPLICATION MESSAGE QUEUE instead. So the
			 * old `'Permanent delete rejected: ' . $model->getError()` produced a
			 * bare prefix and no reason, which told the caller nothing at all.
			 *
			 * Check the precondition up front so the error can name it. We
			 * deliberately do NOT auto-trash first: the same condition also covers
			 * the permission check, so a silent trash-then-delete would leave the
			 * module trashed whenever the real problem was authorisation — a
			 * partial state change caused by a call that reported failure.
			 */
			$notTrashed = $this->modulesNotTrashed($ids);

			if ($notTrashed !== []) {
				return ToolResult::error(
					'Permanent delete refused: module(s) ' . implode(', ', $notTrashed) . ' are not in the '
					. 'trash, and Joomla only permanently deletes trashed modules. Call this tool without '
					. '"permanent" first to trash them, then call it again with "permanent": true. '
					. '(Doing both steps automatically is deliberately avoided: the same core check also '
					. 'covers delete permission, so an automatic trash would leave the module trashed on a '
					. 'call that failed for an entirely different reason.)'
				);
			}

			$warning = $this->coreDeleteForGood($actor, $model, '#__modules', 'published', $ids, 'com_modules');

			return ToolResult::json(['ok' => true, 'deleted' => $ids, 'permanent' => true] + $warning);
		}

		$idsCopy = $ids;
		if (!$model->publish($idsCopy, -2)) {
			return ToolResult::error('Trash rejected: ' . ($this->coreModelReason($model) ?: 'com_modules gave no reason.'));
		}
		return ToolResult::json(self::coreTrashResult($ids, $idsCopy));
	}

	/**
	 * Which of these module ids are NOT in the trash (published != -2).
	 *
	 * @return int[]
	 */
	private function modulesNotTrashed(array $ids): array
	{
		$q = $this->db->getQuery(true)
			->select($this->db->quoteName(['id', 'published']))
			->from($this->db->quoteName('#__modules'))
			->whereIn($this->db->quoteName('id'), $ids);

		$out = [];

		foreach (($this->db->setQuery($q)->loadAssocList() ?: []) as $row) {
			if ((int) $row['published'] !== -2) {
				$out[] = (int) $row['id'];
			}
		}

		return $out;
	}
}
