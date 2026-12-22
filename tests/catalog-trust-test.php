<?php

/**
 * Offline tests for the Catalog's trust rules (no Joomla needed):
 *
 *  1. CatalogHtml::advisory(): a remote advisory keeps simple formatting and
 *     https links, and every other piece of markup shows as text.
 *  2. ProActivationHelper::isCybersaltHttpsUrl(): one-click installs only
 *     download from https on cybersalt.com.
 *  3. The Catalog controller asks for a Super User and no longer adds the
 *     Download ID to the URL itself; the catalog fetch is https only.
 *
 * Run: php tests/catalog-trust-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$admin = dirname(__DIR__) . '/packages/com_csmcpforj/admin';

require $admin . '/src/Helper/CatalogHtml.php';
require $admin . '/src/Helper/ProActivationHelper.php';

use Cybersalt\Component\Csmcpforj\Administrator\Helper\CatalogHtml;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\ProActivationHelper;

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

$has = static fn (string $html, string $needle): bool => str_contains($html, $needle);

// --- CatalogHtml::advisory ------------------------------------------------------
$plain = 'Tested on 4SEF 4.0.0 with Joomla 6.2. Needs confirm: true.';
$check('plain text unchanged', CatalogHtml::advisory($plain) === $plain);
$check('existing entity not double encoded', CatalogHtml::advisory('ACL &amp; Options') === 'ACL &amp; Options');
$check('literal <name> shows as text', CatalogHtml::advisory('templates/<name>/images/') === 'templates/&lt;name&gt;/images/');

$out = CatalogHtml::advisory('<p>One <strong>two</strong> <em>three</em> <code>x</code></p><ul><li>a</li></ul><br/>');
$check('formatting kept', $out === '<p>One <strong>two</strong> <em>three</em> <code>x</code></p><ul><li>a</li></ul><br>');

$out = CatalogHtml::advisory('<script>alert(1)</script>');
$check('script escaped', !$has($out, '<script') && $has($out, '&lt;script&gt;'));

$out = CatalogHtml::advisory('<img src=x onerror=alert(1)>');
$check('img escaped', !$has($out, '<img'));

$out = CatalogHtml::advisory('<b onclick="alert(1)">x</b>');
$check('attribute on b refused', !$has($out, '<b') && !$has($out, 'onclick="'));

$out = CatalogHtml::advisory('<a href="https://github.com/x/y/issues?a=1&b=2">feedback</a>');
$check('https link kept', $out === '<a href="https://github.com/x/y/issues?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">feedback</a>');

$out = CatalogHtml::advisory('<a href="https://example.com" target="_blank" rel="noopener">x</a>');
$check('link with target/rel kept', $has($out, '<a href="https://example.com" target="_blank" rel="noopener noreferrer">x</a>'));

foreach ([
	'javascript' => '<a href="javascript:alert(1)">x</a>',
	'http'       => '<a href="http://example.com">x</a>',
	'data'       => '<a href="data:text/html,x">x</a>',
	'onclick'    => '<a href="https://example.com" onclick="alert(1)">x</a>',
	'quote'      => '<a href="https://example.com/"onmouseover="alert(1)">x</a>',
	'entity'     => '<a href="https://example.com/&#34;onmouseover=alert(1)">x</a>',
	'style'      => '<a style="x" href="https://example.com">x</a>',
] as $name => $html) {
	$out = CatalogHtml::advisory($html);
	$check("link refused: $name", !$has($out, '<a'));
}

$check('stray closer stays text', CatalogHtml::advisory('x</b>y') === 'x&lt;/b&gt;y');
$check('unclosed tags closed', CatalogHtml::advisory('<a href="https://e.com"><b>x') === '<a href="https://e.com" target="_blank" rel="noopener noreferrer"><b>x</b></a>');
$check('crossed tags balanced', CatalogHtml::advisory('<b><i>x</b>y</i>') === '<b><i>x</i></b>y&lt;/i&gt;');
$check('closing div refused', !$has(CatalogHtml::advisory('</div><div onclick=x>'), '</div>'));

// --- ProActivationHelper::isCybersaltHttpsUrl -------------------------------------
$base = 'index.php?option=com_csreleasemanager&task=api.download&format=raw&element=csmcpforj4seo';

foreach ([
	'www'        => 'https://www.cybersalt.com/' . $base,
	'bare'       => 'https://cybersalt.com/' . $base,
	'upper'      => 'HTTPS://WWW.CYBERSALT.COM/' . $base,
	'port 443'   => 'https://www.cybersalt.com:443/' . $base,
	'amp'        => 'https://www.cybersalt.com/index.php?option=com_csreleasemanager&amp;task=api.download',
] as $name => $url) {
	$check("download allowed: $name", ProActivationHelper::isCybersaltHttpsUrl($url));
}

foreach ([
	'http'        => 'http://www.cybersalt.com/' . $base,
	'other host'  => 'https://evil.example/' . $base,
	'suffix'      => 'https://www.cybersalt.com.evil.example/' . $base,
	'prefix'      => 'https://evilcybersalt.com/' . $base,
	'sub'         => 'https://downloads.cybersalt.com/' . $base,
	'userinfo'    => 'https://www.cybersalt.com@evil.example/' . $base,
	'userinfo2'   => 'https://user:pass@www.cybersalt.com/' . $base,
	'port'        => 'https://www.cybersalt.com:8443/' . $base,
	'backslash'   => 'https://evil.example\\@www.cybersalt.com/' . $base,
	'space'       => 'https://www.cybersalt.com /' . $base,
	'newline'     => "https://www.cybersalt.com/\n" . $base,
	'entity host' => 'https://www.cybersalt.com&sol;x@evil.example/',
	'ftp'         => 'ftp://www.cybersalt.com/x.zip',
	'empty'       => '',
	'relative'    => '//www.cybersalt.com/' . $base,
] as $name => $url) {
	$check("download refused: $name", !ProActivationHelper::isCybersaltHttpsUrl($url));
}

// Every add-on in the bundled catalog passes, so the rule breaks no install.
$fallback = json_decode((string) file_get_contents($admin . '/catalog.fallback.json'), true);

foreach ($fallback['addons'] ?? [] as $addon) {
	$url = (string) ($addon['download_url'] ?? '');

	if ($url !== '') {
		$check('bundled catalog URL allowed: ' . ($addon['key'] ?? '?'), ProActivationHelper::isCybersaltHttpsUrl($url));
	}

	$message = (string) ($addon['advisory']['message'] ?? '');

	if ($message !== '') {
		$check('bundled advisory has no live markup: ' . ($addon['key'] ?? '?'), !preg_match('/<(?!\/?(?:p|b|strong|i|em|ul|ol|li|code|br|a)\b)/i', CatalogHtml::advisory($message)));
	}
}

// --- Source checks ---------------------------------------------------------------
$controller = (string) file_get_contents($admin . '/src/Controller/CatalogController.php');

foreach (['toggleAddon', 'installAddon', 'uninstallAddon'] as $task) {
	$check("$task asks for a Super User", (bool) preg_match('/function ' . $task . '\(\): void\s*\{\s*\$this->checkToken\(\'get\'\);\s*\$this->requireSuperUser\(\);/', $controller));
}

$check('Super User check has no asset', str_contains($controller, "->authorise('core.admin'))"));
$check('controller no longer appends the dlid', !str_contains($controller, "'dlid='"));
$check('download host checked', str_contains($controller, 'ProActivationHelper::isCybersaltHttpsUrl($url)'));

$model = (string) file_get_contents($admin . '/src/Model/CatalogModel.php');
$check('catalog fetch is https only', str_contains($model, "if (\$scheme !== 'https') {"));

$tmpl = (string) file_get_contents($admin . '/tmpl/catalog/default.php');
$check('advisory filtered', str_contains($tmpl, "CatalogHtml::advisory((string) \$advisory['message'])"));
$check('advisory not echoed raw', !str_contains($tmpl, "echo (string) \$advisory['message']"));

// The plugin hook that stamps the dlid must still match the catalog's Pro URLs.
$plugin = (string) file_get_contents(dirname(__DIR__) . '/packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php');
$check('plugin still listens for package downloads', str_contains($plugin, "'onInstallerBeforePackageDownload' => 'onInstallerBeforePackageDownload'"));
$check('plugin stamps api.download URLs', str_contains($plugin, "&& (\$query['task'] ?? '') === 'api.download';"));

echo "catalog-trust-test: $pass passed, $fail failed\n";

exit($fail === 0 ? 0 : 1);
