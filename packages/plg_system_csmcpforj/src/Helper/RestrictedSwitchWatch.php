<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Helper;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTimer;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTools;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\Database\DatabaseInterface;

/**
 * The system plugin's side of #79 (restricted tools switch themselves off):
 *
 *  - every request: RestrictedTools::enforce() (switch off what is due);
 *  - an Options save: keep or start each switch's clock, leave off a switch
 *    that went off by itself while the page was open, then (after the save)
 *    log who switched what on and email the Super Users.
 */
final class RestrictedSwitchWatch
{
	/** Switches the save now under way switched on, for afterSave(). */
	private static array $pending = [];

	public static function onRequest(): void
	{
		if (!class_exists(RestrictedTimer::class)) {
			return;
		}

		try {
			RestrictedTools::enforce();
		} catch (\Throwable $e) {
			// Never break a page over this; switchedOn() checks the time itself.
		}
	}

	public static function beforeSave(object $table, ?CMSApplicationInterface $app): void
	{
		self::$pending = [];

		if (!class_exists(RestrictedTimer::class)) {
			return;
		}

		$user   = $app?->getIdentity();
		$userId = $user ? (int) $user->id : 0;
		$result = RestrictedTools::protectTable($table, $userId);

		if ($result['turned_on'] !== []) {
			self::$pending = ['turned_on' => $result['turned_on'], 'params' => $result['params'], 'user_id' => $userId,
				'username' => $user ? (string) $user->username : '', 'name' => $user ? (string) $user->name : ''];
		}

		if ($result['kept_off'] !== [] && $app !== null && method_exists($app, 'enqueueMessage')) {
			self::loadLanguage($app);
			$app->enqueueMessage(Text::sprintf('COM_CSMCPFORJ_RESTRICTED_KEPT_OFF', self::labels($result['kept_off'])), 'warning');
		}
	}

	/** Last resort when beforeSave() failed: no posted timer key is stored. */
	public static function stripTimerKeys(object $table): void
	{
		if ((string) ($table->type ?? '') !== 'component' || (string) ($table->element ?? '') !== 'com_csmcpforj'
			|| !class_exists(RestrictedTimer::class)) {
			return;
		}

		$params = $table->params ?? '';
		$params = \is_array($params) ? $params : (json_decode((string) $params, true) ?: []);

		foreach (array_keys($params) as $key) {
			if (RestrictedTimer::isManagedKey((string) $key)) {
				unset($params[$key]);
			}
		}

		$table->params = json_encode((object) $params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	}

	public static function afterSave(object $table, ?CMSApplicationInterface $app): void
	{
		$pending       = self::$pending;
		self::$pending = [];

		if ($pending === [] || (string) ($table->element ?? '') !== 'com_csmcpforj') {
			return;
		}

		self::loadLanguage($app);
		$params = $pending['params'];

		foreach ($pending['turned_on'] as $privilege) {
			$expires = RestrictedTimer::expiresAt($params, $privilege);
			$label   = RestrictedTools::PRIVILEGES[$privilege] ?? $privilege;

			ActivityLog::warning('mcp', 'restricted.switched_on', 'Restricted tools: "' . $label . '" was switched on by '
				. ($pending['username'] !== '' ? $pending['username'] : 'an unknown account')
				. ($expires !== null ? '; it switches itself off at ' . gmdate('Y-m-d H:i', $expires) . ' UTC.' : '; it stays on until someone switches it off.'), [
				'user_id' => $pending['user_id'],
				'subject' => 'allow_' . $privilege,
				'details' => ['privilege' => $privilege, 'expires_at' => $expires, 'minutes' => RestrictedTimer::minutes($params)],
			]);

			if ($app !== null && method_exists($app, 'enqueueMessage')) {
				$app->enqueueMessage($expires !== null
					? Text::sprintf('COM_CSMCPFORJ_RESTRICTED_ON_UNTIL', self::label($privilege), gmdate('Y-m-d H:i', $expires) . ' UTC')
					: Text::sprintf('COM_CSMCPFORJ_RESTRICTED_ON_STAYS', self::label($privilege)), 'warning');
			}
		}

		if ((int) ($params[RestrictedTimer::NOTIFY_KEY] ?? 1) === 1) {
			try {
				self::emailSuperUsers($pending, $app);
			} catch (\Throwable $e) {
				ActivityLog::warning('mcp', 'restricted.email_failed', 'Restricted tools: the email to the Super Users could not be sent: ' . $e->getMessage(), [
					'user_id' => $pending['user_id'],
				]);
			}
		}
	}

	private static function emailSuperUsers(array $pending, ?CMSApplicationInterface $app): void
	{
		$recipients = self::superUserEmails();

		if ($recipients === []) {
			return;
		}

		$config   = Factory::getApplication()->getConfig();
		$siteName = (string) $config->get('sitename');
		$siteUrl  = \defined('JPATH_ROOT') ? rtrim(\Joomla\CMS\Uri\Uri::root(), '/') : '';
		$who      = trim($pending['name'] . ($pending['username'] !== '' ? ' (' . $pending['username'] . ')' : ''));
		$who      = $who !== '' ? $who : Text::_('COM_CSMCPFORJ_RESTRICTED_EMAIL_UNKNOWN_USER');
		$lines    = [];
		$labels   = [];

		foreach ($pending['turned_on'] as $privilege) {
			$expires  = RestrictedTimer::expiresAt($pending['params'], $privilege);
			$labels[] = self::label($privilege);
			$lines[]  = '- ' . self::label($privilege) . ': ' . ($expires !== null
				? Text::sprintf('COM_CSMCPFORJ_RESTRICTED_EMAIL_OFF_AT', gmdate('Y-m-d H:i', $expires) . ' UTC')
				: Text::_('COM_CSMCPFORJ_RESTRICTED_EMAIL_STAYS_ON'));
		}

		$subject = Text::sprintf('COM_CSMCPFORJ_RESTRICTED_EMAIL_SUBJECT', $siteName, implode(', ', $labels));
		$body    = Text::sprintf('COM_CSMCPFORJ_RESTRICTED_EMAIL_BODY', $who, $siteName, $siteUrl, gmdate('Y-m-d H:i') . ' UTC', implode("\n", $lines));

		foreach ($recipients as $email) {
			$mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
			$mailer->setSender([(string) $config->get('mailfrom'), (string) $config->get('fromname')]);
			$mailer->addRecipient($email);
			$mailer->setSubject($subject);
			$mailer->setBody($body);
			$mailer->isHtml(false);
			$mailer->Send();
		}
	}

	/** @return string[] Super Users who get system emails (Receive System Emails = Yes), not blocked. */
	private static function superUserEmails(): array
	{
		$db     = Factory::getContainer()->get(DatabaseInterface::class);
		$groups = array_map('intval', (array) $db->setQuery(
			$db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName('#__usergroups'))
		)->loadColumn());
		$groups = array_values(array_filter($groups, static fn (int $id): bool => (bool) Access::checkGroup($id, 'core.admin')));

		if ($groups === []) {
			return [];
		}

		$emails = $db->setQuery(
			$db->getQuery(true)
				->select('DISTINCT ' . $db->quoteName('u.email'))
				->from($db->quoteName('#__users', 'u'))
				->join('INNER', $db->quoteName('#__user_usergroup_map', 'm') . ' ON ' . $db->quoteName('m.user_id') . ' = ' . $db->quoteName('u.id'))
				->whereIn($db->quoteName('m.group_id'), $groups)
				->where($db->quoteName('u.block') . ' = 0')
				->where($db->quoteName('u.sendEmail') . ' = 1')
		)->loadColumn();

		return array_values(array_filter(array_map('strval', (array) $emails), static fn (string $e): bool => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
	}

	/** @param string[] $privileges */
	private static function labels(array $privileges): string
	{
		return implode(', ', array_map([self::class, 'label'], $privileges));
	}

	private static function label(string $privilege): string
	{
		$key  = 'COM_CSMCPFORJ_CONFIG_ALLOW_' . strtoupper($privilege) . '_LABEL';
		$text = Text::_($key);

		return $text !== $key ? $text : (RestrictedTools::PRIVILEGES[$privilege] ?? $privilege);
	}

	private static function loadLanguage(?CMSApplicationInterface $app): void
	{
		try {
			$lang = $app?->getLanguage() ?? Factory::getApplication()->getLanguage();
			$lang->load('com_csmcpforj', JPATH_ADMINISTRATOR)
				|| $lang->load('com_csmcpforj', JPATH_ADMINISTRATOR . '/components/com_csmcpforj');
		} catch (\Throwable $e) {
		}
	}
}
