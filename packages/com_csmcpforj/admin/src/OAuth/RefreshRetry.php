<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\OAuth;

\defined('_JEXEC') or die;

/**
 * When a refresh token that was just renewed may be answered again (2.19.0).
 *
 * Refresh tokens rotate: each renewal ends the old one and hands out a new
 * one, and an old one coming back means it leaked, so the whole connection
 * ends (RFC 9700 §4.14.2). Until 2.19.0 that also happened when the app
 * itself sent the same renewal twice: two renewals at the same moment from
 * the app's servers, or a retry after the first answer was lost on the way
 * (a slow host, a proxy timeout). The app then held only refused tokens and
 * the connection "broke at some point", usually an hour or more after
 * signing in, when the first access token ran out.
 *
 * Now the same token presented again within a short grace window is answered
 * with a fresh pair in the same family, as long as the family is still alive
 * (not disconnected, not ended by a password change or a block) and only a
 * few times. Later reuse still ends the connection. Other servers do the
 * same (a "reuse interval" or "grace period" of up to a minute).
 *
 * No Joomla dependency: tests/oauth-diagnostics-test.php runs it with plain PHP.
 */
final class RefreshRetry
{
	/** Seconds after a renewal in which the same refresh token is still answered. */
	public const GRACE_SECONDS = 60;

	/** Refresh tokens one renewed token may lead to in that window (the first renewal included). */
	public const MAX_ANSWERS = 3;

	/**
	 * @param int|null $rotatedAt      When the presented token was renewed (Unix time); null when unknown
	 *                                 (renewed by a version before 2.19.0, or ended some other way).
	 * @param int      $now            Current Unix time.
	 * @param int      $liveSuccessors Refresh tokens of the same family issued since then that are
	 *                                 still unrevoked and unexpired. 0 = the connection was ended.
	 * @param int      $answers        Refresh tokens of the same family issued since then, live or not.
	 */
	public static function allowed(?int $rotatedAt, int $now, int $liveSuccessors, int $answers): bool
	{
		if ($rotatedAt === null || $rotatedAt > $now + 5) {
			return false;
		}

		return $now - $rotatedAt <= self::GRACE_SECONDS
			&& $liveSuccessors > 0
			&& $answers < self::MAX_ANSWERS;
	}
}
