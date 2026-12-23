<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Workflows;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * Delete workflows, stages or transitions. Refused while the default, or while
 * items still sit in a stage: Joomla would leave those items with no stage.
 */
final class DeleteWorkflowTool extends AbstractTool
{
	use WorkflowsTrait;

	private const TYPES = [
		'workflow'   => ['model' => 'Workflow', 'table' => '#__workflows', 'asset' => 'workflow'],
		'stage'      => ['model' => 'Stage', 'table' => '#__workflow_stages', 'asset' => 'stage'],
		'transition' => ['model' => 'Transition', 'table' => '#__workflow_transitions', 'asset' => 'transition'],
	];

	public function getName(): string { return 'delete_workflow'; }

	public function getDescription(): string
	{
		return 'Delete workflows, stages or transitions for good (type + ids). Not the default workflow or stage, and not '
			. 'a workflow or stage that still has items in it (move them with run_workflow_transition first).';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['type', 'ids'],
			'properties' => [
				'type' => ['type' => 'string', 'enum' => array_keys(self::TYPES)],
				'ids'  => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 100],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		$type = (string) $arguments['type'];
		$cfg  = self::TYPES[$type];
		$ids  = array_values(array_unique(array_filter(array_map('intval', (array) $arguments['ids']), static fn (int $id): bool => $id > 0)));
		$db   = $this->db;
		$ext  = null;

		foreach ($ids as $id) {
			$row = $this->wfRow($cfg['table'], $id);

			if ($row === null) {
				return ToolResult::error('Nothing was deleted. No ' . $type . ' with id ' . $id . '.');
			}

			$ext = $type === 'workflow' ? (string) $row['extension'] : (string) $this->wfWorkflow((int) $row['workflow_id'])['extension'];
			$this->requireCoreAction($actor, 'core.delete', $this->wfComponent($ext) . '.' . $cfg['asset'] . '.' . $id, 'delete ' . $type . ' ' . $id);

			if ($type !== 'transition' && !empty($row['default'])) {
				return ToolResult::error('Nothing was deleted. ' . ucfirst($type) . ' ' . $id . ' is the default.');
			}

			if ($type !== 'transition') {
				$column = $type === 'workflow' ? 's.workflow_id' : 's.id';
				$items  = (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')
					->from($db->quoteName('#__workflow_associations', 'a'))
					->join('INNER', $db->quoteName('#__workflow_stages', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('a.stage_id'))
					->where($db->quoteName($column) . ' = :id')->bind(':id', $id, ParameterType::INTEGER))->loadResult();

				if ($items > 0) {
					return ToolResult::error('Nothing was deleted. ' . ucfirst($type) . ' ' . $id . ' still has ' . $items . ' items in it.');
				}
			}
		}

		if ($ids === []) {
			return ToolResult::error('Nothing was deleted. ids is empty.');
		}

		$this->wfRequest((string) $ext);

		return ToolResult::json(['ok' => true, 'type' => $type] + $this->wfDelete($actor, $cfg['model'], $cfg['table'], $ids));
	}
}
