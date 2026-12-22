<?php

/**
 * McpEndpointPath: the plugins treat a request as MCP for J's MCP endpoint
 * (and accept an MCP for J OAuth token for it) only when the request PATH is
 * exactly the endpoint path under the API base path. The query string,
 * fragment, longer or shorter paths, dot segments and other prefixes never
 * count.
 *
 * The api-authentication plugin also requires Joomla's API router to have
 * routed the request to com_csmcpforj / mcp / handle. That check is what
 * stops a Host header that changes Joomla's own idea of the path (Joomla
 * builds its URI from Host + REQUEST_URI); it needs Joomla, so it is tested
 * on the J5/J6 sandboxes, not here.
 *
 * Run: php tests/mcp-endpoint-path-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

require dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/Helper/McpEndpointPath.php';

use Cybersalt\Component\Csmcpforj\Administrator\Helper\McpEndpointPath;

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

$is = static fn (string $uri, string $base = '/api'): bool => McpEndpointPath::matches($uri, $base);

// 1. The endpoint.
check($is('/api/index.php/v1/mcp'), 'exact endpoint path');
check($is('/api/index.php/v1/mcp?csmcpforj_selftest=auth-header&nonce=1'), 'query string on the endpoint itself');
check($is('/api/index.php/v1/mcp#x'), 'fragment on the endpoint itself');
check($is('https://example.org/api/index.php/v1/mcp'), 'absolute-form request target');
check($is('/sub/api/index.php/v1/mcp', '/sub/api'), 'subfolder install');
check($is('/sub/api/index.php/v1/mcp?x=1', '/sub/api/'), 'subfolder, base with trailing slash');
check($is('/my%20site/api/index.php/v1/mcp', '/my site/api'), 'encoded subfolder name');
check($is('/api/index.php/v1/%6Dcp'), 'encoded letter decoded once (Joomla routes it to MCP too)');
check($is('/api/index.php/v1%2Fmcp'), 'encoded slash decoded once (Joomla routes it to MCP too)');
check($is('/a%2541/api/index.php/v1/mcp', '/a%41/api'), 'folder literally named "a%41" (base already decoded)');
check($is('/my%20site/api/index.php/v1/mcp', '/my%20site/api'), 'base as written in a Live Site URL (encoded)');
check(!$is('/a%2541/api/index.php/v1/users', '/a%41/api'), 'folder "a%41", another address');

// 2. Not the endpoint: the H1 forms and every variant of them.
check(!$is('/api/index.php/v1/users?x=/api/index.php/v1/mcp'), 'endpoint path in the query string');
check(!$is('/api/index.php/v1/users?x=%2Fapi%2Findex.php%2Fv1%2Fmcp'), 'encoded endpoint path in the query string');
check(!$is('/api/index.php/v1/users#/api/index.php/v1/mcp'), 'endpoint path in a fragment');
check(!$is('/api/index.php/v1/users%3Fx=/api/index.php/v1/mcp'), 'encoded "?" does not end the path');
check(!$is('/api/index.php/v1/users%23/api/index.php/v1/mcp'), 'encoded "#" does not end the path');
check(!$is('/api/index.php/v1/users/api/index.php/v1/mcp'), 'endpoint path as a path suffix');
check(!$is('/api/index.php/v1/users;/api/index.php/v1/mcp'), 'endpoint path after a ";" path parameter');
check(!$is('/api/index.php/v1/mcp;x=1'), 'path parameter on the endpoint');
check(!$is('/api/index.php/v1/mcp/../users'), 'dot-dot after the endpoint');
check(!$is('/api/index.php/v1/mcp/%2E%2E/users'), 'encoded dot-dot after the endpoint');
check(!$is('/api/index.php/v1/mcp%2F..%2Fusers'), 'encoded slashes and dot-dot after the endpoint');
check(!$is('/api/index.php/v1/users/../mcp'), 'dot-dot into the endpoint');
check(!$is('/api/index.php/v1/./mcp'), 'dot segment');
check(!$is('/api/index.php/v1/mcp.'), 'trailing dot');
check(!$is('/api/index.php/v1/mcp./'), 'trailing dot and slash');
check(!$is('/api/index.php/v1/mcp/'), 'trailing slash (Joomla does not route it to MCP)');
check(!$is('/api/index.php/v1/mcp/extra'), 'deeper path');
check(!$is('/api/index.php/v1/mcpx'), 'longer last segment');
check(!$is('/api/index.php//v1/mcp'), 'double slash');
check(!$is('//api/index.php/v1/mcp'), 'leading double slash');
check(!$is('/api/index.php/v1//mcp'), 'double slash before mcp');
check(!$is('/api/index.php/v1%2F%2Fmcp'), 'encoded double slash');
check(!$is('/API/index.php/v1/mcp'), 'different case in the base');
check(!$is('/api/index.php/V1/MCP'), 'different case in the route');
check(!$is('/api/index.php/v1/%256Dcp'), 'double encoding is decoded once only');
check(!$is('/api/index.php/v1/mcp%00'), 'NUL byte');
check(!$is('/api/index.php/v1/mcp%20'), 'trailing space');
check(!$is('/api/index.php/v1/mcp+'), 'trailing plus');
check(!$is('/x/api/index.php/v1/mcp'), 'other prefix at a root install');
check(!$is('/api/index.php/v1/mcp', '/sub/api'), 'root path refused for a subfolder install');
check(!$is('/sub/api/index.php/v1/mcp'), 'subfolder path refused for a root install');
check(!$is('/api/v1/mcp'), 'rewrite form (never matched before; not added by this fix)');
check(!$is('/administrator/index.php?u=/api/index.php/v1/mcp', '/administrator'), 'administrator address with the path in the query');
check(!$is('https://example.org/api/index.php/v1/users?u=/api/index.php/v1/mcp'), 'absolute form, path in the query');
check(!$is('https://example.org/x?/api/index.php/v1/mcp'), 'absolute form, path after "?"');
check(!$is(''), 'empty request target');
check(!$is('*'), 'asterisk-form request target');
check(!$is('/api/index.php/v1/mcp', ''), 'empty base path');

echo "mcp-endpoint-path: $pass passed, $fail failed\n";

exit($fail === 0 ? 0 : 1);
