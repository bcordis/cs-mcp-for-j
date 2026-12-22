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
 * "Does the Authorization header reach PHP?" (2.19.0, Diagnostics).
 *
 * Both ways of connecting send their credential in the Authorization header
 * (an OAuth access token, or a Joomla API token as a Bearer token). Some
 * hosts drop that header before PHP sees it (PHP as CGI/FastCGI without
 * CGIPassAuth, some proxies and security rules), and then every request
 * looks like one with no credentials at all: OAuth apps are sent to sign in
 * again and again, API-key apps get 401.
 *
 * The Dashboard's connection check and the Diagnostics page POST to the MCP
 * endpoint with ?csmcpforj_selftest=auth-header&nonce=<32 hex> and a made-up
 * "Authorization: Bearer mcpj_selftest_<nonce>" header (never a real token).
 * The system plugin answers with what arrived: only yes/no facts about the
 * request's own headers, never a header value.
 *
 * No Joomla dependency: tests/oauth-diagnostics-test.php runs it with plain PHP.
 */
final class AuthHeaderCheck
{
	public const QUERY_KEY   = 'csmcpforj_selftest';
	public const QUERY_VALUE = 'auth-header';
	public const PREFIX      = 'mcpj_selftest_';

	/** Is this request the header check? */
	public static function isRequest(array $get, string $method): bool
	{
		return strtoupper($method) === 'POST' && ($get[self::QUERY_KEY] ?? null) === self::QUERY_VALUE;
	}

	/** A fresh nonce for one check. */
	public static function nonce(): string
	{
		return bin2hex(random_bytes(16));
	}

	/** The header value a check sends. */
	public static function headerValue(string $nonce): string
	{
		return 'Bearer ' . self::PREFIX . $nonce;
	}

	/**
	 * The answer to a check request.
	 *
	 * @param array<string,mixed> $server $_SERVER
	 * @param array<string,mixed> $get    $_GET
	 *
	 * @return array{service: string, check: string, received: bool, intact: bool, via: string, x_joomla_token_received: bool}
	 */
	public static function answer(array $server, array $get): array
	{
		$via   = '';
		$value = '';

		foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
			if (is_string($server[$key] ?? null) && $server[$key] !== '') {
				$via   = $key;
				$value = $server[$key];
				break;
			}
		}

		$nonce  = is_string($get['nonce'] ?? null) && preg_match('/^[a-f0-9]{32}$/', $get['nonce']) ? $get['nonce'] : '';
		$intact = $nonce !== '' && $value !== '' && hash_equals(self::headerValue($nonce), trim($value));

		return [
			'service'                 => 'cs-mcp-for-j',
			'check'                   => self::QUERY_VALUE,
			'received'                => $value !== '',
			'intact'                  => $intact,
			'via'                     => $via,
			'x_joomla_token_received' => is_string($server['HTTP_X_JOOMLA_TOKEN'] ?? null) && $server['HTTP_X_JOOMLA_TOKEN'] !== '',
		];
	}

	/**
	 * Reads an answer: 'ok', 'missing' (the header never reached PHP),
	 * 'changed' (it arrived, but not as sent) or 'unexpected' (the answer
	 * didn't come from MCP for J: a firewall, a cache, an old version).
	 */
	public static function verdict(int $status, string $body): string
	{
		$json = json_decode($body, true);

		if ($status !== 200 || !is_array($json) || ($json['check'] ?? '') !== self::QUERY_VALUE) {
			return 'unexpected';
		}

		if (empty($json['received'])) {
			return 'missing';
		}

		return !empty($json['intact']) ? 'ok' : 'changed';
	}
}
