<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Users;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreItems\CoreItemsTrait;
use Joomla\CMS\User\User;

final class CreateUserNoteTool extends AbstractTool
{
	use CoreItemsTrait;

	public function getName(): string { return 'create_user_note'; }

	public function getDescription(): string
	{
		return 'Add a note about a user. Required: subject, user_id and catid (a com_users category; '
			. 'list_categories_in). Needs Create on the category; status and publishing dates need Edit State.';
	}

	public function getInputSchema(): array
	{
		return $this->ciItemSchema(UserNoteSpec::get(), false);
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->requireCoreScreen($actor, 'com_users', 'add user notes');

		// NoteModel saves a note about any user_id, existing or not.
		$userId = (int) ($arguments['user_id'] ?? 0);
		$db     = $this->db;

		if ($userId <= 0 || !(int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__users'))
			->where($db->quoteName('id') . ' = ' . $userId))->loadResult()) {
			return ToolResult::error('Nothing was saved. user_id must be an existing user (list_users).');
		}

		return $this->ciCreate(UserNoteSpec::get(), $arguments, $actor);
	}
}
