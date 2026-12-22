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
 * What the read tools (articles, categories, menu items, modules) may show a
 * caller, the same as Joomla would show that user:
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

		return $actor->authorise('core.manage', $component) ? 'admin' : 'site';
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
			$parts[] = '(' . $down . ' IS NULL OR ' . $down . ' >= ' . $now . ')';
		}

		return '(' . implode(' AND ', $parts) . ')';
	}

	/** Access level only (the "admin" rule) on one table alias. */
	private function readAccessCondition(User $actor, string $alias): string
	{
		return $this->db->quoteName($alias . '.access') . ' IN (' . implode(',', self::readViewLevels($actor)) . ')';
	}

	/**
	 * Whether Joomla would show a category (a row with id, access, published
	 * and created_user_id) to the caller: everything to a Super User; any
	 * category they may add items to or edit (the edit screens list those);
	 * with the component's admin screen, its Access rule; otherwise
	 * published ones in their viewing levels.
	 *
	 * @param array<string, mixed> $row
	 */
	private function readCategoryRow(User $actor, array $row, string $extension, string $scope): bool
	{
		if ($scope === 'all') {
			return true;
		}

		$asset = $extension . '.category.' . (int) $row['id'];

		if ($actor->authorise('core.create', $asset) || $actor->authorise('core.edit', $asset)
			|| ($actor->authorise('core.edit.own', $asset) && (int) ($row['created_user_id'] ?? 0) === (int) $actor->id && (int) $actor->id > 0)) {
			return true;
		}

		if (!self::readLevelAllowed($actor, $row['access'] ?? -1)) {
			return false;
		}

		return $scope === 'admin' || (int) ($row['published'] ?? 0) === 1;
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
}
