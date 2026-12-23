<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\McpOptions;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\OwnOptions;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Extension;
use Joomla\CMS\User\User;

/**
 * Lets an AI app change the harmless MCP for J settings, and only those
 * (OwnOptions::ALLOWED: tool list sizes, image handling on upload, the
 * catalog cache, the hover-to-reveal delays). GitHub #44, Tim 10 Dec 2026.
 *
 * Anything that guards the site or the AI's own limits (Restricted tools,
 * Tool access, read-only mode, permissions, logging, OAuth, the linked
 * account, SVG uploads, the support address, the catalog address) is not
 * named in the description and is refused by name check: the allowlist is
 * the only way in. set_component_params still refuses com_csmcpforj.
 *
 * Saved the way the Options screen saves (Extension table, the
 * onExtensionBeforeSave / AfterSave events, the _system cache cleared), so
 * ProParamsGuard still keeps the linked-account values. Nothing is partly
 * applied, and every change is written to the Logs as a warning with the old
 * and new values, so it shows at the "Problems only" log level too.
 */
final class SetMcpForJOptionsTool extends AbstractTool
{
	use OwnOptionsTrait;

	public function getName(): string { return 'set_mcp_for_j_options'; }

	public function getDescription(): string
	{
		return 'Change some of MCP for J\'s own settings. Only these can be changed: tool_list_chatgpt '
			. '(auto / compact), tool_list_claude, tool_list_other (auto / full / lean / compact: how big a tool '
			. 'list each AI app gets; it applies the next time the app connects or refreshes its tools. Compact '
			. 'sends every change through one run_write_tool, so tell the user that their app\'s approval for '
			. 'run_write_tool then covers every kind of change), media_max_upload_mb, '
			. 'media_process_images, media_fix_orientation, media_max_dimension, media_strip_metadata, '
			. 'media_convert_webp, media_jpeg_quality, media_webp_quality (how uploaded images are handled), '
			. 'cache_ttl_hours, catalog_show_pro_unavailable (the add-on catalog), hover_reveal_delay_seconds, '
			. 'hover_reveal_hide_seconds (the Dashboard\'s hover-to-reveal). Call get_mcp_for_j_options first '
			. 'for the current values and what is allowed. Send only what you want to change; if any value is '
			. 'refused, nothing is saved. Every change is written to MCP for J\'s Logs. Needs the same right as '
			. 'MCP for J\'s Options screen (Configure ACL & Options, or Super User).';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'required' => ['options'],
			'properties' => [
				'options' => [
					'type'        => 'object',
					'description' => 'The settings to change, as name/value pairs, e.g. {"tool_list_chatgpt": "compact", '
						. '"media_max_dimension": 1920}. On/off settings take "1" or "0".',
				],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	/** The log keeps the names of the settings asked for; what was saved is logged below. */
	public function getSettingsArguments(): array { return ['options']; }

	public function getMcpAnnotations(): array
	{
		return [
			'readOnlyHint'    => false,
			'destructiveHint' => false,
			'idempotentHint'  => true,
			'openWorldHint'   => false,
		];
	}

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		if (($refusal = $this->optionsRightMissing($actor)) !== null) {
			return ToolResult::error('Nothing was saved. ' . $refusal);
		}

		$patch = $arguments['options'] ?? null;

		if (!\is_array($patch)) {
			return ToolResult::error('Nothing was saved. options must be an object of setting names and values, e.g. {"tool_list_chatgpt": "compact"}.');
		}

		$checked = OwnOptions::validate($patch);

		if ($checked['errors'] !== []) {
			return ToolResult::error('Nothing was saved. ' . implode(' ', $checked['errors']));
		}

		$table = new Extension($this->db);
		$id    = (int) $this->db->setQuery(
			$this->db->getQuery(true)
				->select($this->db->quoteName('extension_id'))
				->from($this->db->quoteName('#__extensions'))
				->where($this->db->quoteName('type') . ' = ' . $this->db->quote('component'))
				->where($this->db->quoteName('element') . ' = ' . $this->db->quote('com_csmcpforj'))
		)->loadResult();

		if ($id <= 0) {
			return ToolResult::error('Nothing was saved. MCP for J\'s settings could not be loaded.');
		}

		/*
		 * Read, change and write the row inside one transaction with the row
		 * locked, so an administrator's Options save that lands at the same
		 * moment (switching on read-only mode, say) is never overwritten with
		 * the values read before it. The whole row is loaded after the lock,
		 * and a refused save is rolled back.
		 */
		$this->saved = false;
		$this->db->transactionStart();

		try {
			$result = $this->saveLocked($table, $id, $checked['values'], $actor);

			if ($result->isError) {
				$this->db->transactionRollback();
			} else {
				$this->db->transactionCommit();
			}
		} catch (\Throwable $e) {
			$this->db->transactionRollback();

			throw $e;
		}

		// Only after the commit: cleaned before it, a request running at the
		// same moment could put the old values back in the cache.
		if ($this->saved) {
			$this->clearSystemCache();
		}

		return $result;
	}

	/** Set once saveLocked() has stored the row. */
	private bool $saved = false;

	/**
	 * @param array<string,string|int> $values Validated allowlisted values.
	 */
	private function saveLocked(Extension $table, int $id, array $values, User $actor): ToolResult
	{
		$raw = $this->db->setQuery(
			'SELECT ' . $this->db->quoteName('params') . ' FROM ' . $this->db->quoteName('#__extensions')
			. ' WHERE ' . $this->db->quoteName('extension_id') . ' = ' . (int) $id . ' FOR UPDATE'
		)->loadResult();

		if ($raw === null || !$table->load($id)) {
			return ToolResult::error('Nothing was saved. MCP for J\'s settings could not be loaded.');
		}

		$stored = json_decode((string) $raw, true);
		$stored = \is_array($stored) ? $stored : [];

		$changes = [];

		foreach ($values as $name => $value) {
			$before = OwnOptions::current($name, $stored);

			if ($before !== $value) {
				$changes[$name] = ['before' => $before, 'after' => $value];
			}

			$stored[$name] = $value;
		}

		if ($changes === []) {
			return ToolResult::json([
				'ok'       => true,
				'changed'  => new \stdClass(),
				'message'  => 'Every setting already had that value; nothing was saved.',
				'settings' => $this->describeSettings($stored),
			]);
		}

		$table->params = json_encode((object) $stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

		if (!$table->check()) {
			return ToolResult::error('Nothing was saved. Joomla refused the settings: ' . $table->getError());
		}

		// As the Options screen: other extensions see the save, and MCP for
		// J's own system plugin (ProParamsGuard) keeps the account values.
		PluginHelper::importPlugin('extension');
		$app    = $this->app();
		$vetoes = $app->triggerEvent('onExtensionBeforeSave', ['com_config.component', $table, false]);

		if (\in_array(false, $vetoes, true)) {
			return ToolResult::error('Nothing was saved. A plugin on this site stopped the save (onExtensionBeforeSave). ' . $table->getError());
		}

		if (!$table->store()) {
			return ToolResult::error('Nothing was saved. ' . $table->getError());
		}

		$this->saved = true;
		$app->triggerEvent('onExtensionAfterSave', ['com_config.component', $table, false]);

		$summary = [];

		foreach ($changes as $name => $change) {
			$summary[] = $name . ': ' . $change['before'] . ' → ' . $change['after'];
		}

		ActivityLog::warning('mcp', 'options.changed', 'MCP for J settings changed by ' . $actor->username
			. ' through set_mcp_for_j_options: ' . implode('; ', $summary) . '.', [
				'user_id' => (int) $actor->id,
				'details' => ['changes' => $changes],
				// MCP for J's own settings: which one, from what, to what.
				'no_private_text' => true,
			]);

		$result = [
			'ok'       => true,
			'changed'  => $changes,
			'settings' => $this->describeSettings($stored),
		];

		if (array_intersect(array_keys($changes), ['tool_list_chatgpt', 'tool_list_claude', 'tool_list_other']) !== []) {
			$result['note'] = 'A new tool list size applies the next time the AI app connects or refreshes its tools.';
		}

		return ToolResult::json($result);
	}

	/**
	 * The _system cache group on both clients, where ComponentHelper caches
	 * every component's params (what com_config cleans after an Options save).
	 */
	private function clearSystemCache(): void
	{
		foreach ([JPATH_SITE . '/cache', JPATH_ADMINISTRATOR . '/cache'] as $cacheBase) {
			try {
				Factory::getContainer()->get(CacheControllerFactoryInterface::class)
					->createCacheController('callback', [
						'defaultgroup' => '_system',
						'cachebase'    => $cacheBase,
						'caching'      => true,
					])
					->clean();
			} catch (\Throwable $e) {
				// The change still shows once the cache expires.
			}
		}
	}
}
