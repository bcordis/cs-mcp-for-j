<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\Helper;

\defined('_JEXEC') or die;

/**
 * Makes catalog text safe to print in the admin.
 *
 * The catalog is a remote feed. Its advisory message may carry a little
 * formatting, but if the feed were changed or compromised, raw HTML from it
 * would run in the browser of every admin who opens the Catalog.
 *
 * advisory() escapes the whole message, then turns back on only a short list
 * of plain formatting tags with no attributes, plus links to https addresses.
 * Tags are balanced, so a stray opening tag can't spill into the rest of the
 * page. No Joomla dependency, so tests/catalog-trust-test.php runs it with
 * plain PHP.
 */
final class CatalogHtml
{
	/** Formatting tags allowed back, without attributes. */
	private const TAGS = ['p', 'b', 'strong', 'i', 'em', 'ul', 'ol', 'li', 'code'];

	public static function advisory(string $message): string
	{
		// double_encode off: entities the author already wrote (&amp;) stay as
		// they are instead of showing up as "&amp;amp;".
		$escaped = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
		$stack   = [];
		$tags    = implode('|', self::TAGS);
		$q       = '(?:&quot;|&#0?39;)';
		$extra   = '(?:\s+(?:target|rel)=' . $q . '[a-z_ ]*' . $q . ')*';
		$pattern = '~&lt;(?:'
			. '(?<close>/)?(?<tag>' . $tags . ')\s*'
			. '|(?<br>br)\s*/?\s*'
			. '|a' . $extra . '\s+href=' . $q . '(?<href>https://(?:[^\s"\'<>&]|&amp;)+)' . $q . $extra . '\s*'
			. '|(?<aclose>/a)\s*'
			. ')&gt;~i';

		$out = preg_replace_callback(
			$pattern,
			static function (array $m) use (&$stack): string {
				if (($m['br'] ?? '') !== '') {
					return '<br>';
				}

				if (($m['href'] ?? '') !== '') {
					$stack[] = 'a';

					return '<a href="' . $m['href'] . '" target="_blank" rel="noopener noreferrer">';
				}

				$tag = ($m['aclose'] ?? '') !== '' ? 'a' : strtolower((string) ($m['tag'] ?? ''));

				if (($m['aclose'] ?? '') === '' && ($m['close'] ?? '') === '') {
					$stack[] = $tag;

					return '<' . $tag . '>';
				}

				// A closing tag: close up to its opening tag, or leave it as
				// text when that tag isn't open.
				if (!\in_array($tag, $stack, true)) {
					return $m[0];
				}

				$html = '';

				while ($stack !== []) {
					$open  = array_pop($stack);
					$html .= '</' . $open . '>';

					if ($open === $tag) {
						break;
					}
				}

				return $html;
			},
			$escaped
		);

		if (!\is_string($out)) {
			return $escaped;
		}

		while ($stack !== []) {
			$out .= '</' . array_pop($stack) . '>';
		}

		return $out;
	}
}
