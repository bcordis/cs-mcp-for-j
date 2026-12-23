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
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\User\User;

/**
 * Templates: Styles → Duplicate, through com_templates' StyleModel (new
 * title "… (2)", never the default), optionally with a title of your own.
 */
final class CopyTemplateStyleTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'copy_template_style'; }

	public function getDescription(): string
	{
		return 'Copy a template style (Templates: Styles → Duplicate) with all its settings, e.g. to try changes before '
			. 'making it the default or to give some pages their own style. The copy is never the default. title: a name '
			. 'for the copy (default "<title> (2)").';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['style_id'],
			'properties' => [
				'style_id' => ['type' => 'integer', 'description' => 'From list_template_styles.'],
				'title'    => ['type' => 'string', 'maxLength' => 255],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->requireCoreAction($actor, 'core.create', 'com_templates', 'copy template styles');

		$id    = (int) $arguments['style_id'];
		$title = trim((string) ($arguments['title'] ?? '')) !== '' ? $this->coreCleanTitle($arguments['title']) : '';
		$db  = $this->db;
		$row = $db->setQuery($db->getQuery(true)->select($db->quoteName(['id', 'template', 'client_id', 'title']))->from($db->quoteName('#__template_styles'))
			->where($db->quoteName('id') . ' = ' . $id))->loadAssoc();

		if (!$row) {
			return ToolResult::error('Nothing was copied. No template style with id ' . $id . '.');
		}

		$before = (int) $db->setQuery($db->getQuery(true)->select('MAX(' . $db->quoteName('id') . ')')->from($db->quoteName('#__template_styles')))->loadResult();
		$pks    = [$id];

		try {
			$this->getModel('com_templates', 'Style')->duplicate($pks);
		} catch (\Throwable $e) {
			return ToolResult::error('Nothing was copied: ' . $this->exceptionTextForClient($e, $actor));
		}

		$newId = (int) $db->setQuery($db->getQuery(true)->select('MAX(' . $db->quoteName('id') . ')')->from($db->quoteName('#__template_styles'))
			->where($db->quoteName('template') . ' = ' . $db->quote($row['template']))->where($db->quoteName('id') . ' > ' . $before))->loadResult();

		if ($newId <= 0) {
			return ToolResult::error('Joomla reported no error, but no copy was found.');
		}

		if ($title !== '') {
			$db->setQuery($db->getQuery(true)->update($db->quoteName('#__template_styles'))->set($db->quoteName('title') . ' = ' . $db->quote($title))
				->where($db->quoteName('id') . ' = ' . $newId))->execute();
		}

		$copy = $db->setQuery($db->getQuery(true)->select($db->quoteName(['id', 'template', 'client_id', 'title', 'home']))->from($db->quoteName('#__template_styles'))
			->where($db->quoteName('id') . ' = ' . $newId))->loadAssoc();

		return ToolResult::json(['ok' => true, 'copied_from' => $id, 'style' => $copy]);
	}
}
