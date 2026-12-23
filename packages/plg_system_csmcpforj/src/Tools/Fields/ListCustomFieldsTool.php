<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Fields;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\ReadAccessTrait;
use Joomla\CMS\User\User;

final class ListCustomFieldsTool extends AbstractTool
{
	use ReadAccessTrait;

	public function getName(): string { return 'list_custom_fields'; }

	public function getDescription(): string
	{
		return 'List custom fields, optionally filtered by context (e.g. "com_content.article", "com_users.user", "com_contact.contact"). '
			. 'Returns id, title, name, type, context, group_id, state. Shows the fields Joomla would show your account: unpublished ones need '
			. 'access to the admin screens of the component the context belongs to.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'context' => ['type' => 'string'],
				'state'   => ['type' => 'integer', 'enum' => [0, 1]],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['a.id', 'a.title', 'a.name', 'a.label', 'a.type', 'a.context', 'a.group_id', 'a.required', 'a.state', 'a.access', 'a.language', 'a.description']))
			->select([$this->db->quoteName('g.access', 'group_access'), $this->db->quoteName('g.state', 'group_state')])
			->from($this->db->quoteName('#__fields', 'a'))
			->leftJoin($this->db->quoteName('#__fields_groups', 'g') . ' ON ' . $this->db->quoteName('g.id') . ' = ' . $this->db->quoteName('a.group_id'))
			->order($this->db->quoteName('a.context') . ', ' . $this->db->quoteName('a.ordering'));

		if (!empty($arguments['context'])) {
			$query->where($this->db->quoteName('a.context') . ' = ' . $this->db->quote((string) $arguments['context']));
		}
		if (isset($arguments['state'])) {
			$query->where($this->db->quoteName('a.state') . ' = ' . (int) $arguments['state']);
		}

		$rows = $this->db->setQuery($query)->loadAssocList() ?: [];
		// Only what Joomla would show this account.
		$rows = array_values(array_filter($rows, fn (array $row): bool => $this->readFieldRow($actor, $row)));
		$rows = array_map(static fn (array $row): array => self::readWithoutAdminColumns($row, ['group_access', 'group_state']), $rows);
		return ToolResult::json(['count' => count($rows), 'fields' => $rows]);
	}
}
