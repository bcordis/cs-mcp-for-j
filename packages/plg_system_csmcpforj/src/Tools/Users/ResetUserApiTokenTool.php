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
use Cybersalt\Plugin\System\Csmcpforj\Helper\JoomlatokenHelper;
use Joomla\CMS\User\User;

final class ResetUserApiTokenTool extends AbstractTool
{
	use UsersAclTrait;

	public function getName(): string { return 'reset_user_api_token'; }

	public function getDescription(): string
	{
		return 'Generate a fresh API token for a user and return the new display string '
			. '(format "<algo>:<userid>:<hmac>", base64-encoded). The user can paste this '
			. 'directly into an MCP client\'s Authorization: Bearer header. Also sets the '
			. 'token to enabled. Any previously-issued token for the user is invalidated. '
			. 'As in Joomla, the token text is returned only for your own account or to a Super User; '
			. 'for anyone else the token is reset and they see the new one in their own profile.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['user_id'],
			'properties' => [
				'user_id' => ['type' => 'integer'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$userId = $this->requirePositiveInt($arguments, 'user_id');
		// Before "not found", so it doesn't tell which ids exist.
		if ($userId !== (int) $actor->id) {
			$this->requireUsersRight($actor, 'core.edit', 'resetting the API token of another user');
		}
		if (!$this->userExists($userId)) {
			return ToolResult::error('User ' . $userId . ' not found.');
		}
		$this->requireCanActOnUser($actor, $userId, 'core.edit', 'resetting the API token of another user');

		$helper = new JoomlatokenHelper($this->db);
		$result = $helper->reset($userId);

		if ($result['display_token'] === '') {
			return ToolResult::error(
				'Token reset succeeded but the display token could not be computed. '
				. 'Joomla\'s site secret may be empty — check configuration.php.'
			);
		}

		if (!$this->mayReceiveApiTokenOf($actor, $userId)) {
			return ToolResult::json([
				'ok'      => true,
				'user_id' => $userId,
				'note'    => 'The token was reset. Joomla shows an API token only to its owner, so the new token is not '
					. 'returned here: user ' . $userId . ' can see it in their own profile (Edit Account > Joomla API Token).',
			] + $result['status']);
		}

		return ToolResult::json([
			'ok'             => true,
			'user_id'        => $userId,
			'display_token'  => $result['display_token'],
			'paste_as'       => 'Authorization: Bearer ' . $result['display_token'],
		] + $result['status']);
	}

	private function userExists(int $userId): bool
	{
		$q = $this->db->getQuery(true)
			->select($this->db->quoteName('id'))
			->from($this->db->quoteName('#__users'))
			->where($this->db->quoteName('id') . ' = ' . $userId);
		return (bool) $this->db->setQuery($q)->loadResult();
	}
}
