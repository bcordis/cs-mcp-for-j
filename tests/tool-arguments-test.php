<?php

/**
 * Offline tests (no Joomla needed, stubs below):
 *
 *  1. refuseUnknownArguments() (#74): a tool with no arguments declares
 *     `properties` as `new \stdClass()`; that must not throw a TypeError.
 *     Unknown keys are refused; "Nothing was saved." only on write tools.
 *  2. The article tools the 2.14.0 security check named refuse unknown
 *     arguments: publish/unpublish (ArticleStateTool), get_article_version,
 *     list_article_versions.
 *  3. install_extension reports a component's element like Joomla does when
 *     the manifest has no <element> (GDPR: <name>GDPR</name> → com_gdpr).
 *
 * Run: php tests/tool-arguments-test.php
 */

declare(strict_types=1);

namespace Joomla\Database {
	interface DatabaseInterface {}
}

namespace Joomla\CMS\User {
	class User {}
}

namespace {
	define('_JEXEC', 1);

	$admin  = dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/MCP';
	$plugin = dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Tools';

	require $admin . '/ToolInterface.php';
	require $admin . '/McpException.php';
	require $admin . '/AbstractTool.php';
	require $plugin . '/Extensions/InstallExtensionTool.php';

	use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
	use Cybersalt\Component\Csmcpforj\Administrator\MCP\McpException;
	use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
	use Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\InstallExtensionTool;
	use Joomla\CMS\User\User;

	$fail = 0;
	$pass = 0;

	$check = static function (string $name, bool $ok) use (&$fail, &$pass): void {
		if ($ok) {
			$pass++;

			return;
		}

		$fail++;
		fwrite(STDERR, "FAIL: $name\n");
	};

	$db = new class implements \Joomla\Database\DatabaseInterface {};

	$tool = static function (object|array $properties, string $permission) use ($db): AbstractTool {
		return new class ($db, $properties, $permission) extends AbstractTool {
			public function __construct($db, private object|array $props, private string $perm)
			{
				parent::__construct($db);
			}

			public function getName(): string { return 'test_tool'; }

			public function getDescription(): string { return ''; }

			public function getInputSchema(): array { return ['type' => 'object', 'properties' => $this->props]; }

			public function getRequiredPermission(): string { return $this->perm; }

			protected function run(array $arguments, User $actor): ToolResult { throw new \LogicException('not used'); }

			public function check(array $arguments): string
			{
				try {
					$this->refuseUnknownArguments($arguments);

					return 'ok';
				} catch (McpException $e) {
					return $e->getMessage();
				}
			}
		};
	};

	// --- 1. refuseUnknownArguments ------------------------------------------------
	try {
		$noArgs = $tool(new \stdClass(), 'use');
		$check('no-argument tool, no arguments: accepted (#74)', $noArgs->check([]) === 'ok');
		$check('no-argument tool, an argument: refused (#74)', str_contains($noArgs->check(['x' => 1]), 'has no argument named x'));
	} catch (\TypeError $e) {
		$check('no-argument tool must not throw TypeError (#74): ' . $e->getMessage(), false);
	}

	$write = $tool(['id' => ['type' => 'integer']], 'write');
	$read  = $tool(['id' => ['type' => 'integer']], 'use');
	$check('known argument accepted', $write->check(['id' => 3]) === 'ok');
	$check('write tool: "Nothing was saved." prefix', str_starts_with($write->check(['id' => 3, 'foo' => 1]), 'Nothing was saved. test_tool has no argument named foo'));
	$check('read tool: no "saved" wording', $read->check(['bar' => 1]) === 'test_tool has no argument named bar.');

	// --- 2. the article tools call it ---------------------------------------------
	foreach (['ArticleStateTool', 'GetArticleVersionTool', 'ListArticleVersionsTool', 'RestoreArticleVersionTool'] as $class) {
		$src = (string) file_get_contents($plugin . '/Articles/' . $class . '.php');
		$check($class . ' refuses unknown arguments', str_contains($src, '$this->refuseUnknownArguments($arguments);'));
	}

	// --- 3. install_extension element ---------------------------------------------
	$extract = new \ReflectionMethod(InstallExtensionTool::class, 'extractElement');
	$install = new InstallExtensionTool($db);
	$el      = static fn (string $xml, string $type): string => $extract->invoke($install, simplexml_load_string($xml), $type);

	$check('component without <element>: com_ + name', $el('<extension><name>GDPR</name></extension>', 'component') === 'com_gdpr');
	$check('component <name> with spaces/symbols cleaned', $el('<extension><name>My Comp!</name></extension>', 'component') === 'com_mycomp');
	$check('component <element> kept, lowercased', $el('<extension><name>X</name><element>com_Foo</element></extension>', 'component') === 'com_foo');
	$check('component <element> without prefix gets com_', $el('<extension><element>bar</element></extension>', 'component') === 'com_bar');
	$check('package: pkg_ + packagename', $el('<extension><packagename>csmcpforj</packagename></extension>', 'package') === 'pkg_csmcpforj');
	$check('plugin: element as is', $el('<extension><element>gdpr</element></extension>', 'plugin') === 'gdpr');
	$check('module: from <filename module=…>', $el('<extension><files><filename module="mod_Test">mod_test.php</filename></files></extension>', 'module') === 'mod_test');
	$check('plugin: from <folder plugin=…> (J4 namespaced)', $el('<extension><files><folder plugin="mcpthing">services</folder><folder>src</folder></files></extension>', 'plugin') === 'mcpthing');
	$check('plugin: no files, no element → ""', $el('<extension><name>x</name></extension>', 'plugin') === '');

	// 4. Yes/no arguments sent as text: "no" must never count as yes.
	$bools = new \ReflectionMethod(AbstractTool::class, 'booleansFromText');
	$flag  = $tool(['f' => ['type' => 'boolean'], 't' => ['type' => ['boolean', 'string']], 'n' => (object) ['type' => ['boolean', 'null']], 's' => ['type' => 'string'], 'i' => ['type' => ['boolean', 'integer']]], 'write');
	$conv  = static function (array $in) use ($bools, $flag): mixed {
		try {
			return $bools->invoke($flag, $in);
		} catch (McpException $e) {
			return 'refused';
		}
	};

	foreach (['false', 'FALSE', ' no ', 'off', '0', '', 0, 0.0, false] as $no) {
		$check('means no: ' . var_export($no, true), $conv(['f' => $no]) === ['f' => false]);
	}
	foreach (['true', 'True', 'yes', 'on', '1', 1, true] as $yes) {
		$check('means yes: ' . var_export($yes, true), $conv(['f' => $yes]) === ['f' => true]);
	}
	foreach (['maybe', 'nein', 2, -1, [], [false], ['x' => 1]] as $odd) {
		$check('refused: ' . var_export($odd, true), $conv(['f' => $odd]) === 'refused');
	}
	$check('null is left alone', $conv(['f' => null]) === ['f' => null]);
	$check('text where text is allowed too', $conv(['t' => 'no', 's' => 'false']) === ['t' => 'no', 's' => 'false']);
	$check('boolean or null, schema as object', $conv(['n' => 'no']) === ['n' => false]);
	$check('boolean or number: a word is turned, a number stays', [$conv(['i' => 'no']), $conv(['i' => 'true']), $conv(['i' => 0]), $conv(['i' => 5]), $conv(['i' => '5']), $conv(['i' => 'maybe'])] === [['i' => false], ['i' => true], ['i' => 0], ['i' => 5], ['i' => '5'], 'refused']);
	$check('an argument the schema does not know', $conv(['x' => 'no']) === ['x' => 'no']);

	echo "tool-arguments-test: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
