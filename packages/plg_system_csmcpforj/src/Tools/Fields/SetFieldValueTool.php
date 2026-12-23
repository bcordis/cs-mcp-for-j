<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Fields;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\ArticleAclTrait;
use Cybersalt\Plugin\System\Csmcpforj\Tools\Users\UsersAclTrait;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * Sets a custom field's value on a specific item (e.g. an article) by writing
 * #__fields_values directly, the table Joomla's FieldModel::setFieldValue()
 * writes.
 *
 * Joomla stores one row per value: a text field has one row, a checkboxes
 * field or a multiple-select list has one row per ticked option. So:
 *   - `value` (a string) sets a single-value field. With exactly one stored
 *     row it is updated in place; with none a row is inserted. If the item
 *     had SEVERAL rows (a multi-value field), they are replaced by the one
 *     value. Until 2026-10-20 every row was overwritten with the same value,
 *     leaving duplicates behind.
 *   - `values` (an array of strings) replaces all rows with one row per
 *     value, as FieldModel::setFieldValue() does for multiple values. An
 *     empty array removes the item's value, so the field falls back to its
 *     default value, as when the box is cleared on the edit screen.
 *
 * Permissions are the item's edit screen's: the field's "Edit Custom Field
 * Value" and Access level, plus the right to edit the item itself (an article,
 * a user, a contact or a category; other contexts need a Super User). The item
 * must exist. Values go through the field's Filter as on that screen.
 */
final class SetFieldValueTool extends AbstractTool
{
	use ArticleAclTrait;
	use UsersAclTrait;
	use FieldValueSafetyTrait;
	use FieldValuesTrait;

	/** @var array<string, Form> One-field forms by filter, built once per call. */
	private array $filterForms = [];

	public function getName(): string { return 'set_custom_field_value'; }

	public function getDescription(): string
	{
		return 'Set a custom field value on an item (article/user/contact/...). Required: '
			. 'field_id, item_id, and either value (a string, for single-value fields) or values '
			. '(an array of strings, for checkboxes, multiple-select lists and other multi-value '
			. 'fields; replaces every stored value). An empty value ("" or []) removes the stored value '
			. 'so the field falls back to its default, as when it is cleared in the Joomla admin. '
			. 'Respects the field\'s "Edit Custom Field Value" permission and Access level, and needs the right to edit the item, '
			. 'as on its Joomla edit screen; text values go through the field\'s Filter (Text Filters by default). Subform values are one JSON string in value. Use list_custom_fields to '
			. 'find a field id and its context — the item_id is the id of the row in that context '
			. '(e.g. #__content.id for com_content.article). Read the stored values back with get_custom_field_values.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'required' => ['field_id', 'item_id'],
			'properties' => [
				'field_id' => ['type' => 'integer'],
				'item_id'  => ['type' => 'integer'],
				'value'    => ['type' => 'string', 'description' => 'The value, for a single-value field. Give this or values, not both.'],
				'values'   => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'All the values, for a multi-value field (one per ticked option). Replaces every stored value; [] removes the value.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$fieldId = $this->requirePositiveInt($arguments, 'field_id');
		$itemId  = $this->requirePositiveInt($arguments, 'item_id');

		$hasValue  = array_key_exists('value', $arguments);
		$hasValues = array_key_exists('values', $arguments);
		if ($hasValue === $hasValues) {
			throw new McpException(-32602, 'Give either value (a string) or values (an array of strings), not both and not neither.');
		}

		$field = $this->db->setQuery(
			$this->db->getQuery(true)
				->select($this->db->quoteName(['f.id', 'f.type', 'f.context', 'f.access', 'f.fieldparams', 'f.state', 'f.group_id', 'f.language', 'f.only_use_in_subform']))
				->select($this->db->quoteName(['g.state', 'g.access'], ['group_state', 'group_access']))
				->from($this->db->quoteName('#__fields', 'f'))
				->join('LEFT', $this->db->quoteName('#__fields_groups', 'g') . ' ON ' . $this->db->quoteName('g.id') . ' = ' . $this->db->quoteName('f.group_id'))
				->where($this->db->quoteName('f.id') . ' = ' . $fieldId)
		)->loadAssoc();
		if (!$field) {
			return ToolResult::error('Custom field ' . $fieldId . ' not found.');
		}

		// Joomla's per-field "Edit Custom Field Value" permission, as
		// FieldsHelper::canEditFieldValue() checks it on the edit screen. Until
		// 2.10.0 this tool skipped it, so a field locked to some groups could
		// still be filled in through MCP.
		$component = explode('.', (string) $field['context'])[0];
		if (!$actor->authorise('core.edit.value', $component . '.field.' . $fieldId)) {
			return ToolResult::error(
				'Permission denied: custom field ' . $fieldId . ' is locked by its "Edit Custom Field Value" permission, '
				. 'and your account is not allowed to change its value. This is the same rule as in the Joomla admin.'
			);
		}

		// The edit screen only shows fields whose Access level the user can
		// view (FieldsModel); Super Users see them all.
		if (!$actor->authorise('core.admin') && !in_array((int) $field['access'], array_map('intval', $actor->getAuthorisedViewLevels()), true)) {
			return ToolResult::error('Permission denied: custom field ' . $fieldId . ' has an Access level your account cannot view, '
				. 'so it is not on the edit screen for you. This is the same rule as in the Joomla admin.');
		}

		// The edit screen also leaves out unpublished fields, and fields in a
		// field group that is unpublished or in an Access level the user can't
		// view (FieldsModel's filters); Super Users are not limited here.
		if (!$actor->authorise('core.admin')) {
			$levels = array_map('intval', $actor->getAuthorisedViewLevels());
			$inGroup = (int) $field['group_id'] > 0 && $field['group_state'] !== null;

			if ((int) $field['state'] !== 1
				|| ($inGroup && ((int) $field['group_state'] !== 1 || !in_array((int) $field['group_access'], $levels, true)))) {
				return ToolResult::error('Permission denied: custom field ' . $fieldId . ' is unpublished, or its field group is unpublished '
					. 'or has an Access level your account cannot view, so it is not on the edit screen for you. This is the same rule as in the Joomla admin.');
			}
		}

		// The item must exist and the caller must be allowed to edit it.
		$this->requireCanEditFieldItem($actor, (string) $field['context'], $itemId);

		if (!$actor->authorise('core.admin') && !$this->fieldOnItemScreen($field, $itemId)) {
			return ToolResult::error('Custom field ' . $fieldId . ' is not on this item\'s edit screen: it is for other categories or '
				. 'another language, or only for use in a subform.');
		}

		if ($hasValues) {
			if (!is_array($arguments['values']) || !array_is_list($arguments['values'])) {
				throw new McpException(-32602, 'values must be an array of strings.');
			}
			$values = [];
			foreach ($arguments['values'] as $v) {
				if (!is_scalar($v)) {
					throw new McpException(-32602, 'values must contain only strings; got ' . json_encode($v) . '.');
				}
				$values[] = (string) $v;
			}
		} else {
			if (!is_scalar($arguments['value']) && $arguments['value'] !== null) {
				throw new McpException(-32602, 'value must be a string; for several values use values.');
			}
			$values = [(string) ($arguments['value'] ?? '')];

			// An empty value removes the stored row, as Joomla does when a
			// field is cleared on the edit screen (plg_system_fields turns ""
			// into null, and FieldModel::setFieldValue() then deletes). The
			// field falls back to its default value. Field review Q7, Tim
			// 2026-10-28. Until 2.10.0 an empty string was stored instead.
			if ($values[0] === '') {
				$values = [];
			}
		}

		$values = $this->filterFieldValues($field, $values);

		// A single value the filter emptied is a cleared field, as above.
		if (!$hasValues && $values === ['']) {
			$values = [];
		}

		$where = [
			$this->db->quoteName('field_id') . ' = ' . $fieldId,
			$this->db->quoteName('item_id') . ' = ' . $this->db->quote((string) $itemId),
		];

		$existingRows = (int) $this->db->setQuery(
			$this->db->getQuery(true)
				->select('COUNT(*)')
				->from($this->db->quoteName('#__fields_values'))
				->where($where)
		)->loadResult();

		$this->db->transactionStart();
		try {
			if (!$hasValues && $existingRows === 1 && $values !== []) {
				// Single value over a single stored row: update in place.
				$this->db->setQuery(
					$this->db->getQuery(true)
						->update($this->db->quoteName('#__fields_values'))
						->set($this->db->quoteName('value') . ' = ' . $this->db->quote($values[0]))
						->where($where)
				)->execute();
			} else {
				if ($existingRows > 0) {
					$this->db->setQuery(
						$this->db->getQuery(true)
							->delete($this->db->quoteName('#__fields_values'))
							->where($where)
					)->execute();
				}
				foreach ($values as $v) {
					$this->db->setQuery(
						$this->db->getQuery(true)
							->insert($this->db->quoteName('#__fields_values'))
							->columns($this->db->quoteName(['field_id', 'item_id', 'value']))
							->values($fieldId . ', ' . $this->db->quote((string) $itemId) . ', ' . $this->db->quote($v))
					)->execute();
				}
			}
			$this->db->transactionCommit();
		} catch (\Throwable $e) {
			$this->db->transactionRollback();
			throw $e;
		}

		// FieldsHelper caches field values per request; clear it so anything
		// later in this request (another tool in a batch) sees the new value.
		$helper = 'Joomla\\Component\\Fields\\Administrator\\Helper\\FieldsHelper';
		if (class_exists($helper) && method_exists($helper, 'clearFieldsCache')) {
			$helper::clearFieldsCache();
		}

		return ToolResult::json([
			'ok'           => true,
			'field_id'     => $fieldId,
			'item_id'      => $itemId,
			'context'      => $field['context'],
			'values_count' => count($values),
		]);
	}

	/**
	 * Whether the item's edit screen has the field: not one that is only for
	 * subforms, for the item's language, and for its category (FieldsModel).
	 *
	 * @param array<string, mixed> $field
	 */
	private function fieldOnItemScreen(array $field, int $itemId): bool
	{
		if ((int) ($field['only_use_in_subform'] ?? 0) === 1) {
			return false;
		}

		// A category's own edit screen counts as the category itself (plg_system_fields).
		$context = (string) $field['context'];
		$table   = str_ends_with($context, '.categories') ? '#__categories'
			: (['com_content.article' => '#__content', 'com_contact.contact' => '#__contact_details'][$context] ?? null);

		if ($table === null) {
			return true;
		}

		$db   = $this->db;
		$item = $db->setQuery($db->getQuery(true)
			->select($db->quoteName([$table === '#__categories' ? 'id' : 'catid', 'language'], ['catid', 'language']))
			->from($db->quoteName($table))
			->where($db->quoteName('id') . ' = ' . $itemId))->loadAssoc() ?: ['catid' => 0, 'language' => '*'];

		$language = (string) $field['language'];

		// FieldsHelper::getFields() looks at the language on multilingual sites only.
		if (Multilanguage::isEnabled() && !in_array($language, ['', '*'], true) && !in_array((string) $item['language'], ['', '*', $language], true)) {
			return false;
		}

		return isset($this->fieldsApplyingToCategory([(int) $field['id']], (int) $item['catid'])[(int) $field['id']]);
	}

	/**
	 * The right to edit the item a value belongs to, as its edit screen asks
	 * for it. Throws when the item does not exist or the caller may not edit it.
	 */
	private function requireCanEditFieldItem(User $actor, string $context, int $itemId): void
	{
		$db = $this->db;

		if ($context === 'com_content.article') {
			$article = $db->setQuery($db->getQuery(true)
				->select($db->quoteName(['id', 'created_by']))
				->from($db->quoteName('#__content'))
				->where($db->quoteName('id') . ' = :id')->bind(':id', $itemId, ParameterType::INTEGER))->loadObject();

			if (!$article) {
				throw new McpException(-32602, 'Article ' . $itemId . ' not found.');
			}

			$this->requireArticleEdit($actor, $article);

			return;
		}

		if ($context === 'com_users.user') {
			$exists = $db->setQuery($db->getQuery(true)
				->select($db->quoteName('id'))
				->from($db->quoteName('#__users'))
				->where($db->quoteName('id') . ' = :id')->bind(':id', $itemId, ParameterType::INTEGER))->loadResult();

			if (!$exists) {
				throw new McpException(-32602, 'User ' . $itemId . ' not found.');
			}

			$this->requireCanActOnUser($actor, $itemId, 'core.edit', 'setting a custom field on another user');

			return;
		}

		if ($context === 'com_contact.contact') {
			$contact = $db->setQuery($db->getQuery(true)
				->select($db->quoteName(['id', 'created_by']))
				->from($db->quoteName('#__contact_details'))
				->where($db->quoteName('id') . ' = :id')->bind(':id', $itemId, ParameterType::INTEGER))->loadObject();

			if (!$contact) {
				throw new McpException(-32602, 'Contact ' . $itemId . ' not found.');
			}

			$asset = 'com_contact.contact.' . $itemId;

			if ($actor->authorise('core.edit', $asset)
				|| ($actor->authorise('core.edit.own', $asset) && (int) $contact->created_by === (int) $actor->id)) {
				return;
			}

			throw new McpException(-32002, 'Permission denied: you may not edit contact ' . $itemId
				. '. That needs Joomla\'s Edit permission, or Edit Own on a contact you created.');
		}

		if (preg_match('/^(com_[a-z0-9_]+)\.categories$/', $context, $m)) {
			$category = $db->setQuery($db->getQuery(true)
				->select($db->quoteName(['id', 'created_user_id']))
				->from($db->quoteName('#__categories'))
				->where($db->quoteName('id') . ' = :id')->bind(':id', $itemId, ParameterType::INTEGER)
				->where($db->quoteName('extension') . ' = :ext')->bind(':ext', $m[1]))->loadObject();

			if (!$category) {
				throw new McpException(-32602, 'Category ' . $itemId . ' not found in ' . $m[1] . '.');
			}

			// Categories are edited only in the admin, which needs Access
			// Administration Interface on the component first.
			$asset = $m[1] . '.category.' . $itemId;

			if ($actor->authorise('core.manage', $m[1])
				&& ($actor->authorise('core.edit', $asset)
					|| ($actor->authorise('core.edit.own', $asset) && (int) $category->created_user_id === (int) $actor->id))) {
				return;
			}

			throw new McpException(-32002, 'Permission denied: you may not edit category ' . $itemId
				. '. That needs Joomla\'s Access Administration Interface permission on ' . $m[1]
				. ' and Edit (or Edit Own on a category you created) on the category.');
		}

		// A context MCP for J cannot look up: only a Super User, who may edit anything.
		if (!$actor->authorise('core.admin')) {
			throw new McpException(-32002, 'Permission denied: custom field values in ' . $context
				. ' can only be set by a Super User through MCP for J, because it cannot check who may edit those items.');
		}
	}

	/**
	 * Run the field's Filter (Text, Text Area, Editor) and check URL fields,
	 * as the edit screen's form would.
	 *
	 * @param array<string, mixed> $field   The #__fields row.
	 * @param list<string>         $values
	 *
	 * @return list<string>
	 */
	private function filterFieldValues(array $field, array $values): array
	{
		if ($values === []) {
			return $values;
		}

		$type   = (string) $field['type'];
		$params = (string) ($field['fieldparams'] ?? '');
		$out    = [];

		foreach ($values as $v) {
			$out[] = $type === 'subform' ? $this->filterSubformValue($params, $v) : $this->filterOneValue($type, $params, $v);
		}

		return $out;
	}

	/**
	 * One value of a field of $type, as the edit screen's form would filter
	 * it: URL fields are checked as links; Text, Text Area and Editor go
	 * through the field's Filter; any other type that holds HTML goes through
	 * the user's Text Filters, so no field type takes markup the user could
	 * not post on the edit screen.
	 */
	private function filterOneValue(string $type, string $fieldParams, string $value): string
	{
		if ($type === 'url') {
			$problem = self::fieldValueUrlProblem($value);

			if ($problem !== null) {
				throw new McpException(-32602, 'Nothing was saved. The URL ' . $problem . '.');
			}

			return $value;
		}

		$plugin = PluginHelper::getPlugin('fields', $type);
		$filter = self::fieldValueFilter(
			$type,
			$fieldParams,
			is_object($plugin) && isset($plugin->params) ? (string) $plugin->params : null
		);

		if ($filter === null) {
			if (!str_contains($value, '<')) {
				return $value;
			}

			$filter = self::$defaultFieldFilter;
		}

		// A one-field form with the filter, so Joomla's own form filtering
		// runs exactly as on the edit screen.
		if (!isset($this->filterForms[$filter])) {
			$form = new Form('csmcpforj.fieldvalue.' . md5($filter));
			$xml  = new \SimpleXMLElement('<form><field name="value" type="text"/></form>');
			$xml->field['filter'] = $filter;
			$form->load($xml);
			$this->filterForms[$filter] = $form;
		}

		$filtered = $this->filterForms[$filter]->filter(['value' => $value]);
		$result   = is_array($filtered) ? ($filtered['value'] ?? '') : '';

		return is_scalar($result) ? (string) $result : '';
	}

	/**
	 * A subform value (one JSON string of rows: {"row0": {"field7": "..."}})
	 * with each subfield's value filtered by that subfield's own type and
	 * Filter, as the edit screen does row by row.
	 */
	private function filterSubformValue(string $fieldParams, string $value): string
	{
		$rows = json_decode($value, true);

		if (!is_array($rows)) {
			return $this->filterOneValue('', '', $value);
		}

		$ids = [];

		foreach ($rows as $row) {
			if (is_array($row)) {
				foreach (array_keys($row) as $key) {
					if (preg_match('/^field(\d+)$/', (string) $key, $m)) {
						$ids[(int) $m[1]] = true;
					}
				}
			}
		}

		$subfields = [];

		if ($ids !== []) {
			$list = $this->db->setQuery(
				$this->db->getQuery(true)
					->select($this->db->quoteName(['id', 'type', 'fieldparams']))
					->from($this->db->quoteName('#__fields'))
					->where($this->db->quoteName('id') . ' IN (' . implode(',', array_map('intval', array_keys($ids))) . ')')
			)->loadAssocList('id') ?: [];

			foreach ($list as $id => $sub) {
				$subfields['field' . (int) $id] = $sub;
			}
		}

		$clean = function ($leaf, string $type, string $params) use (&$clean) {
			if (is_array($leaf)) {
				return array_map(static fn ($x) => $clean($x, $type, $params), $leaf);
			}

			if (!is_string($leaf)) {
				return $leaf;
			}

			// A subform inside a subform is not offered by Joomla; treat it as text.
			return $this->filterOneValue($type === 'subform' ? '' : $type, $params, $leaf);
		};

		foreach ($rows as $r => $row) {
			if (!is_array($row)) {
				$rows[$r] = $clean($row, '', '');
				continue;
			}

			foreach ($row as $key => $leaf) {
				$sub            = $subfields[(string) $key] ?? null;
				$rows[$r][$key] = $clean($leaf, (string) ($sub['type'] ?? ''), (string) ($sub['fieldparams'] ?? ''));
			}
		}

		return (string) json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}
}
