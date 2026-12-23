<?php

/**
 * CoreAclTrait::requireCoreAction() must ask for the component's admin screen
 * permission (Access Administration Interface, or Configure ACL & Options for
 * Privacy) before the action itself, as Joomla's admin dispatchers do. Without
 * it, accounts that get Create / Edit / Delete from Joomla's default root rules
 * could act on components whose screen they cannot open.
 *
 * Run: php tests/core-acl-test.php
 */

declare(strict_types=1);

namespace Joomla\CMS\User {
	class User
	{
		public int $id = 0;

		/** @param array<string, list<string>> $grants asset => actions */
		public function __construct(private array $grants = [], private bool $superUser = false)
		{
		}

		public function authorise(string $action, ?string $asset = null): bool
		{
			return $this->superUser || \in_array($action, $this->grants[(string) $asset] ?? [], true);
		}
	}
}

namespace {
	define('_JEXEC', 1);

	$root = dirname(__DIR__);
	require $root . '/packages/com_csmcpforj/admin/src/MCP/McpException.php';
	require $root . '/packages/plg_system_csmcpforj/src/Tools/CoreAclTrait.php';

	use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
	use Joomla\CMS\User\User;

	final class CoreAclProbe
	{
		use \Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;

		public function allowed(User $actor, string $action, string $asset): bool
		{
			try {
				$this->requireCoreAction($actor, $action, $asset, 'test');

				return true;
			} catch (McpException $e) {
				return false;
			}
		}

		/** The message requireCoreItem() / requireCoreScreen() refuses with, '' when it passes. */
		public function itemMessage(User $actor, string $component): string
		{
			try {
				$this->requireCoreItem($actor, $component, 'category 12', 'edit');

				return '';
			} catch (McpException $e) {
				return $e->getMessage();
			}
		}

		public function screenAllowed(User $actor, string $component): bool
		{
			try {
				$this->requireCoreScreen($actor, $component, 'test');

				return true;
			} catch (McpException $e) {
				return false;
			}
		}

		public function trash(array $ids, array $left): array
		{
			return self::coreTrashResult($ids, $left);
		}

		public function stateAllowed(User $actor, string $asset, array $supplied, array $current): bool
		{
			try {
				$this->requireCoreStateFields($actor, $asset, $supplied, $current, 'test');

				return true;
			} catch (McpException $e) {
				return false;
			}
		}

		public function editAllowed(User $actor, string $asset, int $owner, string $ownAsset = ''): bool
		{
			try {
				$this->requireCoreEditOrOwn($actor, $asset, $owner, 'test', $ownAsset);

				return true;
			} catch (McpException $e) {
				return false;
			}
		}
	}

	$pass = 0;
	$fail = 0;

	function check(bool $ok, string $what): void
	{
		global $pass, $fail;

		if ($ok) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL: $what\n";
		}
	}

	$probe = new CoreAclProbe();

	// An Author: Create site-wide (root rules), no screen permission anywhere.
	$author = new User([
		'com_languages'        => ['core.create'],
		'com_scheduler'        => ['core.create'],
		'com_scheduler.task.5' => ['core.edit'],
	]);
	check(!$probe->allowed($author, 'core.create', 'com_languages'), 'Create alone does not reach Languages');
	check(!$probe->allowed($author, 'core.create', 'com_scheduler'), 'Create alone does not reach Scheduled Tasks');
	check(!$probe->allowed($author, 'core.edit', 'com_scheduler.task.5'), 'an item asset still needs the screen on its component');

	// A Manager: screen on com_redirect plus the action.
	$manager = new User([
		'com_redirect'         => ['core.manage', 'core.create', 'core.edit.state'],
		'com_scheduler'        => ['core.manage'],
		'com_scheduler.task.5' => ['core.edit'],
	]);
	check($probe->allowed($manager, 'core.create', 'com_redirect'), 'screen + action is allowed');
	check($probe->allowed($manager, 'core.manage', 'com_redirect'), 'the screen permission itself is allowed');
	check(!$probe->allowed($manager, 'core.delete', 'com_redirect'), 'screen without the action is refused');
	check($probe->allowed($manager, 'core.edit', 'com_scheduler.task.5'), 'item action with the component screen is allowed');
	check(!$probe->allowed($manager, 'core.edit', 'com_scheduler.task.6'), 'item action missing on that item is refused');

	// Privacy's screen is Configure ACL & Options, not Access Administration Interface.
	$privacyManage = new User(['com_privacy' => ['core.manage', 'core.create']]);
	$privacyAdmin  = new User(['com_privacy' => ['core.admin', 'core.create']]);
	check(!$probe->allowed($privacyManage, 'core.create', 'com_privacy'), 'Privacy needs core.admin, core.manage is not enough');
	check($probe->allowed($privacyAdmin, 'core.create', 'com_privacy'), 'Privacy core.admin + create is allowed');
	check($probe->allowed($privacyAdmin, 'core.admin', 'com_privacy'), 'Privacy screen permission itself is allowed');

	// Assets outside a component keep the single check.
	check(!$probe->allowed($manager, 'core.admin', 'root.1'), 'root.1 core.admin refused without it');
	check($probe->allowed(new User(['root.1' => ['core.admin']]), 'core.admin', 'root.1'), 'root.1 core.admin needs no component screen');

	// Super Users pass everything, as before.
	$super = new User([], true);
	check($probe->allowed($super, 'core.create', 'com_languages'), 'Super User unchanged');
	check($probe->allowed($super, 'core.testrun', 'com_scheduler.task.9'), 'Super User unchanged on items');

	// #45: publishing fields need Edit State; an unchanged value is not a change.
	$noState = new User(['com_modules' => ['core.manage', 'core.edit'], 'com_modules.module.7' => ['core.edit']]);
	$noState->id = 42;
	$withState = new User(['com_modules' => ['core.manage'], 'com_modules.module.7' => ['core.edit', 'core.edit.state']]);
	check($probe->stateAllowed($noState, 'com_modules.module.7', [], ['published' => 1]), 'no state field sent: allowed');
	check($probe->stateAllowed($noState, 'com_modules.module.7', ['published' => 1], ['published' => 1]), 'same published value: allowed without Edit State');
	check(!$probe->stateAllowed($noState, 'com_modules.module.7', ['published' => 0], ['published' => 1]), 'changed published: refused without Edit State');
	check(!$probe->stateAllowed($noState, 'com_modules.module.7', ['publish_up' => '2030-01-01 00:00:00'], []), 'a date with no stored value: refused without Edit State');
	check(!$probe->stateAllowed($noState, 'com_modules.module.7', ['published' => [1]], ['published' => 1]), 'a non-scalar value counts as a change');
	check($probe->stateAllowed($withState, 'com_modules.module.7', ['published' => 0], ['published' => 1]), 'changed published: allowed with Edit State');

	// #45: Edit, or Edit Own on an item the actor created.
	$own = new User(['com_content' => ['core.manage'], 'com_content.category.9' => ['core.edit.own']]);
	$own->id = 42;
	check($probe->editAllowed($own, 'com_content.category.9', 42), 'Edit Own on own item: allowed');
	check(!$probe->editAllowed($own, 'com_content.category.9', 43), 'Edit Own on someone else\'s item: refused');
	check(!$probe->editAllowed($own, 'com_content.category.9', 0), 'Edit Own with no recorded owner: refused');
	check($probe->editAllowed($withState, 'com_modules.module.7', 0), 'Edit: allowed whatever the owner');
	$ownOnComponent = new User(['com_content' => ['core.manage', 'core.edit.own']]);
	$ownOnComponent->id = 42;
	check(!$probe->editAllowed($ownOnComponent, 'com_content.fieldgroup.9', 42), 'Edit Own on the component only: refused by default');
	check($probe->editAllowed($ownOnComponent, 'com_content.fieldgroup.9', 42, 'com_content'), 'Edit Own on the component counts where Joomla accepts it');
	check(!$probe->editAllowed($ownOnComponent, 'com_content.fieldgroup.9', 43, 'com_content'), 'but not on someone else\'s item');

	// An asset outside every component has no screen gate to pass: refused, for
	// Super Users too (the category root is system.category.1).
	$rootish = new User(['system.category.1' => ['core.edit', 'core.edit.state', 'core.delete'], 'system' => ['core.manage']]);
	check(!$probe->allowed($rootish, 'core.edit.state', 'system.category.1'), 'the root category is refused');
	check(!$probe->allowed($super, 'core.delete', 'system.category.1'), 'the root category is refused for a Super User');
	check(!$probe->allowed(new User(['root.1' => ['core.edit']]), 'core.edit', 'root.1'), 'root.1 is only for core.admin');
	check(!$probe->allowed($rootish, 'core.create', 'content'), 'an extension without com_ is refused');

	// The same words for a missing item and one on a screen they can't open.
	check($probe->itemMessage($author, '') !== '' && $probe->itemMessage($author, '') === $probe->itemMessage($author, 'com_languages'), 'missing and not allowed read the same');
	check($probe->itemMessage($manager, 'com_redirect') === '', 'an item on a screen they may open passes');
	check(str_contains($probe->itemMessage($super, ''), 'not found'), 'a Super User is told it does not exist');
	check($probe->screenAllowed($manager, 'com_redirect') && !$probe->screenAllowed($author, 'com_languages'), 'the screen gate alone');
	check(!$probe->screenAllowed($super, 'system'), 'the screen gate refuses what is not a component');

	check($probe->trash([4, 5], [4, 5]) === ['ok' => true, 'trashed' => [4, 5], 'permanent' => false], 'all trashed');
	check(($probe->trash([4, 5], [1 => 5])['not_changed'] ?? null) === [4], 'what Joomla skipped is reported');
	echo "core-acl-test: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
