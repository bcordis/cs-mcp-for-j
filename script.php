<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

/**
 * Package install script.
 *
 * Class name MUST be {element}InstallerScript with the element exactly as
 * declared in the package manifest <packagename> (here: csmcpforj, with the
 * "pkg_" prefix). Joomla's InstallerAdapter::setupScriptfile() builds the
 * class name and only finds it under this exact spelling. An anonymous-class
 * return is not reliably detected by the package adapter, so use a named
 * class.
 */
class Pkg_csmcpforjInstallerScript implements InstallerScriptInterface
{
	private const ESCAPE_FLAGS = ENT_QUOTES | ENT_SUBSTITUTE;

	public function install(InstallerAdapter $adapter): bool
	{
		return true;
	}

	public function update(InstallerAdapter $adapter): bool
	{
		return true;
	}

	public function uninstall(InstallerAdapter $adapter): bool
	{
		// Remove the OAuth tables (#36) and the activity log with the package.
		// Best-effort: an uninstall must never fail over its own housekeeping.
		foreach (['OAuth\OAuthServer', 'Log\ActivityLog'] as $relative) {
			try {
				$class = $this->componentClass($relative);

				if ($class !== null) {
					$class::dropSchema(Factory::getContainer()->get(DatabaseInterface::class));
				}
			} catch (\Throwable $e) {
			}
		}

		try {
			$this->removeApiAuthorizationSnippet();
		} catch (\Throwable $e) {
		}

		return true;
	}

	public function preflight(string $type, InstallerAdapter $adapter): bool
	{
		if (!in_array($type, ['install', 'update', 'discover_install'], true)) {
			return true;
		}

		// Same minimums the update server advertises (php_minimum 8.2, Joomla 5 and 6).
		if (version_compare(PHP_VERSION, '8.2', '<')) {
			Factory::getApplication()->enqueueMessage(Text::sprintf('JLIB_INSTALLER_MINIMUM_PHP', '8.2'), 'error');

			return false;
		}

		if (version_compare(JVERSION, '5.0', '<')) {
			Factory::getApplication()->enqueueMessage(Text::sprintf('JLIB_INSTALLER_MINIMUM_JOOMLA', '5.0'), 'error');

			return false;
		}

		// An update overwrites files the previous version left behind. If PHP
		// can't write one of them, Joomla fails halfway with only "Copy file
		// failed", naming no file, and leaves the site part-updated (Bjørn,
		// 2.9.3 → 2.9.4, 2026-10-21). Check first and name the files instead.
		$unwritable = $this->unwritablePaths();

		if ($unwritable !== []) {
			$shown = array_slice($unwritable, 0, 5);
			Factory::getApplication()->enqueueMessage(
				'MCP for J was not updated, and nothing was changed: the web server cannot write to '
				. count($unwritable) . ' of its existing files or folders, for example:<br><code>'
				. implode('</code><br><code>', array_map(fn (string $p): string => htmlspecialchars($p, self::ESCAPE_FLAGS, 'UTF-8'), $shown))
				. '</code><br>Ask your host to reset their owner and permissions (files 644, folders 755, owned by '
				. 'the account user), then run the update again.',
				'error'
			);

			return false;
		}

		return true;
	}

	/**
	 * Existing MCP for J files and folders PHP can't write to, relative to the
	 * site root. Empty on a fresh install.
	 *
	 * @return string[]
	 */
	private function unwritablePaths(): array
	{
		$roots = [
			JPATH_ADMINISTRATOR . '/components/com_csmcpforj',
			JPATH_SITE . '/components/com_csmcpforj',
			JPATH_API . '/components/com_csmcpforj',
			JPATH_SITE . '/media/com_csmcpforj',
			JPATH_PLUGINS . '/system/csmcpforj',
			JPATH_PLUGINS . '/webservices/csmcpforj',
			JPATH_PLUGINS . '/api-authentication/csmcpforj',
		];
		$found = [];

		try {
			foreach ($roots as $root) {
				if (!is_dir($root)) {
					continue;
				}

				if (!is_writable($root)) {
					$found[] = $root;
				}

				$items = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
					\RecursiveIteratorIterator::SELF_FIRST
				);

				foreach ($items as $item) {
					if (!is_writable($item->getPathname())) {
						$found[] = $item->getPathname();
					}
				}
			}

			foreach ([JPATH_ADMINISTRATOR . '/language', JPATH_SITE . '/language'] as $languages) {
				foreach (glob($languages . '/*/*csmcpforj*.ini') ?: [] as $file) {
					if (!is_writable($file) || !is_writable(\dirname($file))) {
						$found[] = $file;
					}
				}
			}
		} catch (\Throwable $e) {
			// The check is a courtesy; never block an update because it failed.
			return [];
		}

		$prefix = rtrim(str_replace('\\', '/', JPATH_ROOT), '/') . '/';

		return array_values(array_unique(array_map(
			static fn (string $p): string => str_replace($prefix, '', str_replace('\\', '/', $p)),
			$found
		)));
	}

	public function postflight(string $type, InstallerAdapter $adapter): bool
	{
		// Joomla calls postflight() on uninstall too. Don't run install-only
		// side effects (or render the "click here to open" card) in that case.
		if (!in_array($type, ['install', 'update', 'discover_install'], true)) {
			return true;
		}

		try {
			$this->clearAutoloadCache();
			$this->enableBundledPlugins();
			$this->ensureUpdateSiteRegistered();
			$this->ensureApiAuthorizationPreserved();
			$this->migrateLegacyCatalogUrl();
			$this->ensureOAuthSchema();
			$this->ensureApiAccessForMcpGroups();
			$this->stampDownloadId();
		} catch (\Throwable $e) {
			// Surface unexpected install errors instead of silently swallowing.
			$this->loadPackageLanguage($adapter);
			Factory::getApplication()->enqueueMessage(
				Text::sprintf('PKG_CSMCPFORJ_POSTINSTALL_SETUP_FAILED', htmlspecialchars($e->getMessage(), self::ESCAPE_FLAGS, 'UTF-8')),
				'warning'
			);
		}

		$this->loadPackageLanguage($adapter);
		$this->showPostInstallMessage($type);

		return true;
	}

	/**
	 * The package's .sys.ini, so the messages below show text and not raw keys
	 * on a first install too: the site's language folder first (an update, or
	 * once Joomla copied it), else the package being installed.
	 */
	private function loadPackageLanguage(InstallerAdapter $adapter): void
	{
		try {
			$lang = Factory::getApplication()->getLanguage();

			if ($lang->hasKey('PKG_CSMCPFORJ_POSTINSTALL_NEXT')) {
				return;
			}

			$lang->load('pkg_csmcpforj.sys', JPATH_SITE)
				|| $lang->load('pkg_csmcpforj.sys', (string) $adapter->getParent()->getPath('source'));
		} catch (\Throwable $e) {
			// No language: the keys show, nothing breaks.
		}
	}

	/**
	 * Stamp the download ID onto every Cybersalt update site, now.
	 *
	 * Until 2.8.2 this only happened when someone opened the MCP for Joomla
	 * dashboard, so linked sites that nobody visited never got it, and every
	 * paid add-on update from mySites.guru failed "Missing parameters". MCP
	 * for Joomla itself is free and updates fine from anywhere, so running the
	 * stamp here means simply rolling out this version fixes the fleet.
	 *
	 * Runs after ensureUpdateSiteRegistered(), which rewrites the package's own
	 * update-site URL bare. On a fresh install the component's namespace is
	 * not in the autoload map yet, so register it before calling the helper.
	 */
	/**
	 * Create the OAuth tables (#36) if they are missing. Done here rather than
	 * through Joomla's schema updates because the component never had an SQL
	 * schema: on a first <update><schemas> Joomla can record the version
	 * without running the files, which would leave the tables uncreated on
	 * every existing site. CREATE TABLE IF NOT EXISTS is safe on every run.
	 */
	private function ensureOAuthSchema(): void
	{
		// The activity log table (2.9.0) is created the same way.
		foreach (['OAuth\OAuthServer', 'Log\ActivityLog'] as $relative) {
			$class = $this->componentClass($relative);

			if ($class !== null) {
				$class::ensureSchema(Factory::getContainer()->get(DatabaseInterface::class));
			}
		}

		$this->ensureApprovedColumn();
	}

	/**
	 * 2.19.1: #__csmcpforj_oauth_clients.approved, when someone first allowed
	 * the app. Here and not in OAuthServer::ensureSchema(), because an update
	 * that runs through the site or the API has the old class in memory.
	 *
	 * Whether the apps already registered were ever allowed is not known, so
	 * they all count as allowed: the column is added with a date as its default,
	 * which fills the existing rows in the same statement, and only then gets
	 * NULL as the default for new ones. Safe to run again at any point.
	 */
	private function ensureApprovedColumn(): void
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);

		if (stripos($db->getServerType(), 'mysql') === false) {
			return;
		}

		$table = '#__csmcpforj_oauth_clients';

		if (!\in_array($db->getPrefix() . 'csmcpforj_oauth_clients', $db->getTableList(), true)) {
			return;
		}

		try {
			if (!\array_key_exists('approved', $db->getTableColumns($table))) {
				$db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ADD COLUMN `approved` datetime NULL DEFAULT ' . $db->quote('2026-01-01 00:00:00'))->execute();
			}

			$db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ALTER COLUMN `approved` SET DEFAULT NULL')->execute();
		} catch (\Throwable $e) {
			// Without the column nothing is cleaned up, and signing in works as
			// before: no reason to stop the rest of the update.
			\Joomla\CMS\Log\Log::add('MCP for J: the approved column could not be added: ' . $e->getMessage(), \Joomla\CMS\Log\Log::WARNING, 'csmcpforj');
		}
	}

	/**
	 * Joomla 5.4.11 / 6.2.1 (#63): every API request also needs Access Web
	 * Services (core.api) on the component, or Joomla answers 403 before MCP
	 * for J runs. Joomla's own update copied Access Administration Interface
	 * into it, which misses groups allowed only "Use MCP endpoint". Allow it on
	 * MCP for J alone for the groups the owner allowed to use MCP for J, so they
	 * keep working. A value already set (Allow or Deny) is never changed.
	 * Idempotent; the rules are left alone when nothing needs adding.
	 */
	private function ensureApiAccessForMcpGroups(): void
	{
		$db  = Factory::getContainer()->get(DatabaseInterface::class);
		$row = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['id', 'rules']))
				->from($db->quoteName('#__assets'))
				->where($db->quoteName('name') . ' = ' . $db->quote('com_csmcpforj'))
		)->loadObject();

		if (!$row) {
			return;
		}

		$rules = json_decode((string) $row->rules, true);

		if (!is_array($rules)) {
			return;
		}

		$api   = is_array($rules['core.api'] ?? null) ? $rules['core.api'] : [];
		$added = false;

		foreach (['csmcpforj.use', 'csmcpforj.write'] as $action) {
			foreach ((array) ($rules[$action] ?? []) as $groupId => $value) {
				if ((int) $value === 1 && !array_key_exists($groupId, $api)) {
					$api[$groupId] = 1;
					$added         = true;
				}
			}
		}

		if (!$added) {
			return;
		}

		$rules['core.api'] = $api;

		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__assets'))
				->set($db->quoteName('rules') . ' = ' . $db->quote(json_encode($rules, JSON_FORCE_OBJECT)))
				->where($db->quoteName('id') . ' = ' . (int) $row->id)
		)->execute();
	}

	/**
	 * Resolve a class from the component's administrator namespace, registering
	 * the namespace first if this request has not (a fresh install).
	 */
	private function componentClass(string $relative): ?string
	{
		$class = 'Cybersalt\\Component\\Csmcpforj\\Administrator\\' . $relative;

		if (!class_exists($class) && class_exists('JLoader', false)) {
			\JLoader::registerNamespace(
				'Cybersalt\Component\Csmcpforj\Administrator',
				JPATH_ADMINISTRATOR . '/components/com_csmcpforj/src'
			);
		}

		return class_exists($class) ? $class : null;
	}

	private function stampDownloadId(): void
	{
		$helper = 'Cybersalt\\Component\\Csmcpforj\\Administrator\\Helper\\ProActivationHelper';

		if (!class_exists($helper) && class_exists('JLoader', false)) {
			\JLoader::registerNamespace(
				'Cybersalt\\Component\\Csmcpforj\\Administrator',
				JPATH_ADMINISTRATOR . '/components/com_csmcpforj/src'
			);
		}

		if (class_exists($helper)) {
			$helper::syncUpdateSiteDlid();

			// Joomla rebuilds the package's update site AFTER this script, in
			// onExtensionAfterInstall/Update ("Extension - Joomla" plugin): the
			// address is looked up by the bare <updateservers> URL, which no
			// longer matches a stamped one, so the row is reset to the bare URL
			// and the dlid drops out of `location` (extra_query is kept). The
			// system plugin re-stamps in the same event at lowest priority, but
			// only where system plugins are loaded: not on a command-line
			// install. So stamp once more at the end of the request. It writes
			// nothing when every row already matches.
			register_shutdown_function(static function () use ($helper): void {
				// A notice here would land after the installer's response
				// (an AJAX/JSON reply on some sites), so keep it quiet.
				set_error_handler(static fn (): bool => true);

				try {
					$helper::syncUpdateSiteDlid();
				} catch (\Throwable $e) {
					// The Dashboard or the next install puts it back.
				} finally {
					restore_error_handler();
				}
			});

			// A linked site re-verifies now rather than on the next dashboard
			// visit. That is also what repairs an orphaned installation id
			// (2.8.3): the store answers installation_not_found and the helper
			// re-registers the same id and re-links the stored email.
			$pro = $helper::readPro();

			if ($pro['installation_id'] !== '' && $pro['email_hash'] !== '') {
				$helper::forceRefresh();
			}
		}
	}

	private function clearAutoloadCache(): void
	{
		// Plain @unlink rather than Joomla\CMS\Filesystem\File::delete():
		// the latter class was deprecated in J4, removed in J6, and bombs
		// the postflight on Joomla 6 sites with "Class not found". @unlink
		// works on every PHP version regardless of Joomla.
		$cacheFile = JPATH_ADMINISTRATOR . '/cache/autoload_psr4.php';

		if (is_file($cacheFile)) {
			@unlink($cacheFile);
		}
	}

	private function enableBundledPlugins(): void
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);

		foreach (['system', 'webservices', 'api-authentication'] as $folder) {
			$query = $db->getQuery(true)
				->update($db->quoteName('#__extensions'))
				->set($db->quoteName('enabled') . ' = 1')
				->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
				->where($db->quoteName('folder') . ' = ' . $db->quote($folder))
				->where($db->quoteName('element') . ' = ' . $db->quote('csmcpforj'));

			$db->setQuery($query)->execute();
		}

		// Add-on plugins now ship STANDALONE from cs-release-manager (v2.0
		// detach, 2026-06-10) — they're no longer bundled in pkg_csmcpforj.
		// Each add-on's own installer handles its own enable-on-install. We
		// preserve any prior enabled state for sites upgrading FROM a bundled
		// release: the rows already exist in #__extensions and weren't touched
		// by this install, so they keep working as-is until the operator
		// uninstalls them.
	}

	/**
	 * Belt-and-braces: explicitly create or enable the #__update_sites row
	 * pointing at cs-release-manager's update XML feed.
	 *
	 * Joomla's PackageAdapter is supposed to process the <updateservers>
	 * block in the package manifest automatically. In practice that works on
	 * a fresh install but is unreliable when upgrading from a version of the
	 * package that didn't ship updateservers (v1.10.0 → v1.10.1 was exactly
	 * that case). Without this method, "System -> Update Sites" stays empty
	 * and "Find Updates" can never discover new versions.
	 *
	 * Idempotent: safe to run on every install/update. Looks up the package
	 * extension_id, finds any existing update_sites row for it, and either
	 * updates the URL + re-enables it or inserts a fresh row.
	 */
	private function ensureUpdateSiteRegistered(): void
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);

		$updateUrl  = 'https://www.cybersalt.com/index.php?option=com_csreleasemanager&task=api.updatexml&format=raw&element=pkg_csmcpforj';
		$updateName = 'CS MCP for J';

		// 1. Find the package's extension_id.
		$query = $db->getQuery(true)
			->select($db->quoteName('extension_id'))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote('package'))
			->where($db->quoteName('element') . ' = ' . $db->quote('pkg_csmcpforj'));
		$extensionId = (int) $db->setQuery($query)->loadResult();

		if ($extensionId <= 0) {
			// Package row not yet committed — Joomla will run postflight again
			// in some upgrade paths. Bail quietly.
			return;
		}

		// 2. Find any existing update_sites row already linked to this package.
		$query = $db->getQuery(true)
			->select($db->quoteName('us.update_site_id'))
			->from($db->quoteName('#__update_sites', 'us'))
			->innerJoin(
				$db->quoteName('#__update_sites_extensions', 'use') . ' ON '
				. $db->quoteName('use.update_site_id') . ' = ' . $db->quoteName('us.update_site_id')
			)
			->where($db->quoteName('use.extension_id') . ' = ' . $extensionId);
		$updateSiteId = (int) $db->setQuery($query)->loadResult();

		if ($updateSiteId > 0) {
			// Already linked — refresh the URL and re-enable. Catches the
			// "update site exists but URL is stale" case.
			$update = $db->getQuery(true)
				->update($db->quoteName('#__update_sites'))
				->set($db->quoteName('name') . ' = ' . $db->quote($updateName))
				->set($db->quoteName('location') . ' = ' . $db->quote($updateUrl))
				->set($db->quoteName('enabled') . ' = 1')
				->set($db->quoteName('type') . ' = ' . $db->quote('extension'))
				->where($db->quoteName('update_site_id') . ' = ' . $updateSiteId);
			$db->setQuery($update)->execute();
			return;
		}

		// 3. No row yet — insert a new update_sites row and link it.
		$insertSite = $db->getQuery(true)
			->insert($db->quoteName('#__update_sites'))
			->columns($db->quoteName(['name', 'type', 'location', 'enabled', 'extra_query']))
			->values(
				$db->quote($updateName) . ', '
				. $db->quote('extension') . ', '
				. $db->quote($updateUrl) . ', '
				. '1, '
				. $db->quote('')
			);
		$db->setQuery($insertSite)->execute();
		$newSiteId = (int) $db->insertid();

		if ($newSiteId <= 0) {
			return;
		}

		$insertLink = $db->getQuery(true)
			->insert($db->quoteName('#__update_sites_extensions'))
			->columns($db->quoteName(['update_site_id', 'extension_id']))
			->values($newSiteId . ', ' . $extensionId);
		$db->setQuery($insertLink)->execute();
	}

	/**
	 * Append (or update) a RewriteRule in JPATH_ROOT/api/.htaccess that
	 * preserves the HTTP Authorization header.
	 *
	 * Why this is needed: cPanel / PHP-FPM stacks (the most common Joomla
	 * hosting setup) consume the `Authorization` header at the Apache layer
	 * before PHP ever sees it. That breaks every `Authorization: Bearer
	 * <token>` request to /api/index.php/v1/mcp — Joomla's plg_api-
	 * authentication_token reads `$_SERVER['HTTP_AUTHORIZATION']`, finds
	 * nothing, and returns 401 Forbidden. The user has no way to diagnose this
	 * without either inspecting raw HTTP traces or switching their client to
	 * the `X-Joomla-Token: <token>` header (which Joomla also accepts as a
	 * fallback). Field-discovered on mcpfree.basicjoomla.com on 2026-06-12;
	 * full investigation in Joomla-Brain/JOOMLA-API-AUTH-ON-CPANEL.md.
	 *
	 * The fix is the standard Apache RewriteRule that copies the inbound
	 * Authorization header into a request-scoped environment variable, which
	 * Joomla's token plugin then picks up via the `REDIRECT_HTTP_AUTHORIZATION`
	 * fallback path. Idempotent — we mark our snippet with a comment line so
	 * we can detect prior runs without reading the whole file every time.
	 *
	 * Skips quietly when:
	 *  - JPATH_ROOT/api/ doesn't exist (some custom installs)
	 *  - .htaccess is missing (operator may have disabled mod_rewrite handling)
	 *  - the marker is already there (nothing to do)
	 *  - the file is read-only (we don't want to fail the install over a
	 *    permission glitch — the user can hand-add the snippet from docs)
	 */
	private function ensureApiAuthorizationPreserved(): void
	{
		$apiDir = JPATH_ROOT . '/api';
		if (!is_dir($apiDir)) {
			return;
		}

		$htaccess = $apiDir . '/.htaccess';
		if (!is_file($htaccess) || !is_writable($htaccess)) {
			return;
		}

		$marker  = '# cs-mcp-for-j: preserve Authorization header (cPanel/PHP-FPM strips it otherwise)';
		$current = (string) @file_get_contents($htaccess);

		if ($current === '' || str_contains($current, $marker)) {
			return;
		}

		$snippet = "\n"
			. $marker . "\n"
			. "<IfModule mod_rewrite.c>\n"
			. "    RewriteEngine On\n"
			. "    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"
			. "</IfModule>\n";

		@file_put_contents($htaccess, $current . $snippet);
	}

	/**
	 * Uninstall counterpart of ensureApiAuthorizationPreserved(): remove exactly
	 * the block it appended (marker line + IfModule block), nothing else.
	 * Best-effort, like the rest of uninstall().
	 */
	private function removeApiAuthorizationSnippet(): void
	{
		$htaccess = JPATH_ROOT . '/api/.htaccess';
		if (!is_file($htaccess) || !is_writable($htaccess)) {
			return;
		}

		$current = (string) @file_get_contents($htaccess);
		$cleaned = preg_replace(
			'~\R?# cs-mcp-for-j: preserve Authorization header \(cPanel/PHP-FPM strips it otherwise\)\R'
			. '<IfModule mod_rewrite\.c>\R\s*RewriteEngine On\R\s*RewriteRule \.\* - \[E=HTTP_AUTHORIZATION:%\{HTTP:Authorization\}\]\R</IfModule>\R?~',
			'',
			$current,
			1
		);

		if (is_string($cleaned) && $cleaned !== $current) {
			@file_put_contents($htaccess, $cleaned);
		}
	}

	/**
	 * Migrate the saved catalog_url param from the legacy static-file shape
	 * ("https://cybersalt.com/cs-mcp-for-j/" + appended /catalog.json) to the
	 * new dynamic api.catalog endpoint. Only rewrites the param if it still
	 * holds the old default — operators who explicitly set their own catalog
	 * URL keep it untouched.
	 *
	 * Idempotent. Safe to run every install/update.
	 */
	private function migrateLegacyCatalogUrl(): void
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);

		$query = $db->getQuery(true)
			->select($db->quoteName('params'))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote('component'))
			->where($db->quoteName('element') . ' = ' . $db->quote('com_csmcpforj'));
		$raw = (string) ($db->setQuery($query)->loadResult() ?? '');
		if ($raw === '') {
			return;
		}

		$params = json_decode($raw, true);
		if (!is_array($params)) {
			return;
		}

		$current = trim((string) ($params['catalog_url'] ?? ''));

		// Only migrate the known-legacy values. Anything else is operator-set
		// and stays untouched.
		$legacyDefaults = [
			'',
			'https://cybersalt.com/cs-mcp-for-j/',
			'https://cybersalt.com/cs-mcp-for-j',
			'https://www.cybersalt.com/cs-mcp-for-j/',
			'https://www.cybersalt.com/cs-mcp-for-j',
		];
		if (!in_array($current, $legacyDefaults, true)) {
			return;
		}

		$params['catalog_url'] = 'https://www.cybersalt.com/index.php?option=com_csreleasemanager&task=api.catalog&format=json&catalog=cs-mcp-for-j';

		$update = $db->getQuery(true)
			->update($db->quoteName('#__extensions'))
			->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params, JSON_UNESCAPED_SLASHES)))
			->where($db->quoteName('type') . ' = ' . $db->quote('component'))
			->where($db->quoteName('element') . ' = ' . $db->quote('com_csmcpforj'));
		$db->setQuery($update)->execute();
	}

	/**
	 * Install / update result as Joomla's own messages (standards: better
	 * install messages, no HTML card): what happened, then where to go next
	 * (Dashboard, Setup Guide, Support), the same shape as the add-ons'.
	 */
	private function showPostInstallMessage(string $type): void
	{
		$app = Factory::getApplication();

		$app->enqueueMessage(Text::_($type === 'update'
			? 'PKG_CSMCPFORJ_POSTINSTALL_UPDATED'
			: 'PKG_CSMCPFORJ_POSTINSTALL_INSTALLED'), 'message');

		$app->enqueueMessage(Text::sprintf(
			'PKG_CSMCPFORJ_POSTINSTALL_NEXT',
			'index.php?option=com_csmcpforj',
			'index.php?option=com_csmcpforj&view=setupguide',
			'index.php?option=com_csmcpforj&view=support'
		), 'message');
	}
}
