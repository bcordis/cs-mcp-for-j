<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Field;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\RestrictedStatus;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTimer;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Form\FormField;

/**
 * Options → Restricted tools (#79): which switches are on and when each
 * switches itself off, plus a hidden "page opened at" time. An Options save
 * of a page opened before a switch went off by itself then leaves that
 * switch off (RestrictedTimer::onSave()). The time is never stored.
 */
final class RestrictedStatusField extends FormField
{
	protected $type = 'RestrictedStatus';

	protected function getInput(): string
	{
		// The time before the status, the switches after it: render() switches
		// off what is due, and pageTime() needs to see that.
		$now = time();

		try {
			$status = RestrictedStatus::render();
		} catch (\Throwable $e) {
			$status = '';
		}

		try {
			$shownOn = array_values(array_filter(
				RestrictedTimer::privileges(),
				fn (string $privilege): bool => (int) $this->form->getValue('allow_' . $privilege, null, 0) === 1
			));
			$opened = RestrictedTimer::pageTime(ComponentHelper::getParams('com_csmcpforj')->toArray(), $now, $shownOn);
		} catch (\Throwable $e) {
			$opened = $now;
		}

		$hidden = '<input type="hidden" name="' . htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8') . '" id="'
			. htmlspecialchars($this->id, ENT_QUOTES, 'UTF-8') . '" value="' . $opened . '">';

		return $hidden . $status;
	}

	protected function getLabel(): string
	{
		return '';
	}
}
