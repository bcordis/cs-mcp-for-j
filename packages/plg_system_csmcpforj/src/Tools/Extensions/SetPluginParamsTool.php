<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\Security\PrivilegeGuard;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

/**
 * Updates a Joomla plugin's params. Default mode is "merge": only the keys
 * the agent supplies are touched, every other existing key is preserved.
 * Set mode="replace" to overwrite the whole params object.
 *
 * Refuses to touch protected/locked core extensions to avoid bricking the
 * site by accidentally rewriting plg_system_logout's params (or whatever).
 */
final class SetPluginParamsTool extends AbstractTool
{
	/** Plugin folders MCP for J ships a plugin named csmcpforj in. */
	private const OWN_FOLDERS = ['system', 'webservices', 'api-authentication'];

	public function getName(): string { return 'set_plugin_params'; }

	public function getDescription(): string
	{
		return 'Modify a Joomla plugin\'s params (its Options screen settings). Required: '
			. 'folder, element, params. Default mode "merge" preserves existing keys not in '
			. 'the supplied params object (a list you pass, such as user groups, replaces the stored list whole); '
			. 'mode="replace" overwrites the whole params object. '
			. 'Refuses protected core plugins outright. Refuses locked plugins by default; pass '
			. '`allow_locked: true` to override the lock — most "locked" plugins (notably '
			. 'plg_system_schemaorg) are legitimately user-editable through Joomla\'s admin UI.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'required' => ['folder', 'element', 'params'],
			'properties' => [
				'folder'       => ['type' => 'string'],
				'element'      => ['type' => 'string'],
				'params'       => ['type' => 'object', 'description' => 'Key/value object to set.'],
				'mode'         => ['type' => 'string', 'enum' => ['merge', 'replace'], 'description' => 'Default merge.'],
				'allow_locked' => ['type' => 'boolean', 'description' => 'Override the locked-plugin guard. Required for plg_system_schemaorg and any other locked plugin you legitimately need to edit.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	/** The log keeps the names of the settings, not their text. */
	public function getSettingsArguments(): array { return ['params']; }

	/** Which plugin it was belongs in the log. */
	public function getLoggableArguments(): array { return ['folder', 'element']; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		if (!$actor->authorise('core.admin')) {
			return ToolResult::error(
				'set_plugin_params requires Super User (core.admin). The csmcpforj.write grant alone '
				. 'is not sufficient because plugin settings include security plugins (two-factor authentication, firewalls, authentication).'
			);
		}

		// Lower-cased: the database compares names without case (and, with most
		// collations, without accents), so the own-plugin guard below checks the
		// names of the row it found, not only the names sent.
		$folder  = PrivilegeGuard::name($this->requireString($arguments, 'folder'));
		$element = PrivilegeGuard::name($this->requireString($arguments, 'element'));
		$incoming = $arguments['params'] ?? null;
		if (!is_array($incoming)) {
			return ToolResult::error('params must be an object.');
		}
		$mode = (string) ($arguments['mode'] ?? 'merge');
		if (!in_array($mode, ['merge', 'replace'], true)) {
			return ToolResult::error('mode must be merge or replace.');
		}
		$allowLocked = (bool) ($arguments['allow_locked'] ?? false);

		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['extension_id', 'folder', 'element', 'protected', 'locked', 'params']))
			->from($this->db->quoteName('#__extensions'))
			->where($this->db->quoteName('type') . ' = ' . $this->db->quote('plugin'))
			->where($this->db->quoteName('folder') . ' = ' . $this->db->quote($folder))
			->where($this->db->quoteName('element') . ' = ' . $this->db->quote($element));
		$row = $this->db->setQuery($query)->loadAssoc();

		if (!$row) {
			return ToolResult::error('Plugin not found: folder=' . $folder . ', element=' . $element);
		}

		// MCP for J's own plugins hold the settings that limit what the AI can
		// do (read-only mode, logging, OAuth). set_component_params already
		// refuses com_csmcpforj; without this the same settings could be
		// changed here. A Safety Vault switch to allow it is planned (#44).
		// The names stored in the row it found as well as the ones asked for: the
		// database matches names without regard to case or accents.
		$foundFolder  = PrivilegeGuard::name((string) $row['folder']);
		$foundElement = PrivilegeGuard::name((string) $row['element']);

		if (
			(in_array($folder, self::OWN_FOLDERS, true) && $element === 'csmcpforj')
			|| (in_array($foundFolder, self::OWN_FOLDERS, true) && $foundElement === 'csmcpforj')
		) {
			return ToolResult::error(
				'Refusing to change MCP for J\'s own plugin settings through MCP. The AI connects through MCP for J, '
				. 'so changing these could loosen the limits on what it can do. Change them in the Joomla admin '
				. '(System > Plugins).'
			);
		}

		// Sign-in, two-factor and action log plugins (Security\PrivilegeGuard),
		// by the names of the row found.
		$guarded = PrivilegeGuard::pluginParamsRefusal($foundFolder, $foundElement);

		if ($guarded !== null) {
			return ToolResult::error($guarded);
		}

		// `protected` is a hard refusal — those plugins are flagged by Joomla as
		// dangerous to modify (e.g. plg_system_logout). `locked` is softer:
		// plg_system_schemaorg and friends ship locked but are obviously
		// user-editable (Joomla's admin UI lets you edit them). Allow override
		// for locked-only via the explicit allow_locked flag.
		if (!empty($row['protected'])) {
			return ToolResult::error('Refusing to modify protected core plugin.');
		}
		if (!empty($row['locked']) && !$allowLocked) {
			return ToolResult::error(
				'Plugin is locked. Pass allow_locked=true to override (legitimately needed for '
				. 'plg_system_schemaorg, etc. — Joomla\'s own admin UI bypasses this same lock).'
			);
		}

		$existing = $row['params'] ? json_decode((string) $row['params'], true) : [];
		$existing = is_array($existing) ? $existing : [];

		$merged = $mode === 'replace' ? $incoming : self::mergeParams($existing, $incoming);

		$update = $this->db->getQuery(true)
			->update($this->db->quoteName('#__extensions'))
			->set($this->db->quoteName('params') . ' = ' . $this->db->quote(json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))
			->where($this->db->quoteName('extension_id') . ' = ' . (int) $row['extension_id']);
		$this->db->setQuery($update)->execute();

		return ToolResult::json([
			'ok'           => true,
			'extension_id' => (int) $row['extension_id'],
			'folder'       => $folder,
			'element'      => $element,
			'mode'         => $mode,
			'changed_keys' => array_values(array_filter(
				array_keys($incoming),
				static fn ($key): bool => !array_key_exists($key, $existing) || $existing[$key] !== ($merged[$key] ?? null)
			)),
			'params'       => $merged,
		]);
	}

	/**
	 * Merge mode: objects are merged key by key, at any depth, but a list
	 * (user groups, IP lists, a subform's rows) is replaced whole (#64).
	 * array_replace_recursive() merged lists by index, so ["8"] over
	 * ["8","12"] stayed ["8","12"] and a group kept a right it seemed to lose.
	 */
	public static function mergeParams(array $existing, array $incoming): array
	{
		foreach ($incoming as $key => $value) {
			$current = $existing[$key] ?? null;

			$existing[$key] = is_array($value) && is_array($current) && !array_is_list($value) && !array_is_list($current)
				? self::mergeParams($current, $value)
				: $value;
		}

		return $existing;
	}
}
