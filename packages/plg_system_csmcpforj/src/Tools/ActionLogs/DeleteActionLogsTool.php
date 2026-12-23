<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\ActionLogs;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * The User Actions Log's Delete and Purge, plus "older than N days", which
 * is what the System - User Actions Log plugin does on its own schedule.
 * Through com_actionlogs' model, so onAfterLogPurge fires as in the admin.
 */
final class DeleteActionLogsTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'delete_action_logs'; }

	public function getDescription(): string
	{
		return 'Delete User Actions Log entries for good: by "ids", everything "older_than_days", or all: true (the '
			. 'admin\'s Purge). The log is the site\'s record of who changed what, so ask the user first. Cannot be undone.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'ids'             => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 1000],
				'older_than_days' => ['type' => 'integer', 'minimum' => 1],
				'all'             => ['type' => 'boolean', 'description' => 'Purge the whole log.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	public function getMcpAnnotations(): array
	{
		return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false];
	}

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		if (count(array_intersect(['ids', 'older_than_days', 'all'], array_keys($arguments))) !== 1) {
			return ToolResult::error('Nothing was deleted. Pass exactly one of ids, older_than_days or all: true.');
		}

		// com_actionlogs' Dispatcher: Super Users only.
		$this->requireCoreAction($actor, 'core.admin', 'root.1', 'delete User Actions Log entries');

		$model = $this->getModel('com_actionlogs', 'Actionlogs');
		$db    = $this->db;

		if (array_key_exists('all', $arguments)) {
			if ($arguments['all'] !== true) {
				return ToolResult::error('Nothing was deleted. all must be true.');
			}

			$count = (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__action_logs')))->loadResult();

			return $model->purge()
				? ToolResult::json(['ok' => true, 'deleted' => $count, 'purged' => true])
				: ToolResult::error('com_actionlogs could not purge the log.');
		}

		if (isset($arguments['older_than_days'])) {
			$before = Factory::getDate('-' . (int) $arguments['older_than_days'] . ' days')->toSql();
			$ids    = $db->setQuery($db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName('#__action_logs'))
				->where($db->quoteName('log_date') . ' < :before')->bind(':before', $before))->loadColumn();
		} else {
			$ids = array_values(array_filter(array_map('intval', (array) $arguments['ids']), static fn (int $id): bool => $id > 0));
		}

		if ($ids === []) {
			return ToolResult::json(['ok' => true, 'deleted' => 0]);
		}

		$deleted = 0;

		foreach (array_chunk($ids, 500) as $chunk) {
			$pks = $chunk;

			if (!$model->delete($pks)) {
				return ToolResult::error('com_actionlogs refused the delete after ' . $deleted . ' entries: ' . strip_tags((string) $model->getError()));
			}

			$deleted += count($chunk);
		}

		return ToolResult::json(['ok' => true, 'deleted' => $deleted]);
	}
}
