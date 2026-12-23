<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

final class SetSmartSearchMapsTool extends AbstractTool
{
	use SmartSearchTrait;

	public function getName(): string { return 'set_smart_search_maps'; }

	public function getDescription(): string
	{
		return 'Publish or unpublish Smart Search content map branches or nodes (an unpublished one is hidden from the '
			. 'search page\'s filter options), or delete them. Pass ids from list_smart_search_maps.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['action'],
			'properties' => [
				'action' => ['type' => 'string', 'enum' => ['publish', 'unpublish', 'delete']],
				'ids'    => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 500],
				'id'     => ['type' => 'integer'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		$action = (string) $arguments['action'];
		$ids    = array_values(array_diff($this->ssIds($arguments), [1]));

		if ($ids === []) {
			return ToolResult::error('Nothing was changed. Pass id or ids (the root, 1, can\'t be changed).');
		}

		$this->requireCoreAction($actor, $action === 'delete' ? 'core.delete' : 'core.edit.state', 'com_finder', $action . ' Smart Search content maps');

		$found   = array_values(array_intersect($ids, array_keys($this->coreStates('#__finder_taxonomy', 'state', $ids, 'id'))));
		$missing = array_values(array_diff($ids, $found));

		if ($found === []) {
			return ToolResult::error('Nothing was changed. No Smart Search content map with id ' . implode(', ', $ids) . '.');
		}

		$model = $this->getModel('com_finder', 'Maps');
		$pks   = $found;
		$warning = [];

		if ($action === 'delete') {
			$warning = $this->coreDeleteForGood($actor, $model, '#__finder_taxonomy', 'state', $found, 'com_finder', 'id');
		} elseif (!$model->publish($pks, $action === 'publish' ? 1 : 0)) {
			return ToolResult::error('Smart Search refused: ' . strip_tags((string) $model->getError()));
		}

		return ToolResult::json(['ok' => true, 'action' => $action, 'ids' => $found] + ($missing === [] ? [] : ['not_found' => $missing]) + $warning);
	}
}
