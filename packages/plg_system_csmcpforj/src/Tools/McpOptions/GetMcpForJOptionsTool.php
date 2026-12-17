<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\McpOptions;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

/**
 * Shows the MCP for J settings an AI app may change with
 * set_mcp_for_j_options, and only those (OwnOptions::ALLOWED). Every other
 * MCP for J setting stays unreadable over MCP, as before (GitHub #44).
 */
final class GetMcpForJOptionsTool extends AbstractTool
{
	use OwnOptionsTrait;

	public function getName(): string { return 'get_mcp_for_j_options'; }

	public function getDescription(): string
	{
		return 'Show the MCP for J settings an AI app may change with set_mcp_for_j_options: the tool list '
			. 'size per AI app, how uploaded images are processed, the add-on catalog cache and the '
			. 'Dashboard\'s hover-to-reveal delays. Gives each setting\'s current value, default and allowed '
			. 'values. No other MCP for J settings are available over MCP. Needs the same right as MCP for '
			. 'J\'s Options screen (Configure ACL & Options, or Super User).';
	}

	public function getInputSchema(): array
	{
		return [
			'type'                 => 'object',
			'properties'           => new \stdClass(),
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		if (($refusal = $this->optionsRightMissing($actor)) !== null) {
			return ToolResult::error($refusal);
		}

		return ToolResult::json([
			'settings' => $this->describeSettings($this->storedParams()),
			'note'     => 'Change any of these with set_mcp_for_j_options. All other MCP for J settings are '
				. 'changed by an administrator in Components > MCP for J > Options.',
		]);
	}
}
