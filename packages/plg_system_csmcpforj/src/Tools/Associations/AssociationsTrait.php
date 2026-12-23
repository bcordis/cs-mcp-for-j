<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Associations;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Joomla\CMS\Language\Associations;
use Joomla\CMS\User\User;

/**
 * Multilingual Associations (Components → Multilingual Associations) for
 * every core item type that has them. #__associations holds one row per
 * item: context, item id and a key shared by the translations of one
 * another; this is the same table AdminModel::save() writes from an edit
 * screen's Associations tab.
 */
trait AssociationsTrait
{
	/** type => [context, table, title column, state column, owner column or '', asset prefix or a component] */
	private static array $asTypes = [
		'article'   => ['com_content.item', '#__content', 'title', 'state', 'created_by', 'com_content.article.'],
		'category'  => ['com_categories.item', '#__categories', 'title', 'published', 'created_user_id', ''],
		'contact'   => ['com_contact.item', '#__contact_details', 'name', 'published', 'created_by', 'com_contact'],
		'newsfeed'  => ['com_newsfeeds.item', '#__newsfeeds', 'name', 'published', 'created_by', 'com_newsfeeds'],
		'menu_item' => ['com_menus.item', '#__menu', 'title', 'published', '', 'com_menus'],
		'module'    => ['com_modules.item', '#__modules', 'title', 'published', '', 'com_modules.module.'],
	];

	private function asTypeSchema(): array
	{
		return [
			'type'        => ['type' => 'string', 'enum' => array_keys(self::$asTypes)],
			'extension'   => ['type' => 'string', 'description' => 'For type "category": whose categories (default com_content).'],
		];
	}

	private function asRequireEnabled(): void
	{
		if (!Associations::isEnabled()) {
			throw new McpException(-32602, 'Language associations are off on this site. Switch on Item Associations in System → Plugins → '
				. 'System - Language Filter first.');
		}
	}

	/** @return array<string, string> Language tag => title, published content languages. */
	private function asLanguages(): array
	{
		$db = $this->db;

		return $db->setQuery($db->getQuery(true)->select($db->quoteName(['lang_code', 'title']))->from($db->quoteName('#__languages'))
			->where($db->quoteName('published') . ' = 1')->order($db->quoteName('ordering')))->loadAssocList('lang_code', 'title');
	}

	/** The type's base query: the item table, site items only, not the menu root, category extension applied. */
	private function asBase(string $type, string $extension): object
	{
		[, $table, $title, $state] = self::$asTypes[$type];
		$db    = $this->db;
		$query = $db->getQuery(true)
			->select([$db->quoteName('i.id'), $db->quoteName('i.' . $title, 'title'), $db->quoteName('i.language'), $db->quoteName('i.' . $state, 'state'), $db->quoteName('i.access')])
			->from($db->quoteName($table, 'i'))
			->where($db->quoteName('i.' . $state) . ' != -2');

		if ($type === 'category') {
			$query->where($db->quoteName('i.extension') . ' = ' . $db->quote($extension))->where($db->quoteName('i.id') . ' > 1');
		}

		if ($type === 'menu_item') {
			$query->where($db->quoteName('i.client_id') . ' = 0')->where($db->quoteName('i.id') . ' > 1');
		}

		if ($type === 'module') {
			$query->where($db->quoteName('i.client_id') . ' = 0');
		}

		return $query;
	}

	/** @return array<int, array<string, mixed>> Keyed by id; missing ids are left out. */
	private function asItems(string $type, string $extension, array $ids): array
	{
		if ($ids === []) {
			return [];
		}

		$db    = $this->db;
		$query = $this->asBase($type, $extension)->where($db->quoteName('i.id') . ' IN (' . implode(',', array_map('intval', $ids)) . ')');

		if (self::$asTypes[$type][4] !== '') {
			$query->select($db->quoteName('i.' . self::$asTypes[$type][4], 'owner'));
		}

		if ($type === 'menu_item') {
			$query->select($db->quoteName('i.menutype'));
		}

		if ($type === 'contact' || $type === 'newsfeed') {
			$query->select($db->quoteName('i.catid'));
		}

		return $db->setQuery($query)->loadAssocList('id');
	}

	/** @return array<int, string> Item id => association key, for these ids. */
	private function asKeys(string $type, array $ids): array
	{
		if ($ids === []) {
			return [];
		}

		$db = $this->db;

		return $db->setQuery($db->getQuery(true)->select($db->quoteName(['id', 'key']))->from($db->quoteName('#__associations'))
			->where($db->quoteName('context') . ' = ' . $db->quote(self::$asTypes[$type][0]))
			->where($db->quoteName('id') . ' IN (' . implode(',', array_map('intval', $ids)) . ')'))->loadAssocList('id', 'key');
	}

	/** @return array<string, array<int, int>> Key => member ids. */
	private function asGroups(string $type, array $keys): array
	{
		if ($keys === []) {
			return [];
		}

		$db   = $this->db;
		$rows = $db->setQuery($db->getQuery(true)->select($db->quoteName(['id', 'key']))->from($db->quoteName('#__associations'))
			->where($db->quoteName('context') . ' = ' . $db->quote(self::$asTypes[$type][0]))
			->where($db->quoteName('key') . ' IN (' . implode(',', array_map([$db, 'quote'], array_unique($keys))) . ')'))->loadAssocList();
		$out  = [];

		foreach ($rows as $r) {
			$out[(string) $r['key']][] = (int) $r['id'];
		}

		return $out;
	}

	/** The component whose admin screen shows these items. */
	private static function asComponent(string $type, string $extension): string
	{
		return $type === 'category' ? $extension : explode('.', self::$asTypes[$type][0], 2)[0];
	}

	/**
	 * Everything but articles is edited only in the administrator, which asks
	 * for Access Administration Interface on the component first. Articles can
	 * be edited on the site too, so Edit / Edit Own is enough for those, as in
	 * update_article.
	 */
	private function asRequireScreen(User $actor, string $type, string $extension): void
	{
		$component = self::asComponent($type, $extension);

		if ($type !== 'article' && !$actor->authorise('core.manage', $component)) {
			throw new McpException(-32002, 'Permission denied: nothing was changed. Linking translations of this type needs Joomla\'s '
				. 'Access Administration Interface permission on ' . $component . ' as well as Edit, the same as in the Joomla admin.');
		}
	}

	/** Joomla's edit rule for one item: Edit, or Edit Own on an item you created. */
	private function asCanEdit(User $actor, string $type, array $item, string $extension): bool
	{
		$prefix = self::$asTypes[$type][5];
		$asset  = match ($type) {
			'category'  => $extension . '.category.' . (int) $item['id'],
			'menu_item' => $this->asMenuAsset((string) ($item['menutype'] ?? '')),
			// No asset per contact / news feed: their controllers check the category.
			'contact'   => 'com_contact.category.' . (int) ($item['catid'] ?? 0),
			'newsfeed'  => 'com_newsfeeds.category.' . (int) ($item['catid'] ?? 0),
			default     => $prefix . (int) $item['id'],
		};

		if ($actor->authorise('core.edit', $asset)) {
			return true;
		}

		$owner = (int) ($item['owner'] ?? 0);

		return $owner > 0 && $owner === (int) $actor->id && $actor->authorise('core.edit.own', $asset);
	}

	/** A menu item is checked on its menu, as com_menus does (com_menus.menu.<menu id>). */
	private function asMenuAsset(string $menutype): string
	{
		$db = $this->db;
		$id = (int) $db->setQuery($db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName('#__menu_types'))
			->where($db->quoteName('menutype') . ' = ' . $db->quote($menutype)))->loadResult();

		return $id > 0 ? 'com_menus.menu.' . $id : 'com_menus';
	}

	/** The extension argument for categories, checked. */
	private function asExtension(array $arguments): string
	{
		$extension = trim((string) ($arguments['extension'] ?? 'com_content'));

		if (!preg_match('/^com_[a-z0-9_]+$/', $extension)) {
			throw new McpException(-32602, 'extension must be a component such as com_content or com_contact.');
		}

		return $extension;
	}

	/** Removes these items from their groups, and any group left with one member. */
	private function asUnlink(string $type, array $ids): void
	{
		$db      = $this->db;
		$context = self::$asTypes[$type][0];
		$keys    = array_values(array_unique($this->asKeys($type, $ids)));

		if ($keys === []) {
			return;
		}

		$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__associations'))
			->where($db->quoteName('context') . ' = ' . $db->quote($context))
			->where($db->quoteName('id') . ' IN (' . implode(',', array_map('intval', $ids)) . ')'))->execute();

		foreach ($this->asGroups($type, $keys) as $key => $members) {
			if (count($members) < 2) {
				$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__associations'))
					->where($db->quoteName('context') . ' = ' . $db->quote($context))
					->where($db->quoteName('key') . ' = ' . $db->quote($key)))->execute();
			}
		}
	}
}
