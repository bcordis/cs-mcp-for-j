<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Fields;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\ReadAccessTrait;
use Joomla\CMS\User\User;

final class GetFieldGroupTool extends AbstractTool
{
	use ReadAccessTrait;

	public function getName(): string { return 'get_field_group'; }

	public function getDescription(): string
	{
		return 'Fetch a single custom-field group by id, including its decoded params blob. Use '
			. 'list_field_groups to find ids.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['id'],
			'properties' => ['id' => ['type' => 'integer']],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$id = $this->requirePositiveInt($arguments, 'id');
		$query = $this->db->getQuery(true)
			->select('*')
			->from($this->db->quoteName('#__fields_groups'))
			->where($this->db->quoteName('id') . ' = ' . $id);
		$row = $this->db->setQuery($query)->loadAssoc();
		if (!$row || !$this->readFieldRow($actor, $row)) {
			return ToolResult::error('Field group ' . $id . ' not found, or your account may not see it.');
		}
		if ($this->readScope($actor, self::readContextComponent($row)) === 'site') {
			$row = self::readWithoutAdminColumns($row, ['note', 'params']);

			return ToolResult::json($row);
		}
		$row['params'] = $row['params'] ? json_decode((string) $row['params'], true) : null;
		return ToolResult::json($row);
	}
}
