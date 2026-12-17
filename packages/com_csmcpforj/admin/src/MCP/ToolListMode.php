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
 * How much of the tool list an AI app gets (#75, since 2.17.0).
 *
 * ChatGPT gives up on a large tools/list: 1,777 tools (2.3 MB) failed on
 * mcpfree, 171 tools (284 KB) worked. It reads only the first page of a paged
 * list and only re-reads tools when the user clicks Refresh, so paging and
 * list_changed can't help. Three sizes:
 *
 *   - full:    every tool with its full description (as before 2.17.0)
 *   - lean:    every tool, descriptions cut to their first sentence, plus
 *              find_tools for the full text
 *   - compact: only find_tools, run_read_tool and run_write_tool (see
 *              CompactTools); the size no longer depends on the add-ons
 *
 * Which one: `?tools=full|lean|compact` on the endpoint URL wins; otherwise
 * the Options setting for the app (ChatGPT, Claude, every other app).
 * "auto" picks the biggest size that fits the app's known limit.
 *
 * The size never changes what a user may do: every tool still runs through
 * the same checks in Server::callTool().
 */
final class ToolListMode
{
	public const FULL    = 'full';
	public const LEAN    = 'lean';
	public const COMPACT = 'compact';
	public const AUTO    = 'auto';

	public const APP_CHATGPT = 'chatgpt';
	public const APP_CLAUDE  = 'claude';
	public const APP_OTHER   = 'other';

	/**
	 * Known limits per app for "auto": bytes of the tools/list result and
	 * number of tools. 284 KB is the largest list seen working in ChatGPT;
	 * where between that and 2.3 MB it breaks is not measured yet. 128 tools
	 * is VS Code's documented cap, used for apps we can't recognise.
	 */
	private const LIMITS = [
		self::APP_CHATGPT => ['bytes' => 290000, 'tools' => null],
		self::APP_CLAUDE  => ['bytes' => null, 'tools' => null],
		self::APP_OTHER   => ['bytes' => null, 'tools' => 128],
	];

	private const DEFAULTS = [
		self::APP_CHATGPT => self::AUTO,
		self::APP_CLAUDE  => self::FULL,
		self::APP_OTHER   => self::FULL,
	];

	/** Longest tool description in the lean list, and longest argument description. */
	private const LEAN_TOOL_CHARS = 200;
	private const LEAN_ARG_CHARS  = 120;

	public function __construct(
		private readonly string $app,
		private readonly string $setting,
		private readonly bool $fromUrl = false
	) {}

	/**
	 * @param string               $urlValue    The `?tools=` value, '' when absent
	 * @param string               $userAgent   The request's User-Agent header
	 * @param array<string, mixed> $params      Component Options (tool_list_chatgpt, ...)
	 * @param string               $oauthClient The OAuth app's name + redirect addresses, '' when not OAuth
	 */
	public static function fromRequest(string $urlValue, string $userAgent, array $params, string $oauthClient = ''): self
	{
		$app = self::detectApp($userAgent, $oauthClient);
		$url = strtolower(trim($urlValue));

		if (in_array($url, [self::FULL, self::LEAN, self::COMPACT, self::AUTO], true)) {
			return new self($app, $url, true);
		}

		$setting = strtolower((string) ($params['tool_list_' . $app] ?? self::DEFAULTS[$app]));

		if (!in_array($setting, [self::FULL, self::LEAN, self::COMPACT, self::AUTO], true)) {
			$setting = self::DEFAULTS[$app];
		}

		return new self($app, $setting);
	}

	/**
	 * Which app sent the request. The OAuth app it signed in with is checked
	 * first: ChatGPT's redirect address is on chatgpt.com, Claude's on
	 * claude.ai. Then the User-Agent ("openai-mcp/…" has been reported for
	 * ChatGPT, but its discovery requests say only "Python/… aiohttp/…").
	 * ChatGPT doesn't keep an MCP session, so the clientInfo sent with
	 * initialize can't be matched to a later tools/list.
	 */
	public static function detectApp(string $userAgent, string $oauthClient = ''): string
	{
		foreach ([strtolower($oauthClient), strtolower($userAgent)] as $haystack) {
			if ($haystack === '') {
				continue;
			}

			if (str_contains($haystack, 'openai') || str_contains($haystack, 'chatgpt')) {
				return self::APP_CHATGPT;
			}

			if (str_contains($haystack, 'claude') || str_contains($haystack, 'anthropic')) {
				return self::APP_CLAUDE;
			}
		}

		return self::APP_OTHER;
	}

	public function app(): string
	{
		return $this->app;
	}

	public function setting(): string
	{
		return $this->setting;
	}

	public function isFromUrl(): bool
	{
		return $this->fromUrl;
	}

	/**
	 * The size to send. For "auto" the full list is tried first, then lean,
	 * then compact; $full is the full descriptor list after every filter.
	 *
	 * @param array<int, array<string, mixed>> $full
	 */
	public function choose(array $full): string
	{
		if ($this->setting !== self::AUTO) {
			return $this->setting;
		}

		$limit = self::LIMITS[$this->app];

		if ($limit['tools'] !== null && count($full) > $limit['tools']) {
			return self::COMPACT;
		}

		if ($limit['bytes'] === null || self::bytes($full) <= $limit['bytes']) {
			return self::FULL;
		}

		return self::bytes(self::lean($full)) <= $limit['bytes'] ? self::LEAN : self::COMPACT;
	}

	/** @param array<int, array<string, mixed>> $tools */
	public static function bytes(array $tools): int
	{
		return strlen((string) json_encode(['tools' => $tools], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}

	/**
	 * The lean list: descriptions cut to their first sentence, and argument
	 * descriptions longer than 120 characters too, at any depth. Names, types, enums, required lists
	 * and annotations are kept whole, so every call still validates.
	 *
	 * @param array<int, array<string, mixed>> $tools
	 * @return array<int, array<string, mixed>>
	 */
	public static function lean(array $tools): array
	{
		foreach ($tools as $i => $tool) {
			$tools[$i]['description'] = self::firstSentence((string) ($tool['description'] ?? ''), self::LEAN_TOOL_CHARS);

			if (isset($tool['inputSchema']) && is_array($tool['inputSchema'])) {
				$tools[$i]['inputSchema'] = self::leanSchema($tool['inputSchema']);
			}
		}

		return $tools;
	}

	private static function leanSchema(array $schema): array
	{
		// A short argument description stays whole: its later sentences often
		// say what the values mean ("1 = published, 0 = unpublished").
		if (isset($schema['description']) && is_string($schema['description'])
			&& mb_strlen($schema['description']) > self::LEAN_ARG_CHARS) {
			$schema['description'] = self::firstSentence($schema['description'], self::LEAN_ARG_CHARS);
		}

		if (isset($schema['properties']) && is_array($schema['properties'])) {
			foreach ($schema['properties'] as $key => $property) {
				if (is_array($property)) {
					$schema['properties'][$key] = self::leanSchema($property);
				}
			}
		}

		foreach (['items', 'additionalProperties'] as $key) {
			if (isset($schema[$key]) && is_array($schema[$key])) {
				$schema[$key] = self::leanSchema($schema[$key]);
			}
		}

		foreach (['anyOf', 'oneOf', 'allOf'] as $key) {
			if (isset($schema[$key]) && is_array($schema[$key])) {
				foreach ($schema[$key] as $n => $sub) {
					if (is_array($sub)) {
						$schema[$key][$n] = self::leanSchema($sub);
					}
				}
			}
		}

		return $schema;
	}

	/**
	 * The first sentence, at most $max characters (cut at a word, with "…").
	 * A sentence must be 40 characters or more, so "e.g." or a short opener
	 * doesn't end it.
	 */
	public static function firstSentence(string $text, int $max): string
	{
		$text = trim((string) preg_replace('/\s+/u', ' ', $text));

		if (preg_match('/^(.{40,}?[.!?])(?=\s|$)/u', $text, $m)) {
			$text = $m[1];
		}

		if (mb_strlen($text) <= $max) {
			return $text;
		}

		$cut   = mb_substr($text, 0, $max - 1);
		$space = mb_strrpos($cut, ' ');

		return rtrim($space !== false && $space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, ' ,;:') . '…';
	}

	/**
	 * A warning when ChatGPT gets a list bigger than it is known to accept
	 * (#75, part 3): only possible when the size was fixed in Options or by
	 * ?tools=, because Automatic always stays inside the limit. Only the
	 * byte limit is checked: it is the one ChatGPT fails on ("Couldn't update
	 * the app"). The 128-tool count for other apps is VS Code's, and most
	 * other apps take more, so warning on it would fill the Logs on every
	 * connection. Null when it fits or the app has no byte limit.
	 *
	 * @param array<int, array<string, mixed>> $full The full list after every filter.
	 */
	public function oversizeWarning(array $full): ?string
	{
		$size  = $this->choose($full);
		$limit = self::LIMITS[$this->app];

		if ($size === self::COMPACT || $limit['bytes'] === null) {
			return null;
		}

		$sent = $size === self::LEAN ? self::lean($full) : $full;
		$app  = self::appLabel($this->app);
		$fix  = $this->fromUrl
			? 'remove ?tools=' . $this->setting . ' from the endpoint URL, or use ?tools=compact.'
			: 'set Options > MCP server > Tool list for ' . $app . ' to Automatic or Compact.';

		if (($bytes = self::bytes($sent)) > $limit['bytes']) {
			return 'This connection got a ' . $size . ' list of ' . \count($sent) . ' tools (' . (int) round($bytes / 1024) . ' KB), bigger than '
				. $app . ' is known to accept (about ' . (int) round($limit['bytes'] / 1024) . ' KB). If it fails to connect ("Couldn\'t update the app"), ' . $fix;
		}

		return null;
	}

	/** Display name for the log. */
	public static function appLabel(string $app): string
	{
		return match ($app) {
			self::APP_CHATGPT => 'ChatGPT',
			self::APP_CLAUDE  => 'Claude',
			default           => 'another app',
		};
	}
}
