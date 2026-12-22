<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;

/**
 * Pro Activation Helper.
 *
 * Glue code that talks to cs-release-manager's two-step activation API
 * (register + linkemail) on cybersalt.com and stores the resulting dlid
 * (download id) in the component params so install_extension and Joomla's
 * Find Updates can pass it on every Pro download.
 *
 * Flow per the cs-release-manager design:
 *
 *   1. registerInstallation()
 *      POST /api/index.php/v1/csreleasemanager/register
 *      body: { installation_id, package_element, domain }
 *      Creates the #__csrm_installations row in 'unlinked' status.
 *
 *   2. linkEmail(email)
 *      POST /index.php?option=com_csreleasemanager&task=api.linkemail
 *      body: { installation_id, email_hash, email }
 *      cs-release-manager hashes the email, looks up the matching Joomla
 *      user on cybersalt.com, checks user_groups membership against the
 *      Package's allowed groups, and either links (status='active') or
 *      refuses (403 with a friendly denial reason).
 *
 *   3. From then on, getDlid() returns "installation_id:email_hash" which
 *      callers append to download URLs as &dlid=... to satisfy
 *      cs-release-manager's AccessCheckHelper::verifyUpdateAccess gate.
 */
final class ProActivationHelper
{
	private const RELEASE_MANAGER_BASE = 'https://www.cybersalt.com';

	// Both endpoints use cs-release-manager's site-router style — the
	// /api/index.php/v1/csreleasemanager/register variant exists in the
	// codebase but is NOT registered in the webservices plugin's route table,
	// so hitting it returns 406 (Not Acceptable) from Joomla's API router
	// before reaching the controller. The index.php?task=api.X form goes
	// through the same ApiController and works without any plugin route
	// declaration.
	private const REGISTER_URL     = self::RELEASE_MANAGER_BASE . '/index.php?option=com_csreleasemanager&task=api.register&format=json';
	private const LINKEMAIL_URL    = self::RELEASE_MANAGER_BASE . '/index.php?option=com_csreleasemanager&task=api.linkemail&format=json';
	// Used by verifyAccess() — the new JSON endpoint introduced in cs-release-manager
	// v1.9.0 that returns the 4-state {active|lapsed|not_a_member|blacklisted}
	// instead of the XML checkupdate response. This replaces the old
	// verifyAccessAfterLink() path that had to parse XML and false-failed when
	// a granted Package had download_url empty.
	private const VERIFYACCESS_URL = self::RELEASE_MANAGER_BASE . '/index.php?option=com_csreleasemanager&task=api.verifyaccess&format=json';
	private const HTTP_TIMEOUT     = 15;

	// cs-release-manager pins each installation_id to ONE Package (verified at
	// AccessCheckHelper::verifyUpdateAccess time via installation->package_id),
	// so the activation has to register against a real Pro Package — not the
	// Free `pkg_csmcpforj` core — for the user_groups gate to actually fire.
	// We anchor against the 4SEO add-on Package because it's the first Pro
	// Package in the catalog; any Pro Package would work since they all share
	// the same Cybersalt membership user_groups.
	//
	// FUTURE: when we sell membership tiers with different user_groups, this
	// needs to become per-add-on activation (or cs-release-manager needs a
	// "verify any Pro" endpoint independent of a specific Package).
	// Activation anchors against a dedicated "MCP for J Pro Membership" Package
	// on cs-release-manager (extension_element=csmcpforjpro). It's a virtual
	// SKU — there's no real Joomla extension with this element, but the
	// Package row exists so register / linkemail / verifyaccess have a Package
	// to gate against, AND so the "new install" notification email Tim gets
	// reads "MCP for J Pro Membership" instead of "MCP add-on for 4SEO".
	// Previous anchors (csmcpforj4seo and pkg_csmcpforj) muddled the user
	// experience: 4SEO is just one of several add-ons, and pkg_csmcpforj is the
	// free core component (can't be Pro-gated without breaking free installs).
	private const ACTIVATION_ANCHOR_ELEMENT = 'csmcpforjpro';

	/**
	 * Per-request memo of the installation_id. Without this, ensureInstallationId()
	 * could return TWO DIFFERENT ids inside one activatePro request: the register
	 * call generates+saves id "B", linkEmail re-enters ensureInstallationId, but
	 * ComponentHelper has cached an EARLIER copy of the params blob (taken at
	 * request bootstrap, before our saveParam wrote "B"), reads pro_installation_id
	 * as '', generates a fresh "C", saves it, and POSTs that to linkemail. The
	 * cs-release-manager row for "B" exists but no row for "C" — linkemail returns
	 * 404 "Installation not found". Surfaced as Tim's "I just deactivated and
	 * re-activated and got Installation not found" bug.
	 */
	private static ?string $memoInstallationId = null;

	/**
	 * Read the cs-mcp-for-j pro_* params DIRECTLY from #__extensions, bypassing
	 * ComponentHelper's static cache. Found in production on cybersalt.com
	 * 2026-06-13: ComponentHelper's cached params blob got out of sync with
	 * the DB even after saveParam's reflection-based cache bust — the dashboard
	 * always saw stale empty values for pro_status / pro_email even though
	 * the saves had committed. Bypassing the cache resolves it.
	 *
	 * @return array{installation_id:string,email:string,email_hash:string,status:string,
	 *               renewal_url:string,signup_url:string,message:string,package_title:string,
	 *               last_verified:string,recheck_seconds:string}
	 */
	public static function readPro(): array
	{
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$q  = $db->getQuery(true)
			->select($db->quoteName('params'))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote('component'))
			->where($db->quoteName('element') . ' = ' . $db->quote('com_csmcpforj'));
		$raw = (string) ($db->setQuery($q)->loadResult() ?? '');
		$data = json_decode($raw, true) ?: [];

		return [
			'installation_id' => (string) ($data['pro_installation_id'] ?? ''),
			'email'           => (string) ($data['pro_email'] ?? ''),
			'email_hash'      => (string) ($data['pro_email_hash'] ?? ''),
			'status'          => (string) ($data['pro_status'] ?? ''),
			// Links on the Dashboard and Support screens: http(s) only, so a
			// stored javascript: address can never end up behind a button.
			'renewal_url'     => self::webUrl((string) ($data['pro_renewal_url'] ?? '')),
			'signup_url'      => self::webUrl((string) ($data['pro_signup_url'] ?? '')),
			'message'         => (string) ($data['pro_message'] ?? ''),
			'package_title'   => (string) ($data['pro_package_title'] ?? ''),
			'last_verified'   => (string) ($data['pro_last_verified'] ?? ''),
			'recheck_seconds' => (string) ($data['pro_recheck_seconds'] ?? '86400'),
			// Per-add-on entitlement: the extension_elements this linked account
			// can install, from cs-release-manager's verifyaccess (v1.11.5+).
			// JSON-encoded in the param; decoded to an array here. Empty until a
			// verifyaccess round-trip populates it.
			'entitled_elements' => (array) (json_decode((string) ($data['pro_entitled_elements'] ?? '[]'), true) ?: []),
			// 'expired' / 'never_entitled' / '' (see verifyAccess()), and whether
			// the account owns a paid add-on. Empty until the next verify after
			// updating to 2.10.0.
			'access_reason'   => (string) ($data['pro_access_reason'] ?? ''),
			// Who linked the account and when (#62): only that user sees the
			// purchase email. 0 for links made before 2.15 (unknown).
			'linked_by'       => (int) ($data['pro_linked_by'] ?? 0),
			'linked_at'       => (string) ($data['pro_linked_at'] ?? ''),
			'has_paid'        => (string) ($data['pro_has_paid'] ?? '') === '1',
		];
	}

	/** The address when it is an http(s) URL, else ''. */
	private static function webUrl(string $url): string
	{
		$url = trim($url);

		return preg_match('#^https?://[^\s"\'<>]+$#i', $url) ? $url : '';
	}

	/**
	 * The extension_elements this linked account is entitled to install, per
	 * cs-release-manager's per-add-on entitlement. Free add-ons are always
	 * included; owned Pro add-ons (à-la-carte OR All-Access) are added by the
	 * server based on the account's group memberships.
	 *
	 * @return string[]
	 */
	public static function getEntitledElements(): array
	{
		return self::readPro()['entitled_elements'];
	}

	/**
	 * Re-verify entitlement when the catalog offers a Pro add-on this site has
	 * never heard of, and return the (possibly refreshed) entitled list.
	 *
	 * WHY. `entitled_elements` is computed server-side at link/verify time and
	 * cached here. It is a snapshot. **Publishing a new Pro add-on therefore
	 * makes it show as "Get it →" on every already-linked site**, including
	 * All-Access accounts that are unambiguously entitled to it — because their
	 * cached list was written before the add-on existed. Confirmed in the field
	 * 2026-09-14: a site linked at 18:49 could not see an add-on published at
	 * 20:35 until its list was refreshed by hand, while `api.verifyaccess`
	 * returned the correct, larger list the whole time.
	 *
	 * The existing self-heal only covers an EMPTY list (verified under a
	 * pre-entitlement build). An outdated-but-non-empty list looked fine and was
	 * left alone, which is exactly the case that bites every time we ship.
	 *
	 * WHY IT IS SAFE TO CALL ON EVERY CATALOG LOAD. A site that is genuinely not
	 * entitled to an add-on would otherwise re-verify forever, hammering
	 * cs-release-manager on every page view for an answer that will not change.
	 * So the unknown set is fingerprinted and the fingerprint stored: we
	 * re-verify once per distinct set of unrecognised elements and then stop.
	 * A newly published add-on changes the fingerprint exactly once and costs
	 * exactly one round trip; an à-la-carte buyer who simply does not own
	 * something pays that cost once and never again.
	 *
	 * @param  string[] $proElements Pro-tier add-on elements offered by the catalog.
	 * @return string[] The entitled elements, refreshed if this call triggered one.
	 */
	public static function refreshIfCatalogOffersUnknown(array $proElements): array
	{
		$entitled = self::getEntitledElements();

		if (!self::isLinked()) {
			return $entitled;
		}

		$unknown = array_values(array_diff(
			array_filter(array_unique($proElements)),
			$entitled
		));

		if ($unknown === []) {
			return $entitled;
		}

		sort($unknown);
		$fingerprint = md5(implode(',', $unknown));

		if ($fingerprint === self::readRawParam('pro_entitlement_probe')) {
			// Already asked about exactly this set and the answer did not
			// include them. Do not ask again until the catalog changes.
			return $entitled;
		}

		self::saveParam('pro_entitlement_probe', $fingerprint);
		self::forceRefresh();

		return self::getEntitledElements();
	}

	/**
	 * Read one raw value out of the component params, direct from the database.
	 *
	 * Same reasoning as readPro(): ComponentHelper's static cache can hand back
	 * values that predate a save committed earlier in the same request.
	 */
	private static function readRawParam(string $key): string
	{
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$q  = $db->getQuery(true)
			->select($db->quoteName('params'))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote('component'))
			->where($db->quoteName('element') . ' = ' . $db->quote('com_csmcpforj'));

		$data = json_decode((string) ($db->setQuery($q)->loadResult() ?? ''), true) ?: [];

		return (string) ($data[$key] ?? '');
	}

	/**
	 * True when the linked account is entitled to install the given add-on
	 * element (e.g. "csmcpforj4seo"). Drives the catalog's per-add-on
	 * Install-vs-"Get it" state instead of one umbrella Pro verdict.
	 */
	public static function isEntitledTo(string $element): bool
	{
		return $element !== '' && in_array($element, self::getEntitledElements(), true);
	}

	/**
	 * Returns the Pro Package element the activation flow anchors against.
	 * Exposed so the dashboard controller doesn't duplicate the constant.
	 */
	public static function getActivationAnchorElement(): string
	{
		return self::ACTIVATION_ANCHOR_ELEMENT;
	}

	/**
	 * Generates an installation_id in cs-release-manager's expected format:
	 * "YmdHis_domain_xxxxxx" (timestamp + lowercase host + 6 hex chars).
	 *
	 * Stable per site — once generated and saved, never regenerated. cs-release-manager's
	 * installation_id is the UNIQUE key in #__csrm_installations; calling
	 * register a second time with a new id would create a duplicate "unlinked"
	 * row that's hard to reconcile.
	 *
	 * The static $memoInstallationId guarantees that within a single PHP request
	 * we hand back ONE id, regardless of ComponentHelper's param-cache state.
	 * See the property docblock for why this matters.
	 *
	 * @throws \RuntimeException when an id must be generated but no site host is
	 *                           available (CLI). Callers return their own error
	 *                           shape rather than letting this reach the UI. An
	 *                           already-registered site never throws, so CLI
	 *                           entitlement refreshes keep working.
	 */
	public static function ensureInstallationId(): string
	{
		if (self::$memoInstallationId !== null && self::$memoInstallationId !== '') {
			return self::$memoInstallationId;
		}

		// Direct-DB read so we don't get ComponentHelper's stale cache.
		$installationId = self::readPro()['installation_id'];

		if ($installationId !== '') {
			self::$memoInstallationId = $installationId;
			return $installationId;
		}

		/*
		 * No host means no usable identity for this site.
		 *
		 * Uri::root() has no host under CLI, and the old fallback wrote the
		 * literal string "localhost" into the id. That is not a harmless
		 * placeholder: the id is saved permanently on first generation and is
		 * the UNIQUE key in cs-release-manager's #__csrm_installations, so one
		 * CLI call would register the site forever as "localhost" — colliding
		 * with every other site that ever did the same, and leaving the real
		 * domain unrecorded. Registration is only supported from the dashboard,
		 * so refuse here instead of inventing an identity.
		 *
		 * Note this only fires when an id must be GENERATED. A site that has
		 * already registered returns its saved id above and keeps working from
		 * CLI, which is what scheduled entitlement refreshes rely on.
		 *
		 * A genuine local dev site is unaffected: served over HTTP its host
		 * really is "localhost", which is a true answer rather than a guess.
		 */
		$host = strtolower((string) (parse_url((string) Uri::root(), PHP_URL_HOST) ?: ''));

		if ($host === '') {
			throw new \RuntimeException(
				'Cannot register this installation: no site host is available. This usually means '
				. 'the call came from the CLI, where Joomla cannot know the site URL. Register from '
				. 'Components -> MCP for J -> Dashboard in the browser instead.'
			);
		}

		$timestamp = date('YmdHis');
		$domain    = $host;
		$random    = bin2hex(random_bytes(3));

		$installationId = $timestamp . '_' . $domain . '_' . $random;

		// Memo only. The id is persisted by registerInstallation() once
		// cs-release-manager has accepted it. Saving it here, before the store
		// had a row for it, is how a site ends up holding an id the store has
		// never heard of: a registration that failed left the id behind, every
		// later step reused it, and every paid download was refused with
		// installation_not_found. cybersalt.com sat in that state from
		// 2026-09-14 to 2026-10-10.
		self::$memoInstallationId = $installationId;
		return $installationId;
	}

	/**
	 * Returns true when both halves of a usable dlid are present (installation
	 * has been registered AND linked to an email that passed cs-release-manager's
	 * user_groups gate).
	 */
	public static function isActivated(): bool
	{
		$pro = self::readPro();
		return $pro['installation_id'] !== ''
			&& $pro['email_hash'] !== ''
			&& $pro['status'] === 'active';
	}

	/**
	 * True when this site has been linked to a Cybersalt account (installation
	 * registered + an email linked), REGARDLESS of the anchor membership status.
	 * An à-la-carte buyer is linked but has status 'lapsed' against the
	 * All-Access anchor — so use this, not isActivated(), when deciding whether
	 * to trust/refresh the per-add-on entitlement list.
	 */
	public static function isLinked(): bool
	{
		$pro = self::readPro();
		return $pro['installation_id'] !== '' && $pro['email_hash'] !== '';
	}

	/**
	 * Returns the dlid string for appending to download URLs as &dlid=...
	 * Format: "installation_id:email_hash" — matches the api.download endpoint's
	 * parse_user_dlid() helper.
	 */
	public static function getDlid(): string
	{
		$pro = self::readPro();
		if ($pro['installation_id'] === '' || $pro['email_hash'] === '') {
			return '';
		}
		return $pro['installation_id'] . ':' . $pro['email_hash'];
	}

	/**
	 * Push the current dlid into `extra_query` on every cs-mcp-for-j add-on
	 * update site, so Joomla's own Extensions → Update can download Pro add-ons.
	 *
	 * WHY THIS IS NEEDED. Our update XML's `<downloadurl>` carries no
	 * credentials — it cannot, because the XML is generated per-element, not
	 * per-site. Joomla's mechanism for exactly this is `extra_query`: whatever
	 * is stored on the update-site row gets appended both to the update-XML
	 * request and to the download URL. It is how every commercial Joomla
	 * extension ships a download ID (4SEO carries its Weeblr key the same way,
	 * on this very fleet).
	 *
	 * Leaving it empty means `api.download` is called with no dlid, returns
	 * **HTTP 400**, and Joomla reports its own
	 * `COM_INSTALLER_PACKAGE_DOWNLOAD_FAILED` — *"Failed to download package.
	 * Download it and install manually from &lt;url&gt;"* — quoting a URL that
	 * also 400s, because it is the same credential-less URL. That message is a
	 * core string an extension cannot rewrite, so the only real fix is to stop
	 * the download failing in the first place.
	 *
	 * **This affected entitled sites too**, not just unentitled ones: before
	 * this, updating any Pro add-on through Extensions → Update failed for
	 * everybody. Found 2026-09-14.
	 *
	 * Matching on the location pattern rather than a stored id list is
	 * deliberate — it is the same selector `checkUpdatesNow()` uses, and it
	 * picks up add-ons installed by any route, including a manual
	 * Install-from-URL that never went through our catalog.
	 *
	 * ONLY MCP FOR J'S OWN FEEDS (#49). Other Cybersalt products (Release
	 * Manager, Hosting Bridge, the A-Z Menu, Auto Gallery, Video Schema…) link
	 * their own account and write their own dlid onto their own update site.
	 * Before 2.13.0 this overwrote theirs, so with two different accounts their
	 * update checks went out under MCP for J's identity and were refused. Now
	 * a feed is ours only when its `element=` is MCP for J or one of its
	 * add-ons (see isOwnElement()); any other feed is left alone, except that
	 * a dlid WE put there earlier (recognised by our installation id) is
	 * removed.
	 *
	 * @param  string $forgetInstallationId An installation id this site just
	 *                                      dropped (deactivate), so its stamps
	 *                                      on other products' feeds go too.
	 *
	 * @return int Number of update-site rows written.
	 */
	public static function syncUpdateSiteDlid(string $forgetInstallationId = ''): int
	{
		$dlid = self::getDlid();

		// Not linked → clear rather than leave a stale credential behind.
		$extraQuery = $dlid === '' ? '' : 'dlid=' . $dlid;

		// Installation ids whose dlid we may remove from other products' feeds.
		$ownIds = array_values(array_filter(array_unique([
			self::readPro()['installation_id'],
			$forgetInstallationId,
		])));

		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$written = 0;

		try {
			$rows = $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName(['update_site_id', 'location', 'extra_query']))
					->from($db->quoteName('#__update_sites'))
					->where($db->quoteName('location') . ' LIKE ' . $db->quote('%cybersalt.com%task=api.updatexml%'))
			)->loadAssocList() ?: [];

			foreach ($rows as $row) {
				// The LIKE above is only a cheap pre-filter: a URL that merely
				// CONTAINS "cybersalt.com" and "task=api.updatexml" would pass it.
				// The dlid is a credential, so only an https update site on our
				// own host gets it, and any other row that somehow holds it loses
				// it. (Security review 2026-10-10, LOW.)
				if (!self::isCybersaltUpdateFeed((string) $row['location'])) {
					if ($dlid !== '' && (str_contains((string) $row['location'], $dlid) || str_contains((string) $row['extra_query'], $dlid))) {
						$db->setQuery(
							$db->getQuery(true)
								->update($db->quoteName('#__update_sites'))
								->set($db->quoteName('extra_query') . ' = ' . $db->quote(''))
								->set($db->quoteName('location') . ' = ' . $db->quote(
									rtrim((string) preg_replace('/([?&])dlid=[^&]*/', '$1', (string) $row['location']), '?&')
								))
								->where($db->quoteName('update_site_id') . ' = ' . (int) $row['update_site_id'])
						)->execute();
						$written++;
					}

					continue;
				}

				if (!self::isOwnElement(self::feedElement((string) $row['location']))) {
					// Another product's feed: its dlid is its own business.
					// Only take back a dlid this site's MCP for J stamped there
					// before 2.13.0; never write ours.
					$location   = (string) $row['location'];
					$foreignEq  = (string) $row['extra_query'];

					if (self::isOwnDlid(self::dlidIn($location), $ownIds)) {
						$location = rtrim((string) preg_replace('/([?&])dlid=[^&]*/', '', $location), '?&');
					}

					if (str_starts_with($foreignEq, 'dlid=') && self::isOwnDlid(substr($foreignEq, 5), $ownIds)) {
						$foreignEq = '';
					}

					if ($location !== (string) $row['location'] || $foreignEq !== (string) $row['extra_query']) {
						$db->setQuery(
							$db->getQuery(true)
								->update($db->quoteName('#__update_sites'))
								->set($db->quoteName('extra_query') . ' = ' . $db->quote($foreignEq))
								->set($db->quoteName('location') . ' = ' . $db->quote($location))
								->where($db->quoteName('update_site_id') . ' = ' . (int) $row['update_site_id'])
						)->execute();
						$written++;
					}

					continue;
				}

				// The `location` also carries the dlid — and this is NOT belt
				// and braces, it is the only channel that reaches the update
				// XML. Joomla appends `extra_query` to the DOWNLOAD url only;
				// the XML itself is fetched from the bare `location`
				// (Updater::findUpdates() copies extra_query onto the parsed
				// update record for the installer to use afterwards). So
				// without this, cs-release-manager cannot tell who is polling
				// and cannot say why a download would be refused.
				$location = (string) $row['location'];
				$location = (string) preg_replace('/([?&])dlid=[^&]*/', '', $location);
				$location = rtrim($location, '?&');

				if ($dlid !== '') {
					$location .= (str_contains($location, '?') ? '&' : '?') . 'dlid=' . $dlid;
				}

				if ($location === (string) $row['location'] && (string) $row['extra_query'] === $extraQuery) {
					continue;
				}

				$db->setQuery(
					$db->getQuery(true)
						->update($db->quoteName('#__update_sites'))
						->set($db->quoteName('extra_query') . ' = ' . $db->quote($extraQuery))
						->set($db->quoteName('location') . ' = ' . $db->quote($location))
						->where($db->quoteName('update_site_id') . ' = ' . (int) $row['update_site_id'])
				)->execute();

				$written++;
			}
		} catch (\Throwable $e) {
			// Never let a bookkeeping write break activation or a catalog load.
			return $written;
		}

		return $written;
	}

	/**
	 * Step 1 of activation: register the installation with cs-release-manager
	 * against a specific Package element. Idempotent — cs-release-manager
	 * returns 'already_registered' if the installation_id has been seen.
	 *
	 * @param string $packageElement e.g. "pkg_csmcpforj4seo" — must match a
	 *                                Package row's extension_element on cybersalt.com.
	 * @return array{ok: bool, status: string, error: string|null, http_code: int}
	 */
	public static function registerInstallation(string $packageElement): array
	{
		try {
			$installationId = self::ensureInstallationId();
		} catch (\RuntimeException $e) {
			// No host — CLI. Refuse cleanly rather than registering "localhost".
			return ['ok' => false, 'status' => 'refused', 'error' => $e->getMessage(), 'http_code' => 0];
		}

		$domain = (string) (parse_url((string) Uri::root(), PHP_URL_HOST) ?: '');

		$body = json_encode([
			'installation_id' => $installationId,
			'package_element' => $packageElement,
			'domain'          => $domain,
		], JSON_UNESCAPED_SLASHES);

		try {
			$response = HttpFactory::getHttp()->post(
				self::REGISTER_URL,
				$body,
				['Content-Type' => 'application/json', 'Accept' => 'application/json'],
				self::HTTP_TIMEOUT
			);
		} catch (\Throwable $e) {
			return ['ok' => false, 'status' => '', 'error' => 'Network error: ' . $e->getMessage(), 'http_code' => 0];
		}

		$code    = (int) $response->code;
		$payload = json_decode((string) $response->body, true);
		if (!is_array($payload)) {
			$payload = [];
		}

		if ($code === 201 || $code === 200) {
			// The store now has a row for this id, so it is safe to keep.
			if (self::readPro()['installation_id'] !== $installationId) {
				self::saveParam('pro_installation_id', $installationId);
			}

			return [
				'ok'        => true,
				'status'    => (string) ($payload['status'] ?? ''),
				'error'     => null,
				'http_code' => $code,
			];
		}

		return [
			'ok'        => false,
			'status'    => (string) ($payload['status'] ?? ''),
			'error'     => (string) ($payload['error'] ?? 'HTTP ' . $code),
			'http_code' => $code,
		];
	}

	/**
	 * Step 2 of activation: bind the installation to a customer email via
	 * cs-release-manager's api.linkemail endpoint. This is where the
	 * user_groups gating actually happens — cs-release-manager looks up the
	 * Joomla user with this email on cybersalt.com and checks group membership.
	 *
	 * On success, persists pro_email + pro_email_hash + pro_status='active' in
	 * the component params. From this point getDlid() returns a usable string.
	 *
	 * @return array{ok: bool, error: string|null, denial_reason: string|null,
	 *               renewal_url: string|null, http_code: int}
	 */
	public static function linkEmail(string $email): array
	{
		$email = strtolower(trim($email));

		try {
			$installationId = self::ensureInstallationId();
		} catch (\RuntimeException $e) {
			return [
				'ok'            => false,
				'error'         => $e->getMessage(),
				'denial_reason' => null,
				'renewal_url'   => null,
				'http_code'     => 0,
			];
		}

		$emailHash = hash('sha256', $email);

		$body = json_encode([
			'installation_id' => $installationId,
			'email_hash'      => $emailHash,
			'email'           => $email,
		], JSON_UNESCAPED_SLASHES);

		try {
			$response = HttpFactory::getHttp()->post(
				self::LINKEMAIL_URL,
				$body,
				['Content-Type' => 'application/json', 'Accept' => 'application/json'],
				self::HTTP_TIMEOUT
			);
		} catch (\Throwable $e) {
			return [
				'ok'            => false,
				'error'         => 'Network error: ' . $e->getMessage(),
				'denial_reason' => null,
				'renewal_url'   => null,
				'http_code'     => 0,
			];
		}

		$code    = (int) $response->code;
		$payload = json_decode((string) $response->body, true);
		if (!is_array($payload)) {
			$payload = [];
		}

		if ($code !== 200 && $code !== 201) {
			// linkemail itself failed — blacklist hit, install limit, etc.
			$renewal = self::extractRenewalUrl((string) ($payload['error'] ?? ''));
			if ($renewal !== '') {
				self::saveParam('pro_renewal_url', $renewal);
			}
			self::saveParam('pro_status', 'denied');
			return [
				'ok'            => false,
				'error'         => (string) ($payload['error'] ?? 'HTTP ' . $code),
				'denial_reason' => (string) ($payload['error'] ?? ''),
				'renewal_url'   => $renewal,
				'http_code'     => $code,
			];
		}

		// linkemail succeeded — now ask cs-release-manager's verifyaccess
		// endpoint for the FULL 4-state membership picture (active / lapsed /
		// not_a_member / blacklisted). The endpoint also distinguishes
		// terminal error states (installation_not_found, etc) that we map to
		// 'denied' so the dashboard never needs to know about them.
		$verifyResult = self::verifyAccess($emailHash);

		// Persist the email + email_hash on the local install regardless of
		// state — the dashboard surfaces them in every non-active state so the
		// user can SEE what they tried (and which signup/renewal URL applies).
		// They get cleared only via Deactivate, not on a denial bounce.
		self::saveParam('pro_email', $email);
		self::saveParam('pro_email_hash', $emailHash);
		self::saveParam('pro_status', $verifyResult['state']);
		self::saveParam('pro_renewal_url', (string) $verifyResult['renewal_url']);
		self::saveParam('pro_signup_url', (string) $verifyResult['signup_url']);
		self::saveParam('pro_message', (string) $verifyResult['message']);
		self::saveParam('pro_package_title', (string) $verifyResult['package_title']);
		self::saveParam('pro_entitled_elements', json_encode($verifyResult['entitled_elements'] ?? []));
		self::saveAccessReason($verifyResult);
		// Timestamp the verification so refreshIfStale() can throttle subsequent
		// re-checks. Without this, a freshly-activated install would re-verify
		// on the very next dashboard load.
		self::saveParam('pro_last_verified', (string) time());

		// The dlid only exists once we are linked, so stamp it onto the add-on
		// update sites now — otherwise Extensions > Update downloads Pro add-ons
		// with no credentials and Joomla reports a failure it cannot explain.
		self::syncUpdateSiteDlid();

		return [
			'ok'            => $verifyResult['state'] === 'active',
			'state'         => $verifyResult['state'],
			'message'       => $verifyResult['message'],
			'renewal_url'   => $verifyResult['renewal_url'],
			'signup_url'    => $verifyResult['signup_url'],
			'package_title' => $verifyResult['package_title'],
			'http_code'     => $code,
		];
	}

	/**
	 * Calls cs-release-manager's api.verifyaccess JSON endpoint (introduced
	 * in cs-release-manager v1.9.0) to get the FULL 4-state membership
	 * picture for the current installation_id + email_hash. Replaces the
	 * older verifyAccessAfterLink() that parsed checkupdate XML and false-
	 * failed when a Package's download_url was blank.
	 *
	 * Why this is separate from linkEmail(): cs-release-manager's linkemail
	 * endpoint is "create local record"; the actual gate (does this email's
	 * Joomla user exist + is it in the allowed user_groups?) fires only here.
	 * Without this round-trip, any email passed through linkemail would
	 * appear locally as "Active".
	 *
	 * Maps server-side state codes to the values the dashboard understands:
	 *   active / lapsed / not_a_member / blacklisted    → returned verbatim
	 *   installation_not_found / package_not_found /
	 *   email_mismatch / unlinked / network errors      → collapsed to 'denied'
	 *
	 * @return array{state: string, message: string, renewal_url: string,
	 *               signup_url: string, package_title: string}
	 */
	private static function verifyAccess(string $emailHash): array
	{
		try {
			$installationId = self::ensureInstallationId();
		} catch (\RuntimeException $e) {
			// Unregistered site called from CLI. Deny rather than fatal — the
			// dashboard renders this state, and a scheduled task must not die.
			return [
				'state'             => 'denied',
				'message'           => $e->getMessage(),
				'renewal_url'       => '',
				'signup_url'        => '',
				'package_title'     => '',
				'entitled_elements' => [],
			];
		}

		$dlid = $installationId . ':' . $emailHash;
		$url            = self::VERIFYACCESS_URL . '&dlid=' . rawurlencode($dlid);

		try {
			$response = HttpFactory::getHttp()->get($url, [], self::HTTP_TIMEOUT);
		} catch (\Throwable $e) {
			return [
				'state'             => 'denied',
				'message'           => 'Verification network error: ' . $e->getMessage(),
				'renewal_url'       => '',
				'signup_url'        => '',
				'package_title'     => '',
				'entitled_elements' => [],
			];
		}

		$payload = json_decode((string) $response->body, true);
		if (!is_array($payload) || empty($payload['state'])) {
			return [
				'state'             => 'denied',
				'message'           => 'Verification returned an unexpected response (HTTP ' . (int) $response->code . ').',
				'renewal_url'       => '',
				'signup_url'        => '',
				'package_title'     => '',
				'entitled_elements' => [],
			];
		}

		// The store has no row for an id this site already saved. Re-register
		// that same id and re-link the stored email, then ask again, once.
		if ((string) $payload['state'] === 'installation_not_found' && self::healOrphanedInstallation($emailHash)) {
			return self::verifyAccess($emailHash);
		}

		// State allow-list — anything outside this collapses to 'denied' so the
		// dashboard never has to know about server-side terminal error codes.
		$state = (string) $payload['state'];
		if (!in_array($state, ['active', 'lapsed', 'not_a_member', 'blacklisted'], true)) {
			$state = 'denied';
		}

		return [
			'state'             => $state,
			'message'           => (string) ($payload['message'] ?? ''),
			'renewal_url'       => (string) ($payload['renewal_url'] ?? ''),
			'signup_url'        => (string) ($payload['signup_url'] ?? ''),
			'package_title'     => (string) ($payload['package_title'] ?? ''),
			'entitled_elements' => (array) ($payload['entitled_elements'] ?? []),
			// Why a 'lapsed' account has no All-Access: 'expired' (held it, it ran
			// out) or 'never_entitled' (never bought it). Plus whether it owns any
			// paid add-on at all. Both sent by cs-release-manager since 1.11.x; the
			// dashboard needs them so a single add-on buyer isn't told their
			// membership expired (#38).
			'access_reason'     => (string) ($payload['access_reason'] ?? ''),
			'has_paid'          => !empty($payload['has_paid_entitlement']),
		];
	}

	/** Persists the two #38 fields from a verifyAccess() result. */
	private static function saveAccessReason(array $result): void
	{
		self::saveParam('pro_access_reason', (string) ($result['access_reason'] ?? ''));
		self::saveParam('pro_has_paid', !empty($result['has_paid']) ? '1' : '0');
	}

	/**
	 * True only for an https update-XML URL on cybersalt.com itself.
	 */
	public static function isCybersaltUpdateFeed(string $url): bool
	{
		$parts = self::urlParts($url);

		if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
			return false;
		}

		if (!in_array(strtolower((string) ($parts['host'] ?? '')), ['cybersalt.com', 'www.cybersalt.com'], true)) {
			return false;
		}

		parse_str((string) ($parts['query'] ?? ''), $query);

		return ($query['option'] ?? '') === 'com_csreleasemanager'
			&& ($query['task'] ?? '') === 'api.updatexml';
	}

	/**
	 * True only for an https URL on cybersalt.com or www.cybersalt.com, on
	 * the standard port, with no user info. The Catalog installs packages
	 * only from such a URL, whatever the catalog feed says.
	 */
	public static function isCybersaltHttpsUrl(string $url): bool
	{
		// Whitespace, control characters and backslashes are read differently
		// by different URL parsers; a real download link has none.
		if ($url === '' || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $url)) {
			return false;
		}

		$parts = self::urlParts($url);

		if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
			return false;
		}

		if (isset($parts['port']) && (int) $parts['port'] !== 443) {
			return false;
		}

		return in_array(strtolower((string) ($parts['host'] ?? '')), ['cybersalt.com', 'www.cybersalt.com'], true);
	}

	/**
	 * The `element=` an update-XML URL asks for ('' when it has none).
	 */
	public static function feedElement(string $url): string
	{
		parse_str((string) (self::urlParts($url)['query'] ?? ''), $query);

		return strtolower(trim((string) ($query['element'] ?? '')));
	}

	/**
	 * True for MCP for J itself and its add-ons: pkg_csmcpforj, the
	 * csmcpforj* plugins and add-on packages such as pkg_csmcpforjconvertformspro.
	 */
	public static function isOwnElement(string $element): bool
	{
		return (bool) preg_match('/^(pkg_)?csmcpforj[a-z0-9_]*$/', $element);
	}

	/**
	 * The dlid value carried in a URL's query string ('' when none).
	 */
	private static function dlidIn(string $url): string
	{
		parse_str((string) (self::urlParts($url)['query'] ?? ''), $query);

		return (string) ($query['dlid'] ?? '');
	}

	/**
	 * parse_url() of a URL as it will really be requested. Only `&amp;` is
	 * turned back into `&`: decoding every entity could make the host we
	 * check differ from the host Joomla contacts. A URL with user info, or
	 * whose host differs between the two readings, gives [].
	 */
	private static function urlParts(string $url): array
	{
		$parts = parse_url(str_replace('&amp;', '&', $url));
		$raw   = parse_url($url);

		if (!is_array($parts) || !is_array($raw)
			|| isset($parts['user']) || isset($parts['pass']) || isset($raw['user']) || isset($raw['pass'])
			|| strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($raw['host'] ?? ''))) {
			return [];
		}

		return $parts;
	}

	/**
	 * True when a dlid (installation_id:email_hash) belongs to one of the
	 * given MCP for J installation ids.
	 *
	 * @param  string[] $installationIds
	 */
	private static function isOwnDlid(string $dlid, array $installationIds): bool
	{
		$id = strstr($dlid, ':', true);

		return $id !== false && $id !== '' && in_array($id, $installationIds, true);
	}

	/**
	 * Repair a site whose saved installation_id the store has never heard of.
	 *
	 * Before 2.8.3 the id was saved the moment it was generated, so a
	 * registration that failed left an orphan behind: the site had an id and a
	 * linked email, sent a perfectly formed dlid, and every paid download came
	 * back installation_not_found. Nothing on the site said why, and the only
	 * remedy was to unlink and link again by hand.
	 *
	 * This re-registers the SAME id against the activation anchor and re-links
	 * the email the site already holds, so the site keeps its identity and
	 * needs no operator action. It only runs when the stored email matches the
	 * hash being verified, and at most once per request.
	 */
	private static function healOrphanedInstallation(string $emailHash): bool
	{
		static $attempted = false;

		if ($attempted) {
			return false;
		}
		$attempted = true;

		$pro   = self::readPro();
		$email = strtolower(trim($pro['email']));

		if ($pro['installation_id'] === '' || $email === '' || !hash_equals(hash('sha256', $email), $emailHash)) {
			return false;
		}

		$register = self::registerInstallation(self::getActivationAnchorElement());

		if (empty($register['ok'])) {
			return false;
		}

		try {
			$response = HttpFactory::getHttp()->post(
				self::LINKEMAIL_URL,
				json_encode([
					'installation_id' => $pro['installation_id'],
					'email_hash'      => $emailHash,
					'email'           => $email,
				], JSON_UNESCAPED_SLASHES),
				['Content-Type' => 'application/json', 'Accept' => 'application/json'],
				self::HTTP_TIMEOUT
			);
		} catch (\Throwable $e) {
			return false;
		}

		return in_array((int) $response->code, [200, 201], true);
	}

	/**
	 * Re-verify the locally-stored Pro state with cs-release-manager if the
	 * cached state is older than the recheck interval. Called from the
	 * dashboard view's display() so a membership change on cybersalt.com
	 * (e.g. an admin moves a user from "MCP for J" to "MCP for J Renewable")
	 * is reflected in the dashboard within one interval.
	 *
	 * Throttled by the `pro_recheck_seconds` component param:
	 *   - default 86400 (once a day) for production
	 *   - 0 means recheck on every call (good for testing)
	 *   - any other positive integer = throttle to that many seconds
	 *
	 * Silent on failure — if the verifyaccess HTTP call fails for any reason,
	 * the previously-stored state stays in place. We never lock the user out
	 * of Pro features over a transient network blip.
	 *
	 * Idempotent within a single PHP request: the static $rechecked flag
	 * ensures multiple dashboard renders in one request only check once.
	 */
	/**
	 * Force an immediate re-verify against cs-release-manager, bypassing the
	 * recheck_seconds TTL. Used by the dashboard's "Refresh Membership Status"
	 * button after a user renews their membership on cybersalt.com so they
	 * don't have to wait for the TTL to expire before seeing the new state.
	 *
	 * Returns the new state ('active' / 'lapsed' / 'not_a_member' /
	 * 'blacklisted' / 'denied') for the controller to surface in a flash
	 * message. Returns '' if there's no installation_id or email_hash to
	 * verify (caller should treat as "nothing to refresh").
	 */
	public static function forceRefresh(): string
	{
		$pro = self::readPro();
		if ($pro['installation_id'] === '' || $pro['email_hash'] === '') {
			return '';
		}

		$result = self::verifyAccess($pro['email_hash']);

		self::saveParam('pro_renewal_url', (string) $result['renewal_url']);
		self::saveParam('pro_signup_url', (string) $result['signup_url']);
		self::saveParam('pro_message', (string) $result['message']);
		self::saveParam('pro_package_title', (string) $result['package_title']);
		self::saveParam('pro_status', (string) $result['state']);
		self::saveParam('pro_entitled_elements', json_encode($result['entitled_elements'] ?? []));
		self::saveAccessReason($result);
		self::saveParam('pro_last_verified', (string) time());

		// The dlid only exists once we are linked, so stamp it onto the add-on
		// update sites now — otherwise Extensions > Update downloads Pro add-ons
		// with no credentials and Joomla reports a failure it cannot explain.
		self::syncUpdateSiteDlid();

		return (string) $result['state'];
	}

	public static function refreshIfStale(): void
	{
		static $rechecked = false;
		if ($rechecked) {
			return;
		}
		$rechecked = true;

		// Direct-DB read so we see committed values, not ComponentHelper's
		// stale static cache (see readPro() docblock for the production bug
		// this works around).
		$pro = self::readPro();

		// No installation_id or no email_hash → nothing to recheck.
		if ($pro['installation_id'] === '' || $pro['email_hash'] === '') {
			return;
		}

		// Stamp the update sites BEFORE the throttle check, not after a
		// successful re-verify. The dlid does not depend on verification being
		// due — an already-linked site whose entitlement was checked an hour ago
		// still needs its extra_query populated, and gating this behind the
		// throttle meant a site that never happened to be due simply never got
		// stamped. The write is a no-op when the value already matches.
		self::syncUpdateSiteDlid();

		$throttleSeconds = (int) $pro['recheck_seconds'];
		$lastVerified    = (int) $pro['last_verified'];
		$emailHash       = $pro['email_hash'];
		$now             = time();

		// Throttle window — only recheck if enough time has passed. Throttle=0
		// means "recheck every time" (testing mode).
		// Exception: a 'lapsed' state saved before 2.10.0 has no access_reason,
		// and without it the dashboard can't tell an expired member from a
		// single add-on buyer (#38). Ask once now instead of waiting a day.
		$needsReason = $pro['status'] === 'lapsed' && $pro['access_reason'] === '';

		if (!$needsReason && $throttleSeconds > 0 && $lastVerified > 0 && ($now - $lastVerified) < $throttleSeconds) {
			return;
		}

		$result = self::verifyAccess($emailHash);

		// Persist updated state. Order matters: write fields first, then the
		// status, so a half-finished write leaves the dashboard slightly out of
		// date instead of in a fully inconsistent state.
		self::saveParam('pro_renewal_url', (string) $result['renewal_url']);
		self::saveParam('pro_signup_url', (string) $result['signup_url']);
		self::saveParam('pro_message', (string) $result['message']);
		self::saveParam('pro_package_title', (string) $result['package_title']);
		self::saveParam('pro_status', (string) $result['state']);
		self::saveParam('pro_entitled_elements', json_encode($result['entitled_elements'] ?? []));
		self::saveAccessReason($result);
		self::saveParam('pro_last_verified', (string) $now);
		self::syncUpdateSiteDlid();
	}

	/**
	 * Forget the local Pro state. Does NOT call cs-release-manager — the
	 * installation row stays in cybersalt.com's database. To revoke server-side
	 * the operator removes the row via the customer portal on cybersalt.com.
	 *
	 * Also clears the installation_id so the NEXT activate generates a fresh
	 * one. cs-release-manager pins each installation_id to one Package
	 * (installation->package_id), and we can't change that anchor on a
	 * second register call (the endpoint returns 'already_registered' and
	 * keeps the original package_id). So if the previous activation anchored
	 * against the wrong Package (e.g. an early version that used the Free
	 * pkg_csmcpforj instead of a Pro Package), the only way to re-anchor is
	 * a fresh installation_id.
	 *
	 * Side effect: any cybersalt.com row pointing at the old installation_id
	 * becomes orphaned. That's fine — installations are cheap and the
	 * customer portal can prune them.
	 */
	/** Remember which user linked the account, and when (#62). */
	public static function recordLinker(int $userId): void
	{
		self::saveParam('pro_linked_by', (string) $userId);
		self::saveParam('pro_linked_at', gmdate('Y-m-d H:i:s'));
	}

	public static function deactivate(): void
	{
		$oldInstallationId = self::readPro()['installation_id'];

		self::saveParam('pro_linked_by', '');
		self::saveParam('pro_linked_at', '');
		self::saveParam('pro_installation_id', '');
		self::saveParam('pro_email', '');
		self::saveParam('pro_email_hash', '');
		self::saveParam('pro_status', '');
		self::saveParam('pro_renewal_url', '');
		self::saveParam('pro_signup_url', '');
		self::saveParam('pro_message', '');
		self::saveParam('pro_package_title', '');
		self::saveParam('pro_entitled_elements', '');
		self::saveParam('pro_access_reason', '');
		self::saveParam('pro_has_paid', '');
		self::saveParam('pro_last_verified', '');
		// Clear the unknown-element fingerprint too. Leaving it would make the
		// catalog's second self-heal think it had already asked about those
		// add-ons, so a re-link with a different (or upgraded) account would not
		// re-probe and the newly owned add-ons would stay locked.
		self::saveParam('pro_entitlement_probe', '');

		// Clear the credential off the update sites too. Leaving a dlid for an
		// account this site is no longer linked to would keep working until the
		// membership lapsed, which is not what "deactivate" should mean.
		self::syncUpdateSiteDlid($oldInstallationId);

		// Clear the per-request memo so the very next call to ensureInstallationId()
		// (e.g. if Tim deactivates then re-activates in the same browser session
		// hitting separate task=dashboard.deactivatePro / dashboard.activatePro
		// requests in fast succession) generates a fresh id rather than re-using
		// the cleared one from a still-warm process pool.
		self::$memoInstallationId = null;
	}

	/**
	 * Persist a key into com_csmcpforj's params blob. Uses the component
	 * extension row directly because the standard ComponentHelper::getParams
	 * is read-only and we want this to survive across Joomla cache busts.
	 */
	private static function saveParam(string $key, string $value): void
	{
		$db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$q = $db->getQuery(true)
			->select($db->quoteName(['extension_id', 'params']))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote('component'))
			->where($db->quoteName('element') . ' = ' . $db->quote('com_csmcpforj'));

		$row = $db->setQuery($q)->loadAssoc();
		if (!$row) {
			return;
		}

		$params = new Registry((string) ($row['params'] ?? ''));
		$params->set($key, $value);

		$update = $db->getQuery(true)
			->update($db->quoteName('#__extensions'))
			->set($db->quoteName('params') . ' = ' . $db->quote($params->toString()))
			->where($db->quoteName('extension_id') . ' = ' . (int) $row['extension_id']);
		$db->setQuery($update)->execute();

		// Bust ComponentHelper's in-process cache so subsequent ::getParams()
		// calls in the same request see the new value.
		$reflectionClass = new \ReflectionClass(ComponentHelper::class);
		if ($reflectionClass->hasProperty('components')) {
			$prop = $reflectionClass->getProperty('components');
			$prop->setAccessible(true);
			$components = $prop->getValue();
			if (is_array($components) && isset($components['com_csmcpforj'])) {
				unset($components['com_csmcpforj']);
				$prop->setValue(null, $components);
			}
		}
	}

	/**
	 * Pull the first http(s):// URL out of a denial-error message, so the
	 * dashboard can render it as a "Renew membership" link.
	 */
	private static function extractRenewalUrl(string $message): string
	{
		if (preg_match('#https?://\S+#i', $message, $matches)) {
			return rtrim($matches[0], '. ,;)');
		}
		return '';
	}
}
