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
use Joomla\CMS\Access\Access;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Extension;
use Joomla\CMS\User\User;

/**
 * Changes a component's Options (the settings behind the Options button),
 * stored in #__extensions.params for type=component.
 *
 * Merge only: the patch goes through AbstractTool::mergeJsonPatch(), so only
 * the keys sent change, null deletes a key, and every other saved option is
 * kept. There is no "replace" mode on purpose: wiping a component's Options
 * by accident (e.g. com_users registration settings) is easy and quiet.
 *
 * Joomla's own Options screen goes through com_config's ComponentModel,
 * which depends on the admin request (form state, component path) that the
 * API app does not provide. Since 2.10.0 this tool repeats what that model's
 * save() does instead: Extension table load / check / store, wrapped in
 * onExtensionBeforeSave and onExtensionAfterSave, then clearing the _system
 * cache group (where ComponentHelper caches every component's params) on both
 * the site and administrator caches.
 *
 * Differences from set_plugin_params, deliberately:
 * - `protected` / `locked` are not refused. Nearly every core component is
 *   protected (that only stops uninstalling/disabling it), and Joomla's
 *   Options screen edits them freely. Refusing would block com_content.
 * - `rules` is refused: permissions live in #__assets, not in params, and
 *   have their own Super-User tool (set_component_permission).
 * - com_config is refused: Global Configuration is configuration.php
 *   (set_global_configuration, restricted, since 2.17.0), and com_config's
 *   own row only carries the Text Filters, a security setting kept admin-only.
 * - com_csmcpforj is refused: MCP for J should not change its own
 *   settings (read-only mode, OAuth, the Pro activation values) over MCP.
 * - com_joomlaupdate's updatesource and customurl are refused (the rest of
 *   its options are not): a custom source could list any package for
 *   apply_joomla_update to install as Joomla, and an .xml source is not
 *   signed.
 * - com_users: new_usertype / guest_usergroup may not name a group with
 *   admin rights on the site, and registration may not be switched on while
 *   new users would join one (Security\PrivilegeGuard).
 */
final class SetComponentParamsTool extends AbstractTool
{
	use ComponentOptionsTrait;

	/** Components whose params this tool will not write. */
	private const REFUSED_COMPONENTS = [
		'com_config'    => 'Global Configuration lives in configuration.php, not here: use set_global_configuration (restricted; a Super User switches it on in MCP for J > Options > Restricted tools). com_config\'s own row holds only the Text Filters, which stay admin-only.',
		'com_csmcpforj' => 'MCP for J does not change its own settings over MCP (read-only mode, OAuth sign-in and the Pro activation values live there). Change them in Components > MCP for J > Options. A few harmless ones (tool list size, image handling, catalog cache) can be changed with set_mcp_for_j_options.',
	];

	/**
	 * Single options this tool will not write, by component. Joomla Update's
	 * source decides where the core package comes from: a custom URL could
	 * hand apply_joomla_update any package to install as Joomla itself.
	 */
	public const REFUSED_OPTIONS = [
		'com_joomlaupdate' => ['updatesource', 'customurl'],
	];

	/** The refused option names in $patch (any case), or [] when none is. */
	public static function refusedOptions(string $component, array $patch): array
	{
		$refused = self::REFUSED_OPTIONS[$component] ?? [];

		return array_values(array_filter(
			array_map('strval', array_keys($patch)),
			static fn (string $key): bool => in_array(strtolower(trim($key)), $refused, true)
		));
	}

	public function getName(): string { return 'set_component_params'; }

	public function getDescription(): string
	{
		return 'Change a component\'s Options (the settings behind the Options button in the Joomla '
			. 'admin, e.g. for Articles, Contacts, Users, Media). Required: component (e.g. '
			. '"com_content") and params. Send only the options you want to change; every other '
			. 'saved option is kept. A null value removes the saved option so Joomla falls back to '
			. 'its default. A nested value (a multi-select or subform) is replaced whole. Call '
			. 'get_component_params first to see the option names, choices and current values. '
			. 'Permissions cannot be changed here (use set_component_permission). Global '
			. 'Configuration is not a component option and cannot be changed with this tool, and '
			. 'neither can MCP for J\'s own options or Joomla Update\'s update source. For com_users, new users and guests cannot be '
			. 'put in a group with administrator rights. Super Users only.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'required' => ['component', 'params'],
			'properties' => [
				'component' => [
					'type'        => 'string',
					'description' => 'Component name, e.g. "com_content", "com_contact", "com_users".',
				],
				'params' => [
					'type'        => 'object',
					'description' => 'The options to change, as name/value pairs, e.g. {"show_subcat_image": "1"}. Use the same kind of value the option already has; most Joomla options are saved as strings such as "1" and "0". null removes an option.',
				],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	/** The log keeps the names of the settings, not their text. */
	public function getSettingsArguments(): array { return ['params']; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		if (!$actor->authorise('core.admin')) {
			return ToolResult::error(
				'set_component_params requires Super User (core.admin). The csmcpforj.write grant alone '
				. 'is not sufficient because component options include security settings (user registration '
				. 'and default groups, allowed upload file types, installer settings).'
			);
		}

		$component = $this->requireComponentName($arguments);

		if (isset(self::REFUSED_COMPONENTS[$component])) {
			return ToolResult::error('Refusing to change ' . $component . ': ' . self::REFUSED_COMPONENTS[$component]);
		}

		if (isset(PrivilegeGuard::KEEP_OPTIONS_COMPONENTS[$component])) {
			return ToolResult::error('Refused: ' . $component . '\'s options are not changed through MCP: '
				. PrivilegeGuard::KEEP_OPTIONS_COMPONENTS[$component] . '. Tell the user: a Super User can change them in the Joomla admin.');
		}

		$patch = $arguments['params'] ?? null;

		if (!is_array($patch) || ($patch !== [] && array_is_list($patch))) {
			return ToolResult::error('params must be an object of option names and values, e.g. {"show_subcat_image": "1"}.');
		}

		if ($patch === []) {
			return ToolResult::error('params is empty: nothing to change. Pass the options to change, e.g. {"show_subcat_image": "1"}.');
		}

		foreach (array_keys($patch) as $key) {
			if (!is_string($key) || trim($key) === '') {
				return ToolResult::error('Every key in params must be an option name.');
			}
		}

		if (array_key_exists('rules', $patch)) {
			return ToolResult::error(
				'params must not contain "rules". Permissions are stored separately from component options; '
				. 'use list_component_permissions and set_component_permission to change them.'
			);
		}

		if ($refusedKeys = self::refusedOptions($component, $patch)) {
			return ToolResult::error(
				'Nothing was saved. ' . implode(', ', $refusedKeys) . ' cannot be changed over MCP: Joomla Update\'s '
				. 'source decides where Joomla\'s own files come from. Tell the user to change it in System → Update: '
				. 'Joomla → Options if they mean to. The other Joomla Update options can be changed here.'
			);
		}

		$row = $this->loadComponentRow($component);

		if ($row === null) {
			return ToolResult::error('Component not installed: ' . $component . '. Use list_extensions with type "component" to see what is installed.');
		}

		$stored = $this->decodeParams($row['params'] ?? null);
		$patch  = $this->matchStoredTypes($stored, $patch);

		// New users and guests never join an admin group through MCP.
		if ($component === 'com_users') {
			$refusal = PrivilegeGuard::userOptionsRefusal($stored, $patch, static function (int $groupId): bool {
				foreach (PrivilegeGuard::ADMIN_GROUP_ACTIONS as $action) {
					if (Access::checkGroup($groupId, $action)) {
						return true;
					}
				}

				return false;
			});

			if ($refusal !== null) {
				return ToolResult::error($refusal);
			}
		}

		$merged = $this->mergeJsonPatch($stored, $patch);

		$changed = [];
		$removed = [];
		$before  = [];

		foreach ($patch as $key => $value) {
			$before[$key] = $stored[$key] ?? null;

			if ($value === null) {
				$removed[] = $key;
			} else {
				$changed[] = $key;
			}
		}

		/*
		 * Saved the way com_config's ComponentModel::save() saves the Options
		 * screen: through the Extension table, with onExtensionBeforeSave /
		 * onExtensionAfterSave (context "com_config.component") around the
		 * store, so other extensions see the save exactly as from the admin
		 * (field review Q5, Tim 2026-10-28). A plugin can veto the save by
		 * returning false, as it can in the admin.
		 */
		$table = new Extension($this->db);

		if (!$table->load((int) $row['extension_id'])) {
			return ToolResult::error('Could not load ' . $component . '\'s extension row: ' . $table->getError());
		}

		$table->params = json_encode($merged ?: new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

		if (!$table->check()) {
			return ToolResult::error('Joomla refused the options for ' . $component . ': ' . $table->getError());
		}

		PluginHelper::importPlugin('extension');
		$app     = $this->app();
		$context = 'com_config.component';
		$vetoes  = $app->triggerEvent('onExtensionBeforeSave', [$context, $table, false]);

		if (\in_array(false, $vetoes, true)) {
			return ToolResult::error('A plugin on this site stopped the save of ' . $component . '\'s options (onExtensionBeforeSave). ' . $table->getError());
		}

		if (!$table->store()) {
			return ToolResult::error('Could not save ' . $component . '\'s options: ' . $table->getError());
		}

		$app->triggerEvent('onExtensionAfterSave', [$context, $table, false]);

		$result = [
			'ok'            => true,
			'extension_id'  => (int) $row['extension_id'],
			'component'     => $component,
			'changed_keys'  => $changed,
			'removed_keys'  => $removed,
			'before'        => $before,
			'params'        => $merged ?: new \stdClass(),
			'cache_cleared' => $this->clearSystemCache(),
		];

		// Warn (not refuse) about names the component does not declare: most
		// are typos, but components can keep their own undeclared values here.
		$definitions = $this->readConfigXmlOptions($component);

		if ($definitions !== null) {
			$declared = [];

			foreach ($definitions as $definition) {
				$declared[explode('.', (string) $definition['name'])[0]] = true;
			}

			$unknown = array_values(array_filter(
				array_keys($patch),
				static fn (string $key): bool => !isset($declared[$key])
			));

			if ($unknown) {
				$result['unknown_keys'] = $unknown;
				$result['warning']      = 'These option names are not declared in ' . $component . '\'s Options screen, so the '
					. 'component may ignore them: ' . implode(', ', $unknown) . '. They were saved anyway. Check the '
					. 'spelling with get_component_params, and send null for a key to remove it.';
			}
		}

		return ToolResult::json($result);
	}

	/**
	 * Joomla's Options screen posts form values, so most options are saved
	 * as strings ("1", "0", "10"). An AI tends to send 1 / true instead. Bring
	 * scalar values into line so code that compares strictly keeps working:
	 * true/false always become "1"/"0" (Joomla never saves booleans); numbers
	 * become strings unless the saved value is already a number (fields with
	 * filter="integer" save real integers).
	 *
	 * @param array<string, mixed> $stored
	 * @param array<string, mixed> $patch
	 *
	 * @return array<string, mixed>
	 */
	private function matchStoredTypes(array $stored, array $patch): array
	{
		foreach ($patch as $key => $value) {
			if (is_bool($value)) {
				$patch[$key] = $value ? '1' : '0';
				continue;
			}

			if ((is_int($value) || is_float($value))
				&& !(array_key_exists($key, $stored) && (is_int($stored[$key]) || is_float($stored[$key])))) {
				$patch[$key] = (string) $value;
			}
		}

		return $patch;
	}

	/**
	 * Clear the _system cache group on both clients. ComponentHelper caches
	 * every component's params there, so with caching on a change would not
	 * show until the cache expired. Same group com_config's ComponentModel
	 * cleans after saving the Options screen.
	 */
	private function clearSystemCache(): bool
	{
		$ok = true;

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
				$ok = false;
			}
		}

		return $ok;
	}
}
