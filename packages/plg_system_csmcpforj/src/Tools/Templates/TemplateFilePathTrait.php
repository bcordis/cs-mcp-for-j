<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Templates;

\defined('_JEXEC') or die;

use Joomla\CMS\User\User;

/**
 * Shared path-safety surface for the template-file tools.
 *
 * Template files can contain executable PHP — write access to one is
 * effectively RCE if the API token leaks or a tool argument is malformed.
 * The validation here is the single source of truth that every read/write
 * tool routes through. Each layer is intentionally strict-by-default; if
 * any one fails the tool aborts before touching disk.
 *
 *   1. Client must be 0 (site) or 1 (administrator).
 *   2. Template name must match the safe element pattern Joomla itself
 *      uses for template short names — lowercase alphanumeric + underscore
 *      + hyphen + optional dot suffix (e.g. cassiopeia, atum, my-template,
 *      cassiopeia.dark). No path characters, no spaces, no shell metas.
 *   3. Relative path must use forward slashes, must not contain `..`,
 *      must not begin with `/`. Empty path = root listing only (acceptable
 *      for list, rejected for read/write).
 *   4. Final resolved path (via realpath) must start with the canonical
 *      jail root. Catches symlink escapes that path-string checks miss.
 *   5. For write_template_file, the file extension must match the
 *      allowlist (CSS/JS/SCSS/JSON/images). PHP and other executables
 *      are denied in v1 — extending the allowlist is a deliberate
 *      future-version decision behind its own permission flag.
 */
trait TemplateFilePathTrait
{
	/** @var array<int, string> File extensions accepted by write_template_file in v1. */
	private const WRITE_ALLOWED_EXTENSIONS = [
		// text assets (the common case)
		'css', 'js', 'mjs', 'scss', 'sass', 'less',
		'json', 'map', 'svg', 'txt', 'md',
		// raster images (writable so an AI can replace e.g. a logo)
		'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico',
		// font assets
		'woff', 'woff2', 'ttf', 'otf', 'eot',
	];

	/**
	 * Resolve {client, template, path} to a canonical absolute path inside
	 * the template's media root. Throws \InvalidArgumentException on any
	 * validation failure. Returns the resolved path; caller is responsible
	 * for the actual filesystem operation.
	 *
	 * @param  int    $clientId    0 for site, 1 for administrator
	 * @param  string $template    Template short element name (e.g. 'cassiopeia')
	 * @param  string $relPath     Path within the template root, forward-slash separated
	 * @param  bool   $mustExist   If true, the resolved path must be an existing file
	 * @param  bool   $allowMissingForWrite If true, an absent target file is OK (write_*)
	 * @param  string|null $jailRoot Root chosen by selectTemplateRoot(); null = the media root
	 * @return string Canonical absolute path inside the jail
	 */
	protected function resolveTemplatePath(
		int $clientId,
		string $template,
		string $relPath,
		bool $mustExist,
		bool $allowMissingForWrite = false,
		?string $jailRoot = null
	): string {
		$template = $this->assertTemplateName($clientId, $template);

		$jailRoot ??= $this->templateJailRoot($clientId, $template);
		if (!is_dir($jailRoot)) {
			throw new \InvalidArgumentException(
				'Template not installed at this path: ' . $jailRoot
				. ' (the template exists in #__template_styles but has no media/templates/ folder).'
			);
		}

		$canonicalJail = realpath($jailRoot);
		if ($canonicalJail === false) {
			throw new \InvalidArgumentException('Template root could not be canonicalised: ' . $jailRoot);
		}

		$relPath = ltrim(str_replace('\\', '/', $relPath), '/');
		if ($relPath !== '' && (str_contains($relPath, '..') || str_contains($relPath, "\0"))) {
			throw new \InvalidArgumentException('path must not contain ".." or null bytes.');
		}

		$targetAbsolute = $relPath === ''
			? $canonicalJail
			: $canonicalJail . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);

		// realpath() returns false for paths that don't exist. For writes we
		// allow the target file to be absent (it'll be created), but the
		// PARENT directory must exist and must canonicalise inside the jail.
		$resolved = realpath($targetAbsolute);
		if ($resolved === false) {
			if (!$allowMissingForWrite) {
				throw new \InvalidArgumentException('path does not exist: ' . $relPath);
			}
			// Validate the parent directory's realpath instead.
			$parent = dirname($targetAbsolute);
			$resolvedParent = realpath($parent);
			if ($resolvedParent === false) {
				throw new \InvalidArgumentException(
					'parent directory for new file does not exist: ' . dirname($relPath)
				);
			}
			if (!$this->isInsideJail($resolvedParent, $canonicalJail)) {
				throw new \InvalidArgumentException('path escapes the template jail.');
			}
			// Recompose target from the canonicalised parent + the original basename.
			return $resolvedParent . DIRECTORY_SEPARATOR . basename($targetAbsolute);
		}

		if (!$this->isInsideJail($resolved, $canonicalJail)) {
			throw new \InvalidArgumentException(
				'path escapes the template jail (symlink or similar). resolved='
				. $resolved . ' jail=' . $canonicalJail
			);
		}

		if ($mustExist && !is_file($resolved)) {
			throw new \InvalidArgumentException('path is not a file: ' . $relPath);
		}

		return $resolved;
	}

	/**
	 * Refuse writes whose file extension isn't on the v1 allowlist. PHP and
	 * other executable types are intentionally absent — adding them needs a
	 * separate explicit permission flag (deferred to a later release).
	 */
	protected function assertWritableExtension(string $absolutePath): void
	{
		$ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
		if ($ext === '') {
			throw new \InvalidArgumentException(
				'path has no file extension; only allowlisted extensions can be written. '
				. 'Allowed: ' . implode(', ', self::WRITE_ALLOWED_EXTENSIONS)
			);
		}
		if (!in_array($ext, self::WRITE_ALLOWED_EXTENSIONS, true)) {
			throw new \InvalidArgumentException(
				'extension .' . $ext . ' is not on the writable allowlist. '
				. 'Allowed: ' . implode(', ', self::WRITE_ALLOWED_EXTENSIONS) . '. '
				. 'Editing .php files is intentionally not supported in this version — '
				. 'use the Joomla admin Template Files editor for PHP overrides.'
			);
		}

		// "x.php.css": some Apache setups (AddHandler) run a file as PHP when any
		// of its extensions is a PHP one, not only the last.
		$parts = array_slice(explode('.', strtolower(basename($absolutePath))), 1, -1);
		foreach ($parts as $part) {
			if (preg_match('/^(php\d*|phtml|phar|pht|phps|shtml|cgi|pl|asp|aspx|jsp)$/', $part) === 1) {
				throw new \InvalidArgumentException('file names with .' . $part . ' inside them are refused (some servers would run them as code).');
			}
		}
	}

	/** File types that run as script in a browser, so only a Super User may write them (see assertMayWrite()). */
	private const SCRIPT_EXTENSIONS = ['js', 'mjs', 'svg', 'json'];

	/**
	 * Who may write what (release-gate review, 2.15.0). Joomla itself lets only
	 * Super Users edit template files. MCP for J lets other users with Write
	 * change a site template's styles, images and fonts, but not:
	 *   - any file of an administrator template: its script and styles run in
	 *     every admin session, Super Users' included;
	 *   - script-type files (.js, .mjs, .svg, .json) of a site template: they run
	 *     on the site's own origin, where a Super User's admin session lives too.
	 */
	protected function assertMayWrite(int $clientId, string $absolutePath, User $actor): void
	{
		if ($this->isTemplateSuperUser($actor)) {
			return;
		}

		// #45: the same Templates rights as editing a style (Access
		// Administration Interface + Edit on Templates). Without them MCP
		// Write alone let any account change a site template's CSS.
		if (!$actor->authorise('core.manage', 'com_templates') || !$actor->authorise('core.edit', 'com_templates')) {
			throw new \InvalidArgumentException(
				'Permission denied: changing a template\'s files needs Joomla\'s Access Administration Interface and '
				. 'Edit permissions on Templates (Joomla itself lets only Super Users edit template files).'
			);
		}

		if ($clientId === 1) {
			throw new \InvalidArgumentException(
				'Only a Super User can change an administrator template\'s files: they run in every admin session. '
				. 'Joomla itself lets only Super Users edit template files.'
			);
		}

		$ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
		if (in_array($ext, self::SCRIPT_EXTENSIONS, true)) {
			throw new \InvalidArgumentException(
				'Only a Super User can write .' . $ext . ' files in a template: they can run as script on the site. '
				. 'Styles (.css, .scss, .less), images and fonts can be written with MCP for J\'s Write permission.'
			);
		}
	}

	/** Reading or listing a template's files: whoever may open the Templates screen (#45). */
	private function assertMayRead(User $actor): void
	{
		if (!$actor->authorise('core.manage', 'com_templates')) {
			throw new \InvalidArgumentException('Permission denied: seeing a template\'s files needs Joomla\'s Access Administration Interface permission on Templates.');
		}
	}

	private function isTemplateSuperUser(User $actor): bool
	{
		return !$actor->guest && (int) $actor->id > 0 && $actor->authorise('core.admin');
	}

	private function templateJailRoot(int $clientId, string $template): string
	{
		$client = $clientId === 1 ? 'administrator' : 'site';
		return JPATH_ROOT . '/media/templates/' . $client . '/' . $template;
	}

	/** The template's own folder: templates/<name> or administrator/templates/<name>. */
	private function templateFolderRoot(int $clientId, string $template): string
	{
		return ($clientId === 1 ? JPATH_ADMINISTRATOR : JPATH_SITE) . '/templates/' . $template;
	}

	/**
	 * Validate client + template name (layers 1 and 2 above) before any path is built.
	 * Returns the trimmed name.
	 */
	protected function assertTemplateName(int $clientId, string $template): string
	{
		if ($clientId !== 0 && $clientId !== 1) {
			throw new \InvalidArgumentException('client_id must be 0 (site) or 1 (administrator).');
		}

		$template = trim($template);
		if ($template === '' || preg_match('/^[a-z0-9_][a-z0-9._-]*$/', $template) !== 1) {
			throw new \InvalidArgumentException(
				'template must be a valid template element name (lowercase alphanumeric, '
				. 'underscore, hyphen, dot; no path separators).'
			);
		}

		return $template;
	}

	/** Schema entry for the optional "location" argument, shared by the three file tools. */
	protected function locationSchema(): array
	{
		return [
			'type'        => 'string',
			'enum'        => ['auto', 'media', 'template'],
			'description' => 'Optional. Which folder to use. "media" = media/templates/<client>/<template>/ '
				. '(Joomla 4+ templates such as Cassiopeia). "template" = the template\'s own folder, '
				. 'templates/<template>/ (or administrator/templates/<template>/), where older-style '
				. 'templates (e.g. Helix) keep their CSS, JS, images and layout files; Super Users only. '
				. '"auto" (default) = media when that folder exists, otherwise the template folder.',
		];
	}

	/**
	 * Pick the root folder the tool works in, from the "location" argument.
	 *
	 * The template's own folder holds PHP (index.php, layouts, overrides), and Joomla
	 * itself lets only Super Users browse or edit template files (TemplateController::
	 * allowEdit() checks core.admin), so that folder is for Super Users only. The media
	 * folder keeps the existing use/write rule.
	 *
	 * @return array{root: string, label: string, location: string}
	 */
	protected function selectTemplateRoot(int $clientId, string $template, array $arguments, User $actor): array
	{
		$template = $this->assertTemplateName($clientId, $template);
		$location = strtolower(trim((string) ($arguments['location'] ?? 'auto')));
		if (!in_array($location, ['auto', 'media', 'template'], true)) {
			throw new \InvalidArgumentException('location must be "auto", "media" or "template".');
		}

		$client = $clientId === 1 ? 'administrator' : 'site';
		$media  = $this->templateJailRoot($clientId, $template);

		if ($location === 'auto') {
			$location = (is_dir($media) || !is_dir($this->templateFolderRoot($clientId, $template))) ? 'media' : 'template';
		}

		if ($location === 'media') {
			if (!is_dir($media) && is_dir($this->templateFolderRoot($clientId, $template))) {
				throw new \InvalidArgumentException(
					'This template has no media/templates/' . $client . '/' . $template . '/ folder. It is an '
					. 'older-style template that keeps its files in ' . ($clientId === 1 ? 'administrator/' : '')
					. 'templates/' . $template . '/: call again with location "template" (Super Users only).'
				);
			}

			return ['root' => $media, 'label' => 'media/templates/' . $client . '/' . $template, 'location' => 'media'];
		}

		if (!$this->isTemplateSuperUser($actor)) {
			throw new \InvalidArgumentException(
				'Only a Super User can use the template\'s own folder (' . ($clientId === 1 ? 'administrator/' : '')
				. 'templates/' . $template . '/). It holds the template\'s PHP files, and Joomla itself lets only '
				. 'Super Users browse and edit template files (System → Site Templates). Files under '
				. 'media/templates/ follow the normal MCP for J permissions.'
			);
		}

		$folder = $this->templateFolderRoot($clientId, $template);
		if (!is_dir($folder)) {
			throw new \InvalidArgumentException('Template folder not found: ' . ($clientId === 1 ? 'administrator/' : '') . 'templates/' . $template);
		}

		return [
			'root'     => $folder,
			'label'    => ($clientId === 1 ? 'administrator/' : '') . 'templates/' . $template,
			'location' => 'template',
		];
	}

	private function isInsideJail(string $resolved, string $canonicalJail): bool
	{
		// Normalize both to canonical form + ensure jail ends with separator
		// so a sibling directory like /var/www/cassiopeia-evil/ can't pass
		// the str_starts_with check against /var/www/cassiopeia/.
		$jailWithSep = rtrim($canonicalJail, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
		return $resolved === $canonicalJail || str_starts_with($resolved, $jailWithSep);
	}

	/**
	 * Pull client_id from arguments accepting 0/1 or "site"/"administrator".
	 * Defaults to 0 (site) since that's the 95% case.
	 */
	protected function parseClientId(array $arguments): int
	{
		$raw = $arguments['client'] ?? $arguments['client_id'] ?? 'site';
		if (is_int($raw)) {
			return $raw === 1 ? 1 : 0;
		}
		$lower = strtolower(trim((string) $raw));
		if ($lower === '1' || $lower === 'administrator' || $lower === 'admin') {
			return 1;
		}
		return 0;
	}
}
