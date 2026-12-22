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
		// Status first: render() switches off what is due, so the page time
		// taken after it is never earlier than an automatic switch-off the
		// page doesn't show.
		try {
			$status = RestrictedStatus::render();
		} catch (\Throwable $e) {
			$status = '';
		}

		$hidden = '<input type="hidden" name="' . htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8') . '" id="'
			. htmlspecialchars($this->id, ENT_QUOTES, 'UTF-8') . '" value="' . time() . '">';

		return $hidden . $status;
	}

	protected function getLabel(): string
	{
		return '';
	}
}
