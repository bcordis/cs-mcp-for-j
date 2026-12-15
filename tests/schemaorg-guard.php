<?php

/**
 * Static guard for #78: a model save must not erase the item's Schema.org row.
 *
 * Joomla's plg_system_schemaorg deletes an item's #__schemaorg row on any
 * admin or API save whose data has no `schema` key. AbstractTool::
 * saveAdminModel() wraps every save in keepSchemaOrgRow(), which copies the
 * row first and puts it back if the save removed it.
 *
 * This script checks that:
 *   1. saveAdminModel() still goes through keepSchemaOrgRow();
 *   2. no tool that loads the com_content Article or com_contact Contact model
 *      (the two core contexts schemaorg supports) calls ->save() on it directly.
 *
 * Run: php tests/schemaorg-guard.php
 */

declare(strict_types=1);

$root     = dirname(__DIR__) . '/packages';
$abstract = file_get_contents($root . '/com_csmcpforj/admin/src/MCP/AbstractTool.php');
$failures = [];

if (!preg_match('/function saveAdminModel\(.*?\n\t\}/s', $abstract, $m) || !str_contains($m[0], 'keepSchemaOrgRow(')) {
	$failures[] = 'AbstractTool::saveAdminModel() no longer calls keepSchemaOrgRow().';
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

foreach ($it as $file) {
	if ($file->getExtension() !== 'php') {
		continue;
	}

	$src = file_get_contents($file->getPathname());

	if (!preg_match("/getModel\\(\\s*'com_(content|contact)'\\s*,\\s*'(Article|Contact)'/", $src)) {
		continue;
	}

	foreach (preg_split('/\R/', $src) as $n => $line) {
		if (preg_match('/\$model->save\(/', $line) && !str_contains($line, 'keepSchemaOrgRow')) {
			$failures[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($n + 1)
				. ' saves an article/contact model directly. Use saveAdminModel() or keepSchemaOrgRow().';
		}
	}
}

if ($failures) {
	echo "FAIL\n  - " . implode("\n  - ", $failures) . "\n";
	exit(1);
}

echo "OK: saves keep the Schema.org row.\n";
