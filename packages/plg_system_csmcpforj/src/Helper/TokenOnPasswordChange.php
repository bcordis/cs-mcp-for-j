<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Helper;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\TwoFactorGate;
use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;

/**
 * After a password change, the account's Joomla API token (Tim, 3 Dec 2026).
 *
 * MCP for J already ends the apps connected with OAuth when a password
 * changes (#71). An app connected with the account's Joomla API token keeps
 * working, because the token doesn't depend on the password. So, right after
 * the save, the person who changed the password is asked whether to reset
 * the token ("Reset token now" / "Keep it"), or, with Options → MCP server
 * → "Reset the API token when the password changes" on, it is reset and the
 * notice says so. Not reset automatically by default: other tools on the
 * site may use the same token.
 *
 * Only for a password typed into a form on the site or in the admin: a
 * re-hash at sign-in or a CLI reset changes no one's mind about the token.
 */
final class TokenOnPasswordChange
{
	public const QUERY_KEY = 'csmcpforj_token';

	/** Called from onUserAfterSave once a typed password change is known. */
	public static function afterPasswordChange(CMSApplication $app, DatabaseInterface $db, array $saved): void
	{
		if (!$app->isClient('site') && !$app->isClient('administrator')) {
			return;
		}

		$userId = (int) ($saved['id'] ?? 0);
		$tokens = new JoomlatokenHelper($db);
		$status = $tokens->status($userId);

		// No token in use, or the person just ticked Joomla's own "Reset" box.
		if ($userId <= 0 || !$status['enabled'] || !$status['has_secret'] || !empty($saved['joomlatoken']['reset'])) {
			return;
		}

		$app->getLanguage()->load('plg_system_csmcpforj', JPATH_ADMINISTRATOR);

		$actor = $app->getIdentity();
		$own   = $actor !== null && (int) $actor->id === $userId;

		if ((bool) (int) ComponentHelper::getParams('com_csmcpforj')->get('reset_token_on_password_change', 0)) {
			$tokens->reset($userId);
			ActivityLog::info('auth', 'auth.token_reset', 'The Joomla API token of ' . ($saved['username'] ?? ('user ' . $userId))
				. ' was reset because the password changed (Options: reset the API token when the password changes).', ['user_id' => $userId]);
			$app->enqueueMessage(Text::_('PLG_SYSTEM_CSMCPFORJ_TOKEN_AUTO_RESET'), 'warning');

			return;
		}

		// "Forgot your password?" finishes signed out: the buttons need a
		// signed-in user, so there is nothing to ask there.
		if ($actor === null || $actor->guest) {
			return;
		}

		$link = static fn (string $action): string => Uri::base() . 'index.php?' . self::QUERY_KEY . '=' . $action . '&uid=' . $userId . '&' . Session::getFormToken() . '=1';

		$app->enqueueMessage(
			'<p>' . ($own ? Text::_('PLG_SYSTEM_CSMCPFORJ_TOKEN_PROMPT_OWN') : Text::sprintf('PLG_SYSTEM_CSMCPFORJ_TOKEN_PROMPT_OTHER', htmlspecialchars((string) ($saved['name'] ?? ''), ENT_QUOTES, 'UTF-8'))) . '</p>'
			. '<p><small>' . Text::_('PLG_SYSTEM_CSMCPFORJ_TOKEN_PROMPT_WHY') . '</small></p>'
			. '<p><a class="btn btn-warning btn-sm" href="' . htmlspecialchars($link('reset'), ENT_QUOTES, 'UTF-8') . '">' . Text::_('PLG_SYSTEM_CSMCPFORJ_TOKEN_RESET_NOW') . '</a> '
			. '<a class="btn btn-secondary btn-sm" href="' . htmlspecialchars($link('keep'), ENT_QUOTES, 'UTF-8') . '">' . Text::_('PLG_SYSTEM_CSMCPFORJ_TOKEN_KEEP') . '</a></p>',
			'warning'
		);
	}

	/** The two buttons: ?csmcpforj_token=reset|keep&uid=N&<form token>=1. Answered after routing, signed in. */
	public static function handle(CMSApplication $app, DatabaseInterface $db): void
	{
		$action = (string) $app->getInput()->getCmd(self::QUERY_KEY, '');
		$userId = $app->getInput()->getInt('uid', 0);
		$actor  = $app->getIdentity();

		$app->getLanguage()->load('plg_system_csmcpforj', JPATH_ADMINISTRATOR);

		if (!in_array($action, ['reset', 'keep'], true) || $actor === null || $actor->guest || TwoFactorGate::isPending($app, $actor) || !Session::checkToken('get')) {
			$app->enqueueMessage(Text::_('JINVALID_TOKEN_NOTICE'), 'error');
			$app->redirect(Uri::base());
		}

		$target = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId);

		if ($target->id <= 0 || !self::mayReset($actor, $target)) {
			$app->enqueueMessage(Text::_('PLG_SYSTEM_CSMCPFORJ_TOKEN_NOT_ALLOWED'), 'error');
			$app->redirect(Uri::base());
		}

		if ($action === 'reset') {
			(new JoomlatokenHelper($db))->reset($userId);
			ActivityLog::info('auth', 'auth.token_reset', $actor->username . ' reset the Joomla API token of ' . $target->username
				. ' after its password changed.', ['user_id' => $userId]);
			$app->enqueueMessage(Text::_('PLG_SYSTEM_CSMCPFORJ_TOKEN_RESET_DONE'), 'message');
		} else {
			ActivityLog::info('auth', 'auth.token_kept', $actor->username . ' kept the Joomla API token of ' . $target->username
				. ' after its password changed.', ['user_id' => $userId]);
			$app->enqueueMessage(Text::_('PLG_SYSTEM_CSMCPFORJ_TOKEN_KEPT'), 'message');
		}

		// Back to the page the notice was on, if it is on this site.
		$back = (string) $app->getInput()->server->getString('HTTP_REFERER', '');
		$app->redirect($back !== '' && Uri::isInternal($back) ? $back : Uri::base());
	}

	/** Your own account; someone else's as the Users screen allows (Edit, and only Super Users for a Super User). */
	private static function mayReset(User $actor, User $target): bool
	{
		if ((int) $actor->id === (int) $target->id) {
			return true;
		}

		return $actor->authorise('core.manage', 'com_users') && $actor->authorise('core.edit', 'com_users')
			&& ($actor->authorise('core.admin') || !$target->authorise('core.admin'));
	}
}
