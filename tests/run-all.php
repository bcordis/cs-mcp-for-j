<?php

/**
 * Runs the repo's offline tests (CI's "Repo tests" step calls this).
 * Each script exits non-zero on failure.
 *
 * Run: php tests/run-all.php
 */

declare(strict_types=1);

// Every *-test.php and *-guard.php here, so a new test can't be left out by
// forgetting to list it. check.php has its own CI step.
$tests = array_map('basename', array_merge(
	glob(__DIR__ . '/*-test.php') ?: [],
	glob(__DIR__ . '/*-guard.php') ?: []
));
sort($tests);

if (count($tests) < 30) {
	fwrite(STDERR, 'Found only ' . count($tests) . " test scripts; is this the tests folder?\n");
	exit(1);
}

$php    = escapeshellarg(PHP_BINARY);
$failed = [];

foreach ($tests as $test) {
	echo "== $test\n";
	passthru($php . ' ' . escapeshellarg(__DIR__ . '/' . $test), $code);

	if ($code !== 0) {
		$failed[] = $test;
	}
}

if ($failed !== []) {
	fwrite(STDERR, 'Failed: ' . implode(', ', $failed) . "\n");
	exit(1);
}

echo "All repo tests passed.\n";
