<?php

/**
 * McpEndpointPath: the plugins treat a request as MCP for J's MCP endpoint
 * (and accept an MCP for J OAuth token for it) only when the request PATH is
 * exactly the endpoint path under the API base path. This checks:
 *  - the index.php form and the URL-rewriting form, at the root and in a
 *    subfolder, with or without extra slashes, with any query string;
 *  - an endpoint path that only appears in the query string or a fragment, or
 *    as part of a longer path, is refused;
 *  - percent-encoding is decoded once (as Joomla's API router does), double
 *    encoding is not, and "." / ".." segments are refused;
 *  - full URLs (absolute-form request targets) work the same way.
 *
 * The api-authentication plugin also requires Joomla's API router to have
 * routed the request to com_csmcpforj / mcp / handle: api-auth-route-test.php.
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

$is = static fn (string $uri, string $base = '/api'): bool => McpEndpointPath::matches($uri, $base);

// 1. Every form of the endpoint.
check($is('/api/index.php/v1/mcp'), 'exact index.php path');
check($is('/api/index.php/v1/mcp/'), 'one trailing slash');
check($is('/api/v1/mcp'), 'URL-rewriting form');
check($is('/api/index.php/v1/mcp?csmcpforj_selftest=auth-header&nonce=0123'), 'query string on the endpoint (header self-test)');
check($is('/api/index.php/v1/mcp#x'), 'fragment on the endpoint itself');
check($is('/api/index.php//v1/mcp'), 'duplicate slash collapsed (Joomla routes it too)');
check($is('/api/index.php/v1//mcp'), 'duplicate slash before mcp collapsed');
check($is('/api/index.php/v1%2F%2Fmcp'), 'encoded duplicate slash collapsed');
check($is('/api/index.php/v1/mcp//'), 'two trailing slashes collapse to one, then stripped');
check($is('//api/index.php/v1/mcp'), 'leading double slash is a path, not a host name');
check($is('https://example.org/api/index.php/v1/mcp'), 'absolute-form request target');
check($is('/sub/api/index.php/v1/mcp', '/sub/api'), 'subfolder install');
check($is('/sub/api/v1/mcp?x=1', '/sub/api/'), 'subfolder, rewriting form, base with trailing slash');
check($is('/my site/api/index.php/v1/mcp', '/my site/api'), 'subfolder with a space');
check($is('/my%20site/api/index.php/v1/mcp', '/my site/api'), 'encoded subfolder name');
check($is('/my%20site/api/index.php/v1/mcp', '/my%20site/api'), 'base as written in a Live Site URL (encoded)');
check($is('/a%2541/api/index.php/v1/mcp', '/a%41/api'), 'folder literally named "a%41" (base already decoded)');
check($is('/api/index.php/v1/%6Dcp'), 'encoded letter decoded once (Joomla routes it to MCP too)');
check($is('/api/index.php/v1%2Fmcp'), 'encoded slash decoded once (Joomla routes it to MCP too)');
check($is('/apidemo/api/index.php/v1/mcp', '/apidemo/api'), 'endpoint of a site in /apidemo');
check($is('/my/api/site/api/index.php/v1/mcp', '/my/api/site/api'), 'a site below another folder named api');

// 2. Not the endpoint.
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
check(!$is('/api/index.php/v1/%2E%2E/v1/mcp'), 'encoded dot-dot before the endpoint');
check(!$is('/api/index.php/v1/./mcp'), 'dot segment');
check(!$is('/api/index.php/v1/mcp.'), 'trailing dot');
check(!$is('/api/index.php/v1/mcp./'), 'trailing dot and slash');
check(!$is('/api/index.php/v1/mcp/extra'), 'deeper path');
check(!$is('/api/index.php/v1/mcpx'), 'longer last segment');
check(!$is('/API/index.php/v1/mcp'), 'different case in the base');
check(!$is('/api/index.php/V1/MCP'), 'different case in the route');
check(!$is('/api/index.php/v1/%256Dcp'), 'double encoding is decoded once only');
check(!$is('/api/index.php/v1/mcp%00'), 'NUL byte');
check(!$is('/api/index.php/v1/mcp%20'), 'trailing space');
check(!$is('/api/index.php/v1/mcp+'), 'trailing plus');
check(!$is('/api/index.php/v1/mcp&#63;x=1'), 'an HTML entity in the path is not decoded');
check(!$is('/x/api/index.php/v1/mcp'), 'other prefix at a root install');
check(!$is('/api/index.php/v1/mcp', '/sub/api'), 'root path refused for a subfolder install');
check(!$is('/other/api/index.php/v1/mcp', '/sub/api'), 'other subfolder refused');
check(!$is('/sub/api/index.php/v1/mcp'), 'subfolder path refused for a root install');
check(!$is('/demo/api/index.php/v1/mcp', '/apidemo/api'), 'not another folder\'s endpoint');
check(!$is('/a%2541/api/index.php/v1/users', '/a%41/api'), 'folder "a%41", another address');
check(!$is('/administrator/index.php?u=/api/index.php/v1/mcp', '/administrator'), 'administrator address with the path in the query');
check(!$is('/administrator/index.php?option=com_x&u=/api/index.php/v1/mcp'), 'administrator address, API base');
check(!$is('https://example.org/api/index.php/v1/users?u=/api/index.php/v1/mcp'), 'absolute form, path in the query');
check(!$is('https://example.org/x?/api/index.php/v1/mcp'), 'absolute form, path after "?"');
check(!$is(''), 'empty request target');
check(!$is('*'), 'asterisk-form request target');
check(!$is('/api/index.php/v1/mcp', ''), 'empty base path');
check(!$is('/index.php/v1/mcp', ''), 'empty base path never makes a site address the endpoint');
check(!$is('/v1/mcp', '/'), 'nor does a bare slash');

// 3. paths() and normalise().
check(McpEndpointPath::paths('/api') === ['/api/index.php/v1/mcp', '/api/v1/mcp'], 'paths at the root');
check(McpEndpointPath::paths('/sub/api/') === ['/sub/api/index.php/v1/mcp', '/sub/api/v1/mcp'], 'paths in a subfolder');
check(McpEndpointPath::normalise('/a//b/?q=1') === '/a/b', 'normalise strips query, collapses slashes, strips one trailing slash');
check(McpEndpointPath::normalise('/') === '/', 'normalise keeps the bare root');

// 4. Both plugins read REQUEST_URI raw (Joomla's 'string' filter decodes HTML
// entities: &#63; would become ?) and pass the API application's base path.
$auth = (string) file_get_contents($root . '/packages/plg_api-authentication_csmcpforj/src/Extension/Csmcpforj.php');
$sys  = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php');
check(str_contains($auth, "McpEndpointPath::matches((string) \$server->get('REQUEST_URI', '', 'raw'), Uri::base(true))"), 'api-auth plugin reads REQUEST_URI raw');
check(str_contains($sys, "self::isMcpEndpoint((string) \$app->input->server->get('REQUEST_URI', '', 'raw'), \Joomla\CMS\Uri\Uri::base(true))"), 'system plugin reads REQUEST_URI raw for the endpoint test');
check(str_contains($sys, 'return McpEndpointPath::matches($requestUri, $apiBasePath);'), 'system plugin uses the shared test');

echo "mcp-endpoint-path: $pass passed, $fail failed\n";

exit($fail === 0 ? 0 : 1);
