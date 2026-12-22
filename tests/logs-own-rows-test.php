<?php

/**
 * Offline tests for the Logs screen's row scope (no Joomla needed):
 *
 *  1. LogsModel::ownerScope(): core.admin on MCP for J sees every row,
 *     anyone else only their own, nobody signed in none.
 *  2. LogsModel::csvRow(): cells that a spreadsheet would run as a formula
 *     (= + - @, tab, carriage return) are defused.
 *  3. Every read of the log on the Logs screen and Dashboard is scoped.
 *
 * Run: php tests/logs-own-rows-test.php
 */

declare(strict_types=1);

namespace {
	define('_JEXEC', 1);
}

// Just enough of Joomla for the model class to load.
namespace Joomla\CMS\MVC\Model {
	if (!class_exists(ListModel::class)) {
		class ListModel
		{
			public function __construct($config = [])
			{
			}
		}
	}
}

namespace {
	$admin = dirname(__DIR__) . '/packages/com_csmcpforj/admin';

	require $admin . '/src/Model/LogsModel.php';

	use Cybersalt\Component\Csmcpforj\Administrator\Model\LogsModel;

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

	$user = static function (int $id, array $grants, bool $guest = false): object {
		return new class ($id, $grants, $guest) {
			public function __construct(public int $id, private array $grants, public bool $guest)
			{
			}

			public function authorise(string $action, ?string $asset = null): bool
			{
				return \in_array($action . '@' . ($asset ?? ''), $this->grants, true);
			}
		};
	};

	// --- ownerScope ---------------------------------------------------------------
	$check('core.admin on MCP for J sees every row', LogsModel::ownerScope($user(42, ['core.admin@com_csmcpforj', 'core.manage@com_csmcpforj'])) === null);
	$check('core.manage only sees own rows', LogsModel::ownerScope($user(7, ['core.manage@com_csmcpforj'])) === 7);
	$check('core.options only sees own rows', LogsModel::ownerScope($user(8, ['core.manage@com_csmcpforj', 'core.options@com_csmcpforj'])) === 8);
	$check('core.admin elsewhere only sees own rows', LogsModel::ownerScope($user(9, ['core.admin@com_content'])) === 9);
	$check('guest sees nothing', LogsModel::ownerScope($user(0, [], true)) === -1);
	$check('id 0 sees nothing (not the anonymous rows)', LogsModel::ownerScope($user(0, ['core.admin@com_csmcpforj'])) === -1);
	$check('no user sees nothing', LogsModel::ownerScope(null) === -1);

	// --- csvRow -------------------------------------------------------------------
	$csv = new ReflectionMethod(LogsModel::class, 'csvRow');
	$row = static fn (string $cell): string => $csv->invoke(null, [$cell]);

	foreach (['=SUM(A1)', '+1', '-1', '@x', "\tx", "\rx"] as $cell) {
		$check('formula defused: ' . json_encode($cell), str_starts_with($row($cell), "\"'"));
	}

	$check('plain cell unchanged', $row('tools/call') === '"tools/call"');
	$check('quotes doubled', $row('a "b"') === '"a ""b"""');
	$check('control characters removed', $row("a\x01b") === '"ab"');
	$check('inner tab kept', $row("a\tb") === "\"a\tb\"");

	// --- Source checks --------------------------------------------------------------
	$model = (string) file_get_contents($admin . '/src/Model/LogsModel.php');
	$check('base query is scoped', (bool) preg_match('/function baseQuery\(\): QueryInterface\s*\{\s*\$db = \$this->getDatabase\(\);\s*return \$this->applyScope\(/', $model));
	$check('stats are scoped', str_contains($model, "\$this->applyScope(\$db->getQuery(true), 'user_id')"));
	$check('list, dump and CSV use the base query', substr_count($model, '$this->baseQuery()') >= 2 && str_contains($model, 'setQuery($this->getListQuery(), 0, 5000)'));

	$controller = (string) file_get_contents($admin . '/src/Controller/LogsController.php');
	$check('delete limited to own rows, the count of protection entries too', str_contains($controller, '$user  = Factory::getApplication()->getIdentity();') && str_contains($controller, '$scope = LogsModel::ownerScope($user);')
		&& str_contains($controller, "\$query->where(\$db->quoteName('user_id') . ' = ' . (int) \$scope);") && str_contains($controller, "\$audit->where(\$db->quoteName('user_id') . ' = ' . (int) \$scope);"));
	$check('clear all needs core.admin', str_contains($controller, "!\$this->allowed('core.delete') || !\$this->allowed('core.admin')"));

	$view = (string) file_get_contents($admin . '/src/View/Logs/HtmlView.php');
	$check('logs notice scoped', str_contains($view, 'unclaimedAuthorizations(7, $model->viewerScope())'));

	$dash = (string) file_get_contents($admin . '/src/View/Dashboard/HtmlView.php');
	$check('dashboard problem count scoped', str_contains($dash, 'LogsModel::ownerScope($viewer)'));
	$check('dashboard notice scoped', str_contains($dash, 'unclaimedAuthorizations(7, $logScope)'));

	echo "logs-own-rows-test: $pass passed, $fail failed\n";

	exit($fail === 0 ? 0 : 1);
}
