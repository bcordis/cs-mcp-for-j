<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Contacts;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * The right to edit a contact, for tools that change something kept on its
 * edit screen (custom field values, Schema.org data). Contacts have no asset
 * of their own, so Joomla's ContactController checks the category: Edit, or
 * Edit Own on a contact you created. Asking on "com_contact.contact.<id>"
 * would silently fall back to the component's rules.
 *
 * Needs $this->db, so it can only be used by an AbstractTool subclass.
 */
trait ContactEditTrait
{
	/** @param bool $mustExist False lets a Super User through for a contact that is gone. */
	private function requireContactEdit(User $actor, int $id, bool $mustExist = true): void
	{
		$db      = $this->db;
		$contact = $db->setQuery($db->getQuery(true)
			->select($db->quoteName(['id', 'created_by', 'catid']))
			->from($db->quoteName('#__contact_details'))
			->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER))->loadObject();

		if ($contact) {
			$asset = 'com_contact.category.' . (int) $contact->catid;

			if ($actor->authorise('core.edit', $asset)
				|| ($actor->authorise('core.edit.own', $asset) && (int) $actor->id > 0 && (int) $contact->created_by === (int) $actor->id)) {
				return;
			}
		} elseif ($actor->authorise('core.admin')) {
			if (!$mustExist) {
				return;
			}

			throw new McpException(-32602, 'Contact ' . $id . ' not found.');
		}

		// One answer for both, so it doesn't tell which ids exist.
		throw new McpException(-32002, 'Permission denied: there is no contact ' . $id . ' that you may edit. Check the id; it needs '
			. 'Joomla\'s Edit permission on the contact\'s category, or Edit Own on a contact you created.');
	}
}
