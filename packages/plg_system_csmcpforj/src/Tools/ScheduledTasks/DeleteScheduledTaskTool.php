<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

final class DeleteScheduledTaskTool extends AbstractTool
{
	use ScheduledTasksTrait;

	public function getName(): string { return 'delete_scheduled_task'; }

	public function getDescription(): string
	{
		return 'Trash scheduled tasks (default), or delete them for good with permanent: true. Pass id or ids. Needs '
			. 'Edit State on each task to trash, and Delete to delete.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'id'        => ['type' => 'integer'],
				'ids'       => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 200],
				'permanent' => ['type' => 'boolean'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		$ids = array_values(array_unique(array_filter(array_map('intval', array_merge(
			isset($arguments['id']) ? [$arguments['id']] : [],
			(array) ($arguments['ids'] ?? [])
		)), static fn (int $id): bool => $id > 0)));

		$found = array_values(array_filter($ids, fn (int $id): bool => $this->stRow($id) !== null));

		if ($found === []) {
			return ToolResult::error('Nothing was deleted. No scheduled task with id ' . implode(', ', $ids ?: ['(none given)']) . '.');
		}

		$permanent = !empty($arguments['permanent']);

		$toTrash   = [];

		foreach ($found as $id) {
			// Joomla asks only for Delete on what is already in the trash.
			if (!$permanent || (int) ((array) $this->stRow($id))['state'] !== -2) {
				$this->requireCoreAction($actor, 'core.edit.state', 'com_scheduler.task.' . $id, 'trash scheduled task ' . $id);
				$toTrash[] = $id;
			}

			if ($permanent) {
				$this->requireCoreAction($actor, 'core.delete', 'com_scheduler.task.' . $id, 'delete scheduled task ' . $id);
			}
		}

		$model = $this->getModel('com_scheduler', 'Task');
		$pks   = $toTrash;

		if ($pks !== [] && !$model->publish($pks, -2)) {
			return ToolResult::error('Nothing was deleted. com_scheduler refused to trash them: ' . strip_tags((string) $model->getError()));
		}

		if (!$permanent) {
			return ToolResult::json(self::coreTrashResult($found, $pks));
		}

		$this->requireAllTrashed('#__scheduler_tasks', 'state', $found, 'com_scheduler');

		$warning = $this->coreDeleteForGood($actor, $model, '#__scheduler_tasks', 'state', $found, 'com_scheduler');

		return ToolResult::json(['ok' => true, 'deleted' => $found] + $warning);
	}
}
