<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;

/**
 * The restricted tier (#10, since 2.17.0): tools that can do lasting damage
 * (uninstalling extensions first) work only after a person switches them on
 * in the Joomla admin. An argument such as confirm: true is something the AI
 * app sets itself; this is not.
 *
 * Two independent conditions, both checked by the server before the tool
 * runs (Server::callTool()), so a new restricted tool can't forget them:
 *   1. the capability's switch in Options → Restricted tools is on
 *      (allow_<privilege>, default off), and
 *   2. the user may use restricted tools: csmcpforj.privileged on the
 *      component. Super Users always pass Joomla permission checks, so for
 *      them the switch is what counts.
 *
 * MCP for J can't change its own Options apart from the allowlist in
 * OwnOptions (set_mcp_for_j_options; no allow_* switch is in it, see
 * tests/own-options-test.php), set_component_params refuses com_csmcpforj,
 * and the permission tools refuse csmcpforj.privileged, so the AI app cannot
 * open the gate for itself.
 *
 * A tool opts in with a public requiresPrivilege(): ?string, checked with
 * method_exists() so add-ons built for older versions keep working.
 *
 * Since 2.19.0 (#79) a switch also switches itself off after the time set in
 * Options → Restricted tools (RestrictedTimer): switchedOn() is false once the
 * time is up, and enforce() saves it as off. enforce() runs on every request
 * (system plugin, onAfterInitialise) and again before every check, so a tool
 * is refused the moment the time is up even if nothing else ran.
 */
final class RestrictedTools
{
	public const ACTION = 'csmcpforj.privileged';

	/** Capabilities with a switch in Options → Restricted tools. */
	public const PRIVILEGES = [
		'install'       => 'Install extensions',
		'uninstall'     => 'Uninstall extensions',
		'update_sites'  => 'Change update sites',
		'global_config' => 'Change Global Configuration',
		'mass_mail'     => 'Send mass mail',
	];

	public const SELF_GRANT_REFUSAL = 'Refused: the restricted-tools permission (csmcpforj.privileged) is granted by a '
		. 'person in the Joomla admin, never over MCP. This cannot be enabled by the AI.';

	public static function privilegeOf(ToolInterface $tool): ?string
	{
		if (!method_exists($tool, 'requiresPrivilege')) {
			return null;
		}

		$privilege = $tool->requiresPrivilege();

		return is_string($privilege) && $privilege !== '' ? $privilege : null;
	}

	public static function switchedOn(string $privilege): bool
	{
		try {
			self::enforce();
		} catch (\Throwable $e) {
			// Saving the switch-off failed (database busy, say). The time is
			// still checked below, so the tool is refused all the same.
		}

		$params = ComponentHelper::getParams('com_csmcpforj')->toArray();

		if (!RestrictedTimer::isOn($params, $privilege)) {
			return false;
		}

		// A switch that should switch itself off but has no start time yet
		// is refused: enforce() would have started its clock, so it could not
		// (database busy, read-only user...). Otherwise it would stay on for
		// as long as that lasts.
		if (\in_array($privilege, RestrictedTimer::unstamped($params), true)) {
			return false;
		}

		// Also checked here, not only in enforce(): if saving the switch-off
		// failed, or this request still holds an older copy, the time decides.
		return !\in_array($privilege, RestrictedTimer::due($params, time()), true);
	}

	/**
	 * Save as off every switch whose time is up, and start the clock for any
	 * switch that is on without a start time. Cheap when there is nothing to
	 * do (only the cached params are read); the database is written only
	 * when something changes, with the row locked as set_mcp_for_j_options
	 * does, so a save at the same moment is never overwritten.
	 *
	 * @return string[] The switches that were switched off now.
	 */
	public static function enforce(?int $now = null): array
	{
		$now    = $now ?? time();
		$cached = ComponentHelper::getParams('com_csmcpforj');
		$params = $cached->toArray();

		if (RestrictedTimer::due($params, $now) === [] && RestrictedTimer::unstamped($params) === []) {
			return [];
		}

		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$db->transactionStart();

		try {
			$raw = $db->setQuery(
				'SELECT ' . $db->quoteName('extension_id') . ', ' . $db->quoteName('params') . ' FROM ' . $db->quoteName('#__extensions')
				. ' WHERE ' . $db->quoteName('type') . ' = ' . $db->quote('component')
				. ' AND ' . $db->quoteName('element') . ' = ' . $db->quote('com_csmcpforj') . ' FOR UPDATE'
			)->loadAssoc();

			if (!$raw) {
				$db->transactionRollback();

				return [];
			}

			$stored = json_decode((string) $raw['params'], true);
			$stored = \is_array($stored) ? $stored : [];
			$due    = RestrictedTimer::due($stored, $now);
			$fresh  = RestrictedTimer::unstamped($stored);

			if ($due === [] && $fresh === []) {
				$db->transactionCommit();
				self::refreshCache($cached, $stored);

				return [];
			}

			$before  = $stored;
			$stored  = RestrictedTimer::switchOff($stored, $due, $now);
			$stored  = RestrictedTimer::stamp($stored, $fresh, $now);
			$encoded = json_encode((object) $stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

			$db->setQuery(
				$db->getQuery(true)
					->update($db->quoteName('#__extensions'))
					->set($db->quoteName('params') . ' = ' . $db->quote($encoded))
					->where($db->quoteName('extension_id') . ' = ' . (int) $raw['extension_id'])
			)->execute();
			$db->transactionCommit();
		} catch (\Throwable $e) {
			$db->transactionRollback();

			throw $e;
		}

		self::refreshCache($cached, $stored);
		self::clearSystemCache();

		foreach ($due as $privilege) {
			$onAt  = RestrictedTimer::onAt($before, $privilege);
			$onBy  = RestrictedTimer::onBy($before, $privilege);
			$label = self::PRIVILEGES[$privilege] ?? $privilege;

			ActivityLog::warning('mcp', 'restricted.auto_off', 'Restricted tools: "' . $label . '" switched itself off after '
				. RestrictedTimer::minutes($before) . ' minutes (on since ' . gmdate('Y-m-d H:i', $onAt) . ' UTC'
				. ($onBy > 0 ? ', switched on by ' . self::username($onBy) : '') . ').', [
				'user_id' => 0,
				'subject' => 'allow_' . $privilege,
				'details' => ['privilege' => $privilege, 'on_at' => $onAt, 'on_by' => $onBy, 'off_at' => $now,
					'minutes' => RestrictedTimer::minutes($before)],
			]);
		}

		foreach ($fresh as $privilege) {
			$label   = self::PRIVILEGES[$privilege] ?? $privilege;
			$expires = RestrictedTimer::expiresAt($stored, $privilege);

			ActivityLog::warning('mcp', 'restricted.clock_started', 'Restricted tools: "' . $label . '" was on with no start time '
				. '(switched on before MCP for J 2.19.0, or outside the Options screen); its clock starts now and it switches itself off at '
				. gmdate('Y-m-d H:i', (int) $expires) . ' UTC.', [
				'user_id' => 0,
				'subject' => 'allow_' . $privilege,
				'details' => ['privilege' => $privilege, 'on_at' => $now, 'expires_at' => $expires],
			]);
		}

		return $due;
	}

	/**
	 * An Options save of com_csmcpforj's extension row (onExtensionBeforeSave):
	 * keep or start each switch's clock and drop any posted timer key.
	 *
	 * $fromApi: the save came through Joomla's web services API; the switches
	 * and timer settings then keep their stored values (RestrictedTimer::lockFromApi()).
	 *
	 * @return array{turned_on: string[], kept_off: string[], params: array<string,mixed>, stored: array<string,mixed>,
	 *               changes: array<string, array{0: mixed, 1: mixed}>, api_attempted: string[], handled: bool}
	 */
	public static function protectTable(object $table, int $userId, bool $fromApi = false, ?int $now = null, bool $superUser = true): array
	{
		$none = ['turned_on' => [], 'kept_off' => [], 'params' => [], 'stored' => [], 'changes' => [], 'api_attempted' => [], 'handled' => false];

		if (!self::isOwnRow($table)) {
			return $none;
		}

		$posted = self::tableParams($table);
		$stored = self::storedParams();

		if ($stored === null) {
			throw new \RuntimeException('MCP for J\'s stored settings could not be read.');
		}

		$attempted = [];

		if ($fromApi) {
			$locked    = RestrictedTimer::lockFromApi($posted, $stored);
			$posted    = $locked['params'];
			$attempted = $locked['attempted'];
		} elseif (!$superUser) {
			$locked    = RestrictedTimer::lockTimerSettings($posted, $stored);
			$posted    = $locked['params'];
			$attempted = $locked['attempted'];
		}

		$result        = RestrictedTimer::onSave($posted, $stored, $now ?? time(), $userId);
		$table->params = json_encode((object) $result['params'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

		return $result + [
			'stored'        => $stored,
			'changes'       => RestrictedTimer::settingsChanges($result['params'], $stored),
			'api_attempted' => $attempted,
			'handled'       => true,
		];
	}

	/**
	 * The save handling failed: fail closed (RestrictedTimer::failClosed()),
	 * so the save can't switch a tool on or restart a clock.
	 */
	public static function failClosedTable(object $table): void
	{
		if (!self::isOwnRow($table)) {
			return;
		}

		try {
			$stored = self::storedParams();
		} catch (\Throwable $e) {
			$stored = null;
		}

		$encoded = json_encode((object) RestrictedTimer::failClosed(self::tableParams($table), $stored), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

		if (\is_string($encoded) && $encoded !== '') {
			$table->params = $encoded;
		}
	}

	private static function isOwnRow(object $table): bool
	{
		return (string) ($table->type ?? '') === 'component' && (string) ($table->element ?? '') === 'com_csmcpforj';
	}

	/** @return array<string,mixed> */
	private static function tableParams(object $table): array
	{
		$params = $table->params ?? '';

		return \is_array($params) ? $params : (json_decode((string) $params, true) ?: []);
	}

	/** @return array<string,mixed>|null Null when the row can't be read. */
	private static function storedParams(): ?array
	{
		$db  = Factory::getContainer()->get(DatabaseInterface::class);
		$raw = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName('params'))
				->from($db->quoteName('#__extensions'))
				->where($db->quoteName('type') . ' = ' . $db->quote('component'))
				->where($db->quoteName('element') . ' = ' . $db->quote('com_csmcpforj'))
		)->loadResult();

		if ($raw === null) {
			return null;
		}

		$params = json_decode((string) $raw, true);

		return \is_array($params) ? $params : [];
	}

	/** The username for the Logs ("#42" when the account is gone). */
	public static function username(int $userId): string
	{
		if ($userId <= 0) {
			return '';
		}

		try {
			$user = Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($userId);

			if ((int) $user->id === $userId && (string) $user->username !== '') {
				return (string) $user->username;
			}
		} catch (\Throwable $e) {
		}

		return '#' . $userId;
	}

	/** Keep this request's copy of the params in step with what was saved. */
	private static function refreshCache(\Joomla\Registry\Registry $cached, array $stored): void
	{
		foreach (RestrictedTimer::privileges() as $privilege) {
			foreach (['allow_' . $privilege, RestrictedTimer::ON_AT_PREFIX . $privilege, RestrictedTimer::ON_BY_PREFIX . $privilege,
				RestrictedTimer::OFF_AT_PREFIX . $privilege] as $key) {
				if (\array_key_exists($key, $stored)) {
					$cached->set($key, $stored[$key]);
				} else {
					$cached->remove($key);
				}
			}
		}
	}

	private static function clearSystemCache(): void
	{
		if (!\defined('JPATH_SITE')) {
			return;
		}

		foreach ([JPATH_SITE . '/cache', JPATH_ADMINISTRATOR . '/cache'] as $cacheBase) {
			try {
				Factory::getContainer()->get(CacheControllerFactoryInterface::class)
					->createCacheController('callback', ['defaultgroup' => '_system', 'cachebase' => $cacheBase, 'caching' => true])
					->clean();
			} catch (\Throwable $e) {
				// The switch is off in the database; a stale cache is caught
				// by the time check in switchedOn().
			}
		}
	}

	public static function allows(ToolInterface $tool, User $actor): bool
	{
		$privilege = self::privilegeOf($tool);

		return $privilege === null
			|| ((self::switchedOn($privilege) || self::finishesStartedWork($tool)) && $actor->authorise(self::ACTION, 'com_csmcpforj'));
	}

	/**
	 * Work that takes two calls and was started while the switch was on may be
	 * finished after the switch went off: stopping halfway does the damage the
	 * switch is there to prevent (a Joomla update with the new files on the old
	 * database). The tool itself says when that is the case, and may then only
	 * finish, not start anything.
	 */
	private static function finishesStartedWork(ToolInterface $tool): bool
	{
		return method_exists($tool, 'finishesStartedWork') && $tool->finishesStartedWork() === true;
	}

	/** What to tell the AI app, so it reports back instead of looking for a way round. */
	public static function refusal(ToolInterface $tool, User $actor): string
	{
		$privilege = (string) self::privilegeOf($tool);
		$label     = self::PRIVILEGES[$privilege] ?? $privilege;

		if (!self::switchedOn($privilege)) {
			$offAt = RestrictedTimer::offAt(ComponentHelper::getParams('com_csmcpforj')->toArray(), $privilege);
			$when  = $offAt > 0 ? ' It switched itself off at ' . gmdate('Y-m-d H:i', $offAt) . ' UTC, when its time was up.' : '';

			return 'Refused: ' . $tool->getName() . ' is a restricted tool and "' . $label . '" is switched off on this site.' . $when . ' '
				. 'A Super User must switch it on in Components → MCP for J → Options → Restricted tools (and switch it off '
				. 'again afterwards). This cannot be enabled by the AI: tell the user.';
		}

		return 'Refused: ' . $tool->getName() . ' is a restricted tool and your account lacks the "Use restricted tools" '
			. 'permission (Components → MCP for J → Options → Permissions). This cannot be granted by the AI: tell the user.';
	}

	/** The tools/list description, so the app can explain why the tool won't run. */
	public static function describe(ToolInterface $tool, string $description): string
	{
		$privilege = self::privilegeOf($tool);

		if ($privilege === null || self::switchedOn($privilege) || self::finishesStartedWork($tool)) {
			return $description;
		}

		return '[RESTRICTED, switched off on this site: a Super User must switch on "' . (self::PRIVILEGES[$privilege] ?? $privilege)
			. '" in MCP for J → Options → Restricted tools] ' . $description;
	}
}
