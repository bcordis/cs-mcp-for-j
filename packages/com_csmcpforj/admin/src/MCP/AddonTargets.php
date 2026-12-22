<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP;

\defined('_JEXEC') or die;

/**
 * Leaves out an add-on's tools when the extension it is for isn't installed
 * or is switched off (#75, since 2.17.0). Add-ons register their tools
 * whatever is installed and only check when a tool runs, so on mcpfree MCP
 * for VirtueMart listed 48 tools without VirtueMart. Those tools could never
 * work, and they make the list bigger for every app.
 *
 * Done here, from the add-on catalog's target_extension, so no add-on needs
 * a new version. Only Cybersalt add-ons in the catalog are checked, and only
 * component, plugin and package targets: a template add-on (VMT/ET, YOOtheme)
 * is for a family of templates, and an add-on we don't know is left alone.
 */
final class AddonTargets
{
	private const CHECKED_TYPES = ['component', 'plugin', 'package'];

	/**
	 * Targets by add-on plugin element, from the first catalog file that
	 * reads: the cached catalog, then the one bundled with the component.
	 * Never fetched from cybersalt.com here: this runs on every MCP request.
	 *
	 * @param array<int, string> $files
	 * @return array<string, array{type: string, folder: string, element: string, name: string, addon: string}>
	 */
	public static function fromCatalogFiles(array $files): array
	{
		foreach ($files as $file) {
			$data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

			if (is_array($data) && is_array($data['addons'] ?? null)) {
				return self::fromCatalog($data['addons']);
			}
		}

		return [];
	}

	/** @return array<string, array{type: string, folder: string, element: string, name: string, addon: string}> */
	public static function fromCatalog(array $addons): array
	{
		$out = [];

		foreach ($addons as $addon) {
			$target  = is_array($addon['target_extension'] ?? null) ? $addon['target_extension'] : [];
			$element = strtolower((string) ($addon['addon_extension']['element'] ?? ''));
			$type    = strtolower((string) ($target['type'] ?? ''));

			if ($element === '' || !in_array($type, self::CHECKED_TYPES, true) || (string) ($target['element'] ?? '') === '') {
				continue;
			}

			// Convert Forms Pro is listed by its package; its tools come from the plugin.
			$element = (string) preg_replace('/^pkg_/', '', $element);

			$out[$element] = [
				'type'    => $type,
				'folder'  => $type === 'plugin' ? strtolower((string) ($target['folder'] ?? '')) : '',
				'element' => strtolower((string) $target['element']),
				'name'    => (string) ($target['display_name'] ?? $target['element']),
				'addon'   => (string) ($addon['name'] ?? $element),
			];
		}

		return $out;
	}

	/**
	 * The add-on plugin a tool class comes from: the element in its namespace
	 * (Cybersalt\Plugin\System\Csmcpforjvirtuemart\… → csmcpforjvirtuemart).
	 */
	public static function addonElement(string $class): ?string
	{
		return preg_match('/^Cybersalt\\\\Plugin\\\\System\\\\(Csmcpforj[A-Za-z0-9_]+)\\\\/', $class, $m)
			? strtolower($m[1])
			: null;
	}

	/** "type|folder|element", the key $present uses. */
	public static function key(array $target): string
	{
		return $target['type'] . '|' . $target['folder'] . '|' . $target['element'];
	}

	/**
	 * Is this target among the installed, enabled extensions? A plugin entry
	 * whose catalog record has no folder matches an installed plugin of that
	 * name in any folder: a gap in the catalog must not cost a site the tools
	 * of an extension it has.
	 *
	 * @param array<string, bool> $present
	 */
	private static function isPresent(array $target, array $present): bool
	{
		if (isset($present[self::key($target)])) {
			return true;
		}

		if ($target['type'] !== 'plugin' || $target['folder'] !== '') {
			return false;
		}

		foreach (array_keys($present) as $key) {
			if (preg_match('/^plugin\|[^|]*\|(.+)$/', (string) $key, $m) && $m[1] === $target['element']) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Add-ons whose target is missing, with the tools they registered.
	 * $present holds the key() of every installed, enabled target.
	 *
	 * @param array<string, ToolInterface> $tools
	 * @param array<string, array>         $targets From fromCatalog()
	 * @param array<string, bool>          $present
	 * @return array<string, array{target: array, tools: array<int, string>}>
	 */
	public static function missing(array $tools, array $targets, array $present): array
	{
		$out = [];

		foreach ($tools as $name => $tool) {
			$addon = self::addonElement(get_class($tool));

			if ($addon === null || !isset($targets[$addon]) || self::isPresent($targets[$addon], $present)) {
				continue;
			}

			$out[$addon]['target']  = $targets[$addon];
			$out[$addon]['tools'][] = (string) $name;
		}

		return $out;
	}
}
