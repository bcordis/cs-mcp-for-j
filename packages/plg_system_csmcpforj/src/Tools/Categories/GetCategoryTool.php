<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Categories;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

final class GetCategoryTool extends AbstractTool
{
	use CategoryTagFieldsTrait;
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\ItemAssociationsTrait;
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\FieldValuesTrait;
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\ReadAccessTrait;

	public function getName(): string { return 'get_category'; }

	public function getDescription(): string
	{
		return 'Fetch a single category by id, returning its full record: title, alias, '
			. 'extension, parent, level, path, note, description, status, access, language, '
			. 'metadesc, metakey, created/modified user and time (UTC), hits, version, '
			. 'params (the Options: layout, image, image alt text, workflow) and metadata '
			. '(author, robots) as objects in the shape update_category takes, plus its '
			. 'tags (array of {id, title}) and custom_fields (the category\'s Fields tab, as '
			. 'get_custom_field_values returns it for context "<extension>.categories").';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'required' => ['id'],
			'properties' => ['id' => ['type' => 'integer']],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$id = $this->requirePositiveInt($arguments, 'id');

		$query = $this->db->getQuery(true)
			->select('*')
			->from($this->db->quoteName('#__categories'))
			->where($this->db->quoteName('id') . ' = ' . $id);

		$row = $this->db->setQuery($query)->loadAssoc();
		$ext = $row ? (string) $row['extension'] : '';
		if (!$row || !$this->readCategoryRow($actor, $row, $ext, $this->readScope($actor, $ext))) {
			return ToolResult::error('Category ' . $id . ' not found, or your account may not see it.');
		}

		if ($this->readScope($actor, $ext) === 'site') {
			$row = self::readWithoutAdminColumns($row);
		}

		// Tags live in #__contentitem_tag_map under '<extension>.category'
		// (the alias update_category saves them with), not on the row.
		$row['tags'] = $this->itemTags((string) $row['extension'] . '.category', $id);
		if ($this->readScope($actor, $ext) === 'site') {
			$row['tags'] = $this->readVisibleTags($actor, $row['tags']);
		}

		// Language associations (the Associations tab): tag => category id.
		$row['associations'] = (object) $this->storedItemAssociations('category', $id);

		// params and metadata are JSON text in the table; return them as
		// objects, the shape update_category takes.
		$row = $this->ctDecodeJsonColumns($row, ['params', 'metadata']);

		// Category fields use the context "<extension>.categories" (#72).
		$row['custom_fields'] = $this->itemFieldValues($actor, (string) $row['extension'] . '.categories', $id, null)['fields'];

		return ToolResult::json($row);
	}
}
