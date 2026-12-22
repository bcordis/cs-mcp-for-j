<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

/**
 * "Is this request for MCP for J's MCP endpoint?"
 *
 * The plugins handle MCP requests specially (Accept header, Bearer token,
 * OAuth access tokens, the 401 challenge), so the test must name exactly one
 * address: the request PATH, compared in full with this site's endpoint path.
 * The query string never counts, and neither does a path that only starts
 * with, ends with or contains the endpoint path.
 *
 * The path is decoded once and duplicate slashes are collapsed, as Joomla's
 * API router reads it, so every address Joomla routes to the endpoint is
 * recognised. A path with "." or ".." segments is never the endpoint.
 *
 * No Joomla dependency: tests/mcp-endpoint-path-test.php runs it with plain PHP.
 */
final class McpEndpointPath
{
	/** Joomla's API route for the endpoint (plg_webservices_csmcpforj). */
	public const ROUTE = '/v1/mcp';

	/**
	 * The endpoint paths for a site whose base path (Uri::root(true)) is $basePath:
	 * the index.php form the Dashboard shows, and the form URL rewriting serves.
	 *
	 * @return  string[]
	 */
	public static function paths(string $basePath): array
	{
		$base = rtrim((string) preg_replace('#/{2,}#', '/', $basePath), '/');

		return [
			$base . '/api/index.php' . self::ROUTE,
			$base . '/api' . self::ROUTE,
		];
	}

	/**
	 * The site's base path from the API application's base path
	 * (Uri::base(true), e.g. "/sub/api"): only the last "/api" is the API
	 * folder. (Uri::root(true) in the API application removes every "/api",
	 * which breaks a site in a folder such as "/apidemo".)
	 */
	public static function siteBaseFromApiBase(string $apiBase): string
	{
		return (string) preg_replace('#/api$#i', '', rtrim($apiBase, '/'));
	}

	/** Does $requestUri (REQUEST_URI, or a full URL) address the MCP endpoint of the site at $basePath? */
	public static function matches(string $requestUri, string $basePath): bool
	{
		$path = self::normalise($requestUri);

		return $path !== null && \in_array($path, self::paths($basePath), true);
	}

	/**
	 * The request path, ready to compare: no query or fragment, decoded once,
	 * duplicate slashes collapsed, one trailing slash removed. Null when there
	 * is no usable path.
	 */
	public static function normalise(string $requestUri): ?string
	{
		if ($requestUri === '') {
			return null;
		}

		if ($requestUri[0] === '/') {
			// A request target: everything before "?" or "#" is the path.
			// (parse_url would read a leading "//" as a host name.)
			$path = (string) preg_replace('/[?#].*$/s', '', $requestUri);
		} else {
			$path = parse_url($requestUri, PHP_URL_PATH);

			if (!\is_string($path)) {
				return null;
			}
		}

		$path = rawurldecode($path);

		if ($path === '' || $path[0] !== '/' || str_contains($path, "\0")) {
			return null;
		}

		$path = (string) preg_replace('#/{2,}#', '/', $path);

		foreach (explode('/', $path) as $segment) {
			if ($segment === '.' || $segment === '..') {
				return null;
			}
		}

		if (\strlen($path) > 1 && str_ends_with($path, '/')) {
			$path = substr($path, 0, -1);
		}

		return $path;
	}
}
