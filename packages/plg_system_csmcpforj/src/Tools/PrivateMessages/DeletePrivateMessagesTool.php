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

final class DeletePrivateMessagesTool extends AbstractTool
{
	use PrivateMessagesTrait;

	public function getName(): string { return 'delete_private_messages'; }

	public function getDescription(): string
	{
		return 'Delete private messages from the connected account\'s inbox for good (trashing first, as the admin '
			. 'only deletes trashed messages). Pass ids. Cannot be undone.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'                 => 'object',
			'required'             => ['ids'],
			'properties'           => ['ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 500]],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->pmRequireAccess($actor);
		$this->requireCoreAction($actor, 'core.delete', 'com_messages', 'delete private messages');

		[$own, $notYours] = $this->pmOwnIds($actor, (array) $arguments['ids']);

		if ($own === []) {
			return ToolResult::error('Nothing was deleted. None of those messages is in your inbox.');
		}

		$model = $this->getModel('com_messages', 'Message');
		$pks   = $own;

		if (!$model->publish($pks, -2)) {
			return ToolResult::error('Nothing was deleted. com_messages refused to trash them: ' . strip_tags((string) $model->getError()));
		}

		$warning = $this->coreDeleteForGood($actor, $model, '#__messages', 'state', $own, 'com_messages', 'message_id');

		return ToolResult::json(['ok' => true, 'deleted' => $own] + ($notYours === [] ? [] : ['not_in_your_inbox' => $notYours]) + $warning);
	}
}
