<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Media;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\MediaUploadHelper;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;
use Joomla\Filesystem\File;

/**
 * The Media Manager's Rename, and moving or copying within one Media folder
 * (local-images, local-files, …), through com_media's ApiModel move()/copy(),
 * which keep its file-type rules. Needs Edit in Media, as the Media
 * Manager's API does.
 */
final class MoveMediaTool extends AbstractTool
{
	public function getName(): string { return 'move_media'; }

	public function getDescription(): string
	{
		return 'Rename or move a file or folder in the Media Manager, or copy it (copy: true), e.g. from '
			. '"images/news/old.jpg" to "images/archive/2025/old.jpg". Both must be in the same Media folder. Articles '
			. 'that show a moved file are not updated, so check first. An existing target is refused unless overwrite: true. '
			. 'Needs Edit in Media.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'       => 'object',
			'required'   => ['from', 'to'],
			'properties' => [
				'from'      => ['type' => 'string'],
				'to'        => ['type' => 'string', 'description' => 'The full new path, file name included.'],
				'copy'      => ['type' => 'boolean', 'description' => 'Copy instead of move.'],
				'overwrite' => ['type' => 'boolean'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		// #45: Edit on Media, and a way to open it, as Joomla's Media dispatcher
		// asks: its own screen, or the media box of the article editor.
		if (!$actor->authorise('core.edit', 'com_media') || !$this->mayOpenMedia($actor)) {
			throw new McpException(-32002, 'Permission denied: renaming, moving or copying media needs Joomla\'s Edit permission in Media, '
				. 'and either its Access Administration Interface permission or the right to create or edit articles.');
		}

		// As Joomla's Media API: a copy makes a new file, so it needs Create.
		if (!empty($arguments['copy']) && !$actor->authorise('core.create', 'com_media')) {
			throw new McpException(-32002, 'Permission denied: copying media needs Joomla\'s Create permission in Media.');
		}

		$model = MediaUploadHelper::apiModel();
		$from  = MediaUploadHelper::resolveFolder($model, (string) $arguments['from']);
		$to    = MediaUploadHelper::resolveFolder($model, (string) $arguments['to']);

		if ($from['path'] === '/' || $to['path'] === '/') {
			throw new McpException(-32602, 'A top-level Media folder can\'t be renamed, moved or replaced.');
		}

		// The local adapter writes the extension in lower case ("photo.PNG"
		// lands on "photo.png"), so do that first: the checks below must look
		// at, and the answer must name, the file that is really written.
		$to = $this->withStoredName($to);

		if ($from['adapter'] !== $to['adapter']) {
			return ToolResult::error('Nothing was changed. ' . $from['display'] . ' and ' . $to['display'] . ' are in different Media folders; '
				. 'Joomla moves only within one. Download and upload instead.');
		}

		if ($from['path'] === $to['path']) {
			return ToolResult::error('Nothing was changed. from and to are the same.');
		}

		try {
			$item = $model->getFile($from['adapter'], $from['path']);
		} catch (\Joomla\Component\Media\Administrator\Exception\FileNotFoundException) {
			return ToolResult::error('Nothing was changed. ' . $from['display'] . ' does not exist.');
		}

		$copy = !empty($arguments['copy']);

		// Replacing what is already there removes it, so it needs Delete.
		if (!empty($arguments['overwrite']) && !$actor->authorise('core.delete', 'com_media')
			&& MediaUploadHelper::exists($model, $to['adapter'], $to['path'])) {
			throw new McpException(-32002, 'Permission denied: nothing was changed. ' . $to['display'] . ' already exists, and replacing it needs Joomla\'s Delete permission in Media.');
		}

		try {
			$copy
				? $model->copy($from['adapter'], $from['path'], $to['path'], !empty($arguments['overwrite']))
				: $model->move($from['adapter'], $from['path'], $to['path'], !empty($arguments['overwrite']));
		} catch (\Joomla\Component\Media\Administrator\Exception\FileExistsException) {
			return ToolResult::error('Nothing was changed. ' . $to['display'] . ' already exists; pass overwrite: true to replace it.');
		} catch (\Joomla\Component\Media\Administrator\Exception\InvalidPathException) {
			return ToolResult::error('Nothing was changed. ' . $to['display'] . ' is not a file type the Media Manager allows.');
		} catch (\Throwable $e) {
			// The local adapter reports an existing target as a plain exception
			// with an untranslated key (…_FILE_ALREADY_EXISTS).
			if (str_contains($e->getMessage(), 'ALREADY_EXISTS')) {
				return ToolResult::error('Nothing was changed. ' . $to['display'] . ' already exists; pass overwrite: true to replace it.');
			}

			return ToolResult::error('Nothing was changed: ' . $this->exceptionTextForClient($e, $actor));
		}

		return ToolResult::json(['ok' => true, ($copy ? 'copied' : 'moved') => $from['display'], 'to' => $to['display'], 'type' => $item->type === 'dir' ? 'folder' : 'file']);
	}

	/** com_media's Dispatcher::checkAccess(), with the article editor as the asset. */
	private function mayOpenMedia(User $actor): bool
	{
		return $actor->authorise('core.manage', 'com_media')
			|| $actor->authorise('core.edit', 'com_content')
			|| $actor->authorise('core.create', 'com_content')
			|| $actor->getAuthorisedCategories('com_content', 'core.create') !== [];
	}

	/**
	 * The target as LocalAdapter::getSafeName() stores it: File::makeSafe() on
	 * the last part, extension in lower case. A name that would lose
	 * characters is refused, as the adapter does.
	 *
	 * @param array{adapter: string, root: string, path: string, display: string} $to
	 * @return array{adapter: string, root: string, path: string, display: string}
	 */
	private function withStoredName(array $to): array
	{
		$path = rtrim($to['path'], '/');
		$cut  = (int) strrpos($path, '/') + 1;
		$name = (string) File::makeSafe(substr($path, $cut));
		$ext  = $name === '' ? '' : (string) File::getExt($name);

		if ($name === '' || $name === '.' . $ext || strtolower($name) !== strtolower(substr($path, $cut))) {
			throw new McpException(-32602, 'Nothing was changed. The new name in ' . $to['display'] . ' has characters Joomla doesn\'t allow in file names.'
				. ($name === '' || $name === '.' . $ext ? '' : ' "' . $name . '" would work.'));
		}

		if ($ext !== '') {
			$name = substr($name, 0, -strlen($ext)) . strtolower($ext);
		}

		$to['path']    = substr($path, 0, $cut) . $name;
		$to['display'] = $to['root'] . $to['path'];

		return $to;
	}
}
