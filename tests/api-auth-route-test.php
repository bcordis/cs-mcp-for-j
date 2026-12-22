<?php

/**
 * The api-authentication plugin accepts an MCP for J OAuth token only when
 * Joomla's API router routed the request to com_csmcpforj / mcp / handle AND
 * the raw request path is exactly the endpoint path. Offline: the Joomla
 * classes it uses are stand-ins below, OAuthServer accepts one fixed token.
 *
 * The route check is the one that stops a Host header that changes Joomla's
 * own idea of the path (Joomla's router matches on the URI it builds from
 * Host + REQUEST_URI), so both checks are tested on their own here.
 *
 * Run: php tests/api-auth-route-test.php
 */

declare(strict_types=1);

namespace Joomla\Event {
	interface SubscriberInterface {}
}

namespace Joomla\CMS\Plugin {
	abstract class CMSPlugin
	{
		public $app;

		public function getApplication()
		{
			return $this->app;
		}
	}
}

namespace Joomla\CMS\Authentication {
	class Authentication
	{
		public const STATUS_SUCCESS = 1;
		public const STATUS_FAILURE = 4;
		public const STATUS_DENIED  = 8;
	}

	class AuthenticationResponse
	{
		public $status = 0;
		public $type = '';
		public $error_message = '';
		public $username = '';
		public $email = '';
		public $fullname = '';
		public $timezone = '';
		public $language = '';
	}
}

namespace Joomla\CMS\Event\User {
	class AuthenticationEvent
	{
		public bool $stopped = false;

		public function __construct(public \Joomla\CMS\Authentication\AuthenticationResponse $response) {}

		public function getAuthenticationResponse()
		{
			return $this->response;
		}

		public function stopPropagation(): void
		{
			$this->stopped = true;
		}
	}
}

namespace Joomla\CMS\User {
	interface UserFactoryInterface {}

	class User
	{
		public $id = 42;
		public $username = 'admin';
		public $email = 'a@example.invalid';
		public $name = 'Admin';
		public $block = 0;
		public $requireReset = 0;

		public function getParam($k, $d = null)
		{
			return $d;
		}
	}
}

namespace Joomla\CMS {
	class Factory
	{
		public static function getContainer()
		{
			return new class {
				public function get($id)
				{
					return new class {
						public function loadUserById(int $id)
						{
							return new \Joomla\CMS\User\User();
						}
					};
				}
			};
		}
	}
}

namespace Joomla\CMS\Uri {
	class Uri
	{
		public static string $base = '/api';

		public static function base(bool $pathOnly = false): string
		{
			return self::$base;
		}
	}
}

namespace Cybersalt\Component\Csmcpforj\Administrator\OAuth {
	class OAuthServer
	{
		public const ACCESS_PREFIX = 'mcpj_at_';

		public static function validateAccessToken(string $token): ?array
		{
			return $token === 'mcpj_at_good' ? ['user_id' => 42] : null;
		}
	}
}

namespace {
	define('_JEXEC', 1);

	require dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/Helper/McpEndpointPath.php';
	require dirname(__DIR__) . '/packages/plg_api-authentication_csmcpforj/src/Extension/Csmcpforj.php';

	use Cybersalt\Plugin\ApiAuthentication\Csmcpforj\Extension\Csmcpforj;
	use Joomla\CMS\Authentication\Authentication;
	use Joomla\CMS\Authentication\AuthenticationResponse;
	use Joomla\CMS\Event\User\AuthenticationEvent;

	$pass = 0;
	$fail = 0;

	$check = static function (string $name, bool $ok, string $got = '') use (&$pass, &$fail): void {
		if ($ok) {
			$pass++;

			return;
		}

		$fail++;
		fwrite(STDERR, "FAIL: $name" . ($got !== '' ? " (got: $got)" : '') . "\n");
	};

	/** The API application as the plugin sees it after Joomla's router ran. */
	$makeApp = static function (string $client, array $route, string $requestUri, string $auth): object {
		$server = new class (['REQUEST_URI' => $requestUri, 'HTTP_AUTHORIZATION' => $auth]) {
			public function __construct(private array $v) {}

			public function get($k, $d = null, $filter = 'cmd')
			{
				return $this->v[$k] ?? $d;
			}
		};

		$input = new class ($route, $server) {
			public function __construct(private array $route, public object $server) {}

			public function getCmd($k, $d = '')
			{
				return $this->route[$k] ?? $d;
			}
		};

		return new class ($client, $input) {
			public function __construct(private string $client, private object $input) {}

			public function isClient(string $c): bool
			{
				return $c === $this->client;
			}

			public function getInput()
			{
				return $this->input;
			}

			public function get($k, $d = null)
			{
				return $d;
			}
		};
	};

	$mcp    = ['option' => 'com_csmcpforj', 'controller' => 'mcp', 'task' => 'handle'];
	$users  = ['option' => 'com_users', 'controller' => 'users', 'task' => 'add'];
	$plugin = (new ReflectionClass(Csmcpforj::class))->newInstanceWithoutConstructor();

	// [label, client, route the router picked, REQUEST_URI, Authorization, base path, expected status (0 = left alone)]
	foreach ([
		['MCP route + endpoint path + good token', 'api', $mcp, '/api/index.php/v1/mcp', 'Bearer mcpj_at_good', '/api', Authentication::STATUS_SUCCESS],
		['MCP route + endpoint path with a query string', 'api', $mcp, '/api/index.php/v1/mcp?x=1', 'Bearer mcpj_at_good', '/api', Authentication::STATUS_SUCCESS],
		['subfolder site', 'api', $mcp, '/sub/api/index.php/v1/mcp', 'Bearer mcpj_at_good', '/sub/api', Authentication::STATUS_SUCCESS],
		['MCP route + endpoint path + bad token', 'api', $mcp, '/api/index.php/v1/mcp', 'Bearer mcpj_at_bad', '/api', Authentication::STATUS_FAILURE],
		['users route, endpoint path in the query', 'api', $users, '/api/index.php/v1/users?x=/api/index.php/v1/mcp', 'Bearer mcpj_at_good', '/api', 0],
		['users route, REQUEST_URI = endpoint (Host changed Joomla\'s path)', 'api', $users, '/api/index.php/v1/mcp', 'Bearer mcpj_at_good', '/api', 0],
		['no route vars at all', 'api', [], '/api/index.php/v1/mcp', 'Bearer mcpj_at_good', '/api', 0],
		['MCP option but another task', 'api', ['task' => 'other'] + $mcp, '/api/index.php/v1/mcp', 'Bearer mcpj_at_good', '/api', 0],
		['MCP route, path is another address', 'api', $mcp, '/api/index.php/v1/users', 'Bearer mcpj_at_good', '/api', 0],
		['MCP route, path only ends with the endpoint', 'api', $mcp, '/x/api/index.php/v1/mcp', 'Bearer mcpj_at_good', '/api', 0],
		['MCP route, dot segments', 'api', $mcp, '/api/index.php/v1/mcp/../users', 'Bearer mcpj_at_good', '/api', 0],
		['site application', 'site', $mcp, '/api/index.php/v1/mcp', 'Bearer mcpj_at_good', '/api', 0],
		['Joomla API token (not ours) left alone', 'api', $mcp, '/api/index.php/v1/mcp', 'Bearer c2hhMjU2OjE6YWJj', '/api', 0],
		['Basic auth left alone', 'api', $mcp, '/api/index.php/v1/mcp', 'Basic YTpi', '/api', 0],
	] as [$label, $client, $route, $uri, $auth, $base, $want]) {
		\Joomla\CMS\Uri\Uri::$base = $base;
		$plugin->app = $makeApp($client, $route, $uri, $auth);
		$event       = new AuthenticationEvent(new AuthenticationResponse());
		$plugin->onUserAuthenticate($event);
		$got = $event->getAuthenticationResponse()->status;
		$check($label, $got === $want && ($want === Authentication::STATUS_SUCCESS) === $event->stopped, 'status ' . $got . ($event->stopped ? ', stopped' : ''));
	}

	echo "api-auth-route: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
