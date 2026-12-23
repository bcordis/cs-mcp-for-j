<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Log;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Utilities\IpHelper;

/**
 * The MCP for Joomla activity log: one row per event in #__csmcpforj_log,
 * shown under Components → MCP for Joomla → Logs.
 *
 * Added in 2.9.0 after Stefan Gagner's OAuth test failed with a bare
 * "server_error" and nothing anywhere on the site said why. Every OAuth step,
 * every token rejection (with the real reason), and every MCP tool call now
 * leaves a row, so "what just happened?" is answered from the admin instead
 * of the server's PHP error log.
 *
 * Rules every caller can rely on:
 *   - Logging never throws and never changes the outcome of a request. If the
 *     table is missing or the database refuses the write, the entry goes to
 *     PHP's error_log instead, and further writes in this request are skipped.
 *   - Callers never pass tokens, codes, client secrets or PKCE verifiers.
 *   - What an AI app sends to a tool, and what the tool answers, is private
 *     unless known to be harmless (see CallPrivacy). While a call runs, an
 *     entry is stored as written only when its writer says it holds no
 *     private text ('no_private_text' => true in the context); any other is
 *     stored without its text. Options → Logging can store text, for a while.
 *
 * Status values: success, info, warning, error. Sources: oauth (the
 * authorization server), auth (credentials arriving at the MCP endpoint),
 * mcp (JSON-RPC traffic and tool calls).
 *
 * Anonymous entries (no signed-in user: discovery, registrations, refused
 * token requests, the 401 challenge, ...) can be caused by anyone, so they
 * must never crowd out the record of what signed-in accounts did:
 *   - at most ANON_PER_HOUR of them per event, status and address in an
 *     hour; the last one written says that further ones are not logged;
 *   - when the log is over MAX_ROWS, purge() removes the oldest anonymous
 *     info/success rows first, then the oldest anonymous warning/error rows,
 *     and only then the oldest rows of any kind, so the cap never removes an
 *     entry with a user on it while an anonymous one is left. An OAuth app
 *     on an entry doesn't make it signed in: anyone can register an app.
 *
 * A refused token is logged under the user it once belonged to, but whoever
 * holds it isn't signed in. Those entries have the same hourly limit (per
 * user too) and go right after the anonymous ones. The record of what was
 * done to the protections (AUDIT_EVENTS) is not pushed out by any number of
 * other entries: refused attempts go last of all, and changes that did happen
 * stay for the whole retention period. Attempts that changed nothing
 * (KEPT_EVENTS) have the hourly limit as well, or repeating one would push
 * out the rest.
 */
final class ActivityLog
{
	public const TABLE = '#__csmcpforj_log';

	public const STATUSES = ['success', 'info', 'warning', 'error'];
	public const SOURCES  = ['oauth', 'auth', 'mcp'];

	/** Hard cap on rows kept, whatever the retention setting. */
	private const MAX_ROWS = 20000;

	/** Roughly one write in this many also purges old rows. */
	private const PURGE_ONE_IN = 50;

	/** Anonymous entries kept per event, status and address in one hour. */
	public const ANON_PER_HOUR = 20;

	/** Refused credentials: a warning with one of these events. */
	private const CREDENTIAL_EVENTS = ['auth.token', 'oauth.token'];

	/** Attempts to change a protection that were refused: nothing changed, and anyone in the administrator can repeat them. */
	private const KEPT_EVENTS = ['auth.protection_kept', 'auth.pro_values_kept', 'protections.api_kept', 'restricted.api_kept'];

	/**
	 * What was done to MCP for J's protections, and with restricted tools: the
	 * audit trail. Only a Super User deletes these rows (LogsController), and
	 * the row cap takes only the refused attempts among them, last of all.
	 */
	public const AUDIT_EVENTS = [
		'auth.protection_changed', 'auth.protection_kept', 'auth.pro_values_kept', 'protections.api_kept', 'protections.api_refused',
		'restricted', 'restricted.api_kept', 'restricted.auto_off', 'restricted.clock_started', 'restricted.settings_changed', 'restricted.switched_on',
		'log.cleared', 'log.deleted', 'options.changed', 'global_config.changed',
	];

	/** The part of AUDIT_EVENTS where nothing changed: refused, or put back as it was. */
	private const ATTEMPT_EVENTS = [...self::KEPT_EVENTS, 'protections.api_refused'];

	/**
	 * Over MAX_ROWS, rows go in this order, oldest first (see ofKind()). The
	 * record of a change that did happen is in none of these: it stays until
	 * the retention period is over. Those that can be repeated over and over
	 * have a limit of their own (NEWEST_KEPT), so nobody can fill the table
	 * with them.
	 */
	private const EVICTION_ORDER = ['anonymous_info', 'anonymous_problem', 'refused_credential', 'ordinary', 'attempt'];

	/** Of these, the newest ones are kept when the log is full: uses of restricted tools, and settings changed by a tool. */
	private const NEWEST_KEPT = ['restricted' => 10000, 'options.changed' => 2000, 'global_config.changed' => 2000];

	public const THROTTLE_NOTE = ' (Limit reached: more entries like this from this address are not logged for the next hour.)';

	private const MAX_SUMMARY = 500;
	private const MAX_DETAILS = 65000;

	private static ?string $requestId = null;
	private static bool $broken = false;

	/** Merged into every entry written during this request (e.g. the OAuth app). */
	private static array $requestContext = [];

	/** Tools or prompts running, one inside the other. */
	private static int $inCall = 0;

	public static function success(string $source, string $event, string $summary, array $context = []): void
	{
		self::write('success', $source, $event, $summary, $context);
	}

	public static function info(string $source, string $event, string $summary, array $context = []): void
	{
		self::write('info', $source, $event, $summary, $context);
	}

	public static function warning(string $source, string $event, string $summary, array $context = []): void
	{
		self::write('warning', $source, $event, $summary, $context);
	}

	public static function error(string $source, string $event, string $summary, array $context = []): void
	{
		self::write('error', $source, $event, $summary, $context);
	}

	/** An error entry carrying the exception's class, message, location and trace. */
	public static function exception(string $source, string $event, \Throwable $e, array $context = []): void
	{
		// 'private' => true: outside a call, but the message can still hold what a person sent.
		if ((self::$inCall > 0 || !empty($context['private'])) && !self::keepsText()) {
			$where = CallPrivacy::exception($e, defined('JPATH_ROOT') ? JPATH_ROOT : '');

			if (empty($context['no_private_text'])) {
				$context['details'] = [];
				$context['subject'] = CallPrivacy::name((string) ($context['subject'] ?? ''));
			}

			$context['details'] = (is_array($context['details'] ?? null) ? $context['details'] : []) + ['exception' => $where];

			self::write('error', $source, $event, $where['class'] . ': ' . $where['reason'], ['no_private_text' => true] + $context);

			return;
		}

		$context['details'] = array_merge(
			is_array($context['details'] ?? null) ? $context['details'] : [],
			['exception' => self::describeThrowable($e)]
		);

		self::write('error', $source, $event, get_class($e) . ': ' . CallPrivacy::maskSecrets($e->getMessage()), $context);
	}

	/**
	 * Context that applies to every later entry in this request, e.g. which
	 * OAuth app a token belongs to once the system plugin has validated it.
	 */
	public static function setRequestContext(array $context): void
	{
		self::$requestContext = array_merge(self::$requestContext, $context);
	}

	/**
	 * A tool or prompt runs until endCall(). Entries written in between that
	 * don't say 'no_private_text' are stored without their text.
	 */
	public static function beginCall(): void
	{
		self::$inCall++;
	}

	public static function endCall(): void
	{
		self::$inCall = max(0, self::$inCall - 1);
	}

	/** Options → Logging → Tool call details: store text as well? Off by default. */
	public static function keepsText(): bool
	{
		try {
			return ComponentHelper::getParams('com_csmcpforj')->get('log_arguments', 'safe') === 'full';
		} catch (\Throwable $e) {
			return false;
		}
	}

	/** 'all' (default), 'problems' (warnings and errors only) or 'off'. */
	public static function level(): string
	{
		try {
			$level = (string) ComponentHelper::getParams('com_csmcpforj')->get('log_level', 'all');
		} catch (\Throwable $e) {
			$level = 'all';
		}

		return in_array($level, ['all', 'problems', 'off'], true) ? $level : 'all';
	}

	/**
	 * Copy of tool arguments with their text, for sites that chose to store it
	 * (keepsText()): secret-looking keys are masked, long strings shortened,
	 * deep or long structures cut off. The default is CallPrivacy::summarise().
	 */
	public static function redact(mixed $value, int $depth = 0): mixed
	{
		if (is_string($value)) {
			$value = CallPrivacy::maskSecrets($value);
			$len   = mb_strlen($value);

			return $len > 300 ? mb_substr($value, 0, 300) . '… (' . $len . ' chars)' : $value;
		}

		if (!is_array($value)) {
			return $value;
		}

		if ($depth >= 4) {
			return '[… nested ' . count($value) . ' items]';
		}

		$out = [];
		$i   = 0;

		foreach ($value as $key => $item) {
			if (++$i > 50) {
				$out['…'] = (count($value) - 50) . ' more items';
				break;
			}

			$out[$key] = (is_string($key) && self::isSecretKey($key)) || ($key === 'value' && self::namesSecret($value))
				? '[redacted]'
				: self::redact($item, $depth + 1);
		}

		return $out;
	}

	/** A key whose value is a credential (password, token, licence key, OAuth code, …). */
	public static function isSecretKey(string $key): bool
	{
		return preg_match('/pass(word|wd|phrase)?|pwd|secret|token|api[_-]?key|dlid|credential|private[_-]?key|download_url|download[_-]?key|extra[_-]?query|licen[cs]e|(^|[_-])auth([_-]|$)|auth_?code|authori[sz]ation|bearer|cookie|session|salt|^otp|_otp|otep|^code$/i', $key) === 1
			|| preg_match(CallPrivacy::SECRET_KEYS, $key) === 1;
	}

	/**
	 * A name/value pair whose name is secret-looking, such as
	 * {"name": "password", "value": "…"} or {"key": "api_key", "value": "…"}.
	 */
	private static function namesSecret(array $pair): bool
	{
		foreach (['name', 'key', 'field', 'param'] as $k) {
			if (isset($pair[$k]) && is_string($pair[$k]) && self::isSecretKey($pair[$k])) {
				return true;
			}
		}

		return false;
	}

	public static function describeThrowable(\Throwable $e): array
	{
		$root = defined('JPATH_ROOT') ? JPATH_ROOT : '';
		$rel  = static fn (string $path): string => $root !== '' && str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;

		$out = [
			'class'   => get_class($e),
			'message' => CallPrivacy::maskSecrets($e->getMessage()),
			'code'    => $e->getCode(),
			'at'      => $rel($e->getFile()) . ':' . $e->getLine(),
			'trace'   => mb_substr(str_replace($root, '', $e->getTraceAsString()), 0, 8000),
		];

		if ($e->getPrevious() !== null) {
			$out['previous'] = get_class($e->getPrevious()) . ': ' . CallPrivacy::maskSecrets($e->getPrevious()->getMessage())
				. ' at ' . $rel($e->getPrevious()->getFile()) . ':' . $e->getPrevious()->getLine();
		}

		return $out;
	}

	private static function write(string $status, string $source, string $event, string $summary, array $context): void
	{
		if (self::$broken) {
			return;
		}

		$level = self::level();

		if ($level === 'off' || ($level === 'problems' && !in_array($status, ['warning', 'error'], true))) {
			return;
		}

		$context = array_merge(self::$requestContext, $context);
		$details = $context['details'] ?? null;

		// MCP for J's own audit entries (who changed which protection) stay as they are.
		if (self::$inCall > 0 && empty($context['no_private_text']) && $source !== 'auth'
			&& !in_array($event, self::AUDIT_EVENTS, true) && !self::keepsText()) {
			$summary            = 'Entry written by a tool: ' . CallPrivacy::reason($summary);
			$details            = null;
			$context['subject'] = CallPrivacy::name((string) ($context['subject'] ?? ''));
		}

		if ($source === 'oauth' || $source === 'auth') {
			$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

			if ($ua !== '') {
				$details = (is_array($details) ? $details : ($details === null ? [] : ['note' => $details]))
					+ ['user_agent' => mb_substr($ua, 0, 200)];
			}
		}

		if (is_array($details)) {
			$details = json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
		}

		$row = (object) [
			'created'    => gmdate('Y-m-d H:i:s'),
			'status'     => $status,
			'source'     => substr($source, 0, 16),
			'event'      => substr($event, 0, 64),
			'subject'    => mb_substr((string) ($context['subject'] ?? ''), 0, 191),
			'summary'    => mb_substr($summary, 0, self::MAX_SUMMARY),
			'details'    => $details === null ? '' : mb_substr((string) $details, 0, self::MAX_DETAILS),
			'user_id'    => (int) ($context['user_id'] ?? 0),
			'client_id'  => substr((string) ($context['client_id'] ?? ''), 0, 64),
			'ip'         => self::ip(),
			'request_id' => self::requestId(),
			'elapsed_ms' => isset($context['elapsed_ms']) ? (int) $context['elapsed_ms'] : null,
		];

		try {
			$db = Factory::getContainer()->get(DatabaseInterface::class);

			if (self::hasHourlyLimit($row)) {
				$verdict = self::throttle(self::recentLikeIt($db, $row), self::ANON_PER_HOUR);

				if ($verdict === 'skip') {
					return;
				}

				if ($verdict === 'last') {
					$row->summary = mb_substr($row->summary, 0, self::MAX_SUMMARY - mb_strlen(self::THROTTLE_NOTE)) . self::THROTTLE_NOTE;
				}
			}

			// $row is a variable on purpose: insertObject() takes it by
			// reference, and a cast literal there is a fatal Error in PHP 8
			// (the 2.9.0 OAuth bug this log was built to expose).
			$db->insertObject(self::TABLE, $row);

			if (random_int(1, self::PURGE_ONE_IN) === 1) {
				self::purge($db);
			}
		} catch (\Throwable $e) {
			self::$broken = true;
			error_log('[MCP for J] ' . strtoupper($status) . ' ' . $event . ': ' . $summary
				. ' (activity log unavailable: ' . $e->getMessage() . ')');
		}
	}

	/** An entry with no signed-in user on it: anyone can cause one (an app's id alone doesn't count, as anyone may register an app). */
	public static function isAnonymous(object $row): bool
	{
		return (int) ($row->user_id ?? 0) === 0;
	}

	/** Entries someone can cause as often as they like, without anything having happened. */
	public static function hasHourlyLimit(object $row): bool
	{
		return self::isAnonymous($row) || self::isRefusedCredential($row) || \in_array($row->event ?? '', self::KEPT_EVENTS, true);
	}

	/** A token or renewal that was refused: whoever sent it isn't signed in, whatever user is on the entry. */
	public static function isRefusedCredential(object $row): bool
	{
		return ($row->status ?? '') === 'warning' && \in_array($row->event ?? '', self::CREDENTIAL_EVENTS, true);
	}

	/**
	 * What to do with an entry that has an hourly limit, given how many like it ($recent)
	 * were written in the last hour: 'write', 'last' (write it, saying the
	 * limit is reached) or 'skip'.
	 */
	public static function throttle(int $recent, int $limit): string
	{
		if ($recent < $limit - 1) {
			return 'write';
		}

		return $recent === $limit - 1 ? 'last' : 'skip';
	}

	/**
	 * Entries with this row's event, status, address and user in the last hour
	 * (counted up to ANON_PER_HOUR). For a refused change by a signed-in user
	 * the address doesn't count: one account can come from many.
	 */
	private static function recentLikeIt(DatabaseInterface $db, object $row): int
	{
		$query = $db->getQuery(true)
			->select($db->quoteName('id'))
			->from($db->quoteName(self::TABLE))
			->where($db->quoteName('created') . ' >= ' . $db->quote(gmdate('Y-m-d H:i:s', time() - 3600)))
			->where($db->quoteName('event') . ' = ' . $db->quote($row->event))
			->where($db->quoteName('status') . ' = ' . $db->quote($row->status))
			->where($db->quoteName('user_id') . ' = ' . (int) $row->user_id)
			->setLimit(self::ANON_PER_HOUR);

		if (self::isAnonymous($row) || !\in_array($row->event, self::KEPT_EVENTS, true)) {
			$query->where($db->quoteName('ip') . ' = ' . $db->quote($row->ip));
		}

		return \count($db->setQuery($query)->loadColumn() ?: []);
	}

	/**
	 * Delete rows past the retention period, then, while the log is over
	 * MAX_ROWS, the oldest rows in EVICTION_ORDER: anonymous ones first.
	 */
	public static function purge(?DatabaseInterface $db = null): void
	{
		$db ??= Factory::getContainer()->get(DatabaseInterface::class);

		$days = (int) ComponentHelper::getParams('com_csmcpforj')->get('log_retention_days', 30);
		$days = max(1, min($days, 365));

		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName(self::TABLE))
				->where($db->quoteName('created') . ' < ' . $db->quote(gmdate('Y-m-d H:i:s', time() - $days * 86400)))
		)->execute();

		$excess = static fn (): int => (int) $db->setQuery(
			$db->getQuery(true)
				->select('COUNT(*)')
				->from($db->quoteName(self::TABLE))
		)->loadResult() - self::MAX_ROWS;

		if ($excess() <= 0) {
			return;
		}

		// A restricted tool can be used, and a setting changed back and forth,
		// over and over: only the newest entries keep their place in a full log.
		foreach (self::NEWEST_KEPT as $event => $keep) {
			$ofEvent  = $db->quoteName('event') . ' = ' . $db->quote($event);
			$lastKept = (int) $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName('id'))
					->from($db->quoteName(self::TABLE))
					->where($ofEvent)
					->order($db->quoteName('id') . ' DESC')
					->setLimit(1, $keep)
			)->loadResult();

			if ($lastKept > 0) {
				$db->setQuery(
					$db->getQuery(true)
						->delete($db->quoteName(self::TABLE))
						->where($ofEvent)
						->where($db->quoteName('id') . ' <= ' . $lastKept)
				)->execute();
			}
		}

		foreach (self::EVICTION_ORDER as $kind) {
			$over = $excess();

			if ($over <= 0) {
				return;
			}

			// Only rows of this kind.
			$list   = static fn (array $values): string => '(' . implode(',', array_map([$db, 'quote'], $values)) . ')';
			$ofKind = static function ($query) use ($db, $kind, $list) {
				// The audit trail is left out of every kind but its own: an entry
				// written with no user on it (a switch that went off by itself) too.
				if ($kind !== 'attempt') {
					$query->where($db->quoteName('event') . ' NOT IN ' . $list(self::AUDIT_EVENTS));
				}

				return match ($kind) {
					'anonymous_info' => $query->where($db->quoteName('user_id') . ' = 0')
						->where($db->quoteName('status') . ' IN ' . $list(['info', 'success'])),
					'anonymous_problem' => $query->where($db->quoteName('user_id') . ' = 0')
						->where($db->quoteName('status') . ' IN ' . $list(['warning', 'error'])),
					'refused_credential' => $query->where($db->quoteName('status') . ' = ' . $db->quote('warning'))
						->where($db->quoteName('event') . ' IN ' . $list(self::CREDENTIAL_EVENTS)),
					'ordinary' => $query,
					'attempt' => $query->where($db->quoteName('event') . ' IN ' . $list(self::ATTEMPT_EVENTS)),
				};
			};

			// The newest row that has to go: the $excess-th oldest of this kind,
			// or the newest of this kind when there are fewer.
			$cutoff = (int) $db->setQuery(
				$ofKind($db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName(self::TABLE)))
					->order($db->quoteName('id') . ' ASC')
					->setLimit(1, $over - 1)
			)->loadResult();

			if ($cutoff === 0) {
				$cutoff = (int) $db->setQuery(
					$ofKind($db->getQuery(true)->select('MAX(' . $db->quoteName('id') . ')')->from($db->quoteName(self::TABLE)))
				)->loadResult();
			}

			if ($cutoff > 0) {
				$db->setQuery(
					$ofKind($db->getQuery(true)->delete($db->quoteName(self::TABLE)))
						->where($db->quoteName('id') . ' <= ' . $cutoff)
				)->execute();
			}
		}
	}

	public static function ensureSchema(DatabaseInterface $db): void
	{
		if (stripos($db->getServerType(), 'mysql') === false) {
			// Same as the OAuth tables: MySQL/MariaDB DDL only. On PostgreSQL
			// write() falls back to PHP's error_log.
			return;
		}

		$db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName(self::TABLE) . ' (
			`id` int unsigned NOT NULL AUTO_INCREMENT,
			`created` datetime NOT NULL,
			`status` varchar(10) NOT NULL,
			`source` varchar(16) NOT NULL,
			`event` varchar(64) NOT NULL,
			`subject` varchar(191) NOT NULL DEFAULT \'\',
			`summary` varchar(500) NOT NULL DEFAULT \'\',
			`details` mediumtext NOT NULL,
			`user_id` int NOT NULL DEFAULT 0,
			`client_id` varchar(64) NOT NULL DEFAULT \'\',
			`ip` varchar(45) NOT NULL DEFAULT \'\',
			`request_id` varchar(16) NOT NULL DEFAULT \'\',
			`elapsed_ms` int NULL DEFAULT NULL,
			PRIMARY KEY (`id`),
			KEY `idx_created` (`created`),
			KEY `idx_status` (`status`, `created`),
			KEY `idx_source` (`source`, `created`),
			KEY `idx_request` (`request_id`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
	}

	public static function dropSchema(DatabaseInterface $db): void
	{
		$db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName(self::TABLE))->execute();
	}

	private static function requestId(): string
	{
		return self::$requestId ??= bin2hex(random_bytes(6));
	}

	private static function ip(): string
	{
		try {
			return substr((string) IpHelper::getIp(), 0, 45);
		} catch (\Throwable $e) {
			return '';
		}
	}
}
