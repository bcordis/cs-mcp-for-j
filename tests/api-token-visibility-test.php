<?php

/**
 * API token text goes back only to the token's owner or to a Super User, as
 * Joomla's User - Joomla API Token plugin shows it only to its owner. Checks
 * UsersAclTrait::mayReceiveApiTokenOf() and that the tools which mint a token
 * for someone use it before returning display_token.
 *
 * Run: php tests/api-token-visibility-test.php
 */

declare(strict_types=1);

namespace Joomla\CMS\User {
	class User
	{
		public function __construct(public int $id = 0, private bool $superUser = false)
		{
		}

		public function authorise(string $action, ?string $asset = null): bool
		{
			return $this->superUser && $action === 'core.admin';
		}
	}
}

namespace {
	define('_JEXEC', 1);

	$root = dirname(__DIR__);
	require $root . '/packages/plg_system_csmcpforj/src/Tools/Users/UsersAclTrait.php';

	use Joomla\CMS\User\User;

	final class TokenProbe
	{
		use \Cybersalt\Plugin\System\Csmcpforj\Tools\Users\UsersAclTrait;

		public function may(User $actor, int $userId): bool
		{
			return $this->mayReceiveApiTokenOf($actor, $userId);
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

	$probe = new TokenProbe();

	check($probe->may(new User(5), 5), 'owner gets their own token');
	check(!$probe->may(new User(5), 6), 'a users editor does not get someone else\'s token');
	check($probe->may(new User(1, true), 6), 'a Super User may get it');

	// Every tool that returns display_token must ask first.
	$dir = $root . '/packages/plg_system_csmcpforj/src/Tools';

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
		if ($file->getExtension() !== 'php') {
			continue;
		}

		$src = (string) file_get_contents($file->getPathname());

		if (preg_match("/\\\$\w+\['display_token'\]\s*=|'display_token'\s*=>/", $src)) {
			check(str_contains($src, 'mayReceiveApiTokenOf('), basename($file->getPathname()) . ' checks mayReceiveApiTokenOf before returning a token');
		}
	}

	echo "api-token-visibility-test: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
