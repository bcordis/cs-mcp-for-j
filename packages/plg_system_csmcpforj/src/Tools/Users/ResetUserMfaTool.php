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
use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\Event\MultiFactor\NotifyActionLog;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;

/**
 * Edit user → Multi-factor Authentication → Turn Off, for a user who lost
 * their device: com_users' Methods model deletes all their MFA methods, with
 * the same action-log event as the admin.
 *
 * Joomla's rule (MfaHelper::canDeleteMethod): a Super User may do this for
 * a user who is not a Super User. Joomla also lets you turn off your own,
 * but not over MCP: an access token is not a sign-in that passed MFA.
 */
final class ResetUserMfaTool extends AbstractTool
{
	public function getName(): string { return 'reset_user_mfa'; }

	public function getDescription(): string
	{
		return 'Turn off Multi-factor Authentication for a user who lost their device: deletes all their MFA methods, as '
			. 'Edit user → Multi-factor Authentication → Turn Off does; they set it up again at their next login if the site '
			. 'requires it. Super Users only, and not for another Super User or your own account. Needs confirm: true.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['user_id'],
			'properties' => [
				'user_id' => ['type' => 'integer'],
				'confirm' => ['type' => 'boolean', 'description' => 'true turns it off.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	public function getMcpAnnotations(): array
	{
		return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false];
	}

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		$userId = (int) $arguments['user_id'];

		if ($userId === (int) $actor->id) {
			return ToolResult::error('Nothing was changed. Turn off your own MFA in your user profile in Joomla, signed in with MFA; not over MCP.');
		}

		// Before "no user with id", so it doesn't tell which ids exist.
		if (!$actor->authorise('core.admin')) {
			throw new McpException(-32002, 'Permission denied: only a Super User may turn off MFA for a user (Joomla\'s rule).');
		}

		$user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId);

		if ($user->id <= 0) {
			return ToolResult::error('Nothing was changed. No user with id ' . $userId . '.');
		}

		if ($user->authorise('core.admin')) {
			return ToolResult::error('Nothing was changed. MFA can\'t be turned off for another Super User (Joomla\'s rule).');
		}

		$db      = $this->db;
		$methods = $db->setQuery($db->getQuery(true)->select($db->quoteName(['method', 'title']))->from($db->quoteName('#__user_mfa'))
			->where($db->quoteName('user_id') . ' = ' . $userId))->loadAssocList();

		if ($methods === []) {
			return ToolResult::json(['ok' => true, 'user_id' => $userId, 'note' => 'This user has no MFA methods; nothing to turn off.']);
		}

		if (($arguments['confirm'] ?? null) !== true) {
			return ToolResult::json(['dry_run' => true, 'user_id' => $userId, 'username' => $user->username, 'would_remove' => $methods,
				'note' => 'Nothing was changed. Pass confirm: true to turn off MFA for this user.']);
		}

		$event = new NotifyActionLog('onComUsersControllerMethodsBeforeDisable', [$user]);
		$this->app()->getDispatcher()->dispatch($event->getName(), $event);

		$this->getModel('com_users', 'Methods')->deleteAll($user);

		return ToolResult::json(['ok' => true, 'user_id' => $userId, 'username' => $user->username, 'removed' => $methods]);
	}
}
