<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTimer;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTools;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

/**
 * Which restricted-tools switches are on, since when, by whom and when each
 * switches itself off (#79). Shown at the top of Options → Restricted tools
 * and on the Dashboard while any switch is on.
 */
final class RestrictedStatus
{
	/**
	 * One row per switch that is on.
	 *
	 * @return array<int, array{privilege: string, label: string, on_at: int, on_by: string, expires_at: ?int}>
	 */
	public static function rows(): array
	{
		try {
			RestrictedTools::enforce();
		} catch (\Throwable $e) {
			// Show what is stored; the tools are refused by time anyway.
		}

		$params = ComponentHelper::getParams('com_csmcpforj')->toArray();
		$rows   = [];

		foreach (RestrictedTimer::privileges() as $privilege) {
			if (!RestrictedTimer::isOn($params, $privilege)) {
				continue;
			}

			$rows[] = [
				'privilege'  => $privilege,
				'label'      => Text::_('COM_CSMCPFORJ_CONFIG_ALLOW_' . strtoupper($privilege) . '_LABEL'),
				'on_at'      => RestrictedTimer::onAt($params, $privilege),
				'on_by'      => RestrictedTools::username(RestrictedTimer::onBy($params, $privilege)),
				'expires_at' => RestrictedTimer::expiresAt($params, $privilege),
			];
		}

		return $rows;
	}

	/** An alert listing the switches that are on; '' when none is. */
	public static function render(string $optionsUrl = ''): string
	{
		$rows = self::rows();

		if ($rows === []) {
			return '';
		}

		$items = '';

		foreach ($rows as $row) {
			$since = $row['on_at'] > 0
				? Text::sprintf('COM_CSMCPFORJ_RESTRICTED_STATUS_SINCE', self::date($row['on_at']))
				: '';
			$by = $row['on_by'] !== ''
				? ' ' . Text::sprintf('COM_CSMCPFORJ_RESTRICTED_STATUS_BY', htmlspecialchars($row['on_by'], ENT_QUOTES, 'UTF-8'))
				: '';
			$until = $row['expires_at'] !== null
				? Text::sprintf('COM_CSMCPFORJ_RESTRICTED_STATUS_OFF_AT', self::date($row['expires_at']))
				: Text::_('COM_CSMCPFORJ_RESTRICTED_STATUS_STAYS_ON');

			$items .= '<li><strong>' . htmlspecialchars($row['label'], ENT_QUOTES, 'UTF-8') . '</strong>: '
				. trim($since . $by) . ($since . $by !== '' ? '. ' : '') . $until . '</li>';
		}

		$link = $optionsUrl !== ''
			? ' <a href="' . htmlspecialchars($optionsUrl, ENT_QUOTES, 'UTF-8') . '">' . Text::_('COM_CSMCPFORJ_RESTRICTED_STATUS_OPTIONS_LINK') . '</a>'
			: '';

		return '<div class="alert alert-warning" role="status"><p class="mb-1"><strong>'
			. Text::_('COM_CSMCPFORJ_RESTRICTED_STATUS_HEADING') . '</strong>' . $link . '</p><ul class="mb-0">' . $items . '</ul></div>';
	}

	private static function date(int $time): string
	{
		return HTMLHelper::_('date', $time, Text::_('DATE_FORMAT_LC2'));
	}
}
