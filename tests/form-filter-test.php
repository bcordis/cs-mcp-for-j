<?php

/**
 * The form filters a tool runs before it calls a model's save() itself
 * (AbstractTool::csmcpApplyFormTextFilters(), Security\FormDataFilter).
 * Offline: no Joomla. Checks:
 *  1. which values get the form's own filter (every filter attribute but
 *     SKIPPED_FILTERS), Joomla's default clean (fields with no filter
 *     attribute), no filter at all (user_utc, int, raw...), and a link check;
 *  2. fields inside a subform's own form are not walked as top-level fields;
 *  3. option groups sent as JSON text are decoded and put back, unchanged
 *     text byte for byte;
 *  4. dangerous link schemes are spotted however they are written;
 *  5. a module title carrying HTML comes out as plain text;
 *  6. static: the helper uses Joomla's default clean, and the update tools
 *     whose form depends on stored values pass them.
 *
 * Run: php tests/form-filter-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$root = dirname(__DIR__);
require $root . '/packages/com_csmcpforj/admin/src/MCP/Security/FormDataFilter.php';

use Cybersalt\Component\Csmcpforj\Administrator\MCP\Security\FormDataFilter;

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

$xml = simplexml_load_string(<<<'XML'
<form>
	<fieldset name="main">
		<field name="title" type="text" required="true"/>
		<field name="note" type="text" filter=""/>
		<field name="content" type="editor" filter="\Joomla\CMS\Component\ComponentHelper::filterText"/>
		<field name="publish_up" type="calendar" filter="user_utc"/>
		<field name="ordering" type="number" filter="int"/>
		<field name="custom" type="textarea" filter="raw"/>
		<field name="assigned" type="list" multiple="true"/>
		<field name="link" type="url" filter="url"/>
		<field name="rows" type="subform" multiple="true">
			<form>
				<field name="inner" type="text"/>
			</form>
		</field>
	</fieldset>
	<fields name="params">
		<fieldset name="basic">
			<field name="header_class" type="textarea"/>
			<field name="moreurl" type="text" validate="url"/>
			<field name="count" type="number" filter="integer"/>
		</fieldset>
	</fields>
	<fields name="images">
		<field name="image_intro" type="media"/>
	</fields>
</form>
XML);

// 1. The plan.
$data = [
	'title'      => '<img src=x onerror=alert(1)>Hi',
	'note'       => 'n',
	'content'    => '<p>x</p>',
	'publish_up' => '2026-01-01 00:00:00',
	'ordering'   => '3',
	'custom'     => '<script>keep</script>',
	'assigned'   => [1, '2'],
	'link'       => 'https://example.org',
	'rows'       => [['inner' => '<b>x</b>']],
	'params'     => ['header_class' => '<i>c</i>', 'moreurl' => 'javascript:alert(1)', 'count' => '4'],
	'inner'      => 'top-level key with the subform field name',
];

$plan = FormDataFilter::plan($xml, $data);
$has  = static fn (string $group, array $path): bool => in_array($path, $plan[$group], true);

check($has('clean', ['title']), 'title (no filter) gets the default clean');
check($has('clean', ['note']), 'an empty filter attribute counts as no filter');
check($has('form', ['content']), 'filterText field goes through the form');
check($has('form', ['link']), 'filter="url" field goes through the form');
// Options sent as JSON text: names and values are cleaned, the JSON stays JSON.
$strip = static fn (string $s): string => strip_tags($s);
$json  = FormDataFilter::cleanJsonText('{"t":"<a href=\"https:\/\/x.org\">y<\/a>","n":{},"l":[],"token":"<script>x</script>","<b>k</b>":1,"q":"a & \"b\" é"}', $strip);
check($json !== null && !str_contains($json, '<') && json_decode($json) == (object) ['t' => 'y', 'n' => (object) [], 'l' => [], 'token' => '<script>x</script>', 'k' => 1, 'q' => 'a & "b" é'], 'cleanJsonText cleans names and values, keeps {} and [] and quotes');
$json = FormDataFilter::cleanJsonText('{"t":"<p>kept</p>"}', static fn (string $s): string => $s);
check($json === '{"t":"<p>kept</p>"}', 'cleanJsonText leaves HTML the filter allows');
check(FormDataFilter::cleanJsonText('just text', $strip) === null && FormDataFilter::cleanJsonText('{broken', $strip) === null && FormDataFilter::cleanJsonText('"x"', $strip) === null, 'cleanJsonText takes objects and lists only');
$hidden = json_encode(['header' => '<script>alert(1)</script>'], JSON_HEX_TAG);
check(!str_contains($hidden, '<') && json_decode((string) FormDataFilter::cleanJsonText($hidden, $strip), true) === ['header' => 'alert(1)'], 'cleanJsonText sees markup written as JSON escapes');
$json = FormDataFilter::cleanJsonText(json_encode(['smtp_password' => 'ab<9xYz', 'note' => '<b>n</b>']), $strip);
check(!str_contains((string) $json, '<') && json_decode((string) $json, true) === ['smtp_password' => 'ab<9xYz', 'note' => 'n'], 'cleanJsonText leaves a password as it is, without markup in the text');
$plainJson = '{ "a" : 1.50, "n":{}, "l":[], "u":"https:\/\/x.org\/é" }';
check(FormDataFilter::cleanJsonText($plainJson, $strip) === $plainJson, 'cleanJsonText gives ordinary JSON back byte for byte');
check(json_decode((string) FormDataFilter::cleanJsonText(json_encode(["<b>\0x" => 1, 'k' => '<i>v</i>']), static fn (string $s): string => str_replace(['<b>', '<i>', '</i>'], '', $s)), true) === ['k' => 'v'], 'cleanJsonText drops a name that starts with a null byte');
$u = chr(92) . 'u';
$h = '"h":"' . $u . '003cscript' . $u . '003ealert(1)"}';
check(json_decode((string) FormDataFilter::cleanJsonText('{"n":1e999,' . $h, $strip), true) === ['n' => 0, 'h' => 'alert(1)'], 'cleanJsonText cleans JSON with a number that is too large');
check(FormDataFilter::cleanJsonText('{"' . $u . '0000a":1,' . $h, $strip) === '{}', 'cleanJsonText empties JSON with a name PHP can\'t hold');
foreach (['password', 'password2', 'smtp_password', 'api_key', 'client.token'] as $n) {
	check(FormDataFilter::isSecretName($n), "$n is a secret name");
}
foreach (['title', 'keywords', 'tokenized', 'code', 'monkey'] as $n) {
	check(!FormDataFilter::isSecretName($n), "$n is not");
}

check($has('form', ['rows']), 'subform with no filter goes through the form (its rows have their own filters)');
check(FormDataFilter::isSubform($xml, ['rows']) && !FormDataFilter::isSubform($xml, ['inner']) && !FormDataFilter::isSubform($xml, ['title']), 'isSubform names the subform fields only');
check($has('clean', ['assigned']), 'list with no filter gets the default clean');
check($has('clean', ['params', 'header_class']), 'no-filter field in a fields group gets the default clean');
check(!$has('clean', ['publish_up']) && !$has('form', ['publish_up']), 'user_utc is not run');
check(!$has('clean', ['ordering']) && !$has('form', ['ordering']), 'int is not run');
check(!$has('clean', ['custom']) && !$has('form', ['custom']), 'raw keeps raw');
check(!$has('clean', ['params', 'count']), 'integer filter is not run');
check(!$has('clean', ['inner']), 'a field inside a subform form is not a top-level field');
check($has('url', ['link']) && $has('url', ['params', 'moreurl']), 'url-typed and validate="url" fields get the link check');
check(!$has('clean', ['images', 'image_intro']), 'keys the caller did not send are left out');

// Every filter Joomla's own forms use: run, or skipped on purpose.
$one = static function (string $filter, mixed $value = 'x'): string {
	$xml  = simplexml_load_string('<form><field name="f" type="text" filter="' . $filter . '"/></form>');
	$plan = FormDataFilter::plan($xml, ['f' => $value]);

	return $plan['form'] !== [] ? 'form' : ($plan['clean'] !== [] ? 'clean' : '');
};

foreach (['html', 'HTML', 'string', 'STRING', 'safehtml', 'url', 'word', 'cmd', 'path', 'tel', 'username', 'trim', 'alnum',
	'\Joomla\CMS\Component\ComponentHelper::filterText', 'JComponentHelper::filterText',
	'\Joomla\Component\Languages\Administrator\Helper\LanguagesHelper::filterText', 'some_new_filter'] as $filter) {
	check($one($filter) === 'form', 'filter="' . $filter . '" runs');
}

check($one('string', ['a', 'b']) === 'form', 'a list of texts is filtered too');
check($one('string', 5) === '' && $one('html', null) === '', 'numbers and null are left alone');

foreach (['integer', 'int', 'intval', 'uint', 'UINT', 'intarray', 'float', 'boolean', 'bool', 'unset', 'user_utc', 'server_utc', 'raw', 'rules', 'options', 'option', 'array'] as $filter) {
	check($one($filter) === '', 'filter="' . $filter . '" is not run');
}

// A custom field's description, as com_fields' field.xml and group.xml declare it.
$fieldXml = simplexml_load_string('<form><field name="description" type="textarea" filter="HTML"/><field name="default_value" type="textarea"/></form>');
check(FormDataFilter::plan($fieldXml, ['description' => '<img src=x onerror=alert(1)>'])['form'] === [['description']], "a custom field's description goes through the form");

// 2. JSON option groups.
$jsonParams = '{"header_class":"<i>c<\/i>","count":"4"}';
$plainNote  = '{not a group}';
[$decoded, $originals] = FormDataFilter::decodeJsonGroups($xml, ['params' => $jsonParams, 'note' => $plainNote, 'images' => '{bad json']);

check(is_array($decoded['params']) && $decoded['params']['header_class'] === '<i>c</i>', 'params JSON text is decoded');
check($decoded['note'] === $plainNote, 'a key that is not a fields group stays text');
check($decoded['images'] === '{bad json', 'invalid JSON stays as sent');
check(array_keys($originals) === ['params'], 'only the decoded key is remembered');

$same = FormDataFilter::encodeJsonGroups($decoded, $originals);
check($same['params'] === $jsonParams, 'unchanged group keeps its text byte for byte');

$decoded['params']['header_class'] = 'c';
$changed = FormDataFilter::encodeJsonGroups($decoded, $originals);
check(is_string($changed['params']) && json_decode($changed['params'], true) === ['header_class' => 'c', 'count' => '4'], 'changed group is re-encoded');

// 3. cleanStrings.
$strip = static fn (string $v): string => strip_tags($v);
check(FormDataFilter::cleanStrings('<b>a</b>', $strip) === 'a', 'string cleaned');
check(FormDataFilter::cleanStrings([1, '<i>2</i>'], $strip) === [1, '2'], 'list: strings cleaned, ints kept');
check(FormDataFilter::cleanStrings(null, $strip) === null, 'null kept');

// 4. Link schemes.
foreach (['javascript:alert(1)', 'JaVaScRiPt:x', " \tjava\nscript:x", 'vbscript:x', 'data:text/html;base64,AAAA', 'javascript&colon;x', '&#106;avascript:x'] as $bad) {
	check(FormDataFilter::unsafeUrlScheme($bad), 'unsafe: ' . json_encode($bad));
}

foreach (['https://example.org', 'index.php?option=com_content', '/images/a.jpg', 'mailto:a@example.org', 'tel:123', '#top', ''] as $good) {
	check(!FormDataFilter::unsafeUrlScheme($good), 'safe: ' . json_encode($good));
}

// 5. The whole walk, the way the helper does it (with a stand-in clean).
$sent = ['title' => '<img src=x onerror=alert(1)>Hi', 'params' => '{"header_class":"<i>c<\/i>","count":"4"}', 'ordering' => '7'];
[$work, $orig] = FormDataFilter::decodeJsonGroups($xml, $sent);
$plan = FormDataFilter::plan($xml, $work);

foreach ($plan['clean'] as $path) {
	$work = FormDataFilter::set($work, $path, FormDataFilter::cleanStrings(FormDataFilter::get($work, $path), $strip));
}

$out = FormDataFilter::encodeJsonGroups($work, $orig);
check($out['title'] === 'Hi', 'module title loses its HTML');
check(json_decode($out['params'], true) === ['header_class' => 'c', 'count' => '4'], 'JSON params filtered and put back as JSON');
check($out['ordering'] === '7', 'int field untouched');

// get / set / has.
$d = FormDataFilter::set([], ['a', 'b'], 'x');
check($d === ['a' => ['b' => 'x']], 'set builds nested arrays');
check(FormDataFilter::has($d, ['a', 'b']) && !FormDataFilter::has($d, ['a', 'c']) && !FormDataFilter::has($d, ['a', 'b', 'c']), 'has');
check(FormDataFilter::get($d, ['a', 'b']) === 'x' && FormDataFilter::get($d, ['z']) === null, 'get');

// A field declared twice: the last definition wins.
$twice = simplexml_load_string('<form><field name="t" type="text" filter="int"/><field name="t" type="text"/></form>');
check(FormDataFilter::plan($twice, ['t' => '<b>x</b>'])['clean'] === [['t']], 'last definition of a field wins (clean)');
$twice = simplexml_load_string('<form><field name="t" type="text"/><field name="t" type="text" filter="int"/></form>');
check(FormDataFilter::plan($twice, ['t' => '<b>x</b>'])['clean'] === [], 'last definition of a field wins (int)');

// 6. Static checks on the callers.
$abstract = (string) file_get_contents($root . '/packages/com_csmcpforj/admin/src/MCP/AbstractTool.php');
check(str_contains($abstract, "InputFilter::getInstance()") && str_contains($abstract, "->clean(\$value, '')"), "helper uses Joomla's default clean");
check(str_contains($abstract, 'unsafeUrlScheme') && str_contains($abstract, 'throw new McpException'), 'helper refuses unsafe links');
check(str_contains($abstract, 'decodeJsonGroups') && str_contains($abstract, 'encodeJsonGroups'), 'helper decodes JSON groups');

$module = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Tools/Modules/UpdateModuleTool.php');
check((bool) preg_match("/'module'\s*=>\s*\(string\) \\\$existing->module/", $module) && str_contains($module, "'client_id' => (int) \$existing->client_id")
	&& str_contains($module, 'csmcpApplyFormTextFilters($model, $data, $formContext)'), 'update_module passes the stored module and client_id');

$menu = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Tools/Menus/UpdateMenuItemTool.php');
check(str_contains($menu, "'type' => (string) \$existing->type") && str_contains($menu, "setState('item.client_id'")
	&& str_contains($menu, 'csmcpApplyFormTextFilters($model, $data, $formContext)'), 'update_menu_item passes the stored type, link and client');

echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
