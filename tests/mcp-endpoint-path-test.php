<?php

/**
 * McpEndpointPath: the plugins treat a request as MCP for J's MCP endpoint
 * only when its PATH is exactly the endpoint path for this site. This checks:
 *  - the index.php form and the URL-rewriting form, at the root and in a
 *    subfolder, with or without one trailing slash, with any query string;
 *  - an endpoint path that only appears in the query string, or as part of a
 *    longer path, is refused;
 *  - percent-encoding is decoded once (as Joomla's API router does), double
 *    encoding is not, and "." / ".." segments are refused;
 *  - full URLs (absolute-form request targets) work the same way.
 *
 * Run: php tests/mcp-endpoint-path-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$root = dirname(__DIR__);
require $root . '/packages/com_csmcpforj/admin/src/Helper/McpEndpointPath.php';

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

$yes = static fn (string $uri, string $base = ''): bool => McpEndpointPath::matches($uri, $base);

// 1. Every form that reaches the endpoint today.
check($yes('/api/index.php/v1/mcp'), 'exact index.php path');
check($yes('/api/index.php/v1/mcp/'), 'one trailing slash');
check($yes('/api/v1/mcp'), 'URL-rewriting form');
check($yes('/api/index.php/v1/mcp?csmcpforj_selftest=auth-header&nonce=0123'), 'query string on the endpoint (header self-test)');
check($yes('/api/index.php//v1/mcp'), 'duplicate slash collapsed (Joomla routes it too)');
check($yes('/api/index.php/v1/mcp//'), 'two trailing slashes collapse to one, then stripped');
check($yes('//api/index.php/v1/mcp'), 'leading double slash is a path, not a host name');
check($yes('https://example.org/api/index.php/v1/mcp'), 'absolute-form request target');
check($yes('/sub/api/index.php/v1/mcp', '/sub'), 'subfolder install');
check($yes('/sub/api/v1/mcp?x=1', '/sub/'), 'subfolder, rewriting form, base with trailing slash');
check($yes('/my site/api/index.php/v1/mcp', '/my site'), 'subfolder with a space');
check($yes('/my%20site/api/index.php/v1/mcp', '/my site'), 'encoded subfolder name');
check($yes('/api/index.php/v1/%6Dcp'), 'encoded letter decoded once');
check($yes('/api/index.php/v1%2Fmcp'), 'encoded slash decoded once (as Joomla routes it)');

// 2. Not the endpoint.
check(!$yes('/api/index.php/v1/users?x=/api/index.php/v1/mcp'), 'endpoint path in the query string is refused');
check(!$yes('/api/index.php/v1/users#/api/index.php/v1/mcp'), 'endpoint path in a fragment is refused');
check(!$yes('/api/index.php/v1/users%3Fx=/api/index.php/v1/mcp'), 'encoded "?" does not split the path');
check(!$yes('/api/index.php/v1/mcpx'), 'longer last segment refused');
check(!$yes('/api/index.php/v1/mcp/extra'), 'deeper path refused');
check(!$yes('/api/index.php/v1/users/../mcp'), 'dot-dot segment refused');
check(!$yes('/api/index.php/v1/mcp/../users'), 'dot-dot after the endpoint refused');
check(!$yes('/api/index.php/v1/./mcp'), 'dot segment refused');
check(!$yes('/api/index.php/v1/%2E%2E/v1/mcp'), 'encoded dot-dot refused');
check(!$yes('/api/index.php/v1/%256Dcp'), 'double encoding is not decoded twice');
check(!$yes('/x/api/index.php/v1/mcp'), 'other prefix at a root install refused');
check(!$yes('/api/index.php/v1/mcp', '/sub'), 'root path refused for a subfolder install');
check(!$yes('/other/api/index.php/v1/mcp', '/sub'), 'other subfolder refused');
check(!$yes('/sub/api/index.php/v1/mcp'), 'subfolder path refused for a root install');
check(!$yes('/administrator/index.php?option=com_x&u=/api/index.php/v1/mcp'), 'admin address with the path in the query refused');
check(!$yes('/API/index.php/v1/mcp'), 'case differs: refused');
check(!$yes('/api/index.php/v1/mcp%00'), 'NUL byte refused');
check(!$yes(''), 'empty request target');
check(!$yes('*'), 'asterisk-form request target');
check(!$yes('https://example.org/api/index.php/v1/users?u=/api/index.php/v1/mcp'), 'absolute form, path in query refused');

// 3. paths() and normalise().
check(McpEndpointPath::paths('') === ['/api/index.php/v1/mcp', '/api/v1/mcp'], 'paths at the root');
check(McpEndpointPath::paths('/sub') === ['/sub/api/index.php/v1/mcp', '/sub/api/v1/mcp'], 'paths in a subfolder');
check(McpEndpointPath::normalise('/a//b/?q=1') === '/a/b', 'normalise strips query, collapses slashes, strips one trailing slash');
check(McpEndpointPath::normalise('/') === '/', 'normalise keeps the bare root');

// 4. siteBaseFromApiBase(): only the API folder itself is removed.
check(McpEndpointPath::siteBaseFromApiBase('/api') === '', 'API base at the root');
check(McpEndpointPath::siteBaseFromApiBase('/api/') === '', 'API base at the root, trailing slash');
check(McpEndpointPath::siteBaseFromApiBase('/sub/api') === '/sub', 'API base in a subfolder');
check(McpEndpointPath::siteBaseFromApiBase('/apidemo/api') === '/apidemo', 'a folder whose name starts with api keeps its name');
check(McpEndpointPath::siteBaseFromApiBase('/my/api/site/api') === '/my/api/site', 'only the last /api is removed');
check($yes('/apidemo/api/index.php/v1/mcp', McpEndpointPath::siteBaseFromApiBase('/apidemo/api')), 'endpoint of a site in /apidemo');
check(!$yes('/demo/api/index.php/v1/mcp', McpEndpointPath::siteBaseFromApiBase('/apidemo/api')), 'not another folder\'s endpoint');

// 5. Both plugins read REQUEST_URI raw: Joomla's 'string' filter decodes
// HTML entities (&#63; would become ?), which the path test must not see.
$auth = (string) file_get_contents($root . '/packages/plg_api-authentication_csmcpforj/src/Extension/Csmcpforj.php');
$sys  = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php');
check(str_contains($auth, "McpEndpointPath::matches((string) \$server->get('REQUEST_URI', '', 'raw')"), 'api-auth plugin reads REQUEST_URI raw');
check(str_contains($sys, "McpEndpointPath::matches((string) \$app->input->server->get('REQUEST_URI', '', 'raw')"), 'system plugin reads REQUEST_URI raw for the endpoint test');
check($yes('/api/index.php/v1/mcp&#63;x=1') === false, 'an HTML entity in the path is not decoded');

echo "mcp-endpoint-path: $pass passed, $fail failed\n";

exit($fail === 0 ? 0 : 1);
