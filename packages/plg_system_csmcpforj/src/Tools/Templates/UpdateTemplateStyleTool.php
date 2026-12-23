<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Templates;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\Form\Field\SubformField;
use Joomla\CMS\Form\Form;
use Joomla\CMS\User\User;
use Joomla\Registry\Registry;

/**
 * Update a template style: title, params, the Default ("home") setting and the
 * Menu Assignment tab. Equivalent to clicking Save on a style under System →
 * Site/Administrator Template Styles. Pass-through semantics for params — the
 * AI is responsible for using the right param names for the specific template
 * (Cassiopeia exposes different params than Atum, etc.).
 *
 * Merge behaviour: the supplied params object is MERGED into the existing
 * params, not REPLACED. To unset a param, pass it with value null. This matches
 * what set_plugin_params does on the plugin params surface so the AI doesn't
 * have to learn two different write semantics.
 *
 * Field parity with Joomla 6.2.0's style edit screen (com_templates/forms/
 * style.xml + style_site.xml / style_administrator.xml + the template's own
 * templateDetails.xml <config>), reviewed 2026-10-20:
 *   - title, params: as before.
 *   - home (added 2026-10-20): "1" default for all languages, "0" not a
 *     default, or (site styles on a multilingual site) a content-language code
 *     to make it the default for that language. Mirrors StyleTable::bind() and
 *     ::store(): the all-languages default cannot be switched off here (make
 *     another style the default instead), and setting a value clears it from
 *     whichever other style of the same client held it.
 *   - assigned_menu_item_ids (added 2026-10-20, site styles): the Menu
 *     Assignment tab, with StyleModel::save()'s replace semantics, but ONLY
 *     when supplied (see below). Menu items checked out by someone else are
 *     skipped, as Joomla skips them, and reported.
 *   - Not exposed: template and client_id (read-only on the edit screen),
 *     inheritable and parent (hidden read-only fields the installer sets for
 *     child templates; get_template_style returns them).
 *
 * Permissions (#45), as the style edit screen: Edit on Templates (plus its
 * Access Administration Interface); changing the default needs Edit State
 * (StyleModel::getForm() unsets `home` without it). A user who isn't a Super
 * User may only set params the style's own form has (the template's
 * templateDetails.xml <config> plus fields plugins add): Joomla's form drops
 * any other key, and such keys are how some frameworks point a style at
 * another layout (Gantry's `configuration` outline). Their values also go
 * through each field's own filter and validation rule, as the form's do: a
 * template prints some params straight into the page (Atum's colours,
 * Cassiopeia's fonts), in the administrator too, so an unfiltered value there
 * would run as script in a Super User's session.
 *
 * @partial-save-safe Safe because this tool saves the row through
 * StyleTable (bind/check/store, so onTableBeforeStore listeners see it) and
 * never calls StyleModel::save(). Keep it that way: for a site
 * style, StyleModel::save() rewrites #__menu.template_style_id from
 * $data['assigned'] and, when that key is missing, removes the style from
 * EVERY menu item it was assigned to ("If unassigned then all existing maps
 * will be removed"). Routing this tool through the model would silently
 * reassign those pages to the default template. Verified behaviourally on
 * Joomla 6.1.4, 2026-10-09: changed only `title`, diffed all 8 fields,
 * restored the title, nothing else moved; reason re-checked 2026-10-15
 * against the model source during the related-table sweep, and again
 * 2026-10-20 against 6.2.0 when home and assigned_menu_item_ids were added:
 * each column is written only when its argument is supplied, and #__menu is
 * touched only when assigned_menu_item_ids is supplied.
 */
final class UpdateTemplateStyleTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'update_template_style'; }

	public function getDescription(): string
	{
		return 'Update a template style\'s title, params, default setting or menu assignment. '
			. 'Equivalent to Save under System → Site/Administrator Template Styles. Params are '
			. 'MERGED into the existing params object (not replaced) — pass only the keys you want '
			. 'to change. To unset a key, pass it with a null value. Param names vary per template '
			. '(Cassiopeia has colourScheme/stickyHeader/etc.; Atum has different ones); call '
			. 'get_template_style first to see what\'s currently set. home: "1" makes it the '
			. 'default for all languages (same as set_default_template_style), a language code such '
			. 'as "en-GB" makes a site style the default for that language on a multilingual site, '
			. '"0" removes a per-language default (the all-languages default cannot be removed — '
			. 'make another style the default instead). assigned_menu_item_ids (site styles only) '
			. 'REPLACES the list of menu items that use this style, like the Menu Assignment tab: '
			. 'items left out go back to the default style; [] unassigns all; omit it to leave '
			. 'assignments alone. Per-item assignment is also possible with update_menu_item '
			. '(template_style_id).';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'required' => ['id'],
			'properties' => [
				'id'     => ['type' => 'integer', 'description' => 'Template style id from list_template_styles / get_template_style.'],
				'title'  => ['type' => 'string', 'description' => 'Optional. New style title.'],
				'params' => [
					'type'                 => 'object',
					'description'          => 'Optional. Params to merge into the existing params blob. Null values delete the key.',
					'additionalProperties' => true,
				],
				'home'   => [
					'type'        => 'string',
					'description' => 'Optional. "1" default for all languages, "0" not a default, or a content language code (e.g. "en-GB", site styles only) to make it that language\'s default.',
				],
				'assigned_menu_item_ids' => [
					'type'        => 'array',
					'items'       => ['type' => 'integer'],
					'description' => 'Optional, site styles only. The complete list of menu item ids that should use this style; replaces the current list. [] unassigns all.',
				],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		// Joomla's Style edit screen: Access Administration Interface + Edit on com_templates.
		$this->requireCoreAction($actor, 'core.edit', 'com_templates', 'edit template styles');

		$id = $this->requirePositiveInt($arguments, 'id');

		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['id', 'template', 'client_id', 'home', 'title', 'params', 'parent']))
			->from($this->db->quoteName('#__template_styles'))
			->where($this->db->quoteName('id') . ' = ' . $id);

		$row = $this->db->setQuery($query)->loadAssoc();
		if (!$row) {
			return ToolResult::error('Template style ' . $id . ' not found.');
		}

		$clientId      = (int) $row['client_id'];
		$updates       = [];
		$newTitle      = isset($arguments['title']) && $arguments['title'] !== '' ? $this->coreCleanTitle($arguments['title']) : null;
		$paramsPatch   = $arguments['params'] ?? null;
		$paramsChanged = false;
		$filtered      = [];

		if ($newTitle !== null && $newTitle !== (string) $row['title']) {
			$updates['title'] = $newTitle;
		}

		if (is_array($paramsPatch)) {
			if ($paramsPatch !== [] && !$actor->authorise('core.admin')) {
				$sent        = $paramsPatch;
				$paramsPatch = $this->filterParamsThroughForm($row, $paramsPatch);

				foreach ($sent as $name => $value) {
					if ((is_string($value) && $paramsPatch[$name] !== $value) || (is_array($value) && $paramsPatch[$name] != $value)) {
						$filtered[] = (string) $name;
					}
				}
			}

			$updates['params'] = (new Registry($this->mergeJsonPatch((string) ($row['params'] ?? ''), $paramsPatch)))->toString();
			$paramsChanged     = true;
		}

		if (array_key_exists('home', $arguments)) {
			$home = $this->validateHome($arguments['home'], $row);
			if ($home !== (string) $row['home']) {
				// StyleModel::getForm() unsets `home` for anyone without Edit
				// State on Templates; refuse it here instead of dropping it.
				$this->requireCoreAction($actor, 'core.edit.state', 'com_templates', 'change which template style is the default');
				$updates['home'] = $home;
			}
		}

		$assigned = null;
		if (array_key_exists('assigned_menu_item_ids', $arguments)) {
			// Joomla only shows and saves the Menus Assignment tab for someone
			// with Edit State on Templates and Edit on Menus (StyleModel::save(),
			// style/edit.php).
			$this->requireCoreAction($actor, 'core.edit.state', 'com_templates', 'assign template styles to menu items');
			if (!$actor->authorise('core.edit', 'com_menus')) {
				return ToolResult::error(
					'Permission denied: assigning a template style to menu items needs the "Edit" permission on Menus '
					. 'in Joomla, the same as the Menus Assignment tab in the Joomla admin. Your account does not have it.'
				);
			}

			$assigned = $this->validateAssignment($arguments['assigned_menu_item_ids'], $clientId);
		}

		if ($updates === [] && $assigned === null) {
			return ToolResult::json([
				'ok'      => true,
				'id'      => $id,
				'noop'    => true,
				'message' => 'No changes supplied (omit title, params, home and assigned_menu_item_ids to call no-op intentionally).',
			]);
		}

		$assignResult = null;

		$this->db->transactionStart();
		try {
			if ($updates !== []) {
				$this->storeThroughTable($id, $updates + ['home' => (string) $row['home']]);
			}

			if ($assigned !== null) {
				$assignResult = $this->writeAssignment($id, $assigned, (int) $actor->id);
			}

			$this->db->transactionCommit();
		} catch (\Throwable $e) {
			$this->db->transactionRollback();
			throw $e;
		}

		$response = [
			'ok'             => true,
			'id'             => $id,
			'template'       => $row['template'],
			'client_id'      => $clientId,
			'title_changed'  => isset($updates['title']),
			'params_changed' => $paramsChanged,
			'home_changed'   => isset($updates['home']),
		];
		if (isset($updates['home'])) {
			$response['home'] = $updates['home'];
		}
		if ($filtered !== []) {
			$response['params_filtered'] = $filtered;
			$response['note']            = 'Joomla\'s form filter changed the params_filtered values before saving. Read the style back to see what was stored.';
		}
		if ($assignResult !== null) {
			$response += $assignResult;
		}

		return ToolResult::json($response);
	}

	/**
	 * Save title / params / home through Joomla's StyleTable rather than a
	 * bare UPDATE: bind() keeps the all-languages default from being unset,
	 * store() moves `home` off whichever other style held the same value, and
	 * onTableBeforeStore listeners (an add-on guarding its framework's
	 * params) get to see and refuse the change. Never StyleModel::save(): see
	 * the class comment.
	 *
	 * @param array<string, string> $values
	 */
	private function storeThroughTable(int $id, array $values): void
	{
		$table = $this->getModel('com_templates', 'Style')->getTable();

		if (!$table->load($id)) {
			throw new \RuntimeException('Template style ' . $id . ' could not be loaded: ' . $table->getError());
		}

		if (!$table->bind($values) || !$table->check() || !$table->store()) {
			throw new \RuntimeException('Joomla refused the template style: ' . $table->getError());
		}
	}

	/**
	 * Joomla's style edit screen saves only the params its form has: the
	 * template's own templateDetails.xml <config> plus fields plugins add in
	 * onContentPrepareForm (StyleModel::preprocessForm()). Any other key is
	 * dropped. For a user who isn't a Super User, refuse such keys instead of
	 * storing them: a framework template can keep a pointer there (Gantry 5's
	 * `configuration` names the outline a style renders), and pointing it at
	 * another outline is not something Joomla's screen allows.
	 *
	 * What is left goes through the field's filter and validation rule, exactly
	 * as Form::filter() and Form::validate() run them on the edit screen. Only
	 * the params in this call: an old stored value isn't this call's business.
	 *
	 * @param array<string, mixed> $patch param => value (null removes the param)
	 * @return array<string, mixed> the values to store
	 */
	private function filterParamsThroughForm(array $row, array $patch): array
	{
		$template = (string) $row['template'];

		try {
			$form = $this->getModel('com_templates', 'Style')->getForm([
				'client_id' => (int) $row['client_id'],
				'template'  => $template,
				'parent'    => (string) ($row['parent'] ?? ''),
				'home'      => (string) $row['home'],
			], false);
		} catch (\Throwable) {
			$form = false;
		}

		if (!$form instanceof Form) {
			throw new McpException(-32002, 'Permission denied: the style form of the template "' . $template
				. '" could not be loaded, so only a Super User can change this style\'s params.');
		}

		// What the rules see around the field: the stored params with this change.
		$stored  = (new Registry((string) ($row['params'] ?? '')))->toArray();
		$context = new Registry(['params' => (new Registry($this->mergeJsonPatch((string) ($row['params'] ?? ''), $patch)))->toArray()]);

		return $this->filterParamsGroup($form, 'params', $template, $patch, $stored, $context);
	}

	/**
	 * One level of params: the fields directly in $group, and the groups nested
	 * in it (<fields name="…"> inside the config's own <fields>).
	 *
	 * @param array<string, mixed> $patch
	 * @param array<string, mixed> $stored the values stored at this level
	 * @return array<string, mixed>
	 */
	private function filterParamsGroup(Form $form, string $group, string $template, array $patch, array $stored, Registry $context): array
	{
		$fields = [];
		$nested = [];

		foreach ($form->getGroup($group, true) as $field) {
			$in = (string) $field->group;

			if ($in === $group) {
				$fields[(string) $field->fieldname] = $field;
			} elseif (str_starts_with($in, $group . '.')) {
				$nested[explode('.', substr($in, strlen($group) + 1), 2)[0]] = true;
			}
		}

		$allowed = array_map('strval', array_keys($fields + $nested));
		$outside = array_values(array_diff(array_map('strval', array_keys($patch)), $allowed));

		if ($outside !== []) {
			throw new McpException(-32002, 'Permission denied: nothing was saved. The "' . $template . '" style form has no field '
				. implode(', ', $outside) . ($group === 'params' ? '' : ' in ' . substr($group, 7)) . ', so only a Super User can set '
				. (count($outside) === 1 ? 'it' : 'them') . ' (Joomla\'s own style screen drops params its form doesn\'t have). '
				. ($allowed === [] ? 'This template\'s style form has no params fields.' : 'Params on the form: ' . implode(', ', $allowed) . '.'));
		}

		$clean = [];

		foreach ($patch as $name => $value) {
			if ($value === null) {
				$clean[$name] = null;

				continue;
			}

			$refusal = new McpException(-32602, 'Nothing was saved. The "' . $template . '" style form doesn\'t accept this value for ' . $name . '.');

			if (!isset($fields[(string) $name])) {
				if (!is_array($value)) {
					throw $refusal;
				}

				// Stored as sent, like any other param: the group is replaced, not merged.
				$clean[$name] = array_filter(
					$this->filterParamsGroup($form, $group . '.' . $name, $template, $value, (array) ($stored[$name] ?? []), $context),
					static fn (mixed $inner): bool => $inner !== null
				);

				continue;
			}

			$field = $fields[(string) $name];

			// A list where the form has one value: templates print it as text
			// and break the page. A field that already stores a list may keep one.
			if (is_array($value) && ((!$field->multiple && !$field instanceof SubformField && !is_array($stored[$name] ?? null))
				|| !self::plainParamKeys($value))) {
				throw $refusal;
			}

			// The form posts switches as "1" / "0".
			$value = $field->filter(is_bool($value) ? ($value ? '1' : '0') : $value, $group, $context);
			$valid = $field->validate($value, $group, $context);

			// Again after the filter: a repeatable field turns text into a list there.
			if ($value === null || $valid instanceof \Throwable || $valid === false
				|| ((is_array($value) || is_object($value)) && !self::plainParamKeys((array) $value))) {
				throw $refusal;
			}

			$clean[$name] = $value;
		}

		return $clean;
	}

	/** No markup in the keys of a list value: field filters only look at the values. */
	private static function plainParamKeys(array $value): bool
	{
		foreach ($value as $key => $item) {
			if (preg_match('/[<>"\'&]/', (string) $key) === 1 || ((is_array($item) || is_object($item)) && !self::plainParamKeys((array) $item))) {
				return false;
			}
		}

		return true;
	}

	/**
	 * home is char(7): '0', '1', or a content-language code (site styles on a
	 * multilingual site). Mirrors the checks Joomla 6.2 makes on the edit screen
	 * and in StyleTable / StyleModel::setHome().
	 */
	private function validateHome(mixed $value, array $row): string
	{
		if (!is_scalar($value)) {
			throw new McpException(-32602, 'home must be "1", "0" or a content language code such as "en-GB".');
		}

		$home    = trim((string) $value);
		$current = (string) $row['home'];

		if ($home === $current) {
			return $home;
		}

		if ($home === '') {
			throw new McpException(-32602, 'home must be "1", "0" or a content language code such as "en-GB".');
		}

		if ($current === '1') {
			throw new McpException(-32602, 'Style ' . $row['id'] . ' is the default style for all languages; that cannot be '
				. 'switched off or narrowed to one language. Make another style the default with '
				. 'set_default_template_style instead.');
		}

		if ($home === '0') {
			return '0';
		}

		if ($home !== '1') {
			if ((int) $row['client_id'] !== 0) {
				throw new McpException(-32602, 'Administrator template styles can only have home "1" or "0".');
			}

			$known = (int) $this->db->setQuery(
				$this->db->getQuery(true)
					->select('COUNT(*)')
					->from($this->db->quoteName('#__languages'))
					->where($this->db->quoteName('lang_code') . ' = ' . $this->db->quote($home))
			)->loadResult();
			if ($known === 0) {
				throw new McpException(-32602, 'home: no content language "' . $home . '" exists on this site. '
					. 'Use list_content_languages to see the language codes.');
			}
		}

		// StyleModel::setHome() and save() both refuse a disabled template.
		$enabled = $this->db->setQuery(
			$this->db->getQuery(true)
				->select($this->db->quoteName('enabled'))
				->from($this->db->quoteName('#__extensions'))
				->where($this->db->quoteName('type') . ' = ' . $this->db->quote('template'))
				->where($this->db->quoteName('element') . ' = ' . $this->db->quote((string) $row['template']))
				->where($this->db->quoteName('client_id') . ' = ' . (int) $row['client_id'])
		)->loadResult();
		if ($enabled !== null && (int) $enabled === 0) {
			throw new McpException(-32602, 'The template "' . $row['template'] . '" is disabled, so this style cannot be '
				. 'made a default. Enable the template first (set_extension_enabled).');
		}

		return $home;
	}

	/** @return int[] */
	private function validateAssignment(mixed $value, int $clientId): array
	{
		if ($clientId !== 0) {
			throw new McpException(-32602, 'assigned_menu_item_ids applies to site template styles only.');
		}
		if (!is_array($value) || ($value !== [] && !array_is_list($value))) {
			throw new McpException(-32602, 'assigned_menu_item_ids must be an array of menu item ids ([] unassigns all).');
		}

		$ids = [];
		foreach ($value as $v) {
			if (!is_numeric($v) || (int) $v <= 0) {
				throw new McpException(-32602, 'assigned_menu_item_ids must contain only positive menu item ids; got ' . json_encode($v) . '.');
			}
			$ids[(int) $v] = (int) $v;
		}
		$ids = array_values($ids);

		if ($ids !== []) {
			$found = array_map('intval', $this->db->setQuery(
				$this->db->getQuery(true)
					->select($this->db->quoteName('id'))
					->from($this->db->quoteName('#__menu'))
					->whereIn($this->db->quoteName('id'), $ids)
					->where($this->db->quoteName('client_id') . ' = 0')
			)->loadColumn() ?: []);
			$missing = array_values(array_diff($ids, $found));
			if ($missing !== []) {
				throw new McpException(-32602, 'assigned_menu_item_ids: no site menu item with id ' . implode(', ', $missing)
					. '. Use list_menu_items to find the ids.');
			}
		}

		return $ids;
	}

	/**
	 * The Menu Assignment write from StyleModel::save() (Joomla 6.2.0): point
	 * the listed items at this style, and send every other item that used it
	 * back to the default (template_style_id 0). Items checked out by another
	 * user are left alone, as Joomla leaves them.
	 */
	private function writeAssignment(int $styleId, array $ids, int $actorId): array
	{
		$db        = $this->db;
		$notLocked = '(' . $db->quoteName('checked_out') . ' IS NULL OR ' . $db->quoteName('checked_out') . ' = 0 OR '
			. $db->quoteName('checked_out') . ' = ' . $actorId . ')';

		$assignedCount = 0;
		if ($ids !== []) {
			$db->setQuery(
				$db->getQuery(true)
					->update($db->quoteName('#__menu'))
					->set($db->quoteName('template_style_id') . ' = ' . $styleId)
					->whereIn($db->quoteName('id'), $ids)
					->where($db->quoteName('template_style_id') . ' != ' . $styleId)
					->where($notLocked)
			)->execute();
			$assignedCount = (int) $db->getAffectedRows();
		}

		$unassign = $db->getQuery(true)
			->update($db->quoteName('#__menu'))
			->set($db->quoteName('template_style_id') . ' = 0')
			->where($db->quoteName('template_style_id') . ' = ' . $styleId)
			->where($db->quoteName('client_id') . ' = 0')
			->where($notLocked);
		if ($ids !== []) {
			$unassign->whereNotIn($db->quoteName('id'), $ids);
		}
		$db->setQuery($unassign)->execute();
		$unassignedCount = (int) $db->getAffectedRows();

		$skipped = [];
		if ($ids !== []) {
			$skipped = array_map('intval', $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName('id'))
					->from($db->quoteName('#__menu'))
					->whereIn($db->quoteName('id'), $ids)
					->where($db->quoteName('template_style_id') . ' != ' . $styleId)
			)->loadColumn() ?: []);
		}

		$result = [
			'menu_items_assigned'   => $assignedCount,
			'menu_items_unassigned' => $unassignedCount,
		];
		if ($skipped !== []) {
			$result['menu_items_skipped_checked_out'] = $skipped;
		}

		return $result;
	}
}
