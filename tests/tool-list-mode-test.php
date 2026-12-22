<?php

/**
 * Offline tests for the tool list sizes (#75): ToolListMode (which size an
 * app gets, the lean list) and CompactTools (find_tools). No Joomla needed.
 *
 * Run: php tests/tool-list-mode-test.php
 */

declare(strict_types=1);

namespace {
	define('_JEXEC', 1);

	$admin = dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/MCP';

	require $admin . '/ToolResult.php';
	require $admin . '/ToolListMode.php';
	require $admin . '/CompactTools.php';
	require $admin . '/AddonTargets.php';

	use Cybersalt\Component\Csmcpforj\Administrator\MCP\AddonTargets;
	use Cybersalt\Component\Csmcpforj\Administrator\MCP\CompactTools;
	use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolListMode;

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

	$descriptor = static fn (string $name, string $description, bool $readOnly, array $properties = []): array => [
		'name'        => $name,
		'description' => $description,
		'inputSchema' => ['type' => 'object', 'properties' => $properties],
		'annotations' => ['readOnlyHint' => $readOnly, 'destructiveHint' => str_starts_with($name, 'delete_')],
	];

	// --- 1. which app -----------------------------------------------------------
	$check('ChatGPT by user agent', ToolListMode::detectApp('openai-mcp/1.0.0') === 'chatgpt');
	$check('Claude by user agent', ToolListMode::detectApp('Claude-User/1.0') === 'claude');
	$check('unknown app', ToolListMode::detectApp('node') === 'other');
	$check('ChatGPT by its OAuth redirect, generic UA', ToolListMode::detectApp('Python/3.14 aiohttp/3.14.4', 'ChatGPT ["https://chatgpt.com/connector_platform_oauth_redirect"]') === 'chatgpt');
	$check('Claude by its OAuth redirect', ToolListMode::detectApp('python-httpx/0.28', 'Claude ["https://claude.ai/api/mcp/auth_callback"]') === 'claude');
	$check('OAuth app checked before the UA', ToolListMode::detectApp('Claude-User', 'x ["https://chatgpt.com/cb"]') === 'chatgpt');
	$check('unknown OAuth app falls back to UA', ToolListMode::detectApp('openai-mcp/1.0.0', 'Cursor ["cursor://cb"]') === 'chatgpt');
	$check('fromRequest passes the OAuth app', ToolListMode::fromRequest('', 'aiohttp', [], 'ChatGPT')->app() === 'chatgpt');

	// --- 2. which setting -------------------------------------------------------
	$check('defaults: ChatGPT auto', ToolListMode::fromRequest('', 'openai-mcp/1.0.0', [])->setting() === 'auto');
	$check('defaults: Claude full', ToolListMode::fromRequest('', 'Claude-User', [])->setting() === 'full');
	$check('defaults: other full', ToolListMode::fromRequest('', 'curl/8', [])->setting() === 'full');
	$check('Options per app', ToolListMode::fromRequest('', 'curl/8', ['tool_list_other' => 'lean'])->setting() === 'lean');
	$check('URL wins over Options', ToolListMode::fromRequest('compact', 'Claude-User', ['tool_list_claude' => 'full'])->setting() === 'compact');
	$check('URL value marked', ToolListMode::fromRequest('compact', 'x', [])->isFromUrl());
	$check('bad URL value ignored', ToolListMode::fromRequest('huge', 'curl', [])->setting() === 'full');
	$check('bad Options value → default', ToolListMode::fromRequest('', 'openai-mcp', ['tool_list_chatgpt' => 'x'])->setting() === 'auto');

	// --- 3. automatic -------------------------------------------------------------
	$long  = str_repeat('Lists things on the site in a useful way for the user. ', 1) . str_repeat('More detail about every argument and edge case. ', 40);
	$small = [$descriptor('list_articles', 'List articles.', true)];
	$big   = [];

	for ($i = 0; $i < 150; $i++) {
		$big[] = $descriptor('tool_' . $i, $long, true);
	}

	$huge = [];

	for ($i = 0; $i < 3000; $i++) {
		$huge[] = $descriptor('tool_' . $i, $long, true, ['a' => ['type' => 'string', 'description' => 'x']]);
	}

	$chatgpt = new ToolListMode('chatgpt', 'auto');
	$check('auto, ChatGPT, small list → full', $chatgpt->choose($small) === 'full');
	$check('auto, ChatGPT, big but lean fits → lean', ToolListMode::bytes($big) > 290000 && $chatgpt->choose($big) === 'lean');
	$check('auto, ChatGPT, huge → compact', $chatgpt->choose($huge) === 'compact');
	$check('auto, Claude → full', (new ToolListMode('claude', 'auto'))->choose($huge) === 'full');
	$check('auto, other app, >128 tools → compact', (new ToolListMode('other', 'auto'))->choose($big) === 'compact');
	$check('auto, other app, few tools → full', (new ToolListMode('other', 'auto'))->choose($small) === 'full');
	$check('a fixed setting is used as is', (new ToolListMode('chatgpt', 'full'))->choose($huge) === 'full');

	// #75 part 3: warn when a fixed size goes over the app's known limit.
	$check('oversize: auto never warns (ChatGPT)', (new ToolListMode('chatgpt', 'auto'))->oversizeWarning($huge) === null);
	$check('oversize: auto never warns (other)', (new ToolListMode('other', 'auto'))->oversizeWarning($big) === null);
	$w = (new ToolListMode('chatgpt', 'full'))->oversizeWarning($big);
	$check('oversize: ChatGPT on Full with a big list warns', is_string($w) && str_contains($w, 'Tool list for ChatGPT') && str_contains($w, 'KB'));
	$check('oversize: ChatGPT on Full with a small list is fine', (new ToolListMode('chatgpt', 'full'))->oversizeWarning($small) === null);
	$check('oversize: compact never warns', (new ToolListMode('chatgpt', 'compact'))->oversizeWarning($huge) === null);
	$check('oversize: Claude has no known limit', (new ToolListMode('claude', 'full'))->oversizeWarning($huge) === null);
	$check('oversize: other app is not warned about (no byte limit)', (new ToolListMode('other', 'full'))->oversizeWarning($huge) === null);
	$w = (new ToolListMode('chatgpt', 'lean', true))->oversizeWarning($huge);
	$check('oversize: a ?tools= size names the URL fix', is_string($w) && str_contains($w, '?tools=lean'));

	// --- 4. lean list -------------------------------------------------------------
	$tool = $descriptor('update_thing', 'Update a thing on the site, e.g. its title or its state. Second sentence with more detail.', false, [
		'state' => ['type' => 'integer', 'enum' => [0, 1], 'description' => 'The new state of the thing, as a number. 1 = published, 0 = unpublished.'],
		'rows'  => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
			'x' => ['type' => 'string', 'description' => str_repeat('word ', 60)],
		]]],
	]);
	$tool['inputSchema']['required'] = ['state'];
	$lean = ToolListMode::lean([$tool])[0];

	$check('lean: first sentence kept, "e.g." does not end it', $lean['description'] === 'Update a thing on the site, e.g. its title or its state.');
	$check('lean: short argument description kept whole', $lean['inputSchema']['properties']['state']['description'] === 'The new state of the thing, as a number. 1 = published, 0 = unpublished.');
	$check('lean: enum + required kept', $lean['inputSchema']['properties']['state']['enum'] === [0, 1] && $lean['inputSchema']['required'] === ['state']);
	$check('lean: nested argument cut to ≤120 chars', mb_strlen($lean['inputSchema']['properties']['rows']['items']['properties']['x']['description']) <= 120);
	$check('lean: annotations kept', $lean['annotations'] === $tool['annotations']);
	$check('lean list is smaller', ToolListMode::bytes(ToolListMode::lean($big)) < ToolListMode::bytes($big) / 3);
	$check('short text unchanged', ToolListMode::firstSentence('List articles.', 200) === 'List articles.');
	$check('long text without a full stop cut at a word with …', str_ends_with(ToolListMode::firstSentence(str_repeat('abc ', 100), 50), '…')
		&& mb_strlen(ToolListMode::firstSentence(str_repeat('abc ', 100), 50)) <= 50);

	// --- 5. compact descriptors ------------------------------------------------------
	$names = static fn (array $d): array => array_column($d, 'name');
	$check('compact: three tools', $names(CompactTools::descriptors(true, false)) === ['find_tools', 'run_read_tool', 'run_write_tool']);
	$check('compact, read-only session: no run_write_tool', $names(CompactTools::descriptors(true, true)) === ['find_tools', 'run_read_tool']);
	$check('lean: find_tools only', $names(CompactTools::descriptors(false, false)) === ['find_tools']);
	$check('run_write_tool marked destructive', CompactTools::descriptors(true, false)[2]['annotations']['destructiveHint'] === true);
	$check('run_read_tool marked read-only', CompactTools::descriptors(true, false)[1]['annotations']['readOnlyHint'] === true);
	$check('compact list is small', ToolListMode::bytes(CompactTools::descriptors(true, false)) < 5000);

	// --- 6. find_tools ---------------------------------------------------------------
	$available = [
		$descriptor('list_articles', 'List articles with filters.', true),
		$descriptor('update_article', 'Update an article: title, text, state.', false),
		$descriptor('delete_article', 'Delete an article.', false),
		$descriptor('list_redirects', 'List the redirect links of com_redirect: old URL, new URL, hits.', true),
		$descriptor('create_redirect', 'Create a redirect from an old URL to a new one.', false),
		$descriptor('list_menu_items', 'List menu items.', true),
	];
	$categories = ['list_articles' => 'articles', 'update_article' => 'articles', 'delete_article' => 'articles',
		'list_redirects' => 'redirects', 'create_redirect' => 'redirects', 'list_menu_items' => 'menus'];
	$find = static fn (array $args, bool $compact = true): array => json_decode(
		CompactTools::find($args, $available, $categories, $compact)->content[0]['text'], true) ?? ['_text' => CompactTools::find($args, $available, $categories, $compact)->content[0]['text']];

	$r = $find(['query' => 'add a redirect for an old address']);
	$check('query: create_redirect first', ($r['tools'][0]['name'] ?? '') === 'create_redirect');
	$check('query: run_with write for a write tool', ($r['tools'][0]['run_with'] ?? '') === 'run_write_tool');
	$check('query: full schema returned', isset($r['tools'][0]['inputSchema']));

	$r = $find(['query' => 'show articles']);
	$check('query: plural + synonym → list_articles first', ($r['tools'][0]['name'] ?? '') === 'list_articles');
	$check('query: read tool → run_read_tool', ($r['tools'][0]['run_with'] ?? '') === 'run_read_tool');

	$r = $find(['query' => 'remove article']);
	$check('query: "remove" → delete_article first, marked destructive', ($r['tools'][0]['name'] ?? '') === 'delete_article' && !empty($r['tools'][0]['destructive']));

	$r = $find(['query' => 'xyzzy']);
	$check('query: nothing matched → areas offered', ($r['tools'] ?? null) === [] && isset($r['areas']));

	$r = $find(['names' => ['update_article', 'not_here']]);
	$check('names: found + missing listed', ($r['tools'][0]['name'] ?? '') === 'update_article' && ($r['not_available'] ?? []) === ['not_here']);

	$r = $find(['area' => 'redirects']);
	$check('area: every tool in it', ($r['count'] ?? 0) === 2);
	$check('area: unknown → error', CompactTools::find(['area' => 'nope'], $available, $categories, true)->isError);

	$r = $find([]);
	$check('no arguments: areas + count', ($r['tool_count'] ?? 0) === 6 && count($r['areas'] ?? []) === 3);

	$check('unknown argument refused', CompactTools::find(['qurey' => 'x'], $available, $categories, true)->isError);

	$r = $find(['query' => 'redirect'], false);
	$check('lean mode: no run_with', !isset($r['tools'][0]['run_with']));

	$r = $find(['query' => 'article', 'limit' => 1]);
	$check('limit respected, matches counted', count($r['tools'] ?? []) === 1 && ($r['matches'] ?? 0) === 3);

	$check('numeric query word does not break scoring', CompactTools::score('404 redirect', 'list_redirects', 'redirects', 'x') > 0);

	// --- 7. add-on tools left out when their extension is missing -----------------------
	$catalog = json_decode((string) file_get_contents(dirname(__DIR__) . '/packages/com_csmcpforj/admin/catalog.fallback.json'), true);
	$targets = AddonTargets::fromCatalog($catalog['addons']);

	$check('catalog: VirtueMart add-on → com_virtuemart', ($targets['csmcpforjvirtuemart']['element'] ?? '') === 'com_virtuemart');
	$check('catalog: plugin target keeps its folder', ($targets['csmcpforjforsef']['folder'] ?? '') === 'system');
	$check('catalog: package-listed add-on under its plugin element', isset($targets['csmcpforjconvertformspro']));
	$check('catalog: template targets not checked', !isset($targets['csmcpforjvmtettemplates']) && !isset($targets['csmcpforjyootheme']));
	$check('addon element from namespace', AddonTargets::addonElement('Cybersalt\\Plugin\\System\\Csmcpforjvirtuemart\\Tools\\Products\\ListVirtuemartProductsTool') === 'csmcpforjvirtuemart');
	$check('core tools have no add-on', AddonTargets::addonElement('Cybersalt\\Plugin\\System\\Csmcpforj\\Tools\\Articles\\ListArticlesTool') === null);
	$check('third-party namespace ignored', AddonTargets::addonElement('Acme\\Plugin\\System\\Csmcpforjthing\\Tools\\X') === null);

	eval('namespace Cybersalt\\Plugin\\System\\Csmcpforjvirtuemart\\Tools; final class FakeVmTool {}');
	eval('namespace Cybersalt\\Plugin\\System\\Csmcpforjakeebabackup\\Tools; final class FakeAkeebaTool {}');
	eval('namespace Cybersalt\\Plugin\\System\\Csmcpforj\\Tools; final class FakeCoreTool {}');
	$fakeTools = [
		'list_virtuemart_products' => new \Cybersalt\Plugin\System\Csmcpforjvirtuemart\Tools\FakeVmTool(),
		'list_akeeba_backups'      => new \Cybersalt\Plugin\System\Csmcpforjakeebabackup\Tools\FakeAkeebaTool(),
		'list_articles'            => new \Cybersalt\Plugin\System\Csmcpforj\Tools\FakeCoreTool(),
	];
	$present = [AddonTargets::key($targets['csmcpforjakeebabackup']) => true];
	$missing = AddonTargets::missing($fakeTools, $targets, $present);

	$check('missing target: VirtueMart tools left out', array_keys($missing) === ['csmcpforjvirtuemart'] && $missing['csmcpforjvirtuemart']['tools'] === ['list_virtuemart_products']);
	$check('present target and core tools kept', !isset($missing['csmcpforjakeebabackup']));
	$check('no catalog → nothing left out', AddonTargets::missing($fakeTools, [], []) === []);

	// A plugin entry whose folder is missing from the catalog.
	eval('namespace Cybersalt\\Plugin\\System\\Csmcpforjnofolder\\Tools; final class FakeTool {}');
	$plain   = ['list_it' => new \Cybersalt\Plugin\System\Csmcpforjnofolder\Tools\FakeTool()];
	$entry   = static fn (array $target): array => AddonTargets::fromCatalog([['name' => 'Add-on', 'addon_extension' => ['element' => 'csmcpforjnofolder'], 'target_extension' => $target]]);
	$gap     = $entry(['type' => 'plugin', 'element' => 'someplugin']);
	$full    = $entry(['type' => 'plugin', 'folder' => 'system', 'element' => 'someplugin']);
	$on      = static fn (string $type, string $folder, string $element): array => [AddonTargets::key(['type' => $type, 'folder' => $folder, 'element' => $element]) => true];

	$check('no folder in the catalog, plugin installed: tools kept', AddonTargets::missing($plain, $gap, $on('plugin', 'system', 'someplugin')) === []);
	$check('no folder in the catalog, plugin in another folder: tools kept', AddonTargets::missing($plain, $gap, $on('plugin', 'content', 'someplugin')) === []);
	$check('no folder in the catalog, plugin not installed: left out', array_keys(AddonTargets::missing($plain, $gap, $on('plugin', 'system', 'someplugin2'))) === ['csmcpforjnofolder']);
	$check('no folder in the catalog, a component of that name: left out', array_keys(AddonTargets::missing($plain, $gap, $on('component', '', 'someplugin'))) === ['csmcpforjnofolder']);
	$check('folder in the catalog: only that folder counts', AddonTargets::missing($plain, $full, $on('plugin', 'system', 'someplugin')) === [] && array_keys(AddonTargets::missing($plain, $full, $on('plugin', 'content', 'someplugin'))) === ['csmcpforjnofolder']);

	// The bundled catalog itself.
	$noFolder = array_filter($catalog['addons'], static fn (array $a): bool => strtolower((string) ($a['target_extension']['type'] ?? '')) === 'plugin' && trim((string) ($a['target_extension']['folder'] ?? '')) === '');
	$check('bundled catalog: every plugin entry has a folder (missing: ' . implode(', ', array_column($noFolder, 'key')) . ')', $noFolder === []);

	echo "tool-list-mode-test: $pass passed, $fail failed\n";
	exit($fail === 0 ? 0 : 1);
}
