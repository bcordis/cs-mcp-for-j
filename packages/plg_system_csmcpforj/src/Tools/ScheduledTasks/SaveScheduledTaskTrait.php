<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;

/** Shared by create_scheduled_task and update_scheduled_task. */
trait SaveScheduledTaskTrait
{
	private function stFieldsSchema(): array
	{
		return [
			'title'    => ['type' => 'string'],
			'schedule' => $this->stScheduleSchema(),
			'params'   => ['type' => 'object', 'description' => 'The task type\'s own options, e.g. {"logDeletePeriod": 30} for delete.actionlogs. get_scheduled_task on a task of the same type shows the keys.'],
			'state'    => ['type' => 'string', 'enum' => ['enabled', 'disabled', 'trashed'], 'description' => 'Needs Edit State.'],
			'priority' => ['type' => 'integer', 'enum' => [-1, 0, 1], 'description' => '-1 low, 0 normal, 1 high.'],
			'note'     => ['type' => 'string'],
			'individual_log' => ['type' => 'boolean', 'description' => 'Write this task to its own log file.'],
			'log_file' => ['type' => 'string'],
		];
	}

	private function stSave(array $data): ToolResult
	{
		$model = $this->getModel('com_scheduler', 'Task');
		$isNew = (int) $data['id'] === 0;
		$type  = (string) ($data['type'] ?? ($this->stRow((int) $data['id'])['type'] ?? ''));

		try {
			$data['params'] = $this->stCheckParams($model, $type, (array) ($data['params'] ?? []));
		} catch (\RuntimeException $e) {
			return ToolResult::error('Nothing was saved. ' . $e->getMessage());
		}

		// The task form's own filters (title, note, …), as the Scheduled Tasks
		// screen runs them; the type picks the form. The type's options already
		// went through that form in stCheckParams(), so they skip a second pass.
		$params = $data['params'];
		unset($data['params']);
		$data           = $this->csmcpApplyFormTextFilters($model, $data, ['type' => $type]);
		$data['params'] = $params;

		if (!$model->save($data)) {
			return ToolResult::error('Nothing was saved. com_scheduler refused: ' . strip_tags((string) $model->getError()));
		}

		$id  = $isNew ? (int) $model->getState('task.id') : (int) $data['id'];
		$row = $id > 0 ? $this->stRow($id) : null;

		return ToolResult::json(['ok' => true, 'id' => $id, 'task' => $row === null ? null : $this->stOut($row)]);
	}

	/**
	 * The task type's own form filters and checks its options, as the admin's
	 * validate() does (the GET Request task, for one, takes only http(s) URLs).
	 * Keys the form doesn't know are kept as they are; the task never reads them.
	 */
	private function stCheckParams(object $model, string $type, array $params): array
	{
		// The task plugin adds its options to the form only when it finds the
		// type, and with no form data it looks for it in the request, as the
		// admin screen posts it (TaskPluginTrait::getRoutineId).
		$input = \Joomla\CMS\Factory::getApplication()->getInput();
		$saved = $input->get('jform', null, 'raw');
		$input->set('jform', ['type' => $type]);

		try {
			$form = $model->getForm(['type' => $type], false);
		} finally {
			$input->set('jform', $saved);
		}

		if ($form instanceof \Joomla\CMS\Form\Form && $form->getXml()->xpath('//fields[@name="params"]//field') === []) {
			$form = null;
		}

		if (!$form instanceof \Joomla\CMS\Form\Form) {
			throw new \RuntimeException('com_scheduler could not load the options form for task type "' . $type . '".');
		}

		// The admin form always posts every option, so a required one the
		// caller left out takes the form's default, as it would there.
		foreach ($form->getXml()->xpath('//fields[@name="params"]//field[@name][@default][count(ancestor::fields)=1]') ?: [] as $field) {
			$params += [(string) $field['name'] => (string) $field['default']];
		}

		$filtered = $form->filter(['params' => $params]);

		if ($form->validate($filtered, 'params') !== true) {
			$messages = array_map(static fn ($e): string => $e instanceof \Throwable ? $e->getMessage() : (string) $e, $form->getErrors());

			throw new \RuntimeException('The task options were refused: ' . strip_tags(implode('; ', $messages ?: ['invalid value'])));
		}

		return array_replace($params, (array) ($filtered['params'] ?? []));
	}
}
