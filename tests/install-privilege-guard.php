<?php

/**
 * Every built-in tool that downloads or installs a package (extensions,
 * discovered extensions, language packs, Joomla core updates) sits behind
 * the "Install extensions" restricted switch, and Joomla Update's source
 * cannot be pointed elsewhere over MCP. Offline: reads the source only.
 *
 *  1. Any tool that calls Joomla's installer, downloads a package or
 *     finishes a core upgrade declares requiresPrivilege() 'install' (or
 *     'uninstall' for the uninstall tool).
 *  2. set_component_params refuses com_joomlaupdate's updatesource and
 *     customurl, in any case, and nothing else of that component.
 *  3. apply_joomla_update refuses a custom update source, before it looks
 *     for an update to download.
 *
 * Run: php tests/install-privilege-guard.php
 */

declare(strict_types=1);

$root  = dirname(__DIR__);
$tools = $root . '/packages/plg_system_csmcpforj/src/Tools';
$pass  = 0;
$fail  = 0;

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

// 1. Installing tools are restricted.
$installing = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tools)) as $file) {
	if ($file->getExtension() !== 'php') {
		continue;
	}

	$src = (string) file_get_contents($file->getPathname());

	if (!preg_match('/downloadPackage\(|Installer::getInstance\(|->install\(|->uninstall\(|finaliseUpgrade\(|discover_install/', $src)) {
		continue;
	}

	$name = basename($file->getPathname());
	$installing[] = $name;

	$expected = str_starts_with($name, 'Uninstall') ? 'uninstall' : 'install';
	check(
		(bool) preg_match("/function requiresPrivilege\(\): \?string \{ return '" . $expected . "'; \}/", $src),
		$name . " declares requiresPrivilege() '" . $expected . "'"
	);
}

foreach (['ApplyJoomlaUpdateTool.php', 'InstallLanguagePackTool.php', 'InstallExtensionTool.php', 'InstallDiscoveredExtensionsTool.php'] as $must) {
	check(in_array($must, $installing, true), $must . ' is found by the installer scan');
}

// 2. set_component_params and Joomla Update's source.
$scp = (string) file_get_contents($tools . '/Extensions/SetComponentParamsTool.php');
check((bool) preg_match("/'com_joomlaupdate' => \['updatesource', 'customurl'\]/", $scp), 'REFUSED_OPTIONS lists updatesource and customurl');
check(str_contains($scp, 'strtolower(trim($key))'), 'refused option names are compared in any case');
check(
	strpos($scp, 'self::refusedOptions($component, $patch)') !== false
	&& strpos($scp, 'self::refusedOptions($component, $patch)') < strpos($scp, '$table->store()'),
	'refusal runs before the store'
);

// Run the pure helper on its own (the class body needs Joomla; this method does not).
if (preg_match('/public const REFUSED_OPTIONS = (\[.*?\]);/s', $scp, $c) && preg_match('/public static function refusedOptions\(.*?\n\t\}/s', $scp, $m)) {
	eval('final class RefusedOptionsProbe { public const REFUSED_OPTIONS = ' . $c[1] . '; ' . $m[0] . ' }');

	check(RefusedOptionsProbe::refusedOptions('com_joomlaupdate', ['updatesource' => 'custom']) === ['updatesource'], 'updatesource refused');
	check(RefusedOptionsProbe::refusedOptions('com_joomlaupdate', ['CustomURL' => 'https://x/list.xml', 'minimum_stability' => '4']) === ['CustomURL'], 'customurl refused in any case, other options kept');
	check(RefusedOptionsProbe::refusedOptions('com_joomlaupdate', ['minimum_stability' => '4']) === [], 'other Joomla Update options allowed');
	check(RefusedOptionsProbe::refusedOptions('com_content', ['updatesource' => 'x']) === [], 'same names on other components allowed');
} else {
	check(false, 'refusedOptions() and REFUSED_OPTIONS found in SetComponentParamsTool');
}

// 3. apply_joomla_update and a custom source.
$apply = (string) file_get_contents($tools . '/JoomlaUpdate/ApplyJoomlaUpdateTool.php');
$guard = strpos($apply, "self::usesCustomSource((string) ComponentHelper::getParams('com_joomlaupdate')->get('updatesource', 'default'))");
$fetch = strpos($apply, '$model->getUpdateInformation()');
check($guard !== false && $fetch !== false && $guard < $fetch, 'custom source refused before the update is looked up');
check(str_contains($apply, 'use Joomla\\CMS\\Component\\ComponentHelper;'), 'ComponentHelper imported');

if (preg_match('/public static function usesCustomSource\(.*?\n\t\}/s', $apply, $m)) {
	eval('final class CustomSourceProbe { ' . $m[0] . ' }');

	check(CustomSourceProbe::usesCustomSource('custom') && CustomSourceProbe::usesCustomSource(' Custom '), 'custom detected');

	foreach (['default', 'next', 'testing', 'lts', 'sts', 'nochange', ''] as $official) {
		check(!CustomSourceProbe::usesCustomSource($official), json_encode($official) . ' is the official source');
	}
} else {
	check(false, 'usesCustomSource() found in ApplyJoomlaUpdateTool');
}

// 4. An update that is half done may be finished after the switch went off, and
// only then: the marker is this tool's, recent, and names the version on disk.
if (preg_match('/private const FINISH_WITHIN = \d+;/', $apply, $m0) && preg_match('/public function finishesStartedWork\(\): bool\n\t\{.*?\n\t\}/s', str_replace("\r\n", "\n", $apply), $m)) {
	eval('final class FinishProbe { ' . $m0[0] . ' public array $marker = []; public ?string $disk = null; public ?string $dbv = null;'
		. ' private function readMarker(): array { return $this->marker; } private function versionOnDisk(): ?string { return $this->disk; } private function versionInDatabase(): ?string { return $this->dbv; } '
		. $m[0] . ' }');

	$may = static function (array $marker, ?string $disk, ?string $db): bool {
		$p         = new FinishProbe();
		$p->marker = $marker;
		$p->disk   = $disk;
		$p->dbv    = $db;

		return $p->finishesStartedWork();
	};
	$now = time();

	check($may(['to' => '6.2.2', 'started' => $now - 60], '6.2.2', '6.2.1'), 'half-done update: may be finished');
	check(!$may([], '6.2.2', '6.2.1'), 'no marker: the switch decides');
	check(!$may(['to' => '6.2.2'], '6.2.2', '6.2.1'), 'marker without a time (older version): the switch decides');
	check(!$may(['to' => '6.2.2', 'started' => $now - 3700], '6.2.2', '6.2.1'), 'started over an hour ago: the switch decides');
	check(!$may(['to' => '6.2.2', 'started' => $now + 500], '6.2.2', '6.2.1'), 'a time in the future: the switch decides');
	check(!$may(['to' => '6.2.2', 'started' => $now], '6.2.2', '6.2.2'), 'already finished: the switch decides');
	check(!$may(['to' => '6.2.2', 'started' => $now], '6.2.3', '6.2.1'), 'other files on disk than it copied: the switch decides');
	check(!$may(['to' => '6.2.2', 'started' => $now], null, '6.2.1'), 'version unreadable: the switch decides');
} else {
	check(false, 'finishesStartedWork() found in ApplyJoomlaUpdateTool');
}

$finish = strpos($apply, 'return $this->finish($onDisk, $inDb, $targetVersion);');
$switch = strpos($apply, "if (!RestrictedTools::switchedOn('install')) {");
check($finish !== false && $switch !== false && $finish < $switch && $switch < $fetch, 'starting an update asks for the switch again, after the finish branch');

$rt = (string) file_get_contents(dirname($tools, 2) . '/../com_csmcpforj/admin/src/MCP/RestrictedTools.php');
check(str_contains($rt, "(self::switchedOn(\$privilege) || self::finishesStartedWork(\$tool)) && \$actor->authorise(self::ACTION, 'com_csmcpforj')"), 'finishing still needs the restricted-tools permission');

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tools)) as $file) {
	if ($file->getExtension() === 'php' && $file->getBasename() !== 'ApplyJoomlaUpdateTool.php' && str_contains((string) file_get_contents($file->getPathname()), 'finishesStartedWork')) {
		check(false, $file->getBasename() . ' must not skip its switch');
	}
}

echo "install-privilege-guard: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
