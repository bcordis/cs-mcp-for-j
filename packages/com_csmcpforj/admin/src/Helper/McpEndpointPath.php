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
 * "Is this request addressed to MCP for J's MCP endpoint?"
 *
 * The plugins handle MCP requests specially (Accept header, Bearer token,
 * OAuth access tokens, the 401 challenge), so the test must name exactly one
 * address: the request PATH, compared in full with the endpoint path under
 * this site's API base path (Uri::base(true) in the API application, the same
 * prefix Joomla's API router strips). The query string and fragment never
 * count, and neither does a path that only starts with, ends with or contains
 * the endpoint path.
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

	/** The endpoint below the API base path, as the Dashboard shows it. */
	public const PATH = '/index.php' . self::ROUTE;

	/**
	 * The endpoint paths under an API base path such as "/api" or "/sub/api":
	 * the index.php form the Dashboard shows, and the form URL rewriting serves.
	 *
	 * The base path may come decoded (from SCRIPT_NAME) or as written (a Live
	 * Site URL): either form names the same folder, so both are listed.
	 *
	 * @return  string[]
	 */
	public static function paths(string $apiBasePath): array
	{
		$paths = [];

		foreach ([$apiBasePath, rawurldecode($apiBasePath)] as $base) {
			$base    = rtrim((string) preg_replace('#/{2,}#', '/', $base), '/');
			$paths[] = $base . self::PATH;
			$paths[] = $base . self::ROUTE;
		}

		return array_values(array_unique($paths));
	}

	/**
	 * @param   string  $requestUri   REQUEST_URI (origin form), or a full URL.
	 * @param   string  $apiBasePath  The API application's base path, e.g. "/api" or "/sub/api".
	 */
	public static function matches(string $requestUri, string $apiBasePath): bool
	{
		// The API application always runs in a folder; without one there is
		// nothing to compare with.
		if (trim($apiBasePath, '/') === '') {
			return false;
		}

		$path = self::normalise($requestUri);

		return $path !== null && \in_array($path, self::paths($apiBasePath), true);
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
			// Everything before the first "?" or "#" is the path. (parse_url
			// would read a leading "//" as a host name.)
			$path = substr($requestUri, 0, strcspn($requestUri, '?#'));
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
