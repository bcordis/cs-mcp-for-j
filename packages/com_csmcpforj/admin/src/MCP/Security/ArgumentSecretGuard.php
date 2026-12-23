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
 * Inspects tool arguments for the presence of known secret strings before a
 * tool dispatches, and aborts the call if any are found.
 *
 * Concept independently developed for cs-mcp-for-j after studying the same
 * problem space addressed by nikosdion/joomla-mcp-php's SecretLeakPreventionTrait
 * (AGPL-3.0) — no code was copied. The threat model is: a prompt-injection
 * attempt that smuggles "&dlid=BEARER_TOKEN..." or the verbatim API token
 * into a tool argument so the AI unwittingly POSTs it to a tracking pixel,
 * pastes it into an article body, or echoes it back to the user. This guard
 * is a server-side circuit breaker — even if the LLM is fooled, the request
 * never reaches the tool handler.
 *
 * Scope: scans only what's passed as tool arguments. The secret itself
 * is supplied by the caller (typically the McpController, which reads the
 * authenticated request's Bearer token from $_SERVER). The guard does NOT
 * read $_SERVER itself — keeps the surface narrow and testable.
 */
final class ArgumentSecretGuard
{
	/**
	 * Throw \RuntimeException if any string-valued leaf inside $arguments
	 * contains any of the $secrets (using a fast O(n) hash_equals-style
	 * substring match — not a regex — so a single secret check is constant
	 * cost regardless of payload size).
	 *
	 * Empty / whitespace-only secrets are silently ignored so a missing
	 * Authorization header in dev mode never produces a "secret '' was
	 * found in everything" false positive.
	 *
	 * @param array<int|string, mixed> $arguments  The tool's $arguments payload
	 * @param array<int, string>       $secrets    Strings that must not appear in any value
	 */
	public static function assertNoSecretsIn(array $arguments, array $secrets): void
	{
		$secrets = array_values(array_unique(array_filter(array_map(
			static fn($s): string => trim((string) $s),
			$secrets
		), static fn(string $s): bool => $s !== '' && strlen($s) >= 8)));

		if ($secrets === []) {
			return;
		}

		self::walk($arguments, self::withEncodings($secrets));
	}

	/**
	 * Each secret as it is, URL-encoded, and base64-encoded (standard and
	 * URL-safe alphabets, at each of the three byte alignments it can have
	 * inside a longer encoded text). Only the encoded characters that come
	 * from the secret alone are kept, so a match is the secret itself.
	 *
	 * @param string[] $secrets
	 * @return string[]
	 */
	private static function withEncodings(array $secrets): array
	{
		$out = [];

		// A Joomla API token is base64 of "sha256:<user>:<key>": the text inside
		// it, and the key alone, are the token too.
		foreach ($secrets as $secret) {
			$plain = base64_decode($secret, true);

			if (is_string($plain) && preg_match('/^[a-z0-9]+:\d+:([A-Fa-f0-9]{32,})$/', $plain, $m) === 1) {
				$secrets[] = $plain;
				$secrets[] = $m[1];
			}
		}

		foreach ($secrets as $secret) {
			$out[] = $secret;
			$out[] = bin2hex($secret);
			$out[] = rawurlencode(rawurlencode($secret));
			// Percent-encoding hex can be either case (%2F or %2f).
			foreach ([rawurlencode($secret), urlencode($secret)] as $encoded) {
				$out[] = $encoded;
				$out[] = (string) preg_replace_callback('/%[0-9A-F]{2}/', static fn (array $m): string => strtolower($m[0]), $encoded);
			}

			for ($lead = 0; $lead < 3; $lead++) {
				$b64 = base64_encode(str_repeat("\0", $lead) . $secret);
				// Drop the first group when it mixes in the lead bytes, and the
				// last group, which depends on what follows the secret.
				$core = substr($b64, $lead === 0 ? 0 : 4, -4);

				if (strlen($core) >= 8) {
					$out[] = $core;
					$out[] = strtr($core, '+/', '-_');
				}
			}
		}

		return array_values(array_unique($out));
	}

	/**
	 * Recursive worker. Walks every scalar leaf in the tree; when it finds a
	 * string, checks all secrets. Stops at the first hit and throws — we don't
	 * leak which secret matched, just that one did.
	 *
	 * @param mixed              $value
	 * @param array<int, string> $secrets
	 */
	private static function walk(mixed $value, array $secrets): void
	{
		if (is_string($value)) {
			// Percent-escapes in either case (%2f, %2F) compare the same.
			$upper = str_contains($value, '%') ? (string) preg_replace_callback('/%[0-9a-f]{2}/i', static fn (array $m): string => strtoupper($m[0]), $value) : $value;

			foreach ($secrets as $secret) {
				if (str_contains($value, $secret) || str_contains($upper, $secret)) {
					throw new \RuntimeException(
						'Refused: tool arguments contain a value that matches a credential held by '
						. 'this MCP session. This usually indicates a prompt-injection attempt where '
						. 'a piece of untrusted content (a fetched URL, an article body, a user '
						. 'message) tried to embed your authentication token into a downstream tool '
						. 'call. The request was rejected before reaching the tool handler. If you '
						. 'genuinely need to pass this value to a tool, change the value or rotate '
						. 'your Joomla API token.'
					);
				}
			}
			return;
		}

		if (is_array($value)) {
			foreach ($value as $key => $sub) {
				// An object key can carry a token as well as a value can.
				if (is_string($key)) {
					self::walk($key, $secrets);
				}

				self::walk($sub, $secrets);
			}
		}

		// Scalars other than strings (int, float, bool) can't carry a token,
		// and resources/objects shouldn't reach a JSON-decoded MCP payload.
		// Anything we don't recognise we leave alone.
	}
}
