<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Log;

\defined('_JEXEC') or die;

/**
 * What the activity log keeps of a tool call.
 *
 * Tool arguments carry the site's private data: a sick note, a customer's
 * message, a webhook address. The log is read by people who look after MCP
 * for J and may have no right to any of that. Hiding values by the argument's
 * name can't work (which name does an add-on give a medical note?), so this
 * is an ALLOWLIST: a value is stored only when its kind is harmless, and
 * otherwise the log says what was there ("[text, 212 characters]").
 *
 * Kept: true / false / null, ids and paging numbers, one of the choices the
 * tool's own schema lists, short technical names (language, extension, type
 * ...), and arguments the tool itself declares harmless with
 * getLoggableArguments(). Everything new or unknown is left out.
 *
 * No Joomla calls: tests/call-privacy-test.php runs it with plain PHP.
 */
final class CallPrivacy
{
	/** Never stored, whatever else says so. */
	public const SECRET_KEYS = '/pass(word)?|secret|token|api[_-]?key|dlid|credential|private[_-]?key|download_url|download[_-]?key|extra[_-]?query/i';

	/** Numbers (and lists of numbers) that point at a record or page through a list. */
	private const ID_KEY = '/(?:\A|_)(?:ids?|catid|limit|limitstart|offset|page|per_page|state|published|access|ordering)\z/i';

	/** Arguments that hold a technical name, never text a person wrote. */
	private const NAME_KEYS = [
		'language', 'lang', 'extension', 'component', 'element', 'folder', 'type', 'context', 'client', 'option',
		'sort', 'order_by', 'direction', 'order_dir', 'status', 'action', 'task', 'format', 'driver', 'target_version',
	];

	/** ... and even then only when the value looks like one. */
	private const NAME_VALUE = '/\A[A-Za-z0-9_][A-Za-z0-9_.*\-]{0,63}\z/';

	private const MAX_ITEMS = 50;
	private const MAX_DEPTH = 4;

	/**
	 * The arguments as the log stores them.
	 *
	 * @param  array    $arguments  What the app sent
	 * @param  array    $schema     The tool's input schema ([] when the tool is unknown)
	 * @param  string[] $loggable   Top-level arguments the tool declares harmless
	 */
	public static function summarise(array $arguments, array $schema = [], array $loggable = []): array
	{
		return self::map($arguments, (array) ($schema['properties'] ?? []), $loggable, 0);
	}

	private static function map(array $values, array $properties, array $loggable, int $depth): array
	{
		$out = [];
		$i   = 0;

		foreach ($values as $key => $value) {
			if (++$i > self::MAX_ITEMS) {
				$out['…'] = (\count($values) - self::MAX_ITEMS) . ' more items';
				break;
			}

			$key  = (string) $key;
			$spec = (array) ($properties[$key] ?? []);

			// A key can be text too: {"Anna Smith": 3}.
			$name = preg_match('/\A[\w.\-]{1,64}\z/', $key) === 1 ? $key : '[name ' . $i . ', ' . mb_strlen($key) . ' characters]';

			$out[$name] = preg_match(self::SECRET_KEYS, $key) === 1
				? '[redacted]'
				: self::value($key, $value, $spec, \in_array($key, $loggable, true), $depth);
		}

		return $out;
	}

	private static function value(string $key, mixed $value, array $spec, bool $loggable, int $depth): mixed
	{
		if ($value === null || \is_bool($value) || $value === '') {
			return $value;
		}

		if (\is_array($value)) {
			if ($value === []) {
				return [];
			}

			if ($depth >= self::MAX_DEPTH) {
				return '[… nested ' . \count($value) . ' items]';
			}

			if (!array_is_list($value)) {
				return self::map($value, (array) ($spec['properties'] ?? []), [], $depth + 1);
			}

			$items = (array) ($spec['items'] ?? []);
			$out   = [];

			foreach (\array_slice($value, 0, self::MAX_ITEMS) as $item) {
				$out[] = self::value($key, $item, $items, $loggable, $depth + 1);
			}

			if (\count($value) > self::MAX_ITEMS) {
				$out[] = '… ' . (\count($value) - self::MAX_ITEMS) . ' more items';
			}

			return $out;
		}

		if (\is_int($value) || \is_float($value)) {
			return $loggable || preg_match(self::ID_KEY, $key) === 1 || self::isChoice($value, $spec) ? $value : '[number]';
		}

		if (!\is_string($value)) {
			return '[' . get_debug_type($value) . ']';
		}

		if (self::isChoice($value, $spec)
			|| (preg_match(self::ID_KEY, $key) === 1 && preg_match('/\A-?\d{1,18}\z/', $value) === 1)
			|| (\in_array(strtolower($key), self::NAME_KEYS, true) && preg_match(self::NAME_VALUE, $value) === 1)) {
			return $value;
		}

		if ($loggable) {
			$value = self::shortenAddresses($value, true);

			return mb_strlen($value) > 300 ? mb_substr($value, 0, 300) . '… (' . mb_strlen($value) . ' chars)' : $value;
		}

		return '[text, ' . mb_strlen($value) . ' characters]';
	}

	/** One of the values the schema itself lists, so it says nothing the tool list doesn't. */
	private static function isChoice(mixed $value, array $spec): bool
	{
		return \is_array($spec['enum'] ?? null) && \in_array($value, $spec['enum'], true);
	}

	/**
	 * A message about the call (an error, an exception) without the private
	 * values it may repeat: what the app sent, e-mail addresses, the path and
	 * query of web addresses, and quoted text of more than one word.
	 *
	 * It can't recognise every value that comes from the site's own records,
	 * which is why the log also keeps no more than a short piece of an answer.
	 */
	public static function clean(string $text, array $arguments): string
	{
		foreach (self::texts($arguments) as $forms) {
			$text = self::without($text, $forms);
		}

		// Addresses first: the login in https://name:pass@host looks like an e-mail address.
		$text = self::shortenAddresses(self::valid($text));
		$text = (string) preg_replace('/[^\s@"\'<>()\[\]]+@[^\s@"\'<>()\[\]]+\.[\p{L}]{2,}/u', '[e-mail]', $text);

		return (string) preg_replace_callback(
			'/"((?:[^"\\\\]|\\\\.){2,})"/u',
			static fn (array $m): string => preg_match('/\A[\x21-\x7E]{1,64}\z/', $m[1]) === 1 ? $m[0] : '"[text]"',
			$text
		);
	}

	/** The trace of an exception without the first characters of every argument, which PHP may print in it. */
	public static function cleanTrace(string $trace): string
	{
		return (string) preg_replace("/'(?:[^'\\\\\n]|\\\\.)*'/", "'…'", $trace);
	}

	/** https://user:pass@host/path?query#part → https://host/…, or with the path but nothing after it. */
	private static function shortenAddresses(string $text, bool $keepPath = false): string
	{
		return (string) preg_replace_callback(
			'~\b([a-z][a-z0-9+.\-]{1,15}://)(?:[^\s/@"\'<>]*@)?([^\s/?#"\'<>]+)([/?#][^\s"\'<>]*)?~i',
			static function (array $m) use ($keepPath): string {
				$rest = $m[3] ?? '';

				if ($keepPath) {
					$path = substr($rest, 0, strcspn($rest, '?#'));

					return $m[1] . $m[2] . $path . ($path === $rest ? '' : '?…');
				}

				return $m[1] . $m[2] . (\strlen($rest) > 1 ? '/…' : $rest);
			},
			$text
		);
	}

	/**
	 * Every text among the arguments that the log leaves out, longest first,
	 * each in the forms a message may write it: as sent, as JSON, as HTML.
	 *
	 * @return array<int, string[]>
	 */
	private static function texts(array $arguments): array
	{
		$found = [];

		$collect = static function (array $values) use (&$collect, &$found): void {
			foreach ($values as $key => $value) {
				if (\count($found) >= 400) {
					return;
				}

				if (\is_string($key) && preg_match('/\A[\w.\-]{1,64}\z/', $key) !== 1) {
					$found[$key] = true;
				}

				if (\is_array($value)) {
					$collect($value);
				} elseif (\is_string($value)
					&& !(\in_array(strtolower((string) $key), self::NAME_KEYS, true) && preg_match(self::NAME_VALUE, $value) === 1)) {
					$found[trim($value)] = true;
				} elseif (\is_float($value) || (\is_int($value) && preg_match(self::ID_KEY, (string) $key) !== 1)) {
					$found[(string) $value] = true;
				}
			}
		};

		$collect($arguments);

		// Shorter ones ("en", "12") would tear words and ids out of the message and say little.
		$found = array_filter(array_map('strval', array_keys($found)), static fn (string $v): bool => mb_strlen($v) >= 4);
		usort($found, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

		return array_map(static function (string $value): array {
			$forms = [$value, htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), addslashes($value)];

			foreach ([JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, 0] as $flags) {
				$forms[] = substr((string) json_encode($value, $flags | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
			}

			return array_values(array_unique(array_filter($forms, 'strlen')));
		}, $found);
	}

	/**
	 * Takes a value out of $text, also where the text holds only its beginning
	 * (a shortened quote). At each place the form that fits longest counts, or
	 * the JSON form of a text with a quote mark in it would leave the rest behind.
	 *
	 * @param  string[] $forms
	 */
	private static function without(string $text, array $forms): string
	{
		$from = 0;

		while (true) {
			$at  = null;
			$end = 0;

			foreach ($forms as $form) {
				$probe = substr($form, 0, 24);
				$found = stripos($text, $probe, $from);

				if ($found === false || ($at !== null && $found > $at)) {
					continue;
				}

				$n     = \strlen($probe);
				$stop  = min(\strlen($form), \strlen($text) - $found);

				while ($n < $stop && strcasecmp($text[$found + $n], $form[$n]) === 0) {
					$n++;
				}

				$end = $found === $at ? max($end, $found + $n) : $found + $n;
				$at  = $found;
			}

			if ($at === null) {
				return $text;
			}

			$text = substr($text, 0, $at) . '[text]' . substr($text, $end);
			$from = $at + 6;
		}
	}

	private static function valid(string $text): string
	{
		return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
	}
}
