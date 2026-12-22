<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\View\Diagnostics;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\ConnectionDiagnostics;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\FirewallHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;

/**
 * Diagnostics (2.19.0): why a connection to an AI app stops working. Read-only,
 * Super Users and groups allowed Configure ACL & Options on MCP for J only
 * (it lists every user's connected apps). "Run the checks"
 * posts back with the form token and asks the site's own MCP address, from
 * the web server, whether the Authorization header gets through.
 */
final class HtmlView extends BaseHtmlView
{
	public array $facts = [];
	public array $findings = [];
	public string $report = '';
	public bool $probed = false;

	public function display($tpl = null): void
	{
		$app  = Factory::getApplication();
		$user = $app->getIdentity();

		if (!$user || !$user->authorise('core.admin', 'com_csmcpforj')) {
			throw new \Joomla\CMS\Access\Exception\NotAllowed(Text::_('JERROR_ALERTNOAUTHOR'), 403);
		}

		$headerCheck = null;

		if ($app->getInput()->getMethod() === 'POST' && $app->getInput()->post->getInt('probe') === 1) {
			if (!Session::checkToken('post')) {
				throw new \Joomla\CMS\Access\Exception\NotAllowed(Text::_('JINVALID_TOKEN_NOTICE'), 403);
			}

			$headerCheck  = FirewallHelper::authHeaderProbe();
			$this->probed = true;
		}

		$this->facts    = ConnectionDiagnostics::gather($headerCheck);
		$this->findings = ConnectionDiagnostics::findings($this->facts);
		$this->report   = ConnectionDiagnostics::report(
			$this->facts,
			$this->findings,
			static fn (string $key, array $args): string => Text::sprintf('COM_CSMCPFORJ_DIAG_FINDING_' . $key, ...$args)
		);

		$this->addToolbar();

		parent::display($tpl);
	}

	private function addToolbar(): void
	{
		$toolbar = Toolbar::getInstance('toolbar');

		ToolbarHelper::title(Text::_('COM_CSMCPFORJ_TITLE_DIAGNOSTICS'), 'heartbeat');

		$toolbar->linkButton('refresh', 'COM_CSMCPFORJ_LOGS_BTN_REFRESH')
			->url(Route::_('index.php?option=com_csmcpforj&view=diagnostics', false))
			->icon('icon-loop');

		$toolbar->linkButton('logs', 'COM_CSMCPFORJ_SUBMENU_LOGS')
			->url(Route::_('index.php?option=com_csmcpforj&view=logs', false))
			->icon('icon-list');

		$toolbar->linkButton('dashboard', 'COM_CSMCPFORJ_TOOLBAR_DASHBOARD')
			->url(Route::_('index.php?option=com_csmcpforj&view=dashboard', false))
			->icon('icon-dashboard');

		ToolbarHelper::preferences('com_csmcpforj');
	}
}
