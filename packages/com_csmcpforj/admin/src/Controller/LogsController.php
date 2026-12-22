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

	/** Log events (LIKE patterns) that only a Super User may delete. */
	private const AUDIT_EVENTS = ['auth.protection%', 'protections.%'];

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
		$query = $db->getQuery(true)
			->delete($db->quoteName(ActivityLog::TABLE))
			->whereIn($db->quoteName('id'), $ids, ParameterType::INTEGER);

		// Someone who may only see their own rows may only delete those.
		$scope = LogsModel::ownerScope(Factory::getApplication()->getIdentity());

		if ($scope !== null) {
			$query->where($db->quoteName('user_id') . ' = ' . (int) $scope);
		}

		// The record of protection changes and refused attempts is the audit
		// trail for the people it names: only a Super User removes it.
		if (!self::isSuperUser()) {
			foreach (self::AUDIT_EVENTS as $pattern) {
				$query->where($db->quoteName('event') . ' NOT LIKE ' . $db->quote($pattern));
			}
		}

		$db->setQuery($query)->execute();

		$this->setRedirect(Route::_(self::VIEW_URL, false), Text::plural('COM_CSMCPFORJ_LOGS_N_DELETED', (int) $db->getAffectedRows()));
	}

	/**
	 * Clear All empties the whole log, everyone's rows, the protection audit
	 * trail included: Super Users only (core.admin on MCP for J alone is not
	 * enough, since that is what a delegated administrator holds).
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
