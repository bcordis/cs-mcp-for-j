<?php

/**
 * The MCP permission gates (PermissionHelper::requireUse / requireWrite /
 * mayUse, used by every MCP call and the OAuth sign-in page) with the option
 * "Only MCP for J's own permissions count" (mcp_own_permissions_only):
 *
 *   - No (default): Use / Write through MCP endpoint, or Access
 *     Administration Interface / Configure ACL & Options on MCP for J, pass.
 *   - Yes: only Use / Write through MCP endpoint pass, so a Denied holds.
 *
 * Super Users pass either way. Offline: stubs for Joomla's User, Text and
 * ComponentHelper below.
 *
 * Run: php tests/permission-gate-test.php
 */

declare(strict_types=1);

namespace Joomla\CMS\Language {
	class Text
	{
		public static function _(string $key): string
		{
			return $key;
		}
	}
}

namespace Joomla\CMS\Component {
	class ComponentHelper
	{
		public static array $params = [];

		public static function getParams(string $option): object
		{
			return new class (self::$params) {
				public function __construct(private array $p)
				{
				}

				public function get(string $key, $default = null)
				{
					return $this->p[$key] ?? $default;
				}
			};
		}
	}
}

namespace Joomla\CMS\User {
	class User
	{
		public bool $guest = false;
		public bool $super = false;
		public array $grants = [];

		public function authorise($action, $assetname = null)
		{
			return $this->super || ($this->grants[$action] ?? false);
		}
	}
}

namespace {
	define('_JEXEC', 1);

	$src = dirname(__DIR__) . '/packages/com_csmcpforj/admin/src';

	require $src . '/MCP/McpException.php';
	require $src . '/Helper/PermissionHelper.php';

	use Cybersalt\Component\Csmcpforj\Administrator\Helper\PermissionHelper;
	use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
	use Joomla\CMS\Component\ComponentHelper;
	use Joomla\CMS\User\User;

	$pass = 0;
	$fail = 0;

	$check = static function (bool $ok, string $what) use (&$pass, &$fail): void {
		if ($ok) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL: $what\n";
		}
	};

	$gate = static function (string $which, User $user): ?int {
		try {
			$which === 'write' ? PermissionHelper::requireWrite($user) : PermissionHelper::requireUse($user);

			return null;
		} catch (McpException $e) {
			return $e->getCode();
		}
	};

	$user = static function (array $grants, bool $super = false, bool $guest = false): User {
		$u         = new User();
		$u->grants = $grants;
		$u->super  = $super;
		$u->guest  = $guest;

		return $u;
	};

	$admin  = $user(['core.manage' => true, 'csmcpforj.use' => false, 'csmcpforj.write' => false]);
	$reader = $user(['core.manage' => true, 'csmcpforj.use' => true, 'csmcpforj.write' => false]);
	$writer = $user(['csmcpforj.use' => true, 'csmcpforj.write' => true]);
	$super  = $user([], true);

	// 1. Default (option missing or No): today's behaviour.
	foreach ([[], ['mcp_own_permissions_only' => '0'], ['mcp_own_permissions_only' => 0]] as $params) {
		ComponentHelper::$params = $params;
		$check(!PermissionHelper::ownPermissionsOnly(), 'option off: ' . json_encode($params));
		$check($gate('use', $admin) === null && $gate('write', $admin) === null, 'option off: core.manage passes both gates');
		$check(PermissionHelper::mayUse($admin), 'option off: core.manage may sign in');
		$check($gate('write', $reader) === null, 'option off: core.manage still overrides a Write Denied (as before)');
	}

	// 2. Option Yes: only MCP for J's own permissions.
	foreach ([['mcp_own_permissions_only' => '1'], ['mcp_own_permissions_only' => 1]] as $params) {
		ComponentHelper::$params = $params;
		$check(PermissionHelper::ownPermissionsOnly(), 'option on: ' . json_encode($params));
		$check($gate('use', $admin) === -32002 && $gate('write', $admin) === -32002, 'option on: core.manage alone passes neither gate');
		$check(!PermissionHelper::mayUse($admin), 'option on: core.manage alone may not sign in');
		$compAdmin = $user(['core.admin' => true, 'core.manage' => true]);
		$check($gate('use', $compAdmin) === -32002, 'option on: component core.admin does not pass');
		$check($gate('use', $reader) === null && $gate('write', $reader) === -32002, 'option on: Use allowed, Write Denied holds');
		$check($gate('use', $writer) === null && $gate('write', $writer) === null, 'option on: Use + Write pass');
		$check($gate('use', $super) === null && $gate('write', $super) === null && PermissionHelper::mayUse($super), 'option on: Super User passes');
	}

	// 3. Guests, either way.
	ComponentHelper::$params = [];
	$check($gate('use', $user(['csmcpforj.use' => true], false, true)) === -32001, 'guest gets auth-required');
	$check(!PermissionHelper::mayUse($user(['csmcpforj.use' => true], false, true)), 'guest may not sign in');

	// 4. Wiring: the OAuth sign-in uses the same gate; the option is a protected key.
	$oauth = str_replace("\r\n", "\n", (string) file_get_contents($src . '/OAuth/OAuthServer.php'));
	$found = preg_match('/function userMayUseMcp\(.*?\n\t}\n/s', $oauth, $m);
	$check($found === 1 && str_contains($m[0], 'PermissionHelper::mayUse($user)') && !preg_match('/[\'"]core\.(manage|admin)[\'"]/', $m[0]), 'userMayUseMcp uses PermissionHelper::mayUse');
	$check(str_contains((string) file_get_contents($src . '/Helper/ProtectedOptionsGuard.php'), "'mcp_own_permissions_only'"), 'option is kept from non-Super-User saves');
	$config = (string) file_get_contents(dirname($src) . '/config.xml');
	$check((bool) preg_match('/name="mcp_own_permissions_only".*?default="0"/s', $config), 'option in config.xml, default No');

	echo "permission-gate-test: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
