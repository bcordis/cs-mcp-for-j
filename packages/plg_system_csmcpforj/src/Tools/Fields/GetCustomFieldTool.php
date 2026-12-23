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

final class GetCustomFieldTool extends AbstractTool
{
	use ReadAccessTrait;

	/** Field settings the site's own edit form shows anyone who fills the field in. */
	private const SITE_FIELD_PARAMS = ['options', 'multiple', 'maxlength', 'filter', 'first', 'last', 'step', 'showtime', 'schemes', 'relative'];

	public function getName(): string { return 'get_custom_field'; }

	public function getDescription(): string
	{
		return 'Fetch a single custom field by id. Returns every column on #__fields with '
			. 'fieldparams + params decoded from JSON, plus the M:N-joined assigned_cat_ids '
			. '(category ids from #__fields_categories — restricts which articles the field '
			. 'shows on; empty array means "all categories"; [-1] means "no categories" — see '
			. 'update_custom_field for the semantics). Without access to the admin screens of the '
			. 'component the context belongs to, only published fields your account can see are returned, '
			. 'without the note and the settings only the admin shows.';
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
			->select($this->db->quoteName('a') . '.*')
			->select([$this->db->quoteName('g.access', 'group_access'), $this->db->quoteName('g.state', 'group_state')])
			->from($this->db->quoteName('#__fields', 'a'))
			->leftJoin($this->db->quoteName('#__fields_groups', 'g') . ' ON ' . $this->db->quoteName('g.id') . ' = ' . $this->db->quoteName('a.group_id'))
			->where($this->db->quoteName('a.id') . ' = ' . $id);
		$row = $this->db->setQuery($query)->loadAssoc();
		if (!$row || !$this->readFieldRow($actor, $row)) {
			return ToolResult::error('Custom field ' . $id . ' not found, or your account may not see it.');
		}
		$row = self::readWithoutAdminColumns($row, ['group_access', 'group_state']);
		$row['params']      = $row['params'] ? json_decode((string) $row['params'], true) : null;
		$row['fieldparams'] = $row['fieldparams'] ? json_decode((string) $row['fieldparams'], true) : null;

		// Without the admin screens: no note, and of the settings only what the
		// site's edit form shows (an SQL field's query, for one, is admin only).
		if ($this->readScope($actor, self::readContextComponent($row)) === 'site') {
			$row                = self::readWithoutAdminColumns($row, ['note', 'params']);
			$row['fieldparams'] = is_array($row['fieldparams'])
				? array_intersect_key($row['fieldparams'], array_flip(self::SITE_FIELD_PARAMS))
				: null;
		}

		// assigned_cat_ids lives in the M:N join table #__fields_categories, not on
		// the field row itself. An empty list here means "all categories" (the default
		// — no restrictions). [-1] is Joomla's "no categories" sentinel that the admin
		// UI writes when a user picks "None" in the category multi-select.
		$catQuery = $this->db->getQuery(true)
			->select($this->db->quoteName('category_id'))
			->from($this->db->quoteName('#__fields_categories'))
			->where($this->db->quoteName('field_id') . ' = ' . $id)
			->order($this->db->quoteName('category_id'));
		$catIds = $this->db->setQuery($catQuery)->loadColumn() ?: [];
		$row['assigned_cat_ids'] = array_map('intval', $catIds);

		return ToolResult::json($row);
	}
}
