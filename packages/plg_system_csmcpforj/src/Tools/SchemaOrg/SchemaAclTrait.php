<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\ArticleAclTrait;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * Joomla's own permissions for the Schema.org write tools.
 *
 * In Joomla an item's Schema.org data is edited on the Schema tab of the
 * item's edit screen, so changing it needs the right to edit the item: an
 * article (Edit, or Edit Own on your own) or a contact (the same on the
 * contact). Other contexts cannot be checked here, so they need a Super User.
 * The site-wide profile is the System - Schema.org plugin's options, which
 * Joomla's plugin edit screen guards with Access Administration Interface and
 * Edit on Plugins.
 *
 * Needs $this->db, so it can only be used by an AbstractTool subclass.
 */
trait SchemaAclTrait
{
	use ArticleAclTrait;

	/**
	 * @param bool $mustExist False lets a Super User clear a row left behind
	 *                        by an item that no longer exists.
	 */
	private function requireCanEditSchemaItem(User $actor, string $context, int $itemId, bool $mustExist = true): void
	{
		$db = $this->db;

		if ($context === 'com_content.article' || $context === 'com_contact.contact') {
			$table = $context === 'com_content.article' ? '#__content' : '#__contact_details';
			$item  = $db->setQuery($db->getQuery(true)
				->select($db->quoteName(['id', 'created_by']))
				->from($db->quoteName($table))
				->where($db->quoteName('id') . ' = :id')->bind(':id', $itemId, ParameterType::INTEGER))->loadObject();

			if (!$item) {
				if (!$mustExist && $actor->authorise('core.admin')) {
					return;
				}

				throw new McpException(-32602, ($context === 'com_content.article' ? 'Article ' : 'Contact ') . $itemId . ' not found.');
			}

			if ($context === 'com_content.article') {
				$this->requireArticleEdit($actor, $item);

				return;
			}

			$asset = 'com_contact.contact.' . $itemId;

			if ($actor->authorise('core.edit', $asset)
				|| ($actor->authorise('core.edit.own', $asset) && (int) $item->created_by === (int) $actor->id)) {
				return;
			}

			throw new McpException(-32002, 'Permission denied: you may not edit contact ' . $itemId
				. '. That needs Joomla\'s Edit permission, or Edit Own on a contact you created.');
		}

		if (!$actor->authorise('core.admin')) {
			throw new McpException(-32002, 'Permission denied: Schema.org data for ' . $context
				. ' can only be changed by a Super User through MCP for J, because it cannot check who may edit those items.');
		}
	}

	private function requireCanEditSchemaSiteProfile(User $actor): void
	{
		if ($actor->authorise('core.manage', 'com_plugins') && $actor->authorise('core.edit', 'com_plugins')) {
			return;
		}

		throw new McpException(-32002, 'Permission denied: the site-wide Schema.org profile is the System - Schema.org plugin\'s options. '
			. 'Changing it needs Joomla\'s Access Administration Interface and Edit permissions on Plugins, the same as in the Joomla admin.');
	}
}
