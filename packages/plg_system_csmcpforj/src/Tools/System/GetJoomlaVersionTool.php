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
use Joomla\CMS\User\User;
use Joomla\CMS\Version;

final class GetJoomlaVersionTool extends AbstractTool
{
	public function getName(): string { return 'get_joomla_version'; }

	public function getDescription(): string
	{
		return 'Returns the running Joomla version, codename, release/dev statuses, and, '
			. 'for Super Users, the PHP version it is running on.';
	}

	public function getInputSchema(): array
	{
		return ['type' => 'object', 'properties' => [], 'additionalProperties' => false];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$v = new Version();
		$info = [
			'short_version' => $v->getShortVersion(),
			'long_version'  => $v->getLongVersion(),
			'is_in_dev'     => $v->isInDevelopmentState(),
			'codename'      => Version::CODENAME,
			'mcp_extension' => 'cs-mcp-for-j ' . \Cybersalt\Component\Csmcpforj\Administrator\MCP\Server::serverVersion(),
		];

		// The PHP version is on System Information, which only Super Users can open.
		if ($actor->authorise('core.admin')) {
			$info['php_version'] = PHP_VERSION;
		}

		return ToolResult::json($info);
	}
}
