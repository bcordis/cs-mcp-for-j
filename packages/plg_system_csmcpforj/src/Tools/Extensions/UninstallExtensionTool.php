<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * #9: uninstall extensions with Joomla's Installer, the same lifecycle as
 * Extensions → Manage → Uninstall and `cli/joomla.php extension:remove`
 * (the extension's own uninstall script, onExtensionBeforeUninstall /
 * AfterUninstall, its module instances, files and tables).
 *
 * Restricted (#10): runs only while "Uninstall extensions" is switched on in
 * Options → Restricted tools (checked by the server before this runs), for
 * Super Users, and only with confirm: true; without it, it returns the same
 * report as check_extension_uninstall.
 */
final class UninstallExtensionTool extends AbstractTool
{
	use UninstallTrait;

	public function getName(): string { return 'uninstall_extension'; }

	public function getDescription(): string
	{
		return 'Uninstall extensions, as Extensions → Manage → Uninstall does: by extension_ids or elements (all parts of a '
			. 'product in one call; removed plugins first, then modules, templates, components, libraries). Without confirm: '
			. 'true it only reports what would be removed. Restricted: works only while a Super User has switched on '
			. '"Uninstall extensions" in MCP for J → Options → Restricted tools, and only for Super Users. Ask the user first; '
			. 'it cannot be undone (reinstall from the zip to get an extension back).';
	}

	public function getInputSchema(): array
	{
		return [
			'type'                 => 'object',
			'properties'           => $this->unSchemaTargets() + ['confirm' => ['type' => 'boolean', 'description' => 'true removes them.']],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	public function requiresPrivilege(): ?string { return 'uninstall'; }

	/** What was removed belongs in the log. */
	public function getLoggableArguments(): array { return ['elements']; }

	public function getMcpAnnotations(): array
	{
		return ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false];
	}

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		if (!$actor->authorise('core.admin')) {
			return ToolResult::error('Nothing was removed. uninstall_extension is for Super Users, like install_extension.');
		}

		$rows    = $this->unResolve($arguments);
		$impacts = array_map(fn (array $r): array => $this->unImpact($r), $rows);

		if ($rows === []) {
			return ToolResult::error('Nothing was removed. No extension matches.');
		}

		if (($arguments['confirm'] ?? null) !== true) {
			return ToolResult::json(['dry_run' => true, 'note' => 'Nothing was removed. Pass confirm: true to remove these.', 'extensions' => $impacts]);
		}

		$refused = array_values(array_filter($impacts, static fn (array $i): bool => isset($i['refused'])));

		if ($refused !== []) {
			return ToolResult::error('Nothing was removed. ' . implode(' ', array_map(static fn (array $i): string => $i['element'] . ' can\'t be removed: ' . $i['refused'] . '.', $refused)));
		}

		$app     = Factory::getApplication();
		$results = [];
		$db      = $this->db;

		foreach ($rows as $i => $row) {
			$id = (int) $row['extension_id'];

			// Already gone with its package earlier in this call.
			if ((int) $db->setQuery($db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__extensions'))
				->where($db->quoteName('extension_id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER))->loadResult() === 0) {
				$results[] = ['extension_id' => $id, 'element' => $row['element'], 'ok' => true, 'note' => 'removed with its package'];
				continue;
			}

			$app->getMessageQueue(true);
			$installer = Installer::getInstance();

			try {
				$ok = (bool) $installer->uninstall((string) $row['type'], $id, (int) $row['client_id']);
			} catch (\Throwable $e) {
				$ok = false;
				$app->enqueueMessage($this->exceptionTextForClient($e, $actor), 'error');
			}

			$messages = array_map(static fn (array $m): string => trim(strip_tags((string) $m['message'])), $app->getMessageQueue(true));
			$result   = ['extension_id' => $id, 'type' => $row['type'], 'element' => $row['element'], 'ok' => $ok];

			if (isset($impacts[$i]['module_instances'])) {
				$result['module_instances_removed'] = count($impacts[$i]['module_instances']);
			}

			if ($messages !== []) {
				$result['messages'] = $messages;
			}

			$results[] = $result;

			if (!$ok) {
				break;
			}
		}

		$allOk = !in_array(false, array_column($results, 'ok'), true);

		return ToolResult::json(['ok' => $allOk, 'results' => $results]
			+ ($allOk ? [] : ['note' => 'Stopped at the first failure; the extensions after it were not touched.']), !$allOk);
	}
}
