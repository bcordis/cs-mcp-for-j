<?php

/**
 * The read tools show what Joomla would show the caller (ReadAccessTrait):
 * Super Users everything; with the component's admin screen, the admin
 * list's Access rule; anyone else what the site shows them, plus items they
 * may edit. Checks the trait's rules with a stand-in user, and that the read
 * tools use them.
 *
 * Run: php tests/read-access-test.php
 */

declare(strict_types=1);

namespace Joomla\CMS\User {
	class User
	{
		/**
		 * @param array<string, list<string>> $grants asset => actions
		 * @param list<int>                   $levels
		 */
		public function __construct(public int $id = 0, private array $grants = [], private array $levels = [1], private bool $superUser = false)
		{
		}

		public function authorise(string $action, ?string $asset = null): bool
		{
			return $this->superUser || \in_array($action, $this->grants[(string) $asset] ?? [], true);
		}

		public function getAuthorisedViewLevels(): array
		{
			return $this->levels;
		}
	}
}

namespace {
	define('_JEXEC', 1);

	$root = dirname(__DIR__);
	require $root . '/packages/plg_system_csmcpforj/src/Tools/ReadAccessTrait.php';

	use Joomla\CMS\User\User;

	final class ReadProbe
	{
		use \Cybersalt\Plugin\System\Csmcpforj\Tools\ReadAccessTrait;

		public object $db;

		public function __construct()
		{
			$this->db = new class {
				public function quoteName(string $n): string
				{
					return '`' . str_replace('.', '`.`', $n) . '`';
				}

				public function quote(string $v): string
				{
					return "'" . addslashes($v) . "'";
				}
			};
		}

		public function siteSql(User $u): string
		{
			return $this->readSiteCondition($u, 'a', 'published', [1], true);
		}

		public function scope(User $u, string $c): string
		{
			return $this->readScope($u, $c);
		}

		public static function window(?string $up, ?string $down, string $now): bool
		{
			return self::readInPublishWindow($up, $down, $now);
		}

		public static function onSite(User $u, array $row, string $now): bool
		{
			return self::readRowOnSite($u, $row, 'published', [1], $now);
		}

		public function tag(User $u, array $row): bool
		{
			return $this->readTagRow($u, $row, $this->readScope($u, 'com_tags'));
		}

		public function field(User $u, array $row): bool
		{
			return $this->readFieldRow($u, $row);
		}

		public function category(User $u, array $row, string $scope): bool
		{
			return $this->readCategoryRow($u, $row, 'com_content', $scope);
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

	$p       = new ReadProbe();
	$now     = '2026-12-22 12:00:00';
	$super   = new User(1, [], [1, 2, 3, 6], true);
	$manager = new User(2, ['com_content' => ['core.manage'], '' => ['core.login.admin']], [1, 2]);
	$noLogin = new User(4, ['com_content' => ['core.manage']], [1, 2]);
	$author  = new User(3, ['com_content.category.9' => ['core.create']], [1, 2]);

	// The other article read tools use the same rule.
	$tools = dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Tools';
	check(str_contains((string) file_get_contents($tools . '/SchemaOrg/ListArticlesWithSchemaTool.php'), '$this->articlesReadCondition($actor)'), 'list_articles_with_schema uses the article read rule');
	check(str_contains((string) file_get_contents($tools . '/SchemaOrg/GetArticleSchemaTool.php'), '$this->articleIdReadable($actor, $itemId)'), 'get_article_schema uses the article read rule');
	$gfv = (string) file_get_contents($tools . '/Fields/GetFieldValuesTool.php');
	check(str_contains($gfv, '$this->articleIdReadable($actor, $itemId)') && str_contains($gfv, '$this->categoryIdReadable($actor, $itemId, $component)'), 'get_custom_field_values uses the article and category read rules');

	// Scope.
	check($p->scope($super, 'com_content') === 'all', 'Super User sees everything');
	check($p->scope($manager, 'com_content') === 'admin', 'Access Administration Interface gives the admin rule');
	check($p->scope($noLogin, 'com_content') === 'site', 'Access Administration Interface without Administrator Login: site rule');
	check($p->scope($author, 'com_content') === 'site', 'no admin screen gives the site rule');
	check($p->scope($manager, 'com_modules') === 'site', 'the scope is per component');

	// Publishing window.
	check(ReadProbe::window(null, null, $now), 'no dates is open');
	check(ReadProbe::window('2026-01-01 00:00:00', null, $now), 'started is open');
	check(!ReadProbe::window('2027-01-01 00:00:00', null, $now), 'not started yet is closed');
	check(!ReadProbe::window(null, '2026-12-01 00:00:00', $now), 'finished is closed');
	check(ReadProbe::window('', '0000-00-00 00:00:00', $now), 'empty and zero dates are open');

	// Site rows (menu items, modules).
	$row = ['published' => 1, 'access' => 1, 'publish_up' => null, 'publish_down' => null];
	check(ReadProbe::onSite($author, $row, $now), 'published public row is on the site');
	check(!ReadProbe::onSite($author, ['published' => 0] + $row, $now), 'unpublished row is not');
	check(!ReadProbe::onSite($author, ['published' => -2] + $row, $now), 'trashed row is not');
	check(!ReadProbe::onSite($author, ['access' => 3] + $row, $now), 'row in a level they cannot view is not');
	check(!ReadProbe::onSite($author, ['publish_up' => '2027-01-01 00:00:00'] + $row, $now), 'row not started yet is not');

	// Categories.
	$cat = ['id' => 5, 'access' => 1, 'published' => 1, 'created_user_id' => 99];
	check($p->category($author, $cat, 'site'), 'published public category is visible');
	check(!$p->category($author, ['published' => 0] + $cat, 'site'), 'unpublished category hidden on the site rule');
	check($p->category($manager, ['published' => 0] + $cat, 'admin'), 'unpublished category visible on the admin rule');
	check(!$p->category($manager, ['access' => 3] + $cat, 'admin'), 'admin rule still needs the Access level');
	check($p->category($author, ['id' => 9, 'published' => 0] + $cat, 'site'), 'an unpublished category they may add articles to is visible');
	check(!$p->category($author, ['id' => 9, 'published' => 0, 'access' => 3] + $cat, 'site'), '... but not outside their viewing levels');
	check(!$p->category($author, ['id' => 9, 'access' => 3] + $cat, 'site'), '... nor a published one outside them');
	check(!$p->category($author, ['id' => 9, 'published' => -2] + $cat, 'site'), '... nor a trashed one');
	check($p->category($super, ['published' => -2, 'access' => 3] + $cat, 'all'), 'Super User sees any category');

	$editor = new User(7, ['com_content.category.5' => ['core.edit', 'core.edit.own']], [1]);
	check(!$p->category($editor, ['published' => 0, 'created_user_id' => 7] + $cat, 'site'), 'Edit alone does not show an unpublished category: categories are edited in the admin only');

	// Tags.
	$tagAdmin = new User(9, ['com_tags' => ['core.manage'], '' => ['core.login.admin']], [1, 2]);
	$tag      = ['id' => 4, 'access' => 1, 'published' => 1];
	check($p->tag($author, $tag), 'published public tag is visible');
	check(!$p->tag($author, ['published' => 0] + $tag), 'unpublished tag hidden on the site rule');
	check(!$p->tag($author, ['access' => 3] + $tag), 'tag outside the viewing levels hidden');
	check($p->tag($tagAdmin, ['published' => 0] + $tag), 'unpublished tag visible with the Tags screen');
	check(!$p->tag($tagAdmin, ['access' => 3] + $tag), 'the Tags screen still needs the Access level');
	check(!$p->tag($manager, ['published' => 0] + $tag), 'access to Articles says nothing about Tags');
	check($p->tag($super, ['published' => -2, 'access' => 3] + $tag), 'Super User sees any tag');

	// Custom fields and field groups: the component of the context decides.
	$field = ['id' => 3, 'context' => 'com_content.article', 'access' => 1, 'state' => 1, 'group_id' => 0, 'group_access' => null, 'group_state' => null];
	$group = ['group_id' => 2, 'group_access' => 1, 'group_state' => 1];
	check($p->field($author, $field), 'published public field is visible');
	check($p->field($author, $group + $field), '... in a published public group too');
	check(!$p->field($author, ['state' => 0] + $field), 'unpublished field hidden on the site rule');
	check(!$p->field($author, ['access' => 3] + $field), 'field outside the viewing levels hidden');
	check(!$p->field($author, ['group_state' => 0] + $group + $field), 'field in an unpublished group hidden on the site rule');
	check(!$p->field($author, ['group_access' => 3] + $group + $field), 'field in a group outside the viewing levels hidden');
	check(!$p->field($author, ['group_access' => null, 'group_state' => null] + $group + $field), 'field whose group is gone hidden');
	check($p->field($manager, ['state' => 0] + $field), 'unpublished field visible with the component\'s admin screen');
	check($p->field($manager, ['group_state' => 0] + $group + $field), '... in an unpublished group too');
	check(!$p->field($manager, ['access' => 3] + $field), 'the admin rule still needs the Access level');
	check(!$p->field($manager, ['group_access' => 3] + $group + $field), '... of the group too');
	check(!$p->field($manager, ['context' => 'com_users.user', 'state' => 0] + $field), 'access to Articles says nothing about user fields');
	check($p->field($super, ['state' => -2, 'access' => 3] + $field), 'Super User sees any field');

	// The SQL form of the site rule.
	$sql = $p->siteSql($author);
	check(str_contains($sql, '`a`.`access` IN (1,2)'), 'site SQL limits the Access level');
	check(str_contains($sql, '`a`.`published` IN (1)'), 'site SQL limits the state');
	check(str_contains($sql, '`a`.`publish_up` IS NULL OR') && str_contains($sql, '`a`.`publish_down` IS NULL OR'), 'site SQL checks the dates');
	check(str_contains($p->siteSql(new User(8, [], [])), 'IN (0)'), 'no viewing levels matches nothing rather than breaking the SQL');

	// The read tools use it.
	$tools = [
		'Articles/GetArticleTool.php'         => 'articleReadable(',
		'Articles/ListArticlesTool.php'       => 'articlesReadCondition(',
		'Articles/ListCategoriesTool.php'     => 'readCategoryRow(',
		'Categories/GetCategoryTool.php'      => 'readCategoryRow(',
		'Categories/ListCategoriesInTool.php' => 'readCategoryRow(',
		'Menus/GetMenuItemTool.php'           => 'menuItemReadable(',
		'Menus/ListMenuItemsTool.php'         => 'readSiteCondition(',
		'Menus/ListMenusTool.php'             => 'readSiteCondition(',
		'Tags/GetTagTool.php'                 => 'readTagRow(',
		'Tags/ListTagsTool.php'               => 'readScope($actor, \'com_tags\')',
		'Fields/GetCustomFieldTool.php'       => 'readFieldRow(',
		'Fields/ListCustomFieldsTool.php'     => 'readFieldRow(',
		'Fields/GetFieldGroupTool.php'        => 'readFieldRow(',
		'Fields/ListFieldGroupsTool.php'      => 'readFieldRow(',
		'Modules/GetModuleTool.php'           => 'moduleReadable(',
		'Modules/ListModulesTool.php'         => 'readSiteCondition(',
	];

	foreach ($tools as $file => $call) {
		$src = (string) file_get_contents($root . '/packages/plg_system_csmcpforj/src/Tools/' . $file);
		check(str_contains($src, 'ReadAccessTrait;') && str_contains($src, $call), $file . ' applies the read rules');
	}

	echo "read-access-test: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
