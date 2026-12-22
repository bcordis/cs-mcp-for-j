<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/**
 * Saves that come in through Joomla's web services API can't change MCP for
 * J's protections.
 *
 * MCP for J's connections use ordinary Joomla API tokens, and the same token
 * also works on Joomla's own API. Without this guard an AI app holding one
 * could switch off what limits it (read-only mode, Tool access, logging, the
 * Restricted tools, OAuth settings, permissions) with
 * PATCH /api/index.php/v1/config/com_csmcpforj, or switch MCP for J's own
 * plugins off (PATCH /api/index.php/v1/plugins/<id>) so that no guard runs.
 *
 * So, for any save made in the API application:
 *  - com_csmcpforj's Options: every stored value is kept, except the short
 *    list an AI app may change anyway (OwnOptions::ALLOWED), and those only
 *    to a value set_mcp_for_j_options would accept (OwnOptions::validate()).
 *    A key that isn't stored and isn't on that list is not added.
 *  - MCP for J's own three plugins (system, webservices, api-authentication):
 *    enabled, access and params stay as stored.
 *  - Permissions: com_config's API stores posted "rules" before any save
 *    event, so the system plugin refuses that request outright
 *    (isPermissionsPatch(), onAfterApiRoute).
 *
 Scope: a Super User's token keeps every power Joomla's own API gives that
 * account; this guard is about MCP for J's settings. The README says to give
 * AI apps tokens of accounts that are not Super Users.
 *
 * A person on the Options screen (administrator application) is not
 * affected. set_mcp_for_j_options (an API request too) posts the stored
 * values plus its validated changes, so it works as before.
 *
 * The merge functions have no Joomla dependency, so
 * tests/api-save-guard-test.php runs them with plain PHP.
 */
final class ApiSaveGuard
{
	public const COMPONENT = 'com_csmcpforj';

	/** MCP for J's own plugins: [folder, element]. */
	public const OWN_PLUGINS = [
		['system', 'csmcpforj'],
		['webservices', 'csmcpforj'],
		['api-authentication', 'csmcpforj'],
	];

	/** Plugin-row columns an API save keeps as stored. */
	public const PLUGIN_COLUMNS = ['enabled', 'access', 'params'];

	/**
	 * The params to store for an API save of com_csmcpforj: the stored ones,
	 * with only allowlisted keys changed (and only to an accepted value).
	 *
	 * $skip: keys another guard already handles (ProParamsGuard's pro_*,
	 * RestrictedTimer's managed keys); they are passed through untouched.
	 *
	 * @param  array<string,mixed>    $posted
	 * @param  array<string,mixed>    $stored
	 * @param  callable(string):bool|null $skip
	 * @return array{params: array<string,mixed>, attempted: string[]}
	 */
	public static function mergeParams(array $posted, array $stored, ?callable $skip = null): array
	{
		$params    = [];
		$attempted = [];
		$keys      = array_unique(array_merge(array_map('strval', array_keys($stored)), array_map('strval', array_keys($posted))));

		foreach ($keys as $key) {
			$inPost   = \array_key_exists($key, $posted);
			$inStored = \array_key_exists($key, $stored);

			if ($skip !== null && $skip($key)) {
				if ($inPost) {
					$params[$key] = $posted[$key];
				} elseif ($inStored) {
					$params[$key] = $stored[$key];
				}

				continue;
			}

			$same = $inPost
				? ($inStored ? self::text($posted[$key]) === self::text($stored[$key]) : self::isEmpty($posted[$key]))
				: true;

			if ($same) {
				if ($inStored) {
					$params[$key] = $stored[$key];
				}

				continue;
			}

			// Switching a restricted tool OFF is always safe (the timer does it
			// in this same save when a switch is due); on stays as stored.
			if (str_starts_with($key, 'allow_') && \in_array(self::text($posted[$key]), ['0', ''], true)) {
				$params[$key] = $posted[$key];

				continue;
			}

			if (OwnOptions::isAllowed($key)) {
				$checked = OwnOptions::validate([$key => $posted[$key]]);

				if ($checked['errors'] === [] && \array_key_exists($key, $checked['values'])) {
					$params[$key] = $checked['values'][$key];

					continue;
				}
			}

			$attempted[] = $key;

			if ($inStored) {
				$params[$key] = $stored[$key];
			}
		}

		return ['params' => $params, 'attempted' => $attempted];
	}

	/** True for one of MCP for J's own three plugins. */
	public static function isOwnPlugin(string $type, string $folder, string $element): bool
	{
		if (strtolower($type) !== 'plugin') {
			return false;
		}

		foreach (self::OWN_PLUGINS as [$f, $e]) {
			if (strtolower($folder) === $f && strtolower($element) === $e) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The plugin columns to store for an API save of one of MCP for J's own
	 * plugins: enabled, access and params as stored.
	 *
	 * @param  array<string,mixed> $posted Column => value as about to be stored.
	 * @param  array<string,mixed> $stored Column => value from the database.
	 * @return array{columns: array<string,mixed>, attempted: string[]}
	 */
	public static function mergePlugin(array $posted, array $stored): array
	{
		$columns   = [];
		$attempted = [];

		foreach (self::PLUGIN_COLUMNS as $column) {
			if (!\array_key_exists($column, $stored)) {
				continue;
			}

			$before = $column === 'params' ? self::paramsText($stored[$column]) : self::text($stored[$column]);
			$after  = \array_key_exists($column, $posted)
				? ($column === 'params' ? self::paramsText($posted[$column]) : self::text($posted[$column]))
				: $before;

			if ($after !== $before) {
				$attempted[] = $column;
			}

			$columns[$column] = $stored[$column];
		}

		return ['columns' => $columns, 'attempted' => $attempted];
	}

	/**
	 * com_config's API request would change MCP for J's permissions: it
	 * stores posted "rules" in #__assets before any save event runs.
	 *
	 * @param mixed $body The decoded JSON body.
	 */
	public static function isPermissionsPatch(string $option, string $component, string $method, mixed $body): bool
	{
		if (strtolower(trim($option)) !== 'com_config' || strtolower(trim($component)) !== self::COMPONENT) {
			return false;
		}

		if (\in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
			return false;
		}

		return \is_array($body) && \array_key_exists('rules', $body);
	}

	/**
	 * Apply mergeParams() / mergePlugin() to an Extension table that is about
	 * to be stored in the API application. Does nothing for other extensions.
	 * Throws when the stored values can't be read, so the save stops (fails
	 * closed) instead of storing what was posted.
	 *
	 * @param  callable(string):bool|null $skip
	 * @return string[] What the save tried to change (for the log).
	 */
	public static function protectTable(object $table, ?callable $skip = null): array
	{
		$type    = (string) ($table->type ?? '');
		$element = (string) ($table->element ?? '');
		$folder  = (string) ($table->folder ?? '');

		if ($type === 'component' && strtolower($element) === self::COMPONENT) {
			$posted = $table->params ?? '';
			$posted = \is_array($posted) ? $posted : json_decode((string) $posted, true);
			$posted = \is_array($posted) ? $posted : [];
			$stored = self::storedRow('component', '', self::COMPONENT);

			if ($stored === null) {
				throw new \RuntimeException('MCP for J\'s stored settings could not be read; nothing was saved.');
			}

			$storedParams = json_decode((string) ($stored['params'] ?? ''), true);
			$storedParams = \is_array($storedParams) ? $storedParams : [];
			$merged       = self::mergeParams($posted, $storedParams, $skip);

			$table->params = json_encode((object) $merged['params'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

			return $merged['attempted'];
		}

		if (self::isOwnPlugin($type, $folder, $element)) {
			$stored = self::storedRow('plugin', strtolower($folder), strtolower($element));

			if ($stored === null) {
				throw new \RuntimeException('MCP for J\'s plugin settings could not be read; nothing was saved.');
			}

			$posted = [];

			foreach (self::PLUGIN_COLUMNS as $column) {
				if (property_exists($table, $column) || isset($table->$column)) {
					$posted[$column] = $table->$column;
				}
			}

			$merged = self::mergePlugin($posted, $stored);

			foreach ($merged['columns'] as $column => $value) {
				$table->$column = $value;
			}

			return $merged['attempted'];
		}

		return [];
	}

	/**
	 * A required Options field the save doesn't carry at all (a setting added
	 * in an update, on a site whose Options haven't been saved since, or a
	 * fresh install) gets its form default before Joomla validates an API
	 * save, as the Options screen would show it. Without this every API save
	 * of MCP for J's Options fails with "Field required" until someone saves
	 * the Options once. A value that is there, even empty, is left to the
	 * form's validation. Only top-level fields (com_config's data has no
	 * groups) with a default.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	public static function fillMissingRequired(\SimpleXMLElement $xml, array $data): array
	{
		foreach ($xml->xpath('//field[@required="true" or @required="required" or @required="1"]') ?: [] as $field) {
			$name = (string) ($field['name'] ?? '');

			if ($name === '' || !isset($field['default']) || array_key_exists($name, $data) || $field->xpath('ancestor::fields[@name]')) {
				continue;
			}

			$data[$name] = (string) $field['default'];
		}

		return $data;
	}

	/** True for a table this guard looks after. */
	public static function isGuarded(object $table): bool
	{
		$type    = (string) ($table->type ?? '');
		$element = (string) ($table->element ?? '');

		return ($type === 'component' && strtolower($element) === self::COMPONENT)
			|| self::isOwnPlugin($type, (string) ($table->folder ?? ''), $element);
	}

	/** @return array<string,mixed>|null The stored row's guarded columns, straight from the database. */
	private static function storedRow(string $type, string $folder, string $element): ?array
	{
		$db = Factory::getContainer()->get(DatabaseInterface::class);
		$q  = $db->getQuery(true)
			->select($db->quoteName(['enabled', 'access', 'params']))
			->from($db->quoteName('#__extensions'))
			->where($db->quoteName('type') . ' = ' . $db->quote($type))
			->where($db->quoteName('element') . ' = ' . $db->quote($element));

		if ($type === 'plugin') {
			$q->where($db->quoteName('folder') . ' = ' . $db->quote($folder));
		}

		$row = $db->setQuery($q)->loadAssoc();

		return \is_array($row) ? $row : null;
	}

	/** Values compared as Joomla's form would save them ("1" = 1, arrays by content). */
	private static function text(mixed $value): string
	{
		if (\is_array($value) || \is_object($value)) {
			return (string) json_encode(self::normalise($value));
		}

		if (\is_bool($value)) {
			return $value ? '1' : '0';
		}

		return trim((string) $value);
	}

	private static function normalise(mixed $value): mixed
	{
		if (\is_object($value)) {
			$value = (array) $value;
		}

		if (\is_array($value)) {
			$out = [];

			foreach ($value as $k => $v) {
				$out[(string) $k] = self::normalise($v);
			}

			return $out;
		}

		return \is_bool($value) ? ($value ? '1' : '0') : ($value === null ? '' : trim((string) $value));
	}

	private static function paramsText(mixed $params): string
	{
		if (\is_string($params)) {
			$decoded = json_decode($params, true);
			$params  = \is_array($decoded) ? $decoded : $params;
		}

		return self::text(\is_array($params) ? $params : (string) $params);
	}

	private static function isEmpty(mixed $value): bool
	{
		return $value === null || $value === '' || $value === [];
	}
}
