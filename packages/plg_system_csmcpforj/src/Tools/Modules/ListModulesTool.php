<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Modules;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

final class ListModulesTool extends AbstractTool
{
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\ReadAccessTrait;

	public function getName(): string { return 'list_modules'; }

	public function getDescription(): string
	{
		return 'List published/unpublished modules. Filter by client_id (0=site, 1=admin), '
			. 'position, module type, language, or published state.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'client_id' => ['type' => 'integer', 'enum' => [0, 1]],
				'position'  => ['type' => 'string'],
				'module'    => ['type' => 'string', 'description' => 'Module element, e.g. "mod_menu".'],
				'language'  => ['type' => 'string'],
				'published' => ['type' => 'integer', 'enum' => [0, 1]],
				'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['id', 'title', 'note', 'position', 'module', 'access', 'showtitle', 'published', 'language', 'client_id', 'ordering']))
			->from($this->db->quoteName('#__modules', 'a'))
			->order($this->db->quoteName('client_id') . ' ASC, ' . $this->db->quoteName('position') . ' ASC, ' . $this->db->quoteName('ordering') . ' ASC');

		if (isset($arguments['client_id'])) {
			$query->where($this->db->quoteName('client_id') . ' = ' . (int) $arguments['client_id']);
		}
		if (!empty($arguments['position'])) {
			$query->where($this->db->quoteName('position') . ' = ' . $this->db->quote((string) $arguments['position']));
		}
		if (!empty($arguments['module'])) {
			$query->where($this->db->quoteName('module') . ' = ' . $this->db->quote((string) $arguments['module']));
		}
		if (!empty($arguments['language'])) {
			$query->where($this->db->quoteName('language') . ' = ' . $this->db->quote((string) $arguments['language']));
		}
		if (isset($arguments['published'])) {
			$query->where($this->db->quoteName('published') . ' = ' . (int) $arguments['published']);
		}

		// Only what Joomla would show this account: the admin list's Access
		// rule with the Modules screen, otherwise the site's published modules.
		$scope = $this->readScope($actor, 'com_modules');
		if ($scope === 'admin') {
			$query->where($this->readAccessCondition($actor, 'a'));
		} elseif ($scope === 'site') {
			// A module assigned to no page at all is never on the site either.
			$query->where($this->db->quoteName('a.client_id') . ' = 0')
				->where($this->readSiteCondition($actor, 'a', 'published', [1], true))
				->where('EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__modules_menu', 'mm') . ' WHERE '
					. $this->db->quoteName('mm.moduleid') . ' = ' . $this->db->quoteName('a.id') . ')');
		}

		$limit = isset($arguments['limit']) ? max(1, min(500, (int) $arguments['limit'])) : 100;
		$query->setLimit($limit);

		$rows = $this->db->setQuery($query)->loadAssocList() ?: [];

		if ($scope === 'site') {
			$rows = array_map(static fn (array $row): array => self::readWithoutAdminColumns($row), $rows);
		}

		return ToolResult::json(['count' => count($rows), 'modules' => $rows]);
	}
}
