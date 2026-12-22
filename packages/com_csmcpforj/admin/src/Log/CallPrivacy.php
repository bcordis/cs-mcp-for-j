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
 * Tool arguments and answers carry the site's private data: a sick note, a
 * customer's message, a webhook address. The log is read by people who look
 * after MCP for J and may have no right to any of that. Hiding values by the
 * argument's name can't work (which name does an add-on give a medical
 * note?), and neither can taking private values out of an error message
 * afterwards (a tool shortens, cleans and re-words what it repeats). So
 * nothing is stored unless it is known to be harmless:
 *
 *   - summarise(): of the arguments true / false / null, record ids, paging,
 *     one of the choices the tool's own schema lists, short technical names,
 *     and what the tool declares with getLoggableArguments(). A tool can
 *     also name arguments that stay out whatever they are, with
 *     getPrivateArguments(). The rest is "[text, 212 characters]".
 *   - reason(): of an error text only which known kinds of problem it is.
 *   - exception(): of an exception where it happened, never its message.
 *
 * No Joomla calls: tests/call-privacy-test.php runs it with plain PHP.
 */
final class CallPrivacy
{
	/** Never stored, whatever else says so, also when the site stores text. */
	public const SECRET_KEYS = '/pass(word|phrase|wd)?|pwd|secret|token|api[_-]?key|dlid|credential|private[_-]?key|access[_-]?key|download_url|download[_-]?key|extra[_-]?query|(?:\A|_)(?:pin|otp)\z/i';

	/** Numbers (and lists of numbers) that point at a record or page through a list. */
	private const ID_KEY = '/(?:\A|_)(?:ids?|catid|limit|limitstart|offset|page|per_page|state|published|access|ordering|groups?|tags|parent|version)\z/i';

	/** Numbers that are called an id and belong to a person, or to one payment. */
	private const PERSONAL_KEY = '/transaction|payment|national|citizen|personal|person_no|tax|vat|passport|social|insurance|licen[cs]e|health|patient|ssn|bank|card/i';

	/** Record ids fit in a database integer; phone and identity numbers mostly don't. */
	private const MAX_ID = 2147483647;

	/** Arguments that hold a technical name, never text a person wrote. */
	private const NAME_KEYS = [
		'language', 'lang', 'extension', 'component', 'element', 'type', 'context', 'option',
		'sort', 'order_by', 'direction', 'order_dir', 'format', 'driver', 'target_version',
	];

	/** ... and even then only when the value looks like one. */
	private const NAME_VALUE = '/\A[A-Za-z0-9_][A-Za-z0-9_.*\-]{0,63}\z/';

	/** Tool, prompt, method and argument names. */
	private const IDENTIFIER = '~\A[a-z][A-Za-z0-9_/.\-]{0,63}\z~';

	/** What an error can be about: words tools use, and what the log says for them. */
	private const REASONS = [
		'not found'               => '/not found|no such|(?:does not|doesn\'t|do not|don\'t) exist|there is no /i',
		'not allowed'             => '/permission|not allowed|not authori[sz]ed|access denied|super users?\b|forbidden/i',
		'needs confirm'           => '/confirm:? ?=?>? ?true|pass confirm/i',
		'unknown argument'        => '/no argument named|unknown argument|has no field/i',
		'argument missing'        => '/(?:is|are) required|required argument|needs the argument/i',
		'value not accepted'      => '/invalid|not valid|must be|must have|is not a /i',
		'already exists'          => '/already (?:exists|in use|has|a )|duplicate/i',
		'too large'               => '/too (?:large|long|many|big)|at most|over the limit/i',
		'not installed'           => '/not installed|not enabled|could not be loaded/i',
		'switched off'            => '/switched off|is off\b|disabled|read-only/i',
		'locked by someone'       => '/checked out|locked|is being/i',
		'changed in the meantime' => '/changed (?:since|in the meantime)|stale|out of date/i',
		'database error'          => '/database error|SQLSTATE/i',
		'internal error'          => '/internal error/i',
		'no answer in time'       => '/timed? ?out/i',
		'nothing was changed'     => '/nothing (?:was|has been) /i',
	];

	private const MAX_ITEMS = 50;
	private const MAX_DEPTH = 4;

	/** How much of a text is looked at for its reason. */
	private const MAX_TEXT = 4000;

	/**
	 * The arguments as the log stores them.
	 *
	 * @param  array    $arguments  What the app sent
	 * @param  array    $schema     The tool's input schema ([] when the tool is unknown)
	 * @param  string[] $loggable   Top-level arguments the tool declares harmless
	 * @param  string[] $private    Top-level arguments the tool wants left out altogether
	 */
	public static function summarise(array $arguments, array $schema = [], array $loggable = [], array $private = []): array
	{
		return self::map($arguments, (array) ($schema['properties'] ?? []), $loggable, $private, 0);
	}

	/** @param  bool  $declared  The tool declared the object these values are in */
	private static function map(array $values, array $properties, array $loggable, array $private, int $depth, bool $declared = false): array
	{
		$out = [];
		$i   = 0;

		foreach ($values as $key => $value) {
			if (++$i > self::MAX_ITEMS) {
				$out['…'] = (\count($values) - self::MAX_ITEMS) . ' more items';
				break;
			}

			$key   = (string) $key;
			$known = \array_key_exists($key, $properties);

			// A key can be private too: {"Smith": 3}. Inside an object only names the schema lists are
			// kept; at the top a misspelt argument name is worth seeing.
			$name = $known || $declared || ($depth === 0 && preg_match(self::IDENTIFIER, $key) === 1)
				? mb_substr($key, 0, 64)
				: '[name ' . $i . ', ' . mb_strlen($key) . ' characters]';

			if (preg_match(self::SECRET_KEYS, $key) === 1) {
				$out[$name] = '[redacted]';
			} elseif (\in_array($key, $private, true)) {
				$out[$name] = '[private]';
			} else {
				$out[$name] = self::value($key, $value, (array) ($properties[$key] ?? []), $known, $declared || \in_array($key, $loggable, true), $depth);
			}
		}

		return $out;
	}

	private static function value(string $key, mixed $value, array $spec, bool $known, bool $loggable, int $depth): mixed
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
				return self::map($value, (array) ($spec['properties'] ?? []), [], [], $depth + 1, $loggable);
			}

			$items = (array) ($spec['items'] ?? []);
			$out   = [];

			foreach (\array_slice($value, 0, self::MAX_ITEMS) as $item) {
				$out[] = self::value($key, $item, $items, $known, $loggable, $depth + 1);
			}

			if (\count($value) > self::MAX_ITEMS) {
				$out[] = '… ' . (\count($value) - self::MAX_ITEMS) . ' more items';
			}

			return $out;
		}

		if ($loggable || (\is_array($spec['enum'] ?? null) && \in_array($value, $spec['enum'], true))) {
			return \is_string($value) ? self::shorten($value) : (\is_scalar($value) ? $value : '[' . get_debug_type($value) . ']');
		}

		if (\is_int($value) || \is_float($value)) {
			return \is_int($value) && self::isId($key, $value) ? $value : '[number]';
		}

		if (!\is_string($value)) {
			return '[' . get_debug_type($value) . ']';
		}

		if ((preg_match('/\A-?\d{1,10}\z/', $value) === 1 && self::isId($key, (int) $value))
			|| ($known && \in_array(strtolower($key), self::NAME_KEYS, true) && preg_match(self::NAME_VALUE, $value) === 1)) {
			return $value;
		}

		return '[text, ' . mb_strlen($value) . ' characters]';
	}

	private static function isId(string $key, int $value): bool
	{
		return abs($value) <= self::MAX_ID && preg_match(self::ID_KEY, $key) === 1 && preg_match(self::PERSONAL_KEY, $key) !== 1;
	}

	/** A declared text, without the login and the query of a web address. */
	private static function shorten(string $value): string
	{
		$value = mb_strlen($value) > 300 ? mb_substr($value, 0, 300) . '… (' . mb_strlen($value) . ' chars)' : $value;

		if (preg_match('~\A([a-z][a-z0-9+.\-]{1,15}://)(?:[^/?#]*@)?([^?#]*)(.*)\z~is', $value, $m) === 1) {
			return $m[1] . $m[2] . ($m[3] === '' ? '' : '?…');
		}

		return $value;
	}

	/**
	 * What an error text is about, without the text: known kinds of problem,
	 * an HTTP status, a message code, and which of the tool's arguments it mentions.
	 */
	public static function reason(string $text, array $schema = []): string
	{
		$length = mb_strlen($text);
		$text   = mb_scrub(mb_strcut($text, 0, self::MAX_TEXT));
		$found  = [];

		foreach (self::REASONS as $label => $pattern) {
			if (preg_match($pattern, $text) === 1) {
				$found[] = $label;
			}
		}

		if (preg_match('/\((?:HTTP )?([45]\d\d)\b/', $text, $m) === 1) {
			$found[] = 'status ' . $m[1];
		}

		// A message Joomla or an extension has no translation for shows its code.
		if (preg_match('/\b(?:COM|PLG|MOD|LIB|JLIB|TPL)_[A-Z0-9]{2,}(?:_[A-Z0-9]+){1,10}\b/', $text, $m) === 1) {
			$found[] = mb_substr($m[0], 0, 100);
		}

		$mentioned = [];

		foreach (array_keys((array) ($schema['properties'] ?? [])) as $name) {
			$name = (string) $name;

			// "name" or "type" are ordinary words; "leave_type_id" is not.
			if (str_contains($name, '_') && \count($mentioned) < 6 && preg_match('/(?<![\w])' . preg_quote($name, '/') . '(?![\w])/', $text) === 1) {
				$mentioned[] = $name;
			}
		}

		if ($mentioned !== []) {
			$found[] = 'about ' . implode(', ', $mentioned);
		}

		return ($found === [] ? 'no known reason' : implode(', ', $found)) . ' [' . $length . ' characters, not stored]';
	}

	/** Where an exception happened, without its message or the values in its trace. */
	public static function exception(\Throwable $e, string $root = ''): array
	{
		$short = static fn (string $path): string => $root !== '' && str_starts_with($path, $root) ? substr($path, \strlen($root)) : $path;
		$out   = [
			'class'  => $e::class,
			'reason' => self::ownMessage($e) ?? self::reason($e->getMessage()),
			'code'   => $e->getCode(),
			'at'     => $short($e->getFile()) . ':' . $e->getLine(),
			'trace'  => [],
		];

		foreach (\array_slice($e->getTrace(), 0, 40) as $i => $frame) {
			$out['trace'][] = '#' . $i . ' ' . (isset($frame['file']) ? $short((string) $frame['file']) . ':' . ($frame['line'] ?? 0) : '[internal]')
				. ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
		}

		if ($e->getPrevious() !== null) {
			$previous        = $e->getPrevious();
			$out['previous'] = $previous::class . ': ' . (self::ownMessage($previous) ?? self::reason($previous->getMessage()))
				. ' at ' . $short($previous->getFile()) . ':' . $previous->getLine();
		}

		return $out;
	}

	/** PHP's own words about the code itself name types and functions, never values. */
	private static function ownMessage(\Throwable $e): ?string
	{
		if (!$e instanceof \Error) {
			return null;
		}

		return preg_match('/\A(?:Call to (?:undefined|private|protected) (?:function|method) [\w\\\\:]+\(\)|'
			. 'Call to a member function \w+\(\) on [\w\\\\]+|Class "[\w\\\\]+" not found|'
			. '[\w\\\\:{}]+\(\): (?:Argument #\d+ \(\$\w+\)|Return value) must be of type [\w\\\\?|&()]+, [\w\\\\@]+ (?:given|returned)|'
			. 'Too few arguments to function [\w\\\\:{}]+\(\), \d+ passed)/', $e->getMessage(), $m) === 1 ? $m[0] : null;
	}

	/** A tool, prompt or method name the app sent: as it is when it looks like one, else only its length. */
	public static function name(string $name): string
	{
		return preg_match(self::IDENTIFIER, $name) === 1 ? $name : '[name, ' . mb_strlen($name) . ' characters]';
	}

	/** images/anna-smith-sick-note.pdf → ….pdf: a file name is text a person wrote. */
	public static function file(string $path): string
	{
		$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

		return '….' . (preg_match('/\A[a-z0-9]{1,8}\z/', $extension) === 1 ? $extension : '?');
	}

	/** Text the site chose to store, without the values of secret-looking fields in JSON or web addresses. */
	public static function maskSecrets(string $text): string
	{
		$key  = '[^"\\\\]{0,40}(?:pass|pwd|secret|token|key|dlid|credential|authorization)[^"\\\\]{0,40}';
		$text = preg_replace('/("' . $key . '"\s*:\s*)"(?:[^"\\\\]|\\\\.)*+"?/i', '$1"[redacted]"', $text) ?? '';

		return preg_replace('/([?&][^=&\s"]{0,40}(?:pass|pwd|secret|token|key|dlid|sig)[^=&\s"]{0,40}=)[^&\s"#]+/i', '$1[redacted]', $text) ?? '';
	}
}
