<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP;

\defined('_JEXEC') or die;

/**
 * The MCP for J settings an AI app may change itself (get_mcp_for_j_options /
 * set_mcp_for_j_options, GitHub #44, Tim 10 Dec 2026 "2a").
 *
 * An ALLOWLIST, never a denylist: a setting added to config.xml later stays
 * out of reach until someone adds it here on purpose. Everything that guards
 * the site or the AI's own limits is left out and is not even named to the
 * app: the Restricted tools switches, Tool access, read-only mode,
 * permissions, logging (it could hide its own tracks), the catalog address,
 * OAuth sign-in, the linked Cybersalt account, SVG uploads, the support
 * address and the API-token-on-password-change switch.
 *
 * Bounds and choices are the same as on the Options screen (config.xml);
 * tests/own-options-test.php checks that they still match.
 *
 * No Joomla dependency, so the test runs it with plain PHP.
 */
final class OwnOptions
{
	/**
	 * name => spec. 'type' is 'choice' (one of 'values') or 'int' ('min'..'max').
	 * 'store' is how the Options screen saves it: 'string' or 'int'
	 * (fields with filter="integer"). 'values' / 'min' / 'max' are the Options
	 * screen's; 'ai_values' and 'ai_min' narrow what an AI app may set, where
	 * one direction weakens a privacy or connection guard.
	 */
	public const ALLOWED = [
		'tool_list_chatgpt' => [
			'type' => 'choice', 'values' => ['auto', 'full', 'lean', 'compact'], 'default' => 'auto', 'store' => 'string',
			// Full or Lean can be too big for ChatGPT, which then can't connect
			// again to undo it (review 17 Dec 2026): only the two that always fit.
			'ai_values' => ['auto', 'compact'],
			'label' => 'MCP server > Tool list for ChatGPT',
		],
		'tool_list_claude' => [
			'type' => 'choice', 'values' => ['auto', 'full', 'lean', 'compact'], 'default' => 'full', 'store' => 'string',
			'label' => 'MCP server > Tool list for Claude',
		],
		'tool_list_other' => [
			'type' => 'choice', 'values' => ['auto', 'full', 'lean', 'compact'], 'default' => 'full', 'store' => 'string',
			'label' => 'MCP server > Tool list for other apps',
		],
		'media_max_upload_mb' => [
			'type' => 'int', 'min' => 1, 'max' => 200, 'default' => 20, 'store' => 'int',
			'label' => 'Media uploads > Maximum file size (MB)',
		],
		'media_process_images' => [
			'type' => 'choice', 'values' => ['0', '1'], 'default' => '1', 'store' => 'string',
			// Off would also keep GPS data in photos: the AI may only switch it on.
			'ai_values' => ['1'],
			'label' => 'Media uploads > Process photos',
		],
		'media_fix_orientation' => [
			'type' => 'choice', 'values' => ['0', '1'], 'default' => '1', 'store' => 'string',
			'label' => 'Media uploads > Turn photos upright',
		],
		'media_max_dimension' => [
			'type' => 'int', 'min' => 0, 'max' => 10000, 'default' => 2560, 'store' => 'int',
			'label' => 'Media uploads > Longest side (pixels), 0 = no resizing',
		],
		'media_strip_metadata' => [
			'type' => 'choice', 'values' => ['0', '1'], 'default' => '1', 'store' => 'string',
			// Privacy: the AI may only switch it on, never off.
			'ai_values' => ['1'],
			'label' => 'Media uploads > Remove EXIF and GPS data',
		],
		'media_convert_webp' => [
			'type' => 'choice', 'values' => ['0', '1'], 'default' => '0', 'store' => 'string',
			'label' => 'Media uploads > Save photos as WebP',
		],
		'media_jpeg_quality' => [
			'type' => 'int', 'min' => 40, 'max' => 100, 'default' => 85, 'store' => 'int',
			'label' => 'Media uploads > JPEG quality',
		],
		'media_webp_quality' => [
			'type' => 'int', 'min' => 40, 'max' => 100, 'default' => 82, 'store' => 'int',
			'label' => 'Media uploads > WebP quality',
		],
		'cache_ttl_hours' => [
			'type' => 'int', 'min' => 1, 'max' => 168, 'default' => 24, 'store' => 'string',
			'label' => 'Catalog > Catalog cache TTL (hours)',
		],
		'catalog_show_pro_unavailable' => [
			'type' => 'choice', 'values' => ['0', '1'], 'default' => '1', 'store' => 'string',
			'label' => 'Catalog > Show unavailable Pro add-ons',
		],
		'hover_reveal_delay_seconds' => [
			'type' => 'int', 'min' => 0, 'max' => 60, 'default' => 3, 'store' => 'string',
			// 0 = shown at once on hover: the AI may not take the guard away.
			'ai_min' => 1,
			'label' => 'Screencasting privacy > Hover-to-reveal delay (seconds)',
		],
		'hover_reveal_hide_seconds' => [
			'type' => 'int', 'min' => 0, 'max' => 300, 'default' => 8, 'store' => 'string',
			// 0 = never hidden again: the AI may not take the guard away.
			'ai_min' => 1,
			'label' => 'Screencasting privacy > Auto-hide after reveal (seconds)',
		],
	];

	public static function isAllowed(string $name): bool
	{
		return isset(self::ALLOWED[$name]);
	}

	/** The choices an AI app may set. @return string[] */
	public static function aiValues(string $name): array
	{
		return self::ALLOWED[$name]['ai_values'] ?? self::ALLOWED[$name]['values'];
	}

	/** The lowest number an AI app may set. */
	public static function aiMin(string $name): int
	{
		return self::ALLOWED[$name]['ai_min'] ?? self::ALLOWED[$name]['min'];
	}

	/** The value as the Options screen would have saved it, or the default. */
	public static function current(string $name, array $stored): string|int
	{
		$spec  = self::ALLOWED[$name];
		$value = $stored[$name] ?? $spec['default'];

		return $spec['store'] === 'int' ? (int) $value : (string) $value;
	}

	/**
	 * Check a requested change. Nothing is partly applied: any problem means
	 * no values and a list of errors.
	 *
	 * @param  array<string,mixed> $patch
	 * @return array{values: array<string,string|int>, errors: string[]}
	 */
	public static function validate(array $patch): array
	{
		$values = [];
		$errors = [];

		if ($patch === [] || array_is_list($patch)) {
			return ['values' => [], 'errors' => ['options must be an object of setting names and values, e.g. {"tool_list_chatgpt": "compact"}.']];
		}

		foreach ($patch as $name => $value) {
			$name = (string) $name;

			if (!self::isAllowed($name)) {
				$errors[] = '"' . mb_substr($name, 0, 64) . '" cannot be changed from an AI app. Only these settings can: '
					. implode(', ', array_keys(self::ALLOWED)) . '. Everything else is changed by an administrator in Components > MCP for J > Options.';
				continue;
			}

			$spec = self::ALLOWED[$name];

			if ($spec['type'] === 'choice') {
				if (\is_bool($value)) {
					$value = $value ? '1' : '0';
				} elseif (\is_int($value)) {
					$value = (string) $value;
				}

				$choices = self::aiValues($name);

				if (!\is_string($value) || !\in_array(strtolower(trim($value)), $choices, true)) {
					$errors[] = $name . ' must be one of: ' . implode(', ', $choices) . '.'
						. ($choices !== $spec['values'] ? ' Other values can be set only by an administrator in Options.' : '');
					continue;
				}

				$values[$name] = strtolower(trim($value));
				continue;
			}

			if (\is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1) {
				$value = (int) trim($value);
			} elseif (\is_float($value) && is_finite($value) && floor($value) === $value
				&& $value >= self::aiMin($name) && $value <= $spec['max']) {
				// Range checked on the float: a huge one would cast to 0.
				$value = (int) $value;
			}

			if (!\is_int($value) || $value < self::aiMin($name) || $value > $spec['max']) {
				$errors[] = $name . ' must be a whole number from ' . self::aiMin($name) . ' to ' . $spec['max'] . '.'
					. (self::aiMin($name) !== $spec['min'] ? ' Lower values can be set only by an administrator in Options.' : '');
				continue;
			}

			$values[$name] = $spec['store'] === 'int' ? $value : (string) $value;
		}

		return $errors === [] ? ['values' => $values, 'errors' => []] : ['values' => [], 'errors' => $errors];
	}
}
