<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Workflows;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * Workflows (com_workflow), for any extension that uses them; com_content
 * articles by default. Permissions as in the admin, on the extension's
 * workflow / stage / transition assets (com_content.workflow.3, …).
 *
 * The com_workflow models read the extension and workflow id from the
 * request (the admin's URLs carry them), so wfRequest() puts them there.
 */
trait WorkflowsTrait
{
	use CoreAclTrait;

	private function wfExtension(array $arguments): string
	{
		$extension = (string) ($arguments['extension'] ?? 'com_content.article');

		if (!preg_match('/^com_[a-z0-9_]+(\.[a-z0-9_]+)?$/', $extension)) {
			throw new McpException(-32602, 'extension must look like "com_content.article".');
		}

		return $extension;
	}

	private function wfComponent(string $extension): string
	{
		return (string) strtok($extension, '.');
	}

	/** What the admin's URL would carry, for the com_workflow models. */
	private function wfRequest(string $extension, int $workflowId = 0): void
	{
		$input = Factory::getApplication()->getInput();
		$input->set('extension', $extension);

		if ($workflowId > 0) {
			$input->set('workflow_id', $workflowId);
		}
	}

	private function wfRow(string $table, int $id): ?array
	{
		$db  = $this->db;
		$row = $db->setQuery($db->getQuery(true)->select('*')->from($db->quoteName($table))
			->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER))->loadAssoc();

		return is_array($row) ? $row : null;
	}

	private function wfWorkflow(int $id): array
	{
		$row = $this->wfRow('#__workflows', $id);

		if ($row === null) {
			throw new McpException(-32602, 'No workflow with id ' . $id . '.');
		}

		return $row;
	}

	private function wfEnabled(string $extension): bool
	{
		return (bool) \Joomla\CMS\Component\ComponentHelper::getParams($this->wfComponent($extension))->get('workflow_enabled', 0);
	}

	/** Trash then delete, through a com_workflow model (they only delete trashed rows). */
	private function wfDelete(User $actor, string $model, string $table, array $ids): array
	{
		$m   = $this->getModel('com_workflow', $model);
		$pks = $ids;

		if (!$m->publish($pks, -2)) {
			throw new \RuntimeException('com_workflow refused to trash them: ' . strip_tags((string) $m->getError()));
		}

		$this->requireAllTrashed($table, 'published', $ids, 'com_workflow');

		return ['deleted' => $ids] + $this->coreDeleteForGood($actor, $m, $table, 'published', $ids, 'com_workflow');
	}
}
