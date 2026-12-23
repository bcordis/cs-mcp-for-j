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

/**
 * @partial-save-safe NoteModel has no save() of its own; AdminModel::save() binds only supplied keys. Verified 2026-12-04.
 */
final class UpdateUserNoteTool extends AbstractTool
{
	use CoreItemsTrait;

	public function getName(): string { return 'update_user_note'; }

	public function getDescription(): string
	{
		return 'Change a user note. Only what you pass changes. Needs Edit on the category (or Edit Own); status and '
			. 'dates need Edit State.';
	}

	public function getInputSchema(): array
	{
		return $this->ciItemSchema(UserNoteSpec::get(), true);
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->requireCoreScreen($actor, 'com_users', 'edit user notes');

		// NoteModel saves a note about any user_id, existing or not.
		if (array_key_exists('user_id', $arguments)) {
			$userId = (int) $arguments['user_id'];
			$db     = $this->db;

			if ($userId <= 0 || !(int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__users'))
				->where($db->quoteName('id') . ' = ' . $userId))->loadResult()) {
				return ToolResult::error('Nothing was saved. user_id must be an existing user (list_users).');
			}
		}

		return $this->ciUpdate(UserNoteSpec::get(), $arguments, $actor);
	}
}
