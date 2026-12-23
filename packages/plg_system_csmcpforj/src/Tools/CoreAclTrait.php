<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;

/**
 * Joomla's own permissions for the core component tools added in 2.17.0
 * (Redirects, Contacts, Banners, …), the same rules as their admin screens,
 * as #45 does for articles. A tool model's save() / publish() don't check
 * these themselves when a tool calls them: the controllers do.
 *
 *   - reading:  core.manage on the component (the admin screen's own gate)
 *   - creating: core.create, editing: core.edit, state: core.edit.state,
 *               deleting: core.delete, Options: core.admin
 *   - every action also needs the screen gate (core.manage on the
 *     component), as Joomla's dispatcher asks for it first
 *
 * Administrator Login (core.login.admin) is NOT asked for here, on purpose:
 * an account made for an AI client can hold these rights without being able
 * to sign in to the administrator.
 *
 * An item with its own asset (a contact, a newsfeed, …) is checked on that
 * asset, which inherits from its category and the component.
 *
 * Kept in a trait in the plugin, not on AbstractTool, because add-ons extend
 * AbstractTool and a new protected method there can clash with one of theirs.
 */
trait CoreAclTrait
{
	private static array $coreActionNames = [
		'core.manage'     => 'Access Administration Interface',
		'core.create'     => 'Create',
		'core.edit'       => 'Edit',
		'core.edit.own'   => 'Edit Own',
		'core.edit.state' => 'Edit State',
		'core.delete'     => 'Delete',
		'core.admin'      => 'Configure ACL & Options',
	];

	/**
	 * The permission each component's admin screen asks for before any
	 * action. Joomla's ComponentDispatcher asks for Access Administration
	 * Interface (core.manage); Privacy's own dispatcher asks for Configure
	 * ACL & Options instead.
	 */
	private static array $coreScreenActions = [
		'com_privacy' => 'core.admin',
	];

	/**
	 * @param string $what What the call would have done, for the message ("add redirects").
	 */
	private function requireCoreAction(User $actor, string $action, string $asset, string $what): void
	{
		// Joomla's admin dispatcher refuses anyone without the component's
		// screen permission before any task runs, so Create / Edit / Delete
		// alone are not enough. They matter: Joomla's default root rules give
		// Create, Edit, Edit State and Delete to Authors, Editors, Publishers
		// and Managers site-wide, and every component inherits them. Same rule
		// as UsersAclTrait::requireUsersRight().
		$component = $this->coreAclComponent($asset);

		// Only the site-wide Super User check has no component. Anything else
		// without one (the category root's extension is "system") has no admin
		// screen, so there is no gate to check: refuse it, for everyone.
		if ($component === '' && !($asset === 'root.1' && $action === 'core.admin')) {
			throw new McpException(-32002, 'Permission denied: you may not ' . $what . '. "' . $asset
				. '" does not belong to a component, so Joomla has no screen that allows it.');
		}

		if ($component !== '' && !$this->coreScreenAllowed($actor, $component)) {
			$screen = self::$coreScreenActions[$component] ?? 'core.manage';

			if ($action !== $screen) {
				throw new McpException(-32002, 'Permission denied: you may not ' . $what . '. That needs Joomla\'s '
					. (self::$coreActionNames[$screen] ?? $screen) . ' permission on ' . $component
					. ' as well as ' . (self::$coreActionNames[$action] ?? $action) . ', the same as in the Joomla admin.');
			}
		}

		if ($actor->authorise($action, $asset)) {
			return;
		}

		if ($component === '') {
			throw new McpException(-32002, 'Permission denied: only a Super User may ' . $what . ', the same as in the Joomla admin.');
		}

		throw new McpException(-32002, 'Permission denied: you may not ' . $what . '. That needs Joomla\'s '
			. (self::$coreActionNames[$action] ?? $action) . ' permission on ' . $asset . ', the same as in the Joomla admin.');
	}

	/** Whether the actor may open the component's admin screen at all. */
	private function coreScreenAllowed(User $actor, string $component): bool
	{
		return $actor->authorise(self::$coreScreenActions[$component] ?? 'core.manage', $component);
	}

	/**
	 * The screen gate alone, before the tool looks anything up: someone who
	 * can't open the component's screen gets the same answer whether or not
	 * the item they name exists.
	 */
	private function requireCoreScreen(User $actor, string $component, string $what): void
	{
		if ($this->coreAclComponent($component) === $component && $this->coreScreenAllowed($actor, $component)) {
			return;
		}

		$screen = self::$coreScreenActions[$component] ?? 'core.manage';

		throw new McpException(-32002, 'Permission denied: you may not ' . $what . '. That needs Joomla\'s '
			. (self::$coreActionNames[$screen] ?? $screen) . ' permission on ' . $component . ', the same as in the Joomla admin.');
	}

	/**
	 * For an item whose component is only known from its own row (categories,
	 * custom fields): one answer for "no such item" and "not on a screen you
	 * may open", so the message doesn't tell which ids exist.
	 *
	 * @param string $component The item's component, '' when there is no such item.
	 * @param string $label     "category 12"
	 */
	private function requireCoreItem(User $actor, string $component, string $label, string $what): void
	{
		if ($component !== '' && $this->coreAclComponent($component) === $component && $this->coreScreenAllowed($actor, $component)) {
			return;
		}

		if ($actor->authorise('core.admin')) {
			throw new McpException(-32602, ucfirst($label) . ' not found.');
		}

		throw new McpException(-32002, 'Permission denied: there is no ' . $label . ' that you may ' . $what
			. '. Check the id; it also needs Joomla\'s Access Administration Interface permission on the component it belongs to.');
	}

	/**
	 * Edit on the item's asset, or Edit Own when the actor created the item:
	 * FormController::allowEdit() in com_categories and com_fields.
	 *
	 * @param string $ownAsset A second asset Edit Own may come from (com_fields'
	 *                         GroupController also accepts it on the component).
	 */
	private function requireCoreEditOrOwn(User $actor, string $asset, int $ownerId, string $what, string $ownAsset = ''): void
	{
		if (!$actor->authorise('core.edit', $asset) && $ownerId > 0 && $ownerId === (int) $actor->id) {
			foreach (array_filter([$asset, $ownAsset]) as $candidate) {
				if ($actor->authorise('core.edit.own', $candidate)) {
					$this->requireCoreAction($actor, 'core.edit.own', $candidate, $what);

					return;
				}
			}
		}

		$this->requireCoreAction($actor, 'core.edit', $asset, $what);
	}

	/**
	 * The answer after AdminModel::publish(…, -2): the model quietly drops ids
	 * it doesn't change (checked out by someone else, already in the trash, the
	 * default home page), so say which ones instead of reporting them trashed.
	 *
	 * @param int[]             $ids  asked for
	 * @param array<int, mixed> $left the ids the model changed
	 * @return array<string, mixed>
	 */
	private static function coreTrashResult(array $ids, array $left): array
	{
		$trashed = array_values(array_map('intval', $left));
		$skipped = array_values(array_diff($ids, $trashed));
		$result  = ['ok' => true, 'trashed' => $trashed, 'permanent' => false];

		if ($skipped !== []) {
			$result['not_changed'] = $skipped;
			$result['note']        = 'Joomla left the not_changed ones as they were: already in the trash, checked out by someone else, or the default home page.';
		}

		return $result;
	}

	/**
	 * For a tool that trashes and deletes for good in one call: refuse before
	 * the delete when Joomla left some out of the trash (it skips what someone
	 * else has checked out without an error), so nothing is deleted halfway.
	 *
	 * @param int[] $ids
	 */
	private function requireAllTrashed(string $table, string $stateColumn, array $ids, string $component): void
	{
		$states = $this->coreStates($table, $stateColumn, $ids);
		$kept   = array_keys(array_filter($states, static fn (int $state): bool => $state !== -2));

		if ($kept !== []) {
			$trash = array_values(array_diff(array_keys($states), $kept));

			throw new McpException(-32602, 'Nothing was deleted. ' . $component . ' left ' . implode(', ', $kept)
				. ' out of the trash, most likely checked out by someone else.'
				. ($trash === [] ? '' : ' Now in the trash: ' . implode(', ', $trash) . '.'));
		}
	}

	/**
	 * Joomla deletes these only from the trash and stops at the first one that
	 * isn't there, after it deleted the ones before it. So look first.
	 *
	 * @param int[] $ids
	 */
	private function requireInTrash(string $table, string $stateColumn, array $ids, string $noun): void
	{
		$kept = array_keys(array_filter($this->coreStates($table, $stateColumn, $ids), static fn (int $state): bool => $state !== -2));

		if ($kept !== []) {
			throw new McpException(-32602, 'Nothing was deleted. Not in the trash: ' . $noun . ' ' . implode(', ', $kept)
				. '. Joomla deletes for good only what is in the trash. Call this tool without permanent first to trash, then again with permanent: true.');
		}
	}

	/**
	 * AdminModel::delete(), one id at a time, looking at the table instead of
	 * at its answer: on Joomla 6 it stops and still returns true at the first
	 * row it can't load, for example a child that went with its parent.
	 *
	 * @param int[] $ids existing ids
	 * @return array{warning?: string} for the answer: an error that came up after an item was gone
	 */
	private function coreDeleteForGood(User $actor, object $model, string $table, string $stateColumn, array $ids, string $component, string $key = 'id'): array
	{
		$late = [];

		foreach ($ids as $id) {
			if ($this->coreStates($table, $stateColumn, [$id], $key) === []) {
				continue;
			}

			$pks = [$id];

			try {
				$reason = $model->delete($pks) ? '' : ($this->coreModelReason($model) ?: 'no reason given');
			} catch (\Throwable $e) {
				$reason = $this->exceptionTextForClient($e, $actor);
			}

			if ($this->coreStates($table, $stateColumn, [$id], $key) !== []) {
				throw new \RuntimeException($this->coreDeleteStopped($table, $stateColumn, $ids, $component, $reason, $key));
			}

			if ($reason !== '') {
				$late[] = $id . ': ' . rtrim(trim(strip_tags($reason)), '.') . '.';
			}
		}

		return $late === [] ? [] : ['warning' => 'Deleted, but ' . $component . ' or a plugin then reported an error, so something that belongs to it may be left behind. ' . implode(' ', $late)];
	}

	/** Why a model refused: its own error, or what it put in the message queue instead. */
	private function coreModelReason(object $model): string
	{
		$error = method_exists($model, 'getError') ? trim((string) $model->getError()) : '';

		if ($error !== '') {
			return $error;
		}

		$queued = [];

		foreach ((array) Factory::getApplication()->getMessageQueue() as $message) {
			$text = trim((string) ($message['message'] ?? ''));

			if ($text !== '' && in_array($message['type'] ?? '', ['error', 'warning'], true)) {
				$queued[] = $text;
			}
		}

		return implode(' ', array_unique($queued));
	}

	/**
	 * What really happened when the model stopped a permanent delete.
	 *
	 * @param int[] $ids
	 */
	private function coreDeleteStopped(string $table, string $stateColumn, array $ids, string $component, string $reason, string $key = 'id'): string
	{
		$states = $this->coreStates($table, $stateColumn, $ids, $key);
		$gone   = array_values(array_diff($ids, array_keys($states)));
		$reason = trim(strip_tags($reason));

		return $component . ' refused the permanent delete' . ($reason !== '' ? ': ' . rtrim($reason, '.') : '') . '. '
			. ($gone === [] ? 'Nothing was deleted for good.' : 'Deleted: ' . implode(', ', $gone) . '.')
			. ($states === [] ? '' : ' Still there: ' . implode(', ', array_map(
				static fn (int $id, int $state): string => $id . ($state === -2 ? ' (in the trash)' : ''),
				array_keys($states),
				$states
			)) . '.');
	}

	/** @return array<int, int> id => state, for the ids that exist */
	private function coreStates(string $table, string $stateColumn, array $ids, string $key = 'id'): array
	{
		$db = $this->db;

		return array_map('intval', $db->setQuery(
			$db->getQuery(true)->select($db->quoteName([$key, $stateColumn]))->from($db->quoteName($table))
				->whereIn($db->quoteName($key), array_map('intval', $ids))
		)->loadAssocList($key, $stateColumn) ?: []);
	}

	/**
	 * Joomla's edit forms (ModuleModel, menu ItemModel, …) unset published,
	 * ordering and the publishing dates for anyone without Edit State, so the
	 * admin screen never saves them. Refuse them here instead of dropping
	 * them silently: the caller sees why. A value equal to the stored one
	 * ($current) is not a change and passes.
	 *
	 * @param array<string, mixed> $supplied state field => value the caller sent
	 * @param array<string, mixed> $current  state field => stored value ([] for a new item)
	 */
	private function requireCoreStateFields(User $actor, string $asset, array $supplied, array $current, string $what): void
	{
		$changed = [];

		foreach ($supplied as $field => $value) {
			if (!array_key_exists($field, $current) || !is_scalar($value) || (string) $current[$field] !== (string) $value) {
				$changed[] = $field;
			}
		}

		if ($changed === [] || $actor->authorise('core.edit.state', $asset)) {
			return;
		}

		throw new McpException(-32002, 'Permission denied: nothing was saved. Setting ' . implode(', ', $changed) . ' on '
			. $what . ' needs Joomla\'s Edit State permission on ' . $asset . ', the same as in the Joomla admin (its edit '
			. 'form drops these fields without it). Leave ' . (count($changed) === 1 ? 'it' : 'them') . ' out to save the rest.');
	}

	/**
	 * A title as Joomla's edit forms store it: their default text filter takes
	 * the tags out. For tools that don't save through the form. Joomla prints
	 * some titles unescaped (a template style's, on the menu item screen), so
	 * an unfiltered one would run as script there.
	 */
	private function coreCleanTitle(mixed $title, string $argument = 'title'): string
	{
		$clean = is_scalar($title) ? trim((string) InputFilter::getInstance()->clean((string) $title, 'STRING')) : '';

		if ($clean === '') {
			throw new McpException(-32602, 'Nothing was saved. ' . $argument . ' is empty once the tags are taken out, as Joomla\'s own form does.');
		}

		if (mb_strlen($clean) > 255) {
			throw new McpException(-32602, 'Nothing was saved. ' . $argument . ' is longer than 255 characters.');
		}

		return $clean;
	}

	/** The title as saved: Joomla's form filter may have changed the one sent. */
	private function coreSavedTitle(string $table, int $id, string $sent): string
	{
		$db    = $this->db;
		$saved = $db->setQuery($db->getQuery(true)->select($db->quoteName('title'))->from($db->quoteName($table))
			->where($db->quoteName('id') . ' = ' . $id))->loadResult();

		return $saved !== null ? (string) $saved : $sent;
	}

	/**
	 * The component an asset belongs to: "com_scheduler" for
	 * "com_scheduler.task.5". Empty for assets outside a component (root.1).
	 */
	private function coreAclComponent(string $asset): string
	{
		$component = strtolower(explode('.', $asset, 2)[0]);

		return preg_match('/^com_[a-z0-9_]+$/', $component) === 1 ? $component : '';
	}
}
