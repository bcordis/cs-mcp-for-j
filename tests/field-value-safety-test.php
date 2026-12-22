<?php

/**
 * set_custom_field_value runs a value through the field's Filter, as the
 * item's edit screen would, and checks URL field values as links. Checks
 * FieldValueSafetyTrait (which filter applies, which URLs are refused) and that
 * SetFieldValueTool uses it and checks the item before writing.
 *
 * Run: php tests/field-value-safety-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$root = dirname(__DIR__);
require $root . '/packages/plg_system_csmcpforj/src/Tools/Fields/FieldValueSafetyTrait.php';

final class FieldValueProbe
{
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\FieldValueSafetyTrait;

	public static function filter(string $type, string $fieldParams, ?string $pluginParams): ?string
	{
		return self::fieldValueFilter($type, $fieldParams, $pluginParams);
	}

	public static function url(string $value): ?string
	{
		return self::fieldValueUrlProblem($value);
	}
}

$pass = 0;
$fail = 0;

function check(bool $ok, string $what): void
{
	global $pass, $fail;

	if ($ok) {
		$pass++;
	} else {
		$fail++;
		echo "FAIL: $what\n";
	}
}

$text = '\\Joomla\\CMS\\Component\\ComponentHelper::filterText';

// Which filter.
check(FieldValueProbe::filter('text', '{}', null) === $text, 'text field defaults to Text Filters');
check(FieldValueProbe::filter('textarea', '', '') === $text, 'textarea with no params defaults to Text Filters');
check(FieldValueProbe::filter('editor', '{"filter":""}', '{"filter":""}') === $text, '"Use Global" everywhere falls back to Text Filters');
check(FieldValueProbe::filter('editor', '{"filter":""}', '{"filter":"safehtml"}') === 'safehtml', '"Use Global" takes the plugin setting');
check(FieldValueProbe::filter('text', '{"filter":"raw"}', '{"filter":"safehtml"}') === 'raw', 'the field\'s own setting wins');
check(FieldValueProbe::filter('text', '{"filter":"0"}', null) === '0', '"No" is a real choice, passed to the form');
check(FieldValueProbe::filter('text', 'not json', '{"filter":"alnum"}') === 'alnum', 'broken field params fall back to the plugin');
check(FieldValueProbe::filter('list', '{"filter":"raw"}', null) === null, 'list fields are not filtered here');
check(FieldValueProbe::filter('checkboxes', '{}', null) === null, 'checkboxes are not filtered here');

// URLs.
check(FieldValueProbe::url('https://example.com/a?b=c') === null, 'https URL is fine');
check(FieldValueProbe::url('/index.php?option=com_content') === null, 'relative URL is fine');
check(FieldValueProbe::url('mailto:someone@example.com') === null, 'mailto is fine');
check(FieldValueProbe::url('') === null, 'empty is fine');

foreach (['javascript:x()', 'JavaScript:x()', ' javascript:x()', 'vbscript:x', 'data:text/html,x'] as $bad) {
	check(FieldValueProbe::url($bad) !== null, 'refused: ' . json_encode($bad));
}

foreach (["java\tscript:x", "https://e.com/\"x", 'https://e.com/<x>'] as $bad) {
	check(FieldValueProbe::url($bad) !== null, 'refused characters: ' . json_encode($bad));
}

// The tool uses all of it, and checks the item before writing.
$tool = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Tools/Fields/SetFieldValueTool.php');
check(str_contains($tool, 'use FieldValueSafetyTrait;'), 'SetFieldValueTool uses FieldValueSafetyTrait');
check(str_contains($tool, '$this->filterFieldValues($field, $values)'), 'SetFieldValueTool filters the values');

$checkAt = strpos($tool, '$this->requireCanEditFieldItem(');
$writeAt = strpos($tool, 'transactionStart()');
check($checkAt !== false && $writeAt !== false && $checkAt < $writeAt, 'the item is checked before anything is written');

foreach (["'com_content.article'", "'com_users.user'", "'com_contact.contact'", '.categories$', "authorise('core.admin')"] as $rule) {
	check(str_contains($tool, $rule), 'item rule present: ' . $rule);
}

echo "field-value-safety-test: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
