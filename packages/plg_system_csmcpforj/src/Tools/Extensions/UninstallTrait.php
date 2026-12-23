<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\Security\PrivilegeGuard;
use Joomla\CMS\Extension\ExtensionHelper;
use Joomla\Database\ParameterType;

/**
 * Shared by check_extension_uninstall (the dry run, always available) and
 * uninstall_extension (restricted, #9 / #10): which rows are meant, what
 * removing them would take with them, and what must never be removed.
 *
 * A product is often several extensions (Smart Slider 3: component, library,
 * module, two plugins), so both take a list and work in a safe order:
 * plugins, modules, templates, components, then libraries and the rest; a
 * package goes on its own, as Joomla removes its children with it.
 */
trait UninstallTrait
{
	private static array $unOrder = ['plugin' => 1, 'module' => 2, 'template' => 3, 'component' => 4, 'file' => 5, 'library' => 6, 'language' => 7, 'package' => 8];

	/** MCP for J itself: removing it over MCP would cut the connection mid-call. */
	private static array $unSelf = ['package||pkg_csmcpforj', 'component||com_csmcpforj', 'plugin|system|csmcpforj',
		'plugin|webservices|csmcpforj', 'plugin|api-authentication|csmcpforj'];

	private function unSchemaTargets(): array
	{
		return [
			'extension_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 50, 'description' => 'Rows from list_extensions.'],
			'elements'      => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 50,
				'description' => 'Or by element, e.g. ["mod_darkmodeswitch"] or ["com_smartslider3", "smartslider3"]: every extension with that element.'],
		];
	}

	/** @return array<int, array<string, mixed>> The rows, in the order they would be removed. */
	private function unResolve(array $arguments): array
	{
		$db  = $this->db;
		$ids = array_values(array_filter(array_map('intval', (array) ($arguments['extension_ids'] ?? []))));
		$els = array_values(array_filter(array_map(static fn ($e): string => trim((string) $e), (array) ($arguments['elements'] ?? []))));

		if ($ids === [] && $els === []) {
			throw new McpException(-32602, 'Pass extension_ids or elements.');
		}

		$query = $db->getQuery(true)->select('*')->from($db->quoteName('#__extensions'));
		$where = [];

		if ($ids !== []) {
			$where[] = $db->quoteName('extension_id') . ' IN (' . implode(',', $ids) . ')';
		}

		if ($els !== []) {
			$where[] = $db->quoteName('element') . ' IN (' . implode(',', array_map([$db, 'quote'], $els)) . ')';
		}

		$rows = $db->setQuery($query->where('(' . implode(' OR ', $where) . ')'))->loadAssocList();

		usort($rows, static fn (array $a, array $b): int => (self::$unOrder[$a['type']] ?? 9) <=> (self::$unOrder[$b['type']] ?? 9));

		return $rows;
	}

	/** Why a row must not be removed, or null. */
	private function unRefusal(array $row): ?string
	{
		$key = $row['type'] . '|' . ($row['type'] === 'plugin' ? $row['folder'] : '') . '|' . $row['element'];

		if (in_array($key, self::$unSelf, true)) {
			return 'it is MCP for J itself; uninstall it in Extensions → Manage';
		}

		if (!empty($row['protected']) || !empty($row['locked'])) {
			return 'Joomla marks it protected or locked (part of Joomla itself)';
		}

		if (ExtensionHelper::checkIfCoreExtension((string) $row['type'], (string) $row['element'], (int) $row['client_id'], (string) $row['folder'])) {
			return 'it is part of Joomla itself';
		}

		// Sign-in, two-factor and action log plugins are not switched off
		// through MCP (PrivilegeGuard), so they are not removed either; nor is
		// a package that carries one.
		$keep = PrivilegeGuard::uninstallRefusal((string) $row['type'], (string) $row['folder'], (string) $row['element']);

		if ($keep !== null) {
			return $keep;
		}

		if ($row['type'] === 'package') {
			$db       = $this->db;
			$children = $db->setQuery($db->getQuery(true)->select($db->quoteName(['folder', 'element']))->from($db->quoteName('#__extensions'))
				->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
				->where($db->quoteName('package_id') . ' = ' . (int) $row['extension_id']))->loadAssocList() ?: [];

			// Joomla removes a package's children by its manifest's file list, so a
			// plugin row whose package_id was never set counts too.
			$manifest = (defined('JPATH_MANIFESTS') ? JPATH_MANIFESTS : JPATH_ADMINISTRATOR . '/manifests') . '/packages/' . basename((string) $row['element']) . '.xml';
			$xml      = is_file($manifest) ? @simplexml_load_file($manifest, 'SimpleXMLElement', LIBXML_NONET) : false;

			foreach ($xml instanceof \SimpleXMLElement ? ($xml->xpath('//files/file[@type="plugin"]') ?: []) : [] as $file) {
				$group = (string) $file['group'];
				$id    = (string) $file['id'];
				$id    = preg_replace('/^plg_' . preg_quote($group, '/') . '_/i', '', $id) ?? $id;
				$children[] = ['folder' => $group, 'element' => $id];
			}

			foreach ($children as $child) {
				$keep = PrivilegeGuard::uninstallRefusal('plugin', (string) $child['folder'], (string) $child['element']);

				if ($keep !== null) {
					return 'the package includes plugin ' . $child['folder'] . '/' . $child['element'] . ', and ' . $keep;
				}
			}
		}

		if ($row['type'] === 'template') {
			$db      = $this->db;
			$default = (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__template_styles'))
				->where($db->quoteName('template') . ' = :t')->where($db->quoteName('client_id') . ' = :c')->where($db->quoteName('home') . ' != ' . $db->quote('0'))
				->bind(':t', $row['element'])->bind(':c', $row['client_id'], ParameterType::INTEGER))->loadResult();

			if ($default > 0) {
				return 'it is a default template; make another template the default first';
			}
		}

		return null;
	}

	/** What removing the row would take with it, as the dry run reports it. */
	private function unImpact(array $row): array
	{
		$db  = $this->db;
		$out = [
			'extension_id' => (int) $row['extension_id'],
			'type'         => (string) $row['type'],
			'element'      => (string) $row['element'],
			'folder'       => (string) $row['folder'],
			'client'       => (int) $row['client_id'] === 1 ? 'administrator' : 'site',
			'name'         => (string) $row['name'],
			'version'      => (string) (json_decode((string) $row['manifest_cache'], true)['version'] ?? ''),
			'enabled'      => (bool) $row['enabled'],
		];

		if ((int) $row['package_id'] > 0) {
			$out['in_package'] = (string) $db->setQuery($db->getQuery(true)->select($db->quoteName('element'))->from($db->quoteName('#__extensions'))
				->where($db->quoteName('extension_id') . ' = ' . (int) $row['package_id']))->loadResult();
		}

		$shortcodes = [];

		if ($row['type'] === 'module') {
			$modules = $db->setQuery($db->getQuery(true)->select($db->quoteName(['id', 'title', 'position', 'published']))->from($db->quoteName('#__modules'))
				->where($db->quoteName('module') . ' = :m')->where($db->quoteName('client_id') . ' = :c')
				->bind(':m', $row['element'])->bind(':c', $row['client_id'], ParameterType::INTEGER))->loadAssocList();
			$out['module_instances'] = array_map(static fn (array $m): array => $m + ['status' => ['1' => 'published', '0' => 'unpublished', '-2' => 'trashed'][(string) $m['published']] ?? $m['published']], $modules);

			$shortcodes[] = '{loadmodule ' . substr((string) $row['element'], 4);

			foreach ($modules as $m) {
				$shortcodes[] = '{loadmoduleid ' . (int) $m['id'] . '}';
			}
		}

		if ($row['type'] === 'component') {
			$link = 'index.php?option=' . $row['element'] . '%';
			$out['menu_items'] = (int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__menu'))
				->where($db->quoteName('link') . ' LIKE :l')->where($db->quoteName('published') . ' != -2')->where($db->quoteName('client_id') . ' = 0')
				->bind(':l', $link))->loadResult();
		}

		if ($row['type'] === 'plugin' && $row['folder'] === 'content') {
			$shortcodes[] = '{' . $row['element'];
		}

		if ($shortcodes !== []) {
			$out['articles_with_shortcode'] = $this->unArticles($shortcodes);
		}

		$refusal = $this->unRefusal($row);

		if ($refusal !== null) {
			$out['refused'] = $refusal;
		}

		return $out;
	}

	/** Articles (not trashed) whose text contains one of the shortcodes. */
	private function unArticles(array $shortcodes): array
	{
		$db    = $this->db;
		$query = $db->getQuery(true)->select($db->quoteName(['id', 'title', 'state']))->from($db->quoteName('#__content'))
			->where($db->quoteName('state') . ' != -2');
		$or    = [];

		foreach (array_values($shortcodes) as $i => $code) {
			$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $code) . '%';
			$or[] = $db->quoteName('introtext') . ' LIKE ' . $db->quote($like) . ' OR ' . $db->quoteName('fulltext') . ' LIKE ' . $db->quote($like);
		}

		return $db->setQuery($query->where('(' . implode(' OR ', $or) . ')'), 0, 50)->loadAssocList();
	}
}
