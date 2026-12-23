<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Associations;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\User\User;

/**
 * Unlink translations: take items out of their association groups (the
 * others stay linked), or Multilingual Associations → Delete Orphans: rows
 * whose item is gone and groups left with one member. Items themselves are
 * never touched.
 */
final class DeleteAssociationsTool extends AbstractTool
{
	use AssociationsTrait;
	use CoreAclTrait;

	public function getName(): string { return 'delete_associations'; }

	public function getDescription(): string
	{
		return 'Unlink translations (Multilingual Associations). ids: take these items out of their groups; the other members '
			. 'stay linked to each other. orphans: true removes links to items that no longer exist and groups left with one '
			. 'item, for this type (Delete Orphans). The items themselves are never changed.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['type'],
			'properties' => $this->asTypeSchema() + [
				'ids'     => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 200],
				'orphans' => ['type' => 'boolean'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->asRequireEnabled();

		$type      = (string) $arguments['type'];
		$extension = $this->asExtension($arguments);
		$ids       = array_values(array_unique(array_filter(array_map('intval', (array) ($arguments['ids'] ?? [])))));

		if ($ids === [] && empty($arguments['orphans'])) {
			return ToolResult::error('Nothing was changed. Pass ids, or orphans: true.');
		}

		if (!empty($arguments['orphans'])) {
			// Delete Orphans is an admin-wide cleanup in com_associations.
			$this->requireCoreAction($actor, 'core.admin', 'com_associations', 'delete orphaned associations');

			return ToolResult::json(['ok' => true, 'type' => $type, 'orphan_rows_removed' => $this->asDeleteOrphans($type)]);
		}

		$this->asRequireScreen($actor, $type, $extension);

		$items    = $this->asItems($type, $extension, $ids);
		$problems = [];

		foreach ($ids as $id) {
			// One answer for a missing item and one you may not edit.
			if (!isset($items[$id]) || !$this->asCanEdit($actor, $type, $items[$id], $extension)) {
				$problems[] = 'there is no ' . $type . ' ' . $id . ' that you may edit';
			}
		}

		if ($problems !== []) {
			return ToolResult::error('Nothing was changed. ' . implode('; ', $problems) . '.');
		}

		$linked = array_keys($this->asKeys($type, $ids));
		$this->asUnlink($type, $ids);

		return ToolResult::json(['ok' => true, 'type' => $type, 'unlinked' => $linked, 'had_no_links' => array_values(array_diff($ids, $linked))]);
	}

	private function asDeleteOrphans(string $type): int
	{
		[$context, $table] = self::$asTypes[$type];
		$db                = $this->db;
		$rows              = $db->setQuery($db->getQuery(true)
			->select([$db->quoteName('a.id'), $db->quoteName('a.key')])
			->from($db->quoteName('#__associations', 'a'))
			->join('LEFT', $db->quoteName($table, 'i'), $db->quoteName('i.id') . ' = ' . $db->quoteName('a.id'))
			->where($db->quoteName('a.context') . ' = ' . $db->quote($context))
			->where($db->quoteName('i.id') . ' IS NULL'))->loadAssocList();
		$gone              = array_map(static fn (array $r): int => (int) $r['id'], $rows);
		$removed           = count($gone);

		if ($gone !== []) {
			$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__associations'))
				->where($db->quoteName('context') . ' = ' . $db->quote($context))
				->where($db->quoteName('id') . ' IN (' . implode(',', $gone) . ')'))->execute();
		}

		// Groups now (or already) down to one member.
		$single = $db->setQuery($db->getQuery(true)->select($db->quoteName('key'))->from($db->quoteName('#__associations'))
			->where($db->quoteName('context') . ' = ' . $db->quote($context))
			->group($db->quoteName('key'))->having('COUNT(*) < 2'))->loadColumn();

		if ($single !== []) {
			$query = $db->getQuery(true)->delete($db->quoteName('#__associations'))
				->where($db->quoteName('context') . ' = ' . $db->quote($context))
				->where($db->quoteName('key') . ' IN (' . implode(',', array_map([$db, 'quote'], $single)) . ')');
			$removed += count($single);
			$db->setQuery($query)->execute();
		}

		return $removed;
	}
}
