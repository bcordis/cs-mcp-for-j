<?php

/**
 * @package     Cybersalt.MCPforJ
 * @copyright   Copyright (C) 2026 Cybersalt. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Joomla's two-factor step, for pages MCP for J answers itself.
 *
 * After the password, Joomla already treats the visitor as signed in. The
 * two-factor code is asked for later in the request, after routing
 * (CMSApplication::isHandlingMultiFactorAuthentication()). A page answered in
 * onAfterInitialise or onAfterRoute runs before that, so it has to ask here
 * first, or a password alone would be enough.
 */
final class TwoFactorGate
{
	/**
	 * Is this session signed in by password, with the two-factor step (or a
	 * two-factor set-up the site demands) still to do? When in doubt: yes.
	 */
	public static function isPending(CMSApplication $app, User $user): bool
	{
		if ($user->guest || (int) $user->id <= 0) {
			return false;
		}

		$session = $app->getSession();

		return self::decide(
			(int) $session->get('com_users.mfa_checked', 0) !== 0,
			(int) $session->get('com_users.mandatory_mfa_setup', 0) !== 0,
			static fn (): bool => self::accountUsesTwoFactor($user)
		);
	}

	/**
	 * The rule itself, without Joomla. Joomla sets "checked" on the first page
	 * it draws after a sign-in, for accounts without two-factor too, so
	 * "not checked" alone says nothing: then the account decides.
	 */
	public static function decide(bool $checked, bool $setupDemanded, callable $accountUsesTwoFactor): bool
	{
		if ($setupDemanded) {
			return true;
		}

		return !$checked && $accountUsesTwoFactor();
	}

	/** Has a two-factor method, had one before Joomla 4.2, or is in a group that must have one. */
	private static function accountUsesTwoFactor(User $user): bool
	{
		$forced = array_filter(array_map('intval', (array) ComponentHelper::getParams('com_users')->get('forceMFAUserGroups', [])));

		if (array_intersect($forced, array_map('intval', $user->getAuthorisedGroups())) !== []) {
			return true;
		}

		try {
			$db = Factory::getContainer()->get(DatabaseInterface::class);
			$id = (int) $user->id;

			$methods = (int) $db->setQuery(
				$db->getQuery(true)
					->select('COUNT(*)')
					->from($db->quoteName('#__user_mfa'))
					->where($db->quoteName('user_id') . ' = :id')
					->bind(':id', $id, ParameterType::INTEGER)
			)->loadResult();

			if ($methods > 0) {
				return true;
			}

			return (string) $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName('otpKey'))
					->from($db->quoteName('#__users'))
					->where($db->quoteName('id') . ' = :id')
					->bind(':id', $id, ParameterType::INTEGER)
			)->loadResult() !== '';
		} catch (\Throwable $e) {
			return true;
		}
	}

	/**
	 * Hand the visitor to Joomla's own two-factor step, which decides what
	 * applies (methods, groups that must or never use it) and comes back to
	 * $returnUrl after a right code. Normally this redirects and never
	 * returns. True = Joomla asks nothing of this account; false = still
	 * pending, so the caller must refuse.
	 */
	public static function run(CMSApplication $app, User $user, string $returnUrl): bool
	{
		$session = $app->getSession();
		$session->set('com_users.return_url', $returnUrl);

		// Joomla lets its own two-factor pages through by option, task and
		// view. This page isn't one of them, whatever its address says.
		$input = $app->getInput();

		foreach (['option', 'task', 'view'] as $key) {
			$input->set($key, '');
		}

		$input->set('format', 'html');

		// Protected in Joomla, and the only place that knows all its rules.
		\Closure::bind(
			function (): bool {
				return $this->isHandlingMultiFactorAuthentication();
			},
			$app,
			$app::class
		)();

		// Joomla never takes "must set up" back when the site stops demanding
		// it. Still demanded, it has just reset "checked" to 0 and redirected.
		if ((int) $session->get('com_users.mfa_checked', 0) !== 0) {
			$session->set('com_users.mandatory_mfa_setup', 0);
		}

		return !self::isPending($app, $user);
	}
}
