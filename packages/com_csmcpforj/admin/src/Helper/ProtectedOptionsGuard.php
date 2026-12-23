<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/**
 * Keeps MCP for J's protections for Super Users.
 *
 * Joomla lets a site owner hand "Configure Options Only" (core.options) or
 * "Configure ACL & Options" (core.admin) on MCP for J to people who are not
 * Super Users. Those people may tune MCP for J, but not switch off what keeps
 * the site safe from an AI app: the restricted-tool switches, read-only mode,
 * the per-group tool limits, OAuth sign-in, SVG uploads, the token reset on a
 * password change, logging, where support requests go, and where the add-on
 * catalog comes from.
 *
 * So when MCP for J's extension row is saved (onExtensionBeforeSave) by
 * anyone who is not a Super User, every protection key is put back to its
 * stored value (or the config.xml default when none is stored). Same merge
 * pattern as ProParamsGuard. Every change a Super User makes to these keys is
 * written to the Logs, old and new value, as an audit trail.
 *
 * merge(), changes() and defaultsFromXml() have no Joomla dependency, so
 * tests/protected-options-test.php runs them with plain PHP.
 */
final class ProtectedOptionsGuard
{
	public const COMPONENT = 'com_csmcpforj';

	/** Protection keys by name. Every allow_* and oauth_* key counts too. */
	public const PROTECTION_KEYS = [
		'read_only_mode',
		'mcp_own_permissions_only',
		'tool_access_rules',
		'media_allow_svg',
		'reset_token_on_password_change',
		'log_level',
		'log_arguments',
		'log_retention_days',
		'support_email',
		'support_url',
		'catalog_url',
		'rules',
	];

	/** Longest value written to the log for one key. */
	private const LOG_VALUE_CHARS = 200;

	public static function isProtectionKey(string $key): bool
	{
		return \in_array($key, self::PROTECTION_KEYS, true)
			|| str_starts_with($key, 'allow_')
			|| str_starts_with($key, 'oauth_');
	}

	/**
	 * The params to store for a saver who is not a Super User: what was
	 * posted, with every stored protection key put back (posted or not). A
	 * protection key that was posted but was never stored gets the config.xml
	 * default, which is what the Options screen shows for it, or is removed.
	 *
	 * @param  array<string,mixed> $posted
	 * @param  array<string,mixed> $stored
	 * @param  array<string,mixed> $defaults
	 * @return array<string,mixed>
	 */
	public static function merge(array $posted, array $stored, array $defaults = []): array
	{
		foreach (array_keys($posted) as $key) {
			if (!self::isProtectionKey((string) $key) || \array_key_exists($key, $stored)) {
				continue;
			}

			if (\array_key_exists($key, $defaults)) {
				$posted[$key] = $defaults[$key];
			} else {
				unset($posted[$key]);
			}
		}

		foreach ($stored as $key => $value) {
			if (self::isProtectionKey((string) $key)) {
				$posted[$key] = $value;
			}
		}

		return $posted;
	}

	/**
	 * The protection keys whose posted value differs from the value in force
	 * (stored, else default), as key => [old, new] for the log. A key that
	 * wasn't posted is no change.
	 *
	 * @param  array<string,mixed> $posted
	 * @param  array<string,mixed> $stored
	 * @param  array<string,mixed> $defaults
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function changes(array $posted, array $stored, array $defaults = []): array
	{
		$changes = [];

		foreach ($posted as $key => $value) {
			$key = (string) $key;

			if (!self::isProtectionKey($key)) {
				continue;
			}

			$old = self::text(\array_key_exists($key, $stored) ? $stored[$key] : ($defaults[$key] ?? ''));
			$new = self::text($value);

			if ($old !== $new) {
				$changes[$key] = [$old, $new];
			}
		}

		return $changes;
	}

	/**
	 * "key: old → new; ..." for the log, each value shortened.
	 *
	 * @param  array<string,array{0:string,1:string}> $changes
	 */
	public static function describe(array $changes): string
	{
		$parts = [];

		foreach ($changes as $key => [$old, $new]) {
			$parts[] = $key . ': ' . self::short($old) . ' → ' . self::short($new);
		}

		return implode('; ', $parts);
	}

	/**
	 * Default values of the top-level fields in a config.xml (field name =>
	 * default), for keys that have never been stored.
	 *
	 * @return array<string,string>
	 */
	public static function defaultsFromXml(string $path): array
	{
		if (!is_file($path)) {
			return [];
		}

		$xml = @simplexml_load_file($path);

		if ($xml === false) {
			return [];
		}

		$defaults = [];

		// Direct children of a fieldset only: subform fields are not params.
		foreach ($xml->xpath('/config/fieldset/field[@default]') ?: [] as $field) {
			$defaults[(string) $field['name']] = (string) $field['default'];
		}

		return $defaults;
	}

	/**
	 * Apply the guard to an Extension table that is about to be stored. Does
	 * nothing for any other extension.
	 *
	 * @return array{kept: array<string,array{0:string,1:string}>, changed: array<string,array{0:string,1:string}>}
	 *         kept: changes refused (saver is not a Super User);
	 *         changed: changes let through (Super User), for the audit log.
	 */
	public static function protectTable(object $table, bool $isSuperUser): array
	{
		if ((string) ($table->type ?? '') !== 'component' || (string) ($table->element ?? '') !== self::COMPONENT) {
			return ['kept' => [], 'changed' => []];
		}

		$posted   = $table->params ?? '';
		$posted   = \is_array($posted) ? $posted : (json_decode((string) $posted, true) ?: []);
		$stored   = self::storedParams();
		$defaults = self::defaultsFromXml(JPATH_ADMINISTRATOR . '/components/' . self::COMPONENT . '/config.xml');
		$changes  = self::changes($posted, $stored, $defaults);

		if ($isSuperUser) {
			return ['kept' => [], 'changed' => $changes];
		}

		$table->params = json_encode((object) self::merge($posted, $stored, $defaults), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		return ['kept' => $changes, 'changed' => []];
	}

	private static function text(mixed $value): string
	{
		if (\is_object($value)) {
			$value = json_decode((string) json_encode($value), true);
		}

		if (\is_array($value)) {
			// The form posts numbers as strings; the database may hold either.
			array_walk_recursive($value, static function (mixed &$item): void {
				$item = \is_bool($item) ? (string) (int) $item : (string) $item;
			});
		}

		$text = \is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		return trim((string) preg_replace('/\s+/u', ' ', $text));
	}

	private static function short(string $value): string
	{
		if ($value === '') {
			return '(empty)';
		}

		return mb_strlen($value) > self::LOG_VALUE_CHARS ? mb_substr($value, 0, self::LOG_VALUE_CHARS) . '…' : $value;
	}

	/**
	 * The component's params straight from the database (ComponentHelper's
	 * copy can be stale within a request).
	 *
	 * @return array<string,mixed>
	 */
	private static function storedParams(): array
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$q  = $db->getQuery(true)
			->select($db->quoteName('params'))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote('component'))
			->where($db->quoteName('element') . ' = ' . $db->quote(self::COMPONENT));

		return json_decode((string) ($db->setQuery($q)->loadResult() ?? ''), true) ?: [];
	}
}
