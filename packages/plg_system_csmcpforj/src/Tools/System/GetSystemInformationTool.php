<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\System;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

/**
 * System → System Information, as its "Download as JSON" gives it: com_admin's
 * SysinfoModel::getSafeData(), which removes what Joomla marks private
 * (paths, server names, the configuration's secrets). Super Users only, as
 * the screen.
 */
final class GetSystemInformationTool extends AbstractTool
{
	private const SECTIONS = ['info', 'phpSettings', 'directory', 'phpInfo', 'extensions'];

	public function getName(): string { return 'get_system_information'; }

	public function getDescription(): string
	{
		return 'System → System Information: server, PHP, database and Joomla versions (info), the PHP settings Joomla '
			. 'cares about (phpSettings), which folders are writable (directory), and optionally PHP Information (phpInfo, '
			. 'large) and every extension with its version (extensions). With the same private values removed as the '
			. 'screen\'s Download as JSON. Default sections: info, phpSettings, directory. Super Users only.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'                 => 'object',
			'properties'           => ['sections' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::SECTIONS]]],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		if (!$actor->authorise('core.admin')) {
			return ToolResult::error('Permission denied: System Information is for Super Users, as in the Joomla admin.');
		}

		$sections = array_values(array_intersect(self::SECTIONS, (array) ($arguments['sections'] ?? ['info', 'phpSettings', 'directory'])));
		$model    = $this->getModel('com_admin', 'Sysinfo');
		$out      = [];

		$this->app()->getLanguage()->load('com_admin', JPATH_ADMINISTRATOR);

		foreach ($sections as $section) {
			// getPhpInfo() is the HTML page; the screen's JSON download uses the array.
			$out[$section] = $model->getSafeData($section === 'phpInfo' ? 'phpInfoArray' : $section);
		}

		if (isset($out['phpInfo'])) {
			$out['phpInfo'] = self::redactRequestSecrets($out['phpInfo']);
		}

		if (isset($out['directory'])) {
			$unwritable = array_keys(array_filter($out['directory'], static fn ($d): bool => is_array($d) && empty($d['writable'])));

			if ($unwritable !== []) {
				$out['not_writable'] = $unwritable;
			}
		}

		return ToolResult::json($out);
	}

	/**
	 * getSafeData() leaves this request's own headers in PHP Information, so
	 * the AI app's token (Authorization, X-Joomla-Token) and cookies came
	 * back to it, as did host environment values that look like secrets.
	 */
	private static function redactRequestSecrets(mixed $value): mixed
	{
		if (is_string($value)) {
			// A connection address with its password in it (mysql://user:pw@host,
			// redis://:pw@host) under a key name the list below misses.
			return preg_replace('#([a-z][a-z0-9+.-]*://[^/\s:@]*:)[^@\s/]+@#i', '$1[removed]@', $value) ?? $value;
		}

		if (!is_array($value)) {
			return $value;
		}

		foreach ($value as $key => $item) {
			$value[$key] = is_string($key) && preg_match('/authorization|x[-_]joomla[-_]token|cookie|php_auth_pw|pass(word)?|secret|token|api[-_]?key|private[-_]?key|credential|dsn|pwd|database[-_]?url|redis[-_]?url|salt|access[-_]?key/i', $key)
				? '[removed]'
				: self::redactRequestSecrets($item);
		}

		return $value;
	}
}
