<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\PrivateMessages;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * Reads one message without marking it read (the admin marks it read when
 * opened); set_private_message_state does that when wanted.
 */
final class GetPrivateMessageTool extends AbstractTool
{
	use PrivateMessagesTrait;

	public function getName(): string { return 'get_private_message'; }

	public function getDescription(): string
	{
		return 'One private message from the connected account\'s inbox: sender, subject, the message (HTML) and date. '
			. 'It is not marked read; use set_private_message_state for that.';
	}

	public function getInputSchema(): array
	{
		return ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'integer']], 'additionalProperties' => false];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->pmRequireAccess($actor);

		$id  = $this->requirePositiveInt($arguments, 'id');
		$uid = (int) $actor->id;
		$db  = $this->db;
		$row = $db->setQuery(
			$db->getQuery(true)
				->select([$db->quoteName('m.message_id', 'id'), $db->quoteName('m.user_id_from', 'from_user_id'), $db->quoteName('u.name', 'from_name'),
					$db->quoteName('u.email', 'from_email'), $db->quoteName('m.subject'), $db->quoteName('m.message'),
					$db->quoteName('m.date_time'), $db->quoteName('m.state'), $db->quoteName('m.priority')])
				->from($db->quoteName('#__messages', 'm'))
				->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('m.user_id_from'))
				->where($db->quoteName('m.message_id') . ' = :id')->where($db->quoteName('m.user_id_to') . ' = :uid')
				->bind(':id', $id, ParameterType::INTEGER)->bind(':uid', $uid, ParameterType::INTEGER)
		)->loadAssoc();

		if ($row === null) {
			return ToolResult::error('No message ' . $id . ' in your inbox. Only messages sent to you can be read, as in the admin.');
		}

		// Joomla's message screen shows the sender's name, not their email address.
		// Only a Super User (who can see every account anyway) gets the address.
		if (!$actor->authorise('core.admin')) {
			unset($row['from_email']);
		}

		return ToolResult::json($row);
	}
}
