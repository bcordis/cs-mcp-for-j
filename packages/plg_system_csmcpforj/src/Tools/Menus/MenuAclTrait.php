<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Menus;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\User\User;

/**
 * Joomla's own permissions for the menu item write tools (#45), the same as
 * com_menus' ItemController / ItemModel: every action is checked on the
 * menu's own asset ("com_menus.menu.<menu_types.id>", which inherits from
 * Menus), plus Menus' Access Administration Interface.
 *
 *   - create: core.create on the menu (ItemController::allowAdd());
 *   - edit:   core.edit on the item's menu (allowEdit());
 *   - moving to another menu: core.create and core.edit there too (as ItemModel's batch move);
 *   - published / publish_up / publish_down: core.edit.state on the menu
 *     (ItemModel::getForm() unsets them without it);
 *   - trash: core.edit.state; permanent delete: core.delete (canEditState(),
 *     canDelete()).
 *
 * The hidden root item (id 1) and the protected administrator menu "main" are
 * never changed, whoever asks: Joomla has no screen for either.
 */
trait MenuAclTrait
{
	use CoreAclTrait;

	/** The asset Joomla checks for a menu: com_menus.menu.<id>, or Menus itself when the menu is unknown. */
	private function menuAclAsset(string $menutype): string
	{
		$db = $this->db;
		$id = $menutype === '' ? 0 : (int) $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName('id'))
				->from($db->quoteName('#__menu_types'))
				->where($db->quoteName('menutype') . ' = ' . $db->quote($menutype))
		)->loadResult();

		return $id > 0 ? 'com_menus.menu.' . $id : 'com_menus';
	}

	/**
	 * A menu as stored (menutype, client_id), or null when there is none, or it
	 * is the protected administrator menu "main".
	 *
	 * @return array{menutype: string, client_id: int}|null
	 */
	private function menuRow(string $menutype): ?array
	{
		$db  = $this->db;
		$row = $menutype === '' || strtolower($menutype) === 'main' ? null : $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['menutype', 'client_id']))
				->from($db->quoteName('#__menu_types'))
				->where($db->quoteName('menutype') . ' = ' . $db->quote($menutype))
		)->loadAssoc();

		return $row ? ['menutype' => (string) $row['menutype'], 'client_id' => (int) $row['client_id']] : null;
	}

	/**
	 * These menu items may be changed at all: they exist, they aren't the
	 * hidden root, they aren't in "main", and the actor may open their menu.
	 * The same answer for a missing item and one in a menu they can't open.
	 *
	 * @param int[]              $ids
	 * @param array<int, string> $menutypes id => menutype, from menuTypesOfItems()
	 */
	private function requireMenuItems(User $actor, array $ids, array $menutypes, string $what): void
	{
		$this->requireCoreScreen($actor, 'com_menus', $what . ' menu items');

		foreach ($ids as $id) {
			$menutype = $menutypes[$id] ?? '';

			if ($id <= 1 || $menutype === '' || !$actor->authorise('core.manage', $this->menuAclAsset($menutype))) {
				throw new McpException(-32602, 'Nothing was changed. There is no menu item ' . $id . ' that you may ' . $what . '.');
			}

			if (strtolower($menutype) === 'main') {
				throw new McpException(-32602, 'Nothing was changed. Menu item ' . $id . ' belongs to the protected administrator menu "main", which Joomla doesn\'t let anyone ' . $what . '.');
			}
		}
	}

	/**
	 * parent_id must be 1 (top level) or an item of the same menu, and not the
	 * item itself or something under it: what the Parent Item box offers.
	 */
	private function requireMenuParent(int $parentId, string $menutype, int $clientId, int $itemId = 0): void
	{
		if ($parentId === 1) {
			return;
		}

		$db   = $this->db;
		$load = fn (int $id): ?array => $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['menutype', 'client_id', 'lft', 'rgt']))
				->from($db->quoteName('#__menu'))
				->where($db->quoteName('id') . ' = ' . $id)
		)->loadAssoc();

		$parent = $parentId > 1 ? $load($parentId) : null;

		if (!$parent || strcasecmp((string) $parent['menutype'], $menutype) !== 0 || (int) $parent['client_id'] !== $clientId) {
			throw new McpException(-32602, 'Nothing was saved. parent_id ' . $parentId . ' is not an item of the menu "' . $menutype . '" (use 1 for the top level).');
		}

		$item = $itemId > 1 ? $load($itemId) : null;

		if ($item && (int) $parent['lft'] >= (int) $item['lft'] && (int) $parent['rgt'] <= (int) $item['rgt']) {
			throw new McpException(-32602, 'Nothing was saved. parent_id ' . $parentId . ' is the item itself or one under it.');
		}
	}

	/**
	 * Every item linked as a translation must be a site menu item the actor may
	 * edit, the rule set_associations has: the link is stored on both items.
	 *
	 * @param array<string, int> $associations language tag => menu item id
	 */
	private function requireMenuAssociations(User $actor, array $associations, int $ownId): void
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $associations), static fn (int $id): bool => $id !== 0 && $id !== $ownId)));

		if ($ids === []) {
			return;
		}

		$db   = $this->db;
		$rows = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['id', 'menutype']))
				->from($db->quoteName('#__menu'))
				->whereIn($db->quoteName('id'), $ids)
				->where($db->quoteName('client_id') . ' = 0')
				->where($db->quoteName('id') . ' > 1')
		)->loadAssocList('id', 'menutype') ?: [];

		foreach ($ids as $id) {
			if (!isset($rows[$id]) || !$actor->authorise('core.edit', $this->menuAclAsset((string) $rows[$id]))) {
				throw new McpException(-32002, 'Permission denied: nothing was saved. There is no site menu item ' . $id . ' that you may edit, so it can\'t be linked as a translation.');
			}
		}
	}

	private function requireMenuAction(User $actor, string $action, string $menutype, string $what): void
	{
		$this->requireCoreAction($actor, $action, $this->menuAclAsset($menutype), $what . ' in the menu "' . $menutype . '"');
	}

	/**
	 * The menutype of each of these menu items (id => menutype).
	 *
	 * @param int[] $ids
	 * @return array<int, string>
	 */
	private function menuTypesOfItems(array $ids): array
	{
		if ($ids === []) {
			return [];
		}

		$db   = $this->db;
		$rows = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['id', 'menutype']))
				->from($db->quoteName('#__menu'))
				->whereIn($db->quoteName('id'), array_map('intval', $ids))
		)->loadAssocList();

		$out = [];
		foreach ($rows ?: [] as $row) {
			$out[(int) $row['id']] = (string) $row['menutype'];
		}

		return $out;
	}

	/** home is 0 or 1. Joomla stores any other number too, next to the real home page, and the site then shows the wrong one. */
	private function requireHomeFlag(array $arguments): void
	{
		$home = $arguments['home'] ?? 0;

		if (!is_scalar($home) || !in_array((string) (is_bool($home) ? (int) $home : $home), ['0', '1'], true)) {
			throw new McpException(-32602, 'Nothing was saved. home must be 0 or 1.');
		}
	}
}
