<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Component\Csmcpforj\Administrator\MCP;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\Security\FormDataFilter;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormHelper;
use Joomla\CMS\User\User;
use Joomla\Database\DatabaseInterface;
use Throwable;

/**
 * Convenience base for ToolInterface implementations.
 *
 * Wraps each call in a try/catch that returns a uniform ToolResult::error()
 * so individual tools don't have to repeat boilerplate. Provides helpers for
 * booting other components and grabbing their MVCFactory / Administrator
 * models — the safest way to write data into core Joomla tables.
 */
abstract class AbstractTool implements ToolInterface
{
	public function __construct(protected readonly DatabaseInterface $db) {}

	final public function execute(array $arguments, User $actor): ToolResult
	{
		try {
			return $this->run($this->booleansFromText($this->withoutNulls($arguments)), $actor);
		} catch (Throwable $e) {
			// ErrorText keeps SQL, the table prefix and server paths away from
			// non-Super-Users and logs the full exception when it hides anything.
			return ToolResult::error($this->getName() . ' failed: '
				. ErrorText::forClient($e, $actor, 'tools/call', ['subject' => $this->getName()]), $e);
		}
	}

	/**
	 * Some AI apps send null for every argument they leave out. Saved as it is,
	 * that empties dates and texts, and null for a menu item's home takes the
	 * site's home page away. So null counts as left out, unless the tool's
	 * schema allows it. Required arguments stay, and so does null inside an
	 * object, where it deletes a key.
	 *
	 * Only for MCP for J's own tools: an add-on may give null a meaning
	 * without saying so in its schema.
	 */
	private function withoutNulls(array $arguments): array
	{
		if (!\in_array(null, $arguments, true) || !str_starts_with(static::class, 'Cybersalt\\Plugin\\System\\Csmcpforj\\Tools\\')) {
			return $arguments;
		}

		$schema     = (array) $this->getInputSchema();
		$properties = (array) ($schema['properties'] ?? []);
		$required   = (array) ($schema['required'] ?? []);

		foreach (array_keys($arguments, null, true) as $name) {
			$types = (array) (((array) ($properties[$name] ?? []))['type'] ?? []);

			if ($types !== [] && !\in_array('null', $types, true) && !\in_array($name, $required, true)) {
				unset($arguments[$name]);
			}
		}

		return $arguments;
	}

	/**
	 * Some clients send yes/no arguments as text. PHP counts the text "false"
	 * (and "no", and "off") as true, so permanent: "no" would delete for good.
	 * Turn the usual words into real booleans where the tool's schema says
	 * boolean, and refuse anything else that isn't a yes or a no.
	 */
	private function booleansFromText(array $arguments): array
	{
		$odd = array_filter($arguments, static fn (mixed $v): bool => $v !== null && !\is_bool($v));

		if ($odd === []) {
			return $arguments;
		}

		// An add-on may write (parts of) its schema as objects.
		$schema     = (array) $this->getInputSchema();
		$properties = (array) ($schema['properties'] ?? []);

		foreach ($odd as $name => $value) {
			$types = (array) (((array) ($properties[$name] ?? []))['type'] ?? []);

			// Text stays text where the argument may be text as well.
			if (!\in_array('boolean', $types, true) || \in_array('string', $types, true)) {
				continue;
			}

			// And a number, list or object stays what it is where that is allowed; only a word is turned.
			if (array_diff($types, ['boolean', 'null']) !== [] && (!\is_string($value) || is_numeric($value))) {
				continue;
			}

			$word = \is_scalar($value) ? strtolower(trim((string) $value)) : null;

			if (\in_array($word, ['true', '1', 'yes', 'on'], true)) {
				$arguments[$name] = true;
			} elseif (\in_array($word, ['false', '0', 'no', 'off', ''], true)) {
				$arguments[$name] = false;
			} else {
				throw new McpException(-32602, 'Nothing was done. ' . $name . ' must be true or false.');
			}
		}

		return $arguments;
	}

	abstract protected function run(array $arguments, User $actor): ToolResult;

	/**
	 * Text for an exception a tool catches itself, by the same rules as an
	 * uncaught one (see ErrorText). Use it instead of $e->getMessage()
	 * whenever the message goes back to the client.
	 */
	protected function exceptionTextForClient(Throwable $e, User $actor): string
	{
		return ErrorText::forClient($e, $actor, 'tools/call', ['subject' => $this->getName()]);
	}

	/**
	 * Refuse arguments the tool's input schema doesn't declare. For tools that
	 * report their argument keys back as what changed: a key the tool ignores
	 * must not read as saved. Read tools use it too, so an ignored filter
	 * can't pass for an applied one.
	 *
	 * A tool with no arguments declares `properties` as `new \stdClass()` (so
	 * it serialises as `{}`), hence the cast (#74).
	 *
	 * @throws McpException
	 */
	protected function refuseUnknownArguments(array $arguments, string $hint = ''): void
	{
		$unknown = array_diff(array_keys($arguments), array_keys((array) ($this->getInputSchema()['properties'] ?? [])));

		if ($unknown !== []) {
			throw new McpException(-32602, ($this->getRequiredPermission() === 'write' ? 'Nothing was saved. ' : '')
				. $this->getName() . ' has no argument named '
				. implode(', ', $unknown) . '.' . ($hint !== '' ? ' ' . $hint : ''));
		}
	}

	/**
	 * Derives a category from the tool's PHP namespace by default. Tools
	 * declared in `Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\…`
	 * return "articles"; `Tools\JoomlaUpdate\…` returns "joomla_update".
	 * Add-on plugins follow the same pattern in their own namespaces
	 * (Tools\ForSEO → "forseo", Tools\AkeebaBackup → "akeeba_backup").
	 *
	 * Override in a concrete tool to force a specific category string.
	 */
	public function getCategory(): string
	{
		$ns    = static::class;
		$parts = explode('\\', $ns);

		// Find the "Tools" segment; the next segment is the domain folder.
		$idx = array_search('Tools', $parts, true);
		if ($idx === false || !isset($parts[$idx + 1])) {
			return 'general';
		}

		// PascalCase → snake_case: JoomlaUpdate → joomla_update,
		// AkeebaBackup → akeeba_backup.
		$domain = (string) $parts[$idx + 1];
		$snake  = (string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $domain);
		return strtolower($snake);
	}

	/**
	 * Default annotation hint set, derived from the tool's name. Subclasses can
	 * override to be explicit (e.g., a tool that LOOKS like a list but actually
	 * mutates state should declare destructiveHint=true directly).
	 *
	 * Auto-classification rules — matched in order, first match wins:
	 *   list_* / get_* / check_* / validate_* / fetch_*
	 *     → readOnlyHint=true, destructiveHint=false, idempotentHint=true
	 *   delete_* / uninstall_* / clear_* / revoke_* / cancel_*
	 *     → readOnlyHint=false, destructiveHint=true, idempotentHint=true
	 *   create_*
	 *     → readOnlyHint=false, destructiveHint=false, idempotentHint=false
	 *   update_* / set_* / enable_* / disable_* / reset_* / install_*
	 *     → readOnlyHint=false, destructiveHint=false, idempotentHint=true
	 *   anything else (search_*, count_*, publish_*...)
	 *     → read-only when getRequiredPermission() isn't 'write', otherwise
	 *       readOnlyHint=false, destructiveHint=false
	 *
	 * A tool that needs 'write' is never marked read-only, whatever its name.
	 *
	 * Before 2.15.0 an unknown verb always counted as a write, so a read tool
	 * named search_* or count_* vanished in read-only mode and from read-only
	 * Tool access rules (reported by Brent Cordis, Proclaim discussion #2420).
	 * The permission is the better signal: a tool that needs only Use already
	 * runs for users who may not write.
	 *
	 * Declaring getMcpAnnotations() in the tool itself is still best.
	 *
	 * @return array<string, bool|string>
	 */
	public function getMcpAnnotations(): array
	{
		$annotations = $this->annotationsFromName();

		if (!empty($annotations['readOnlyHint']) && $this->getRequiredPermission() === 'write') {
			$annotations['readOnlyHint'] = false;
		}

		return $annotations;
	}

	/** @return array<string, bool|string> */
	private function annotationsFromName(): array
	{
		$name = $this->getName();

		// Order matters: more specific prefixes first so e.g. "list_*" doesn't
		// also match a hypothetical "list_and_delete_*" tool — explicit branch
		// for destructive verbs comes first.
		$prefixIs = static fn(string $p): bool => str_starts_with($name, $p);

		if ($prefixIs('delete_') || $prefixIs('uninstall_') || $prefixIs('clear_')
			|| $prefixIs('revoke_') || $prefixIs('cancel_')) {
			return [
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			];
		}

		if ($prefixIs('list_') || $prefixIs('get_') || $prefixIs('read_')
			|| $prefixIs('check_') || $prefixIs('validate_') || $prefixIs('fetch_')) {
			return [
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => $prefixIs('fetch_'),
			];
		}

		if ($prefixIs('write_')) {
			// write_X tools overwrite-or-create. Mark destructive (may destroy
			// prior contents on existing target) but idempotent (calling with
			// same args twice ends in the same state as calling once).
			return [
				'readOnlyHint'    => false,
				'destructiveHint' => true,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			];
		}

		if ($prefixIs('create_')) {
			return [
				'readOnlyHint'    => false,
				'destructiveHint' => false,
				'idempotentHint'  => false,
				'openWorldHint'   => false,
			];
		}

		if ($prefixIs('update_') || $prefixIs('set_') || $prefixIs('enable_')
			|| $prefixIs('disable_') || $prefixIs('reset_') || $prefixIs('install_')) {
			return [
				'readOnlyHint'    => false,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => $prefixIs('install_'),
			];
		}

		// Unknown verb: the permission decides. A Use-only tool reads; any
		// other is treated as a non-destructive write.
		$reads = $this->getRequiredPermission() !== 'write';

		return [
			'readOnlyHint'    => $reads,
			'destructiveHint' => false,
			'idempotentHint'  => $reads,
			'openWorldHint'   => false,
		];
	}

	protected function app(): CMSApplication
	{
		return Factory::getApplication();
	}

	protected function bootComponent(string $component): ComponentInterface
	{
		return $this->app()->bootComponent($component);
	}

	/**
	 * Returns an Administrator model from another component, with the request-
	 * coupling disabled so it doesn't pull state from the live request.
	 *
	 * Registers the target component's admin form + field paths BEFORE booting.
	 * This is critical when MCP runs through the API app (api/index.php):
	 * JPATH_COMPONENT resolves to the API entrypoint, so AdminModel::getForm()
	 * fails with "Form::loadForm could not load file" when post-save hooks
	 * (workflow, contenthistory, fields) ask for the admin form. The row is
	 * already INSERTed by then, so save() returns false but the data persists
	 * — silently spawning duplicates on retry. Registering the paths up front
	 * lets getForm() resolve normally and avoids the false-failure entirely.
	 */
	protected function getModel(string $component, string $name, string $client = 'Administrator'): object
	{
		$adminBase = JPATH_ADMINISTRATOR . '/components/' . $component;
		if (is_dir($adminBase . '/forms')) {
			FormHelper::addFormPath($adminBase . '/forms');
		}
		if (is_dir($adminBase . '/fields')) {
			FormHelper::addFieldPath($adminBase . '/fields');
		}

		return $this->bootComponent($component)->getMVCFactory()
			->createModel($name, $client, ['ignore_request' => true]);
	}

	protected function requireString(array $arguments, string $key): string
	{
		$value = trim((string) ($arguments[$key] ?? ''));
		if ($value === '') {
			throw new \InvalidArgumentException($key . ' is required.');
		}
		return $value;
	}

	protected function requirePositiveInt(array $arguments, string $key): int
	{
		$value = (int) ($arguments[$key] ?? 0);
		if ($value <= 0) {
			throw new \InvalidArgumentException($key . ' is required and must be a positive integer.');
		}
		return $value;
	}

	/**
	 * Pull a positive content-item id from arguments, accepting either the
	 * canonical Joomla "item_id" name (matches #__schemaorg.itemId) or the
	 * natural "article_id" alias.
	 *
	 * Tools named *_article_* (set_article_schema, get_article_schema, ...)
	 * are easy for an agent to confuse with the *_article tools (update_article,
	 * delete_article), which use "id" / "article_id". Accept both so the
	 * agent's first guess works either way.
	 *
	 * @param array<string,mixed> $arguments
	 */
	protected function requireItemOrArticleId(array $arguments): int
	{
		$id = (int) ($arguments['item_id'] ?? $arguments['article_id'] ?? 0);
		if ($id <= 0) {
			throw new \InvalidArgumentException(
				'item_id is required and must be a positive integer. '
				. '(article_id is accepted as an alias for convenience.)'
			);
		}
		return $id;
	}

	/**
	 * Validate that an asset name follows the safe Joomla shape, rejecting any
	 * input that could traverse the filesystem when concatenated into a path.
	 *
	 * Accepts:
	 *   - "root.1" (literal — the global root asset)
	 *   - "com_<lowercase alphanumeric and underscore>" (a component asset)
	 *   - "com_<...>.<subtype>.<id>" (sub-asset, e.g. com_content.article.42)
	 *
	 * Rejects anything containing path separators, "..", or any character
	 * outside the small allowlist. Tools that take a component / asset name
	 * from input MUST call this before using the value in any filesystem
	 * operation. SQL paths are already safe via $db->quote(), but defense in
	 * depth is cheap.
	 */
	protected function requireSafeAssetName(string $name): string
	{
		$trimmed = trim($name);
		if ($trimmed === '') {
			throw new \InvalidArgumentException('Asset name is required.');
		}
		if ($trimmed === 'root.1') {
			return $trimmed;
		}
		if (preg_match('/^com_[a-z0-9_]+(\.[a-z0-9_]+\.\d+)?$/', $trimmed) !== 1) {
			throw new \InvalidArgumentException(
				'Invalid asset name "' . $trimmed . '". Expected "root.1", "com_<name>", '
				. 'or "com_<name>.<subtype>.<id>".'
			);
		}
		return $trimmed;
	}

	/**
	 * Refuse the operation if the actor may not act on the target user, using
	 * Joomla's own rule (com_users UserModel / User::save): only a Super User
	 * may act on a Super User. Anyone else may act on any other account, as
	 * far as their com_users rights allow (checked by the calling tool).
	 *
	 * The direct-#__user_profiles tools (token tools) bypass UserModel, so
	 * they must enforce this themselves. Without this check, a Manager-level
	 * MCP user could mint a token for a Super User and pivot to full access.
	 *
	 * Before 2.10.0 this compared #__usergroups.level, a column Joomla 4+ does
	 * not have, so the query threw and every non-Super-User was refused.
	 * Group depth does not track privilege anyway (Publisher sits deeper than
	 * Super Users).
	 */
	protected function requireCanEditTargetUser(User $actor, int $targetUserId): void
	{
		if ((int) $actor->id === $targetUserId) {
			return;
		}

		if ($actor->authorise('core.admin')) {
			return;
		}

		if (Access::check($targetUserId, 'core.admin') === true) {
			throw new \RuntimeException(
				'Permission denied: user ' . $targetUserId . ' is a Super User. '
				. 'Only a Super User can change a Super User\'s account, the same as in the Joomla admin.'
			);
		}
	}

	/**
	 * The tag ids to put in $data['tags'] when saving a taggable item.
	 *
	 * Joomla's Taggable behaviour reads a missing `tags` key as "this item has
	 * no tags" and deletes every row in #__contentitem_tag_map for it. The
	 * admin form always posts the tags, so this never shows there, but a
	 * partial update that leaves tags out wipes them silently. Found by Susan
	 * on cybersalt.org (2.9.0, 2026-10-15): update_article with only
	 * articletext + metadesc stripped both tags from article 24061, while
	 * reporting ok. The tool's earlier partial-save check compared the
	 * article's own columns, so it could not see the separate tag map.
	 *
	 * So: when the caller passes `tags`, use those (an empty list clears
	 * them); otherwise re-supply the item's current tags, read straight from
	 * the map, so nothing changes.
	 *
	 * @param string $typeAlias e.g. 'com_content.article', 'com_content.category'
	 *
	 * @return int[]
	 */
	protected function resolveTags(array $arguments, string $typeAlias, int $itemId): array
	{
		if (array_key_exists('tags', $arguments)) {
			if (!is_array($arguments['tags'])) {
				throw new McpException(-32602, 'tags must be an array of tag ids (an empty array removes all tags).');
			}

			$ids = [];

			foreach ($arguments['tags'] as $tag) {
				if (!is_numeric($tag) || (int) $tag <= 0) {
					throw new McpException(-32602, 'tags must contain only positive tag ids; got ' . json_encode($tag) . '.');
				}

				$ids[] = (int) $tag;
			}

			return array_values(array_unique($ids));
		}

		if ($itemId <= 0) {
			return [];
		}

		$db = $this->db;

		return array_map('intval', (array) $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName('tag_id'))
				->from($db->quoteName('#__contentitem_tag_map'))
				->where($db->quoteName('type_alias') . ' = :alias')
				->where($db->quoteName('content_item_id') . ' = :id')
				->bind(':alias', $typeAlias)
				->bind(':id', $itemId, \Joomla\Database\ParameterType::INTEGER)
		)->loadColumn());
	}

	/**
	 * The tags currently on an item, as [{id, title}], for the get_* tools.
	 *
	 * Read from #__contentitem_tag_map — the same rows resolveTags() re-supplies
	 * on save — so a tag change made through an update_* tool can be verified
	 * through MCP. Ordered by tag id for a stable diff.
	 *
	 * @param string $typeAlias e.g. 'com_content.article', 'com_content.category'
	 *
	 * @return array<int, array{id: int, title: string}>
	 */
	protected function itemTags(string $typeAlias, int $itemId): array
	{
		$db = $this->db;

		$rows = (array) $db->setQuery(
			$db->getQuery(true)
				->select([$db->quoteName('t.id'), $db->quoteName('t.title')])
				->from($db->quoteName('#__contentitem_tag_map', 'm'))
				->join('INNER', $db->quoteName('#__tags', 't') . ' ON ' . $db->quoteName('t.id') . ' = ' . $db->quoteName('m.tag_id'))
				->where($db->quoteName('m.type_alias') . ' = :alias')
				->where($db->quoteName('m.content_item_id') . ' = :id')
				->bind(':alias', $typeAlias)
				->bind(':id', $itemId, \Joomla\Database\ParameterType::INTEGER)
				->order($db->quoteName('t.id') . ' ASC')
		)->loadAssocList();

		return array_map(
			static fn (array $r): array => ['id' => (int) $r['id'], 'title' => (string) $r['title']],
			$rows
		);
	}

	/**
	 * Apply a one-level patch to a JSON options blob (params, attribs, images,
	 * urls, metadata...). Pass only the keys to change; a null value deletes
	 * the key; a nested value (a list's options, a subform) is replaced whole.
	 * The stored value may arrive as an array, an object, a Registry-shaped
	 * object or a JSON string, depending on the model and Joomla version.
	 */
	protected function mergeJsonPatch(mixed $stored, array $patch): array
	{
		if (is_string($stored)) {
			$stored = $stored !== '' ? json_decode($stored, true) : [];
		} elseif (is_object($stored)) {
			$stored = method_exists($stored, 'toArray') ? $stored->toArray() : json_decode((string) json_encode($stored), true);
		}

		$merged = is_array($stored) ? $stored : [];

		foreach ($patch as $key => $value) {
			if ($value === null) {
				unset($merged[$key]);
			} else {
				$merged[$key] = $value;
			}
		}

		return $merged;
	}

	/**
	 * Save data through a Joomla AdminModel and report the truthful outcome.
	 *
	 * Joomla's AdminModel::save() returns false when ANY plugin in the
	 * onContentBeforeSave / onContentAfterSave chain throws — workflow,
	 * contenthistory, fields, finder, etc. — EVEN IF $table->store() already
	 * INSERTed the row. Trusting save()'s return value causes false-failure
	 * reports, and an MCP agent will then retry the create, silently spawning
	 * duplicates on every "failed" call.
	 *
	 * The id assigned to model state is the truthful signal: positive means
	 * the row exists in the database, regardless of what post-save warnings
	 * fired afterward.
	 *
	 * @return array{ok: bool, id: int, error: string}
	 */
	protected function saveAdminModel(object $model, array $data): array
	{
		$ok = (bool) $this->keepSchemaOrgRow(
			$model,
			$data,
			fn (): bool => (bool) $model->save($this->csmcpApplyFormTextFilters($model, $data))
		);

		$idStateKey = method_exists($model, 'getName') ? $model->getName() . '.id' : 'id';
		$id         = (int) $model->getState($idStateKey);
		$error      = method_exists($model, 'getError') ? (string) ($model->getError() ?: '') : '';

		return ['ok' => $ok, 'id' => $id, 'error' => $error];
	}

	/**
	 * Run a model save without losing the item's Schema.org row (#78).
	 *
	 * Joomla's plg_system_schemaorg::onContentAfterSave() runs for admin AND
	 * api saves. When the saved data has no `schema` key it calls
	 * deleteSchemaOrg(), so every partial save through the API erased the
	 * item's #__schemaorg row (Custom JSON-LD, Article, FAQ...). The admin
	 * form always posts the schema tab, which is why it never shows there.
	 * Same class as the tags wipe fixed in 2.9.0 (resolveTags()).
	 *
	 * So: before an update of an existing item whose model has a typeAlias
	 * (com_content.article, com_contact.contact, ...), copy its #__schemaorg
	 * row; after the save, if the row is gone, put the copy back exactly:
	 * same id, same schemaType, same schema bytes. The row is not re-sent
	 * through the schemaorg plugins, because plg_schemaorg_custom re-encodes
	 * the JSON (pretty-printed, escaped slashes) on every save.
	 *
	 * Left alone: new items (no row yet), a caller that sends its own
	 * `schema` key (it means to change it), and a row that still exists
	 * after the save (the plugin kept it, or something rewrote it on purpose).
	 *
	 * Add-ons that call $model->save() themselves wrap it in this method.
	 *
	 * @param callable(): mixed $save
	 *
	 * @return mixed whatever $save returns
	 */
	protected function keepSchemaOrgRow(object $model, array $data, callable $save): mixed
	{
		$snapshot = $this->schemaOrgSnapshot($model, $data);

		try {
			return $save();
		} finally {
			if ($snapshot !== null) {
				$this->restoreSchemaOrgRow($snapshot);
			}
		}
	}

	/** @return array<string, mixed>|null the item's #__schemaorg row, or null when there is nothing to keep */
	private function schemaOrgSnapshot(object $model, array $data): ?array
	{
		if (array_key_exists('schema', $data)) {
			return null;
		}

		$itemId  = (int) ($data['id'] ?? 0);
		// get_object_vars() from here sees public properties only, so a model
		// with a protected typeAlias is skipped instead of throwing.
		$context = get_object_vars($model)['typeAlias'] ?? '';
		$context = is_string($context) ? $context : '';

		if ($itemId <= 0 || $context === '' || !str_contains($context, '.')) {
			return null;
		}

		$db = $this->db;

		try {
			$row = $db->setQuery(
				$db->getQuery(true)
					->select($db->quoteName(['id', 'itemId', 'context', 'schemaType', 'schema']))
					->from($db->quoteName('#__schemaorg'))
					->where($db->quoteName('itemId') . ' = :itemId')
					->where($db->quoteName('context') . ' = :context')
					->bind(':itemId', $itemId, \Joomla\Database\ParameterType::INTEGER)
					->bind(':context', $context)
			)->loadAssoc();
		} catch (Throwable) {
			// No #__schemaorg table (Joomla 4) or no access: nothing to keep.
			return null;
		}

		if (!is_array($row) || empty($row['id'])) {
			return null;
		}

		// The item's own table, so the row only goes back while the item exists.
		try {
			$table             = method_exists($model, 'getTable') ? $model->getTable() : null;
			$row['_itemTable'] = $table ? (string) $table->getTableName() : '';
			$row['_itemKey']   = $table ? (string) $table->getKeyName() : '';
		} catch (Throwable) {
			$row['_itemTable'] = $row['_itemKey'] = '';
		}

		return $row;
	}

	/** @param array<string, mixed> $snapshot */
	private function restoreSchemaOrgRow(array $snapshot): void
	{
		$db      = $this->db;
		$itemId  = (int) $snapshot['itemId'];
		$context = (string) $snapshot['context'];

		try {
			$still = (int) $db->setQuery(
				$db->getQuery(true)
					->select('COUNT(*)')
					->from($db->quoteName('#__schemaorg'))
					->where($db->quoteName('itemId') . ' = :itemId')
					->where($db->quoteName('context') . ' = :context')
					->bind(':itemId', $itemId, \Joomla\Database\ParameterType::INTEGER)
					->bind(':context', $context)
			)->loadResult();

			if ($still > 0) {
				return;
			}

			// Deleted while the save ran (or no table to check): don't leave a row for an item that's gone.
			if ($snapshot['_itemTable'] === '' || $snapshot['_itemKey'] === '') {
				return;
			}

			$exists = (int) $db->setQuery(
				$db->getQuery(true)
					->select('COUNT(*)')
					->from($db->quoteName($snapshot['_itemTable']))
					->where($db->quoteName($snapshot['_itemKey']) . ' = :itemId')
					->bind(':itemId', $itemId, \Joomla\Database\ParameterType::INTEGER)
			)->loadResult();

			if ($exists === 0) {
				return;
			}

			$row = (object) [
				'id'         => (int) $snapshot['id'],
				'itemId'     => $itemId,
				'context'    => $context,
				'schemaType' => (string) $snapshot['schemaType'],
				'schema'     => $snapshot['schema'],
			];

			try {
				$db->insertObject('#__schemaorg', $row);
			} catch (Throwable) {
				// Auto-increment never hands out a deleted id again, so the old id being taken
				// means a parallel save already put this row back. A second copy would be a duplicate.
			}
		} catch (Throwable $e) {
			// The article saved; say so in the log rather than fail the call.
			\Joomla\CMS\Log\Log::add(
				'MCP for J: could not put back the Schema.org row of ' . $context . ' ' . $itemId . ': ' . $e->getMessage(),
				\Joomla\CMS\Log\Log::WARNING,
				'csmcpforj'
			);
		}
	}

	/**
	 * Run the filters the item's admin form would run. Joomla's controllers
	 * run them in validate(); a tool that calls the model's save() itself
	 * would skip them (2.17.0 security review).
	 *
	 *  - fields with a filter attribute (safehtml, HTML, string, url,
	 *    ComponentHelper::filterText, which applies the user's Text Filters
	 *    from Global Configuration...), and subform fields: the form's own
	 *    filter;
	 *  - fields with no filter attribute: Joomla's default clean, which strips
	 *    HTML, as FormField::filter() does for every user, Super Users too;
	 *  - links in url fields: javascript:, vbscript: and data: are refused,
	 *    as Joomla's url rule would.
	 *
	 * Only on keys the caller sent. The filters in SKIPPED_FILTERS (user_utc,
	 * unset, int, raw...) would change what the tools' arguments mean, so they
	 * don't run. Option
	 * groups sent as JSON text are decoded for the walk and put back as JSON.
	 * $formContext adds stored values the model needs to pick the right form
	 * (a module's module and client_id, a menu item's type and link); they
	 * are not filtered or returned. When the form can't be loaded (no getForm(),
	 * an error, or no XML), every string goes through the user's Text Filters
	 * instead (ComponentHelper::filterText), so the save is never unfiltered;
	 * a Super User's default Text Filter is "No filtering", so theirs is kept.
	 *
	 * @throws McpException when a url field holds a link that runs script
	 */
	protected function csmcpApplyFormTextFilters(object $model, array $data, array $formContext = []): array
	{
		// Passwords and other secret-named values, at any depth, are never
		// text-filtered (password fields use filter="raw"; keys and tokens are
		// not HTML).
		$noForm = static function (array $data) use (&$noForm): array {
			foreach ($data as $key => $value) {
				if (is_string($key) && FormDataFilter::isSecretName($key)) {
					continue;
				}

				if (is_array($value)) {
					$data[$key] = $noForm($value);
				} elseif (is_string($value)) {
					// Options sent as JSON text: filtering the text would break its
					// quotes, so the names and values in it are filtered instead.
					$filter     = static fn (string $s): string => (string) \Joomla\CMS\Component\ComponentHelper::filterText($s);
					$data[$key] = FormDataFilter::cleanJsonText($value, $filter) ?? $filter($value);
				}
			}

			return $data;
		};

		if (!method_exists($model, 'getForm')) {
			return $noForm($data);
		}

		try {
			$form = $model->getForm(array_merge($data, $formContext), false);
		} catch (Throwable) {
			return $noForm($data);
		}

		if (!$form instanceof \Joomla\CMS\Form\Form) {
			return $noForm($data);
		}

		$xml = $form->getXml();

		if (!$xml instanceof \SimpleXMLElement) {
			return $noForm($data);
		}

		[$work, $originals] = FormDataFilter::decodeJsonGroups($xml, $data);
		$plan               = FormDataFilter::plan($xml, $work);

		if ($plan['form'] !== []) {
			$subset = [];

			foreach ($plan['form'] as $path) {
				$subset = FormDataFilter::set($subset, $path, FormDataFilter::get($work, $path));
			}

			$filtered = $form->filter($subset);
			$filtered = is_array($filtered) ? $filtered : [];

			foreach ($plan['form'] as $path) {
				$value = FormDataFilter::get($filtered, $path);

				// Rows of a repeatable field the form could not read (it would
				// not load, or they were sent as text that isn't JSON) are kept,
				// text-filtered, instead of being saved as empty. For any other
				// field null is the filter's own answer.
				if ($value === null && FormDataFilter::isSubform($xml, $path)) {
					$value = $noForm(['v' => FormDataFilter::get($work, $path)])['v'];
				}

				if (!is_array($value)) {
					$value = is_scalar($value) ? (string) $value : '';
				}

				$work = FormDataFilter::set($work, $path, $value);
			}
		}

		if ($plan['clean'] !== []) {
			$filter = \Joomla\CMS\Filter\InputFilter::getInstance();
			$clean  = static fn (string $value): mixed => $filter->clean($value, '');

			foreach ($plan['clean'] as $path) {
				$work = FormDataFilter::set($work, $path, FormDataFilter::cleanStrings(FormDataFilter::get($work, $path), $clean));
			}
		}

		foreach ($plan['url'] as $path) {
			$value = FormDataFilter::get($work, $path);

			if (is_string($value) && FormDataFilter::unsafeUrlScheme($value)) {
				throw new McpException(-32602, 'Nothing was saved. ' . implode('.', $path)
					. ' must be a web address: javascript:, vbscript: and data: links are not allowed.');
			}
		}

		return FormDataFilter::encodeJsonGroups($work, $originals);
	}
}
