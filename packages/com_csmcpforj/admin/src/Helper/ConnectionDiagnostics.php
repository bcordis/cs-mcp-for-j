<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
use Cybersalt\Component\Csmcpforj\Administrator\OAuth\OAuthServer;
use Cybersalt\Component\Csmcpforj\Administrator\OAuth\RefreshRetry;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Connection diagnostics (2.19.0): why does a connection to an AI app stop
 * working "at some point"?
 *
 * Field report, 21 Dec 2026: OAuth "breaks or refuses to work at some
 * point", and API-key connections drop too. Every cause seen so far leaves a
 * trace somewhere (the activity log, the token table, the host's handling of
 * the Authorization header, the site address) but no single place showed them
 * together. gather() collects those facts, read-only; findings() turns them
 * into plain-language findings; report() makes a text a site owner can send
 * to support. Nothing secret is shown or reported: no tokens, hashes, secrets,
 * codes or e-mail addresses, and the report shortens user names.
 *
 * findings(), report(), classify() and connectionStatus() take plain arrays
 * and have no Joomla dependency: tests/oauth-diagnostics-test.php runs them
 * with plain PHP.
 */
final class ConnectionDiagnostics
{
	/** Days of activity log the counts cover. */
	public const DAYS = 7;

	/** Newest problems listed on the page. */
	private const PROBLEM_ROWS = 30;

	/** Connections (app + user) listed. */
	private const CONNECTION_ROWS = 50;

	/** Clock difference between PHP and the database worth a warning, in seconds. */
	public const CLOCK_WARN_SECONDS = 120;

	/**
	 * Log patterns counted, by kind: [source, event, status or '', LIKE pattern on summary or ''].
	 * The summaries are MCP for J's own wording (OAuthServer, the system plugin).
	 */
	public const PATTERNS = [
		'signins'          => ['oauth', 'oauth.token', 'success', 'Issued access and refresh tokens%'],
		'renewals'         => ['oauth', 'oauth.token', 'success', 'Renewed tokens for%'],
		'refresh_retry'    => ['oauth', 'oauth.token', 'warning', '%the app sent the same renewal twice%'],
		'refresh_reuse'    => ['oauth', 'oauth.token', 'warning', '%Refresh token was already used%'],
		'refresh_expired'  => ['oauth', 'oauth.token', 'warning', '%refresh token expired%'],
		'refresh_user'     => ['oauth', 'oauth.token', 'warning', '%refresh refused,%'],
		'invalid_client'   => ['oauth', 'oauth.token', 'warning', '%(invalid_client)%'],
		'token_refused'    => ['auth', 'auth.token', 'warning', ''],
		'token_expired'    => ['auth', 'auth.token', 'warning', '%access token expired%'],
		'token_address'    => ['auth', 'auth.token', 'warning', '%site URL changed%'],
		'no_credentials'   => ['auth', 'auth.challenge', '', ''],
		'password_revoked' => ['oauth', 'oauth.revoke', '', '%password%'],
		'server_errors'    => ['oauth', '', 'error', ''],
	];

	// ------------------------------------------------------------------
	// Gathering (Joomla)
	// ------------------------------------------------------------------

	/**
	 * Everything the page and the report show. Read-only. $headerCheck is the
	 * result of FirewallHelper::authHeaderProbe() when the owner ran it.
	 */
	public static function gather(?array $headerCheck = null): array
	{
		$app    = Factory::getApplication();
		$params = ComponentHelper::getParams('com_csmcpforj');
		$db     = Factory::getContainer()->get(DatabaseInterface::class);

		$facts = [
			'generated_utc' => gmdate('Y-m-d H:i:s'),
			'versions'      => [
				'mcp_for_j' => self::extensionVersion($db, 'pkg_csmcpforj'),
				'joomla'    => \defined('JVERSION') ? JVERSION : '',
				'php'       => PHP_VERSION,
				'php_sapi'  => PHP_SAPI,
				'server'    => mb_substr((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 0, 80),
				'database'  => $db->getServerType() . ' ' . $db->getVersion(),
			],
			'settings'      => [
				'oauth_enabled'   => OAuthServer::isEnabled(),
				'access_ttl'      => max(300, min((int) $params->get('oauth_access_ttl', 3600), 86400)),
				'refresh_days'    => max(1, min((int) $params->get('oauth_refresh_days', 30), 365)),
				'log_level'       => ActivityLog::level(),
				'site_url'        => OAuthServer::issuer(),
				'mcp_url'         => OAuthServer::resourceUrl(),
				'live_site'       => (string) $app->get('live_site', '') !== '',
				'sef_rewrite'     => (int) $app->get('sef_rewrite', 0) === 1,
				'retry_grace_s'   => RefreshRetry::GRACE_SECONDS,
			],
			'htaccess'      => self::htaccess(),
			'clock_skew_s'  => self::clockSkew($db),
			'firewalls'     => OAuthDiagnostics::firewallNames(),
			'super_login_blocked' => FirewallHelper::superUserLoginForbidden(),
			'unclaimed'     => count(OAuthDiagnostics::unclaimedAuthorizations(self::DAYS)),
			'counts'        => [],
			'connections'   => [],
			'addresses'     => [],
			'problems'      => [],
			'header_check'  => $headerCheck,
		];

		try {
			$facts['counts']   = self::counts($db);
			$facts['problems'] = self::problems($db);
		} catch (\Throwable $e) {
			// No log table (PostgreSQL, postflight not run): nothing to count.
		}

		try {
			$facts['connections'] = self::connections($db);
			$facts['addresses']   = self::tokenAddresses($db);
		} catch (\Throwable $e) {
			// No OAuth tables: nothing connected.
		}

		return $facts;
	}

	private static function extensionVersion(DatabaseInterface $db, string $element): string
	{
		try {
			$cache = (string) $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName('manifest_cache'))
					->from($db->quoteName('#__extensions'))
					->where($db->quoteName('element') . ' = :el')
					->bind(':el', $element)
			)->loadResult();

			return (string) (json_decode($cache, true)['version'] ?? '');
		} catch (\Throwable $e) {
			return '';
		}
	}

	/** Is there a .htaccess, and does it pass the Authorization header on (Joomla's htaccess.txt does)? */
	private static function htaccess(): array
	{
		$file = JPATH_ROOT . '/.htaccess';

		if (!is_file($file) || !is_readable($file)) {
			return ['exists' => false, 'auth_rule' => false];
		}

		$text = (string) @file_get_contents($file, false, null, 0, 200000);

		return ['exists' => true, 'auth_rule' => self::htaccessPassesAuth($text)];
	}

	/** A rule copying the Authorization header into the environment, outside a comment. */
	public static function htaccessPassesAuth(string $text): bool
	{
		foreach (preg_split('/\R/', $text) ?: [] as $line) {
			$line = trim($line);

			if ($line === '' || $line[0] === '#') {
				continue;
			}

			if (stripos($line, 'HTTP_AUTHORIZATION') !== false || stripos($line, 'CGIPassAuth') !== false) {
				return true;
			}
		}

		return false;
	}

	/** PHP's clock minus the database's, in seconds; null when unknown. */
	private static function clockSkew(DatabaseInterface $db): ?int
	{
		if (stripos($db->getServerType(), 'mysql') === false) {
			return null;
		}

		try {
			$dbNow = strtotime((string) $db->setQuery('SELECT UTC_TIMESTAMP()')->loadResult() . ' UTC');

			return $dbNow === false ? null : time() - $dbNow;
		} catch (\Throwable $e) {
			return null;
		}
	}

	/** @return array<string,int> per PATTERNS kind, over the last DAYS days */
	private static function counts(DatabaseInterface $db): array
	{
		$since = gmdate('Y-m-d H:i:s', time() - self::DAYS * 86400);
		$out   = [];

		foreach (self::PATTERNS as $kind => [$source, $event, $status, $like]) {
			$q = $db->getQuery(true)
				->select('COUNT(*)')
				->from($db->quoteName(ActivityLog::TABLE))
				->where($db->quoteName('source') . ' = :src')
				->where($db->quoteName('created') . ' >= :since')
				->bind(':src', $source)
				->bind(':since', $since);

			if ($event !== '') {
				$q->where($db->quoteName('event') . ' = :ev')->bind(':ev', $event);
			}

			if ($status !== '') {
				$q->where($db->quoteName('status') . ' = :st')->bind(':st', $status);
			}

			if ($like !== '') {
				$q->where($db->quoteName('summary') . ' LIKE :lk')->bind(':lk', $like);
			}

			$out[$kind] = (int) $db->setQuery($q)->loadResult();
		}

		return $out;
	}

	/** The newest OAuth and credential problems (warnings and errors). */
	private static function problems(DatabaseInterface $db): array
	{
		$sources  = ['oauth', 'auth'];
		$statuses = ['warning', 'error'];

		$rows = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['a.id', 'a.created', 'a.status', 'a.source', 'a.event', 'a.subject', 'a.summary', 'a.user_id', 'a.request_id', 'u.username']))
				->from($db->quoteName(ActivityLog::TABLE, 'a'))
				->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('a.user_id'))
				->whereIn($db->quoteName('a.source'), $sources, ParameterType::STRING)
				->whereNotIn($db->quoteName('a.event'), ActivityLog::AUDIT_EVENTS, ParameterType::STRING)
				->whereIn($db->quoteName('a.status'), $statuses, ParameterType::STRING)
				->where($db->quoteName('a.created') . ' >= ' . $db->quote(gmdate('Y-m-d H:i:s', time() - self::DAYS * 86400)))
				->order($db->quoteName('a.id') . ' DESC'),
			0,
			self::PROBLEM_ROWS
		)->loadAssocList() ?: [];

		foreach ($rows as &$row) {
			$row['kind'] = self::classify($row);
		}

		return $rows;
	}

	/** One row per app + user: what the token table says about the connection. */
	private static function connections(DatabaseInterface $db): array
	{
		$rows = $db->setQuery(
			$db->getQuery(true)
				->select([
					$db->quoteName('t.client_id'),
					$db->quoteName('t.user_id'),
					$db->quoteName('c.client_name'),
					$db->quoteName('c.revoked', 'client_revoked'),
					$db->quoteName('c.auth_method'),
					$db->quoteName('u.username'),
					'MIN(' . $db->quoteName('t.created') . ') AS ' . $db->quoteName('first_seen'),
					'MAX(' . $db->quoteName('t.created') . ') AS ' . $db->quoteName('last_issued'),
					'MAX(' . $db->quoteName('t.last_used') . ') AS ' . $db->quoteName('last_used'),
					'MAX(CASE WHEN ' . $db->quoteName('t.token_type') . " = 'access' AND " . $db->quoteName('t.revoked') . ' = 0 THEN ' . $db->quoteName('t.expires') . ' END) AS ' . $db->quoteName('access_until'),
					'MAX(CASE WHEN ' . $db->quoteName('t.token_type') . " = 'refresh' AND " . $db->quoteName('t.revoked') . ' = 0 THEN ' . $db->quoteName('t.expires') . ' END) AS ' . $db->quoteName('refresh_until'),
					'SUM(CASE WHEN ' . $db->quoteName('t.token_type') . " = 'refresh' THEN 1 ELSE 0 END) AS " . $db->quoteName('refresh_count'),
					'COUNT(DISTINCT ' . $db->quoteName('t.family') . ') AS ' . $db->quoteName('signins'),
				])
				->from($db->quoteName('#__csmcpforj_oauth_tokens', 't'))
				->join('INNER', $db->quoteName('#__csmcpforj_oauth_clients', 'c') . ' ON ' . $db->quoteName('c.client_id') . ' = ' . $db->quoteName('t.client_id'))
				->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('t.user_id'))
				->group([$db->quoteName('t.client_id'), $db->quoteName('t.user_id'), $db->quoteName('c.client_name'), $db->quoteName('c.revoked'), $db->quoteName('c.auth_method'), $db->quoteName('u.username')])
				->order($db->quoteName('last_issued') . ' DESC'),
			0,
			self::CONNECTION_ROWS
		)->loadAssocList() ?: [];

		$now = time();

		foreach ($rows as &$row) {
			$row['status']   = self::connectionStatus($row, $now);
			$row['renewals'] = max(0, (int) $row['refresh_count'] - (int) $row['signins']);
		}

		return $rows;
	}

	/** Site addresses the unexpired tokens were issued for, with counts. */
	private static function tokenAddresses(DatabaseInterface $db): array
	{
		return $db->setQuery(
			$db->getQuery(true)
				->select([$db->quoteName('resource'), 'COUNT(*) AS ' . $db->quoteName('tokens')])
				->from($db->quoteName('#__csmcpforj_oauth_tokens'))
				->where($db->quoteName('revoked') . ' = 0')
				->where($db->quoteName('expires') . ' > ' . $db->quote(gmdate('Y-m-d H:i:s')))
				->group($db->quoteName('resource'))
		)->loadAssocList() ?: [];
	}

	// ------------------------------------------------------------------
	// Analysis (plain PHP)
	// ------------------------------------------------------------------

	/** Which PATTERNS kind a log row is ('' when none, 'token_refused' for other refusals at the endpoint). */
	public static function classify(array $row): string
	{
		$summary = (string) ($row['summary'] ?? '');

		foreach (self::PATTERNS as $kind => [$source, $event, $status, $like]) {
			if (in_array($kind, ['signins', 'renewals', 'token_refused'], true)) {
				continue;
			}

			if (($row['source'] ?? '') !== $source
				|| ($event !== '' && ($row['event'] ?? '') !== $event)
				|| ($status !== '' && ($row['status'] ?? '') !== $status)) {
				continue;
			}

			if ($like === '' || self::likeMatches($like, $summary)) {
				return $kind;
			}
		}

		return ($row['source'] ?? '') === 'auth' && ($row['event'] ?? '') === 'auth.token' ? 'token_refused' : '';
	}

	/** SQL LIKE with % only, case-insensitive (the columns use a _ci collation). */
	public static function likeMatches(string $like, string $text): bool
	{
		$regex = '/^' . implode('.*', array_map(static fn (string $p): string => preg_quote($p, '/'), explode('%', $like))) . '$/is';

		return (bool) preg_match($regex, $text);
	}

	/**
	 * 'disconnected' (app revoked on the Dashboard), 'active' (access token
	 * valid now), 'renewable' (access token ran out, refresh token still
	 * valid: the app renews on its next call) or 'ended' (needs a new sign-in).
	 */
	public static function connectionStatus(array $row, int $now): string
	{
		if ((int) ($row['client_revoked'] ?? 0) === 1) {
			return 'disconnected';
		}

		$until = static fn (?string $utc): int => $utc ? (int) strtotime($utc . ' UTC') : 0;

		if ($until($row['refresh_until'] ?? null) <= $now) {
			return $until($row['access_until'] ?? null) > $now ? 'active' : 'ended';
		}

		return $until($row['access_until'] ?? null) > $now ? 'active' : 'renewable';
	}

	/**
	 * Plain-language findings, most serious first.
	 *
	 * @return array<int, array{level: string, key: string, args: array<int, string|int>, count?: int, then?: array{key: string, args: array<int, string|int>, count?: int}}>
	 *         level: danger, warning, info or ok; key: a language key suffix
	 *         (COM_CSMCPFORJ_DIAG_FINDING_<key>); args: its sprintf arguments;
	 *         count: which argument picks the plural form (see findingText());
	 *         then: a second sentence with a number of its own (see sentences()).
	 */
	public static function findings(array $facts): array
	{
		$s      = $facts['settings'] ?? [];
		$c      = $facts['counts'] ?? [];
		$n      = static fn (string $k): int => (int) ($c[$k] ?? 0);
		$out    = [];
		$add    = static function (string $level, string $key, array $args = [], ?int $count = null, array $then = []) use (&$out): void {
			$out[] = ['level' => $level, 'key' => $key, 'args' => $args] + ($count === null ? [] : ['count' => $count]) + ($then === [] ? [] : ['then' => $then]);
		};
		$header = $facts['header_check']['verdict'] ?? null;

		if ($header === 'missing') {
			$add('danger', 'HEADER_MISSING');
		} elseif ($header === 'changed') {
			$add('danger', 'HEADER_CHANGED');
		} elseif ($header === 'unexpected' || $header === 'unreachable') {
			$add('warning', 'HEADER_UNKNOWN');
		}

		$ht   = $facts['htaccess'] ?? [];
		$sapi = (string) ($facts['versions']['php_sapi'] ?? '');

		if (!empty($ht['exists']) && empty($ht['auth_rule']) && $header !== 'ok') {
			$add('warning', 'HTACCESS_NO_RULE');
		}

		if ($n('refresh_reuse') > 0) {
			$add('warning', 'REFRESH_REUSE', [$n('refresh_reuse'), RefreshRetry::GRACE_SECONDS], 0);
		}

		if ($n('token_address') > 0) {
			$add('warning', 'ADDRESS_REFUSED', [$n('token_address'), (string) ($s['mcp_url'] ?? '')], 0);
		}

		$others = array_values(array_filter(
			array_map(static fn (array $a): string => (string) ($a['resource'] ?? ''), $facts['addresses'] ?? []),
			static fn (string $r): bool => $r !== '' && isset($s['mcp_url']) && !OAuthServer::resourceMatches($r, (string) $s['mcp_url'])
		));

		if ($others !== []) {
			$add('warning', 'ADDRESS_OTHER', [implode(', ', $others), (string) ($s['mcp_url'] ?? '')]);
		}

		if (empty($s['live_site']) && ($others !== [] || $n('token_address') > 0)) {
			$add('info', 'LIVE_SITE');
		}

		$skew = $facts['clock_skew_s'] ?? null;

		if ($skew !== null && abs((int) $skew) > self::CLOCK_WARN_SECONDS) {
			$add('warning', 'CLOCK', [abs((int) $skew)], 0);
		}

		if ($n('server_errors') > 0) {
			$add('warning', 'SERVER_ERRORS', [$n('server_errors')], 0);
		}

		if ((int) ($facts['unclaimed'] ?? 0) > 0) {
			$add('warning', 'UNCLAIMED', [(int) $facts['unclaimed']], 0);
		}

		// Many calls without credentials while apps hold valid tokens: the
		// header is likely dropped on some requests (a cache or WAF in front).
		$connected = count(array_filter($facts['connections'] ?? [], static fn (array $r): bool => in_array($r['status'] ?? '', ['active', 'renewable'], true)));

		if ($n('no_credentials') > max(10, 3 * ($n('signins') + $n('renewals'))) && $connected > 0 && $header !== 'missing') {
			$add('warning', 'NO_CREDENTIALS', [$n('no_credentials')]);
		}

		if ($n('refresh_retry') > 0) {
			$add('info', 'REFRESH_RETRY', [$n('refresh_retry')], 0);
		}

		if ($n('refresh_expired') > 0) {
			$add('info', 'REFRESH_EXPIRED', [$n('refresh_expired')], 0, ['key' => 'REFRESH_LIFETIME', 'args' => [(int) ($s['refresh_days'] ?? 30)], 'count' => 0]);
		}

		if ($n('refresh_user') + $n('password_revoked') > 0) {
			$add('info', 'USER_CHANGED', [$n('refresh_user') + $n('password_revoked')], 0);
		}

		if ($n('invalid_client') > 0) {
			$add('info', 'INVALID_CLIENT', [$n('invalid_client')], 0);
		}

		if (!empty($s['oauth_enabled']) && !empty($facts['super_login_blocked'])) {
			$add('warning', 'SUPERLOGIN');
		}

		if ((string) ($facts['firewalls'] ?? '') !== '') {
			$add('info', 'FIREWALLS', [(string) $facts['firewalls']]);
		}

		if (($s['log_level'] ?? 'all') === 'off') {
			$add('warning', 'LOG_OFF');
		} elseif (($s['log_level'] ?? 'all') === 'problems') {
			$add('info', 'LOG_PROBLEMS');
		}

		if (empty($s['oauth_enabled'])) {
			$add('info', 'OAUTH_OFF');
		}

		if ($header === null) {
			$add('info', 'HEADER_NOT_RUN');
		}

		if (!array_filter($out, static fn (array $f): bool => in_array($f['level'], ['danger', 'warning'], true))) {
			array_unshift($out, ['level' => 'ok', 'key' => 'ALL_GOOD', 'args' => []]);
		}

		$rank = ['danger' => 0, 'warning' => 1, 'ok' => 2, 'info' => 3];
		usort($out, static fn (array $a, array $b): int => $rank[$a['level']] <=> $rank[$b['level']]);

		return $out;
	}

	/**
	 * The key Text::plural() would pick for $n: KEY_<n> (not for 1), then each
	 * of the language's plural suffixes (its localise.php getPluralSuffixes(),
	 * e.g. ONE/1, FEW, OTHER/MORE; Russian 1/2/MORE), else KEY itself. Same
	 * order as Joomla 5's Text::plural(), which can only count its first
	 * argument; findings may count another one.
	 */
	public static function pluralKey(string $key, int $n, array $suffixes, callable $hasKey): string
	{
		if ($n != 1) {
			array_unshift($suffixes, $n);
		}

		foreach ($suffixes as $suffix) {
			if ($hasKey($key . '_' . $suffix)) {
				return $key . '_' . $suffix;
			}
		}

		return $key;
	}

	/** Text::sprintf() for a finding, in the plural form its count argument needs. */
	public static function findingText(string $key, array $args, ?int $count = null): string
	{
		$key = 'COM_CSMCPFORJ_DIAG_FINDING_' . $key;

		if ($count !== null && isset($args[$count])) {
			$lang = Factory::getLanguage();
			$n    = abs((int) $args[$count]);
			$key  = self::pluralKey($key, $n, $lang->getPluralSuffixes($n), [$lang, 'hasKey']);
		}

		return Text::sprintf($key, ...$args);
	}

	/**
	 * The whole text of a finding: its sentence, and the second one when it has
	 * a number of its own. $text renders one sentence (see findingText()).
	 */
	public static function sentences(array $finding, callable $text): string
	{
		$out = $text($finding['key'], $finding['args'], $finding['count'] ?? null);

		if (isset($finding['then'])) {
			$out .= ' ' . $text($finding['then']['key'], $finding['then']['args'], $finding['then']['count'] ?? null);
		}

		return $out;
	}

	/** "jo***" for "jonathan": enough to tell accounts apart in a report sent to someone else. */
	public static function maskName(string $name): string
	{
		$name = trim($name);

		if ($name === '') {
			return '?';
		}

		return mb_substr($name, 0, min(2, max(1, mb_strlen($name) - 1))) . '***';
	}

	/**
	 * The plain-text report for support. $text renders a finding (the page
	 * passes findingText()); the default prints the key and its arguments.
	 */
	public static function report(array $facts, array $findings, ?callable $text = null): string
	{
		$text ??= static fn (string $key, array $args, ?int $count = null): string => $key . ($args ? ' (' . implode(', ', $args) . ')' : '');
		$v      = $facts['versions'] ?? [];
		$s      = $facts['settings'] ?? [];
		$yn     = static fn ($b): string => $b ? 'yes' : 'no';
		$lines  = [];

		$lines[] = 'MCP for J connection diagnostics, ' . ($facts['generated_utc'] ?? '') . ' UTC';
		$lines[] = 'Site: ' . ($s['site_url'] ?? '') . '   MCP endpoint: ' . ($s['mcp_url'] ?? '');
		$lines[] = 'Versions: MCP for J ' . ($v['mcp_for_j'] ?? '?') . ', Joomla ' . ($v['joomla'] ?? '?') . ', PHP ' . ($v['php'] ?? '?') . ' (' . ($v['php_sapi'] ?? '?') . '), ' . ($v['server'] ?? '') . ', ' . ($v['database'] ?? '');
		$lines[] = 'Settings: OAuth ' . (!empty($s['oauth_enabled']) ? 'on' : 'off') . ', access token ' . ($s['access_ttl'] ?? '?') . ' s, refresh token ' . ($s['refresh_days'] ?? '?') . ((int) ($s['refresh_days'] ?? 0) === 1 ? ' day' : ' days') . ', log level ' . ($s['log_level'] ?? '?')
			. ', Live Site set ' . $yn(!empty($s['live_site'])) . ', URL rewriting ' . $yn(!empty($s['sef_rewrite']));
		$lines[] = '.htaccess: ' . (!empty($facts['htaccess']['exists']) ? 'present, passes Authorization ' . $yn(!empty($facts['htaccess']['auth_rule'])) : 'none');
		$lines[] = 'Clock (PHP minus database): ' . (($facts['clock_skew_s'] ?? null) === null ? 'unknown' : $facts['clock_skew_s'] . ' s');
		$lines[] = 'Firewall extensions: ' . (($facts['firewalls'] ?? '') !== '' ? $facts['firewalls'] : 'none found')
			. (!empty($facts['super_login_blocked']) ? ' (Admin Tools forbids Super User login on the site)' : '');

		$hc      = $facts['header_check'] ?? null;
		$lines[] = 'Authorization header check: ' . ($hc === null ? 'not run' : ($hc['verdict'] ?? '?') . ' - ' . ($hc['detail'] ?? ''));

		$lines[] = '';
		$lines[] = 'Last ' . self::DAYS . ' days (activity log):';

		foreach ($facts['counts'] ?? [] as $kind => $count) {
			$lines[] = '  ' . str_pad($kind, 18) . ' ' . $count;
		}

		$lines[] = '';
		$lines[] = 'Findings:';

		foreach ($findings as $f) {
			$lines[] = '  [' . $f['level'] . '] ' . trim(strip_tags(self::sentences($f, $text)));
		}

		$lines[] = '';
		$lines[] = 'Connections (app / user / status / signed in / last issued / last used / access until / refresh until / renewals):';

		foreach ($facts['connections'] ?? [] as $r) {
			$lines[] = '  ' . implode(' / ', [
				mb_substr((string) ($r['client_name'] ?? ''), 0, 60),
				self::maskName((string) ($r['username'] ?? '')),
				$r['status'] ?? '',
				$r['first_seen'] ?? '',
				$r['last_issued'] ?? '',
				$r['last_used'] ?? '-',
				$r['access_until'] ?? '-',
				$r['refresh_until'] ?? '-',
				(int) ($r['renewals'] ?? 0),
			]);
		}

		$lines[] = '';
		$addresses = implode(', ', array_map(static fn (array $a): string => ($a['resource'] ?? '') . ' (' . ($a['tokens'] ?? 0) . ')', $facts['addresses'] ?? []));
		$lines[]   = 'Token addresses: ' . ($addresses !== '' ? $addresses : 'none');

		$lines[] = '';
		$lines[] = 'Newest problems (UTC):';

		// User names in the log's own words are shortened too.
		$names = [];

		foreach (array_merge($facts['connections'] ?? [], $facts['problems'] ?? []) as $r) {
			$name = (string) ($r['username'] ?? '');

			if ($name !== '') {
				$names[$name] = self::maskName($name);
			}
		}

		uksort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

		// Names of the connected apps may stay in (support needs them).
		$apps = [];

		foreach ($facts['connections'] ?? [] as $r) {
			if ((string) ($r['client_name'] ?? '') !== '') {
				$apps[(string) $r['client_name']] = true;
			}
		}

		foreach ($facts['problems'] ?? [] as $p) {
			$summary = self::maskNames(mb_substr((string) ($p['summary'] ?? ''), 0, 300), $names);

			// A line with no user behind it (a failed sign-in, say) may quote
			// what someone typed as a user name: shorten every quoted text but
			// the connected apps' names.
			if ((int) ($p['user_id'] ?? 0) === 0) {
				$summary = (string) preg_replace_callback('/"([^"]{1,120})"/u', static fn (array $m): string => isset($apps[$m[1]]) ? $m[0] : '"' . self::maskName($m[1]) . '"', $summary);
			}
			$lines[] = '  ' . ($p['created'] ?? '') . ' ' . ($p['status'] ?? '') . ' ' . ($p['event'] ?? '') . ' [' . ($p['kind'] ?? '') . '] ' . self::scrub($summary);
		}

		return implode("\n", $lines) . "\n";
	}

	/** Replace each user name where it stands as a whole word (so "al" doesn't change "already"). */
	public static function maskNames(string $text, array $names): string
	{
		foreach ($names as $name => $masked) {
			$text = (string) preg_replace_callback('/(?<![\\p{L}\\p{N}_.\\-])' . preg_quote((string) $name, '/') . '(?![\\p{L}\\p{N}_\\-])/u', static fn (): string => (string) $masked, $text);
		}

		return $text;
	}

	/** Leave out anything token-shaped or e-mail-shaped that a summary might hold. */
	public static function scrub(string $text): string
	{
		$text = (string) preg_replace('/\b(mcpj_(?:at|rt|selftest)_)[A-Za-z0-9]+/', '$1…', $text);
		$text = (string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[e-mail]', $text);
		$text = (string) preg_replace('/\b[a-f0-9]{40,}\b/i', '[hex]', $text);
		// Joomla API tokens and other base64 secrets.
		$text = (string) preg_replace('~(?<![A-Za-z0-9+/=])[A-Za-z0-9+/]{32,}={0,2}(?![A-Za-z0-9+/=])~', '[token]', $text);
		// IP addresses (v4, and v6 with at least three colons, so times stay).
		$text = (string) preg_replace('/(?<![\d.])\d{1,3}(?:\.\d{1,3}){3}(?![\d.])/', '[ip]', $text);

		return (string) preg_replace('/(?<![0-9a-f:])(?:[0-9a-f]{0,4}:){3,7}[0-9a-f]{0,4}(?![0-9a-f:])/i', '[ip]', $text);
	}
}
