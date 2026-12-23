<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\SafeFetch;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\Event\Installer\BeforePackageDownloadEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Installer\InstallerHelper;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\User\User;
use Joomla\CMS\Version;
use Joomla\Filesystem\File;

/**
 * Install a Joomla extension from a URL or a local zip file path.
 *
 * Equivalent to Joomla's Install From URL / Install From Folder admin GUI.
 * Used for one-shot installs and as the engine behind the v2.0 catalog's
 * "Install add-on" buttons. Joomla itself ships no Web Services endpoint
 * for this, so without this MCP tool an agent has to hand the zip URL to
 * the operator and ask them to click through the admin GUI.
 *
 * Equivalence to Joomla admin GUI:
 *   - Install From URL:    pass `url`
 *   - Install From Folder: pass `path` (must resolve inside tmp_path)
 *
 * Triggers a real Installer run, so all postflight scripts execute, all
 * #__extensions rows are written, and all assets get registered exactly
 * as if the operator clicked through the GUI.
 *
 * Security:
 *   - Hard-gated to core.admin on com_installer (Super Users always pass).
 *     A regular csmcpforj.write grant is NOT sufficient: installing an
 *     extension = arbitrary PHP execution on the server.
 *   - https:// only (no http://, file://, gopher:// etc.), no user name or
 *     password in the address, and the host must resolve to public
 *     addresses only (SafeFetch::publicAddresses()). Every address the
 *     download redirects to is checked the same way.
 *   - When a local `path` is given it MUST resolve inside the configured
 *     Joomla tmp_path — no traversal to /etc or anywhere else on the box.
 *   - Every call is logged via the application's message queue plus the
 *     standard Joomla install logger.
 */
final class InstallExtensionTool extends AbstractTool
{
	/** Largest package downloaded from an address (the package is held in memory, as in Joomla's own download). */
	private const MAX_PACKAGE_BYTES = 512 * 1048576;

	public function getName(): string { return 'install_extension'; }

	public function getDescription(): string
	{
		return 'Install (or upgrade) a Joomla extension from a URL or local zip. '
			. 'REQUIRED ARG: url (https URL of the package zip) OR path (path to a '
			. 'zip already on the server, inside the configured tmp_path). Triggers a real '
			. 'Joomla Installer run, so all postflight scripts execute and #__extensions '
			. 'rows are written exactly as if the operator clicked Install From URL in the '
			. 'GUI. Same code path handles both first-time install and upgrade. '
			. 'SECURITY: hard-gated to core.admin on com_installer (Super Users always '
			. 'pass) regardless of csmcpforj.write grants — installing an extension is '
			. 'equivalent to arbitrary PHP execution on the server. Only install from '
			. 'sources you trust.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'properties' => [
				'url'  => ['type' => 'string', 'description' => 'https:// URL of the package zip. Pass this OR path.'],
				'path' => ['type' => 'string', 'description' => 'Server-relative path to a zip already on disk, inside the configured Joomla tmp_path.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	// An install runs the extension's own PHP, which could change MCP for J's
	// Options, so a person switches it on (Tim, 2026-12-10, security review).
	public function requiresPrivilege(): ?string { return 'install'; }

	/** Where a package came from belongs in the log; anything after a "?" is left out. */
	public function getLoggableArguments(): array { return ['url', 'path']; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		if (!$actor->authorise('core.admin', 'com_installer')) {
			return ToolResult::error(
				'install_extension requires core.admin on com_installer '
				. '(typically Super User). The csmcpforj.write grant alone is not sufficient '
				. 'because installing an extension = running arbitrary PHP on the server.'
			);
		}

		$url  = trim((string) ($arguments['url'] ?? ''));
		$path = trim((string) ($arguments['path'] ?? ''));

		if ($url === '' && $path === '') {
			return ToolResult::error('Provide either url (https URL) or path (local zip).');
		}
		if ($url !== '' && $path !== '') {
			return ToolResult::error('Provide url OR path, not both.');
		}

		$app     = Factory::getApplication();
		$tmpPath = rtrim((string) $app->get('tmp_path'), '/\\');

		// 1. Resolve to a local zip the Installer can unpack.
		[$localZip, $downloaded, $error] = $this->resolveLocalZip($url, $path, $tmpPath);
		if ($error !== null) {
			return ToolResult::error($error);
		}

		// 2. Unpack the zip into a temp directory.
		$package = InstallerHelper::unpack($localZip, true);
		if (!$package || empty($package['extractdir']) || empty($package['dir'])) {
			$this->cleanup($localZip, null, $downloaded);
			return ToolResult::error('Failed to unpack the package zip (invalid archive or no write permission to tmp_path).');
		}

		// 3. Install through Joomla's standard Installer. This runs the
		//    extension's own install script (preflight/install/postflight),
		//    populates #__extensions, registers assets, etc.
		//
		//    Use the shared instance and the manifest folder, as Joomla's own
		//    Extensions: Install does (InstallModel). Install scripts such as
		//    GDPR's call Installer::getInstance()->getPath('source'); with a
		//    private `new Installer()` that path is empty and the install rolls
		//    back with "Install path does not exist" (#73). getInstance() sets
		//    the database itself.
		$installer = Installer::getInstance();

		$ok = false;
		try {
			$ok = (bool) $installer->install($package['dir']);
		} catch (\Throwable $e) {
			$this->cleanup($localZip, $package, $downloaded);
			return ToolResult::error('Installer threw: ' . $this->exceptionTextForClient($e, $actor));
		}

		// 4. Pull what we can about the result before cleanup.
		$manifest = $installer->manifest ?? null;
		$type     = (string) ($package['type'] ?? '');
		$element  = $this->extractElement($manifest, $type);
		$version  = $manifest && isset($manifest->version) ? (string) $manifest->version : '';
		$name     = $manifest && isset($manifest->name) ? (string) $manifest->name : '';

		// 5. Cleanup tmp files.
		$this->cleanup($localZip, $package, $downloaded);

		if (!$ok) {
			$queueErrors = $this->drainErrorMessages($app);
			return ToolResult::error(
				'Joomla installer reported failure'
				. ($queueErrors !== '' ? '. Installer messages: ' . $queueErrors : '.')
			);
		}

		// The install wrote new extension files and (for anything with a
		// <namespace>) regenerated administrator/cache/autoload_psr4.php. But
		// PHP-FPM's opcache keeps serving its pre-install compiled copies to
		// every worker, so the just-installed extension's PSR-4 prefix is absent
		// from the map the running workers actually use. Its classes then fail
		// to autoload and — for a plugin — it silently never subscribes to any
		// event, so its tools/handlers appear to "not exist" until opcache
		// happens to cycle (TTL, revalidation, or an FPM restart). Reset opcache
		// now so the install is usable on the very next request, matching what a
		// human sees after an admin-GUI install on a freshly-reloaded page.
		$opcache = $this->resetOpcache();

		return ToolResult::json([
			'ok'      => true,
			'name'    => $name,
			'element' => $element,
			'type'    => $type,
			'version' => $version,
			'source'  => $url !== '' ? 'url' : 'path',
			'opcache_reset' => $opcache,
		]);
	}

	/**
	 * Flush the shared opcode cache after an install so the new files and the
	 * regenerated PSR-4 autoload map are visible to every FPM worker on the
	 * next request. Returns a short status string for the tool result rather
	 * than throwing: on hosts where opcache.restrict_api blocks the call, or
	 * where opcache is off entirely, the install still succeeded — the caller
	 * may just need one more request (or an FPM reload) before the new
	 * extension's classes resolve.
	 */
	private function resetOpcache(): string
	{
		if (!function_exists('opcache_reset')) {
			return 'unavailable';
		}

		// opcache.restrict_api can throw/emit a warning when called from a path
		// outside the configured prefix; treat any failure as a soft no-op.
		$done = @opcache_reset();

		return $done ? 'reset' : 'blocked';
	}

	/**
	 * Either downloads the URL into tmp_path, or sanity-checks that the given
	 * local path lives inside tmp_path. Returns a 3-tuple [localZip, downloaded, error].
	 *
	 * @return array{0: string|null, 1: bool, 2: string|null}
	 */
	private function resolveLocalZip(string $url, string $path, string $tmpPath): array
	{
		if ($url !== '') {
			$parts  = strlen($url) <= 4000 ? parse_url($url) : false;
			$scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
			if ($scheme !== 'https' || empty($parts['host'])) {
				return [null, false, 'url must be an https:// address (got "' . $scheme . '://").'];
			}
			if (isset($parts['user']) || isset($parts['pass'])) {
				return [null, false, 'url must not contain a user name or password.'];
			}

			// The package host must be a public address, not this server's own
			// network (the same rule as upload_media's downloads).
			try {
				if ($this->throughProxy()) {
					// The proxy looks names up, and this server often can't: only
					// names and addresses that are plainly local are refused here.
					// A last part that is a number is another way to write an IP address.
					$host = rtrim(trim(strtolower((string) $parts['host']), '[]'), '.');

					if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
						SafeFetch::publicAddresses($host);
					} elseif (!str_contains($host, '.') || preg_match('/\.(localhost|local|internal|lan|home|intranet|\d+|0x[0-9a-f]*)$/', $host) === 1) {
						throw new \RuntimeException('the host name is a local one, which this site will not download from.');
					}
				} elseif (!function_exists('curl_init')) {
					// SafeFetch checks every address itself; Joomla's download doesn't.
					SafeFetch::publicAddresses((string) $parts['host']);
				}

				$downloadedName = $this->downloadPackage($url, $tmpPath);
			} catch (\RuntimeException $e) {
				return [null, false, 'Nothing was installed: ' . $e->getMessage()];
			}

			if (!$downloadedName) {
				return [null, false, 'Failed to download package from ' . $url . '. The URL may be unreachable or returning a non-zip body.'];
			}
			return [$tmpPath . DIRECTORY_SEPARATOR . $downloadedName, true, null];
		}

		// Local path: resolve and make sure it sits inside the configured tmp_path.
		$realTmp = realpath($tmpPath);
		$realZip = realpath($path);
		if ($realTmp === false) {
			return [null, false, 'Could not resolve tmp_path (' . $tmpPath . ').'];
		}
		if ($realZip === false) {
			// Allow relative paths inside tmp_path: prepend tmp and re-resolve.
			$realZip = realpath($tmpPath . DIRECTORY_SEPARATOR . ltrim($path, '/\\'));
		}
		if ($realZip === false || !is_file($realZip)) {
			return [null, false, 'path does not point to an existing file: ' . $path];
		}
		if (!str_starts_with($realZip, $realTmp . DIRECTORY_SEPARATOR) && $realZip !== $realTmp) {
			return [null, false, 'path must resolve inside the configured Joomla tmp_path (got: ' . $realZip . ', expected prefix: ' . $realTmp . ').'];
		}
		return [$realZip, false, null];
	}

	/**
	 * InstallerHelper::downloadPackage() with every redirect checked like the
	 * first address: the installer plugins' event runs first (paid extensions
	 * add their download key there), then SafeFetch downloads, so a public
	 * address can't lead on to this server's own network.
	 *
	 * Joomla's own download is used where SafeFetch can't be: PHP without curl,
	 * and sites that reach the web through a proxy (throughProxy()). There the
	 * addresses it is redirected to are not checked.
	 *
	 * @return string|false the file name in tmp_path
	 *
	 * @throws \RuntimeException with a message fit for the AI app
	 */
	private function downloadPackage(string $url, string $tmpPath): string|false
	{
		$app = Factory::getApplication();

		if (!function_exists('curl_init') || $this->throughProxy()) {
			return InstallerHelper::downloadPackage($url);
		}

		$headers    = [];
		$dispatcher = $app->getDispatcher();
		PluginHelper::importPlugin('installer', null, true, $dispatcher);

		$event = new BeforePackageDownloadEvent('onInstallerBeforePackageDownload', ['url' => &$url, 'headers' => &$headers]);
		$dispatcher->dispatch('onInstallerBeforePackageDownload', $event);
		$url   = (string) $event->getArgument('url', $url);
		$lines = [];

		foreach ((array) $event->getArgument('headers', $headers) as $name => $value) {
			$line    = is_string($name) ? $name . ': ' . (is_array($value) ? implode(', ', $value) : (string) $value) : (string) $value;
			$lines[] = (string) preg_replace('/[\r\n]+/', ' ', $line);
		}

		$file = SafeFetch::get($url, self::MAX_PACKAGE_BYTES, [
			'headers'    => $lines,
			'user_agent' => (new Version())->getUserAgent('Joomla', true, false),
			'timeout'    => 300,
			'redirects'  => 8,
			'any_port'   => true,
		]);
		$name = basename(str_replace('\\', '/', $file['filename'] !== '' ? $file['filename'] : InstallerHelper::getFilenameFromUrl($url)));

		// A temporary name of its own when the address gives none that is safe:
		// the archive type is all the unpacker needs from it.
		if (preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._()+-]*\.(zip|tar|tgz|gz|tbz2|bz2)$/i', $name) !== 1) {
			$name = 'csmcpforj_' . bin2hex(random_bytes(6)) . '.zip';
		}

		return File::write($tmpPath . '/' . $name, $file['body']) ? $name : false;
	}

	/** Outgoing requests go through a proxy: Global Configuration, or the server's environment (curl reads it). */
	private function throughProxy(): bool
	{
		if ((bool) Factory::getApplication()->get('proxy_enable')) {
			return true;
		}

		foreach (['https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY'] as $name) {
			if ((string) getenv($name) !== '') {
				return true;
			}
		}

		return false;
	}

	/**
	 * Best-effort extraction of the installed element name from the manifest.
	 * Joomla's Installer doesn't expose a single getElement() method across
	 * adapter types in a stable way, so we read it off the parsed manifest:
	 *   - component: <element>com_xxx</element>, or com_ + the cleaned <name>
	 *   - plugin:    <element>xxx</element> (folder + element together)
	 *   - module:    <element>mod_xxx</element>
	 *   - package:   <packagename>xxx</packagename> → "pkg_xxx"
	 */
	private function extractElement(?\SimpleXMLElement $manifest, string $type): string
	{
		if ($manifest === null) {
			return '';
		}
		if ($type === 'package') {
			$name = (string) ($manifest->packagename ?? '');
			return $name !== '' ? 'pkg_' . $name : '';
		}

		$element = (string) ($manifest->element ?? '');

		// A component manifest may have no <element> (GDPR has none): Joomla's
		// ComponentAdapter then takes the <name>; either is cleaned to "cmd",
		// lowercased and prefixed (InstallerAdapter/ComponentAdapter::getElement).
		if ($type === 'component') {
			$element = strtolower(preg_replace('/[^A-Z0-9_.-]/i', '', $element !== '' ? $element : (string) ($manifest->name ?? '')));

			return $element === '' || str_starts_with($element, 'com_') ? $element : 'com_' . $element;
		}

		// Modules and plugins name their element on a <filename> or <folder>
		// inside <files> (module="mod_x" / plugin="x"), as Joomla's Module and
		// Plugin adapters read it; <element> is only a fallback.
		if ($type === 'module' || $type === 'plugin') {
			foreach ($manifest->files->children() ?? [] as $file) {
				$value = (string) ($file[$type] ?? '');

				if ($value !== '') {
					return strtolower(preg_replace('/[^A-Z0-9_.-]/i', '', $value));
				}
			}
		}

		return $element;
	}

	private function cleanup(?string $localZip, ?array $package, bool $downloaded): void
	{
		if ($localZip && $downloaded && is_file($localZip)) {
			@unlink($localZip);
		}
		if ($package && !empty($package['extractdir'])) {
			InstallerHelper::cleanupInstall($localZip ?: '', $package['extractdir']);
		}
	}

	/**
	 * Drains application message queue and returns concatenated error-type
	 * messages, so a failed install reports the actual Joomla error rather
	 * than just "Installer reported failure".
	 */
	private function drainErrorMessages(object $app): string
	{
		if (!method_exists($app, 'getMessageQueue')) {
			return '';
		}
		$messages = $app->getMessageQueue(true) ?? [];
		$errors   = [];
		foreach ($messages as $m) {
			$type = (string) ($m['type'] ?? '');
			if (in_array($type, ['error', 'warning'], true)) {
				$errors[] = (string) ($m['message'] ?? '');
			}
		}
		return implode(' | ', array_filter($errors));
	}
}
