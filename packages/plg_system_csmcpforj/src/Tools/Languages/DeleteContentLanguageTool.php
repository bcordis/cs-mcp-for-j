<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Languages;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

final class DeleteContentLanguageTool extends AbstractTool
{
	use CoreAclTrait;

	public function getName(): string { return 'delete_content_language'; }

	public function getDescription(): string
	{
		return 'Delete content languages for good (trashing first, as the admin only deletes trashed ones). Not the one '
			. 'for the site\'s default language. Content in that language keeps its language code.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'                 => 'object',
			'required'             => ['lang_ids'],
			'properties'           => ['lang_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 50]],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->requireCoreAction($actor, 'core.delete', 'com_languages', 'delete content languages');

		$ids = array_values(array_filter(array_unique(array_map('intval', (array) $arguments['lang_ids'])), static fn (int $id): bool => $id > 0));
		$db  = $this->db;
		$default = (string) ComponentHelper::getParams('com_languages')->get('site', 'en-GB');

		foreach ($ids as $id) {
			$code = $db->setQuery($db->getQuery(true)->select($db->quoteName('lang_code'))->from($db->quoteName('#__languages'))
				->where($db->quoteName('lang_id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER))->loadResult();

			if ($code === null) {
				return ToolResult::error('Nothing was deleted. No content language with lang_id ' . $id . '.');
			}

			if ($code === $default) {
				return ToolResult::error('Nothing was deleted. ' . $code . ' is the site\'s default language.');
			}
		}

		if ($ids === []) {
			return ToolResult::error('Nothing was deleted. lang_ids is empty.');
		}

		$model = $this->getModel('com_languages', 'Languages');

		if (!$model->setPublished($ids, -2) || !$model->delete($ids)) {
			return ToolResult::error('com_languages refused: ' . strip_tags((string) $model->getError()));
		}

		return ToolResult::json(['ok' => true, 'deleted' => $ids]);
	}
}
