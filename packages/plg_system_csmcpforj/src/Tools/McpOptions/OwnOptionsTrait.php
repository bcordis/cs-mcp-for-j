<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\McpOptions;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\OwnOptions;
use Joomla\CMS\User\User;

/**
 * Shared by get_mcp_for_j_options and set_mcp_for_j_options. Expects an
 * AbstractTool ($this->db).
 */
trait OwnOptionsTrait
{
	/**
	 * Joomla's own rule for the Options screen: core.options on the
	 * component (core.admin passes too). Null when allowed.
	 */
	private function optionsRightMissing(User $actor): ?string
	{
		if ($actor->authorise('core.admin') || $actor->authorise('core.options', 'com_csmcpforj')) {
			return null;
		}

		return 'This needs the same right as MCP for J\'s Options screen in the Joomla admin '
			. '("Configure ACL & Options" on MCP for J, or Super User).';
	}

	/**
	 * MCP for J's params straight from #__extensions (ComponentHelper's copy
	 * can be stale within a request).
	 *
	 * @return array<string,mixed>
	 */
	private function storedParams(): array
	{
		$raw = $this->db->setQuery(
			$this->db->getQuery(true)
				->select($this->db->quoteName('params'))
				->from($this->db->quoteName('#__extensions'))
				->where($this->db->quoteName('type') . ' = ' . $this->db->quote('component'))
				->where($this->db->quoteName('element') . ' = ' . $this->db->quote('com_csmcpforj'))
		)->loadResult();

		$params = json_decode((string) $raw, true);

		return \is_array($params) ? $params : [];
	}

	/**
	 * The allowed settings only, with value, default and what may be set.
	 *
	 * @param  array<string,mixed> $stored
	 * @return array<int,array<string,mixed>>
	 */
	private function describeSettings(array $stored): array
	{
		$settings = [];

		foreach (OwnOptions::ALLOWED as $name => $spec) {
			$entry = [
				'name'    => $name,
				'label'   => $spec['label'],
				'value'   => OwnOptions::current($name, $stored),
				'default' => $spec['default'],
			];

			if ($spec['type'] === 'choice') {
				$entry['allowed'] = OwnOptions::aiValues($name);
			} else {
				$entry['min'] = OwnOptions::aiMin($name);
				$entry['max'] = $spec['max'];
			}

			$settings[] = $entry;
		}

		return $settings;
	}
}
