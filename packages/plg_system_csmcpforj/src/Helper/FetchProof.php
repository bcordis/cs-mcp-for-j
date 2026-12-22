<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Helper;

\defined('_JEXEC') or die;

/**
 * Lets fetch_rendered_url tell a page this Joomla answered from anything else
 * the web server may answer at the same address (a static file, a server-level
 * cache, another site on the server).
 *
 * The tool sends a challenge with each request; the system plugin answers it
 * in a response header. Both are HMACs with a key made from this site's secret
 * and siteId() (its folder and database), each with its own purpose text, so
 * one can't stand in for the other and a copy of the site, which has its own
 * folder or database, can't answer.
 *
 * The plugin only answers a challenge this site signed itself within the last
 * minute; it signs nothing for strangers. A server-level cache may still store
 * an answered page with its header and send it to visitors: that old answer
 * fits no other challenge, so it is worth nothing (and the tool then shows the
 * status only).
 *
 * What it proves is that this Joomla answered, not that a visitor could see
 * the page: a login page open only to this server's own address counts too.
 * Where the web server swaps the body of Joomla's error pages for its own
 * (Apache's ProxyErrorOverride), that body may be taken for Joomla's.
 *
 * No Joomla dependency: tests/fetch-proof-test.php runs it with plain PHP.
 */
final class FetchProof
{
	public const REQUEST_HEADER = 'X-Csmcpforj-Fetch';

	public const RESPONSE_HEADER = 'X-Csmcpforj-Fetch-Proof';

	/** The request header as PHP names it in $_SERVER. */
	public const SERVER_KEY = 'HTTP_X_CSMCPFORJ_FETCH';

	/** Seconds a challenge can be answered; a fetch takes at most 20. */
	private const MAX_AGE = 60;

	/** Version, time, nonce (32 random bytes), signature. Fixed length, lower-case hex only. */
	private const CHALLENGE = '/\A(1\.([0-9]{10})\.[0-9a-f]{64})\.([0-9a-f]{64})\z/';

	/**
	 * What sets this site apart from a copy with the same secret, such as a
	 * staging site: its folder and its database tables.
	 */
	public static function siteId(object $app): string
	{
		return implode('|', [\defined('JPATH_ROOT') ? JPATH_ROOT : '', $app->get('host', ''), $app->get('db', ''), $app->get('dbprefix', '')]);
	}

	/**
	 * A new challenge for one request. Null when the site has no secret.
	 */
	public static function challenge(string $secret, string $siteId, ?int $now = null): ?string
	{
		$message = \sprintf('1.%010d.%s', $now ?? time(), bin2hex(random_bytes(32)));
		$mac     = self::mac('request', $message, $secret, $siteId);

		return $mac === null ? null : $message . '.' . $mac;
	}

	/**
	 * The answer to a challenge, or null when there is nothing to answer: not
	 * text, wrong format, too old, or not signed by this site.
	 */
	public static function answer(mixed $challenge, string $secret, string $siteId, ?int $now = null): ?string
	{
		if (!\is_string($challenge) || preg_match(self::CHALLENGE, $challenge, $m) !== 1 || abs(($now ?? time()) - (int) $m[2]) > self::MAX_AGE) {
			return null;
		}

		$expected = self::mac('request', $m[1], $secret, $siteId);

		if ($expected === null || !hash_equals($expected, $m[3])) {
			return null;
		}

		return self::mac('response', $m[1], $secret, $siteId);
	}

	/**
	 * Whether the response headers answer this challenge: exactly one answer,
	 * and the right one.
	 *
	 * @param string[] $answers The values of every RESPONSE_HEADER in the response.
	 */
	public static function verify(string $challenge, array $answers, string $secret, string $siteId): bool
	{
		if (\count($answers) !== 1 || preg_match(self::CHALLENGE, $challenge, $m) !== 1) {
			return false;
		}

		$expected = self::mac('response', $m[1], $secret, $siteId);

		return $expected !== null && hash_equals($expected, (string) reset($answers));
	}

	private static function mac(string $purpose, string $message, string $secret, string $siteId): ?string
	{
		if (trim($secret) === '') {
			return null;
		}

		$key = hash_hmac('sha256', 'csmcpforj/fetch-proof/v1|' . $siteId, $secret, true);

		return hash_hmac('sha256', $purpose . '|' . $message, $key);
	}
}
