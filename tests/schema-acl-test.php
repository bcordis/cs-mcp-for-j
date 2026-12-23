<?php

/**
 * The Schema.org write tools apply Joomla's own permissions (SchemaAclTrait):
 * an item's schema needs the right to edit the item, other contexts a Super
 * User, and the site-wide profile the plugin edit screen's permissions. Checks
 * the profile rule and the item rule for contexts that need no lookup with a
 * stand-in user, and that every Schema.org write tool checks before writing.
 *
 * Run: php tests/schema-acl-test.php
 */

declare(strict_types=1);

namespace Joomla\CMS\User {
	class User
	{
		/** @param array<string, list<string>> $grants asset => actions */
		public function __construct(public int $id = 0, private array $grants = [], private bool $superUser = false)
		{
		}

		public function authorise(string $action, ?string $asset = null): bool
		{
			return $this->superUser || \in_array($action, $this->grants[(string) $asset] ?? [], true);
		}
	}
}

namespace Joomla\Database {
	class ParameterType
	{
		public const INTEGER = 'int';
	}
}

namespace {
	define('_JEXEC', 1);

	$root = dirname(__DIR__);
	require $root . '/packages/com_csmcpforj/admin/src/MCP/McpException.php';
	require $root . '/packages/plg_system_csmcpforj/src/Tools/Articles/ArticleAclTrait.php';
	require $root . '/packages/plg_system_csmcpforj/src/Tools/Contacts/ContactEditTrait.php';
	require $root . '/packages/plg_system_csmcpforj/src/Tools/SchemaOrg/SchemaAclTrait.php';

	use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
	use Joomla\CMS\User\User;

	final class SchemaProbe
	{
		use \Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\SchemaAclTrait;

		public object $db;

		/** @param ?object $row What the item lookup finds. */
		public function __construct(?object $row = null)
		{
			$this->db = new class ($row) {
				public function __construct(private ?object $row)
				{
				}

				public function getQuery(bool $new = false): static
				{
					return $this;
				}

				public function __call(string $name, array $args): static
				{
					return $this;
				}

				public function quoteName(string|array $n): string|array
				{
					return $n;
				}

				public function setQuery(mixed $q): static
				{
					return $this;
				}

				public function loadObject(): ?object
				{
					return $this->row;
				}
			};
		}

		public function profile(User $u): bool
		{
			try {
				$this->requireCanEditSchemaSiteProfile($u);

				return true;
			} catch (McpException) {
				return false;
			}
		}

		public function item(User $u, string $context, bool $mustExist = true): bool
		{
			try {
				$this->requireCanEditSchemaItem($u, $context, 5, $mustExist);

				return true;
			} catch (McpException) {
				return false;
			}
		}
	}

	$pass = 0;
	$fail = 0;

	function check(bool $ok, string $what): void
	{
		global $pass, $fail;

		if ($ok) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL: $what\n";
		}
	}

	$p       = new SchemaProbe(null);
	$super   = new User(1, [], true);
	$editor  = new User(2, ['com_content.article.5' => ['core.edit'], 'com_plugins' => ['core.edit']]);
	$plugins = new User(3, ['com_plugins' => ['core.manage', 'core.edit']]);

	check($p->profile($super), 'Super User may change the site profile');
	check($p->profile($plugins), 'Plugins manage + edit may change the site profile');
	check(!$p->profile($editor), 'Edit on Plugins without the Plugins screen may not');
	check(!$p->profile(new User(4)), 'no permissions may not');

	check(!$p->item($editor, 'com_example.thing'), 'other contexts need a Super User');
	check($p->item($super, 'com_example.thing'), 'Super User may set other contexts');

	// Articles and contacts: the item must exist and be editable by the caller.
	$found   = new SchemaProbe((object) ['id' => 5, 'created_by' => 7, 'catid' => 4]);
	$missing = new SchemaProbe(null);
	$editOwn = new User(7, ['com_content.article.5' => ['core.edit.own'], 'com_contact.category.4' => ['core.edit.own']]);
	$other   = new User(8, ['com_content.article.5' => ['core.edit.own']]);
	check($found->item($editor, 'com_content.article'), 'Edit on the article may set its schema');
	check($found->item($editOwn, 'com_content.article'), 'Edit Own on your own article may set its schema');
	check(!$found->item($other, 'com_content.article'), 'Edit Own on someone else\'s article may not');
	check(!$found->item(new User(9), 'com_content.article'), 'no Edit may not');
	check($found->item($editOwn, 'com_contact.contact'), 'Edit Own on your own contact may set its schema');
	check(!$found->item($editor, 'com_contact.contact'), 'article rights do not reach contacts');
	check(!$found->item(new User(8, ['com_contact.category.4' => ['core.edit.own']]), 'com_contact.contact'), 'Edit Own on someone else\'s contact may not');
	check($found->item(new User(8, ['com_contact.category.4' => ['core.edit']]), 'com_contact.contact'), 'Edit on the contact\'s category may');
	check(!$found->item(new User(7, ['com_contact.contact.5' => ['core.edit']]), 'com_contact.contact'), 'contacts have no asset of their own: it is never asked');
	check(!$missing->item($editor, 'com_contact.contact'), 'a missing contact is refused');
	check(!$missing->item($super, 'com_content.article'), 'a missing article is refused, even for a Super User');
	check($missing->item($super, 'com_content.article', false), 'a Super User may clear a row whose article is gone');
	check(!$missing->item($editor, 'com_content.article', false), 'nobody else may');

	// Every Schema.org write tool checks before it writes.
	$dir = $root . '/packages/plg_system_csmcpforj/src/Tools/SchemaOrg/';

	foreach (glob($dir . '*Tool.php') as $file) {
		$src = (string) file_get_contents($file);

		if (!str_contains($src, "getRequiredPermission(): string { return 'write'; }")) {
			continue;
		}

		$name    = basename($file);
		$checkAt = min(array_filter([strpos($src, 'requireCanEditSchemaItem('), strpos($src, 'requireCanEditSchemaSiteProfile(')], 'is_int') ?: [PHP_INT_MAX]);
		$writeAt = min(array_filter([strpos($src, '->insert('), strpos($src, '->update('), strpos($src, '->delete(')], 'is_int') ?: [PHP_INT_MAX]);
		check(str_contains($src, 'use SchemaAclTrait;'), $name . ' uses SchemaAclTrait');
		check($checkAt < $writeAt, $name . ' checks permissions before writing');
	}

	// Contexts are lower-cased and trimmed before any check, as the database compares them.
	$dir = dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Tools/SchemaOrg/';
	foreach (['GetArticleSchemaTool', 'SetArticleSchemaTool', 'SetArticleCustomJsonldTool', 'ClearArticleSchemaTool'] as $t) {
		check(str_contains((string) file_get_contents($dir . $t . '.php'), "strtolower(trim((string) (\$arguments['context']"), $t . ' normalises the context');
	}
	check(str_contains((string) file_get_contents($dir . 'SetArticleCustomJsonldBulkTool.php'), "strtolower(trim((string) (\$update['context']"), 'bulk tool normalises the context');

	echo "schema-acl-test: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
