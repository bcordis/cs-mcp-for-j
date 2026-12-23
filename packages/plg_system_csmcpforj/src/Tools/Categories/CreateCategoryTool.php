<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Categories;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\User\User;

final class CreateCategoryTool extends AbstractTool
{
	use CategoryTagFieldsTrait;
	use CoreAclTrait;
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\ItemAssociationsTrait;
	use \Cybersalt\Plugin\System\Csmcpforj\Tools\Permissions\AuthorChangeTrait;

	public function getName(): string { return 'create_category'; }

	public function getDescription(): string
	{
		return 'Create a new category. Required: title, extension (e.g. "com_content"). '
			. 'parent_id defaults to 1 (the root). Everything on the category edit screen can be set: '
			. 'description, note, status, access, language, tags, the Options (params: layout, image, '
			. 'image alt text, workflow), the Publishing tab (created_user_id, created_time, metadesc, '
			. 'metakey, metadata: author and robots) and a version note. Returns the new category id.';
	}

	public function getInputSchema(): array
	{
		return [
			'type'     => 'object',
			'required' => ['title', 'extension'],
			'properties' => [
				'title'           => ['type' => 'string'],
				'alias'           => ['type' => 'string', 'description' => 'URL alias. Generated from the title when omitted.'],
				'extension'       => ['type' => 'string', 'description' => 'e.g. "com_content".'],
				'parent_id'       => ['type' => 'integer', 'description' => 'Parent category id, in the same extension. Default 1 (root).'],
				'description'     => ['type' => 'string', 'description' => 'On-page category description (HTML).'],
				'note'            => ['type' => 'string', 'description' => 'Admin-only note shown under the title in the Categories list. Up to 255 characters.'],
				'published'       => ['type' => 'integer', 'enum' => [1, 0, 2, -2], 'description' => '1 published (default), 0 unpublished, 2 archived, -2 trashed.'],
				'access'          => ['type' => 'integer', 'description' => 'Viewing access level id (see list_access_levels). Default 1 (Public).'],
				'language'        => ['type' => 'string', 'description' => 'Language code such as "en-GB", or "*" for all (default).'],
				'tags'            => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Tag ids to put on the category.'],
				'associations'    => self::itemAssociationsSchema('category'),
				'metadesc'        => ['type' => 'string', 'description' => 'Meta description tag for SEO (plain text, no HTML).'],
				'metakey'         => ['type' => 'string', 'description' => 'Comma-separated meta keywords.'],
				'metadata'        => $this->ctMetadataSchema(false),
				'params'          => $this->ctCategoryParamsSchema(false),
				'created_user_id' => ['type' => 'integer', 'description' => 'Created By: the user id shown as the category\'s creator. Defaults to the MCP user.'],
				'created_time'    => $this->ctCreatedTimeSchema(false),
				'version_note'    => ['type' => 'string', 'description' => 'A note stored with this save in the category\'s Versions history (only kept when the site has version history on). Up to 255 characters.'],
			],
			'additionalProperties' => false,
		];
	}

	public function getRequiredPermission(): string { return 'write'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$title     = $this->requireString($arguments, 'title');
		$extension = $this->requireString($arguments, 'extension');

		// A component, or a section of one ("com_users.notes"). Joomla's root
		// category has the extension "system", which has no screen.
		if (preg_match('/^com_[a-z0-9_]+(\.[a-z0-9_]+)?$/', $extension) !== 1) {
			return ToolResult::error('Nothing was saved. extension must be a component such as com_content or com_contact.');
		}
		$this->requireCoreScreen($actor, explode('.', $extension, 2)[0], 'add categories here');

		$alias = (string) ($arguments['alias'] ?? '');
		if ($alias === '') {
			$alias = OutputFilter::stringURLSafe($title);
		}

		$parentId = isset($arguments['parent_id']) ? (int) $arguments['parent_id'] : 1;
		$this->ctCheckParent('#__categories', $parentId, 0, $extension);

		// #45: Create on the parent category (or the component at the top level),
		// as CategoryController::allowAdd() and the parent field allow; Edit State
		// on the component for the publishing fields (CategoryModel::getForm()
		// drops them for a new category without it).
		$parentAsset = $parentId > 1 ? $extension . '.category.' . $parentId : $extension;
		$this->requireCoreAction($actor, 'core.create', $parentAsset, 'add categories here');
		$stateAsset = explode('.', $extension, 2)[0];
		$this->requireCoreStateFields($actor, $stateAsset, array_intersect_key($arguments, array_flip(['published'])), ['published' => 0], 'a new category');
		$canState = $actor->authorise('core.edit.state', $stateAsset);

		$catParams = array_key_exists('params', $arguments) ? $this->ctJsonArg($arguments['params'], 'cat_params', 'params') : [];

		// A new article category starts on "Use default" (the site's default
		// workflow), as Joomla's admin form does (com_content forms/category.xml).
		// Left unset, Joomla treats it like "Inherit" and the category follows
		// its parent's workflow instead. Field review Q9, Tim 2026-10-28.
		if ($extension === 'com_content' && !array_key_exists('workflow_id', $catParams)) {
			$catParams['workflow_id'] = 'use_default';
		}

		if (array_key_exists('created_user_id', $arguments)) {
			$arguments['created_user_id'] = $this->namesOnlyThemselves($actor, $arguments['created_user_id'], 'created_user_id') ? (int) $actor->id : $arguments['created_user_id'];
		}

		$data = [
			'id'          => 0,
			'parent_id'   => $parentId,
			'extension'   => $extension,
			'title'       => $title,
			'alias'       => $alias,
			'description' => (string) ($arguments['description'] ?? ''),
			'metadesc'    => (string) ($arguments['metadesc'] ?? ''),
			'metakey'     => (string) ($arguments['metakey'] ?? ''),
			'published'   => isset($arguments['published']) ? (int) $arguments['published'] : ($canState ? 1 : 0),
			'language'    => (string) ($arguments['language'] ?? '*'),
			'access'      => isset($arguments['access']) ? (int) $arguments['access'] : 1,
			'params'      => $this->ctMergeJson('{}', $catParams),
			'metadata'    => $this->ctMergeJson('{}', array_key_exists('metadata', $arguments) ? $this->ctJsonArg($arguments['metadata'], 'metadata', 'metadata') : []),
			'created_user_id' => array_key_exists('created_user_id', $arguments)
				? $this->ctUserId($arguments['created_user_id'], 'created_user_id')
				: (int) $actor->id,
		];
		$this->requireCanSetAuthor($actor, (int) $data['created_user_id'], 'created_user_id', true);

		if (array_key_exists('note', $arguments)) {
			$data['note'] = $this->ctShortText($arguments['note'], 'note');
		}
		if (array_key_exists('created_time', $arguments)) {
			$data['created_time'] = $this->ctDate($arguments['created_time'], 'created_time');
		}
		if (array_key_exists('tags', $arguments)) {
			$data['tags'] = $this->resolveTags($arguments, $extension . '.category', 0);
		}

		$versionNote = null;
		if (array_key_exists('version_note', $arguments)) {
			$versionNote          = $this->ctShortText($arguments['version_note'], 'version_note');
			$data['version_note'] = $versionNote;
		}

		$model = $this->getModel('com_categories', 'Category');
		if (array_key_exists('associations', $arguments)) {
			$data['associations'] = $this->resolveItemAssociations($actor, $arguments['associations'], 'category', (string) $data['language'], 0, $extension);
		}

		$model->setState($model->getName() . '.extension', $extension);

		$maxIdBefore = $this->ctMaxCategoryId();
		try {
			$result = $this->ctWithVersionNote($versionNote, fn (): array => $this->saveAdminModel($model, $data));
		} catch (McpException $e) {
			throw $e;
		} catch (\Throwable $e) {
			// #47 on Joomla 5: CategoryModel::save() fires onContentAfterSave itself,
			// outside AdminModel::save()'s try/catch, so a throwing listener escapes
			// here instead of making save() return false (Joomla 6 catches it).
			// Same recovery as on Joomla 6 below; nothing stored = the plain error.
			$result = ['ok' => false, 'id' => 0, 'error' => $this->exceptionTextForClient($e, $actor)];
		}

		// #47: a plugin that throws after the row is stored leaves it saved with
		// an empty path and no id in the model state. Find it, finish the save.
		$pathRebuilt = false;
		if (!$result['ok']) {
			$storedId = $result['id'] > 0 ? $result['id'] : $this->ctFindNewCategory($maxIdBefore, $extension, $parentId, $title, (int) $data['created_user_id']);

			if ($storedId > 0) {
				$result['id'] = $storedId;
				$pathRebuilt  = $this->ctRebuildCategoryPath($model, $storedId);
			}
		}

		if ($result['id'] <= 0) {
			return ToolResult::error('com_categories rejected the category: ' . ($result['error'] ?: 'unknown error'));
		}

		$response = ['ok' => true, 'id' => $result['id'], 'title' => $this->coreSavedTitle('#__categories', (int) $result['id'], $title), 'alias' => $alias, 'extension' => $extension];
		if (!$result['ok']) {
			$response['post_save_warning'] = 'The category was saved'
				. ($pathRebuilt ? ' and its path was built' : ', but its path could not be built (open and save it once in the admin)')
				. '. A plugin reported an error after the save: '
			. $this->exceptionTextForClient(new \RuntimeException($result['error'] ?: 'unknown error'), $actor)
				. (array_key_exists('associations', $data) ? ' Language associations were not saved; set them with update_category.' : '');
		}
		if (!$canState && !isset($arguments['published'])) {
			$response['published_note'] = 'Saved unpublished: you don\'t have Edit State on ' . $stateAsset . ', so Joomla doesn\'t let you publish categories.';
		}
		return ToolResult::json($response);
	}
}
