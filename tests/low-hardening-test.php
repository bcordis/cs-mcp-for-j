<?php

/**
 * 2.19.2 hardening: small source-level checks for the low-severity fixes
 * (each section names the tool or class it covers). They read the source,
 * so they need no Joomla install.
 *
 * Run: php tests/low-hardening-test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function src(string $rel): string
{
	global $root;

	$path = $root . '/' . $rel;

	if (!is_file($path)) {
		echo "FAIL: missing $rel\n";

		return '';
	}

	return str_replace("\r\n", "\n", (string) file_get_contents($path));
}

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

$tools = 'packages/plg_system_csmcpforj/src/Tools/';
$admin = 'packages/com_csmcpforj/admin/src/';

// get_private_message: the sender's email only for a Super User.
$s = src($tools . 'PrivateMessages/GetPrivateMessageTool.php');
check(str_contains($s, "unset(\$row['from_email'])"), 'get_private_message drops from_email');
check((bool) preg_match("/if \\(!\\\$actor->authorise\\('core\\.admin'\\)\\) \\{\\s*unset\\(\\\$row\\['from_email'\\]\\)/", $s), 'get_private_message keeps from_email for Super Users only');

// Template style + file writes: the com_templates screen's permissions.
foreach ([
	'Templates/UpdateTemplateStyleTool.php'     => "'core.edit', 'com_templates'",
	'Templates/SetDefaultTemplateStyleTool.php' => "'core.edit.state', 'com_templates'",
	'Templates/WriteTemplateFileTool.php'       => "'core.edit', 'com_templates'",
] as $file => $needle) {
	$s = src($tools . $file);
	check(str_contains($s, 'use CoreAclTrait;'), "$file uses CoreAclTrait");
	check(str_contains($s, '$this->requireCoreAction($actor, ' . $needle), "$file asks for $needle");
	// The check runs before anything is read or written.
	$run = substr($s, (int) strpos($s, 'protected function run('));
	check(strpos($run, 'requireCoreAction') < strpos($run, '$this->db') || !str_contains($run, '$this->db'), "$file checks first");
}

// @sections

echo "low-hardening: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
