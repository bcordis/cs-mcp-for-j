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
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;

/**
 * Surface a curated subset of site configuration. Deliberately omits secrets:
 * no DB password, no SMTP password, no secret/sef tokens, no captcha keys.
 */
final class GetSiteInfoTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'get_site_info'; }

	public function getDescription(): string
	{
		return 'Returns site name, base URL, locale, timezone, SEF flag and basic counts (articles, users, '
			. 'modules, plugins; each for accounts that can open that screen). Super Users also get the '
			. 'mailer-from settings, debug, default editor and cache. Passwords and keys are NEVER returned.';
	}

	public function getInputSchema(): array
	{
		return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$config = Factory::getApplication()->getConfig();

		$counts = [
			'articles' => (int) $this->scalar('SELECT COUNT(*) FROM #__content'),
			'users'    => (int) $this->scalar('SELECT COUNT(*) FROM #__users'),
			'modules'  => (int) $this->scalar('SELECT COUNT(*) FROM #__modules'),
			'plugins_enabled' => (int) $this->scalar(
				"SELECT COUNT(*) FROM #__extensions WHERE type = 'plugin' AND enabled = 1"
			),
		];

		$info = [
			'site_name'    => (string) $config->get('sitename', ''),
			'base_url'     => rtrim(Uri::root(), '/'),
			'locale'       => (string) $config->get('language', ''),
			'timezone'     => (string) $config->get('offset', 'UTC'),
			'mailfrom'     => (string) $config->get('mailfrom', ''),
			'fromname'     => (string) $config->get('fromname', ''),
			'mailer'       => (string) $config->get('mailer', ''),
			'sef'          => (bool) $config->get('sef', false),
			'sef_rewrite'  => (bool) $config->get('sef_rewrite', false),
			'debug'        => (bool) $config->get('debug', false),
			'editor'       => (string) $config->get('editor', ''),
			'cache_enabled' => (bool) $config->get('caching', 0),
			'counts'       => $counts,
		];

		// Joomla shows these in Global Configuration, which only Super Users can open.
		if (!$actor->authorise('core.admin')) {
			$info = array_diff_key($info, array_flip(['mailfrom', 'fromname', 'mailer', 'debug', 'editor', 'cache_enabled']));
		}

		// Each count is on its own admin screen.
		$screens        = ['articles' => 'com_content', 'users' => 'com_users', 'modules' => 'com_modules', 'plugins_enabled' => 'com_plugins'];
		$info['counts'] = array_filter($counts, fn (string $key): bool => $this->coreScreenAllowed($actor, $screens[$key]), ARRAY_FILTER_USE_KEY);

		if ($info['counts'] === []) {
			unset($info['counts']);
		}

		return ToolResult::json($info);
	}

	private function scalar(string $sql): mixed
	{
		return $this->db->setQuery($sql)->loadResult();
	}
}
