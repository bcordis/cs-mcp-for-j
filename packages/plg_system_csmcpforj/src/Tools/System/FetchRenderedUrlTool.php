<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\System;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Helper\FetchProof;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;

/**
 * Fetch a rendered page from the same Joomla site so an agent can verify its
 * writes worked — e.g. confirm a Schema.org JSON-LD block actually appears
 * in <head>, or that a meta description landed on the article.
 *
 * Restricted to this site (no SSRF to internal services, no external proxy).
 * Without a Live Site URL, Uri::root() comes from the request's Host header,
 * which the caller controls (and on Apache and LiteSpeed so do SERVER_NAME and
 * SERVER_PORT), so the request is never sent where that header points: see
 * siteTarget(). That request comes from this server itself, which the web
 * server may trust more than a visitor, so without a Live Site URL a page's
 * content is returned only when this Joomla answered it: see FetchProof.
 * Optionally extracts JSON-LD blocks since that's the dominant
 * verification use case.
 */
final class FetchRenderedUrlTool extends AbstractTool
{
	private const MAX_BYTES = 1_500_000; // ~1.5 MB cap so agents don't pull a full image gallery

	private const MAX_REDIRECTS = 3;

	/** Seconds. The fetch holds this PHP worker while another one serves the page. */
	private const MAX_TIMEOUT = 20;

	private const MIN_TIMEOUT = 3;

	/** Joomla 4+ has no field for it in Global Configuration; it is set in configuration.php. */
	private const LIVE_SITE_HINT = 'If the site is reached at another address or port, set it as the Live Site URL: $live_site in the site\'s configuration.php, e.g. public $live_site = \'https://www.example.com\';';

	/** Shown instead of the content when it isn't confirmed that this Joomla answered. */
	private const WITHHELD = 'Only the status is shown, because it could not be confirmed that this site\'s Joomla answered this request itself. '
		. 'Usually it is a static file (such as robots.txt) or a page from a server-level cache (such as LiteSpeed Cache or Varnish; the same page may come back '
		. 'with its content before it is cached). It can also be a firewall or cache plugin that answers before MCP for J, or an error while Joomla starts. '
		. 'Without a Live Site URL only pages Joomla itself answers come back with their content. To read this one too, set the Live Site URL: '
		. '$live_site in the site\'s configuration.php, e.g. public $live_site = \'https://www.example.com\';';

	/**
	 * Server status pages that answer requests from the server itself
	 * (Apache "Require local", cPanel). The fetch comes from this server, so
	 * they are never fetched, whatever the site root. Apache matches a
	 * <Location> on whole path segments, so these are refused as the first
	 * segment itself or followed by a separator ("server-information" works).
	 */
	private const SERVER_PAGES = ['server-status', 'server-info', 'whm-server-status', 'balancer-manager', 'ldap-status'];

	/**
	 * nginx and PHP-FPM status locations. nginx matches "location /nginx_status"
	 * by prefix, so these are refused at the start of the first segment.
	 */
	private const PREFIX_PAGES = ['nginx_status', 'nginx-status', 'basic_status', 'stub_status', 'fpm-status', 'php-fpm-status'];

	/**
	 * PHP-FPM's status and ping paths, ordinary words too. Refused as the
	 * domain root's first segment when it is the word itself or the word
	 * followed by a separator ("status", "status/x", "status-x", "status.php"),
	 * so pages such as "statusboard" or "pinging" still work.
	 */
	private const DOMAIN_ROOT_PAGES = ['status', 'ping'];

	/**
	 * Server tools that Linux packages add to every site, often limited to
	 * requests from the server itself ("Require local"), which this fetch is.
	 * Refused at the start of the domain root's first segment, because nginx
	 * matches such a location by prefix.
	 */
	private const SERVER_TOOLS = ['munin', 'phppgadmin', 'phpmyadmin', 'phpsysinfo', 'adminer', 'cacti', 'nagios', 'icinga', 'zabbix', 'ganglia', 'mrtg', 'smokeping'];

	/**
	 * Cloud metadata services outside the link-local ranges (Alibaba, Azure
	 * WireServer, AWS over IPv6). Only a Live Site URL's DNS could lead there.
	 */
	private const METADATA_IPS = ['100.100.100.200', '168.63.129.16', 'fd00:ec2::254'];

	public function getName(): string { return 'fetch_rendered_url'; }

	public function getDescription(): string
	{
		return 'Fetch a rendered page from this same Joomla site (same site only — no SSRF). '
			. 'REQUIRED ARG: path (relative path OR full URL on this site; url is also accepted as a '
			. 'convenience alias). A relative path is resolved against the site root '
			. '(e.g. "my-article-alias", "/about-us", "index.php?option=..."). A full URL must be on the '
			. 'site\'s own address, scheme and port, under the site\'s folder, or the call is refused. The site '
			. 'is the Live Site URL ($live_site in configuration.php) when one is set; otherwise the address '
			. 'this request came in on, fetched from this server itself on the standard port of the connection '
			. 'this request really used (a site behind a CDN, load balancer or a proxy on the same server needs '
			. 'the Live Site URL). Without a Live Site URL only pages Joomla itself answers come back with their '
			. 'content; a static file (such as robots.txt) or a page from a server-level cache comes back with its '
			. 'status only (content_withheld). Redirects are followed only within the site, at most 3. One page fetch at a '
			. 'time per site. Optional: '
			. 'extract_jsonld=true returns parsed JSON-LD blocks from <script type="application/ld+json"> '
			. 'tags so the agent can verify Schema.org writes landed without re-grepping the HTML. '
			. 'Response cap ~1.5 MB. NOTE for 4SEO verification: when checking that a custom meta '
			. 'title/description landed (via set_4seo_meta_override), fetch the page\'s SEF URL '
			. '(e.g. "my-category/my-article"), NOT "index.php?option=com_content&view=article&id=N" — '
			. '4SEO matches custom meta by SEF URL and won\'t serve the override on the raw '
			. 'option= form.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'properties' => [
				'path'           => ['type' => 'string', 'description' => 'Relative path (e.g. "/about-us") or full URL on this site. Pass this OR url.'],
				'url'            => ['type' => 'string', 'description' => 'Alias for path; pass a full URL on the same host as the Joomla site.'],
				'extract_jsonld' => ['type' => 'boolean', 'description' => 'If true, also return parsed JSON-LD blocks. Default false.'],
				'include_html'   => ['type' => 'boolean', 'description' => 'If false, omit the raw HTML body from the response (handy when only extract_jsonld is needed). Default true.'],
				'timeout'        => ['type' => 'integer', 'minimum' => self::MIN_TIMEOUT, 'maximum' => self::MAX_TIMEOUT, 'description' => 'Seconds, for the whole call including redirects. Default 15, max ' . self::MAX_TIMEOUT . '.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		foreach (['path', 'url'] as $key) {
			if (isset($arguments[$key]) && !\is_string($arguments[$key])) {
				return ToolResult::error($key . ' must be text.');
			}
		}

		$pathRaw = trim((string) ($arguments['path'] ?? $arguments['url'] ?? ''));
		if ($pathRaw === '') {
			return ToolResult::error('path is required (url is accepted as an alias).');
		}
		$path        = $pathRaw;
		$extractJ    = $this->flag($arguments, 'extract_jsonld', false);
		$includeHtml = $this->flag($arguments, 'include_html', true);
		$timeout     = 15;

		if ($extractJ === null || $includeHtml === null) {
			return ToolResult::error('extract_jsonld and include_html must be true or false.');
		}

		if (isset($arguments['timeout'])) {
			$t = $arguments['timeout'];

			if (!\is_int($t) && !(\is_float($t) && floor($t) === $t) && !(\is_string($t) && ctype_digit($t))) {
				return ToolResult::error('timeout must be a whole number of seconds (' . self::MIN_TIMEOUT . '-' . self::MAX_TIMEOUT . ').');
			}

			$timeout = max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, (int) $t));
		}

		// Backslashes, spaces and control characters are read differently by
		// parse_url() and curl; a real page address never needs them raw.
		if (preg_match('#[\\\\\s[:cntrl:]]#', $path) === 1 || \strlen($path) > 4000) {
			return ToolResult::error('path must be a plain URL or path: no spaces, backslashes or control characters (percent-encode them), at most 4000 characters.');
		}

		if (str_starts_with($path, '//') || (preg_match('#^https?://#i', $path) !== 1 && preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) === 1)) {
			return ToolResult::error('Refusing to fetch: pass a path on this site or a full http(s) URL on it.');
		}

		// Without a Live Site URL the address comes from this request alone (no
		// lookup), so a site setup that is refused says so at once. A Live Site
		// URL's name is looked up under the lock below.
		$siteRoot = null;
		$target   = null;

		if ($this->liveSite() === '') {
			try {
				$siteRoot = $this->siteRoot();
				$target   = $this->siteTarget($siteRoot);
			} catch (\RuntimeException $e) {
				return ToolResult::error($e->getMessage());
			}
		}

		// One page fetch at a time: each holds this PHP worker while another one
		// serves the page (or a Live Site URL's name is looked up), and a small
		// pool must not be filled with them.
		$lock = $this->lock();

		if ($lock === false) {
			return ToolResult::error('Another page fetch (fetch_rendered_url or an add-on\'s page check) is still running on this site. Try again in a moment.');
		}

		if ($lock === null) {
			return ToolResult::error('Could not create or open the lock file in Joomla\'s temp folder (Global Configuration → Server → Path to Temp Folder) or the site\'s tmp or cache folder, so the page was not fetched: one of them must be writable by the web server, because only one page fetch may run at a time.');
		}

		$deadline  = microtime(true) + $timeout;
		$redirects = [];
		$refused   = null;

		try {
			if ($target === null) {
				try {
					$siteRoot = $this->siteRoot();
					$target   = $this->siteTarget($siteRoot);
				} catch (\RuntimeException $e) {
					return ToolResult::error($e->getMessage());
				}
			}

			// Normalise to absolute URL on this site, then check it is this site.
			$absoluteUrl = preg_match('#^https?://#i', $path) === 1 ? $path : $siteRoot . ltrim($path, '/');

			if (!$this->sameSite($absoluteUrl, $target, false)) {
				$word = $this->serverPageName($absoluteUrl, $target);

				if ($word !== null && $this->sameSite($absoluteUrl, $target, false, false)) {
					return ToolResult::error('Refusing to fetch: the first part of the path, "' . $word . '", is also the name of a server status page or server tool, '
						. 'and those are never fetched (they may answer requests from this server itself). If it is a page of this site, fetch it by its '
						. 'index.php?option=… address instead.');
				}

				return ToolResult::error('Refusing to fetch: that is not a page of this site. Pass a path, or a full URL on '
					. mb_scrub($target['scheme'] . '://' . $target['host'] . ($target['port'] !== $this->defaultPort($target['scheme']) ? ':' . $target['port'] : '')
					. $target['path'], 'UTF-8') . ' (inside the site\'s folder, no user name or password).');
			}

			while (true) {
				$response = $this->fetch($absoluteUrl, $target, max(1, (int) ceil($deadline - microtime(true))));

				// Not from this Joomla: nothing but the status is used, so a
				// redirect in it is not followed or shown either.
				if ($response['withheld']) {
					break;
				}

				if (!\in_array($response['status'], [301, 302, 303, 307, 308], true) || $response['location'] === '') {
					break;
				}

				$next = $this->resolveLocation($absoluteUrl, $response['location']);

				// The same characters as in a path argument are refused: parse_url()
				// and curl read them differently. Between http and https only with a
				// Live Site URL: without one, the other scheme's port on this server
				// may be another listener.
				$plain  = preg_match('#[\\\\\s[:cntrl:]]#', $next) !== 1;
				$onSite = $plain && $this->sameSite($next, $target, $this->liveSite() !== '');

				if (!$onSite || \count($redirects) >= self::MAX_REDIRECTS || microtime(true) >= $deadline) {
					$refused = [
						'to'       => mb_scrub($onSite ? $next : $this->shownAddress($next), 'UTF-8'),
						'followed' => false,
						'why'      => !$onSite
							? (!$plain
								? 'Its address has spaces, backslashes or control characters.'
								: ($this->sameSite($next, $target, $this->liveSite() !== '', false)
									? 'Its path starts with "' . $this->serverPageName($next, $target) . '", which is also the name of a server status page or server tool, and those are never fetched (they may answer requests from this server itself).'
									: ($this->sameSite($next, $target, true, false)
										? 'It switches between http and https, which this tool follows only with a Live Site URL. ' . self::LIVE_SITE_HINT
										: 'It leaves this site, and this tool only reads pages of this site.')))
							: (\count($redirects) >= self::MAX_REDIRECTS ? 'More than ' . self::MAX_REDIRECTS . ' redirects.' : 'Out of time.'),
					];
					break;
				}

				$redirects[] = $next;
				$absoluteUrl = $next;
			}
		} catch (\RuntimeException $e) {
			return ToolResult::error('HTTP fetch failed: ' . $e->getMessage());
		} finally {
			if (\is_resource($lock)) {
				flock($lock, LOCK_UN);
				fclose($lock);
			}
		}

		if ($response['withheld']) {
			return ToolResult::json($this->withheldResult($absoluteUrl, $response['status'], $redirects));
		}

		// A page in another encoding, or the 1.5 MB cut inside a character,
		// would make the JSON answer fail; keep what is valid UTF-8.
		$body   = mb_scrub($response['body'], 'UTF-8');
		$bytes  = \strlen($response['body']);
		$status = $response['status'];

		// The URL may come from the site's own Location header, in any bytes.
		$absoluteUrl = mb_scrub($absoluteUrl, 'UTF-8');
		$redirects   = array_map(static fn (string $u): string => mb_scrub($u, 'UTF-8'), $redirects);

		$result = [
			'url'          => $absoluteUrl,
			'status'       => $status,
			'bytes'        => $bytes,
			'truncated'    => $response['truncated'],
			'content_type' => mb_scrub($response['content_type'], 'UTF-8'),
		];

		if ($redirects !== []) {
			$result['redirects_followed'] = $redirects;
		}

		if ($refused !== null) {
			$result['redirect'] = $refused;
		}

		if ($extractJ) {
			$jsonld = [];
			if (preg_match_all(
				'#<script[^>]*type=(["\'])application/ld\+json\1[^>]*>(.*?)</script>#is',
				$body,
				$matches,
				PREG_SET_ORDER
			)) {
				foreach ($matches as $m) {
					$raw     = trim($m[2]);
					$decoded = json_decode($raw, true);
					$jsonld[] = [
						'raw'     => $raw,
						'parsed'  => $decoded,
						'parse_ok' => json_last_error() === JSON_ERROR_NONE,
					];
				}
			}
			$result['jsonld_blocks'] = $jsonld;
			$result['jsonld_count']  = count($jsonld);

			// Flat dedup'd list of every @type seen across all blocks
			// (recursing into @graph entries). The common SEO question is
			// "did my X type land?" — without this the agent has to walk
			// every block to answer.
			$result['jsonld_types'] = $this->collectJsonldTypes($jsonld);
		}

		if ($includeHtml) {
			$result['body'] = $body;
		}

		return ToolResult::json($result);
	}

	/**
	 * The whole answer when the content is withheld: the address that was
	 * asked for, the redirects this Joomla itself sent, the status, and why.
	 *
	 * @param string[] $redirects
	 */
	private function withheldResult(string $url, int $status, array $redirects): array
	{
		$result = [
			'url'              => mb_scrub($url, 'UTF-8'),
			'status'           => $status,
			'content_withheld' => self::WITHHELD,
		];

		if ($redirects !== []) {
			$result['redirects_followed'] = array_map(static fn (string $u): string => mb_scrub($u, 'UTF-8'), $redirects);
		}

		return $result;
	}

	/**
	 * A true/false argument: a boolean, 1/0, or the text "true"/"false"/"1"/"0"
	 * ("false" as text must not count as true). Null for anything else.
	 */
	private function flag(array $arguments, string $key, bool $default): ?bool
	{
		if (!isset($arguments[$key])) {
			return $default;
		}

		$v = $arguments[$key];

		if (\is_bool($v)) {
			return $v;
		}

		if ($v === 1 || $v === 0) {
			return $v === 1;
		}

		if (\is_string($v)) {
			$v = strtolower(trim($v));

			if (\in_array($v, ['true', '1', 'yes'], true)) {
				return true;
			}

			if (\in_array($v, ['false', '0', 'no', ''], true)) {
				return false;
			}
		}

		return null;
	}

	/**
	 * The public site root, with a trailing slash. Under the API application
	 * Uri::root() ends in /api/, which is not where visitors are. A Live Site
	 * URL is the site's own root as written, even if its folder is "api".
	 */
	private function siteRoot(): string
	{
		if ($this->liveSite() !== '') {
			return rtrim($this->liveSite(), '/') . '/';
		}

		return rtrim((string) preg_replace('#/api/?$#', '/', Uri::root()), '/') . '/';
	}

	private function liveSite(): string
	{
		return trim((string) Factory::getApplication()->get('live_site', ''));
	}

	/**
	 * Where the page may be fetched from.
	 *
	 * With a Live Site URL ($live_site in configuration.php): that address, as
	 * the site owner wrote it, at the address its name resolves to.
	 *
	 * Without one, Uri::root() comes from the request's Host header, which the
	 * caller controls, and on Apache and LiteSpeed so are SERVER_NAME and
	 * SERVER_PORT; Joomla also takes "https" from an X-Forwarded-Proto header
	 * anyone can send. So the Host name is never looked up and its port is
	 * never used: the request goes to this server's own address (SERVER_ADDR,
	 * the address this request actually arrived on) on the standard port of
	 * the scheme this connection really used, with the Host name in the
	 * request, so the same listener picks the same site that is answering this
	 * request. Refused: a Host with another port, a scheme that differs from
	 * the connection's, a Host that is an IP address, and a loopback
	 * SERVER_ADDR (a proxy on this server: its standard port is the proxy, not
	 * the web server that answered, and any server block there that listens
	 * only on 127.0.0.1 would answer whatever the Host). A site served on a
	 * non-standard port without a Host port needs the Live Site URL.
	 *
	 * Link-local addresses (cloud metadata) never pass, also when embedded in
	 * an IPv6 address, nor do the other cloud metadata addresses. The request
	 * is pinned to the checked address, and fetch() checks the address it
	 * connected to.
	 *
	 * @return array{scheme:string,host:string,port:int,ip:string,path:string}
	 */
	private function siteTarget(string $root): array
	{
		$scheme = strtolower((string) parse_url($root, PHP_URL_SCHEME));
		$host   = rtrim(strtolower(trim((string) parse_url($root, PHP_URL_HOST), '[]')), '.'); // "site." is "site" to a web server
		$port   = (int) (parse_url($root, PHP_URL_PORT) ?: $this->defaultPort($scheme));
		$path   = '/' . trim((string) parse_url($root, PHP_URL_PATH), '/');
		$path   = rtrim($path, '/') . '/';

		if (!\in_array($scheme, ['http', 'https'], true) || $host === '') {
			throw new \RuntimeException('This site\'s address could not be worked out. ' . self::LIVE_SITE_HINT);
		}

		if ($this->liveSite() === '') {
			$ip         = trim((string) ($_SERVER['SERVER_ADDR'] ?? ''), '[]');
			// HTTPS may be set from X-Forwarded-Proto by a site's own .htaccess;
			// REQUEST_SCHEME (Apache, nginx) comes from the connection itself.
			// Where a server gives no REQUEST_SCHEME, a request that names a
			// forwarded scheme says it came through a proxy: Live Site URL.
			$https      = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off';
			$reqScheme  = strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? ''));
			$forwarded  = trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) !== '';
			$serverPort = (int) ($_SERVER['SERVER_PORT'] ?? 0);

			if ($scheme !== ($https ? 'https' : 'http') || ($reqScheme !== '' && $reqScheme !== $scheme) || ($reqScheme === '' && $forwarded)) {
				throw new \RuntimeException('Refusing to fetch: this request came through a proxy, load balancer or CDN (its http/https differs from the connection\'s), and without a Live Site URL this tool only fetches from this server directly. ' . self::LIVE_SITE_HINT);
			}

			if ($port !== $this->defaultPort($scheme) || ($serverPort !== 0 && $serverPort !== $port)) {
				throw new \RuntimeException('Refusing to fetch: without a Live Site URL this tool only fetches on the standard http/https port. ' . self::LIVE_SITE_HINT);
			}

			if (filter_var($ip, FILTER_VALIDATE_IP) === false || $this->isLinkLocal($ip) || $this->isMetadata($ip)) {
				throw new \RuntimeException('Refusing to fetch: this server\'s own address is not known or not usable. ' . self::LIVE_SITE_HINT);
			}

			if ($this->isLocal($ip)) {
				throw new \RuntimeException('Refusing to fetch: this site is reached through a proxy on this server, so without a Live Site URL this tool can\'t tell which site would answer. ' . self::LIVE_SITE_HINT);
			}

			if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
				throw new \RuntimeException('Refusing to fetch: this request was made to an IP address, not the site\'s name. ' . self::LIVE_SITE_HINT);
			}

			return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ip, 'path' => $path];
		}

		if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
			$ips = [$host];
		} else {
			$ips = gethostbynamel($host) ?: [];

			foreach ((array) @dns_get_record($host, DNS_AAAA) as $record) {
				if (isset($record['ipv6'])) {
					$ips[] = (string) $record['ipv6'];
				}
			}
		}

		if ($ips === []) {
			throw new \RuntimeException('Could not look up the Live Site URL\'s address (' . mb_scrub($host, 'UTF-8') . ').');
		}

		foreach ($ips as $ip) {
			if ($this->isLinkLocal($ip) || $this->isMetadata($ip)) {
				throw new \RuntimeException('Refusing to fetch: the Live Site URL resolves to a link-local or cloud metadata address.');
			}
		}

		return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0], 'path' => $path];
	}

	/**
	 * This machine itself: loopback (127/8, ::1) or "this host" (0/8, ::),
	 * also as the IPv4 address inside an IPv6 one. A connection to any of
	 * them reaches a listener on this server, not the address the request
	 * came in on.
	 */
	private function isLocal(string $ip): bool
	{
		$bin = @inet_pton($ip);

		if ($bin === false) {
			return false;
		}

		$v4Local = static fn (string $four): bool => \strlen($four) === 4 && (\ord($four[0]) === 127 || \ord($four[0]) === 0);

		if (\strlen($bin) === 4) {
			return $v4Local($bin);
		}

		if ($bin === inet_pton('::1') || $bin === inet_pton('::')) {
			return true;
		}

		foreach ($this->embeddedIpv4($bin) as $four) {
			if ($v4Local($four)) {
				return true;
			}
		}

		return false;
	}

	/** One of METADATA_IPS, also as the IPv4 address inside an IPv6 one. */
	private function isMetadata(string $ip): bool
	{
		$bin = @inet_pton($ip);

		if ($bin === false) {
			return false;
		}

		foreach (self::METADATA_IPS as $known) {
			$known = inet_pton($known);

			if ($bin === $known || (\strlen($known) === 4 && \in_array($known, $this->embeddedIpv4($bin), true))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A redirect target that is not this site, as shown in the answer: in full
	 * for a public name on a standard port, otherwise only its path, so a
	 * backend's own address (an IP, an internal name, a port) is not handed out.
	 */
	private function shownAddress(string $url): string
	{
		$host = rtrim(strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]')), '.');

		// Hosts made only of numbers ("127.1", "0x7f.1") are IP addresses to curl.
		if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false && str_contains($host, '.')
			&& preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+))*$/', $host) !== 1
			&& preg_match('/\.(localhost|localdomain|local|internal|lan|intranet|corp|home|home\.arpa)$/', $host) !== 1
			&& parse_url($url, PHP_URL_PORT) === null) {
			return $url;
		}

		return '(an address that is not public)' . (string) parse_url($url, PHP_URL_PATH);
	}

	/**
	 * The IPv4 addresses an IPv6 address (16 bytes) carries: mapped,
	 * compatible, NAT64, 6to4, Teredo.
	 *
	 * @return string[] 4-byte addresses
	 */
	private function embeddedIpv4(string $bin): array
	{
		if (\strlen($bin) !== 16) {
			return [];
		}

		$hex      = bin2hex($bin);
		$embedded = [];

		if (str_starts_with($hex, '00000000000000000000')) {
			$embedded[] = substr($bin, 12, 4); // ::ffff:a.b.c.d and ::a.b.c.d
		}

		if (str_starts_with($hex, '0064ff9b')) {
			$embedded[] = substr($bin, 12, 4); // 64:ff9b::/96 and 64:ff9b:1::/48
		}

		if (str_starts_with($hex, '2002')) {
			$embedded[] = substr($bin, 2, 4); // 6to4
		}

		if (str_starts_with($hex, '20010000')) {
			$embedded[] = substr($bin, 4, 4);             // Teredo server
			$embedded[] = ~substr($bin, 12, 4);           // Teredo client (inverted)
		}

		return $embedded;
	}

	private function defaultPort(string $scheme): int
	{
		return $scheme === 'https' ? 443 : 80;
	}

	/**
	 * 169.254.0.0/16 or fe80::/10, also as the IPv4 address inside an IPv6 one
	 * (mapped, compatible, NAT64, 6to4, Teredo). Compared as bytes, so leading
	 * zeros and short forms can't hide it. Not an IP address at all: refused.
	 */
	private function isLinkLocal(string $ip): bool
	{
		$bin = @inet_pton($ip);

		if ($bin === false) {
			return true;
		}

		$v4LinkLocal = static fn (string $four): bool => \strlen($four) === 4 && \ord($four[0]) === 169 && \ord($four[1]) === 254;

		if (\strlen($bin) === 4) {
			return $v4LinkLocal($bin);
		}

		if (\ord($bin[0]) === 0xfe && (\ord($bin[1]) & 0xc0) === 0x80) {
			return true;
		}

		foreach ($this->embeddedIpv4($bin) as $four) {
			if ($v4LinkLocal($four)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The URL is a page of this site: http(s), the site's host and port (or,
	 * for a redirect from the site itself with a Live Site URL, the standard
	 * port of the other scheme, so an http root may follow its own redirect to
	 * https), no user name or password, a path inside the site's folder once
	 * decoded and dot-segments removed, and (unless $serverPages is false)
	 * not a server status page or server tool.
	 */
	private function sameSite(string $url, array $target, bool $otherScheme, bool $serverPages = true): bool
	{
		$parts = parse_url($url);

		if (!\is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}

		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host   = rtrim(strtolower(trim((string) ($parts['host'] ?? ''), '[]')), '.');
		$port   = (int) ($parts['port'] ?? $this->defaultPort($scheme));

		if (!\in_array($scheme, ['http', 'https'], true) || $host !== $target['host']) {
			return false;
		}

		$samePort = $scheme === $target['scheme'] && $port === $target['port'];

		if (!$samePort && !($otherScheme && $port === $this->defaultPort($scheme))) {
			return false;
		}

		$path = $this->normalPath((string) ($parts['path'] ?? '/'));

		if ($path === null || !str_starts_with($path . '/', $target['path'])) {
			return false;
		}

		return !$serverPages || $this->serverPageName($url, $target) === null;
	}

	/**
	 * The server status page or server tool name the URL's path starts with
	 * (as the web server reads the path), or null. Names come from this
	 * class's own lists, so they are safe to show.
	 */
	private function serverPageName(string $url, array $target): ?string
	{
		$path = $this->normalPath((string) (parse_url($url, PHP_URL_PATH) ?? '/'));

		if ($path === null) {
			return null;
		}

		$rel   = str_starts_with($path . '/', $target['path']) ? substr($path, \strlen($target['path']) - 1) : $path;
		$first = strtolower(explode('/', ltrim($rel, '/'))[0]);
		$top   = strtolower(explode('/', ltrim($path, '/'))[0]);

		foreach (self::PREFIX_PAGES as $page) {
			if (str_starts_with($first, $page) || str_starts_with($top, $page)) {
				return $page;
			}
		}

		foreach (self::SERVER_PAGES as $page) {
			if ($this->isWord($first, $page) || $this->isWord($top, $page)) {
				return $page;
			}
		}

		foreach (self::DOMAIN_ROOT_PAGES as $page) {
			if ($this->isWord($top, $page)) {
				return $page;
			}
		}

		foreach (self::SERVER_TOOLS as $page) {
			if (str_starts_with($top, $page)) {
				return $page;
			}
		}

		return null;
	}

	/** The segment is the word itself, or the word followed by anything but a letter or digit. */
	private function isWord(string $segment, string $word): bool
	{
		return str_starts_with($segment, $word) && preg_match('/^[a-z0-9]/', substr($segment, \strlen($word))) !== 1;
	}

	/**
	 * The path as the web server matches it: percent-decoded once, repeated
	 * slashes merged, "." and ".." resolved. Null for a path no page has
	 * (a decoded control character, backslash or ".." above the root).
	 */
	private function normalPath(string $path): ?string
	{
		$decoded = rawurldecode($path);

		if (preg_match('#[[:cntrl:]\\\\]#', $decoded) === 1) {
			return null;
		}

		$out = [];

		foreach (explode('/', $decoded) as $segment) {
			if ($segment === '' || $segment === '.') {
				continue;
			}

			if ($segment === '..') {
				if ($out === []) {
					return null;
				}

				array_pop($out);
				continue;
			}

			$out[] = $segment;
		}

		return '/' . implode('/', $out);
	}

	private function resolveLocation(string $from, string $location): string
	{
		if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
			return $location;
		}

		$scheme = (string) parse_url($from, PHP_URL_SCHEME);

		if (str_starts_with($location, '//')) {
			return $scheme . ':' . $location;
		}

		$port   = parse_url($from, PHP_URL_PORT);
		$host   = (string) parse_url($from, PHP_URL_HOST);
		$origin = $scheme . '://' . $host . ($port ? ':' . $port : '');

		if (str_starts_with($location, '/')) {
			return $origin . $location;
		}

		$path = (string) (parse_url($from, PHP_URL_PATH) ?: '/');

		// "?x" replaces only the query; "#x" keeps the page.
		if (str_starts_with($location, '?') || str_starts_with($location, '#')) {
			$query = parse_url($from, PHP_URL_QUERY);

			return $origin . $path . (str_starts_with($location, '#') && $query ? '?' . $query : '') . $location;
		}

		$dir = (string) preg_replace('#[^/]*$#', '', $path);

		return $origin . $dir . $location;
	}

	/**
	 * An exclusive, non-blocking lock in Joomla's temp folder: false when
	 * another fetch holds it, null when no lock file can be made (the fetch
	 * is then refused: it never runs unlocked). Add-ons that fetch a page of
	 * the site use the same file, so the two never hold two workers at once.
	 * When the temp folder is missing or can't be written (a path left over
	 * from a move), the site's own tmp folder, then its cache folder, is used
	 * instead. A lock file that already exists is always the one used, even
	 * if it can't be opened (then the fetch is refused), so two fetches never
	 * lock two different files.
	 *
	 * @return resource|false|null
	 */
	private function lock()
	{
		// The site's own folders, never a shared one another account could lock.
		$dirs = [(string) Factory::getApplication()->get('tmp_path')];

		if (\defined('JPATH_ROOT')) {
			$dirs[] = JPATH_ROOT . '/tmp';
			$dirs[] = JPATH_ROOT . '/cache';
		}

		foreach (array_unique(array_filter($dirs, static fn (string $d): bool => trim($d) !== '')) as $dir) {
			$file = rtrim($dir, '/\\') . '/csmcpforj-fetch-rendered-url.lock';

			// Silenced: a path left from a move may be outside open_basedir, and
			// a warning printed here would land in front of the JSON-RPC answer.
			// (Joomla's own cache cleaning removes group folders only, never this
			// file in the cache folder itself.)
			if (!@is_file($file) && !(@is_dir($dir) && @is_writable($dir))) {
				continue;
			}

			$handle = @fopen($file, 'c');

			if ($handle === false) {
				return null;
			}

			if (!flock($handle, LOCK_EX | LOCK_NB)) {
				fclose($handle);

				return false;
			}

			return $handle;
		}

		return null;
	}

	/**
	 * One GET, pinned to the checked address, never following a redirect,
	 * reading at most MAX_BYTES.
	 *
	 * Without a Live Site URL the request carries a new FetchProof challenge.
	 * Unless this Joomla answers it, the result is "withheld": the status and
	 * nothing else, and the content isn't read.
	 *
	 * @return array{status:int,body:string,location:string,content_type:string,truncated:bool,withheld:bool}
	 */
	private function fetch(string $url, array $target, int $timeout): array
	{
		if (!\function_exists('curl_init')) {
			throw new \RuntimeException('fetch_rendered_url needs PHP\'s curl extension.');
		}

		$scheme      = strtolower((string) parse_url($url, PHP_URL_SCHEME));
		$port        = (int) (parse_url($url, PHP_URL_PORT) ?: $this->defaultPort($scheme));
		$body        = '';
		$location    = '';
		$contentType = '';
		$truncated   = false;
		$ip          = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
		$ch          = curl_init($url);
		$app         = Factory::getApplication();
		$headers     = ['User-Agent: Mozilla/5.0 (cs-mcp-for-j fetch_rendered_url)'];
		$needProof   = $this->liveSite() === '';
		$secret      = (string) $app->get('secret', '');
		$siteId      = FetchProof::siteId($app);
		$challenge   = $needProof ? (string) FetchProof::challenge($secret, $siteId) : '';
		$answers     = [];

		if ($challenge !== '') {
			$headers[] = FetchProof::REQUEST_HEADER . ': ' . $challenge;
		}

		// Without a secret there is no challenge, and nothing is proven.
		$proven = static function () use ($needProof, $challenge, $secret, $siteId, &$answers): bool {
			return !$needProof || FetchProof::verify($challenge, $answers, $secret, $siteId);
		};

		// Joomla's outbound proxy (Global Configuration → Server) is used only for
		// the site's own Live Site URL: through a proxy the address can't be pinned.
		$proxied = $this->liveSite() !== '' && (int) $app->get('proxy_enable', 0) === 1 && trim((string) $app->get('proxy_host', '')) !== '';

		if ($proxied) {
			$set = curl_setopt($ch, CURLOPT_PROXY, trim((string) $app->get('proxy_host')) . ':' . (int) $app->get('proxy_port', 8080));

			if (trim((string) $app->get('proxy_user', '')) !== '') {
				$set = curl_setopt($ch, CURLOPT_PROXYUSERPWD, $app->get('proxy_user') . ':' . $app->get('proxy_pass', '')) && $set;
			}
		} else {
			// No proxy from the environment either. RESOLVE pins the name (an IP
			// address as host needs no pin, and libcurl refuses one for it);
			// CONNECT_TO forces every connection to the checked address before
			// anything is sent, whatever host curl parses. CONNECT_TO needs libcurl
			// 7.49; an older library would silently go where the URL points.
			if (!\defined('CURLOPT_CONNECT_TO') || (int) (curl_version()['version_number'] ?? 0) < 0x073100) {
				throw new \RuntimeException('fetch_rendered_url needs libcurl 7.49 or later on this server, or a Live Site URL with Joomla\'s outbound proxy.');
			}

			$set = curl_setopt($ch, CURLOPT_PROXY, '');

			if (filter_var($target['host'], FILTER_VALIDATE_IP) === false) {
				$set = curl_setopt($ch, CURLOPT_RESOLVE, [$target['host'] . ':' . $port . ':' . $ip]) && $set;
			}

			$set = curl_setopt($ch, CURLOPT_CONNECT_TO, ['::' . $ip . ':' . $port]) && $set;
		}

		if (!$set) {
			throw new \RuntimeException('This server\'s curl would not hold the connection to the site\'s own address, so the page was not fetched.');
		}

		// An old libcurl takes any reply as an HTTP/0.9 body.
		if (\defined('CURLOPT_HTTP09_ALLOWED')) {
			curl_setopt($ch, CURLOPT_HTTP09_ALLOWED, false);
		}

		curl_setopt_array($ch, [
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
			CURLOPT_TIMEOUT        => $timeout,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location, &$contentType, &$answers): int {
				if (str_starts_with($line, 'HTTP/')) {
					// A new response (after "103 Early Hints"): only the last one counts.
					$location    = '';
					$contentType = '';
					$answers     = [];
				} elseif (stripos($line, FetchProof::RESPONSE_HEADER . ':') === 0) {
					$answers[] = trim(substr($line, \strlen(FetchProof::RESPONSE_HEADER) + 1));
				} elseif (stripos($line, 'Location:') === 0) {
					$location = trim(substr($line, 9));
				} elseif (stripos($line, 'Content-Type:') === 0) {
					$contentType = trim(substr($line, 13));
				}

				return \strlen($line);
			},
			CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$body, &$truncated, $proven): int {
				// Not from this Joomla: stop here, its content isn't read.
				if (!$proven()) {
					return 0;
				}

				$room = self::MAX_BYTES - \strlen($body);

				if (\strlen($chunk) > $room) {
					$body     .= substr($chunk, 0, max(0, $room));
					$truncated = true;

					return 0;
				}

				$body .= $chunk;

				return \strlen($chunk);
			},
		]);

		// The same CA bundle Joomla's own HTTP client uses, where it ships one.
		if (class_exists(\Composer\CaBundle\CaBundle::class)) {
			$ca = \Composer\CaBundle\CaBundle::getSystemCaRootBundlePath();
			curl_setopt($ch, is_dir($ca) ? CURLOPT_CAPATH : CURLOPT_CAINFO, $ca);
		}

		curl_exec($ch);
		$errno  = curl_errno($ch);
		$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

		// Decided by the headers, so an answer that breaks off changes nothing.
		$withheld = $status > 0 && !$proven();

		if ($errno !== 0 && !$truncated && !$withheld) {
			// curl_strerror() names the kind of failure without the address or port.
			// Without a Live Site URL the fetch goes straight to this server, which
			// fails behind Cloudflare (Origin CA certificate, Flexible SSL) or a proxy
			// in front of a container; the Live Site URL is the way out.
			throw new \RuntimeException('Could not fetch the page: ' . curl_strerror($errno) . '.'
				. ($this->liveSite() === '' ? ' The page was fetched from this server directly, not through a CDN or proxy in front of it. ' . self::LIVE_SITE_HINT : ''));
		}

		// Belt and braces: the connection must have gone to the checked address.
		$used = trim((string) curl_getinfo($ch, CURLINFO_PRIMARY_IP), '[]');

		if (!$proxied && $used !== '' && @inet_pton($used) !== @inet_pton($target['ip'])) {
			throw new \RuntimeException('Refusing the page: the connection did not go to the address that was checked.');
		}

		if ($withheld) {
			return ['status' => $status, 'body' => '', 'location' => '', 'content_type' => '', 'truncated' => false, 'withheld' => true];
		}

		return ['status' => $status, 'body' => $body, 'location' => $location, 'content_type' => $contentType, 'truncated' => $truncated, 'withheld' => false];
	}

	/**
	 * Walks every parsed JSON-LD block (recursing into @graph entries) and
	 * returns a flat, sorted, dedup'd list of @type values.
	 *
	 * @param array<int, array{parsed?: mixed}> $blocks
	 * @return array<int, string>
	 */
	private function collectJsonldTypes(array $blocks): array
	{
		$types = [];
		foreach ($blocks as $block) {
			$this->extractTypes($block['parsed'] ?? null, $types);
		}
		$types = array_values(array_unique($types));
		sort($types);
		return $types;
	}

	private function extractTypes(mixed $node, array &$types): void
	{
		if (!is_array($node)) {
			return;
		}
		if (isset($node['@type'])) {
			$t = $node['@type'];
			if (is_array($t)) {
				foreach ($t as $one) {
					if (is_string($one) && $one !== '') {
						$types[] = $one;
					}
				}
			} elseif (is_string($t) && $t !== '') {
				$types[] = $t;
			}
		}
		// Recurse into @graph and any nested arrays/objects.
		foreach ($node as $key => $value) {
			if (is_array($value)) {
				if ($key === '@graph' || array_is_list($value)) {
					foreach ($value as $child) {
						$this->extractTypes($child, $types);
					}
				} else {
					$this->extractTypes($value, $types);
				}
			}
		}
	}
}
