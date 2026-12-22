<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP;

\defined('_JEXEC') or die;

/**
 * Restricted tools switch themselves off after a set time (#79, since 2.19.0).
 *
 * cybersalt.com had Install / Update sites / Global Configuration left on for
 * days, with no record of who switched them on. So:
 *
 *  - Options → Restricted tools → "Switch off automatically after" (minutes,
 *    default 60, 0 = never) applies to every switch, except the ones ticked
 *    under "Switches that stay on" (a site that schedules AcyMailing
 *    campaigns keeps Send mass mail on for good, say).
 *  - When a switch goes on, an Options save stores when and by whom
 *    (restricted_on_at_<privilege>, restricted_on_by_<privilege>). Those keys
 *    are written only here: a posted value is always thrown away, as with the
 *    pro_* keys in ProParamsGuard, because anyone who may save the Options
 *    (core.options) could otherwise post a far-future time.
 *  - Once the time is up, RestrictedTools refuses the tools and saves the
 *    switch as off (restricted_auto_off_at_<privilege> records when), with a
 *    line in the Logs.
 *  - A switch that is on with no time stored (it was on before the update,
 *    or was set straight in the database) starts its clock the first time
 *    it is checked.
 *  - An Options page opened before a switch went off by itself and saved
 *    afterwards would post the old "on" again and quietly switch it back on.
 *    The page posts when it was opened (restricted_form_loaded); a switch
 *    that went off by itself after that stays off, with a message.
 *
 * Everything here works on plain arrays with no Joomla dependency, so
 * tests/restricted-timer-test.php runs it with plain PHP.
 */
final class RestrictedTimer
{
	public const MINUTES_KEY     = 'restricted_auto_off_minutes';
	public const KEEP_KEY        = 'restricted_auto_off_keep';
	public const NOTIFY_KEY      = 'restricted_notify_super_users';
	public const LOADED_KEY      = 'restricted_form_loaded';
	public const ON_AT_PREFIX    = 'restricted_on_at_';
	public const ON_BY_PREFIX    = 'restricted_on_by_';
	public const OFF_AT_PREFIX   = 'restricted_auto_off_at_';
	public const DEFAULT_MINUTES = 60;
	public const MAX_MINUTES     = 43200; // 30 days

	/**
	 * A stored start time more than this far in the future can't have been
	 * written by stamp() (clock change, restored backup, a hand edit), so the
	 * switch counts as due instead of staying on until then.
	 */
	private const FUTURE_SLACK = 300;

	/** @return string[] The privileges with a switch (allow_<privilege>). */
	public static function privileges(): array
	{
		return array_keys(RestrictedTools::PRIVILEGES);
	}

	/** True for a key only this class may write (never kept from a post). */
	public static function isManagedKey(string $key): bool
	{
		return $key === self::LOADED_KEY
			|| str_starts_with($key, self::ON_AT_PREFIX)
			|| str_starts_with($key, self::ON_BY_PREFIX)
			|| str_starts_with($key, self::OFF_AT_PREFIX);
	}

	/** @param array<string,mixed> $params */
	public static function isOn(array $params, string $privilege): bool
	{
		return (int) ($params['allow_' . $privilege] ?? 0) === 1;
	}

	/**
	 * The time limit in minutes; 0 = never. Missing (a site that has not
	 * saved its Options since the update) means the default, 1 hour.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function minutes(array $params): int
	{
		$raw = $params[self::MINUTES_KEY] ?? null;

		if ($raw === null || $raw === '' || !is_numeric($raw)) {
			return self::DEFAULT_MINUTES;
		}

		return max(0, min(self::MAX_MINUTES, (int) $raw));
	}

	/**
	 * True when this switch never switches itself off: limit 0, or ticked
	 * under "Switches that stay on".
	 *
	 * @param array<string,mixed> $params
	 */
	public static function staysOn(array $params, string $privilege): bool
	{
		if (self::minutes($params) === 0) {
			return true;
		}

		$keep = $params[self::KEEP_KEY] ?? [];

		if (\is_string($keep)) {
			$keep = preg_split('/[\s,]+/', $keep, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		}

		return \in_array($privilege, array_map('strval', (array) $keep), true);
	}

	/** @param array<string,mixed> $params */
	public static function onAt(array $params, string $privilege): int
	{
		return max(0, (int) ($params[self::ON_AT_PREFIX . $privilege] ?? 0));
	}

	/** @param array<string,mixed> $params */
	public static function onBy(array $params, string $privilege): int
	{
		return max(0, (int) ($params[self::ON_BY_PREFIX . $privilege] ?? 0));
	}

	/** @param array<string,mixed> $params */
	public static function offAt(array $params, string $privilege): int
	{
		return max(0, (int) ($params[self::OFF_AT_PREFIX . $privilege] ?? 0));
	}

	/**
	 * When a switch that is on will switch itself off; null when it is off,
	 * stays on, or has no start time yet.
	 *
	 * @param array<string,mixed> $params
	 */
	public static function expiresAt(array $params, string $privilege): ?int
	{
		if (!self::isOn($params, $privilege) || self::staysOn($params, $privilege)) {
			return null;
		}

		$onAt = self::onAt($params, $privilege);

		return $onAt > 0 ? $onAt + self::minutes($params) * 60 : null;
	}

	/**
	 * The switches whose time is up.
	 *
	 * @param  array<string,mixed> $params
	 * @return string[]
	 */
	public static function due(array $params, int $now): array
	{
		$due = [];

		foreach (self::privileges() as $privilege) {
			$expires = self::expiresAt($params, $privilege);

			if ($expires === null) {
				continue;
			}

			if ($now >= $expires || self::onAt($params, $privilege) > $now + self::FUTURE_SLACK) {
				$due[] = $privilege;
			}
		}

		return $due;
	}

	/**
	 * Switches that are on and will switch off, but have no start time yet.
	 *
	 * @param  array<string,mixed> $params
	 * @return string[]
	 */
	public static function unstamped(array $params): array
	{
		$out = [];

		foreach (self::privileges() as $privilege) {
			if (self::isOn($params, $privilege) && !self::staysOn($params, $privilege) && self::onAt($params, $privilege) === 0) {
				$out[] = $privilege;
			}
		}

		return $out;
	}

	/**
	 * Start the clock for these switches (on with no time stored).
	 *
	 * @param  array<string,mixed> $params
	 * @param  string[]            $privileges
	 * @return array<string,mixed>
	 */
	public static function stamp(array $params, array $privileges, int $now): array
	{
		foreach ($privileges as $privilege) {
			if (self::isOn($params, $privilege) && self::onAt($params, $privilege) === 0) {
				$params[self::ON_AT_PREFIX . $privilege] = $now;
				$params[self::ON_BY_PREFIX . $privilege] = 0;
			}
		}

		return $params;
	}

	/**
	 * Save these switches as off because their time is up.
	 *
	 * @param  array<string,mixed> $params
	 * @param  string[]            $privileges
	 * @return array<string,mixed>
	 */
	public static function switchOff(array $params, array $privileges, int $now): array
	{
		foreach ($privileges as $privilege) {
			$params['allow_' . $privilege] = 0;
			unset($params[self::ON_AT_PREFIX . $privilege], $params[self::ON_BY_PREFIX . $privilege]);
			$params[self::OFF_AT_PREFIX . $privilege] = $now;
		}

		return $params;
	}

	/**
	 * The "page opened at" time an Options page posts. Times are whole
	 * seconds, so a switch can go off in the same second the page is opened:
	 * already off when the page was made (the page shows it off, and its
	 * reader may switch it on), or just after it (the page shows it on, and a
	 * save must leave it off). The second before tells the two apart, except
	 * when something did go off by itself this very second.
	 *
	 * The page can also show a switch on that is off by now: Joomla fills the
	 * form before this runs, or fills it again with what was posted after a
	 * save that failed. Then the page counts as opened before that switch
	 * went off, so a save leaves it off.
	 *
	 * @param array<string,mixed> $params  As stored when the page is made.
	 * @param string[]            $shownOn The switches the page shows as on.
	 */
	public static function pageTime(array $params, int $now, array $shownOn = []): int
	{
		$offTimes = [];

		foreach ($shownOn as $privilege) {
			if (!self::isOn($params, $privilege) && self::offAt($params, $privilege) > 0) {
				$offTimes[] = self::offAt($params, $privilege);
			}
		}

		if ($offTimes !== []) {
			return min(min($offTimes), $now) - 1;
		}

		foreach (self::privileges() as $privilege) {
			if (!self::isOn($params, $privilege) && self::offAt($params, $privilege) === $now) {
				return $now;
			}
		}

		return $now - 1;
	}

	/**
	 * An Options save: what to store, given what was posted and what is
	 * stored now.
	 *
	 *  - turned_on: switches this save switched on (clock starts now, by $userId)
	 *  - kept_off:  switches the post had on, but which switched themselves
	 *               off after the posting page was opened (left off)
	 *
	 * @param  array<string,mixed> $posted
	 * @param  array<string,mixed> $stored
	 * @return array{params: array<string,mixed>, turned_on: string[], kept_off: string[]}
	 */
	public static function onSave(array $posted, array $stored, int $now, int $userId): array
	{
		$loaded = (int) ($posted[self::LOADED_KEY] ?? 0);

		foreach (array_keys($posted) as $key) {
			if (self::isManagedKey((string) $key)) {
				unset($posted[$key]);
			}
		}

		$turnedOn = [];
		$keptOff  = [];

		foreach (self::privileges() as $privilege) {
			$postedOn = self::isOn($posted, $privilege);
			$storedOn = self::isOn($stored, $privilege);
			$offAt    = self::offAt($stored, $privilege);

			if ($postedOn && $storedOn && self::onAt($stored, $privilege) > 0) {
				// Still on: the clock keeps running from when it went on.
				$posted[self::ON_AT_PREFIX . $privilege] = self::onAt($stored, $privilege);
				$posted[self::ON_BY_PREFIX . $privilege] = self::onBy($stored, $privilege);
			} elseif ($postedOn && $storedOn) {
				// On with no time stored (on before the update): starts now.
				$posted[self::ON_AT_PREFIX . $privilege] = $now;
				$posted[self::ON_BY_PREFIX . $privilege] = 0;
			} elseif ($postedOn && $loaded > 0 && $offAt > $loaded) {
				// The page showed it on, it went off by itself since: leave it off.
				$posted['allow_' . $privilege]               = 0;
				$posted[self::OFF_AT_PREFIX . $privilege] = $offAt;
				$keptOff[]                                 = $privilege;
			} elseif ($postedOn) {
				$posted[self::ON_AT_PREFIX . $privilege] = $now;
				$posted[self::ON_BY_PREFIX . $privilege] = max(0, $userId);
				$turnedOn[]                                = $privilege;
			} elseif ($offAt > 0) {
				// Off: keep the record of the last automatic switch-off.
				$posted[self::OFF_AT_PREFIX . $privilege] = $offAt;
			}
		}

		return ['params' => $posted, 'turned_on' => $turnedOn, 'kept_off' => $keptOff];
	}

	/**
	 * The timer settings this save changes (for the log and the email): key
	 * => [before, after], as minutes (int), the kept switches (sorted list)
	 * and the email switch (0/1).
	 *
	 * @param  array<string,mixed> $posted
	 * @param  array<string,mixed> $stored
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public static function settingsChanges(array $posted, array $stored): array
	{
		$changes = [];
		$before  = self::minutes($stored);
		$after   = self::minutes($posted);

		if ($before !== $after) {
			$changes[self::MINUTES_KEY] = [$before, $after];
		}

		$before = self::keptList($stored);
		$after  = self::keptList($posted);

		if ($before !== $after) {
			$changes[self::KEEP_KEY] = [$before, $after];
		}

		$before = self::notifies($stored);
		$after  = self::notifies($posted);

		if ($before !== $after) {
			$changes[self::NOTIFY_KEY] = [(int) $before, (int) $after];
		}

		return $changes;
	}

	/**
	 * The switches ticked under "Switches that stay on", sorted.
	 *
	 * @param  array<string,mixed> $params
	 * @return string[]
	 */
	public static function keptList(array $params): array
	{
		$keep = $params[self::KEEP_KEY] ?? [];

		if (\is_string($keep)) {
			$keep = preg_split('/[\s,]+/', $keep, -1, PREG_SPLIT_NO_EMPTY) ?: [];
		}

		$keep = array_values(array_intersect(self::privileges(), array_map('strval', (array) $keep)));
		sort($keep);

		return $keep;
	}

	/** @param array<string,mixed> $params */
	public static function notifies(array $params): bool
	{
		return (int) ($params[self::NOTIFY_KEY] ?? 1) === 1;
	}

	/**
	 * A save that came in through Joomla's web services API (com_config's
	 * PATCH /v1/config/com_csmcpforj, with a Joomla API token): the switches
	 * and the timer settings keep their stored values. They are changed by a
	 * person on the Options screen only; an AI app holding a token must not
	 * switch a tool on or make one stay on. set_mcp_for_j_options (also an
	 * API request) posts the stored values, so nothing changes for it.
	 *
	 * @param  array<string,mixed> $posted
	 * @param  array<string,mixed> $stored
	 * @return array{params: array<string,mixed>, attempted: string[]}
	 */
	public static function lockFromApi(array $posted, array $stored): array
	{
		$keys = [self::MINUTES_KEY, self::KEEP_KEY, self::NOTIFY_KEY];

		foreach (self::privileges() as $privilege) {
			$keys[] = 'allow_' . $privilege;
		}

		return self::keepStored($posted, $stored, $keys);
	}

	/**
	 * A save by someone who may change MCP for J's Options (core.options) but
	 * is not a Super User: the switches still work as before, but the timer
	 * settings (limit, switches that stay on, email) keep their stored
	 * values. Otherwise they could switch the email off in one save and a
	 * tool on, for good, in the next, with nobody told.
	 *
	 * @param  array<string,mixed> $posted
	 * @param  array<string,mixed> $stored
	 * @return array{params: array<string,mixed>, attempted: string[]}
	 */
	public static function lockTimerSettings(array $posted, array $stored): array
	{
		return self::keepStored($posted, $stored, [self::MINUTES_KEY, self::KEEP_KEY, self::NOTIFY_KEY]);
	}

	/**
	 * @param  array<string,mixed> $posted
	 * @param  array<string,mixed> $stored
	 * @param  string[]            $keys
	 * @return array{params: array<string,mixed>, attempted: string[]}
	 */
	private static function keepStored(array $posted, array $stored, array $keys): array
	{
		$attempted = [];

		foreach ($keys as $key) {
			// Compared as the timer reads them, so a form default for a key
			// not stored yet ("60" for nothing) is not reported as an attempt.
			if (self::meaning($posted, $key) !== self::meaning($stored, $key)) {
				$attempted[] = $key;
			}

			if (\array_key_exists($key, $stored)) {
				$posted[$key] = $stored[$key];
			} else {
				unset($posted[$key]);
			}
		}

		return ['params' => $posted, 'attempted' => $attempted];
	}

	/** @param array<string,mixed> $params */
	private static function meaning(array $params, string $key): string
	{
		return match (true) {
			$key === self::MINUTES_KEY        => (string) self::minutes($params),
			$key === self::KEEP_KEY           => implode(',', self::keptList($params)),
			$key === self::NOTIFY_KEY         => self::notifies($params) ? '1' : '0',
			str_starts_with($key, 'allow_')   => self::isOn($params, substr($key, 6)) ? '1' : '0',
			default                           => (string) json_encode($params[$key] ?? null),
		};
	}

	/**
	 * When the normal save handling failed: fail closed. Every timer key is
	 * taken from what is stored (none from the post), and a switch the post
	 * has on but the database has off stays off. With nothing stored to go
	 * by ($stored === null), every switch is saved off.
	 *
	 * @param  array<string,mixed>      $posted
	 * @param  array<string,mixed>|null $stored
	 * @return array<string,mixed>
	 */
	public static function failClosed(array $posted, ?array $stored): array
	{
		foreach (array_keys($posted) as $key) {
			if (self::isManagedKey((string) $key)) {
				unset($posted[$key]);
			}
		}

		foreach (self::privileges() as $privilege) {
			if ($stored === null || !self::isOn($stored, $privilege)) {
				if (self::isOn($posted, $privilege)) {
					$posted['allow_' . $privilege] = 0;
				}
			}
		}

		foreach ((array) $stored as $key => $value) {
			if (self::isManagedKey((string) $key) && $key !== self::LOADED_KEY) {
				$posted[$key] = $value;
			}
		}

		return $posted;
	}
}
