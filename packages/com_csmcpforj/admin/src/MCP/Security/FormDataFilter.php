<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP\Security;

\defined('_JEXEC') or die;

/**
 * The parts of AbstractTool::csmcpApplyFormTextFilters() that need no
 * Joomla: which values of the data the item's admin form would filter, and
 * how. Kept apart so tests/form-filter-test.php can check them offline.
 *
 * Joomla's FormField::filter() works like this:
 *  - no filter attribute: InputFilter::clean($value, ''), which strips HTML
 *    (subform fields filter their rows through their own form instead);
 *  - a filter attribute: that filter ("safehtml", "HTML", "string", "url",
 *    "cmd", a class method such as ComponentHelper::filterText...).
 * All of them run on text, except the ones in SKIPPED_FILTERS: those change
 * what the tools' arguments mean (a date the tool already turned into UTC, a
 * field the model sets itself) or only turn a value into a number, and are
 * no protection against HTML the form would strip. A filter not known here
 * runs, so a new one is never silently left out.
 */
final class FormDataFilter
{
	/** Form filters that are not run, lower-case. */
	public const SKIPPED_FILTERS = [
		'unset', 'raw', 'rules',
		'user_utc', 'server_utc',
		'int', 'integer', 'intval', 'uint', 'intarray', 'float', 'double',
		'bool', 'boolean',
		'array', 'options', 'option',
	];

	/** Link schemes that run script or carry a whole document. */
	private const UNSAFE_SCHEMES = ['javascript', 'vbscript', 'data'];

	/**
	 * Which values to run through the form's own filter ('form'), which to
	 * clean the way Joomla cleans a field with no filter ('clean'), and which
	 * hold a link to check ('url'). Only values present in $data count.
	 *
	 * @return array{form: list<list<string>>, clean: list<list<string>>, url: list<list<string>>}
	 */
	public static function plan(\SimpleXMLElement $xml, array $data): array
	{
		$plan = ['form' => [], 'clean' => [], 'url' => []];
		$seen = [];

		// The same fields Form::filter() walks: none inside a subform's own form.
		foreach ($xml->xpath('//field[@name][not(ancestor::field/form/*)]') ?: [] as $field) {
			$path   = array_map('strval', $field->xpath('ancestor::fields[@name]/@name') ?: []);
			$path[] = (string) $field['name'];
			$key    = implode("\0", $path);

			if (!self::has($data, $path)) {
				continue;
			}

			$value  = self::get($data, $path);
			$type   = strtolower(trim((string) $field['type']));
			$filter = strtolower(ltrim(trim((string) $field['filter']), '\\'));
			$kind   = null;

			if ($filter === '' && $type === 'subform') {
				$kind = (is_array($value) || is_string($value)) ? 'form' : null;
			} elseif ($filter === '') {
				$kind = (is_string($value) || is_array($value)) ? 'clean' : null;
			} elseif (!in_array($filter, self::SKIPPED_FILTERS, true)) {
				$kind = (is_string($value) || is_array($value)) ? 'form' : null;
			}

			// A field defined twice: Joomla keeps the last definition's result.
			if (isset($seen[$key])) {
				foreach (['form', 'clean'] as $group) {
					$plan[$group] = array_values(array_filter($plan[$group], static fn (array $p): bool => $p !== $path));
				}
			}

			$seen[$key] = true;

			if ($kind !== null) {
				$plan[$kind][] = $path;
			}

			if (
				($type === 'url' || strtolower(trim((string) $field['validate'])) === 'url')
				&& !in_array($path, $plan['url'], true)
			) {
				$plan['url'][] = $path;
			}
		}

		return $plan;
	}

	/** A field name whose value is a password, key or token: those are never text-filtered. */
	public static function isSecretName(string $name): bool
	{
		return preg_match('/(^|[._-])(password[12]?|passwd|pwd|secret|client_secret|api_?key|private_?key|token|access_?token|refresh_?token|dlid|download_?key)$/i', $name) === 1;
	}

	/**
	 * A JSON object or list sent as text, with $clean run on every name and
	 * text value in it (passwords, keys and tokens are left as they are), or
	 * null when the text isn't one. Text in which $clean changes nothing comes
	 * back byte for byte. Otherwise it is written back with no "<", ">" or "&"
	 * in it (they become JSON escapes), so it can't be markup wherever it is
	 * printed, while it still reads the same as JSON. JSON that can be read but
	 * not cleaned (names PHP can't hold) comes back as an empty object.
	 *
	 * @param callable(string): string $clean
	 */
	public static function cleanJsonText(string $text, callable $clean): ?string
	{
		$isJson = preg_match('/^\s*[\[{]/', $text) === 1;
		$data   = $isJson ? json_decode($text) : null;

		if (!is_array($data) && !is_object($data)) {
			return $isJson && is_array(json_decode($text, true)) ? '{}' : null;
		}

		$walk = static function (mixed $value) use (&$walk, $clean): mixed {
			if (is_string($value)) {
				return $clean($value);
			}

			if (is_array($value)) {
				return array_map($walk, $value);
			}

			if (is_object($value)) {
				$out = new \stdClass();

				foreach (get_object_vars($value) as $name => $item) {
					$name  = (string) $name;
					$plain = $clean($name);

					// PHP has no property whose name starts with a null byte.
					if (!str_starts_with($plain, "\0")) {
						$out->{$plain} = is_string($item) && self::isSecretName($name) ? $item : $walk($item);
					}
				}

				return $out;
			}

			return $value;
		};

		$cleaned = $walk($data);

		if ($cleaned == $data && serialize($cleaned) === serialize($data) && $clean($text) === $text) {
			return $text;
		}

		// Partial output: a number too large for JSON becomes 0.
		$json = json_encode($cleaned, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

		return $json === false ? '{}' : $json;
	}

	/** Whether the form's field at $path is a subform (a repeatable field). */
	public static function isSubform(\SimpleXMLElement $xml, array $path): bool
	{
		$is = false;

		foreach ($xml->xpath('//field[@name][not(ancestor::field/form/*)]') ?: [] as $field) {
			$at   = array_map('strval', $field->xpath('ancestor::fields[@name]/@name') ?: []);
			$at[] = (string) $field['name'];

			if ($at === $path) {
				$is = strtolower(trim((string) $field['type'])) === 'subform';
			}
		}

		return $is;
	}

	/**
	 * Option groups (params, attribs, images, urls, metadata...) that arrive
	 * as JSON text are decoded so their fields can be filtered like any
	 * other. Only top-level keys the form declares as a <fields> group.
	 *
	 * @return array{0: array, 1: array<string, string>} the data, and the original text of each decoded key
	 */
	public static function decodeJsonGroups(\SimpleXMLElement $xml, array $data): array
	{
		$originals = [];

		foreach ($data as $key => $value) {
			if (!is_string($key) || !is_string($value) || !preg_match('/^[A-Za-z0-9_-]+$/', $key)) {
				continue;
			}

			$text = trim($value);

			if ($text === '' || $text[0] !== '{') {
				continue;
			}

			if (!$xml->xpath('//fields[@name="' . $key . '"][not(ancestor::fields[@name])]')) {
				continue;
			}

			$decoded = json_decode($text, true);

			if (!is_array($decoded)) {
				continue;
			}

			$originals[$key] = $value;
			$data[$key]      = $decoded;
		}

		return [$data, $originals];
	}

	/**
	 * Put decoded groups back as JSON text. A group nothing changed in keeps
	 * its original text byte for byte.
	 *
	 * @param array<string, string> $originals
	 */
	public static function encodeJsonGroups(array $data, array $originals): array
	{
		foreach ($originals as $key => $text) {
			if (!array_key_exists($key, $data) || !is_array($data[$key])) {
				continue;
			}

			if ($data[$key] === json_decode(trim($text), true)) {
				$data[$key] = $text;
				continue;
			}

			$encoded = json_encode($data[$key]);

			$data[$key] = $encoded === false ? $text : $encoded;
		}

		return $data;
	}

	/**
	 * Clean every string in a value (a string, or a list of strings for a
	 * multiple-choice field) with $clean. Other scalars are left as they are.
	 *
	 * @param callable(string): mixed $clean
	 */
	public static function cleanStrings(mixed $value, callable $clean): mixed
	{
		if (is_string($value)) {
			$cleaned = $clean($value);

			return is_scalar($cleaned) ? (string) $cleaned : '';
		}

		if (is_array($value)) {
			foreach ($value as $k => $v) {
				$value[$k] = self::cleanStrings($v, $clean);
			}
		}

		return $value;
	}

	/**
	 * True when a link would run script or load a document when clicked:
	 * javascript:, vbscript: or data:, however it is padded or cased.
	 * Browsers ignore control characters and whitespace inside the scheme
	 * and decode entities in attributes, so those are dropped first.
	 */
	public static function unsafeUrlScheme(string $value): bool
	{
		$value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$value = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $value);

		if (!preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):/', $value, $m)) {
			return false;
		}

		return in_array(strtolower($m[1]), self::UNSAFE_SCHEMES, true);
	}

	/** @param list<string> $path */
	public static function has(array $data, array $path): bool
	{
		$value = $data;

		foreach ($path as $step) {
			if (!is_array($value) || !array_key_exists($step, $value)) {
				return false;
			}

			$value = $value[$step];
		}

		return true;
	}

	/** @param list<string> $path */
	public static function get(array $data, array $path): mixed
	{
		$value = $data;

		foreach ($path as $step) {
			$value = is_array($value) ? ($value[$step] ?? null) : null;
		}

		return $value;
	}

	/** @param list<string> $path */
	public static function set(array $data, array $path, mixed $value): array
	{
		$cursor = &$data;

		foreach ($path as $step) {
			if (!is_array($cursor)) {
				$cursor = [];
			}

			$cursor = &$cursor[$step];
		}

		$cursor = $value;
		unset($cursor);

		return $data;
	}
}
