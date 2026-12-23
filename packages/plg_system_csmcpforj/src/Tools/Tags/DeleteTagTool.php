<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Tags;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\User\User;

final class DeleteTagTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'delete_tag'; }

	public function getDescription(): string
	{
		return 'Trash or permanently delete a tag. Default: trash.';
	}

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

		// #45: Edit State to trash, Delete to delete, on Tags.
		if (!empty($arguments['permanent'])) {
			$this->requireCoreAction($actor, 'core.delete', 'com_tags', 'delete tags');
		} else {
			$this->requireCoreAction($actor, 'core.edit.state', 'com_tags', 'trash tags');
		}

		$db      = $this->db;
		$found   = array_map('intval', $db->setQuery($db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName('#__tags'))
			->whereIn($db->quoteName('id'), $ids)->where($db->quoteName('id') . ' > 1'))->loadColumn() ?: []);
		$missing = array_values(array_diff($ids, $found));
		if ($missing !== []) {
			return ToolResult::error('Nothing was changed. No tag with id ' . implode(', ', $missing) . ' (1 is Joomla\'s hidden root tag).');
		}

		$model = $this->getModel('com_tags', 'Tag');

		if (!empty($arguments['permanent'])) {
			$this->requireInTrash('#__tags', 'published', $ids, 'tag');
			$warning = $this->coreDeleteForGood($actor, $model, '#__tags', 'published', $ids, 'com_tags');
			return ToolResult::json(['ok' => true, 'deleted' => $ids, 'permanent' => true] + $warning);
		}

		$idsCopy = $ids;
		if (!$model->publish($idsCopy, -2)) {
			return ToolResult::error('Trash rejected: ' . $model->getError());
		}
		return ToolResult::json(self::coreTrashResult($ids, $idsCopy));
	}
}
