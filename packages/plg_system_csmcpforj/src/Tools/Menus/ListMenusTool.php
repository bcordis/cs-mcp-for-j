<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Menus;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\ReadAccessTrait;
use Joomla\CMS\User\User;

final class ListMenusTool extends AbstractTool
{
	use ReadAccessTrait;

	public function getName(): string { return 'list_menus'; }

	public function getDescription(): string
	{
		return 'List menu types (menu containers) — for example "mainmenu", "usermenu". '
			. 'Each row gives the menutype string used by create_menu_item and list_menu_items. '
			. 'Without access to the Menus screen, only site menus with an item your account can see are listed.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'client_id' => ['type' => 'integer', 'enum' => [0, 1], 'description' => '0=site, 1=admin. Default 0.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$clientId = isset($arguments['client_id']) ? (int) $arguments['client_id'] : 0;

		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['id', 'menutype', 'title', 'description', 'client_id']))
			->from($this->db->quoteName('#__menu_types'))
			->where($this->db->quoteName('client_id') . ' = ' . $clientId)
			->order($this->db->quoteName('title') . ' ASC');

		// The Menus screen lists every menu. Without it, only the site menus
		// with an item the site shows this account, and no admin description.
		$scope = $this->readScope($actor, 'com_menus');
		if ($scope === 'site') {
			$shown = $this->db->getQuery(true)
				->select($this->db->quoteName('a.menutype'))
				->from($this->db->quoteName('#__menu', 'a'))
				->where($this->db->quoteName('a.id') . ' > 1')
				->where($this->db->quoteName('a.client_id') . ' = 0')
				->where($this->readSiteCondition($actor, 'a', 'published', [1], true));
			$query->where($this->db->quoteName('client_id') . ' = 0')
				->where($this->db->quoteName('menutype') . ' IN (' . $shown . ')');
		}

		$rows = $this->db->setQuery($query)->loadAssocList() ?: [];
		if ($scope === 'site') {
			$rows = array_map(static fn (array $row): array => self::readWithoutAdminColumns($row, ['description']), $rows);
		}
		return ToolResult::json(['count' => count($rows), 'menus' => $rows]);
	}
}
