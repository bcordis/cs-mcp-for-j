<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\OAuth;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\PermissionHelper;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\TwoFactorGate;
use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Utilities\IpHelper;

/**
 * OAuth 2.1 authorization for the MCP endpoint (GitHub #36).
 *
 * Makes this Joomla site both the authorization server and the protected
 * resource for its own MCP endpoint, so clients whose "add connector" dialog
 * only speaks OAuth (ChatGPT custom connectors, claude.ai / Claude Desktop
 * "Add custom connector") can connect. It runs ALONGSIDE Joomla API tokens,
 * which keep working exactly as before.
 *
 * What is implemented, per the MCP authorization spec (2025-06-18):
 *   - Protected Resource Metadata (RFC 9728) and the 401 WWW-Authenticate
 *     challenge that points at it.
 *   - Authorization Server Metadata (RFC 8414), also answered at
 *     /.well-known/openid-configuration for clients that only look there.
 *   - Dynamic Client Registration (RFC 7591). Public clients by default;
 *     clients that ask for client_secret_post / client_secret_basic get a
 *     secret.
 *   - Client ID Metadata Documents (MCP spec 2025-11-25, #53): a client_id
 *     that is an https URL is fetched, checked and cached as a public client.
 *     This is claude.ai's "Use Claude's published identity" option.
 *   - Authorization code with PKCE, S256 only. The authorize step uses the
 *     site's own Joomla login, then Joomla's own two-factor step
 *     (TwoFactorGate: this endpoint answers before Joomla would ask), and
 *     then a consent screen naming the app and the Joomla user it will act as.
 *   - Resource Indicators (RFC 8707): tokens are bound to this site's MCP
 *     endpoint and are only accepted there. A request naming another
 *     server's resource, or only scopes we don't issue, is refused at
 *     register, authorize and token (invalid_target / invalid_scope).
 *   - Rotating refresh tokens with reuse detection, and revocation (RFC 7009).
 *
 * Tokens are opaque random strings. Only their SHA-256 hashes are stored.
 * An access token stops working at once when it expires, is revoked, its app
 * is revoked, OAuth is switched off, or its user is blocked, deleted, or
 * changes password.
 *
 * Written from scratch for this project (GPL-2.0-or-later).
 */
final class OAuthServer
{
	public const ACCESS_PREFIX  = 'mcpj_at_';
	public const REFRESH_PREFIX = 'mcpj_rt_';

	/** Query-string key that routes a site request to an OAuth endpoint. */
	public const QUERY_KEY = 'csmcpforj_oauth';

	public const SCOPE = 'mcp';

	/** Standard sign-in scopes some apps add. Ignored, never refused (see foreignScopes). */
	private const IGNORED_SCOPES = ['openid', 'profile', 'email', 'offline_access'];

	/** Query key naming a sign-in request kept in the visitor's session (#82). */
	public const REQUEST_KEY = 'csmcpforj_request';

	private const SESSION_REQUESTS    = 'csmcpforj.oauth_requests';
	private const REQUEST_TTL_SECONDS = 1800;
	private const MAX_KEPT_REQUESTS   = 5;
	private const MAX_REQUEST_BYTES   = 8192;

	/** This response is a login page without the template (plainSignInPage). */
	private static bool $plainPage = false;

	private const CODE_TTL_SECONDS       = 600;
	private const REGISTRATIONS_PER_HOUR = 20;
	private const MAX_REDIRECT_URIS      = 10;
	private const MAX_REDIRECT_URI_LENGTH = 2000;

	/** A registration nobody ever approved is removed after this many days. */
	private const UNAPPROVED_CLIENT_DAYS = 30;

	/**
	 * Client ID Metadata Documents (#53). The URL is stored hashed under this
	 * prefix, because client_id columns are varchar(64) and URLs are longer.
	 */
	private const CIMD_PREFIX        = 'mcpj_cimd_';
	private const CIMD_FAILED_PREFIX = 'mcpj_cimdx_';
	private const CIMD_TTL_SECONDS = 86400;
	private const CIMD_MAX_BYTES   = 10240;

	private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

	private const T_CLIENTS = '#__csmcpforj_oauth_clients';
	private const T_CODES   = '#__csmcpforj_oauth_codes';
	private const T_TOKENS  = '#__csmcpforj_oauth_tokens';

	/** @var array<string, array|null> per-request validation cache */
	private static array $validated = [];

	/** @var array<string, string> why a token failed validation, by token hash */
	private static array $rejections = [];

	/** @var array<string, int> the user a refused token belonged to, by token hash (for the log) */
	private static array $rejectionUsers = [];

	/** Activity-log context for the current OAuth request (app, user). */
	private static array $logCtx = [];

	/** Why the last authenticateClient() call returned null. */
	private static string $clientFailure = '';

	// ------------------------------------------------------------------
	// Configuration and URLs
	// ------------------------------------------------------------------

	public static function isEnabled(): bool
	{
		return (bool) ComponentHelper::getParams('com_csmcpforj')->get('oauth_enabled', 0);
	}

	private static function accessTtl(): int
	{
		$ttl = (int) ComponentHelper::getParams('com_csmcpforj')->get('oauth_access_ttl', 3600);

		return max(300, min($ttl, 86400));
	}

	private static function refreshTtl(): int
	{
		$days = (int) ComponentHelper::getParams('com_csmcpforj')->get('oauth_refresh_days', 30);

		return max(1, min($days, 365)) * 86400;
	}

	/** Site base URL with no trailing slash. Used as the OAuth issuer. */
	public static function issuer(): string
	{
		return rtrim(Uri::root(), '/');
	}

	/** The protected resource: this site's MCP endpoint. */
	public static function resourceUrl(): string
	{
		return self::issuer() . '/api/index.php/v1/mcp';
	}

	public static function endpoint(string $name): string
	{
		return self::issuer() . '/index.php?' . self::QUERY_KEY . '=' . rawurlencode($name);
	}

	/**
	 * Where the 401 challenge points clients for the resource metadata.
	 *
	 * The well-known path only reaches Joomla when URL rewriting is on (the
	 * .htaccess sends unknown paths to index.php). Without rewriting, point at
	 * an index.php URL Joomla always receives. RFC 9728 allows any URL here.
	 */
	public static function resourceMetadataUrl(): string
	{
		if ((int) Factory::getApplication()->get('sef_rewrite', 0) === 1) {
			return self::issuer() . '/.well-known/oauth-protected-resource';
		}

		return self::endpoint('resource-metadata');
	}

	public static function challengeHeader(string $error = '', string $description = ''): string
	{
		$header = 'Bearer realm="mcp", resource_metadata="' . self::resourceMetadataUrl() . '"';

		if ($error !== '') {
			$header .= ', error="' . $error . '"';

			if ($description !== '') {
				$header .= ', error_description="' . str_replace('"', "'", $description) . '"';
			}
		}

		return $header;
	}

	public static function protectedResourceMetadata(): array
	{
		return [
			'resource'                 => self::resourceUrl(),
			'authorization_servers'    => [self::issuer()],
			'scopes_supported'         => [self::SCOPE],
			'bearer_methods_supported' => ['header'],
			'resource_name'            => (string) Factory::getApplication()->get('sitename', 'Joomla') . ' (MCP for J)',
		];
	}

	public static function authorizationServerMetadata(): array
	{
		return [
			'issuer'                                => self::issuer(),
			'authorization_endpoint'                => self::endpoint('authorize'),
			'token_endpoint'                        => self::endpoint('token'),
			'registration_endpoint'                 => self::endpoint('register'),
			'revocation_endpoint'                   => self::endpoint('revoke'),
			'response_types_supported'              => ['code'],
			'response_modes_supported'              => ['query'],
			'grant_types_supported'                 => ['authorization_code', 'refresh_token'],
			'code_challenge_methods_supported'      => ['S256'],
			'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
			'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
			'scopes_supported'                      => [self::SCOPE],
			'authorization_response_iss_parameter_supported' => true,
			// claude.ai only offers its published identity when this is true
			// AND 'none' is an accepted token endpoint auth method.
			'client_id_metadata_document_supported' => self::cimdAvailable(),
		];
	}

	// ------------------------------------------------------------------
	// Request routing (site application, from the system plugin)
	// ------------------------------------------------------------------

	/**
	 * Cheap test, run on every site request: is this one of ours?
	 * Returns the endpoint name, or null.
	 *
	 * Only our own discovery documents match (#65): the bare forms and the
	 * forms suffixed with our MCP endpoint's path (RFC 8414 §3, RFC 9728
	 * §3.1), directly under the site's base path. Any other suffix belongs to
	 * someone else (SP Page Builder 7's MCP connector answers
	 * /.well-known/oauth-authorization-server/api/index.php/v1/sppagebuilder/oauth)
	 * and is left to Joomla.
	 *
	 * $basePath is Uri::root(true) ('' or '/subfolder'); a parameter so the
	 * match can be tested without a Joomla application.
	 */
	public static function matchRequest(string $path, ?string $queryValue, ?string $basePath = null): ?string
	{
		if ($queryValue !== null && $queryValue !== '') {
			$name = strtolower($queryValue);

			return in_array($name, ['authorize', 'token', 'register', 'revoke', 'metadata', 'resource-metadata'], true)
				? $name : null;
		}

		if (!str_contains($path, '/.well-known/')) {
			return null;
		}

		$base  = rtrim($basePath ?? Uri::root(true), '/');
		$paths = [];

		foreach (['oauth-protected-resource' => 'resource-metadata', 'oauth-authorization-server' => 'metadata', 'openid-configuration' => 'metadata'] as $document => $route) {
			foreach (['', '/api/index.php/v1/mcp'] as $suffix) {
				$paths[$base . '/.well-known/' . $document . $suffix] = $route;

				// Subfolder install: the RFC places the document at the host
				// root with the subfolder in the suffix. That only reaches
				// Joomla if the host passes it on, but it names this site;
				// so does the same suffix under the subfolder.
				if ($base !== '') {
					$paths['/.well-known/' . $document . $base . $suffix]         = $route;
					$paths[$base . '/.well-known/' . $document . $base . $suffix] = $route;
				}
			}
		}

		return $paths[rtrim($path, '/')] ?? null;
	}

	public static function handle(string $route, CMSApplication $app): void
	{
		try {
			switch ($route) {
				case 'resource-metadata':
					if (!isset($_GET['selftest'])) {
						self::log('info', 'oauth.discovery', 'Sent the protected-resource metadata (step 1 of an app connecting).');
					}

					self::sendJson(self::protectedResourceMetadata(), 200, true);
					break;
				case 'metadata':
					// The Dashboard's "Ready" check fetches this on every visit.
					if (!isset($_GET['selftest'])) {
						self::log('info', 'oauth.discovery', 'Sent the authorization-server metadata (step 2 of an app connecting).');
					}

					self::sendJson(self::authorizationServerMetadata(), 200, true);
					break;
				case 'register':
					self::handleRegister($app);
					break;
				case 'authorize':
					self::handleAuthorize($app);
					break;
				case 'token':
					self::handleToken($app);
					break;
				case 'revoke':
					self::handleRevoke($app);
					break;
			}
		} catch (\Throwable $e) {
			ActivityLog::exception('oauth', 'oauth.' . $route, $e, self::$logCtx);
			self::sendJson([
				'error'             => 'server_error',
				'error_description' => 'The authorization server hit an error. A site administrator can see the details under Components > MCP for J > Logs.',
			], 500, true);
		}

		$app->close();
	}

	/**
	 * Answer an OAuth endpoint while OAuth sign-in is switched off (#52).
	 *
	 * These requests used to fall through to Joomla, so the well-known
	 * documents came back as the site's HTML 404 page and claude.ai only said it
	 * "cannot register". Now the app gets a JSON error naming the cause, the
	 * sign-in page says it in words, and the Logs and Dashboard record that an
	 * app tried.
	 */
	public static function handleDisabled(string $route, CMSApplication $app): void
	{
		$description = 'OAuth sign-in is switched off on this site. A Super User can switch it on in the Joomla admin: Components > MCP for J > Options > OAuth sign-in.';

		// ?selftest=1 is the Dashboard's own check.
		if (!isset($_GET['selftest'])) {
			$ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);

			self::log('warning', 'oauth.disabled', 'An app tried to connect by signing in (' . $route . '), but OAuth sign-in is switched off in Options, so it was refused.', [
				'details' => ['endpoint' => $route, 'user_agent' => $ua],
			]);
		}

		if ($route === 'authorize') {
			self::renderPage(self::t('COM_CSMCPFORJ_OAUTH_PAGE_DISABLED_TITLE'), self::t('COM_CSMCPFORJ_OAUTH_PAGE_DISABLED_BODY'), 404);
		} else {
			self::sendJson(['error' => 'oauth_disabled', 'error_description' => $description], 404, true);
		}

		$app->close();
	}

	/** Write an OAuth activity-log entry with this request's app and user. */
	private static function log(string $status, string $event, string $summary, array $context = []): void
	{
		ActivityLog::{$status}('oauth', $event, $summary, array_merge(self::$logCtx, $context));
	}

	/** Log a refused OAuth request and send the JSON error. */
	private static function refuse(string $event, string $error, string $description, int $status = 400): void
	{
		self::log('warning', $event, 'Refused (' . $error . '): ' . $description, ['details' => ['http_status' => $status]]);
		self::sendJson(['error' => $error, 'error_description' => $description], $status, true);
	}

	// ------------------------------------------------------------------
	// Dynamic Client Registration (RFC 7591)
	// ------------------------------------------------------------------

	private static function handleRegister(CMSApplication $app): void
	{
		if (self::method() === 'OPTIONS') {
			self::sendCorsPreflight();

			return;
		}

		if (self::method() !== 'POST') {
			self::refuse('oauth.register', 'invalid_request', 'Use POST.', 405);

			return;
		}

		$db = self::db();
		$ip = self::ip();

		// Tokens being handed out clean up too; without one, registrations alone must.
		if (random_int(1, 20) === 1) {
			self::purgeUnapprovedClients();
		}

		if (self::recentClientCount() >= self::REGISTRATIONS_PER_HOUR) {
			self::refuse('oauth.register', 'invalid_request', 'Too many registrations from this address. Try again later.', 429);

			return;
		}

		$body = json_decode((string) file_get_contents('php://input'), true);

		if (!is_array($body)) {
			self::refuse('oauth.register', 'invalid_client_metadata', 'The request body must be JSON.');

			return;
		}

		// RFC 7591 has no resource field, but some apps send one: refuse
		// registering for another server's resource here, not at sign-in.
		foreach (array_filter((array) ($body['resource'] ?? []), 'is_string') as $resource) {
			if (!self::resourceMatches($resource)) {
				self::refuse('oauth.register', 'invalid_target', self::foreignMessage($resource, []));

				return;
			}
		}

		$foreignScopes = self::foreignScopes(is_string($body['scope'] ?? null) ? $body['scope'] : '');

		if ($foreignScopes !== []) {
			self::refuse('oauth.register', 'invalid_client_metadata', self::foreignMessage('', $foreignScopes));

			return;
		}

		$uris = $body['redirect_uris'] ?? null;

		if (!is_array($uris) || $uris === [] || count($uris) > self::MAX_REDIRECT_URIS) {
			self::refuse('oauth.register', 'invalid_redirect_uri', 'redirect_uris must list 1 to ' . self::MAX_REDIRECT_URIS . ' URIs.');

			return;
		}

		$clean = [];

		foreach ($uris as $uri) {
			if (is_string($uri) && strlen($uri) > self::MAX_REDIRECT_URI_LENGTH) {
				self::refuse('oauth.register', 'invalid_redirect_uri', 'Each redirect URI may be at most ' . self::MAX_REDIRECT_URI_LENGTH . ' characters.');

				return;
			}

			if (!is_string($uri) || !self::isAcceptableRedirectUri($uri)) {
				self::refuse('oauth.register', 'invalid_redirect_uri', 'Redirect URIs must be https, a loopback http address, or an app-specific scheme. Got: ' . (is_string($uri) ? mb_substr($uri, 0, 200) : gettype($uri)));

				return;
			}

			$clean[] = $uri;
		}

		$authMethod = (string) ($body['token_endpoint_auth_method'] ?? 'none');

		if (!in_array($authMethod, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
			self::refuse('oauth.register', 'invalid_client_metadata', 'Unsupported token_endpoint_auth_method: ' . mb_substr($authMethod, 0, 40));

			return;
		}

		$grantTypes = isset($body['grant_types']) && is_array($body['grant_types'])
			? array_values(array_intersect($body['grant_types'], ['authorization_code', 'refresh_token']))
			: ['authorization_code', 'refresh_token'];

		if (!in_array('authorization_code', $grantTypes, true)) {
			self::refuse('oauth.register', 'invalid_client_metadata', 'grant_types must include authorization_code.');

			return;
		}

		$name = trim(strip_tags((string) ($body['client_name'] ?? '')));
		$name = $name === '' ? 'Unnamed MCP client' : mb_substr($name, 0, 200);

		$clientId = 'mcpj_client_' . bin2hex(random_bytes(16));
		$secret   = $authMethod === 'none' ? '' : bin2hex(random_bytes(32));
		$now      = self::sqlDate();

		$row = (object) [
			'client_id'          => $clientId,
			'client_secret_hash' => $secret === '' ? '' : hash('sha256', $secret),
			'auth_method'        => $authMethod,
			'client_name'        => $name,
			'redirect_uris'      => json_encode($clean, JSON_UNESCAPED_SLASHES),
			'created'            => $now,
			'created_ip'         => $ip,
			'revoked'            => 0,
		];
		$db->insertObject(self::T_CLIENTS, $row);

		$response = [
			'client_id'                  => $clientId,
			'client_id_issued_at'        => time(),
			'client_name'                => $name,
			'redirect_uris'              => $clean,
			'grant_types'                => $grantTypes,
			'response_types'             => ['code'],
			'token_endpoint_auth_method' => $authMethod,
			'scope'                      => self::SCOPE,
		];

		if ($secret !== '') {
			$response['client_secret']            = $secret;
			$response['client_secret_expires_at'] = 0;
		}

		self::log('success', 'oauth.register', 'Registered the app "' . $name . '".', [
			'subject'   => $name,
			'client_id' => $clientId,
			'details'   => ['redirect_uris' => $clean, 'token_endpoint_auth_method' => $authMethod, 'grant_types' => $grantTypes],
		]);

		self::sendJson($response, 201, true);
	}

	/**
	 * https anywhere; plain http only to a loopback address (RFC 8252 §7.3);
	 * or a private-use app scheme such as cursor:// or vscode:// (§7.1).
	 * Never javascript:, data:, file: or similar.
	 */
	private static function isAcceptableRedirectUri(string $uri): bool
	{
		if (strlen($uri) > 2000 || str_contains($uri, '#') || !self::isUnambiguousUri($uri)) {
			return false;
		}

		$parts  = parse_url($uri);
		$scheme = strtolower((string) ($parts['scheme'] ?? ''));

		if ($scheme === 'https') {
			return !empty($parts['host']);
		}

		if ($scheme === 'http') {
			return self::isLoopbackHost((string) ($parts['host'] ?? ''));
		}

		if ($scheme === '' || !preg_match('/^[a-z][a-z0-9+.\-]*$/', $scheme)) {
			return false;
		}

		return !in_array($scheme, ['javascript', 'data', 'file', 'vbscript', 'blob', 'about', 'ftp', 'ws', 'wss'], true);
	}

	/**
	 * Refuses addresses that PHP and browsers can read differently. With a
	 * backslash, "http://evil.com\@localhost/cb" is localhost to some PHP
	 * versions and evil.com to a browser, which would send the code there.
	 * User info has no place in a redirect address either.
	 */
	private static function isUnambiguousUri(string $uri): bool
	{
		if (preg_match('/[[:cntrl:][:space:]]/', $uri) || str_contains($uri, '\\')) {
			return false;
		}

		$parts = parse_url($uri);

		return is_array($parts) && !isset($parts['user']) && !isset($parts['pass']);
	}

	private static function isLoopbackHost(string $host): bool
	{
		return in_array(strtolower($host), self::LOOPBACK_HOSTS, true);
	}

	/**
	 * Exact match, except that a loopback http address may use any port
	 * (RFC 8252 §7.3). Desktop apps such as Claude Code listen on a new port
	 * each session and publish "http://localhost/callback" without one.
	 */
	private static function redirectUriAllowed(string $requested, array $registered): bool
	{
		// Also covers addresses registered before this check existed.
		if (!self::isUnambiguousUri($requested)) {
			return false;
		}

		if (in_array($requested, $registered, true)) {
			return true;
		}

		$req = parse_url($requested);

		if (!is_array($req) || strtolower((string) ($req['scheme'] ?? '')) !== 'http' || !self::isLoopbackHost((string) ($req['host'] ?? ''))) {
			return false;
		}

		foreach ($registered as $uri) {
			$reg = parse_url((string) $uri);

			if (is_array($reg)
				&& strtolower((string) ($reg['scheme'] ?? '')) === 'http'
				&& strtolower((string) ($reg['host'] ?? '')) === strtolower((string) $req['host'])
				&& (string) ($reg['path'] ?? '') === (string) ($req['path'] ?? '')
				&& (string) ($reg['query'] ?? '') === (string) ($req['query'] ?? '')) {
				return true;
			}
		}

		return false;
	}

	// ------------------------------------------------------------------
	// Client ID Metadata Documents (#53)
	// ------------------------------------------------------------------

	/** CIMD needs PHP's curl to pin the address it checked (see fetchCimdDocument). */
	private static function cimdAvailable(): bool
	{
		return function_exists('curl_init');
	}

	public static function isCimdClientId(string $clientId): bool
	{
		return str_starts_with($clientId, 'https://');
	}

	/**
	 * The stored key of a published identity. Apps must send the URL, so the
	 * cached copy is always checked for age and redirect addresses.
	 */
	private static function isInternalClientId(string $clientId): bool
	{
		return str_starts_with($clientId, self::CIMD_PREFIX) || str_starts_with($clientId, self::CIMD_FAILED_PREFIX);
	}

	/**
	 * IPv6 prefixes that carry an IPv4 address, which FILTER_FLAG_GLOBAL_RANGE
	 * lets through: NAT64 (64:ff9b::/96, 64:ff9b:1::/48), 6to4 (2002::/16) and
	 * the deprecated site-local fec0::/10.
	 */
	private static function isTranslatedAddress(string $ip): bool
	{
		$bin = @inet_pton($ip);

		if ($bin === false || strlen($bin) !== 16) {
			return false;
		}

		$hex = bin2hex($bin);

		return str_starts_with($hex, '0064ff9b') || str_starts_with($hex, '2002')
			|| (hexdec(substr($hex, 0, 3)) & 0xffc) === 0xfec;
	}

	private static function cimdKey(string $url): string
	{
		return self::CIMD_PREFIX . substr(hash('sha256', $url), 0, 40);
	}

	/**
	 * The client for a published-identity URL, from the cache or freshly
	 * fetched. $mayFetch is true only on the authorize step (the user is
	 * there); the token and revoke steps use what authorize stored, so a
	 * slow or missing document never breaks a renewal.
	 */
	private static function findCimdClient(string $url, bool $mayFetch, string $wantRedirect = '', ?string &$why = null): ?object
	{
		$why = '';

		if (!self::validCimdUrl($url, $why)) {
			return null;
		}

		$key = self::cimdKey($url);
		$row = self::findClient($key);

		if ($row !== null) {
			$age       = time() - (int) strtotime((string) $row->created . ' UTC');
			$redirects = json_decode((string) $row->redirect_uris, true) ?: [];
			$covers    = $wantRedirect === '' || self::redirectUriAllowed($wantRedirect, $redirects);

			// Fresh and covering the request; or a token/revoke step, which
			// never fetches. A document that no longer lists the redirect is
			// re-read, but not more than every five minutes.
			if (!$mayFetch || ($age < self::CIMD_TTL_SECONDS && ($covers || $age < 300))) {
				return $row;
			}
		} elseif (!$mayFetch) {
			$why = 'its published identity was never read here (the sign-in step stores it)';

			return null;
		} elseif (self::recentClientCount() >= self::REGISTRATIONS_PER_HOUR) {
			$why = 'too many new apps from this address in the last hour; try again later';

			return null;
		}

		if (!self::cimdAvailable()) {
			$why = 'this web server cannot fetch it (PHP\'s curl extension is missing)';

			return null;
		}

		$doc = self::fetchCimdDocument($url, $why);
		$db  = self::db();

		if ($doc === null) {
			// A failed fetch still counts toward this address's hourly limit,
			// or anyone could make the site fetch URLs without end. The marker
			// is revoked (never usable) and purged after a day.
			$marker = (object) [
				'client_id'          => self::CIMD_FAILED_PREFIX . bin2hex(random_bytes(8)),
				'client_secret_hash' => '',
				'auth_method'        => 'none',
				'client_name'        => 'Unusable published identity',
				'redirect_uris'      => '[]',
				'created'            => self::sqlDate(),
				'created_ip'         => self::ip(),
				'revoked'            => 1,
			];
			$db->insertObject(self::T_CLIENTS, $marker);

			// Keep using a stored copy that still covers this request.
			return ($row !== null && isset($covers) && $covers) ? $row : null;
		}

		$fields = [
			'client_name'   => $doc['name'],
			'redirect_uris' => json_encode($doc['redirect_uris'], JSON_UNESCAPED_SLASHES),
			'created'       => self::sqlDate(),
			'created_ip'    => self::ip(),
		];

		if ($row === null) {
			$insert = (object) array_merge($fields, [
				'client_id'          => $key,
				'client_secret_hash' => '',
				'auth_method'        => 'none',
				'revoked'            => 0,
			]);
			$db->insertObject(self::T_CLIENTS, $insert);
		} else {
			$update = (object) array_merge($fields, ['id' => (int) $row->id]);
			$db->updateObject(self::T_CLIENTS, $update, 'id');
		}

		self::log('success', 'oauth.cimd', 'Read the published identity of "' . $doc['name'] . '".', [
			'subject'   => $doc['name'],
			'client_id' => $key,
			'details'   => ['document' => $url, 'redirect_uris' => $doc['redirect_uris']],
		]);

		return self::findClient($key);
	}

	/** @return array<int, string> CURLOPT_CAPATH or CURLOPT_CAINFO, or nothing if Joomla's CaBundle is missing. */
	private static function caOption(): array
	{
		if (!class_exists(\Composer\CaBundle\CaBundle::class)) {
			return [];
		}

		$ca = \Composer\CaBundle\CaBundle::getSystemCaRootBundlePath();

		return is_dir($ca) ? [CURLOPT_CAPATH => $ca] : [CURLOPT_CAINFO => $ca];
	}

	/** Registrations and published identities first seen from this address in the last hour. */
	private static function recentClientCount(): int
	{
		$db    = self::db();
		$ip    = self::ip();
		$since = self::sqlDate(-3600);

		return (int) $db->setQuery(
			$db->getQuery(true)
				->select('COUNT(*)')
				->from($db->quoteName(self::T_CLIENTS))
				->where($db->quoteName('created_ip') . ' = :ip')
				->where($db->quoteName('created') . ' > :since')
				->bind(':ip', $ip)
				->bind(':since', $since)
		)->loadResult();
	}

	/** The URL rules of the CIMD draft (§3), plus port 443 only, to narrow what we fetch. */
	private static function validCimdUrl(string $url, ?string &$why = null): bool
	{
		$parts = strlen($url) <= 2000 ? parse_url($url) : false;
		$path  = is_array($parts) ? (string) ($parts['path'] ?? '') : '';

		$why = match (true) {
			!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) => 'the client_id is not a valid https URL',
			isset($parts['user']) || isset($parts['pass'])                                                     => 'the client_id URL contains a username or password',
			str_contains($url, '#')                                                                            => 'the client_id URL contains a fragment',
			isset($parts['port']) && (int) $parts['port'] !== 443                                              => 'the client_id URL uses a port other than 443',
			$path === '' || $path === '/'                                                                      => 'the client_id URL has no path',
			(bool) array_intersect(explode('/', $path), ['.', '..'])                                           => 'the client_id URL contains . or .. segments',
			default                                                                                            => '',
		};

		return $why === '';
	}

	/**
	 * Fetch and check a published identity. The URL comes from an anonymous
	 * request, so this guards against server-side request forgery: every
	 * address the host resolves to must be public, curl is pinned to the
	 * address that was checked (no DNS rebinding in between), redirects are
	 * not followed, and size and time are capped.
	 *
	 * @return array{name: string, redirect_uris: string[]}|null
	 */
	private static function fetchCimdDocument(string $url, ?string &$why = null): ?array
	{
		$host = strtolower((string) parse_url($url, PHP_URL_HOST));
		$bare = trim($host, '[]');

		if (filter_var($bare, FILTER_VALIDATE_IP)) {
			$ips = [$bare];
		} else {
			$ips = @gethostbynamel($host) ?: [];

			foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
				if (!empty($record['ipv6'])) {
					$ips[] = (string) $record['ipv6'];
				}
			}
		}

		if ($ips === []) {
			$why = 'its host name ' . $host . ' does not resolve';

			return null;
		}

		foreach ($ips as $ip) {
			if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false || self::isTranslatedAddress($ip)) {
				$why = 'its host name resolves to a private or reserved address, which this site will not fetch';

				return null;
			}
		}

		$pin  = str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0];
		$body = '';
		$ch   = curl_init($url);

		curl_setopt_array($ch, [
			CURLOPT_RESOLVE        => [$bare . ':443:' . $pin],
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROXY          => '',
			CURLOPT_CONNECTTIMEOUT => 3,
			CURLOPT_TIMEOUT        => 5,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_HTTPHEADER     => ['Accept: application/json'],
			CURLOPT_USERAGENT      => 'MCP for J OAuth (Joomla)',
			CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$body): int {
				$body .= $chunk;

				// Returning a different length aborts the transfer.
				return strlen($body) > self::CIMD_MAX_BYTES ? 0 : strlen($chunk);
			},
		]);

		// Same CA choice as Joomla's own curl transport: the system bundle, or
		// Joomla's bundled one where PHP has none configured. (Set on its own:
		// spreading int-keyed options into the array above renumbers them.)
		curl_setopt_array($ch, self::caOption());

		$ok     = curl_exec($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$error  = curl_error($ch);
		curl_close($ch);

		if (strlen($body) > self::CIMD_MAX_BYTES) {
			$why = 'the document is larger than ' . self::CIMD_MAX_BYTES . ' bytes';

			return null;
		}

		if ($ok === false || $status !== 200) {
			$why = $ok === false ? 'fetching it failed (' . mb_substr($error, 0, 150) . ')' : 'fetching it returned HTTP ' . $status;

			return null;
		}

		$doc = json_decode($body, true);

		if (!is_array($doc)) {
			$why = 'the document is not JSON';

			return null;
		}

		if (($doc['client_id'] ?? null) !== $url) {
			$why = 'the document\'s client_id does not match its URL';

			return null;
		}

		$uris = $doc['redirect_uris'] ?? null;

		if (!is_array($uris) || $uris === [] || count($uris) > self::MAX_REDIRECT_URIS) {
			$why = 'the document must list 1 to ' . self::MAX_REDIRECT_URIS . ' redirect_uris';

			return null;
		}

		foreach ($uris as $uri) {
			if (!is_string($uri) || strlen($uri) > self::MAX_REDIRECT_URI_LENGTH || !self::isAcceptableRedirectUri($uri)) {
				$why = 'the document lists a redirect URI this site does not accept';

				return null;
			}
		}

		// Only public apps (none) are accepted. ChatGPT's document prefers
		// private_key_jwt but also lists none among the methods it supports
		// (#56), and our metadata offers no private_key_jwt, so it signs in
		// as a public app: PKCE and the document's redirect addresses then
		// protect it as they do any other public app.
		$method    = (string) ($doc['token_endpoint_auth_method'] ?? 'none');
		$supported = is_array($doc['token_endpoint_auth_methods_supported'] ?? null) ? $doc['token_endpoint_auth_methods_supported'] : [];

		if ($method !== 'none' && !in_array('none', $supported, true)) {
			$why = 'the app only signs in with ' . mb_substr($method, 0, 40) . ', which this site does not support yet (it accepts published identities of public apps, auth method none)';

			return null;
		}

		if (isset($doc['grant_types']) && (!is_array($doc['grant_types']) || !in_array('authorization_code', $doc['grant_types'], true))) {
			$why = 'the document\'s grant_types do not include authorization_code';

			return null;
		}

		// The name is self-asserted, so the host it was published on is
		// always shown with it (consent screen, Dashboard, Logs).
		$name = trim(strip_tags((string) ($doc['client_name'] ?? '')));
		$name = ($name === '' ? $host : mb_substr($name, 0, 120)) . ' (' . $host . ')';

		return ['name' => $name, 'redirect_uris' => array_values($uris)];
	}

	// ------------------------------------------------------------------
	// Authorization endpoint (code + PKCE, Joomla login, consent)
	// ------------------------------------------------------------------

	private static function handleAuthorize(CMSApplication $app): void
	{
		$isPost = self::method() === 'POST';
		$in     = $isPost ? $app->getInput()->post : $app->getInput()->get;

		$req = [
			'response_type'         => (string) $in->getString('response_type', ''),
			'client_id'             => (string) $in->getString('client_id', ''),
			'redirect_uri'          => (string) $in->getString('redirect_uri', ''),
			'state'                 => (string) $in->getString('state', ''),
			'code_challenge'        => (string) $in->getString('code_challenge', ''),
			'code_challenge_method' => (string) $in->getString('code_challenge_method', ''),
			'scope'                 => (string) $in->getString('scope', ''),
			'resource'              => (string) $in->getString('resource', ''),
		];

		// Back from the login page or the two-factor step: the request itself
		// waited in this visitor's session. Everything below checks it again.
		$requestId = $in->get(self::REQUEST_KEY, '', 'raw');
		$requestId = is_string($requestId) ? (string) preg_replace('/[^0-9a-f]/', '-', $requestId) : '-';

		if (!$isPost && $requestId !== '') {
			$kept = self::keptRequests($app)[$requestId]['req'] ?? null;

			if (!is_array($kept)) {
				self::log('warning', 'oauth.authorize', 'Sign-in page refused: the sign-in it belongs to is no longer in this browser session (it waited more than '
					. intdiv(self::REQUEST_TTL_SECONDS, 60) . ' minutes, was already answered, or cookies are blocked).');
				self::renderPage(self::t('COM_CSMCPFORJ_OAUTH_PAGE_EXPIRED_TITLE'), self::t('COM_CSMCPFORJ_OAUTH_PAGE_EXPIRED_BODY'), 400);

				return;
			}

			$req = array_merge($req, array_intersect_key($kept, $req));
		}

		// A request for another server's resource (RFC 8707), or with only
		// scopes we don't issue, comes from an app that found our sign-in for
		// another MCP server on this site (SP Page Builder 7, #65). Decided
		// before the app lookup, so a published identity is never fetched for it.
		$foreignScopes = self::foreignScopes($req['scope']);
		$foreignError  = match (true) {
			$req['resource'] !== '' && !self::resourceMatches($req['resource']) => 'invalid_target',
			$foreignScopes !== []                                                => 'invalid_scope',
			default                                                              => '',
		};

		// 1. Client and redirect URI first. Until both check out we must NOT
		//    redirect anywhere, or this endpoint becomes an open redirector.
		if (self::isCimdClientId($req['client_id'])) {
			// Published identity (#53): fetched here, before anything else.
			$client = self::findCimdClient($req['client_id'], $foreignError === '', $req['redirect_uri'], $why);

			if ($client === null && $foreignError !== '') {
				self::renderForeign($req, $foreignScopes);

				return;
			}

			if ($client === null) {
				self::log('warning', 'oauth.cimd', 'Sign-in page refused: could not use the published identity at ' . mb_substr($req['client_id'], 0, 300) . ': ' . $why . '.');
				self::renderPage(self::t('COM_CSMCPFORJ_OAUTH_PAGE_CIMD_TITLE'), self::t('COM_CSMCPFORJ_OAUTH_PAGE_CIMD_BODY', self::e($why)), 400);

				return;
			}
		} else {
			$client = self::isInternalClientId($req['client_id']) ? null : self::findClient($req['client_id']);
		}

		if ($client === null && $foreignError !== '') {
			self::renderForeign($req, $foreignScopes);

			return;
		}

		if ($client === null) {
			self::log('warning', 'oauth.authorize', 'Sign-in page refused: the app is not registered here, or was revoked.', [
				'client_id' => mb_substr($req['client_id'], 0, 64),
			]);
			self::renderPage(self::t('COM_CSMCPFORJ_OAUTH_PAGE_UNREGISTERED_TITLE'), self::t('COM_CSMCPFORJ_OAUTH_PAGE_UNREGISTERED_BODY'), 400);

			return;
		}

		self::$logCtx = ['subject' => (string) $client->client_name, 'client_id' => (string) $client->client_id];

		$registered = json_decode((string) $client->redirect_uris, true) ?: [];

		if ($req['redirect_uri'] === '' && count($registered) === 1) {
			$req['redirect_uri'] = (string) $registered[0];
		}

		if (!self::redirectUriAllowed($req['redirect_uri'], $registered)) {
			if ($foreignError !== '') {
				self::renderForeign($req, $foreignScopes);

				return;
			}

			self::log('warning', 'oauth.authorize', 'Sign-in page refused: the app asked to return to an address it did not register.', [
				'details' => ['requested' => mb_substr($req['redirect_uri'], 0, 500), 'registered' => $registered],
			]);
			self::renderPage(self::t('COM_CSMCPFORJ_OAUTH_PAGE_REDIRECT_TITLE'), self::t('COM_CSMCPFORJ_OAUTH_PAGE_REDIRECT_BODY'), 400);

			return;
		}

		// 2. Everything else is reported back to the app per RFC 6749 §4.1.2.1.
		if ($foreignError !== '') {
			self::redirectWithError($req, $foreignError, self::foreignMessage($foreignError === 'invalid_target' ? $req['resource'] : '', $foreignScopes));

			return;
		}

		if ($req['response_type'] !== 'code') {
			self::redirectWithError($req, 'unsupported_response_type', 'Only response_type=code is supported.');

			return;
		}

		if ($req['code_challenge'] === '' || $req['code_challenge_method'] !== 'S256') {
			self::redirectWithError($req, 'invalid_request', 'PKCE with code_challenge_method=S256 is required.');

			return;
		}

		if (!preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $req['code_challenge'])) {
			self::redirectWithError($req, 'invalid_request', 'Malformed code_challenge.');

			return;
		}

		// The request is about to wait in the session: anyone can send one, so
		// not one of any size. Real ones are a few hundred bytes.
		if (strlen(implode('', $req)) > self::MAX_REQUEST_BYTES) {
			$req['state'] = '';
			self::redirectWithError($req, 'invalid_request', 'The request is too large.');

			return;
		}

		// 3. Joomla login, on the site's own login page. The request waits in
		//    the session and the return address only names it (#82): Joomla
		//    URL-decodes that address after two-factor, and a firewall can
		//    refuse the "=https://" that leaves in it.
		$user = $app->getIdentity();

		if ($user === null || $user->guest) {
			self::log('info', 'oauth.authorize', 'Not signed in yet: sent the browser to this site\'s login page.');
			$app->enqueueMessage(self::t('COM_CSMCPFORJ_OAUTH_LOGIN_PROMPT', self::e((string) $app->get('sitename', 'Joomla'))), 'info');
			$app->redirect(self::loginUrl($app, self::resumeUrl(self::keepRequest($app, $req, $requestId))));

			return;
		}

		// The password alone is not enough: Joomla asks for the two-factor
		// code after this endpoint has answered, so it has to happen here.
		if (TwoFactorGate::isPending($app, $user)) {
			$resume = self::resumeUrl(self::keepRequest($app, $req, $requestId));

			if ($isPost) {
				self::log('warning', 'oauth.authorize', 'Allow / Deny answer refused: ' . $user->username . ' has not finished two-factor authentication.');
				$app->redirect($resume, 303);

				return;
			}

			self::log('info', 'oauth.authorize', $user->username . ' signed in; sent the browser to Joomla\'s two-factor authentication first.');

			if (!TwoFactorGate::run($app, $user, $resume)) {
				self::log('warning', 'oauth.authorize', 'Allow / Deny page not shown: ' . $user->username . ' has not finished two-factor authentication.');
				self::renderPage(self::t('COM_CSMCPFORJ_OAUTH_PAGE_EXPIRED_TITLE'), self::t('COM_CSMCPFORJ_OAUTH_PAGE_EXPIRED_BODY'), 403);

				return;
			}
		}

		self::$logCtx['user_id'] = (int) $user->id;

		if (!self::userMayUseMcp($user)) {
			self::log('warning', 'oauth.authorize', $user->username . ' signed in but may not use MCP (needs Web Services Login plus MCP for J access).', [
				'details' => [
					'core.login.api'      => $user->authorise('core.login.api'),
					'csmcpforj.use'       => $user->authorise('csmcpforj.use', 'com_csmcpforj'),
					'core.manage (com_)'  => $user->authorise('core.manage', 'com_csmcpforj'),
					'only own permissions' => PermissionHelper::ownPermissionsOnly(),
					'core.api (com_)'     => PermissionHelper::joomlaChecksApiAccess() ? $user->authorise('core.api', 'com_csmcpforj') : 'not checked by this Joomla version',
					'groups'              => array_values($user->getAuthorisedGroups()),
				],
			]);
			self::renderPage(
				self::t('COM_CSMCPFORJ_OAUTH_PAGE_NOT_ALLOWED_TITLE'),
				self::t('COM_CSMCPFORJ_OAUTH_PAGE_NOT_ALLOWED_BODY', self::e($user->name), self::e($user->username))
					. (PermissionHelper::hasApiAccess($user) ? '' : self::t('COM_CSMCPFORJ_OAUTH_PAGE_NOT_ALLOWED_API')),
				403
			);

			return;
		}

		// The token step checks the account again, so refuse here with the same rule instead of
		// letting the user approve and then fail one step later.
		if (self::loadActiveUser((int) $user->id, $why) === null) {
			self::log('warning', 'oauth.authorize', 'Allow / Deny page not shown: ' . $why . '.');
			self::renderPage(
				self::t('COM_CSMCPFORJ_OAUTH_PAGE_INACTIVE_TITLE'),
				self::t('COM_CSMCPFORJ_OAUTH_PAGE_INACTIVE_BODY', self::e($user->name), self::e($user->username), self::e($why)),
				403
			);

			return;
		}

		// 4. Consent.
		if (!$isPost) {
			self::log('info', 'oauth.authorize', 'Showed the Allow / Deny page to ' . $user->username . '.');
			self::renderConsent($req, $client, $user, $requestId);

			return;
		}

		if (!Session::checkToken('post')) {
			self::log('warning', 'oauth.authorize', 'Allow / Deny answer refused: the form token had expired (session timed out or cookies blocked).');
			self::renderPage(self::t('COM_CSMCPFORJ_OAUTH_PAGE_EXPIRED_TITLE'), self::t('COM_CSMCPFORJ_OAUTH_PAGE_EXPIRED_BODY'), 400);

			return;
		}

		// Answered: the address that led here must not bring the page back.
		self::forgetRequest($app, $requestId);

		if ($app->getInput()->post->getCmd('decision', '') !== 'allow') {
			self::redirectWithError($req, 'access_denied', 'The user declined.');

			return;
		}

		$code = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$db   = self::db();

		// A variable, never a cast literal: insertObject() takes the object by
		// reference, and PHP 8 throws on a literal (2.9.0 test builds failed
		// every sign-in here; found by Stefan Gagner).
		$codeRow = (object) [
			'code_hash'      => hash('sha256', $code),
			'client_id'      => (string) $client->client_id,
			'user_id'        => (int) $user->id,
			'redirect_uri'   => $req['redirect_uri'],
			'code_challenge' => $req['code_challenge'],
			'resource'       => self::resourceUrl(),
			'scope'          => self::SCOPE,
			'expires'        => self::sqlDate(self::CODE_TTL_SECONDS),
			'used'           => 0,
			'created'        => self::sqlDate(),
		];
		$db->insertObject(self::T_CODES, $codeRow);
		self::markApproved((string) $client->client_id);

		self::actionLog('COM_CSMCPFORJ_ACTIONLOG_OAUTH_CONSENT', (int) $user->id, (string) $client->client_name);
		self::log('success', 'oauth.authorize', $user->username . ' allowed "' . $client->client_name . '"; sent the app back with an authorization code.', [
			'details' => ['redirect_host' => (string) parse_url($req['redirect_uri'], PHP_URL_HOST)],
		]);

		self::redirectTo($req['redirect_uri'], ['code' => $code, 'state' => $req['state'], 'iss' => self::issuer()]);
	}

	/** @return array<string, array{t: int, req: array<string, string>}> sign-ins waiting in this session, oldest first */
	private static function keptRequests(CMSApplication $app): array
	{
		return self::liveRequests($app->getSession()->get(self::SESSION_REQUESTS, []), time());
	}

	/** Without the ones that waited too long, or aren't ours. */
	public static function liveRequests(mixed $stored, int $now): array
	{
		return array_filter(
			is_array($stored) ? $stored : [],
			static fn ($r): bool => is_array($r) && is_array($r['req'] ?? null)
				&& (int) ($r['t'] ?? 0) <= $now && (int) ($r['t'] ?? 0) > $now - self::REQUEST_TTL_SECONDS
		);
	}

	/** Keep this request in the session (its time starts at the first step), and return its random id. */
	private static function keepRequest(CMSApplication $app, array $req, string $id = ''): string
	{
		$kept = self::keptRequests($app);

		if ($id === '' || !isset($kept[$id])) {
			// The same request opened again keeps its id, and its time starts over.
			$id = (string) (array_search($req, array_map(static fn (array $r): array => $r['req'], $kept), true) ?: bin2hex(random_bytes(16)));
			unset($kept[$id]);
			$kept = array_slice($kept, -(self::MAX_KEPT_REQUESTS - 1), null, true) + [$id => ['t' => time(), 'req' => $req]];
			$app->getSession()->set(self::SESSION_REQUESTS, $kept);
		}

		return $id;
	}

	private static function forgetRequest(CMSApplication $app, string $id): void
	{
		$kept = self::keptRequests($app);

		if ($id !== '' && isset($kept[$id])) {
			unset($kept[$id]);
			$app->getSession()->set(self::SESSION_REQUESTS, $kept);
		}
	}

	/** Letters, digits and underscores only after the "=": decoding it changes nothing. */
	private static function resumeUrl(string $id): string
	{
		return self::endpoint('authorize') . '&' . self::REQUEST_KEY . '=' . $id;
	}

	/**
	 * The site's login page. Through its login menu item when there is one
	 * (#81): without an Itemid Joomla uses the Home item's template style,
	 * and a home page layout may not show the login form at all. Without a
	 * login menu item, plainSignInPage() sees to it.
	 */
	private static function loginUrl(CMSApplication $app, string $return): string
	{
		$link = 'index.php?option=com_users&view=login';
		$item = null;

		try {
			$item = $app->getMenu('site')?->getItems('link', $link, true);
		} catch (\Throwable $e) {
			// No menu: the plain page does it.
		}

		return Uri::root() . $link . (is_object($item) ? '&Itemid=' . (int) $item->id : '') . '&return=' . urlencode(base64_encode($return));
	}

	/**
	 * While an app's sign-in is waiting, show Joomla's login and two-factor
	 * pages without the template around them when they have no menu item of
	 * their own (#81): they'd get the Home item's layout, which may leave out
	 * the form. From the system plugin, after routing.
	 */
	public static function plainSignInPage(CMSApplication $app): void
	{
		$input = $app->getInput();

		if ($input->getCmd('option') !== 'com_users' || $input->getCmd('tmpl', '') !== ''
			|| !in_array($input->getCmd('view', ''), ['', 'login', 'captive', 'methods', 'method'], true)
			|| !self::isEnabled() || self::keptRequests($app) === []) {
			return;
		}

		$active = $app->getMenu()?->getActive();

		if ($active === null || $active->component !== 'com_users') {
			$input->set('tmpl', 'component');
			self::$plainPage = true;
		}
	}

	/** Must not end up in the page cache: every visitor would get it at the login page's address. */
	public static function isPlainSignInPage(): bool
	{
		return self::$plainPage;
	}

	private static function userMayUseMcp(User $user): bool
	{
		// Without Access Web Services the app would get a token and then a 403
		// on every call (#63), so refuse here where the page can say why.
		if (!$user->authorise('core.login.api') || !PermissionHelper::hasApiAccess($user)) {
			return false;
		}

		// The same gate as every MCP call (PermissionHelper::requireUse).
		return PermissionHelper::mayUse($user);
	}

	private static function renderConsent(array $req, object $client, User $user, string $requestId = ''): void
	{
		$host   = (string) (parse_url($req['redirect_uri'], PHP_URL_HOST) ?: parse_url($req['redirect_uri'], PHP_URL_SCHEME));
		$site   = (string) Factory::getApplication()->get('sitename', 'this site');
		$hidden = '';

		foreach ($req + ($requestId === '' ? [] : [self::REQUEST_KEY => $requestId]) as $k => $v) {
			$hidden .= '<input type="hidden" name="' . self::e($k) . '" value="' . self::e($v) . '">';
		}

		$hidden .= '<input type="hidden" name="' . Session::getFormToken() . '" value="1">';

		// MCP spec (CIMD security): name where a published identity comes from,
		// and warn when approvals only go to a local address, which any program
		// on the computer could be listening on.
		$extra = '';

		if (self::isCimdClientId($req['client_id'])) {
			$extra .= '<li>' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_PUBLISHED', self::e((string) parse_url($req['client_id'], PHP_URL_HOST))) . '</li>';
		}

		$registered = json_decode((string) $client->redirect_uris, true) ?: [];
		$localOnly  = $registered !== [];

		foreach ($registered as $uri) {
			if (strtolower((string) parse_url((string) $uri, PHP_URL_SCHEME)) !== 'http') {
				$localOnly = false;
			}
		}

		if ($localOnly) {
			$extra .= '<li>' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_LOCAL', self::e($host)) . '</li>';
		}

		$body = '<p class="lead">' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_LEAD', self::e((string) $client->client_name), self::e($site)) . '</p>'
			. '<ul>'
			. '<li>' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_ACT_AS', self::e($user->name), self::e($user->username)) . '</li>'
			. '<li>' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_RETURN', self::e($host)) . '</li>'
			. $extra
			. '<li>' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_DISCONNECT') . '</li>'
			. '</ul>'
			. '<p class="muted">' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_WARNING') . '</p>'
			. '<form method="post" action="' . self::e(self::endpoint('authorize')) . '">' . $hidden
			. '<button type="submit" name="decision" value="allow" class="allow">' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_ALLOW') . '</button> '
			. '<button type="submit" name="decision" value="deny" class="deny">' . self::t('COM_CSMCPFORJ_OAUTH_CONSENT_DENY') . '</button>'
			. '</form>';

		self::renderPage(self::t('COM_CSMCPFORJ_OAUTH_CONSENT_TITLE', (string) $client->client_name), $body, 200, false);
	}

	/**
	 * Is $resource this site's MCP endpoint (RFC 8707)? Scheme and host are
	 * compared without case, a default port and a trailing slash are ignored.
	 * $ours is a parameter so the check can be tested without Joomla.
	 */
	public static function resourceMatches(string $resource, ?string $ours = null): bool
	{
		$norm = static function (string $url): string {
			$p      = parse_url($url) ?: [];
			$scheme = strtolower((string) ($p['scheme'] ?? ''));
			$port   = isset($p['port']) && (int) $p['port'] !== ($scheme === 'https' ? 443 : 80) ? ':' . $p['port'] : '';

			return $scheme . '://' . strtolower((string) ($p['host'] ?? '')) . $port . rtrim((string) ($p['path'] ?? ''), '/');
		};

		return $norm($resource) === $norm($ours ?? self::resourceUrl());
	}

	/**
	 * Scopes that show a request is meant for another server: some we don't
	 * issue, and not ours (SP Page Builder 7 asks for "pages:read pages:write").
	 * An unknown scope next to "mcp" is ignored (RFC 6749 §3.3; the token says
	 * scope=mcp), and so are the standard sign-in scopes, so an app that adds
	 * one keeps working.
	 *
	 * @return string[] the scopes we don't issue, or [] when the request may go on
	 */
	public static function foreignScopes(string $scope): array
	{
		$asked = preg_split('/\s+/', trim($scope), -1, PREG_SPLIT_NO_EMPTY) ?: [];

		if (in_array(self::SCOPE, $asked, true)) {
			return [];
		}

		return array_values(array_diff($asked, self::IGNORED_SCOPES));
	}

	/** The error description for a request meant for another server; also what the Logs show. */
	private static function foreignMessage(string $resource, array $scopes): string
	{
		$what = $resource !== '' ? mb_substr($resource, 0, 300) : 'the scopes "' . mb_substr(implode(' ', $scopes), 0, 200) . '"';

		return 'This request is for ' . $what . ', which MCP for J does not serve: it only signs apps in to its own MCP endpoint, '
			. self::resourceUrl() . '. Another extension on this site may run its own MCP connector; the app should use that connector\'s own sign-in.';
	}

	/**
	 * The page for a request meant for another server whose app or return
	 * address isn't ours either, so the error can't go back to the app.
	 */
	private static function renderForeign(array $req, array $scopes): void
	{
		$resource = $req['resource'] !== '' && !self::resourceMatches($req['resource']) ? $req['resource'] : '';
		$asked    = $resource !== '' ? $resource : implode(' ', $scopes);

		self::log('warning', 'oauth.authorize', 'Sign-in page refused: ' . self::foreignMessage($resource, $scopes), [
			'client_id' => mb_substr($req['client_id'], 0, 64),
			'details'   => ['resource' => mb_substr($req['resource'], 0, 300), 'scope' => mb_substr($req['scope'], 0, 200), 'redirect_host' => (string) parse_url($req['redirect_uri'], PHP_URL_HOST)],
		]);
		self::renderPage(
			self::t('COM_CSMCPFORJ_OAUTH_PAGE_FOREIGN_TITLE'),
			self::t('COM_CSMCPFORJ_OAUTH_PAGE_FOREIGN_BODY', self::e(mb_substr($asked, 0, 300)), self::e(self::resourceUrl())),
			400
		);
	}

	private static function redirectWithError(array $req, string $error, string $description): void
	{
		self::log($error === 'access_denied' ? 'info' : 'warning', 'oauth.authorize', 'Sent the app back with ' . $error . ': ' . $description);

		self::redirectTo($req['redirect_uri'], [
			'error'             => $error,
			'error_description' => $description,
			'state'             => $req['state'],
			'iss'               => self::issuer(),
		]);
	}

	private static function redirectTo(string $uri, array $params): void
	{
		$params = array_filter($params, static fn ($v) => $v !== '' && $v !== null);
		$target = $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($params);

		header('Cache-Control: no-store');
		header('Location: ' . $target, true, 302);
	}

	// ------------------------------------------------------------------
	// Token endpoint
	// ------------------------------------------------------------------

	private static function handleToken(CMSApplication $app): void
	{
		if (self::method() === 'OPTIONS') {
			self::sendCorsPreflight();

			return;
		}

		if (self::method() !== 'POST') {
			self::tokenError('invalid_request', 'Use POST.', 405);

			return;
		}

		$post     = $app->getInput()->post;
		$grant    = (string) $post->getString('grant_type', '');
		$resource = (string) $post->getString('resource', '');
		$scopes   = self::foreignScopes((string) $post->getString('scope', ''));

		// Before the client check: an app registered with another server on
		// this site is told why, not "unknown client". Covers both grants.
		if ($resource !== '' && !self::resourceMatches($resource)) {
			self::tokenError('invalid_target', self::foreignMessage($resource, []));

			return;
		}

		if ($scopes !== []) {
			self::tokenError('invalid_scope', self::foreignMessage('', $scopes));

			return;
		}

		$client = self::authenticateClient($app);

		if ($client === null) {
			self::tokenError('invalid_client', 'Unknown client, revoked client, or bad client credentials.', 401, self::$clientFailure);

			return;
		}

		self::$logCtx = ['subject' => (string) $client->client_name, 'client_id' => (string) $client->client_id];

		if ($grant === 'authorization_code') {
			self::grantAuthorizationCode($app, $client);

			return;
		}

		if ($grant === 'refresh_token') {
			self::grantRefreshToken($app, $client);

			return;
		}

		self::tokenError('unsupported_grant_type', 'Use authorization_code or refresh_token. Got: ' . mb_substr($grant, 0, 60));
	}

	private static function authenticateClient(CMSApplication $app): ?object
	{
		$post     = $app->getInput()->post;
		$clientId = (string) $post->getString('client_id', '');
		$secret   = (string) $post->getString('client_secret', '');

		$auth = (string) $app->getInput()->server->get('HTTP_AUTHORIZATION', '', 'string');

		if ($auth === '') {
			$auth = (string) $app->getInput()->server->get('REDIRECT_HTTP_AUTHORIZATION', '', 'string');
		}

		if (stripos($auth, 'Basic ') === 0) {
			$decoded = (string) base64_decode(substr($auth, 6), true);

			if (str_contains($decoded, ':')) {
				[$basicId, $basicSecret] = explode(':', $decoded, 2);
				$clientId = urldecode($basicId);
				$secret   = urldecode($basicSecret);
			}
		}

		$cimdWhy = '';
		$client  = self::isCimdClientId($clientId)
			? self::findCimdClient($clientId, false, '', $cimdWhy)
			: (self::isInternalClientId($clientId) ? null : self::findClient($clientId));

		if ($client === null) {
			self::$clientFailure = match (true) {
				$clientId === '' && $post->getString('client_assertion', '') !== '' => 'The app sent a signed client assertion (private_key_jwt) but no client_id; this site does not support private_key_jwt yet.',
				$clientId === '' => 'No client_id was sent (neither in the form body nor in HTTP Basic auth).',
				$cimdWhy !== ''  => 'Published identity ' . mb_substr($clientId, 0, 300) . ' cannot be used: ' . $cimdWhy . '.',
				default          => 'client_id ' . mb_substr($clientId, 0, 64) . ' is not registered here, or was revoked.',
			};

			return null;
		}

		if ((string) $client->auth_method !== 'none') {
			if ($secret === '' || !hash_equals((string) $client->client_secret_hash, hash('sha256', $secret))) {
				self::$clientFailure = 'The app "' . $client->client_name . '" registered with ' . $client->auth_method
					. ' but sent ' . ($secret === '' ? 'no client secret' : 'a wrong client secret') . '.';

				return null;
			}
		}

		if ($post->getString('client_assertion', '') !== '') {
			self::log('info', 'oauth.token', 'The app "' . $client->client_name . '" sent a signed client assertion (private_key_jwt). This site does not check those yet, so it was ignored: the app is treated as ' . $client->auth_method . ', as it would be without one.', [
				'subject'   => (string) $client->client_name,
				'client_id' => (string) $client->client_id,
			]);
		}

		return $client;
	}

	private static function grantAuthorizationCode(CMSApplication $app, object $client): void
	{
		$post     = $app->getInput()->post;
		$code     = (string) $post->getString('code', '');
		$verifier = (string) $post->getString('code_verifier', '');
		$redirect = (string) $post->getString('redirect_uri', '');
		$db       = self::db();

		if ($code === '' || !preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
			self::tokenError('invalid_request', 'code and a valid code_verifier are required.');

			return;
		}

		// bind() takes its value by reference, so it must be a variable (a call's
		// result prints a notice that corrupts the JSON reply when errors are shown).
		$codeHash = hash('sha256', $code);
		$row      = $db->setQuery(
			$db->getQuery(true)
				->select('*')
				->from($db->quoteName(self::T_CODES))
				->where($db->quoteName('code_hash') . ' = :h')
				->bind(':h', $codeHash)
		)->loadObject();

		if (!$row || (string) $row->client_id !== (string) $client->client_id) {
			self::tokenError('invalid_grant', 'Unknown or mismatched authorization code.');

			return;
		}

		// The code belongs to this user: log what follows under them, so a failed
		// exchange is never counted with anonymous entries (ActivityLog's cap).
		self::$logCtx['user_id'] = (int) $row->user_id;

		if ((int) $row->used === 1) {
			// A code presented twice means it leaked: kill what it produced.
			self::revokeWhere(['client_id' => (string) $row->client_id, 'user_id' => (int) $row->user_id, 'created_since' => (string) $row->created]);
			self::tokenError('invalid_grant', 'Authorization code already used.');

			return;
		}

		// Mark used first, and only if it was still unused, so two parallel
		// requests cannot both redeem it.
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName(self::T_CODES))
				->set($db->quoteName('used') . ' = 1')
				->where($db->quoteName('id') . ' = ' . (int) $row->id)
				->where($db->quoteName('used') . ' = 0')
		)->execute();

		if ($db->getAffectedRows() !== 1) {
			self::tokenError('invalid_grant', 'Authorization code already used.');

			return;
		}

		if (strtotime((string) $row->expires . ' UTC') < time()) {
			self::tokenError('invalid_grant', 'Authorization code expired.');

			return;
		}

		if ($redirect !== '' && $redirect !== (string) $row->redirect_uri) {
			self::tokenError('invalid_grant', 'redirect_uri does not match the authorization request.');

			return;
		}

		$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

		if (!hash_equals((string) $row->code_challenge, $challenge)) {
			self::tokenError('invalid_grant', 'PKCE verification failed.');

			return;
		}

		$user = self::loadActiveUser((int) $row->user_id, $why);
		self::$logCtx['user_id'] = (int) $row->user_id;

		if ($user === null) {
			self::tokenError('invalid_grant', 'The user who authorized this app can no longer sign in: ' . $why . '.', 400, 'the user who authorized this app can no longer sign in: ' . $why);

			return;
		}

		$tokens = self::issueTokens((string) $client->client_id, $user, bin2hex(random_bytes(16)));
		self::log('success', 'oauth.token', 'Issued access and refresh tokens to "' . $client->client_name . '" for ' . $user->username . '. The app is connected.', [
			'details' => ['grant_type' => 'authorization_code', 'access_token_lifetime_s' => self::accessTtl()],
		]);
		self::sendJson($tokens, 200, true);
	}

	private static function grantRefreshToken(CMSApplication $app, object $client): void
	{
		$token = (string) $app->getInput()->post->getString('refresh_token', '');
		$db    = self::db();

		if (!str_starts_with($token, self::REFRESH_PREFIX)) {
			self::tokenError('invalid_grant', 'Invalid refresh token.');

			return;
		}

		$tokenHash = hash('sha256', $token);
		$row       = $db->setQuery(
			$db->getQuery(true)
				->select('*')
				->from($db->quoteName(self::T_TOKENS))
				->where($db->quoteName('token_hash') . ' = :h')
				->where($db->quoteName('token_type') . ' = ' . $db->quote('refresh'))
				->bind(':h', $tokenHash)
		)->loadObject();

		if (!$row || (string) $row->client_id !== (string) $client->client_id) {
			self::tokenError('invalid_grant', 'Invalid refresh token.');

			return;
		}

		// The token belongs to this user: log what follows under them (see above).
		self::$logCtx['user_id'] = (int) $row->user_id;

		// One renewal of a connection at a time, and never while the connection
		// is being ended (revokeWhere() takes the same lock): otherwise a
		// disconnect could land between a repeated renewal's two checks, and
		// two repeats would each count the other's fresh pair as proof that
		// the connection is still alive.
		$lock = self::lockFamilies([(string) $row->family], 10);

		if ($lock === null) {
			self::tokenError('invalid_request', 'The server is busy. Try the renewal again in a moment.', 503, 'the connection could not be locked for the renewal within 10 s');

			return;
		}

		try {
			// Read again under the lock: a renewal that ran meanwhile may have rotated it.
			$row = self::loadToken((int) $row->id) ?? $row;
			self::grantRefreshTokenLocked($client, $row);
		} finally {
			self::unlockFamilies($lock);
		}
	}

	private static function grantRefreshTokenLocked(object $client, object $row): void
	{
		$db = self::db();

		// Already renewed once. The app sending the same renewal again within a
		// few seconds (two at once, or a retry after a lost answer) is answered
		// again (RefreshRetry); any other reuse means the token leaked: end the
		// whole connection, as before.
		$retry = (int) $row->revoked === 1;

		if ($retry && !self::refreshRetryAllowed($row)) {
			self::refuseRefreshReuse($row);

			return;
		}

		if (strtotime((string) $row->expires . ' UTC') < time()) {
			self::tokenError('invalid_grant', 'Refresh token expired. Sign in again.', 400, 'the refresh token expired at ' . $row->expires . ' UTC (Options: refresh token lifetime); the app must sign in again');

			return;
		}

		$user = self::loadActiveUser((int) $row->user_id, $why);

		if ($user === null || !hash_equals((string) $row->pw_fingerprint, self::passwordFingerprint($user))) {
			$why = $user === null ? $why : $user->username . ' changed their password since signing in';
			self::revokeWhere(['family' => (string) $row->family]);
			self::tokenError('invalid_grant', 'The user who authorized this app can no longer sign in, or changed their password. Sign in again.', 400, 'refresh refused, ' . $why);

			return;
		}

		// The new pair is written before the old token is ended, so a renewal
		// running at the same moment finds it when it loses the race below.
		$tokens  = self::issueTokens((string) $client->client_id, $user, (string) $row->family);
		$ownHash = hash('sha256', (string) $tokens['refresh_token']);

		if (!$retry) {
			// Rotate: the old refresh token ends now. last_used records when,
			// for the retry window.
			$db->setQuery(
				$db->getQuery(true)
					->update($db->quoteName(self::T_TOKENS))
					->set($db->quoteName('revoked') . ' = 1')
					->set($db->quoteName('last_used') . ' = ' . $db->quote(self::sqlDate()))
					->where($db->quoteName('id') . ' = ' . (int) $row->id)
					->where($db->quoteName('revoked') . ' = 0')
			)->execute();

			if ($db->getAffectedRows() !== 1) {
				// Another request ended it first: a parallel renewal, or the
				// connection was ended (Dashboard, password change, reuse).
				$row   = self::loadToken((int) $row->id) ?? $row;
				$retry = true;
			} else {
				self::retireOtherBranches((string) $row->family, $ownHash);
			}
		}

		// Checked again now that this request's pair exists, and leaving that
		// pair out: answers to parallel requests count against the cap, and a
		// connection ended a moment ago (Dashboard, password change) stays
		// ended. Refused = the whole family ends, this pair included.
		if ($retry && !self::refreshRetryAllowed($row, $ownHash)) {
			self::refuseRefreshReuse($row);

			return;
		}

		if ($retry) {
			$age = self::secondsSince((string) ($row->last_used ?? ''));
			self::log('warning', 'oauth.token', 'Renewed tokens for "' . $client->client_name . '" (' . $user->username . ') again: the app sent the same renewal twice'
				. ($age !== null ? ', ' . $age . ' s apart' : '') . ' (two renewals at once, or a retry after a lost answer). Answered instead of ending the connection.', [
				'details' => ['grant_type' => 'refresh_token', 'refresh_retry' => true, 'seconds_after_renewal' => $age, 'grace_s' => RefreshRetry::GRACE_SECONDS],
			]);
		} else {
			self::log('success', 'oauth.token', 'Renewed tokens for "' . $client->client_name . '" (' . $user->username . ').', [
				'details' => ['grant_type' => 'refresh_token'],
			]);
		}

		self::sendJson($tokens, 200, true);
	}

	/**
	 * May this already-renewed refresh token be answered again (RefreshRetry)?
	 * $exceptHash leaves out the pair this request just wrote, so a connection
	 * ended a moment ago isn't kept alive by it.
	 */
	private static function refreshRetryAllowed(object $row, string $exceptHash = ''): bool
	{
		$rotatedAt = empty($row->last_used) ? false : strtotime((string) $row->last_used . ' UTC');

		if ($rotatedAt === false) {
			return false;
		}

		$db     = self::db();
		$family = (string) $row->family;
		$since  = gmdate('Y-m-d H:i:s', $rotatedAt - 5);
		$count  = static function (bool $liveOnly) use ($db, $family, $since, $row, $exceptHash): int {
			$q = $db->getQuery(true)
				->select('COUNT(*)')
				->from($db->quoteName(self::T_TOKENS))
				->where($db->quoteName('family') . ' = :f')
				->where($db->quoteName('token_type') . ' = ' . $db->quote('refresh'))
				->where($db->quoteName('created') . ' >= :since')
				->where($db->quoteName('id') . ' <> ' . (int) $row->id)
				->bind(':f', $family)
				->bind(':since', $since);

			if ($exceptHash !== '') {
				$q->where($db->quoteName('token_hash') . ' <> ' . $db->quote($exceptHash));
			}

			if ($liveOnly) {
				$q->where($db->quoteName('revoked') . ' = 0')
					->where($db->quoteName('expires') . ' > ' . $db->quote(self::sqlDate()));
			}

			return (int) $db->setQuery($q)->loadResult();
		};

		return RefreshRetry::allowed($rotatedAt, time(), $count(true), $count(false));
	}

	/**
	 * A retry leaves the family with two live refresh tokens (the first answer
	 * and the repeat), and the app keeps only one. Once it renews normally with
	 * one of them, the others are ended with no retry window (last_used
	 * NULL), so any later use of one ends the connection like any reuse, and
	 * their access tokens are ended at once (a stolen copy replayed inside
	 * the window stops at the app's next renewal, not an hour later). Only
	 * tokens older than the window are touched, so an answer just being
	 * written by a parallel renewal is left alone.
	 */
	private static function retireOtherBranches(string $family, string $ownHash): void
	{
		$db = self::db();

		// The spare branches: refresh tokens of this family still live, other
		// than the one just issued, older than the retry window.
		$spares = (array) $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['id', 'created']))
				->from($db->quoteName(self::T_TOKENS))
				->where($db->quoteName('family') . ' = :f')
				->where($db->quoteName('token_type') . ' = ' . $db->quote('refresh'))
				->where($db->quoteName('revoked') . ' = 0')
				->where($db->quoteName('token_hash') . ' <> :own')
				->where($db->quoteName('created') . ' < ' . $db->quote(self::sqlDate(-RefreshRetry::GRACE_SECONDS)))
				->bind(':f', $family)
				->bind(':own', $ownHash)
		)->loadAssocList();

		if ($spares === []) {
			return;
		}

		// No retry window for them (last_used NULL): any later use of one ends
		// the connection, like any reuse.
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName(self::T_TOKENS))
				->set($db->quoteName('revoked') . ' = 1')
				->set($db->quoteName('last_used') . ' = NULL')
				->whereIn($db->quoteName('id'), array_map(static fn (array $r): int => (int) $r['id'], $spares))
				->where($db->quoteName('revoked') . ' = 0')
		)->execute();

		$ended = (int) $db->getAffectedRows();

		// Their access tokens too (issued in the same second as their refresh
		// token): a copy of the token used by someone else stops at once,
		// not when its access token runs out.
		$created = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['created'], $spares)));
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName(self::T_TOKENS))
				->set($db->quoteName('revoked') . ' = 1')
				->where($db->quoteName('family') . ' = :f')
				->where($db->quoteName('token_type') . ' = ' . $db->quote('access'))
				->where($db->quoteName('revoked') . ' = 0')
				->whereIn($db->quoteName('created'), $created, ParameterType::STRING)
				->bind(':f', $family)
		)->execute();
		self::$validated = [];

		if ($ended > 0) {
			self::log('info', 'oauth.token', 'Ended ' . $ended . ' spare refresh token(s) of this connection left by an earlier repeated renewal; the app renewed with another one.', [
				'details' => ['grant_type' => 'refresh_token', 'retired_branches' => $ended],
			]);
		}
	}

	/** A renewed refresh token came back outside the retry window: assume theft, end the family. */
	private static function refuseRefreshReuse(object $row): void
	{
		$age = self::secondsSince((string) ($row->last_used ?? ''));
		self::revokeWhere(['family' => (string) $row->family]);
		self::tokenError('invalid_grant', 'Refresh token was already used. Sign in again.', 400, 'Refresh token was already used'
			. ($age !== null
				? ' (renewed ' . $age . ' s earlier, more than the ' . RefreshRetry::GRACE_SECONDS . ' s retry window, or answered ' . RefreshRetry::MAX_ANSWERS . ' times already, or the connection was ended)'
				: ' (the connection had been ended: disconnected, password changed, or renewed before 2.19.0)')
			. '; the connection was ended and the app must sign in again');
	}

	private static function loadToken(int $id): ?object
	{
		$db = self::db();

		return $db->setQuery(
			$db->getQuery(true)
				->select('*')
				->from($db->quoteName(self::T_TOKENS))
				->where($db->quoteName('id') . ' = ' . $id)
		)->loadObject() ?: null;
	}

	/** Whole seconds since a UTC datetime column value; null when empty. */
	private static function secondsSince(string $utc): ?int
	{
		$t = $utc === '' ? false : strtotime($utc . ' UTC');

		return $t === false ? null : max(0, time() - $t);
	}

	private static function issueTokens(string $clientId, User $user, string $family): array
	{
		$db      = self::db();
		$access  = self::ACCESS_PREFIX . bin2hex(random_bytes(32));
		$refresh = self::REFRESH_PREFIX . bin2hex(random_bytes(32));
		$now     = self::sqlDate();
		$fp      = self::passwordFingerprint($user);

		foreach ([['access', $access, self::accessTtl()], ['refresh', $refresh, self::refreshTtl()]] as [$type, $value, $ttl]) {
			// A variable, not a cast literal: insertObject() takes it by
			// reference (same bug as the authorization code, see above).
			$tokenRow = (object) [
				'token_hash'     => hash('sha256', $value),
				'token_type'     => $type,
				'family'         => $family,
				'client_id'      => $clientId,
				'user_id'        => (int) $user->id,
				'pw_fingerprint' => $fp,
				'resource'       => self::resourceUrl(),
				'scope'          => self::SCOPE,
				'expires'        => self::sqlDate($ttl),
				'created'        => $now,
				'revoked'        => 0,
			];
			$db->insertObject(self::T_TOKENS, $tokenRow);
		}

		self::purgeExpired();

		return [
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => self::accessTtl(),
			'refresh_token' => $refresh,
			'scope'         => self::SCOPE,
		];
	}

	// ------------------------------------------------------------------
	// Revocation endpoint (RFC 7009)
	// ------------------------------------------------------------------

	private static function handleRevoke(CMSApplication $app): void
	{
		if (self::method() === 'OPTIONS') {
			self::sendCorsPreflight();

			return;
		}

		$client = self::authenticateClient($app);
		$token  = (string) $app->getInput()->post->getString('token', '');

		if ($client !== null && $token !== '') {
			$db        = self::db();
			$tokenHash = hash('sha256', $token);
			$row       = $db->setQuery(
				$db->getQuery(true)
					->select([$db->quoteName('family'), $db->quoteName('client_id')])
					->from($db->quoteName(self::T_TOKENS))
					->where($db->quoteName('token_hash') . ' = :h')
					->bind(':h', $tokenHash)
			)->loadObject();

			if ($row && (string) $row->client_id === (string) $client->client_id) {
				$count = self::revokeWhere(['family' => (string) $row->family]);
				self::log('info', 'oauth.revoke', 'The app "' . $client->client_name . '" signed out; ' . $count . ' token(s) revoked.', [
					'subject'   => (string) $client->client_name,
					'client_id' => (string) $client->client_id,
				]);
			}
		}

		// RFC 7009 §2.2: respond 200 whether or not the token was known.
		self::sendJson([], 200, true);
	}

	// ------------------------------------------------------------------
	// Validation on the MCP route (API application)
	// ------------------------------------------------------------------

	/**
	 * Validate an OAuth access token. Returns ['user_id', 'client_id'] or null.
	 * Cached per request: the system plugin and the api-authentication plugin
	 * both ask.
	 */
	public static function validateAccessToken(string $token): ?array
	{
		if (array_key_exists($token, self::$validated)) {
			return self::$validated[$token];
		}

		// This runs before sign-in, for anyone who sends a Bearer token. A
		// database without the OAuth tables (or any other failure) must answer
		// "not valid", never an error page that could show the query.
		try {
			self::$validated[$token] = self::doValidate($token);
		} catch (\Throwable $e) {
			self::$rejections[hash('sha256', $token)] = 'The token could not be checked (database error).';
			self::$validated[$token] = null;
		}

		return self::$validated[$token];
	}

	/**
	 * The connected app's name and redirect addresses, for telling which AI
	 * app is calling (ToolListMode, #75): ChatGPT's redirect is on chatgpt.com
	 * whatever its user agent says. '' when unknown.
	 */
	public static function clientSignature(string $clientId): string
	{
		try {
			$db  = Factory::getContainer()->get(DatabaseInterface::class);
			$row = $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName(['client_name', 'redirect_uris']))
					->from($db->quoteName(self::T_CLIENTS))
					->where($db->quoteName('client_id') . ' = :id')
					->bind(':id', $clientId)
			)->loadAssoc();

			return is_array($row) ? $row['client_name'] . ' ' . $row['redirect_uris'] : '';
		} catch (\Throwable $e) {
			return '';
		}
	}

	/**
	 * Whether this user's connection from this app is still live: the app is
	 * not disconnected and at least one of its tokens for the user (access or
	 * refresh) is neither revoked nor expired. Upload links made over OAuth
	 * stop working once the app is disconnected or signed out. False on error.
	 */
	public static function hasLiveGrant(string $clientId, int $userId): bool
	{
		if ($clientId === '' || $userId <= 0) {
			return false;
		}

		try {
			$db  = self::db();
			$now = self::sqlDate();
			$n   = (int) $db->setQuery(
				$db->getQuery(true)
					->select('COUNT(*)')
					->from($db->quoteName(self::T_TOKENS, 't'))
					->join('INNER', $db->quoteName(self::T_CLIENTS, 'c') . ' ON ' . $db->quoteName('c.client_id') . ' = ' . $db->quoteName('t.client_id'))
					->where($db->quoteName('t.client_id') . ' = :c')
					->where($db->quoteName('t.user_id') . ' = :u')
					->where($db->quoteName('t.revoked') . ' = 0')
					->where($db->quoteName('c.revoked') . ' = 0')
					->where($db->quoteName('t.expires') . ' > :now')
					->bind(':c', $clientId)
					->bind(':u', $userId, ParameterType::INTEGER)
					->bind(':now', $now)
			)->loadResult();

			return $n > 0;
		} catch (\Throwable $e) {
			return false;
		}
	}

	/** Why validateAccessToken() rejected this token, in plain words. */
	public static function rejectionReason(string $token): string
	{
		return self::$rejections[hash('sha256', $token)] ?? 'unknown reason';
	}

	/** The user a rejected token was issued to; 0 when unknown. */
	public static function rejectionUserId(string $token): int
	{
		return self::$rejectionUsers[hash('sha256', $token)] ?? 0;
	}

	private static function doValidate(string $token): ?array
	{
		$hash   = hash('sha256', $token);
		$reject = static function (string $why) use ($hash): ?array {
			self::$rejections[$hash] = $why;

			return null;
		};

		if (!self::isEnabled()) {
			return $reject('OAuth sign-in is switched off in Options.');
		}

		if (!str_starts_with($token, self::ACCESS_PREFIX) || strlen($token) > 200) {
			return $reject('Not an MCP for J access token.');
		}

		$db  = self::db();
		$row = $db->setQuery(
			$db->getQuery(true)
				->select('t.*')
				->from($db->quoteName(self::T_TOKENS, 't'))
				->join('INNER', $db->quoteName(self::T_CLIENTS, 'c') . ' ON ' . $db->quoteName('c.client_id') . ' = ' . $db->quoteName('t.client_id'))
				->select([$db->quoteName('c.client_name'), $db->quoteName('c.revoked', 'c_revoked')])
				->where($db->quoteName('t.token_hash') . ' = :h')
				->where($db->quoteName('t.token_type') . ' = ' . $db->quote('access'))
				->bind(':h', $hash)
		)->loadObject();

		if (!$row) {
			return $reject('Unknown access token (never issued here, or deleted after expiry).');
		}

		self::$rejectionUsers[$hash] = (int) $row->user_id;

		if ((int) $row->revoked === 1) {
			return $reject('The access token was revoked (renewed, signed out, or disconnected on the Dashboard).');
		}

		if ((int) ($row->c_revoked ?? 0) === 1) {
			return $reject('The app "' . $row->client_name . '" was disconnected on the Dashboard.');
		}

		if (strtotime((string) $row->expires . ' UTC') < time()) {
			return $reject('The access token expired at ' . $row->expires . ' UTC; the app should renew it with its refresh token.');
		}

		if (!self::resourceMatches((string) $row->resource)) {
			return $reject('The token was issued for ' . $row->resource . ', not for ' . self::resourceUrl() . ' (site URL changed?).');
		}

		$user = self::loadActiveUser((int) $row->user_id, $why);

		if ($user === null) {
			return $reject('Access token refused: ' . $why . '.');
		}

		if (!hash_equals((string) $row->pw_fingerprint, self::passwordFingerprint($user))) {
			return $reject($user->username . ' changed their password since signing in; the app must sign in again.');
		}

		// Touch last_used at most every five minutes, to keep writes down.
		if (empty($row->last_used) || strtotime((string) $row->last_used . ' UTC') < time() - 300) {
			try {
				$db->setQuery(
					$db->getQuery(true)
						->update($db->quoteName(self::T_TOKENS))
						->set($db->quoteName('last_used') . ' = ' . $db->quote(self::sqlDate()))
						->where($db->quoteName('id') . ' = ' . (int) $row->id)
				)->execute();
			} catch (\Throwable $e) {
				// Only a note of when it was used: the token itself is valid.
			}
		}

		return ['user_id' => (int) $row->user_id, 'client_id' => (string) $row->client_id];
	}

	// ------------------------------------------------------------------
	// Admin: list and revoke
	// ------------------------------------------------------------------

	/** Active authorisations, one row per app + user; only one user's when $onlyUserId is set (#62). */
	public static function listAuthorisations(int $onlyUserId = 0): array
	{
		$db    = self::db();
		$query = $db->getQuery(true);

		if ($onlyUserId > 0) {
			$query->where($db->quoteName('t.user_id') . ' = ' . $onlyUserId);
		}

		return $db->setQuery(
			$query
				->select([
					$db->quoteName('t.client_id'),
					$db->quoteName('t.user_id'),
					$db->quoteName('c.client_name'),
					$db->quoteName('u.name', 'user_name'),
					$db->quoteName('u.username'),
					'MIN(' . $db->quoteName('t.created') . ') AS ' . $db->quoteName('first_seen'),
					'MAX(' . $db->quoteName('t.last_used') . ') AS ' . $db->quoteName('last_used'),
				])
				->from($db->quoteName(self::T_TOKENS, 't'))
				->join('INNER', $db->quoteName(self::T_CLIENTS, 'c') . ' ON ' . $db->quoteName('c.client_id') . ' = ' . $db->quoteName('t.client_id'))
				->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('t.user_id'))
				->where($db->quoteName('t.revoked') . ' = 0')
				->where($db->quoteName('c.revoked') . ' = 0')
				->where($db->quoteName('t.expires') . ' > ' . $db->quote(self::sqlDate()))
				->group([$db->quoteName('t.client_id'), $db->quoteName('t.user_id'), $db->quoteName('c.client_name'), $db->quoteName('u.name'), $db->quoteName('u.username')])
				->order($db->quoteName('first_seen') . ' DESC')
		)->loadObjectList() ?: [];
	}

	/** Revoke one app's access for one user (or for everyone when $userId is 0). */
	public static function revokeAuthorisation(string $clientId, int $userId, int $actorId): int
	{
		$conditions = ['client_id' => $clientId];

		if ($userId > 0) {
			$conditions['user_id'] = $userId;
		}

		$count = self::revokeWhere($conditions);

		if ($count > 0) {
			$client = self::findClient($clientId, true);
			self::actionLog('COM_CSMCPFORJ_ACTIONLOG_OAUTH_REVOKE', $actorId, $client ? (string) $client->client_name : $clientId);
		}

		return $count;
	}

	/**
	 * Revoke every app connected with one user's account (#62): a Super User's
	 * "All of this user's apps", and the account being blocked or deleted, so
	 * the apps don't come back if the account is unblocked later, and the
	 * account's password changing (#71).
	 *
	 * Sign-in codes not yet exchanged for tokens are deleted too: a code is
	 * worth tokens for 10 minutes, and the tokens it gives carry the NEW
	 * password's fingerprint, so a code handed out just before a password
	 * change would otherwise still connect an app after it.
	 */
	public static function revokeUserAuthorisations(int $userId, int $actorId, string $why): int
	{
		if ($userId <= 0) {
			return 0;
		}

		$count = self::revokeWhere(['user_id' => $userId]);
		$codes = self::deleteUnusedCodes($userId);

		if ($count > 0 || $codes > 0) {
			ActivityLog::info('oauth', 'oauth.revoke', 'Revoked ' . $count . ' app token(s) of user #' . $userId
				. ($codes > 0 ? ' and ' . $codes . ' unused sign-in code(s)' : '') . ': ' . $why . '.', [
				'user_id' => $userId,
				'details' => ['actor_id' => $actorId, 'tokens' => $count, 'codes' => $codes],
			]);
		}

		return $count;
	}

	private static function deleteUnusedCodes(int $userId): int
	{
		$db = self::db();
		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName(self::T_CODES))
				->where($db->quoteName('user_id') . ' = ' . $userId)
				->where($db->quoteName('used') . ' = 0')
		)->execute();

		return (int) $db->getAffectedRows();
	}

	private static function revokeWhere(array $conditions): int
	{
		$db = self::db();
		$q  = $db->getQuery(true)
			->update($db->quoteName(self::T_TOKENS))
			->set($db->quoteName('revoked') . ' = 1')
			->where($db->quoteName('revoked') . ' = 0');

		if (isset($conditions['family'])) {
			$q->where($db->quoteName('family') . ' = ' . $db->quote($conditions['family']));
		}

		if (isset($conditions['client_id'])) {
			$q->where($db->quoteName('client_id') . ' = ' . $db->quote($conditions['client_id']));
		}

		if (isset($conditions['user_id'])) {
			$q->where($db->quoteName('user_id') . ' = ' . (int) $conditions['user_id']);
		}

		if (isset($conditions['created_since'])) {
			$q->where($db->quoteName('created') . ' >= ' . $db->quote($conditions['created_since']));
		}

		// Take the lock of every connection this ends (see grantRefreshToken()),
		// so a repeated renewal running now finishes first and its fresh pair
		// is ended too, or starts after and finds the connection ended. Ending
		// a connection never waits long or fails over this: without the lock
		// it goes ahead.
		if (isset($conditions['family'])) {
			$families = [(string) $conditions['family']];
		} else {
			$fq = clone $q;
			$fq->clear()
				->select('DISTINCT ' . $db->quoteName('family'))
				->from($db->quoteName(self::T_TOKENS))
				->where($db->quoteName('token_type') . ' = ' . $db->quote('refresh'))
				// Only connections still alive: a renewal under way always has a
				// live refresh token in its family (the one presented, or the
				// answer it is repeating), and old ended ones must not crowd it
				// out of the 100.
				->where($db->quoteName('revoked') . ' = 0')
				->where($db->quoteName('expires') . ' > ' . $db->quote(self::sqlDate()));

			if (isset($conditions['client_id'])) {
				$fq->where($db->quoteName('client_id') . ' = ' . $db->quote($conditions['client_id']));
			}

			if (isset($conditions['user_id'])) {
				$fq->where($db->quoteName('user_id') . ' = ' . (int) $conditions['user_id']);
			}

			try {
				$families = array_map('strval', (array) $db->setQuery($fq, 0, 100)->loadColumn());
			} catch (\Throwable $e) {
				$families = [];
			}
		}

		$lock = $families !== [] ? self::lockFamilies($families, 5) : null;

		try {
			$db->setQuery($q)->execute();
			$count = (int) $db->getAffectedRows();
		} finally {
			if ($lock !== null) {
				self::unlockFamilies($lock);
			}
		}

		self::$validated = [];

		return $count;
	}

	/**
	 * Take a database lock (GET_LOCK) per connection (token family), in a
	 * fixed order so two callers can't wait on each other. Taken again by the
	 * same request it just counts up. Null when another request held one for
	 * $timeout seconds; then none is held.
	 *
	 * Some database clusters don't allow GET_LOCK at all. Then there is no
	 * lock to wait for, and the caller goes ahead without one (an empty list):
	 * the conditional update of the old token and the second check in
	 * grantRefreshTokenLocked() still decide which request wins. Refusing
	 * instead would end every connection at its first renewal.
	 *
	 * @param  string[] $families
	 * @return string[]|null The lock names held.
	 */
	private static function lockFamilies(array $families, int $timeout): ?array
	{
		$db    = self::db();
		$names = array_values(array_unique(array_map(static fn (string $f): string => 'csmcpforj_oauth_' . sha1($f), $families)));
		sort($names);
		$held  = [];

		foreach ($names as $name) {
			try {
				$got = $db->setQuery('SELECT GET_LOCK(' . $db->quote($name) . ', ' . max(0, $timeout) . ')')->loadResult();
			} catch (\Throwable $e) {
				$got = null;
			}

			if ($got === null || (int) $got !== 1) {
				self::unlockFamilies($held);

				// 0 = another request holds it; NULL or an error = no locking here.
				return $got === null ? [] : null;
			}

			$held[] = $name;
		}

		return $held;
	}

	/** @param string[] $names */
	private static function unlockFamilies(array $names): void
	{
		$db = self::db();

		foreach (array_reverse($names) as $name) {
			try {
				$db->setQuery('SELECT RELEASE_LOCK(' . $db->quote($name) . ')')->loadResult();
			} catch (\Throwable $e) {
				// Released anyway when the database connection closes.
			}
		}
	}

	private static function purgeExpired(): void
	{
		$db = self::db();

		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName(self::T_CODES))
				->where($db->quoteName('expires') . ' < ' . $db->quote(self::sqlDate(-86400)))
		)->execute();

		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName(self::T_TOKENS))
				->where($db->quoteName('expires') . ' < ' . $db->quote(self::sqlDate(-7 * 86400)))
		)->execute();

		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName(self::T_CLIENTS))
				->where($db->quoteName('client_id') . ' LIKE ' . $db->quote(self::CIMD_FAILED_PREFIX . '%'))
				->where($db->quoteName('created') . ' < ' . $db->quote(self::sqlDate(-86400)))
		)->execute();

		self::purgeUnapprovedClients();
	}

	/** Someone allowed this app to sign in: its registration is kept from now on. */
	private static function markApproved(string $clientId): void
	{
		try {
			$db = self::db();
			$db->setQuery(
				$db->getQuery(true)
					->update($db->quoteName(self::T_CLIENTS))
					->set($db->quoteName('approved') . ' = ' . $db->quote(self::sqlDate()))
					->where($db->quoteName('client_id') . ' = ' . $db->quote($clientId))
					->where($db->quoteName('approved') . ' IS NULL')
			)->execute();
		} catch (\Throwable $e) {
			// The column is missing (a half-finished update): nothing is purged then either.
		}
	}

	/**
	 * Anyone can register an app, so registrations nobody ever approved must
	 * not pile up. An app that was approved once keeps its registration, also
	 * after its tokens ran out, so it can ask to sign in again.
	 */
	private static function purgeUnapprovedClients(): void
	{
		try {
			$db   = self::db();
			$none = static fn (string $table): string => $db->quoteName('client_id') . ' NOT IN (SELECT ' . $db->quoteName('client_id') . ' FROM ' . $db->quoteName($table) . ')';

			$db->setQuery(
				$db->getQuery(true)
					->delete($db->quoteName(self::T_CLIENTS))
					->where($db->quoteName('approved') . ' IS NULL')
					->where($db->quoteName('revoked') . ' = 0')
					->where($db->quoteName('created') . ' < ' . $db->quote(self::sqlDate(-self::UNAPPROVED_CLIENT_DAYS * 86400)))
					->where($none(self::T_CODES))
					->where($none(self::T_TOKENS))
			)->execute();
		} catch (\Throwable $e) {
			// The column is missing (a half-finished update): try again next time.
		}
	}

	// ------------------------------------------------------------------
	// Schema (created by the package script on install and update)
	// ------------------------------------------------------------------

	public static function ensureSchema(DatabaseInterface $db): void
	{
		if (stripos($db->getServerType(), 'mysql') === false) {
			// Joomla also runs on PostgreSQL. These tables are MySQL/MariaDB
			// DDL; on PostgreSQL OAuth stays unavailable rather than half-made.
			return;
		}

		$charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

		$db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName(self::T_CLIENTS) . ' (
			`id` int unsigned NOT NULL AUTO_INCREMENT,
			`client_id` varchar(64) NOT NULL,
			`client_secret_hash` char(64) NOT NULL DEFAULT \'\',
			`auth_method` varchar(32) NOT NULL DEFAULT \'none\',
			`client_name` varchar(255) NOT NULL DEFAULT \'\',
			`redirect_uris` text NOT NULL,
			`created` datetime NOT NULL,
			`created_ip` varchar(45) NOT NULL DEFAULT \'\',
			`revoked` tinyint NOT NULL DEFAULT 0,
			`approved` datetime NULL DEFAULT NULL,
			PRIMARY KEY (`id`),
			UNIQUE KEY `idx_client_id` (`client_id`),
			KEY `idx_created_ip` (`created_ip`, `created`)
		) ' . $charset)->execute();
		// A table made before 2.19.1 gets the `approved` column from the package
		// script (script.php): during an update this class may still be the old one.

		$db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName(self::T_CODES) . ' (
			`id` int unsigned NOT NULL AUTO_INCREMENT,
			`code_hash` char(64) NOT NULL,
			`client_id` varchar(64) NOT NULL,
			`user_id` int NOT NULL,
			`redirect_uri` text NOT NULL,
			`code_challenge` varchar(128) NOT NULL,
			`resource` varchar(255) NOT NULL DEFAULT \'\',
			`scope` varchar(255) NOT NULL DEFAULT \'\',
			`expires` datetime NOT NULL,
			`used` tinyint NOT NULL DEFAULT 0,
			`created` datetime NOT NULL,
			PRIMARY KEY (`id`),
			UNIQUE KEY `idx_code_hash` (`code_hash`)
		) ' . $charset)->execute();

		$db->setQuery('CREATE TABLE IF NOT EXISTS ' . $db->quoteName(self::T_TOKENS) . ' (
			`id` int unsigned NOT NULL AUTO_INCREMENT,
			`token_hash` char(64) NOT NULL,
			`token_type` varchar(10) NOT NULL,
			`family` varchar(64) NOT NULL,
			`client_id` varchar(64) NOT NULL,
			`user_id` int NOT NULL,
			`pw_fingerprint` char(64) NOT NULL,
			`resource` varchar(255) NOT NULL DEFAULT \'\',
			`scope` varchar(255) NOT NULL DEFAULT \'\',
			`expires` datetime NOT NULL,
			`created` datetime NOT NULL,
			`last_used` datetime NULL DEFAULT NULL,
			`revoked` tinyint NOT NULL DEFAULT 0,
			PRIMARY KEY (`id`),
			UNIQUE KEY `idx_token_hash` (`token_hash`),
			KEY `idx_family` (`family`),
			KEY `idx_client_user` (`client_id`, `user_id`)
		) ' . $charset)->execute();
	}

	public static function dropSchema(DatabaseInterface $db): void
	{
		foreach ([self::T_TOKENS, self::T_CODES, self::T_CLIENTS] as $table) {
			$db->setQuery('DROP TABLE IF EXISTS ' . $db->quoteName($table))->execute();
		}
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	private static function findClient(string $clientId, bool $includeRevoked = false): ?object
	{
		if ($clientId === '' || strlen($clientId) > 64) {
			return null;
		}

		$db = self::db();
		$q  = $db->getQuery(true)
			->select('*')
			->from($db->quoteName(self::T_CLIENTS))
			->where($db->quoteName('client_id') . ' = :id')
			->bind(':id', $clientId);

		if (!$includeRevoked) {
			$q->where($db->quoteName('revoked') . ' = 0');
		}

		return $db->setQuery($q)->loadObject() ?: null;
	}

	/**
	 * The user, if they exist and may sign in at all; otherwise null, with $reason saying why.
	 *
	 * Mirrors Joomla's own login, which refuses only blocked users. The activation column is not
	 * checked: an unactivated account is always blocked as well, and Joomla also keeps a pending
	 * password-reset token in that column, so a user who requested a reset and then signed in
	 * normally still has a value there.
	 */
	private static function loadActiveUser(int $userId, ?string &$reason = null): ?User
	{
		$reason = '';

		if ($userId <= 0) {
			$reason = 'no user is linked to this grant';

			return null;
		}

		$user = Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($userId);

		if (!$user || (int) $user->id !== $userId) {
			$reason = 'user #' . $userId . ' no longer exists';

			return null;
		}

		if ($user->block) {
			$reason = $user->username . ' is blocked (or not activated yet)';

			return null;
		}

		if ($user->requireReset) {
			$reason = $user->username . ' must reset their password first (Require Password Reset is set on the account)';

			return null;
		}

		return $user;
	}

	/**
	 * Changes whenever the user's password changes, without storing anything
	 * derived from the password that would help an attacker.
	 */
	private static function passwordFingerprint(User $user): string
	{
		return hash_hmac('sha256', (string) $user->password, (string) Factory::getApplication()->get('secret', ''));
	}

	private static function actionLog(string $key, int $userId, string $appName): void
	{
		try {
			$user = Factory::getContainer()->get(\Joomla\CMS\User\UserFactoryInterface::class)->loadUserById($userId);

			Factory::getApplication()->bootComponent('com_actionlogs')->getMVCFactory()
				->createModel('Actionlog', 'Administrator', ['ignore_request' => true])
				->addLog([[
					'action'      => 'oauth',
					'title'       => $appName,
					'userid'      => $userId,
					'username'    => (string) $user->username,
					'accountlink' => 'index.php?option=com_users&task=user.edit&id=' . $userId,
				]], $key, 'com_csmcpforj', $userId);
		} catch (\Throwable $e) {
			// Logging must never break the flow.
		}
	}

	private static function db(): DatabaseInterface
	{
		return Factory::getContainer()->get(DatabaseInterface::class);
	}

	private static function sqlDate(int $offsetSeconds = 0): string
	{
		return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
	}

	private static function ip(): string
	{
		return substr((string) IpHelper::getIp(), 0, 45);
	}

	private static function method(): string
	{
		return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
	}

	private static function e(string $s): string
	{
		return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private static bool $languageLoaded = false;

	/**
	 * A string for the sign-in pages, from the component's site language
	 * file. English is loaded first and the site's language over it, so a
	 * language without a file shows English rather than raw keys.
	 */
	private static function t(string $key, string ...$args): string
	{
		if (!self::$languageLoaded) {
			self::$languageLoaded = true;
			$lang = Factory::getApplication()->getLanguage();

			foreach (['en-GB', $lang->getTag()] as $tag) {
				$lang->load('com_csmcpforj', JPATH_SITE . '/components/com_csmcpforj', $tag, true, false);
			}
		}

		return $args === [] ? Text::_($key) : Text::sprintf($key, ...$args);
	}

	private static function tokenError(string $error, string $description, int $status = 400, string $detail = ''): void
	{
		$grant = (string) ($_POST['grant_type'] ?? '');

		self::log('warning', 'oauth.token', 'Token request refused (' . $error . '): ' . ($detail !== '' ? $detail : $description), [
			'details' => ['grant_type' => mb_substr($grant, 0, 40), 'http_status' => $status],
		]);

		if ($status === 401) {
			header('WWW-Authenticate: Basic realm="mcp"');
		}

		self::sendJson(['error' => $error, 'error_description' => $description], $status, true);
	}

	private static function sendCorsPreflight(): void
	{
		http_response_code(204);
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
		header('Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version');
		header('Access-Control-Max-Age: 86400');
	}

	/**
	 * The CGI "Status:" line to send so Apache keeps our status, or null.
	 *
	 * On hosts where Apache hands a request it refused (403 from a
	 * .well-known/.htaccess, a [F] rewrite rule) to Joomla's index.php as the
	 * error page, Joomla still answers our discovery documents, but PHP-FPM
	 * sends no Status line for a 200, so Apache keeps its 403 and clients
	 * discard the metadata (DreamHost). REDIRECT_STATUS holds Apache's code
	 * when PHP runs as the error page; an explicit Status line wins over it.
	 */
	public static function errorDocumentStatusLine(int $status, array $server): ?string
	{
		$redirect = (string) ($server['REDIRECT_STATUS'] ?? '');

		if ($redirect === '' || $redirect === '200' || $redirect === (string) $status) {
			return null;
		}

		return 'Status: ' . $status . ($status === 200 ? ' OK' : '');
	}

	private static function sendJson(array $payload, int $status, bool $cors): void
	{
		http_response_code($status);

		$statusLine = self::errorDocumentStatusLine($status, $_SERVER);

		if ($statusLine !== null) {
			header($statusLine, true, $status);
		}

		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		header('Pragma: no-cache');

		if ($cors) {
			header('Access-Control-Allow-Origin: *');
		}

		echo json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	private static function renderPage(string $title, string $bodyHtml, int $status = 200, bool $escapeTitle = true): void
	{
		http_response_code($status);
		header('Content-Type: text/html; charset=utf-8');
		header('Cache-Control: no-store');
		header('X-Frame-Options: DENY');
		header("Content-Security-Policy: frame-ancestors 'none'");
		header('Referrer-Policy: no-referrer');

		$site = self::e((string) Factory::getApplication()->get('sitename', 'Joomla'));

		echo '<!doctype html><html lang="' . self::e(Factory::getApplication()->getLanguage()->getTag()) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . self::e($title) . ' - ' . $site . '</title><style>'
			. ':root{color-scheme:light dark}body{font:16px/1.55 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;margin:0;background:#f4f5f7;color:#1f2328}'
			. 'main{max-width:560px;margin:48px auto;padding:28px 32px;background:#fff;border-radius:10px;box-shadow:0 2px 12px rgba(0,0,0,.08)}'
			. 'h1{font-size:1.35rem;margin:0 0 4px}.site{color:#57606a;font-size:.9rem;margin:0 0 20px}.lead{font-size:1.05rem}.muted{color:#57606a;font-size:.92rem}'
			. 'button{font:inherit;padding:10px 22px;border-radius:6px;border:1px solid transparent;cursor:pointer;margin-top:8px}'
			. '.allow{background:#1f7a3a;color:#fff}.deny{background:transparent;border-color:#8c959f;color:inherit}'
			. '@media (prefers-color-scheme:dark){body{background:#0d1117;color:#e6edf3}main{background:#161b22;box-shadow:none}.site,.muted{color:#9da7b3}}'
			. '</style></head><body><main><h1>' . self::e($title) . '</h1><p class="site">' . $site . ' &middot; MCP for J</p>'
			. $bodyHtml . '</main></body></html>';
	}
}
