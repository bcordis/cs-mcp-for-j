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

	echo "core-acl-test: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
