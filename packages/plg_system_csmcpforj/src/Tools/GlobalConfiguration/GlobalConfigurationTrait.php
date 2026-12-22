<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\GlobalConfiguration;

\defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

/**
 * System → Global Configuration (#44). The settings, their tabs and their
 * types come from com_config's own form (forms/application.xml), so a new
 * Joomla setting appears without a change here.
 *
 * Never shown: passwords and the database connection. Never changed over
 * MCP: the database connection (a wrong value takes the site down), the
 * folder paths (logs, temp, cache, sessions), Permissions and Text Filters
 * (they decide who may do what; the permission tools cover the first).
 */
trait GlobalConfigurationTrait
{
	/** Shown only as "set" / "not set". */
	private static array $gcSecret = ['password', 'user', 'host', 'db', 'dbsslkey', 'dbsslcert', 'dbsslca', 'smtppass', 'proxy_pass', 'redis_server_auth', 'session_redis_server_auth'];

	/** Read-only over MCP, with the reason. */
	private static array $gcLocked = [
		'database'                => 'the database connection: a wrong value takes the whole site down',
		'permissions'             => 'Permissions: change them with set_component_permission, or in the Joomla admin',
		'filters'                 => 'the Text Filters decide who may post unfiltered HTML; change them in the Joomla admin',
		'tmp_path'                => 'a server folder path; change it in the Joomla admin',
		'log_path'                => 'a server folder path; change it in the Joomla admin',
		'cache_path'              => 'a server folder path; change it in the Joomla admin',
		'session_filesystem_path' => 'a server folder path; change it in the Joomla admin',
	];

	/** @return array<string, array{fieldset: string, type: string, label: string}> Keyed by setting name. */
	private function gcFields(): array
	{
		$xml = simplexml_load_file(JPATH_ADMINISTRATOR . '/components/com_config/forms/application.xml');
		$out = [];

		$this->app()->getLanguage()->load('com_config', JPATH_ADMINISTRATOR);

		foreach ($xml->fieldset as $fieldset) {
			foreach ($fieldset->field as $field) {
				$type = (string) $field['type'];

				if (in_array($type, ['note', 'hidden', 'spacer'], true)) {
					continue;
				}

				$out[(string) $field['name']] = [
					'fieldset' => (string) $fieldset['name'],
					'type'     => $type,
					'label'    => Text::_((string) $field['label']),
				];
			}
		}

		return $out;
	}

	private function gcLockReason(string $key, string $fieldset): ?string
	{
		$reason = self::$gcLocked[$key] ?? self::$gcLocked[$fieldset] ?? null;

		if ($reason !== null) {
			return $reason;
		}

		// Joomla 4+ has no form field for it, so it is refused as unknown anyway;
		// fetch_rendered_url trusts it as the site's own address, so it stays
		// out of reach even if a field for it ever appears.
		if ($key === 'live_site') {
			return 'the Live Site URL is the address fetch_rendered_url trusts as this site; set it in configuration.php';
		}

		// PHPMailer runs this path as a shell command (2.17.0 security review).
		if ($key === 'sendmail') {
			return 'the Sendmail path is run as a command on the server; change it in the Joomla admin';
		}

		// Where a stored password is sent: pointing the host elsewhere would hand
		// the password (and, for mail, every reset link) to that server.
		if (preg_match('/^(smtp(?!_?from)|proxy_|redis_server_|session_redis_server_|session_memcached_server_|memcached_server_)/', $key)
			&& !in_array($key, ['smtp_debug'], true)) {
			return 'a mail, proxy or cache server connection that uses a stored password; change it in the Joomla admin';
		}

		return null;
	}

	/** The value as shown to the AI app: secrets reduced to whether they are set. */
	private function gcShow(string $key, mixed $value, string $type): mixed
	{
		if ($type === 'password' || in_array($key, self::$gcSecret, true)) {
			return (string) $value !== '' ? '(set, hidden)' : '(not set)';
		}

		return $value;
	}

	/**
	 * configuration.php as it is on disk now: the JConfig class in memory is
	 * the one loaded at the start of this request.
	 */
	private function gcOnDisk(): array
	{
		$text = (string) @file_get_contents(JPATH_CONFIGURATION . '/configuration.php');
		$out  = [];

		if (preg_match_all('/public\s+\$(\w+)\s*=\s*(.*?);\s*$/m', $text, $m, PREG_SET_ORDER)) {
			foreach ($m as $row) {
				$raw = trim($row[2]);

				if (preg_match('/^\'(.*)\'$/s', $raw, $s)) {
					$out[$row[1]] = str_replace(["\\'", '\\\\'], ["'", '\\'], $s[1]);
				} elseif (preg_match('/^-?\d+$/', $raw)) {
					$out[$row[1]] = (int) $raw;
				} elseif ($raw === 'true' || $raw === 'false') {
					$out[$row[1]] = $raw === 'true';
				} else {
					$out[$row[1]] = $raw;
				}
			}
		}

		return $out;
	}
}
