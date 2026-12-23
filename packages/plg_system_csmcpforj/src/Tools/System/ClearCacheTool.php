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
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\Cache\Cache;
use Joomla\CMS\Event\Cache\AfterPurgeEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;

/**
 * Clears the cache the way System → Clear Cache does (com_cache CacheModel:
 * Cache::getInstance() with the site's cache handler, getAll(), clean($group),
 * then onAfterPurge).
 *
 * #43 / #46: earlier versions used Factory::getCache($group, ''), whose cache
 * folder is the API application's JPATH_CACHE, and found groups by listing
 * folders. So the page cache and any site cache outside that folder were
 * skipped while the tool answered ok. Now every cache folder the site can
 * use is cleaned: the configured cache_path, /cache (older sites, and some
 * extensions) and administrator/cache (where Joomla 5 and 6 keep the site's
 * cache too). A non-file handler (Redis, Memcached, APCu) is shared by both
 * clients, so it is cleaned once.
 */
final class ClearCacheTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'clear_cache'; }

	public function getDescription(): string
	{
		return 'Clear Joomla cache, like System → Clear Cache → Delete All. Optional: group '
			. '(e.g. "com_content", "page", "_system") and/or client_id (0=site, 1=admin). With no '
			. 'group, every cache group is cleared, including the page cache (System - Page Cache) '
			. 'and every cache folder the site uses. Returns each group cleared as "group@folder", '
			. 'and the folders and handler it used.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'group'     => ['type' => 'string', 'description' => 'Single cache group to clear. Omit for all groups.'],
				'client_id' => ['type' => 'integer', 'enum' => [0, 1], 'description' => 'Default: both. 0 = the site\'s cache (on Joomla 5 and 6 that includes administrator/cache, where the site\'s cache lives), 1 = administrator/cache only.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		// #45: System → Clear Cache needs Access Administration Interface on
		// Cache (com_cache's dispatcher; Joomla gives it to Administrators).
		$this->requireCoreAction($actor, 'core.manage', 'com_cache', 'clear the cache');

		$group    = trim((string) ($arguments['group'] ?? ''));
		$clientId = array_key_exists('client_id', $arguments) ? (int) $arguments['client_id'] : null;

		if ($group !== '' && preg_match('/^[A-Za-z0-9_.-]+$/', $group) !== 1) {
			return ToolResult::error('group must be a cache group name such as "com_content" or "page".');
		}

		$app     = Factory::getApplication();
		$handler = (string) $app->get('cache_handler', 'file') ?: 'file';

		$cleared = [];
		$failed  = [];
		$folders = [];

		foreach ($this->cacheFolders($clientId) as $label => $folder) {
			$folders[] = $label;
			$this->cleanStore('file', $folder, $label, $group, $actor, $cleared, $failed);
		}

		if ($handler !== 'file') {
			$folders[] = $handler;
			$this->cleanStore($handler, (string) $app->get('cache_path', JPATH_CACHE), $handler, $group, $actor, $cleared, $failed);
		}

		// What Clear Cache fires, so page-cache / CDN plugins (LiteSpeed etc.) purge too.
		if (class_exists(AfterPurgeEvent::class)) {
			try {
				$app->getDispatcher()->dispatch('onAfterPurge', new AfterPurgeEvent('onAfterPurge', $group !== '' ? ['subject' => $group] : []));
			} catch (\Throwable $e) {
				$failed[] = 'onAfterPurge: ' . $this->exceptionTextForClient($e, $actor);
			}
		}

		$result = ['ok' => $failed === [], 'cleared' => $cleared, 'folders' => $folders, 'handler' => $handler];
		if ($cleared === []) {
			$result['note'] = $group !== '' ? 'No cache group "' . $group . '" was found; nothing to clear.' : 'The cache was already empty.';
		}
		if ($failed !== []) {
			$result['failed'] = $failed;
		}

		return ToolResult::json($result);
	}

	/**
	 * The existing cache folders for the client(s), keyed by a label relative to
	 * the site root, with duplicates (same real path) removed.
	 *
	 * @return array<string,string>
	 */
	private function cacheFolders(?int $clientId): array
	{
		$candidates = [];

		if ($clientId === null || $clientId === 0) {
			$configured = trim((string) Factory::getApplication()->get('cache_path', ''));
			if ($configured !== '') {
				$candidates[] = $configured;
			}
			$candidates[] = JPATH_SITE . '/cache';
		}

		// Joomla 5 and 6 keep the site's cache in administrator/cache as well.
		$candidates[] = JPATH_ADMINISTRATOR . '/cache';

		$folders = [];
		$seen    = [];
		$root    = rtrim(str_replace('\\', '/', (string) realpath(JPATH_ROOT)), '/') . '/';

		foreach ($candidates as $path) {
			$real = realpath($path);
			if ($real === false || !is_dir($real) || isset($seen[$real])) {
				continue;
			}
			$seen[$real] = true;

			$norm  = str_replace('\\', '/', $real);
			$label = str_starts_with($norm, $root) ? substr($norm, strlen($root)) : basename($norm);

			$folders[$label] = $real;
		}

		return $folders;
	}

	/**
	 * Clean one cache store (a file folder or the shared handler): every group
	 * it holds, or just $group.
	 */
	private function cleanStore(string $storage, string $cachebase, string $label, string $group, User $actor, array &$cleared, array &$failed): void
	{
		try {
			$cache = Cache::getInstance('', [
				'defaultgroup' => '',
				'storage'      => $storage,
				'caching'      => true,
				'cachebase'    => $cachebase,
			]);

			$groups = [];
			foreach ((array) ($cache->getAll() ?: []) as $item) {
				$name = is_object($item) ? (string) ($item->group ?? '') : (string) $item;
				if ($name !== '') {
					$groups[] = $name;
				}
			}

			if ($group !== '') {
				$groups = in_array($group, $groups, true) ? [$group] : [];
			}

			foreach ($groups as $name) {
				if ($cache->clean($name)) {
					$cleared[] = $name . '@' . $label;
				} else {
					$failed[] = $name . '@' . $label;
				}
			}
		} catch (\Throwable $e) {
			$failed[] = $label . ': ' . $this->exceptionTextForClient($e, $actor);
		}
	}
}
