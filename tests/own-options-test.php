<?php

/**
 * get_mcp_for_j_options / set_mcp_for_j_options (GitHub #44, Tim 10 Dec 2026):
 * the AI may change an ALLOWLIST of harmless MCP for J settings and nothing
 * else. This checks:
 *  - the allowlist is exactly the reviewed set (adding a setting must be a
 *    deliberate change to this test too);
 *  - none of the never-list settings is in it, and no config.xml field is
 *    reachable unless it is listed;
 *  - choices, bounds, defaults and stored types match config.xml;
 *  - validate() refuses unknown names, bad values and partial patches;
 *  - the tools' text never names a never-list setting.
 *
 * Run: php tests/own-options-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$root = dirname(__DIR__);
require $root . '/packages/com_csmcpforj/admin/src/MCP/OwnOptions.php';

use Cybersalt\Component\Csmcpforj\Administrator\MCP\OwnOptions;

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

// 1. Exactly the reviewed set (ClickUp 1gaaamgvkct).
$reviewed = [
	'tool_list_chatgpt', 'tool_list_claude', 'tool_list_other',
	'media_max_upload_mb', 'media_process_images', 'media_fix_orientation', 'media_max_dimension',
	'media_strip_metadata', 'media_convert_webp', 'media_jpeg_quality', 'media_webp_quality',
	'cache_ttl_hours', 'catalog_show_pro_unavailable',
	'hover_reveal_delay_seconds', 'hover_reveal_hide_seconds',
];
$allowed = array_keys(OwnOptions::ALLOWED);
sort($reviewed);
sort($allowed);
check($allowed === $reviewed, 'allowlist is exactly the reviewed set (got ' . implode(',', $allowed) . ')');

// 2. Never-list.
$xml    = simplexml_load_file($root . '/packages/com_csmcpforj/admin/config.xml');
$fields = [];

foreach ($xml->xpath('//fieldset/field[@name]') as $f) {
	$fields[(string) $f['name']] = $f;
}

$never = ['read_only_mode', 'tool_access_rules', 'log_level', 'log_retention_days', 'catalog_url', 'media_allow_svg',
	'support_email', 'support_url', 'reset_token_on_password_change', 'rules', 'media_upload_link_minutes', 'pro_recheck_seconds'];

foreach (array_keys($fields) as $name) {
	if (str_starts_with($name, 'allow_') || str_starts_with($name, 'oauth_') || str_starts_with($name, 'pro_')) {
		$never[] = $name;
	}
}

check(count(array_filter($never, static fn ($n) => str_starts_with($n, 'allow_'))) >= 5, 'config.xml still has the Restricted tools switches');

foreach (array_unique($never) as $name) {
	check(!OwnOptions::isAllowed($name), "never-list setting $name is not allowed");
	check(OwnOptions::validate([$name => '1'])['errors'] !== [], "validate refuses $name");
}

// 3. Matches config.xml.
foreach (OwnOptions::ALLOWED as $name => $spec) {
	check(isset($fields[$name]), "$name exists in config.xml");

	if (!isset($fields[$name])) {
		continue;
	}

	$f = $fields[$name];
	check((string) $f['default'] === (string) $spec['default'], "$name default matches config.xml");
	check(($spec['store'] === 'int') === ((string) $f['filter'] === 'integer'), "$name stored type matches the field's filter");

	if ($spec['type'] === 'choice') {
		$values = [];

		foreach ($f->option as $o) {
			$values[] = (string) $o['value'];
		}

		sort($values);
		$mine = $spec['values'];
		sort($mine);
		check($values === $mine, "$name choices match config.xml");
	} else {
		$min = isset($f['min']) ? (int) $f['min'] : (int) $f['first'];
		$max = isset($f['max']) ? (int) $f['max'] : (int) $f['last'];
		check($min === $spec['min'] && $max === $spec['max'], "$name bounds match config.xml ($min..$max)");
	}
}

// 4. validate().
$r = OwnOptions::validate(['tool_list_chatgpt' => 'compact', 'media_max_dimension' => '1920', 'media_convert_webp' => true, 'cache_ttl_hours' => 48]);
check($r['errors'] === [], 'valid patch accepted');
check($r['values'] === ['tool_list_chatgpt' => 'compact', 'media_max_dimension' => 1920, 'media_convert_webp' => '1', 'cache_ttl_hours' => '48'], 'values stored as the Options screen would');
check(OwnOptions::validate(['tool_list_claude' => ' LEAN '])['values'] === ['tool_list_claude' => 'lean'], 'choice trimmed + lower-cased');
check(OwnOptions::validate(['media_convert_webp' => 0])['values'] === ['media_convert_webp' => '0'], 'int 0 accepted for on/off');

// Review 17 Dec: guards the AI may only tighten.
check(OwnOptions::validate(['media_strip_metadata' => '0'])['errors'] !== [], 'AI cannot switch off EXIF/GPS removal');
check(OwnOptions::validate(['media_process_images' => false])['errors'] !== [], 'AI cannot switch off photo processing');
check(OwnOptions::validate(['media_strip_metadata' => '1', 'media_process_images' => true])['errors'] === [], 'AI can switch both on');
check(OwnOptions::validate(['tool_list_chatgpt' => 'full'])['errors'] !== [], 'AI cannot give ChatGPT a full list');
check(OwnOptions::validate(['tool_list_chatgpt' => 'lean'])['errors'] !== [], 'AI cannot give ChatGPT a lean list');
check(OwnOptions::validate(['tool_list_chatgpt' => 'auto'])['errors'] === [], 'ChatGPT auto allowed');
check(OwnOptions::validate(['tool_list_claude' => 'full'])['errors'] === [], 'Claude full allowed');
check(OwnOptions::validate(['hover_reveal_delay_seconds' => 0])['errors'] !== [], 'AI cannot remove the hover delay');
check(OwnOptions::validate(['hover_reveal_hide_seconds' => '0'])['errors'] !== [], 'AI cannot stop auto-hide');
check(OwnOptions::validate(['hover_reveal_delay_seconds' => 1, 'hover_reveal_hide_seconds' => 1])['errors'] === [], 'hover 1 s allowed');
check(OwnOptions::validate(['media_max_dimension' => 1e300])['errors'] !== [], 'huge float refused (no cast to 0)');
check(OwnOptions::validate(['media_max_dimension' => INF])['errors'] !== [], 'INF refused');
check(str_contains(implode(' ', OwnOptions::validate(['media_strip_metadata' => '0'])['errors']), 'administrator'), 'narrowed refusal says an administrator can');
check(OwnOptions::validate(['media_jpeg_quality' => 85.0])['values'] === ['media_jpeg_quality' => 85], 'whole float accepted');

foreach ([
	['tool_list_chatgpt' => 'huge'],
	['tool_list_chatgpt' => ['compact']],
	['media_process_images' => '2'],
	['media_jpeg_quality' => 39],
	['media_jpeg_quality' => 101],
	['media_max_upload_mb' => 0],
	['media_max_upload_mb' => 201],
	['media_max_dimension' => '12.5'],
	['media_max_dimension' => 12.5],
	['hover_reveal_delay_seconds' => -1],
	['hover_reveal_hide_seconds' => 301],
	['cache_ttl_hours' => '1e3'],
	['cache_ttl_hours' => null],
	[],
	['compact'],
	['tool_list_chatgpt' => 'compact', 'allow_uninstall' => '1'],
	['tool_list_chatgpt' => 'compact', 'media_jpeg_quality' => 5],
] as $i => $bad) {
	$r = OwnOptions::validate($bad);
	check($r['errors'] !== [] && $r['values'] === [], "bad patch #$i refused with nothing applied");
}

$r = OwnOptions::validate(['read_only_mode' => '0']);
check(!str_contains(implode(' ', $r['errors']), 'allow_'), 'refusal lists only allowed names');

// current()
check(OwnOptions::current('tool_list_chatgpt', []) === 'auto', 'current() falls back to the default');
check(OwnOptions::current('media_max_dimension', ['media_max_dimension' => '1600']) === 1600, 'current() int setting');
check(OwnOptions::current('cache_ttl_hours', ['cache_ttl_hours' => 12]) === '12', 'current() string setting');

// 5. The tools never name a never-list setting.
foreach (glob($root . '/packages/plg_system_csmcpforj/src/Tools/McpOptions/*.php') as $file) {
	$code = file_get_contents($file);

	if (preg_match('/function getDescription\(\).*?\n\t\}/s', $code, $m)) {
		foreach (['allow_', 'read_only', 'oauth', 'pro_', 'log_level', 'catalog_url', 'svg', 'tool_access'] as $word) {
			check(preg_match('/(?<![a-z_])' . preg_quote($word, '/') . '/i', $m[0]) !== 1, basename($file) . " description does not name $word");
		}
	}
}

check(str_contains(file_get_contents($root . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php'), 'McpOptions\\SetMcpForJOptionsTool::class'), 'set_mcp_for_j_options is registered');

echo "own-options-test: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
