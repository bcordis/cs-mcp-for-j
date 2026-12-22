<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\ApiAuthentication\Csmcpforj\Extension;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\McpEndpointPath;
use Cybersalt\Component\Csmcpforj\Administrator\OAuth\OAuthServer;
use Joomla\CMS\Authentication\Authentication;
use Joomla\CMS\Event\User\AuthenticationEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Event\SubscriberInterface;

/**
 * Authenticates MCP for Joomla OAuth access tokens on the MCP endpoint (#36).
 *
 * This has to be an api-authentication plugin: Joomla dispatches
 * onUserAuthenticate in an isolated dispatcher that loads only this plugin
 * group, so a system plugin never sees it. Running here means the normal
 * login path follows, including the core.login.api (Web Services Login)
 * check, so an OAuth token gets exactly the access an API token for the same
 * user would.
 *
 * It only ever acts on a token carrying the MCP for Joomla OAuth prefix, and
 * only on the MCP route: the token's audience is this site's MCP endpoint and
 * nothing else (RFC 8707). Any other credential is left alone for Joomla's
 * own token plugin.
 *
 * "The MCP route" means both: Joomla's API router chose MCP for J's MCP
 * controller for this request (sign-in runs after routing), and the request
 * path is exactly the endpoint path. Text anywhere else in the address (the
 * query string, say) never counts, so the token is never accepted for any
 * other part of Joomla's API.
 */
final class Csmcpforj extends CMSPlugin implements SubscriberInterface
{
	public static function getSubscribedEvents(): array
	{
		return ['onUserAuthenticate' => 'onUserAuthenticate'];
	}

	public function onUserAuthenticate(AuthenticationEvent $event): void
	{
		$app = $this->getApplication();

		if ($app === null || !$app->isClient('api') || !class_exists(OAuthServer::class) || !class_exists(McpEndpointPath::class)) {
			return;
		}

		$input  = $app->getInput();
		$server = $input->server;

		// MCP route only. Sign-in runs after routing, and Joomla's API router
		// overwrites option/controller/task with the route it matched on the
		// path, so these can't be set from the query string or body. This is
		// the check that matters; keep it.
		if ($input->getCmd('option') !== 'com_csmcpforj' || $input->getCmd('controller') !== 'mcp' || $input->getCmd('task') !== 'handle') {
			return;
		}

		// And the request path must be exactly the endpoint path. The query
		// string never counts.
		if (!McpEndpointPath::matches((string) $server->get('REQUEST_URI', '', 'raw'), Uri::base(true))) {
			return;
		}

		$auth = (string) $server->get('HTTP_AUTHORIZATION', '', 'string');

		if ($auth === '') {
			$auth = (string) $server->get('REDIRECT_HTTP_AUTHORIZATION', '', 'string');
		}

		if (stripos($auth, 'Bearer ') !== 0) {
			return;
		}

		$token = trim(substr($auth, 7));

		if (!str_starts_with($token, OAuthServer::ACCESS_PREFIX)) {
			return;
		}

		$response       = $event->getAuthenticationResponse();
		$response->type = 'MCPOAuth';
		$grant          = OAuthServer::validateAccessToken($token);

		if ($grant === null) {
			$response->status        = Authentication::STATUS_FAILURE;
			$response->error_message = 'Invalid or expired MCP OAuth access token.';

			return;
		}

		$user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $grant['user_id']);

		// Same rule as the token step (OAuthServer::loadActiveUser) and Joomla's own login:
		// the activation column is not checked. It can hold "0" on older accounts or a
		// pending password-reset token on a user who signs in normally (#40).
		if ((int) $user->id === 0 || $user->block || $user->requireReset) {
			$response->status = Authentication::STATUS_DENIED;

			return;
		}

		$response->status        = Authentication::STATUS_SUCCESS;
		$response->error_message = '';
		$response->username      = $user->username;
		$response->email         = $user->email;
		$response->fullname      = $user->name;
		$response->timezone      = $user->getParam('timezone', $app->get('offset', 'UTC'));
		$response->language      = $user->getParam('language', $app->get('language'));

		$event->stopPropagation();
	}
}
