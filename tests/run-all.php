<?php

/**
 * Runs the repo's offline tests (CI's "Repo tests" step calls this).
 * Each script exits non-zero on failure.
 *
 * Run: php tests/run-all.php
 */

declare(strict_types=1);

$tests = [
	'pro-params-guard-test.php',
	'partial-save-guard.php',
	'enum-guard.php',
	'installer-guard.php',
	'tool-arguments-test.php',
	'tool-list-mode-test.php',
	'schemaorg-guard.php',
	'own-options-test.php',
	'fetch-guard.php',
	'restricted-timer-test.php',
	'api-save-guard-test.php',
	'oauth-diagnostics-test.php',
	'two-factor-gate-test.php',
	'mcp-endpoint-path-test.php',
	'form-filter-test.php',
	'core-acl-test.php',
	'install-privilege-guard.php',
	'api-token-visibility-test.php',
	'catalog-trust-test.php',
	'protected-options-test.php',
	'permissions-guard-test.php',
	'connection-check-test.php',
	'logs-own-rows-test.php',
	'activity-log-flood-test.php',
	'call-privacy-test.php',
	'fetch-proof-test.php',
	'api-auth-route-test.php',
	'fetch-live-test.php',
	'field-value-safety-test.php',
	'schema-acl-test.php',
	'read-access-test.php',
	'privilege-guard-test.php',
	'low-hardening-test.php',
	'permission-gate-test.php',
];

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
