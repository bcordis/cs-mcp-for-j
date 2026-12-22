<?php

/**
 * MCP for J's Permissions are changed by Super Users only. Joomla saves them
 * in two ways, both before any save event: with the Options form, and from
 * the Permissions tab one change at a time (application.store, JSON naming
 * the component as "comp"). This runs the system plugin's own onAfterRoute()
 * with stand-ins for the Joomla classes it uses:
 *  - form post by someone who is not a Super User: the rules are dropped;
 *  - single change by someone who is not a Super User: refused, whatever the
 *    task is called or how the component is written;
 *  - Super Users and other components: left alone.
 *
 * Run: php tests/permissions-guard-test.php
 */

declare(strict_types=1);

namespace Joomla\CMS\Plugin {
	class CMSPlugin
	{
		public $app;

		protected function getApplication()
		{
			return $this->app;
		}
	}
}

namespace Joomla\Database {
	trait DatabaseAwareTrait
	{
		protected function getDatabase()
		{
			return null;
		}
	}
}

namespace Joomla\Event {
	interface SubscriberInterface {}

	class Priority
	{
		public const MIN = -3;
	}
}

namespace Joomla\CMS\Language {
	class Text
	{
		public static function _($key)
		{
			return $key;
		}
	}
}

namespace Joomla\CMS\Response {
	class JsonResponse
	{
		public function __construct(public mixed $data = null) {}

		public function __toString(): string
		{
			return (string) json_encode(['success' => true, 'data' => $this->data]);
		}
	}
}

namespace Cybersalt\Component\Csmcpforj\Administrator\Log {
	class ActivityLog
	{
		public static array $rows = [];
		public static bool $broken = false;

		public static function warning(...$args): void
		{
			if (self::$broken) {
				throw new \RuntimeException('log broken');
			}

			self::$rows[] = $args[1];
		}
	}
}

namespace Cybersalt\Plugin\System\Csmcpforj\Helper {
	class TokenOnPasswordChange
	{
		public const QUERY_KEY = 'csmcpforj_token';
	}
}

namespace {
	define('_JEXEC', 1);

	final class Closed extends \Error {}

	final class In
	{
		public In $post;
		public In $json;

		public function __construct(public array $d) {}

		public function get($k, $default = null, $filter = 'cmd')
		{
			$v = $this->d[$k] ?? $default;

			// Joomla's default "cmd" filter.
			return $filter === 'cmd' && is_string($v) ? ltrim((string) preg_replace('/[^A-Z0-9_\.-]/i', '', $v), '.') : $v;
		}

		public function getCmd($k, $default = '')
		{
			return $this->get($k, $default);
		}

		public function set($k, $v): void
		{
			$this->d[$k] = $v;
		}
	}

	final class U
	{
		public int $guest = 0;
		public int $id = 9;
		public string $username = 'delegate';

		public function __construct(private bool $super) {}

		public function authorise($action, $asset = null): bool
		{
			// The delegated admin has core.admin on MCP for J only.
			return $this->super || $asset === 'com_csmcpforj';
		}
	}

	final class App
	{
		public In $input;
		public string $mimeType = '';
		public array $messages = [];

		public function __construct(public string $client, public U $user) {}

		public function isClient($c): bool { return $c === $this->client; }

		public function getIdentity(): U { return $this->user; }

		public function enqueueMessage($m, $t): void { $this->messages[] = $m; }

		public function setHeader(...$a): void {}

		public function sendHeaders(): void {}

		public function close(): void { throw new Closed('closed'); }
	}

	$root = dirname(__DIR__);
	require $root . '/packages/com_csmcpforj/admin/src/Helper/ProtectedOptionsGuard.php';
	require $root . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php';

	use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
	use Cybersalt\Plugin\System\Csmcpforj\Extension\Csmcpforj;

	$pass = 0;
	$fail = 0;

	$check = static function (string $what, bool $ok, string $got = '') use (&$pass, &$fail): void {
		if ($ok) {
			$pass++;

			return;
		}

		$fail++;
		echo "FAIL: $what" . ($got !== '' ? " (got: $got)" : '') . "\n";
	};

	/** @return array{0: bool, 1: string, 2: App} refused (application closed), output, the application */
	$run = static function (array $input, array $json = [], bool $super = false, string $client = 'administrator'): array {
		$app              = new App($client, new U($super));
		$app->input       = new In($input);
		$app->input->post = new In($input);
		$app->input->json = new In($json);
		$plugin           = (new ReflectionClass(Csmcpforj::class))->newInstanceWithoutConstructor();
		$plugin->app      = $app;
		ActivityLog::$rows = [];
		$closed            = false;
		ob_start();

		// Joomla's close() ends PHP; here it throws an Error, which the
		// plugin's own catch would swallow, so note that it was reached.
		try {
			$guard = new ReflectionMethod(Csmcpforj::class, 'guardPermissionsPost');
			$guard->invoke($plugin);
		} catch (Closed $e) {
			$closed = true;
		}

		return [$closed, (string) ob_get_clean(), $app];
	};

	$change = ['action' => 'csmcpforj.privileged', 'rule' => 4, 'value' => 1, 'title' => 'x'];
	$store  = ['option' => 'com_config', 'task' => 'application.store', 'format' => 'json'];

	// 1. One change from the Permissions tab.
	[$closed, $out, $app] = $run($store, ['comp' => 'com_csmcpforj'] + $change);
	$check('single change refused', $closed);
	$check('single change: logged', ActivityLog::$rows === ['auth.protection_kept'], json_encode(ActivityLog::$rows));
	$check('single change: JSON answer with a message', $out === '{"success":true,"data":false}' && $app->messages === ['JERROR_ALERTNOAUTHOR'] && $app->mimeType === 'application/json', $out);

	foreach (['COM_CSMCPFORJ', 'com_csmcpforj.something.1', ' com_csmcpforj ', '.com_csmcpforj', "com_\u{200B}csmcpforj"] as $comp) {
		$check('refused for comp ' . json_encode($comp), $run($store, ['comp' => $comp] + $change)[0]);
	}

	foreach ([
		'other spelling of the task' => ['task' => 'Application.STORE'],
		'task and controller apart'  => ['task' => 'store', 'controller' => 'application'],
		'behind another component'   => ['task' => 'store', 'controller' => 'application', 'view' => 'component', 'component' => 'com_other'],
	] as $label => $how) {
		$check('refused, ' . $label, $run($how + ['option' => 'com_config'], ['comp' => 'com_csmcpforj'] + $change)[0]);
	}

	$check('refused with the option in capitals', $run(['option' => 'COM_CONFIG'] + $store, ['comp' => 'com_csmcpforj'] + $change)[0]);

	ActivityLog::$broken = true;
	$check('refused even when the log fails', $run($store, ['comp' => 'com_csmcpforj'] + $change)[0]);
	ActivityLog::$broken = false;

	$check('Super User: left alone', !$run($store, ['comp' => 'com_csmcpforj'] + $change, true)[0] && ActivityLog::$rows === []);
	$check('another component: left alone', !$run($store, ['comp' => 'com_content'] + $change)[0] && ActivityLog::$rows === []);
	$check('a component whose name only starts the same: left alone', !$run($store, ['comp' => 'com_csmcpforjx'] + $change)[0]);
	$check('another option: left alone', !$run(['option' => 'com_other'] + $store, ['comp' => 'com_csmcpforj'] + $change)[0]);

	// 2. The Options form.
	$form = ['option' => 'com_config', 'component' => 'com_csmcpforj', 'task' => 'component.save',
		'jform' => ['rules' => ['csmcpforj.privileged' => [4 => 1]], 'params' => ['rules' => 'x', 'log_level' => 'all']]];
	[$closed, , $app] = $run($form);
	$check('form: rules dropped, the rest kept', !$closed && $app->input->d['jform'] === ['params' => ['log_level' => 'all']] && $app->input->post->d['jform'] === ['params' => ['log_level' => 'all']]);
	$check('form: logged', ActivityLog::$rows === ['auth.protection_kept']);
	[, , $app] = $run($form, [], true);
	$check('form: a Super User\'s rules stay', isset($app->input->d['jform']['rules']) && ActivityLog::$rows === []);
	[, , $app] = $run(['component' => 'com_other'] + $form);
	$check('form: another component\'s rules stay', isset($app->input->d['jform']['rules']));

	// 3. Wiring.
	$src = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php');
	$check('onAfterRoute runs it', (bool) preg_match('/public function onAfterRoute\(\): void.{0,600}\$this->guardPermissionsPost\(\);/s', $src));

	echo "permissions-guard: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
