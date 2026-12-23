<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Users;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

final class ListAccessLevelsTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'list_access_levels'; }

	public function getDescription(): string
	{
		return 'List viewing access levels (Public, Registered, Special, Super Users, Guest, custom). '
			. 'Returns id, title, ordering, and the rules JSON listing which user groups have access.';
	}

	public function getInputSchema(): array
	{
		return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['id', 'title', 'ordering', 'rules']))
			->from($this->db->quoteName('#__viewlevels'))
			->order($this->db->quoteName('ordering') . ' ASC');
		$rows = $this->db->setQuery($query)->loadAssocList() ?: [];
		foreach ($rows as &$row) {
			$row['rules'] = $row['rules'] ? json_decode((string) $row['rules'], true) : null;
		}
		unset($row);

		// Every edit screen lists the levels by name; which groups are in them is on the Users screens.
		if (!$this->coreScreenAllowed($actor, 'com_users')) {
			$rows = array_map(static fn (array $row): array => array_diff_key($row, ['rules' => 1]), $rows);
		}

		return ToolResult::json(['count' => count($rows), 'access_levels' => $rows]);
	}
}
