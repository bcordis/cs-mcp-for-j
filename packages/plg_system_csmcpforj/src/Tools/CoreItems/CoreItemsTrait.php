<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\CoreItems;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Cybersalt\Plugin\System\Csmcpforj\Tools\CoreAclTrait;
use Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\FieldValuesTrait;
use Joomla\CMS\User\User;
use Joomla\Database\ParameterType;

/**
 * One engine for the core components whose items all work the same way in
 * the Joomla admin (2.17.0): Contacts, News Feeds, Banners, Banner Clients.
 * Each tool passes a spec (see ContactSpec and friends) and gets list / get /
 * create / update / delete with the component's own model, so its own
 * checks, alias generation, tags, versions and plugins run as in the admin.
 *
 * Spec keys:
 *   component, model, table, noun, nouns
 *   title          the name column ('name', 'title')
 *   category       true when items sit in the component's categories; then
 *                  permissions are checked on the category, as the
 *                  component's controller and model do
 *   author         created-by column for Edit Own, or null
 *   state_fields   columns only someone with Edit State may set (the fields
 *                  the model's getForm() disables without it)
 *   columns        other editable scalar columns => JSON schema
 *   json           JSON columns => allowed keys => JSON schema
 *   tags           type alias for tags, or null
 *   fields_context custom-fields context for get, or null
 *   search         columns the list's search looks in
 *   sorts          list sort names => column
 *   list_columns   columns the list returns
 *   delete_needs_trash  true when the model only deletes trashed items
 */
trait CoreItemsTrait
{
	use CoreAclTrait;
	use FieldValuesTrait;

	private static array $ciStates = ['published' => 1, 'unpublished' => 0, 'archived' => 2, 'trashed' => -2];

	/**
	 * "Use the global setting" in an enum. Joomla stores it as "", but Gemini
	 * rejects the whole tool list when an enum contains "" (tests/enum-guard),
	 * so the schemas say "inherit" and ciJsonPatch() writes "" ("" is accepted too).
	 */
	private static string $ciInherit = 'inherit';

	// ---- schemas ----------------------------------------------------------

	private function ciListSchema(array $spec): array
	{
		$properties = [
			'search' => ['type' => 'string', 'description' => 'Text in ' . implode(', ', $spec['search']) . '. "id:12" finds one id.'],
			'status' => ['type' => 'string', 'enum' => ['published', 'unpublished', 'archived', 'trashed', 'all'], 'description' => 'Default: published and unpublished.'],
		];

		if ($spec['category']) {
			$properties['catid'] = ['type' => 'integer', 'description' => 'Only this category (list_categories_in "' . $spec['component'] . '").'];
		}

		foreach ($spec['list_filters'] ?? [] as $column => $schema) {
			$properties[$column] = $schema;
		}

		return [
			'type'       => 'object',
			'properties' => $properties + [
				'sort'      => ['type' => 'string', 'enum' => array_keys($spec['sorts'])],
				'direction' => ['type' => 'string', 'enum' => ['asc', 'desc']],
				'limit'     => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500, 'description' => 'Default 50.'],
				'offset'    => ['type' => 'integer', 'minimum' => 0],
			],
			'additionalProperties' => false,
		];
	}

	private function ciItemSchema(array $spec, bool $forUpdate): array
	{
		$properties = $forUpdate ? ['id' => ['type' => 'integer']] : [];
		$properties[$spec['title']] = ['type' => 'string'];
		$properties += $spec['columns'];

		if ($spec['category']) {
			$properties['catid'] = ['type' => 'integer', 'description' => 'Category id in ' . $spec['component'] . ' (list_categories_in). '
				. ($forUpdate ? 'Moving needs Create in the new category.' : 'Required.')];
		}

		foreach ($spec['json'] as $column => $keys) {
			$properties[$column] = [
				'type'                 => 'object',
				'description'          => ($forUpdate ? 'Only the keys you pass change; null removes a key. ' : '') . ($spec['json_help'][$column] ?? ''),
				'properties'           => $keys,
				'additionalProperties' => false,
			];
		}

		if ($spec['tags'] !== null) {
			$properties['tags'] = ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Tag ids (list_tags). '
				. ($forUpdate ? 'Replaces the item\'s tags; [] removes all; leave out to keep them.' : '')];
		}

		if ($spec['versions'] ?? false) {
			$properties['version_note'] = ['type' => 'string', 'description' => 'Note stored with this save in the Versions history. Up to 255 characters.'];
		}

		$schema = ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false];
		$schema['required'] = $forUpdate ? ['id'] : array_values(array_filter([$spec['title'], $spec['category'] ? 'catid' : null]));

		return $schema;
	}

	private function ciDeleteSchema(): array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'id'        => ['type' => 'integer'],
				'ids'       => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 500],
				'permanent' => ['type' => 'boolean', 'description' => 'Delete for good instead of trashing. Cannot be undone.'],
			],
			'additionalProperties' => false,
		];
	}

	// ---- operations -------------------------------------------------------

	private function ciList(array $spec, array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->requireCoreAction($actor, 'core.manage', $spec['component'], 'see the ' . $spec['nouns']);

		$db    = $this->db;
		$query = $db->getQuery(true)->from($db->quoteName($spec['table'], 'a'));
		$state = $spec['state_column'] ?? 'published';

		$status = (string) ($arguments['status'] ?? '');

		if ($status === 'all') {
			// no filter
		} elseif (isset(self::$ciStates[$status])) {
			$value = self::$ciStates[$status];
			$query->where($db->quoteName('a.' . $state) . ' = :state')->bind(':state', $value, ParameterType::INTEGER);
		} else {
			$query->whereIn($db->quoteName('a.' . $state), [0, 1]);
		}

		$search = trim((string) ($arguments['search'] ?? ''));

		if (preg_match('/^id:(\d+)$/i', $search, $m)) {
			$id = (int) $m[1];
			$query->where($db->quoteName('a.id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER);
		} elseif ($search !== '') {
			$like  = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
			$parts = [];

			foreach ($spec['search'] as $i => $column) {
				$parts[] = $db->quoteName('a.' . $column) . ' LIKE :s' . $i;
				$query->bind(':s' . $i, $like);
			}

			$query->where('(' . implode(' OR ', $parts) . ')');
		}

		if ($spec['category'] && isset($arguments['catid'])) {
			$catid = (int) $arguments['catid'];
			$query->where($db->quoteName('a.catid') . ' = :catid')->bind(':catid', $catid, ParameterType::INTEGER);
		}

		$levels = $this->ciViewLevels($spec, $actor);

		if ($levels !== null) {
			// Integers only (intval above), so they can sit in the SQL as they are.
			$in = implode(',', $levels ?: [0]);
			$query->where($db->quoteName('a.access') . ' IN (' . $in . ')');

			if ($spec['category']) {
				$query->where($db->quoteName('a.catid') . ' IN (SELECT ' . $db->quoteName('id') . ' FROM ' . $db->quoteName('#__categories')
					. ' WHERE ' . $db->quoteName('access') . ' IN (' . $in . '))');
			}
		}

		// bind() keeps a reference, so each bound value needs its own slot.
		$bound = [];

		foreach (array_keys($spec['list_filters'] ?? []) as $column) {
			if (!array_key_exists($column, $arguments)) {
				continue;
			}

			$bound[$column] = is_bool($arguments[$column]) ? (int) $arguments[$column] : $arguments[$column];
			$query->where($db->quoteName('a.' . $column) . ' = :f_' . $column)
				->bind(':f_' . $column, $bound[$column], is_int($bound[$column]) ? ParameterType::INTEGER : ParameterType::STRING);
		}

		$total = (int) $db->setQuery((clone $query)->select('COUNT(*)'))->loadResult();

		$sortKey   = (string) ($arguments['sort'] ?? array_key_first($spec['sorts']));
		$sort      = $spec['sorts'][$sortKey] ?? reset($spec['sorts']);
		$direction = strtolower((string) ($arguments['direction'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
		$limit     = max(1, min(500, (int) ($arguments['limit'] ?? 50)));
		$offset    = max(0, (int) ($arguments['offset'] ?? 0));

		$query->select($db->quoteName(array_map(static fn (string $c): string => 'a.' . $c, $spec['list_columns']), $spec['list_columns']));

		if ($spec['category']) {
			$query->select($db->quoteName('c.title', 'category_title'))
				->join('LEFT', $db->quoteName('#__categories', 'c') . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'));
		}

		$rows = $db->setQuery($query->order($db->quoteName('a.' . $sort) . ' ' . $direction . ', ' . $db->quoteName('a.id') . ' DESC'), $offset, $limit)
			->loadAssocList();

		return ToolResult::json(['total' => $total, 'count' => count($rows), 'limit' => $limit, 'offset' => $offset, $this->ciKey($spec['nouns']) => $rows]);
	}

	private function ciGet(array $spec, array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->requireCoreAction($actor, 'core.manage', $spec['component'], 'see the ' . $spec['nouns']);

		$id  = $this->requirePositiveInt($arguments, 'id');
		$row = $this->ciRow($spec, $id);

		if ($row === null) {
			return ToolResult::error('No ' . $spec['noun'] . ' with id ' . $id . '.');
		}

		$levels = $this->ciViewLevels($spec, $actor);

		if ($levels !== null) {
			$catAccess = $spec['category'] ? (int) $this->db->setQuery($this->db->getQuery(true)
				->select($this->db->quoteName('access'))->from($this->db->quoteName('#__categories'))
				->where($this->db->quoteName('id') . ' = ' . (int) $row['catid']))->loadResult() : null;

			if (!in_array((int) $row['access'], $levels, true) || ($catAccess !== null && !in_array($catAccess, $levels, true))) {
				throw new McpException(-32002, 'Permission denied: ' . $spec['noun'] . ' ' . $id . ' is in an access level your account cannot see, as in the Joomla admin.');
			}
		}

		return ToolResult::json($this->ciOut($spec, $row, $actor));
	}

	/**
	 * Joomla's component Dispatcher refuses anyone without Access
	 * Administration Interface before any task runs, so Create / Edit on a
	 * category (Authors get Create site-wide by default) is not enough alone.
	 */
	private function ciRequireScreen(array $spec, User $actor): void
	{
		$this->requireCoreAction($actor, 'core.manage', $spec['component'], 'change ' . $spec['nouns']);
	}

	/**
	 * Specs with 'view_levels' (contacts, news feeds): as in their admin
	 * lists, anyone but a Super User sees only items, and categories, in
	 * their own access levels.
	 */
	private function ciViewLevels(array $spec, User $actor): ?array
	{
		if (empty($spec['view_levels']) || $actor->authorise('core.admin')) {
			return null;
		}

		return array_map('intval', $actor->getAuthorisedViewLevels());
	}

	/** A noun as a JSON key: "user note" → "user_note". */
	private function ciKey(string $noun): string
	{
		return str_replace(' ', '_', $noun);
	}

	private function ciCreate(array $spec, array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->ciRequireScreen($spec, $actor);

		$title = $this->requireString($arguments, $spec['title']);
		$catid = 0;

		if ($spec['category']) {
			$catid = $this->requirePositiveInt($arguments, 'catid');
			$this->ciCheckCategory($spec, $catid);
		}

		$this->requireCoreAction($actor, 'core.create', $this->ciAsset($spec, $catid), 'add ' . $spec['nouns'] . ($catid ? ' in category ' . $catid : ''));
		$this->ciRequireStateFields($spec, $arguments, $actor, $catid, true);

		$data = ['id' => 0, $spec['title'] => $title] + $this->ciScalarData($spec, $arguments, $actor);

		// What the edit form would send for fields left empty: strict MySQL
		// (Joomla 5's default install) refuses NOT NULL text columns with no
		// default, so a create that only names a few fields would fail.
		foreach ($spec['columns'] as $column => $schema) {
			if (!array_key_exists($column, $data) && ($schema['type'] ?? 'string') === 'string'
				&& !in_array($column, ['publish_up', 'publish_down', 'alias'], true)) {
				$data[$column] = $column === 'language' ? '*' : '';
			}
		}

		if ($spec['category']) {
			$data['catid'] = $catid;
		}

		// The edit forms default to Published. Without Edit State the admin's
		// status field is locked, so the table's own default applies.
		$stateColumn = $spec['state_column'] ?? 'published';

		if (!array_key_exists($stateColumn, $data) && $actor->authorise('core.edit.state', $this->ciAsset($spec, $catid))) {
			$data[$stateColumn] = 1;
		}

		foreach ($spec['json'] as $column => $keys) {
			$data[$column] = $this->ciJsonValue($this->mergeJsonPatch('{}', $this->ciJsonPatch($arguments[$column] ?? [], $keys, $column)));
		}

		if ($spec['tags'] !== null) {
			$data['tags'] = $this->resolveTags($arguments, $spec['tags'], 0);
		}

		if (isset($arguments['version_note'])) {
			$data['version_note'] = mb_substr((string) $arguments['version_note'], 0, 255);
		}

		$result = $this->saveAdminModel($this->getModel($spec['component'], $spec['model']), $data);

		if ($result['id'] <= 0) {
			return ToolResult::error('Nothing was saved. ' . $spec['component'] . ' refused the ' . $spec['noun'] . ': '
				. ($result['error'] !== '' ? strip_tags($result['error']) : 'unknown reason'));
		}

		$out = ['ok' => true, 'id' => $result['id'], $this->ciKey($spec['noun']) => $this->ciOut($spec, (array) $this->ciRow($spec, $result['id']), null)];

		if (!$result['ok'] && $result['error'] !== '') {
			$out['post_save_warning'] = strip_tags($result['error']);
		}

		return ToolResult::json($out);
	}

	private function ciUpdate(array $spec, array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->ciRequireScreen($spec, $actor);

		$id       = $this->requirePositiveInt($arguments, 'id');
		$existing = $this->ciRow($spec, $id);

		if ($existing === null) {
			return ToolResult::error('Nothing was saved. No ' . $spec['noun'] . ' with id ' . $id . '.');
		}

		$catid    = $spec['category'] ? (int) $existing['catid'] : 0;
		$changing = array_diff(array_keys($arguments), ['id']);

		if ($changing === []) {
			return ToolResult::error('Nothing was saved. Pass at least one field to change.');
		}

		if (array_diff($changing, $spec['state_fields']) !== []) {
			$this->ciRequireEdit($spec, $existing, $actor);
		}

		$this->ciRequireStateFields($spec, $arguments, $actor, $catid, false);

		$data = ['id' => $id] + $this->ciScalarData($spec, $arguments, $actor);

		if (array_key_exists($spec['title'], $arguments)) {
			$data[$spec['title']] = $this->requireString($arguments, $spec['title']);
		}

		if ($spec['category']) {
			$data['catid'] = $catid;

			if (array_key_exists('catid', $arguments) && (int) $arguments['catid'] !== $catid) {
				$newCatid = $this->requirePositiveInt($arguments, 'catid');
				$this->ciCheckCategory($spec, $newCatid);
				$this->requireCoreAction($actor, 'core.create', $this->ciAsset($spec, $newCatid), 'move it to category ' . $newCatid);
				$data['catid'] = $newCatid;
			}
		}

		foreach ($spec['json'] as $column => $keys) {
			if (array_key_exists($column, $arguments)) {
				$data[$column] = $this->ciJsonValue($this->mergeJsonPatch($existing[$column] ?? '{}', $this->ciJsonPatch($arguments[$column], $keys, $column)));
			}
		}

		if ($spec['tags'] !== null) {
			$data['tags'] = $this->resolveTags($arguments, $spec['tags'], $id);
		}

		if (isset($arguments['version_note'])) {
			$data['version_note'] = mb_substr((string) $arguments['version_note'], 0, 255);
		}

		// The models' save() compares and binds the whole row; give it the
		// stored title so a partial update can't blank it.
		$data += [$spec['title'] => $existing[$spec['title']]];

		$model  = $this->getModel($spec['component'], $spec['model']);
		$result = $this->saveAdminModel($model, $data);

		if (!$result['ok'] && $this->ciRow($spec, $id) == $existing) {
			return ToolResult::error('Nothing was saved. ' . $spec['component'] . ' refused the change: '
				. ($result['error'] !== '' ? strip_tags($result['error']) : 'unknown reason'));
		}

		$out = ['ok' => true, 'id' => $id, 'changed' => array_values($changing), $this->ciKey($spec['noun']) => $this->ciOut($spec, (array) $this->ciRow($spec, $id), null)];

		if (!$result['ok'] && $result['error'] !== '') {
			$out['post_save_warning'] = strip_tags($result['error']);
		}

		return ToolResult::json($out);
	}

	private function ciDelete(array $spec, array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);
		$this->ciRequireScreen($spec, $actor);

		$ids = [];

		if (isset($arguments['id'])) {
			$ids[] = (int) $arguments['id'];
		}

		foreach ((array) ($arguments['ids'] ?? []) as $id) {
			$ids[] = (int) $id;
		}

		$ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

		if ($ids === []) {
			return ToolResult::error('Nothing was deleted. Pass id, or ids.');
		}

		$permanent   = !empty($arguments['permanent']);
		$found       = [];
		$toTrash     = [];
		$stateColumn = $spec['state_column'] ?? 'published';

		foreach ($ids as $id) {
			$row = $this->ciRow($spec, $id);

			if ($row === null) {
				continue;
			}

			$asset = $this->ciAsset($spec, $spec['category'] ? (int) $row['catid'] : 0);
			$inTrash = $permanent && (int) ($row[$stateColumn] ?? 0) === -2;

			// Joomla asks only for Delete on what is already in the trash.
			if (!$inTrash) {
				$this->requireCoreAction($actor, 'core.edit.state', $asset, 'trash ' . $spec['noun'] . ' ' . $id);
				$toTrash[] = $id;
			}

			if ($permanent) {
				$this->requireCoreAction($actor, 'core.delete', $asset, 'delete ' . $spec['noun'] . ' ' . $id);
			}

			$found[] = $id;
		}

		$missing = array_values(array_diff($ids, $found));

		if ($found === []) {
			return ToolResult::error('Nothing was deleted. No ' . $spec['noun'] . ' with id ' . implode(', ', $ids) . '.');
		}

		$model = $this->getModel($spec['component'], $spec['model']);
		$pks   = $toTrash;
		$trash = !$permanent || ($spec['delete_needs_trash'] ?? true);

		if ($pks !== [] && $trash && !$model->publish($pks, -2)) {
			return ToolResult::error('Nothing was deleted. ' . $spec['component'] . ' refused to trash them: ' . strip_tags((string) $model->getError()));
		}

		if (!$permanent) {
			return ToolResult::json(self::coreTrashResult($found, $pks) + ($missing === [] ? [] : ['not_found' => $missing]));
		}

		if ($trash) {
			$this->requireAllTrashed($spec['table'], $stateColumn, $found, $spec['component']);
		}

		$warning = $this->coreDeleteForGood($actor, $model, $spec['table'], $stateColumn, $found, $spec['component']);

		return ToolResult::json(['ok' => true, 'deleted' => $found, 'permanent' => true] + ($missing === [] ? [] : ['not_found' => $missing]) + $warning);
	}

	// ---- helpers ------------------------------------------------------------

	private function ciRow(array $spec, int $id): ?array
	{
		$db  = $this->db;
		$row = $db->setQuery(
			$db->getQuery(true)->select('*')->from($db->quoteName($spec['table']))
				->where($db->quoteName('id') . ' = :id')->bind(':id', $id, ParameterType::INTEGER)
		)->loadAssoc();

		return is_array($row) ? $row : null;
	}

	private function ciOut(array $spec, array $row, ?User $actor): array
	{
		foreach (array_keys($spec['json']) as $column) {
			if (isset($row[$column]) && is_string($row[$column])) {
				$row[$column] = json_decode($row[$column], true) ?: new \stdClass();
			}
		}

		$id = (int) ($row['id'] ?? 0);

		if ($spec['category'] && $id > 0) {
			$db = $this->db;
			$row['category_title'] = (string) $db->setQuery(
				$db->getQuery(true)->select($db->quoteName('title'))->from($db->quoteName('#__categories'))
					->where($db->quoteName('id') . ' = ' . (int) $row['catid'])
			)->loadResult();
		}

		if ($spec['tags'] !== null && $id > 0) {
			$row['tags'] = $this->itemTags($spec['tags'], $id);
		}

		if ($actor !== null && ($spec['fields_context'] ?? null) !== null && $id > 0) {
			$row['custom_fields'] = $this->itemFieldValues($actor, $spec['fields_context'], $id, $spec['category'] ? (int) $row['catid'] : null)['fields'];
		}

		return $row;
	}

	/** The asset Joomla checks: the category for categorised items, else the component. */
	private function ciAsset(array $spec, int $catid): string
	{
		return $spec['category'] && $catid > 0 ? $spec['component'] . '.category.' . $catid : $spec['component'];
	}

	/**
	 * A category of this component that exists. Contacts' save() would make a
	 * new category named after a catid it doesn't recognise, so check first.
	 */
	private function ciCheckCategory(array $spec, int $catid): void
	{
		$db    = $this->db;
		$found = $db->setQuery(
			$db->getQuery(true)->select($db->quoteName('published'))->from($db->quoteName('#__categories'))
				->where($db->quoteName('id') . ' = :id')->where($db->quoteName('extension') . ' = :ext')
				->bind(':id', $catid, ParameterType::INTEGER)->bind(':ext', $spec['component'])
		)->loadResult();

		if ($found === null) {
			throw new McpException(-32602, 'Nothing was saved. ' . $catid . ' is not a ' . $spec['component']
				. ' category. See list_categories_in {"extension": "' . $spec['component'] . '"}.');
		}
	}

	/** The component controller's allowEdit(): Edit, or Edit Own on an item you created. */
	private function ciRequireEdit(array $spec, array $existing, User $actor): void
	{
		$asset = $this->ciAsset($spec, $spec['category'] ? (int) $existing['catid'] : 0);

		if ($actor->authorise('core.edit', $asset)) {
			return;
		}

		$author = $spec['author'] ?? null;

		if ($author !== null && (int) ($existing[$author] ?? 0) === (int) $actor->id && $actor->authorise('core.edit.own', $asset)) {
			return;
		}

		$this->requireCoreAction($actor, 'core.edit', $asset, 'edit ' . $spec['noun'] . ' ' . (int) $existing['id']);
	}

	/**
	 * Refuse state fields without Edit State rather than dropping them: a
	 * dropped "published: 1" would read as published to the AI app. On create,
	 * asking for the default (0) is allowed.
	 */
	private function ciRequireStateFields(array $spec, array $arguments, User $actor, int $catid, bool $isNew): void
	{
		$asked = array_values(array_intersect($spec['state_fields'], array_keys($arguments)));

		if ($isNew) {
			$asked = array_values(array_filter($asked, static fn (string $key): bool => (int) $arguments[$key] !== 0));
		}

		if ($asked === []) {
			return;
		}

		$this->requireCoreAction($actor, 'core.edit.state', $this->ciAsset($spec, $catid), 'set ' . implode(', ', $asked)
			. ' (leave ' . (count($asked) > 1 ? 'them' : 'it') . ' out to save the rest)');
	}

	/** Scalar columns from the arguments, cast to the schema's type. */
	private function ciScalarData(array $spec, array $arguments, User $actor): array
	{
		$data = [];

		foreach ($spec['columns'] as $column => $schema) {
			if (!array_key_exists($column, $arguments)) {
				continue;
			}

			$value = $arguments[$column];

			if (in_array($column, ['created_by', 'created_user_id'], true) && !$actor->authorise('core.manage', 'com_users')) {
				throw new McpException(-32002, 'Nothing was saved. Setting ' . $column . ' needs access to Users, as in the Joomla admin.');
			}

			$type = $schema['type'] ?? 'string';

			if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
				throw new McpException(-32602, 'Nothing was saved. ' . $column . ' must be one of ' . json_encode($schema['enum']) . '.');
			}

			$data[$column] = match ($type) {
				'integer' => (int) $value,
				'boolean' => $value ? 1 : 0,
				default   => is_scalar($value) || $value === null ? (string) $value : throw new McpException(-32602, 'Nothing was saved. ' . $column . ' must be text.'),
			};
		}

		return $data;
	}

	/**
	 * What to hand the model for a JSON column: the array (the table encodes
	 * it), or "{}" when empty, since json_encode([]) would store "[]".
	 */
	private function ciJsonValue(array $merged): array|string
	{
		return $merged === [] ? '{}' : $merged;
	}

	/** A JSON column's patch: only known keys, scalar values (null removes a key). */
	private function ciJsonPatch(mixed $value, array $keys, string $column): array
	{
		if ($value === [] || $value === null) {
			return [];
		}

		if (!is_array($value) || array_is_list($value)) {
			throw new McpException(-32602, 'Nothing was saved. ' . $column . ' must be an object.');
		}

		$unknown = array_diff(array_keys($value), array_keys($keys));

		if ($unknown !== []) {
			throw new McpException(-32602, 'Nothing was saved. ' . $column . ' has no key ' . implode(', ', $unknown) . '.');
		}

		foreach ($value as $key => $v) {
			if ($v !== null && !is_scalar($v)) {
				throw new McpException(-32602, 'Nothing was saved. ' . $column . '.' . $key . ' must be a single value.');
			}

			if ($v !== null && isset($keys[$key]['enum']) && !in_array($v, $keys[$key]['enum'], true) && !($v === '' && in_array(self::$ciInherit, $keys[$key]['enum'], true))) {
				throw new McpException(-32602, 'Nothing was saved. ' . $column . '.' . $key . ' must be one of ' . json_encode($keys[$key]['enum']) . '.');
			}

			if ($v === self::$ciInherit && isset($keys[$key]['enum'])) {
				$value[$key] = '';
			}
		}

		return $value;
	}
}
