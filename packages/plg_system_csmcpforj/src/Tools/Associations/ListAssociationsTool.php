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
 * Components → Multilingual Associations: for one item type, each item in a
 * specific language with the translations linked to it and the languages
 * still missing one.
 */
final class ListAssociationsTool extends AbstractTool
{
	use AssociationsTrait;
	use CoreAclTrait;

	public function getName(): string { return 'list_associations'; }

	public function getDescription(): string
	{
		return 'Multilingual Associations: for one type (article, category, contact, newsfeed, menu_item, module), each item '
			. 'in a specific language with its linked translations and the content languages still missing one. '
			. 'language: only items in that language; missing_only: only items with a gap. Link them with set_associations.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['type'],
			'properties' => $this->asTypeSchema() + [
				'language'     => ['type' => 'string', 'description' => 'e.g. "en-GB".'],
				'missing_only' => ['type' => 'boolean'],
				'search'       => ['type' => 'string'],
				'limit'        => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Default 50.'],
				'offset'       => ['type' => 'integer', 'minimum' => 0],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->asRequireEnabled();
		$this->requireCoreAction($actor, 'core.manage', 'com_associations', 'see Multilingual Associations');

		$type      = (string) $arguments['type'];
		$extension = $this->asExtension($arguments);
		$this->requireCoreScreen($actor, self::asComponent($type, $extension), 'see these items');

		// As the item lists: only what is in the caller's viewing levels.
		$levels    = $actor->authorise('core.admin') ? null : array_map('intval', $actor->getAuthorisedViewLevels());
		$languages = $this->asLanguages();
		$db        = $this->db;
		$query     = $this->asBase($type, $extension)->where($db->quoteName('i.language') . ' != ' . $db->quote('*'))
			->order([$db->quoteName('i.language'), $db->quoteName('i.' . self::$asTypes[$type][2])]);

		if ($levels !== null) {
			$query->whereIn($db->quoteName('i.access'), $levels === [] ? [0] : $levels);
		}

		if (!empty($arguments['language'])) {
			$query->where($db->quoteName('i.language') . ' = ' . $db->quote((string) $arguments['language']));
		}

		if (!empty($arguments['search'])) {
			$query->where($db->quoteName('i.' . self::$asTypes[$type][2]) . ' LIKE ' . $db->quote('%' . $arguments['search'] . '%'));
		}

		$items  = $db->setQuery($query)->loadAssocList('id');
		$keys   = $this->asKeys($type, array_keys($items));
		$groups = $this->asGroups($type, array_values($keys));
		$other  = $this->asItems($type, $extension, array_diff(array_merge([], ...array_values($groups)), array_keys($items)));
		$all    = $items + $other;
		$out    = [];

		foreach ($items as $id => $item) {
			$linked = $hidden = [];

			foreach ($groups[$keys[$id] ?? ''] ?? [] as $memberId) {
				if ($memberId === (int) $id || !isset($all[$memberId])) {
					continue;
				}

				if ($levels !== null && !in_array((int) $all[$memberId]['access'], $levels, true)) {
					// Linked, but not theirs to see: no title, and not "missing" either.
					$hidden[] = (string) $all[$memberId]['language'];
				} else {
					$linked[(string) $all[$memberId]['language']] = ['id' => $memberId, 'title' => (string) $all[$memberId]['title']];
				}
			}

			ksort($linked);
			$missing = array_values(array_diff(array_keys($languages), array_keys($linked), $hidden, [(string) $item['language']]));

			if (!empty($arguments['missing_only']) && $missing === []) {
				continue;
			}

			$out[] = ['id' => (int) $id, 'title' => (string) $item['title'], 'language' => (string) $item['language'], 'state' => (int) $item['state'],
				'translations' => (object) $linked, 'missing' => $missing];
		}

		$total  = count($out);
		$limit  = (int) ($arguments['limit'] ?? 50);
		$offset = (int) ($arguments['offset'] ?? 0);

		return ToolResult::json([
			'type'              => $type,
			'content_languages' => $languages,
			'total'             => $total,
			'with_gaps'         => count(array_filter($out, static fn (array $i): bool => $i['missing'] !== [])),
			'items'             => array_slice($out, $offset, $limit),
		] + ($total > $offset + $limit ? ['next_offset' => $offset + $limit] : []));
	}
}
