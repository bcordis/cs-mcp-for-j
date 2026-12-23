<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

/**
 * Reads the #__schemaorg row for a given (item_id, context). Returns null
 * when no row exists. context defaults to "com_content.article" since that's
 * the most common case; pass other contexts (e.g. "com_contact.contact") if
 * Joomla supports schemaorg there in the running version.
 */
final class GetArticleSchemaTool extends AbstractTool
{
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\ReadAccessTrait;

	public function getName(): string { return 'get_article_schema'; }

	public function getDescription(): string
	{
		return 'Fetch the stored Schema.org data for a content item. '
			. 'REQUIRED ARG: item_id (the article id; article_id is also accepted as a convenience alias). '
			. 'Returns schema_type, payload (decoded JSON), and the raw schema column. '
			. 'Returns null payload when no schemaorg row exists for the item.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'properties' => [
				'item_id'    => ['type' => 'integer', 'description' => 'Article id (or other entity id matching context). Pass this OR article_id.'],
				'article_id' => ['type' => 'integer', 'description' => 'Alias for item_id; use whichever name feels natural.'],
				'context'    => ['type' => 'string', 'description' => 'Default "com_content.article". Other examples: "com_contact.contact".'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'use'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$itemId  = $this->requireItemOrArticleId($arguments);
		// Lower case and trimmed: the database compares contexts without case or trailing spaces.
		$context = strtolower(trim((string) ($arguments['context'] ?? 'com_content.article')));

		if (!preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $context)) {
			return ToolResult::error('context must look like "com_content.article".');
		}

		// An article's schema is part of the article: only for those the caller may see.
		if ($context === 'com_content.article' && !$this->articleIdReadable($actor, $itemId)) {
			return ToolResult::error('Article ' . $itemId . ' not found, or your account may not see it.');
		}

		if ($context === 'com_contact.contact' && !$this->contactIdReadable($actor, $itemId)) {
			return ToolResult::error('Contact ' . $itemId . ' not found, or your account may not see it.');
		}

		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['id', 'itemId', 'context', 'schemaType', 'schema']))
			->from($this->db->quoteName('#__schemaorg'))
			->where($this->db->quoteName('itemId') . ' = ' . $itemId)
			->where($this->db->quoteName('context') . ' = ' . $this->db->quote($context));

		$row = $this->db->setQuery($query)->loadAssoc();

		if (!$row) {
			return ToolResult::json([
				'item_id'    => $itemId,
				'context'    => $context,
				'schema_type' => null,
				'payload'    => null,
				'message'    => 'No schemaorg row exists for this item. Use set_article_schema or set_article_custom_jsonld to add one.',
			]);
		}

		$payload = null;
		if (!empty($row['schema'])) {
			$decoded = json_decode((string) $row['schema'], true);
			$payload = is_array($decoded) ? $decoded : null;
		}

		return ToolResult::json([
			'item_id'     => (int) $row['itemId'],
			'context'     => $row['context'],
			'schema_type' => $row['schemaType'],
			'payload'     => $payload,
			'raw_schema'  => $row['schema'],
			'row_id'      => (int) $row['id'],
		]);
	}
}
