<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Redirects;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\User\User;

/**
 * Trash (default) or permanently delete redirects. com_redirect only deletes
 * trashed rows (LinkModel::canDelete), so a permanent delete trashes first,
 * which needs Edit State as well as Delete, as two clicks in the admin would.
 */
final class DeleteRedirectTool extends AbstractTool
{
	use CoreAclTrait;
	use RedirectsTrait;

	public function getName(): string { return 'delete_redirect'; }

	public function getDescription(): string
	{
		return 'Trash redirects in Components → Redirects (default), or delete them for good with permanent: true. '
			. 'Pass id or ids. To clear every collected 404 at once, use purge_unpublished_redirects.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'id'        => ['type' => 'integer'],
				'ids'       => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 500],
				'permanent' => ['type' => 'boolean', 'description' => 'Delete for good instead of trashing. Cannot be undone.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		$ids = [];

		if (isset($arguments['id'])) {
			$ids[] = (int) $arguments['id'];
		}

		foreach ((array) ($arguments['ids'] ?? []) as $id) {
			$ids[] = (int) $id;
		}

		$ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

		if ($ids === []) {
			return ToolResult::error('Nothing was deleted. Pass id, or ids.');
		}

		$permanent = !empty($arguments['permanent']);

		$this->requireCoreAction($actor, $permanent ? 'core.delete' : 'core.edit.state', 'com_redirect', $permanent ? 'delete redirects' : 'trash redirects');

		$found   = [];
		$toTrash = [];

		foreach ($ids as $id) {
			$row = $this->redirectRow($id);

			if ($row !== null) {
				$found[] = $id;

				if (!$permanent || (int) ((array) $row)['published'] !== -2) {
					$toTrash[] = $id;
				}
			}
		}

		// Joomla asks only for Delete on what is already in the trash.
		if ($toTrash !== []) {
			$this->requireCoreAction($actor, 'core.edit.state', 'com_redirect', 'trash redirects');
		}

		$missing = array_values(array_diff($ids, $found));

		if ($found === []) {
			return ToolResult::error('Nothing was deleted. No redirect with id ' . implode(', ', $ids) . '.');
		}

		$model = $this->getModel('com_redirect', 'Link');
		$pks   = $toTrash;

		if ($pks !== [] && !$model->publish($pks, -2)) {
			return ToolResult::error('Nothing was deleted. com_redirect refused to trash them: ' . strip_tags((string) $model->getError()));
		}

		if (!$permanent) {
			return ToolResult::json(self::coreTrashResult($found, $pks)
				+ ($missing === [] ? [] : ['not_found' => $missing]));
		}

		$this->requireAllTrashed('#__redirect_links', 'published', $found, 'com_redirect');

		$warning = $this->coreDeleteForGood($actor, $model, '#__redirect_links', 'published', $found, 'com_redirect');

		return ToolResult::json(['ok' => true, 'deleted' => $found, 'permanent' => true]
			+ ($missing === [] ? [] : ['not_found' => $missing]) + $warning);
	}
}
