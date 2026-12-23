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
use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\Users\UsersAclTrait;
use Joomla\CMS\User\User;

/**
 * The custom field values stored on one item, in any context (#72, 2.16.0).
 * The read side of set_custom_field_value. See FieldValuesTrait for which
 * fields are returned and in what shape.
 */
final class GetFieldValuesTool extends AbstractTool
{
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\ReadAccessTrait;
	use FieldValuesTrait;
	use UsersAclTrait;

	public function getName(): string { return 'get_custom_field_values'; }

	public function getDescription(): string
	{
		return 'Read the custom field values stored on one item (an article, contact, user, category, or any other '
			. 'context with custom fields). Required: context (e.g. "com_content.article", "com_contact.contact", '
			. '"com_users.user", "com_content.categories") and item_id (the id of the row in that context). Returns '
			. 'each field that applies to the item: id, name, title, label, type, group, multiple, has_value, value '
			. '(the stored text, the form set_custom_field_value takes: a string, or null when nothing is stored and the '
			. 'field shows default_value; an array of strings for checkboxes, multiple-select lists and other multi-value '
			. 'fields), default_value, and applies (false for a field no longer assigned to the item\'s category that '
			. 'still has a stored value). Published fields only unless include_unpublished is true. Fields whose Access '
			. 'level your account cannot view are left out (counted in hidden_by_access), as on the Joomla edit screen; '
			. 'Super Users see all. Another user\'s values need Access Administration Interface on Users, as get_user.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'required' => ['context', 'item_id'],
			'properties' => [
				'context'             => ['type' => 'string', 'description' => 'Field context, as list_custom_fields shows it, e.g. "com_content.article".'],
				'item_id'             => ['type' => 'integer', 'description' => 'Id of the item in that context (e.g. #__content.id for com_content.article).'],
				'include_unpublished' => ['type' => 'boolean', 'description' => 'Also return unpublished and archived fields (with their state). Default false.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$context = trim($this->requireString($arguments, 'context'));
		$itemId  = $this->requirePositiveInt($arguments, 'item_id');

		if (!preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $context)) {
			throw new McpException(-32602, 'context must look like "com_content.article"; got ' . json_encode($context) . '. Use list_custom_fields to see the contexts in use.');
		}

		[$component, $section] = explode('.', $context, 2);
		$catid = null;

		if ($context === 'com_content.article') {
			$catid = $this->itemCategory('#__content', $itemId);
			if ($catid === null || !$this->articleIdReadable($actor, $itemId)) {
				return ToolResult::error('Article ' . $itemId . ' not found, or your account may not see it.');
			}
		} elseif ($component === 'com_contact' && in_array($section, ['contact', 'mail'], true)) {
			$catid = $this->itemCategory('#__contact_details', $itemId);
			if ($catid === null || !$this->contactIdReadable($actor, $itemId)) {
				return ToolResult::error('Contact ' . $itemId . ' not found, or your account may not see it.');
			}
		} elseif ($component === 'com_users' && $section === 'user') {
			// As get_user: your own account always; anyone else's needs the
			// Users screen. Checked before "not found" so ids cannot be probed.
			if ($itemId !== (int) $actor->id) {
				$this->requireUsersRight($actor, 'core.manage', 'reading another user\'s custom fields');
			}
			if (!$this->rowExists('#__users', $itemId)) {
				return ToolResult::error('User not found.');
			}
		} elseif ($section === 'categories') {
			$found = (int) $this->db->setQuery(
				$this->db->getQuery(true)
					->select('COUNT(*)')
					->from($this->db->quoteName('#__categories'))
					->where($this->db->quoteName('id') . ' = ' . $itemId)
					->where($this->db->quoteName('extension') . ' = ' . $this->db->quote($component))
			)->loadResult();
			if ($found === 0 || !$this->categoryIdReadable($actor, $itemId, $component)) {
				return ToolResult::error('Category ' . $itemId . ' of ' . $component . ' not found, or your account may not see it.');
			}
		}

		$result = $this->itemFieldValues($actor, $context, $itemId, $catid, !empty($arguments['include_unpublished']));

		return ToolResult::json([
			'context'          => $context,
			'item_id'          => $itemId,
			'fields'           => $result['fields'],
			'hidden_by_access' => $result['hidden_by_access'],
		]);
	}

	/** The item's catid, or null when the row does not exist. */
	private function itemCategory(string $table, int $id): ?int
	{
		$catid = $this->db->setQuery(
			$this->db->getQuery(true)
				->select($this->db->quoteName('catid'))
				->from($this->db->quoteName($table))
				->where($this->db->quoteName('id') . ' = ' . $id)
		)->loadResult();

		return $catid === null ? null : (int) $catid;
	}

	private function rowExists(string $table, int $id): bool
	{
		return (int) $this->db->setQuery(
			$this->db->getQuery(true)
				->select('COUNT(*)')
				->from($this->db->quoteName($table))
				->where($this->db->quoteName('id') . ' = ' . $id)
		)->loadResult() > 0;
	}
}
