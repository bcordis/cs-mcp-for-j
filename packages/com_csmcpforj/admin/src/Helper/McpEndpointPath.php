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
 * Only the request PATH counts, and it must be exactly the endpoint path
 * under this site's API base path (Uri::base(true) in the API application,
 * the same prefix Joomla's API router strips). The query string and fragment
 * never count, and a path that only starts with, ends with or contains the
 * endpoint path is not the endpoint. The path is decoded once, as Joomla's
 * API router decodes it.
 *
 * No Joomla dependency: tests/mcp-endpoint-path-test.php runs it with plain PHP.
 */
final class McpEndpointPath
{
	/** The endpoint below the API base path (route v1/mcp, plg_webservices_csmcpforj). */
	public const PATH = '/index.php/v1/mcp';

	/**
	 * @param   string  $requestUri   REQUEST_URI (origin form), or a full URL.
	 * @param   string  $apiBasePath  The API application's base path, e.g. "/api" or "/sub/api".
	 */
	public static function matches(string $requestUri, string $apiBasePath): bool
	{
		if ($requestUri === '') {
			return false;
		}

		if ($requestUri[0] === '/') {
			// Everything before the first "?" or "#" is the path. (parse_url
			// would read a leading "//" as a host name.)
			$path = substr($requestUri, 0, strcspn($requestUri, '?#'));
		} else {
			$path = parse_url($requestUri, PHP_URL_PATH);

			if (!\is_string($path)) {
				return false;
			}
		}

		// The base path may come decoded (from SCRIPT_NAME) or as written (a
		// Live Site URL): either form names the same folder.
		$path = rawurldecode($path);

		return $path === rtrim($apiBasePath, '/') . self::PATH || $path === rtrim(rawurldecode($apiBasePath), '/') . self::PATH;
	}
}
