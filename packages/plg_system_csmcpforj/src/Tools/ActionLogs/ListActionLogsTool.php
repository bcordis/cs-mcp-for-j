<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\ActionLogs;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\User\User;
use Joomla\Component\Actionlogs\Administrator\Helper\ActionlogsHelper;
use Joomla\Database\ParameterType;

/**
 * Users → User Actions Log: who did what, when, from where. Messages are
 * turned into the same sentences as on the admin screen. CSV gives the
 * Export as CSV columns.
 */
final class ListActionLogsTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'list_action_logs'; }

	public function getDescription(): string
	{
		return 'Users → User Actions Log: who did what and when ("User admin updated the article Home"), with the '
			. 'extension, item id and IP address (if IP logging is on). Filter by user, extension (e.g. "com_content"), '
			. 'item id, text, IP and dates; newest first. format "csv" returns the Export as CSV text. The log\'s options '
			. 'are com_actionlogs Options (get_component_params) and the Action Log plugins (get_plugin_params).';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'user_id'   => ['type' => 'integer'],
				'extension' => ['type' => 'string', 'description' => 'e.g. "com_content", "com_users".'],
				'item_id'   => ['type' => 'integer'],
				'search'    => ['type' => 'string', 'description' => 'Text in the logged message.'],
				'ip'        => ['type' => 'string'],
				'date_from' => ['type' => 'string', 'description' => '"YYYY-MM-DD" (UTC), inclusive.'],
				'date_to'   => ['type' => 'string', 'description' => '"YYYY-MM-DD" (UTC), inclusive.'],
				'format'    => ['type' => 'string', 'enum' => ['json', 'csv']],
				'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => 'Default 50.'],
				'offset'    => ['type' => 'integer', 'minimum' => 0],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		// com_actionlogs' Dispatcher: Super Users only (the log holds every user's IP).
		$this->requireCoreAction($actor, 'core.admin', 'root.1', 'read the User Actions Log');

		$db    = $this->db;
		$query = $db->getQuery(true)
			->from($db->quoteName('#__action_logs', 'a'))
			->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('a.user_id'));

		// bind() keeps a reference, so each bound value needs its own slot.
		$bound = [];

		foreach (['user_id' => 'a.user_id', 'item_id' => 'a.item_id'] as $key => $column) {
			if (isset($arguments[$key])) {
				$bound[$key] = (int) $arguments[$key];
				$query->where($db->quoteName($column) . ' = :' . $key)->bind(':' . $key, $bound[$key], ParameterType::INTEGER);
			}
		}

		if (isset($arguments['extension'])) {
			$ext    = (string) $arguments['extension'];
			$extDot = $ext . '.%';
			$query->where('(' . $db->quoteName('a.extension') . ' = :ext OR ' . $db->quoteName('a.extension') . ' LIKE :extdot)')
				->bind(':ext', $ext)->bind(':extdot', $extDot);
		}

		if (isset($arguments['search'])) {
			$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $arguments['search']) . '%';
			$query->where($db->quoteName('a.message') . ' LIKE :search')->bind(':search', $like);
		}

		if (isset($arguments['ip'])) {
			$ip = (string) $arguments['ip'];
			$query->where($db->quoteName('a.ip_address') . ' = :ip')->bind(':ip', $ip);
		}

		foreach (['date_from' => ['>=', ' 00:00:00'], 'date_to' => ['<=', ' 23:59:59']] as $key => [$op, $time]) {
			if (!isset($arguments[$key])) {
				continue;
			}

			if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $arguments[$key])) {
				return ToolResult::error($key . ' must look like "YYYY-MM-DD".');
			}

			$bound[$key] = $arguments[$key] . $time;
			$query->where($db->quoteName('a.log_date') . ' ' . $op . ' :' . $key)->bind(':' . $key, $bound[$key]);
		}

		$total  = (int) $db->setQuery((clone $query)->select('COUNT(*)'))->loadResult();
		$limit  = max(1, min(1000, (int) ($arguments['limit'] ?? 50)));
		$offset = max(0, (int) ($arguments['offset'] ?? 0));

		$rows = $db->setQuery(
			$query->select([$db->quoteName('a') . '.*', $db->quoteName('u.name'), $db->quoteName('u.username')])
				->order($db->quoteName('a.id') . ' DESC'),
			$offset,
			$limit
		)->loadObjectList();

		ActionlogsHelper::loadActionLogPluginsLanguage();

		$out = [];

		foreach ($rows as $row) {
			$extension = strtok((string) $row->extension, '.');
			ActionlogsHelper::loadTranslationFiles($extension);

			$out[] = [
				'id'        => (int) $row->id,
				'date'      => (string) $row->log_date,
				'message'   => trim(html_entity_decode(strip_tags(ActionlogsHelper::getHumanReadableLogMessage($row, false)), ENT_QUOTES, 'UTF-8')),
				'extension' => (string) $row->extension,
				'item_id'   => (int) $row->item_id,
				'user_id'   => (int) $row->user_id,
				'user'      => (string) ($row->username ?? ''),
				'ip'        => (string) $row->ip_address,
			];
		}

		if (($arguments['format'] ?? 'json') === 'csv') {
			$fh = fopen('php://temp', 'r+');
			fputcsv($fh, ['Id', 'Message', 'Date', 'Extension', 'User', 'IP'], ',', '"', '\\');

			foreach ($out as $row) {
				fputcsv($fh, [$row['id'], $row['message'], $row['date'], $row['extension'], $row['user'], $row['ip']], ',', '"', '\\');
			}

			rewind($fh);
			$csv = (string) stream_get_contents($fh);
			fclose($fh);

			return ToolResult::text($csv);
		}

		return ToolResult::json(['total' => $total, 'count' => count($out), 'limit' => $limit, 'offset' => $offset, 'logs' => $out]);
	}
}
