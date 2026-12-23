<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Controller;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
use Cybersalt\Component\Csmcpforj\Administrator\Model\LogsModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Logs toolbar actions: Dump (plain text), Download CSV, Delete selected,
 * Clear All. Dump and CSV export the rows matching the current filters, and
 * like the list only the user's own rows unless they have core.admin on
 * MCP for J (LogsModel::ownerScope()).
 */
final class LogsController extends BaseController
{
	private const VIEW_URL = 'index.php?option=com_csmcpforj&view=logs';

	public function dump(): void
	{
		$this->checkToken('get');

		if (!$this->allowed('core.manage')) {
			return;
		}

		/** @var \Cybersalt\Component\Csmcpforj\Administrator\Model\LogsModel $model */
		$model = $this->getModel('Logs', 'Administrator');
		$text  = $model->getTextDump();
		$app   = Factory::getApplication();

		$app->setHeader('Content-Type', 'text/plain; charset=utf-8', true);
		$app->setHeader('Cache-Control', 'no-store', true);
		$app->setHeader('X-Content-Type-Options', 'nosniff', true);
		$app->sendHeaders();
		echo $text;
		$app->close();
	}

	public function download(): void
	{
		$this->checkToken('get');

		if (!$this->allowed('core.manage')) {
			return;
		}

		/** @var \Cybersalt\Component\Csmcpforj\Administrator\Model\LogsModel $model */
		$model = $this->getModel('Logs', 'Administrator');
		$csv   = $model->getCsv();
		$app   = Factory::getApplication();

		$app->setHeader('Content-Type', 'text/csv; charset=utf-8', true);
		$app->setHeader('Content-Disposition', 'attachment; filename="csmcpforj-log-' . gmdate('Ymd-His') . '.csv"', true);
		$app->setHeader('Cache-Control', 'no-store', true);
		$app->sendHeaders();
		echo "\xEF\xBB\xBF" . $csv;
		$app->close();
	}

	public function delete(): void
	{
		$this->checkToken();

		if (!$this->allowed('core.delete')) {
			return;
		}

		$ids = array_values(array_filter(
			array_map('intval', (array) $this->input->get('cid', [], 'array')),
			static fn (int $id): bool => $id > 0
		));

		if ($ids === []) {
			$this->setRedirect(Route::_(self::VIEW_URL, false), Text::_('JLIB_HTML_PLEASE_MAKE_A_SELECTION_FROM_THE_LIST'), 'warning');

			return;
		}

		$db    = Factory::getContainer()->get(DatabaseInterface::class);
		$user  = Factory::getApplication()->getIdentity();
		$query = $db->getQuery(true)
			->delete($db->quoteName(ActivityLog::TABLE))
			->whereIn($db->quoteName('id'), $ids, ParameterType::INTEGER);
		$audit = $db->getQuery(true)
			->select('COUNT(*)')
			->from($db->quoteName(ActivityLog::TABLE))
			->whereIn($db->quoteName('id'), $ids, ParameterType::INTEGER)
			->whereIn($db->quoteName('event'), ActivityLog::AUDIT_EVENTS, ParameterType::STRING);

		// Someone who may only see their own rows may only delete those.
		$scope = LogsModel::ownerScope($user);

		if ($scope !== null) {
			$query->where($db->quoteName('user_id') . ' = ' . (int) $scope);
			$audit->where($db->quoteName('user_id') . ' = ' . (int) $scope);
		}

		// The record of what was done to the protections, refused attempts
		// included, is the audit trail for the people it names: only a Super
		// User removes it, and that leaves a line.
		$protections = (int) $db->setQuery($audit)->loadResult();

		if (!self::isSuperUser()) {
			$query->whereNotIn($db->quoteName('event'), ActivityLog::AUDIT_EVENTS, ParameterType::STRING);

			if ($protections > 0) {
				Factory::getApplication()->enqueueMessage(Text::_('COM_CSMCPFORJ_LOGS_PROTECTION_ENTRIES_KEPT'), 'warning');
			}

			$protections = 0;
		}

		$db->setQuery($query)->execute();
		$deleted = (int) $db->getAffectedRows();

		if ($protections > 0) {
			ActivityLog::warning('auth', 'log.deleted', $user->username . ' (id ' . (int) $user->id . ') deleted ' . $deleted . ' log ' . ($deleted === 1 ? 'entry' : 'entries')
				. ', ' . $protections . ' of them about protections or restricted tools.', ['user_id' => (int) $user->id]);
		}

		$this->setRedirect(Route::_(self::VIEW_URL, false), Text::plural('COM_CSMCPFORJ_LOGS_N_DELETED', $deleted));
	}

	/**
	 * Clear All empties the whole log, everyone's rows, the protection audit
	 * trail included: Super Users only (core.admin on MCP for J alone is not
	 * enough, since that is what a delegated administrator holds). The new log
	 * starts with who cleared it.
	 */
	public function purge(): void
	{
		$this->checkToken();

		if (!$this->allowed('core.delete') || !$this->allowed('core.admin')) {
			return;
		}

		if (!self::isSuperUser()) {
			$this->setRedirect(Route::_(self::VIEW_URL, false), Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

			return;
		}

		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$db->setQuery('TRUNCATE TABLE ' . $db->quoteName(ActivityLog::TABLE))->execute();

		$user = Factory::getApplication()->getIdentity();
		ActivityLog::warning('auth', 'log.cleared', 'The log was cleared by ' . $user->username . ' (id ' . (int) $user->id . ').', ['user_id' => (int) $user->id]);

		$this->setRedirect(Route::_(self::VIEW_URL, false), Text::_('COM_CSMCPFORJ_LOGS_PURGED'));
	}

	private static function isSuperUser(): bool
	{
		$user = Factory::getApplication()->getIdentity();

		return $user !== null && $user->authorise('core.admin');
	}

	private function allowed(string $action): bool
	{
		$user = Factory::getApplication()->getIdentity();

		if ($user !== null && $user->authorise($action, 'com_csmcpforj')) {
			return true;
		}

		$this->setRedirect(Route::_(self::VIEW_URL, false), Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

		return false;
	}
}
