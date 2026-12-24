<?php

/**
 * @package     Cybersalt.MCPforJ
 * @copyright   Copyright (C) 2026 Cybersalt. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Firewalls that block MCP and OAuth requests (GitHub #2).
 *
 * Field reports: RSFirewall answered every MCP call with "403 Access Forbidden
 * — Malware detected" (energizethemes.com, 2026-05-25), and on 2026-10-31 an
 * agency user's RSFirewall blocked the claude.ai sign-in until two exceptions
 * were added, while the host's WAF (o2switch TigerProtect) answered 503.
 * On 2026-11-02 the same user found Route 66 (an SEO extension) answering
 * ?csmcpforj_oauth=... with the home page, and Cloudflare's Browser Integrity
 * Check / Security Level blocking the server-to-server calls.
 *
 * detect() names the Joomla-side firewalls that are switched on, so the
 * Dashboard can show the exceptions for each. check() asks the site's own
 * public addresses the questions an AI app asks, and says which answers did
 * not come from MCP for J.
 */
final class FirewallHelper
{
	/**
	 * Product key => system plugin elements that do the blocking. The
	 * component alone blocks nothing, so only an enabled plugin counts.
	 * Route 66 isn't a firewall, but it takes over the sign-in URLs the same way.
	 */
	private const FIREWALLS = [
		'rsfirewall'    => ['rsfirewall'],
		'admintools'    => ['admintools'],
		'securitycheck' => ['securitycheck', 'securitycheckpro'],
		'route66'       => ['route66'],
	];

	/** @return string[] product keys of the firewalls switched on, e.g. ['rsfirewall'] */
	public static function detect(): array
	{
		$elements = array_merge(...array_values(self::FIREWALLS));

		try {
			$db    = Factory::getContainer()->get(DatabaseInterface::class);
			$found = $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName('element'))
					->from($db->quoteName('#__extensions'))
					->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
					->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
					->where($db->quoteName('enabled') . ' = 1')
					->whereIn($db->quoteName('element'), $elements, ParameterType::STRING)
			)->loadColumn() ?: [];
		} catch (\Throwable $e) {
			return [];
		}

		$keys = [];

		foreach (self::FIREWALLS as $key => $plugins) {
			if (array_intersect($plugins, $found)) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * Does Admin Tools log Super Users out right after a correct password on
	 * the site's login page (#83, "Forbid frontend Super Administrator
	 * login")? OAuth sign-in uses that page, so a Super User gets a bare 403
	 * and MCP for J never sees the request. Its settings are one JSON row.
	 */
	public static function superUserLoginForbidden(): bool
	{
		if (!\in_array('admintools', self::detect(), true)) {
			return false;
		}

		try {
			$db = Factory::getContainer()->get(DatabaseInterface::class);

			return self::forbidsSuperUserLogin((string) $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName('value'))
					->from($db->quoteName('#__admintools_storage'))
					->where($db->quoteName('key') . ' = ' . $db->quote('cparams'))
			)->loadResult());
		} catch (\Throwable $e) {
			return false;
		}
	}

	public static function forbidsSuperUserLogin(string $settings): bool
	{
		$settings = json_decode($settings, true);

		return is_array($settings) && (int) ($settings['nofesalogin'] ?? 0) === 1;
	}

	/**
	 * May this user see everything a check gets back, and check any address
	 * the request came in on? Without a Live Site URL that address is the
	 * request's own Host header, which the sender chooses. Super Users: yes.
	 * Anyone when the site has a Live Site URL: yes, the address is the
	 * site's. Others: only a normal public address (addressAllowed()), and
	 * only whether MCP for J answered, not what else did.
	 */
	private static function fullCheck(): bool
	{
		$app = Factory::getApplication();

		if (trim((string) $app->get('live_site', '')) !== '') {
			return true;
		}

		$user = $app->getIdentity();

		return $user !== null && $user->authorise('core.admin');
	}

	/** A host name with a dot, on the standard http or https port: no IP address, no local name, no other port. */
	public static function addressAllowed(string $root): bool
	{
		$parts  = parse_url($root);
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host   = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));

		if (!\in_array($scheme, ['http', 'https'], true) || (isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80))) {
			return false;
		}

		// The last label of a real name has a letter; an IP address, in any
		// notation (127.1, 0x7f.1, [::1]), ends in a number or a bracket.
		return (bool) preg_match('/^[a-z0-9_.-]+\.(?!0x)[a-z0-9-]*[a-z][a-z0-9-]*$/', $host)
			&& !preg_match('/\.(local|localhost|localdomain|internal|intranet|lan|home|corp|private)$/', $host);
	}

	/**
	 * Ask this site's public addresses what an AI app asks while connecting,
	 * from the web server itself. Nothing is changed and nothing lands in the
	 * activity log as a problem (selftest=1, and a revoke with no client is a
	 * no-op that RFC 7009 answers with 200).
	 *
	 * @return array<int, array{label: string, ok: bool, detail: string}>
	 */
	public static function check(bool $oauthEnabled): array
	{
		$root   = rtrim(Uri::root(), '/');
		$full   = self::fullCheck();
		$checks = [];

		if (!$full && !self::addressAllowed($root)) {
			return [['label' => Text::_('COM_CSMCPFORJ_CHECK_ENDPOINT'), 'ok' => false, 'detail' => Text::_('COM_CSMCPFORJ_CHECK_NEEDS_LIVE_SITE')]];
		}

		$checks[] = self::probe(
			Text::_('COM_CSMCPFORJ_CHECK_ENDPOINT'),
			'POST',
			$root . '/api/index.php/v1/mcp',
			'{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"mcp-for-j-connection-check","version":"1"}}}',
			['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'],
			// Without credentials the endpoint answers 401; with OAuth on, the
			// 401 must point apps at the sign-in details.
			static fn (int $code, string $body, string $wwwAuth): bool => $code === 401
				&& (!$oauthEnabled || stripos($wwwAuth, 'resource_metadata=') !== false),
			'COM_CSMCPFORJ_CHECK_OK_ENDPOINT',
			$full
		);

		// While OAuth is off, the right answer from the sign-in addresses is
		// "switched off"; say so in words, not as a bare 404.
		$oauthOk = $oauthEnabled ? null : 'COM_CSMCPFORJ_CHECK_OK_OFF';

		$checks[] = self::probe(
			Text::_('COM_CSMCPFORJ_CHECK_DISCOVERY'),
			'GET',
			$root . '/.well-known/oauth-protected-resource?selftest=1',
			'',
			['Accept' => 'application/json'],
			static function (int $code, string $body) use ($oauthEnabled): bool {
				$json = json_decode($body, true);

				return $oauthEnabled
					? $code === 200 && !empty($json['authorization_servers'])
					: $code === 404 && ($json['error'] ?? '') === 'oauth_disabled';
			},
			$oauthOk ?? 'COM_CSMCPFORJ_CHECK_OK_DISCOVERY',
			$full
		);

		$checks[] = self::probe(
			Text::_('COM_CSMCPFORJ_CHECK_OAUTH_ENDPOINTS'),
			'POST',
			$root . '/index.php?csmcpforj_oauth=revoke&selftest=1',
			'token=connection-check',
			['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
			static function (int $code, string $body) use ($oauthEnabled): bool {
				$json = json_decode($body, true);

				return $oauthEnabled
					? $code === 200 && is_array($json)
					: $code === 404 && ($json['error'] ?? '') === 'oauth_disabled';
			},
			$oauthOk ?? 'COM_CSMCPFORJ_CHECK_OK_OAUTH',
			$full
		);

		$checks[] = self::authHeaderProbe();

		// Read from Admin Tools' settings, not asked: only a real sign-in shows it.
		if ($oauthEnabled && self::superUserLoginForbidden()) {
			$checks[] = [
				'label'  => Text::_('COM_CSMCPFORJ_CHECK_SUPERLOGIN'),
				'ok'     => false,
				'detail' => Text::_('COM_CSMCPFORJ_CHECK_SUPERLOGIN_BLOCKED'),
			];
		}

		return $checks;
	}

	/**
	 * Does the Authorization header reach PHP at the MCP endpoint (2.19.0)?
	 * Sends a made-up Bearer value (AuthHeaderCheck), never a real token.
	 *
	 * @return array{label: string, ok: bool, detail: string, verdict: string}
	 */
	public static function authHeaderProbe(): array
	{
		$root  = rtrim(Uri::root(), '/');
		$full  = self::fullCheck();
		$label = Text::_('COM_CSMCPFORJ_CHECK_AUTH_HEADER');

		if (!$full && !self::addressAllowed($root)) {
			return ['label' => $label, 'ok' => false, 'verdict' => 'unreachable', 'detail' => Text::_('COM_CSMCPFORJ_CHECK_NEEDS_LIVE_SITE')];
		}

		$nonce = AuthHeaderCheck::nonce();
		$url   = $root . '/api/index.php/v1/mcp?' . AuthHeaderCheck::QUERY_KEY . '=' . AuthHeaderCheck::QUERY_VALUE . '&nonce=' . $nonce;

		try {
			$http     = HttpFactory::getHttp(['follow_location' => false]);
			$response = $http->post($url, '{}', [
				'Authorization' => AuthHeaderCheck::headerValue($nonce),
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json, text/event-stream',
				'User-Agent'    => 'MCP for J connection check',
			], 10);
		} catch (\Throwable $e) {
			return ['label' => $label, 'ok' => false, 'verdict' => 'unreachable', 'detail' => Text::sprintf('COM_CSMCPFORJ_CHECK_UNREACHABLE', self::reason($e, $root, $full))];
		}

		$verdict = AuthHeaderCheck::verdict($response->getStatusCode(), (string) $response->getBody());

		return [
			'label'   => $label,
			'ok'      => $verdict === 'ok',
			'verdict' => $verdict,
			'detail'  => $verdict === 'unexpected'
				? Text::sprintf('COM_CSMCPFORJ_CHECK_AUTH_HEADER_UNEXPECTED', $response->getStatusCode())
				: Text::_('COM_CSMCPFORJ_CHECK_AUTH_HEADER_' . strtoupper($verdict)),
		];
	}

	/** Why a check got no answer: the HTTP client's words, or for a limited check just the host name asked. */
	private static function reason(\Throwable $e, string $url, bool $full): string
	{
		return $full ? mb_substr($e->getMessage(), 0, 200) : (string) parse_url($url, PHP_URL_HOST);
	}

	/**
	 * @param callable(int, string, string): bool $expected
	 * @param bool $full  Show what else answered (see fullCheck()).
	 *
	 * @return array{label: string, ok: bool, detail: string}
	 */
	private static function probe(string $label, string $method, string $url, string $body, array $headers, callable $expected, string $okKey, bool $full): array
	{
		$headers['User-Agent'] = 'MCP for J connection check';

		try {
			$http     = HttpFactory::getHttp(['follow_location' => false]);
			$response = $method === 'POST'
				? $http->post($url, $body, $headers, 10)
				: $http->get($url, $headers, 10);
		} catch (\Throwable $e) {
			return ['label' => $label, 'ok' => false, 'detail' => Text::sprintf('COM_CSMCPFORJ_CHECK_UNREACHABLE', self::reason($e, $url, $full))];
		}

		$code     = $response->getStatusCode();
		$text     = (string) $response->getBody();
		$location = $response->getHeaderLine('Location');

		if ($expected($code, $text, $response->getHeaderLine('WWW-Authenticate'))) {
			return ['label' => $label, 'ok' => true, 'detail' => Text::_($okKey)];
		}

		if (!$full) {
			return ['label' => $label, 'ok' => false, 'detail' => Text::sprintf('COM_CSMCPFORJ_CHECK_UNEXPECTED', $code, '…')];
		}

		if ($code >= 300 && $code < 400 && $location !== '') {
			return ['label' => $label, 'ok' => false, 'detail' => Text::sprintf('COM_CSMCPFORJ_CHECK_REDIRECT', $code, $location)];
		}

		// Show what answered instead: a firewall page names itself in the
		// first words more often than not.
		$snippet = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', '', $text)) ?? ''));
		$detail  = Text::sprintf('COM_CSMCPFORJ_CHECK_UNEXPECTED', $code, mb_substr($snippet, 0, 160));

		// Every answer through Cloudflare carries CF-RAY, Joomla's own included,
		// so this only says Cloudflare is in front, not that it blocked.
		if ($response->getHeaderLine('CF-RAY') !== '' || stripos($response->getHeaderLine('Server'), 'cloudflare') !== false) {
			$detail .= ' ' . Text::_('COM_CSMCPFORJ_CHECK_CLOUDFLARE');
		}

		return ['label' => $label, 'ok' => false, 'detail' => $detail];
	}
}
