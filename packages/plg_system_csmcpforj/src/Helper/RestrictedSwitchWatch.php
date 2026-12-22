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
 *    that went off by itself while the page was open, keep the switches and
 *    timer settings as stored when the save came through the web services
 *    API; then (after the save) log who switched what on and email the
 *    Super Users. The email also goes out when a save changes the timer
 *    settings while a switch is on, and it goes by the email setting as it
 *    was BEFORE the save, so one save can't switch a tool on and the email
 *    off together.
 */
final class RestrictedSwitchWatch
{
	/** What the save under way changed, for afterSave(). */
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

	/**
	 * Throws when the save could not be handled; the caller then calls
	 * failClosed().
	 */
	public static function beforeSave(object $table, ?CMSApplicationInterface $app): void
	{
		self::$pending = [];

		if (!class_exists(RestrictedTimer::class)) {
			return;
		}

		$user    = $app?->getIdentity();
		$userId  = $user ? (int) $user->id : 0;
		$fromApi = $app !== null && method_exists($app, 'isClient') && $app->isClient('api');
		// Only a Super User may change the timer settings (limit, switches
		// that stay on, email); anyone else with core.options keeps them as stored.
		$super   = $user !== null && (bool) $user->authorise('core.admin');
		$result  = RestrictedTools::protectTable($table, $userId, $fromApi, null, $super);

		if (!$result['handled']) {
			return;
		}

		$anyOn = false;

		foreach (RestrictedTimer::privileges() as $privilege) {
			$anyOn = $anyOn || RestrictedTimer::isOn($result['params'], $privilege);
		}

		// The email switch going off is always reported (by the old setting),
		// switch on or not; the other timer settings only while a switch is on.
		$notifyOff = isset($result['changes'][RestrictedTimer::NOTIFY_KEY]);

		if ($result['turned_on'] !== [] || ($result['changes'] !== [] && ($anyOn || $notifyOff)) || $result['api_attempted'] !== []) {
			self::$pending = [
				'turned_on'     => $result['turned_on'],
				'changes'       => $result['changes'],
				'api_attempted' => $result['api_attempted'],
				'params'        => $result['params'],
				'notify'        => RestrictedTimer::notifies($result['stored']) || RestrictedTimer::notifies($result['params']),
				'user_id'       => $userId,
				'username'      => $user ? (string) $user->username : '',
				'name'          => $user ? (string) $user->name : '',
			];
		}

		// Messages only; a failure here must not undo the handling above.
		try {
			if ($result['kept_off'] !== [] && $app !== null && method_exists($app, 'enqueueMessage')) {
				self::loadLanguage($app);
				$app->enqueueMessage(Text::sprintf('COM_CSMCPFORJ_RESTRICTED_KEPT_OFF', self::labels($result['kept_off'])), 'warning');
			}
		} catch (\Throwable $e) {
		}
	}

	/** beforeSave() failed: the save can't switch a tool on or restart a clock. */
	public static function failClosed(object $table): void
	{
		self::$pending = [];

		if (class_exists(RestrictedTimer::class)) {
			RestrictedTools::failClosedTable($table);
		}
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
		$who    = $pending['username'] !== '' ? $pending['username'] : 'an unknown account';

		if ($pending['api_attempted'] !== []) {
			ActivityLog::warning('mcp', 'restricted.api_kept', 'Restricted tools: a save by ' . $who
				. ' tried to change ' . implode(', ', $pending['api_attempted']) . '; the stored values were kept. Switches are changed on the Options screen only, the timer settings by a Super User only.', [
				'user_id' => $pending['user_id'],
				'details' => ['keys' => $pending['api_attempted']],
			]);
		}

		foreach ($pending['turned_on'] as $privilege) {
			$expires = RestrictedTimer::expiresAt($params, $privilege);
			$label   = RestrictedTools::PRIVILEGES[$privilege] ?? $privilege;

			ActivityLog::warning('mcp', 'restricted.switched_on', 'Restricted tools: "' . $label . '" was switched on by ' . $who
				. ($expires !== null ? '; it switches itself off at ' . gmdate('Y-m-d H:i', $expires) . ' UTC.' : '; it stays on until someone switches it off.'), [
				'user_id' => $pending['user_id'],
				'subject' => 'allow_' . $privilege,
				'details' => ['privilege' => $privilege, 'expires_at' => $expires, 'minutes' => RestrictedTimer::minutes($params)],
			]);

			try {
				if ($app !== null && method_exists($app, 'enqueueMessage')) {
					$app->enqueueMessage($expires !== null
						? Text::sprintf('COM_CSMCPFORJ_RESTRICTED_ON_UNTIL', self::label($privilege), gmdate('Y-m-d H:i', $expires) . ' UTC')
						: Text::sprintf('COM_CSMCPFORJ_RESTRICTED_ON_STAYS', self::label($privilege)), 'warning');
				}
			} catch (\Throwable $e) {
			}
		}

		if ($pending['changes'] !== []) {
			ActivityLog::warning('mcp', 'restricted.settings_changed', 'Restricted tools: ' . $who . ' changed the timer settings ('
				. implode('; ', self::changeLines($pending['changes'], false)) . ').', [
				'user_id' => $pending['user_id'],
				'details' => ['changes' => $pending['changes']],
			]);
		}

		if ($pending['notify'] && ($pending['turned_on'] !== [] || $pending['changes'] !== [])) {
			try {
				self::emailSuperUsers($pending);
			} catch (\Throwable $e) {
				ActivityLog::warning('mcp', 'restricted.email_failed', 'Restricted tools: the email to the Super Users could not be sent: ' . $e->getMessage(), [
					'user_id' => $pending['user_id'],
				]);
			}
		}
	}

	private static function emailSuperUsers(array $pending): void
	{
		$recipients = self::superUserEmails();

		if ($recipients === []) {
			return;
		}

		$config   = Factory::getApplication()->getConfig();
		$siteName = (string) $config->get('sitename');
		$siteUrl  = rtrim(\Joomla\CMS\Uri\Uri::root(), '/');
		$who      = trim($pending['name'] . ($pending['username'] !== '' ? ' (' . $pending['username'] . ')' : ''));
		$who      = $who !== '' ? $who : Text::_('COM_CSMCPFORJ_RESTRICTED_EMAIL_UNKNOWN_USER');
		$params   = $pending['params'];
		$lines    = [];
		$labels   = [];
		$onNow    = [];

		foreach (RestrictedTimer::privileges() as $privilege) {
			if (!RestrictedTimer::isOn($params, $privilege)) {
				continue;
			}

			$expires = RestrictedTimer::expiresAt($params, $privilege);
			$line    = '- ' . self::label($privilege) . ': ' . ($expires !== null
				? Text::sprintf('COM_CSMCPFORJ_RESTRICTED_EMAIL_OFF_AT', gmdate('Y-m-d H:i', $expires) . ' UTC')
				: Text::_('COM_CSMCPFORJ_RESTRICTED_EMAIL_STAYS_ON'));

			if (\in_array($privilege, $pending['turned_on'], true)) {
				$labels[] = self::label($privilege);
				$lines[]  = $line;
			} else {
				$onNow[] = $line;
			}
		}

		foreach (self::changeLines($pending['changes'], true) as $change) {
			$lines[] = '- ' . $change;
		}

		$lines = array_merge($lines, $onNow);
		$when  = gmdate('Y-m-d H:i') . ' UTC';

		if ($pending['turned_on'] !== []) {
			$subject = Text::sprintf('COM_CSMCPFORJ_RESTRICTED_EMAIL_SUBJECT', $siteName, implode(', ', $labels));
			$body    = Text::sprintf('COM_CSMCPFORJ_RESTRICTED_EMAIL_BODY', $who, $siteName, $siteUrl, $when, implode("\n", $lines));
		} else {
			$subject = Text::sprintf('COM_CSMCPFORJ_RESTRICTED_EMAIL_SETTINGS_SUBJECT', $siteName);
			$body    = Text::sprintf('COM_CSMCPFORJ_RESTRICTED_EMAIL_SETTINGS_BODY', $who, $siteName, $siteUrl, $when, implode("\n", $lines));
		}

		$failed = [];

		foreach ($recipients as $email) {
			try {
				$mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
				$mailer->setSender([(string) $config->get('mailfrom'), (string) $config->get('fromname')]);
				$mailer->addRecipient($email);
				$mailer->setSubject($subject);
				$mailer->setBody($body);
				$mailer->isHtml(false);

				if ($mailer->Send() !== true) {
					$failed[] = $email;
				}
			} catch (\Throwable $e) {
				$failed[] = $email;
			}
		}

		if ($failed !== []) {
			ActivityLog::warning('mcp', 'restricted.email_failed', 'Restricted tools: the email could not be sent to ' . \count($failed)
				. ' of ' . \count($recipients) . ' Super Users (check System → Global Configuration → Server → Mail).', [
				'user_id' => $pending['user_id'],
			]);
		}
	}

	/**
	 * "Label: before → after" for each changed timer setting.
	 *
	 * @param  array<string, array{0: mixed, 1: mixed}> $changes
	 * @return string[]
	 */
	private static function changeLines(array $changes, bool $translated): array
	{
		$names = [
			RestrictedTimer::MINUTES_KEY => ['COM_CSMCPFORJ_CONFIG_RESTRICTED_AUTO_OFF_LABEL', 'Switch off automatically after (minutes)'],
			RestrictedTimer::KEEP_KEY    => ['COM_CSMCPFORJ_CONFIG_RESTRICTED_KEEP_LABEL', 'Switches that stay on'],
			RestrictedTimer::NOTIFY_KEY  => ['COM_CSMCPFORJ_CONFIG_RESTRICTED_NOTIFY_LABEL', 'Email Super Users when a switch goes on'],
		];
		$lines = [];

		foreach ($changes as $key => [$before, $after]) {
			if (!isset($names[$key])) {
				continue;
			}

			$show = static function (mixed $value) use ($key, $translated): string {
				if ($key === RestrictedTimer::KEEP_KEY) {
					$list = array_map(static fn (string $p): string => $translated ? self::label($p) : $p, (array) $value);

					return $list === [] ? '-' : implode(', ', $list);
				}

				if ($key === RestrictedTimer::NOTIFY_KEY) {
					return $translated ? Text::_((int) $value === 1 ? 'JYES' : 'JNO') : ((int) $value === 1 ? 'yes' : 'no');
				}

				return (string) $value;
			};

			$lines[] = ($translated ? Text::_($names[$key][0]) : $names[$key][1]) . ': ' . $show($before) . ' → ' . $show($after);
		}

		return $lines;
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
