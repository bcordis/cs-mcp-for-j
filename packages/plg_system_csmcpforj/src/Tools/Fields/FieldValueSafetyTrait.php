<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Fields;

\defined('_JEXEC') or die;

/**
 * The input rules Joomla's edit screen applies to a custom field value, for
 * set_custom_field_value, which writes #__fields_values itself.
 *
 * On the edit screen each field plugin turns the field into a form field
 * whose filter is the field's own Filter option, else the plugin's, and the
 * form runs it when the item is saved. Text, Text Area and Editor fields
 * default to Joomla's Text Filters for the user (Global Configuration), so
 * HTML is limited to what that user may post. URL fields are checked as links.
 *
 * Plain functions with no Joomla calls, so tests/field-value-safety-test.php
 * can run them without Joomla.
 */
trait FieldValueSafetyTrait
{
	/** Field types whose value is typed text, filtered by their Filter option. */
	private static array $filteredFieldTypes = ['text', 'textarea', 'editor'];

	/** The plugins' own default Filter (plg_fields_text / textarea / editor manifests). */
	private static string $defaultFieldFilter = '\\Joomla\\CMS\\Component\\ComponentHelper::filterText';

	/**
	 * The form filter Joomla would run on this field's value, or null when the
	 * field type is not one this tool filters.
	 *
	 * @param string      $type         #__fields.type
	 * @param string      $fieldParams  #__fields.fieldparams (JSON)
	 * @param string|null $pluginParams The field plugin's params (JSON), null when unknown.
	 */
	private static function fieldValueFilter(string $type, string $fieldParams, ?string $pluginParams): ?string
	{
		if (!in_array($type, self::$filteredFieldTypes, true)) {
			return null;
		}

		foreach ([$fieldParams, $pluginParams] as $json) {
			$params = json_decode((string) $json, true);
			$filter = is_array($params) ? ($params['filter'] ?? '') : '';

			// "" is "Use Global" (the plugin's setting); "0" is a real choice.
			if (is_string($filter) || is_int($filter)) {
				$filter = trim((string) $filter);

				if ($filter !== '') {
					return $filter;
				}
			}
		}

		return self::$defaultFieldFilter;
	}

	/**
	 * Why a URL field value is refused, or null when it is fine. Same rules as
	 * the article tools' link checks: no characters a link cannot hold, and no
	 * script or inline-data schemes.
	 */
	private static function fieldValueUrlProblem(string $value): ?string
	{
		if ($value === '') {
			return null;
		}

		if (preg_match('/[\x00-\x1F"<>]/', $value)) {
			return 'contains characters a URL cannot have';
		}

		// Browsers ignore tabs, newlines and leading spaces inside a scheme.
		$probe = preg_replace('/[\s\x00-\x1F]+/', '', $value);

		if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', (string) $probe, $m)
			&& in_array(strtolower($m[1]), ['javascript', 'vbscript', 'data'], true)) {
			return 'the "' . strtolower($m[1]) . ':" scheme is not allowed';
		}

		return null;
	}
}
