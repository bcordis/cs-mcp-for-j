<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Templates;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\User\User;

/**
 * Templates → a template → Create Overrides, through com_templates'
 * TemplateModel::createOverride(): copies the layout files of a component
 * view, module, plugin or layout into the template's html/ folder, where
 * they can then be edited. Without source it lists what can be overridden.
 *
 * Super Users only, like the template editor's file actions.
 */
final class CreateTemplateOverrideTool extends AbstractTool
{
	use TemplateFilePathTrait;
	use TemplateOverridesTrait;

	public function getName(): string { return 'create_template_override'; }

	public function getDescription(): string
	{
		return 'Create a template override (the template editor\'s Create Overrides tab): copies the layout files of a '
			. 'component view ("com_content/article"), module ("mod_menu"), plugin ("plg_content_vote") or layout '
			. '("layouts/joomla/content") into the template\'s html/ folder. Without source it lists what can be overridden '
			. 'and what already is (filter with search). Super Users only.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['template'],
			'properties' => [
				'template' => ['type' => 'string', 'description' => 'Template element, e.g. "cassiopeia".'],
				'client'   => ['type' => 'string', 'enum' => ['site', 'administrator'], 'description' => 'Default site.'],
				'source'   => ['type' => 'string', 'description' => 'What to override; omit to list the keys.'],
				'search'   => ['type' => 'string', 'description' => 'When listing: part of a key, e.g. "com_content" or "mod_".'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	/** Which template file was changed belongs in the log. */
	public function getLoggableArguments(): array { return ['template', 'source']; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		if (!$actor->authorise('core.admin')) {
			return ToolResult::error('Nothing was created. Template overrides are for Super Users, like the template editor\'s file actions.');
		}

		$clientId      = $this->parseClientId($arguments);
		[$row, $model] = $this->toTemplate($this->requireString($arguments, 'template'), $clientId);
		$sources       = $this->toSources($model);
		$source        = trim((string) ($arguments['source'] ?? ''), ' /');

		if ($source === '') {
			$search = strtolower(trim((string) ($arguments['search'] ?? '')));
			$list   = [];

			foreach ($sources as $key => $info) {
				if ($search === '' || str_contains(strtolower($key), $search)) {
					$list[] = ['source' => $key, 'kind' => $info['kind'], 'overridden' => $this->toHasOverride($row, $key)];
				}
			}

			return ToolResult::json(['template' => $row->element, 'count' => count($list), 'sources' => array_slice($list, 0, 400)]
				+ (count($list) > 400 ? ['note' => 'Showing 400; narrow it with search.'] : []));
		}

		if (!isset($sources[$source])) {
			return ToolResult::error('Nothing was created. "' . $source . '" is not something this template can override; call without source (and with search) to list the keys.');
		}

		$existed = $this->toHasOverride($row, $source);
		$this->app()->getMessageQueue(true);

		$ok       = (bool) $model->createOverride($sources[$source]['path']);
		$messages = array_values(array_filter(array_map(static fn (array $m): string => trim(strip_tags((string) $m['message'])), $this->app()->getMessageQueue(true))));

		if (!$ok) {
			return ToolResult::error('The override was not created. ' . implode(' ', $messages));
		}

		$folder = 'html/' . $source;
		$files  = [];
		$base   = ApplicationHelper::getClientInfo((int) $row->client_id)->path . '/templates/' . $row->element . '/' . $folder;

		if (is_dir($base)) {
			foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
				$files[] = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($base) + 1));
			}
		}

		sort($files);

		return ToolResult::json(['ok' => true, 'template' => $row->element, 'source' => $source, 'files' => $files]
			+ ($existed ? ['note' => 'An override folder already existed; Joomla added only the files that were missing and left the others unchanged.'] : [])
			+ ($messages !== [] ? ['messages' => $messages] : []));
	}
}
