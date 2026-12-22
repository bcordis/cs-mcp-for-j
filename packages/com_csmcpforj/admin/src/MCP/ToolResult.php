<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP;

\defined('_JEXEC') or die;

final class ToolResult
{
	/**
	 * @param array<int, array<string, mixed>> $content MCP content blocks
	 * @param string $madeAt Where in the code an error was made ("SetTool.php:81"), for the Logs, which
	 *                       don't store its text. Never sent to the app.
	 */
	public function __construct(
		public readonly array $content,
		public readonly bool $isError = false,
		public readonly string $madeAt = ''
	) {}

	public static function text(string $text, bool $isError = false): self
	{
		return new self(
			[['type' => 'text', 'text' => $text]],
			$isError
		);
	}

	public static function json(mixed $data, bool $isError = false): self
	{
		return self::text(
			json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
			$isError
		);
	}

	public static function error(string $message, ?\Throwable $from = null): self
	{
		$at = $from !== null ? ['file' => $from->getFile(), 'line' => $from->getLine()] : (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? []);

		return new self([['type' => 'text', 'text' => $message]], true, isset($at['file']) ? basename((string) $at['file']) . ':' . ($at['line'] ?? 0) : '');
	}

	public function toArray(): array
	{
		return [
			'content' => $this->content,
			'isError' => $this->isError,
		];
	}
}
