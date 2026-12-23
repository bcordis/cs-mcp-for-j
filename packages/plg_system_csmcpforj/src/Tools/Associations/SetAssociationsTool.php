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
use Joomla\CMS\User\User;

/**
 * Link items as translations of one another, for any core type, the way an
 * edit screen's Associations tab saves them (AdminModel::save()): the items
 * leave the groups they were in and form one group with a new key.
 *
 * As in the admin's picker, each item must exist, be in the language it is
 * given for (not "All"), and be editable by the caller.
 */
final class SetAssociationsTool extends AbstractTool
{
	use AssociationsTrait;

	public function getName(): string { return 'set_associations'; }

	public function getDescription(): string
	{
		return 'Link items as translations of one another (Multilingual Associations), e.g. {"type": "contact", "items": '
			. '{"en-GB": 4, "fr-FR": 9}}. Types: article, category (with extension), contact, newsfeed, menu_item, module. Each '
			. 'item must be in the language it is given for, and you must be allowed to edit it. The items leave the groups '
			. 'they were in; other members of those groups stay linked to each other.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['type', 'items'],
			'properties' => $this->asTypeSchema() + [
				'items' => ['type' => 'object', 'description' => 'Language tag => item id, two or more.', 'minProperties' => 2],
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
		$this->asRequireScreen($actor, $type, $extension);
		$wanted    = [];

		foreach ((array) $arguments['items'] as $tag => $id) {
			if (!preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', (string) $tag) || (int) $id <= 0) {
				return ToolResult::error('Nothing was linked. items must map language tags such as "fr-FR" to ids.');
			}

			$wanted[(string) $tag] = (int) $id;
		}

		if (count($wanted) < 2 || count(array_unique($wanted)) !== count($wanted)) {
			return ToolResult::error('Nothing was linked. Give at least two different items, one per language.');
		}

		$languages = $this->asLanguages();
		$items     = $this->asItems($type, $extension, array_values($wanted));
		$problems  = [];

		foreach ($wanted as $tag => $id) {
			$item = $items[$id] ?? null;

			// One answer for a missing item and one you may not edit.
			if ($item === null || !$this->asCanEdit($actor, $type, $item, $extension)) {
				$problems[] = $tag . ': there is no ' . $type . ' ' . $id . ($type === 'category' ? ' in ' . $extension : '') . ' that you may edit (trashed ones don\'t count)';
			} elseif ((string) $item['language'] !== $tag) {
				$problems[] = $tag . ': ' . $type . ' ' . $id . ' is in language "' . $item['language'] . '"';
			} elseif (!isset($languages[$tag])) {
				$problems[] = $tag . ': not a published content language';
			}
		}

		if ($problems !== []) {
			return ToolResult::error('Nothing was linked. ' . implode('; ', $problems) . '.');
		}

		$db      = $this->db;
		$context = self::$asTypes[$type][0];
		$key     = md5(json_encode($wanted) . $context);

		$db->transactionStart();

		try {
			$this->asUnlink($type, array_values($wanted));

			$insert = $db->getQuery(true)->insert($db->quoteName('#__associations'))->columns($db->quoteName(['id', 'context', 'key']));

			foreach ($wanted as $id) {
				$insert->values((int) $id . ', ' . $db->quote($context) . ', ' . $db->quote($key));
			}

			$db->setQuery($insert)->execute();
			$db->transactionCommit();
		} catch (\Throwable $e) {
			$db->transactionRollback();

			return ToolResult::error('Nothing was linked: ' . $this->exceptionTextForClient($e, $actor));
		}

		return ToolResult::json(['ok' => true, 'type' => $type, 'linked' => array_map(static fn (int $id): array => ['id' => $id, 'title' => (string) $items[$id]['title']], $wanted)]);
	}
}
