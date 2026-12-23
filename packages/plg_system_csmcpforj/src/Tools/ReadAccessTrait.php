<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools;

\defined('_JEXEC') or die;

use Joomla\CMS\User\User;

/**
 * What the read tools (articles, categories, menus and menu items, modules,
 * tags, custom fields and field groups) may show a caller, the same as Joomla would show that user:
 *
 *   - "all":   Super Users see everything, as in Joomla.
 *   - "admin": with Access Administration Interface on the component, the
 *              admin list's rule: only items whose Access level they can view.
 *   - "site":  anyone else sees what the front end shows them: published,
 *              inside the Start / Finish Publishing dates, in an Access level
 *              they can view.
 *
 * Tools may widen "site" with what Joomla's front-end editing lets the user
 * open (their own articles, categories they may add articles to).
 *
 * The scope and the date check are plain functions, so
 * tests/read-access-test.php can run them without Joomla. The SQL helper needs
 * $this->db, so only an AbstractTool subclass can use it.
 */
trait ReadAccessTrait
{
	private function readScope(User $actor, string $component): string
	{
		if ($actor->authorise('core.admin')) {
			return 'all';
		}

		// The admin screen needs Administrator Login too, as Joomla's dispatcher asks.
		return $actor->authorise('core.login.admin') && $actor->authorise('core.manage', $component) ? 'admin' : 'site';
	}

	/** @return list<int> The caller's viewing levels, never empty. */
	private static function readViewLevels(User $actor): array
	{
		$levels = array_values(array_unique(array_map('intval', $actor->getAuthorisedViewLevels())));

		return $levels === [] ? [0] : $levels;
	}

	private static function readLevelAllowed(User $actor, mixed $access): bool
	{
		return in_array((int) $access, self::readViewLevels($actor), true);
	}

	/**
	 * Inside the publishing window at $nowUtc ("Y-m-d H:i:s"). An empty date
	 * leaves that side open, as in Joomla.
	 */
	private static function readInPublishWindow(?string $up, ?string $down, string $nowUtc): bool
	{
		$up   = (string) $up;
		$down = (string) $down;

		if ($up !== '' && !str_starts_with($up, '0000') && $up > $nowUtc) {
			return false;
		}

		return $down === '' || str_starts_with($down, '0000') || $down >= $nowUtc;
	}

	private static function readNowUtc(): string
	{
		return gmdate('Y-m-d H:i:s');
	}

	/**
	 * A WHERE condition for the "site" rule on one table alias: Access level
	 * in the caller's viewing levels, state column in $states, and (when the
	 * table has them) inside publish_up / publish_down.
	 *
	 * @param list<int> $states
	 */
	private function readSiteCondition(User $actor, string $alias, string $stateColumn, array $states, bool $publishWindow): string
	{
		$db    = $this->db;
		$parts = [
			$db->quoteName($alias . '.access') . ' IN (' . implode(',', self::readViewLevels($actor)) . ')',
			$db->quoteName($alias . '.' . $stateColumn) . ' IN (' . implode(',', array_map('intval', $states)) . ')',
		];

		if ($publishWindow) {
			$now     = $db->quote(self::readNowUtc());
			$up      = $db->quoteName($alias . '.publish_up');
			$down    = $db->quoteName($alias . '.publish_down');
			$parts[] = '(' . $up . ' IS NULL OR ' . $up . ' <= ' . $now . ')';
			// A legacy 0000-00-00 "never" counts as open, as readInPublishWindow() has it.
			$parts[] = '(' . $down . ' IS NULL OR ' . $down . ' >= ' . $now . ' OR ' . $down . ' < ' . $db->quote('0001-01-01 00:00:00') . ')';
		}

		return '(' . implode(' AND ', $parts) . ')';
	}

	/** Access level only (the "admin" rule) on one table alias. */
	private function readAccessCondition(User $actor, string $alias): string
	{
		return $this->db->quoteName($alias . '.access') . ' IN (' . implode(',', self::readViewLevels($actor)) . ')';
	}

	/**
	 * Whether Joomla would show a category (a row with id, access and
	 * published) to the caller: everything to a Super User; with the
	 * component's admin screen, any state in their viewing levels; otherwise
	 * published ones in their viewing levels, plus unpublished ones they may
	 * add items to, which the category box of the edit screen lists too
	 * (CategoryeditField: published or unpublished, in the viewing levels,
	 * with Create).
	 *
	 * @param array<string, mixed> $row
	 */
	private function readCategoryRow(User $actor, array $row, string $extension, string $scope): bool
	{
		if ($scope === 'all') {
			return true;
		}

		if (!self::readLevelAllowed($actor, $row['access'] ?? -1)) {
			return false;
		}

		$published = (int) ($row['published'] ?? 0);

		return $scope === 'admin' || $published === 1
			|| ($published === 0 && $actor->authorise('core.create', $extension . '.category.' . (int) $row['id']));
	}

	/**
	 * The menus whose items the Menus screen shows the caller: those they have
	 * Access Administration Interface on (ItemsModel).
	 *
	 * @return list<string>
	 */
	private function readMenuTypes(User $actor): array
	{
		$db    = $this->db;
		$types = [];

		foreach ($db->setQuery($db->getQuery(true)->select($db->quoteName(['id', 'menutype']))->from($db->quoteName('#__menu_types')))->loadAssocList() ?: [] as $menu) {
			if ($actor->authorise('core.manage', 'com_menus.menu.' . (int) $menu['id'])) {
				$types[] = (string) $menu['menutype'];
			}
		}

		return $types;
	}

	/**
	 * Whether Joomla would show a tag (a row with access and published) to the
	 * caller: everything to a Super User; with the Tags screen, any state in
	 * their viewing levels (TagsModel); otherwise published ones in their
	 * viewing levels, as the site's tag list.
	 *
	 * @param array<string, mixed> $row
	 */
	private function readTagRow(User $actor, array $row, string $scope): bool
	{
		return $scope === 'all' || (self::readLevelAllowed($actor, $row['access'] ?? -1)
			&& ($scope === 'admin' || (int) ($row['published'] ?? 0) === 1));
	}

	/**
	 * The tags on an item (id, title), without the ones the site hides from the
	 * caller: unpublished, or outside their viewing levels.
	 *
	 * @param list<array{id: int, title: string}> $tags from AbstractTool::itemTags()
	 * @return list<array{id: int, title: string}>
	 */
	private function readVisibleTags(User $actor, array $tags): array
	{
		$scope = $this->readScope($actor, 'com_tags');

		if ($tags === [] || $scope === 'all') {
			return $tags;
		}

		$db   = $this->db;
		$rows = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['id', 'access', 'published']))
				->from($db->quoteName('#__tags'))
				->whereIn($db->quoteName('id'), array_map('intval', array_column($tags, 'id')))
		)->loadAssocList('id') ?: [];

		return array_values(array_filter($tags, fn (array $tag): bool => isset($rows[$tag['id']]) && $this->readTagRow($actor, $rows[$tag['id']], $scope)));
	}

	/**
	 * Whether Joomla would show a custom field or a field group to the caller.
	 * com_fields has no permission of its own: its screens ask for Access
	 * Administration Interface on the component the context belongs to
	 * ("com_content" for "com_content.article"), and list what is in the
	 * user's viewing levels, a field's group included (FieldsModel,
	 * GroupsModel). Anyone else gets the fields the site shows them
	 * (FieldsHelper::getFields()): published, in a published group.
	 *
	 * A field's row needs group_id, group_access and group_state (from its
	 * group, null without one) as well as context, access and state.
	 *
	 * @param array<string, mixed> $row
	 */
	private function readFieldRow(User $actor, array $row): bool
	{
		$scope = $this->readScope($actor, self::readContextComponent($row));

		if ($scope === 'all') {
			return true;
		}

		$grouped = (int) ($row['group_id'] ?? 0) > 0;

		if (!self::readLevelAllowed($actor, $row['access'] ?? -1)
			|| ($grouped && !self::readLevelAllowed($actor, $row['group_access'] ?? -1))) {
			return false;
		}

		return $scope === 'admin'
			|| ((int) ($row['state'] ?? 0) === 1 && (!$grouped || (int) ($row['group_state'] ?? 0) === 1));
	}

	/** @param array<string, mixed> $row A field or field group row, with its context. */
	private static function readContextComponent(array $row): string
	{
		return strtolower(explode('.', (string) ($row['context'] ?? ''), 2)[0]);
	}

	/** Take out what Joomla shows on its admin screens only (the note, a login name). */
	private static function readWithoutAdminColumns(array $row, array $columns = ['note']): array
	{
		return array_diff_key($row, array_flip($columns));
	}

	/**
	 * The "site" rule for one row already loaded (published state, Access
	 * level, publishing dates when the row has them).
	 *
	 * @param array<string, mixed> $row
	 * @param list<int>            $states
	 */
	private static function readRowOnSite(User $actor, array $row, string $stateColumn, array $states, string $nowUtc): bool
	{
		if (!self::readLevelAllowed($actor, $row['access'] ?? -1)) {
			return false;
		}

		if (!in_array((int) ($row[$stateColumn] ?? -99), $states, true)) {
			return false;
		}

		if (array_key_exists('publish_up', $row) || array_key_exists('publish_down', $row)) {
			return self::readInPublishWindow($row['publish_up'] ?? null, $row['publish_down'] ?? null, $nowUtc);
		}

		return true;
	}

	/**
	 * Whether Joomla would show this article to the caller: everything to a
	 * Super User; any article they may edit (the edit screen opens it in
	 * any state); with the Articles screen, the admin list's Access rule;
	 * otherwise the site's article view (published or archived, inside its
	 * dates unless they may change its state, article and category in their
	 * viewing levels, category published).
	 *
	 * @param array<string, mixed> $row
	 */
	private function articleReadable(User $actor, array $row): bool
	{
		$scope = $this->readScope($actor, 'com_content');

		if ($scope === 'all') {
			return true;
		}

		if ($this->articleEditable($actor, $row)) {
			return true;
		}

		if (!self::readLevelAllowed($actor, $row['access']) || !self::readLevelAllowed($actor, $row['category_access'])) {
			return false;
		}

		if ($scope === 'admin') {
			return true;
		}

		// Published or archived category, as the site's article view (c.published > 0).
		if (!in_array((int) $row['category_published'], [1, 2], true)) {
			return false;
		}

		if ($actor->authorise('core.edit.state', 'com_content.article.' . (int) $row['id'])) {
			return true;
		}

		return in_array((int) $row['state'], [1, 2], true)
			&& self::readInPublishWindow($row['publish_up'], $row['publish_down'], self::readNowUtc());
	}

	/** Editable by the caller (ArticleAclTrait::requireArticleEdit's rule). */
	private function articleEditable(User $actor, array $row): bool
	{
		$asset = 'com_content.article.' . (int) $row['id'];

		return $actor->authorise('core.edit', $asset)
			|| ((int) $actor->id > 0 && $actor->authorise('core.edit.own', $asset) && (int) $row['created_by'] === (int) $actor->id);
	}

	/**
	 * The articles Joomla would list for the caller, as a WHERE condition ('' =
	 * all, for Super Users). With the Articles screen: the admin list's
	 * Access rule on article and category. Otherwise the site's lists:
	 * article and category in their viewing levels, category published, and
	 * published or archived inside the dates, or also unpublished for someone
	 * who may edit or change state on articles; plus their own articles when
	 * they may edit their own (front-end editing opens those in any state).
	 */
	private function articlesReadCondition(User $actor): string
	{
		$scope = $this->readScope($actor, 'com_content');

		if ($scope === 'all') {
			return '';
		}

		$db       = $this->db;
		$category = $this->readAccessCondition($actor, 'c');

		if ($scope === 'admin') {
			return '(' . $this->readAccessCondition($actor, 'a') . ' AND ' . $category . ')';
		}

		$editor  = $actor->authorise('core.edit', 'com_content') || $actor->authorise('core.edit.state', 'com_content');
		$visible = '(' . $this->readSiteCondition($actor, 'a', 'state', $editor ? [0, 1, 2] : [1, 2], !$editor)
			. ' AND ' . $category . ' AND ' . $db->quoteName('c.published') . ' IN (1,2))';

		if ($actor->authorise('core.edit.own', 'com_content') && (int) $actor->id > 0) {
			$visible = '(' . $visible . ' OR ' . $db->quoteName('a.created_by') . ' = ' . (int) $actor->id . ')';
		}

		return $visible;
	}

	/**
	 * articleReadable() for an article id: loads what it needs. False when
	 * the article does not exist.
	 */
	private function articleIdReadable(User $actor, int $id): bool
	{
		$db  = $this->db;
		$row = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['a.id', 'a.created_by', 'a.access', 'a.state', 'a.publish_up', 'a.publish_down']))
				->select([$db->quoteName('c.access', 'category_access'), $db->quoteName('c.published', 'category_published')])
				->from($db->quoteName('#__content', 'a'))
				->leftJoin($db->quoteName('#__categories', 'c') . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
				->where($db->quoteName('a.id') . ' = ' . $id)
		)->loadAssoc();

		return is_array($row) && $this->articleReadable($actor, $row);
	}

	/**
	 * Whether Joomla would show this contact to the caller, the article rule
	 * for com_contact: everything to a Super User; a contact they may edit;
	 * with the Contacts screen, contact and category in their viewing levels;
	 * otherwise the site's contact view (published, inside its dates, contact
	 * and category in their viewing levels, category published). False when
	 * the contact does not exist.
	 */
	private function contactIdReadable(User $actor, int $id): bool
	{
		$db  = $this->db;
		$row = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['a.id', 'a.catid', 'a.created_by', 'a.access', 'a.published', 'a.publish_up', 'a.publish_down']))
				->select([$db->quoteName('c.access', 'category_access'), $db->quoteName('c.published', 'category_published')])
				->from($db->quoteName('#__contact_details', 'a'))
				->leftJoin($db->quoteName('#__categories', 'c') . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
				->where($db->quoteName('a.id') . ' = ' . $id)
		)->loadAssoc();

		if (!is_array($row)) {
			return false;
		}

		$scope = $this->readScope($actor, 'com_contact');

		if ($scope === 'all') {
			return true;
		}

		// Contacts have no asset of their own: ContactController checks the category.
		$asset = 'com_contact.category.' . (int) $row['catid'];

		if ($actor->authorise('core.edit', $asset)
			|| ((int) $actor->id > 0 && $actor->authorise('core.edit.own', $asset) && (int) $row['created_by'] === (int) $actor->id)) {
			return true;
		}

		if (!self::readLevelAllowed($actor, $row['access']) || !self::readLevelAllowed($actor, $row['category_access'])) {
			return false;
		}

		if ($scope === 'admin') {
			return true;
		}

		return (int) $row['category_published'] === 1 && (int) $row['published'] === 1
			&& self::readInPublishWindow($row['publish_up'], $row['publish_down'], self::readNowUtc());
	}

	/** readCategoryRow() for a category id of $extension. False when it does not exist. */
	private function categoryIdReadable(User $actor, int $id, string $extension): bool
	{
		$db  = $this->db;
		$row = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['id', 'access', 'published', 'created_user_id']))
				->from($db->quoteName('#__categories'))
				->where($db->quoteName('id') . ' = ' . $id)
				->where($db->quoteName('extension') . ' = ' . $db->quote($extension))
		)->loadAssoc();

		return is_array($row) && $this->readCategoryRow($actor, $row, $extension, $this->readScope($actor, $extension));
	}
}
