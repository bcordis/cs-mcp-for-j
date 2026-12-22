<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\GlobalConfiguration;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

/**
 * #44: change Global Configuration through com_config's Application model,
 * the same save as the Global Configuration screen (it merges with the
 * current configuration.php, checks HTTPS before Force HTTPS, purges
 * sessions when the handler changes, and writes the file).
 *
 * Each value is filtered and validated by that screen's own form field. The
 * database connection, folder paths, Permissions and Text Filters are
 * refused (see GlobalConfigurationTrait).
 *
 * Restricted (#10 tier): only while a Super User has switched on "Change
 * Global Configuration" in MCP for J → Options → Restricted tools, and only
 * for Super Users.
 */
final class SetGlobalConfigurationTool extends AbstractTool
{
	use GlobalConfigurationTrait;

	public function getName(): string { return 'set_global_configuration'; }

	public function getDescription(): string
	{
		return 'Change System → Global Configuration settings, e.g. {"settings": {"sitename": "…", "mailfrom": "…", '
			. '"sef_rewrite": 1, "caching": 0}}. Use the names get_global_configuration shows. Saved as the Global '
			. 'Configuration screen saves them; returns each setting before and after. Refused: the database connection, '
			. 'folder paths, Permissions, Text Filters, the Sendmail path and the mail (SMTP), proxy and cache server '
			. 'connections. Settings such as offline, force_ssl, session or cookie can lock '
			. 'people out: ask the user first. Restricted: works only while a Super User has switched on "Change Global '
			. 'Configuration" in MCP for J → Options → Restricted tools.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['settings'],
			'properties' => [
				'settings' => ['type' => 'object', 'description' => 'Setting name → new value.', 'minProperties' => 1, 'maxProperties' => 40],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	public function requiresPrivilege(): ?string { return 'global_config'; }

	/** Which settings were changed, and to what, belongs in the log. Passwords and keys stay out. */
	public function getLoggableArguments(): array { return ['settings']; }

	public function getMcpAnnotations(): array
	{
		return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false];
	}

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		if (!$actor->authorise('core.admin')) {
			return ToolResult::error('Nothing was saved. Global Configuration is for Super Users, as in the Joomla admin.');
		}

		$settings = (array) $arguments['settings'];
		$fields   = $this->gcFields();
		$problems = [];
		$changes  = [];

		foreach ($settings as $key => $value) {
			$key = (string) $key;

			if (!isset($fields[$key])) {
				$problems[] = $key . ': no such setting';
				continue;
			}

			$lock = $this->gcLockReason($key, $fields[$key]['fieldset']);

			if ($lock !== null) {
				$problems[] = $key . ': refused, ' . $lock;
				continue;
			}

			if (is_array($value) || is_object($value)) {
				$problems[] = $key . ': pass a single value';
				continue;
			}

			$changes[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
		}

		if ($problems !== []) {
			return ToolResult::error('Nothing was saved. ' . implode('; ', $problems) . '.');
		}

		$model = $this->getModel('com_config', 'Application');
		$form  = $model->getForm([], false);

		if (!$form) {
			return ToolResult::error('Nothing was saved. Could not load the Global Configuration form.');
		}

		$filtered = $form->filter($changes);

		foreach (array_keys($changes) as $key) {
			$check = $form->getField($key)->validate($filtered[$key] ?? null);

			if ($check instanceof \Throwable) {
				$problems[] = $key . ': ' . strip_tags($check->getMessage());
			}
		}

		if ($problems !== []) {
			return ToolResult::error('Nothing was saved. ' . implode('; ', $problems) . '.');
		}

		// The screen posts every field and save() tests the database connection
		// from them, so send the current values with the changes. Passwords are
		// left out: save() fills those from the running configuration, and an
		// empty one would blank it. Permissions and Text Filters are left out,
		// so save() doesn't touch them.
		$data = [];

		foreach ($fields as $key => $field) {
			if (in_array($field['fieldset'], ['permissions', 'filters'], true) || $field['type'] === 'password') {
				continue;
			}

			$current = $this->app()->get($key);

			if ($current !== null) {
				$data[$key] = $current;
			}
		}

		$before = $this->gcOnDisk();
		$this->app()->getMessageQueue(true);

		try {
			$ok = (bool) $model->save(array_merge($data, array_intersect_key($filtered, $changes)));
		} catch (\Throwable $e) {
			return ToolResult::error('Nothing was saved: ' . $this->exceptionTextForClient($e, $actor));
		}

		$messages = array_values(array_filter(array_map(static fn (array $m): string => trim(strip_tags((string) $m['message'])), $this->app()->getMessageQueue(true))));

		if (!$ok) {
			return ToolResult::error('Nothing was saved. Joomla refused: ' . (implode(' ', $messages) ?: (string) $model->getError() ?: 'unknown reason'));
		}

		$after  = $this->gcOnDisk();
		$report = [];

		foreach (array_keys($changes) as $key) {
			$type         = $fields[$key]['type'];
			$report[$key] = ['before' => $this->gcShow($key, $before[$key] ?? null, $type), 'after' => $this->gcShow($key, $after[$key] ?? null, $type)];

			if ((string) ($after[$key] ?? '') !== (string) $filtered[$key]) {
				$report[$key]['note'] = 'Joomla saved a different value than the one asked for; see messages.';
			}
		}

		return ToolResult::json(['ok' => true, 'settings' => $report] + ($messages !== [] ? ['messages' => $messages] : []));
	}
}
