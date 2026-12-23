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

/**
 * Smart Search → Index: Publish / Unpublish (keeps an item out of results
 * without touching the content) and Delete (drops it from the index; the
 * next index run adds it back unless its content is gone).
 */
final class SetSmartSearchIndexItemsTool extends AbstractTool
{
	use SmartSearchTrait;

	public function getName(): string { return 'set_smart_search_index_items'; }

	public function getDescription(): string
	{
		return 'Publish or unpublish items in the Smart Search index (an unpublished one is left out of search results; '
			. 'the content itself is not changed), or delete them from the index (the next index run adds them back if '
			. 'the content still exists). Pass ids from list_smart_search_index.';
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
		$ids    = $this->ssIds($arguments);

		if ($ids === []) {
			return ToolResult::error('Nothing was changed. Pass id or ids.');
		}

		$this->requireCoreAction($actor, $action === 'delete' ? 'core.delete' : 'core.edit.state', 'com_finder', $action . ' Smart Search index items');

		$found   = array_values(array_intersect($ids, array_keys($this->coreStates('#__finder_links', 'published', $ids, 'link_id'))));
		$missing = array_values(array_diff($ids, $found));

		if ($found === []) {
			return ToolResult::error('Nothing was changed. No Smart Search index item with id ' . implode(', ', $ids) . '.');
		}

		$model = $this->getModel('com_finder', 'Index');
		$pks   = $found;
		$warning = [];

		if ($action === 'delete') {
			$warning = $this->coreDeleteForGood($actor, $model, '#__finder_links', 'published', $found, 'com_finder', 'link_id');
		} elseif (!$model->publish($pks, $action === 'publish' ? 1 : 0)) {
			return ToolResult::error('Smart Search refused: ' . strip_tags((string) $model->getError()));
		}

		return ToolResult::json(['ok' => true, 'action' => $action, 'ids' => $found] + ($missing === [] ? [] : ['not_found' => $missing]) + $warning);
	}
}
