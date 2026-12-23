<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Tools\Languages;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Installer\InstallerHelper;
use Joomla\CMS\User\User;

/**
 * Installs an accredited language pack the way System → Install → Languages
 * does: the pack's details XML on Joomla's update site gives the download
 * URL; the package is downloaded, unpacked and installed with Joomla's
 * Installer. Only from that update site's list, and Super Users only, like
 * install_extension.
 */
final class InstallLanguagePackTool extends AbstractTool
{
	use LanguagePacksTrait;

	public function getName(): string { return 'install_language_pack'; }

	public function getDescription(): string
	{
		return 'Install (or update) an accredited Joomla language pack, e.g. "pkg_fr-FR" (list_language_packs), as System → '
			. 'Install → Languages does. Then save_content_language adds it as a content language for a multilingual site. '
			. 'Super Users only, and only while "Install extensions" is switched on under MCP for J → Options → Restricted tools.';
	}

	public function getInputSchema(): array
	{
		return ['type' => 'object', 'required' => ['element'], 'properties' => ['element' => ['type' => 'string']], 'additionalProperties' => false];
	}

	public function getRequiredPermission(): string { return 'write'; }

	// A language pack is an extension package with its own install script,
	// so it sits behind the "Install extensions" switch (security review).
	public function requiresPrivilege(): ?string { return 'install'; }

	protected function run(array $arguments, User $actor): ToolResult
	{
		$this->refuseUnknownArguments($arguments);

		if (!$actor->authorise('core.admin')) {
			return ToolResult::error('Nothing was installed. Installing language packs is for Super Users, as install_extension is.');
		}

		$element = (string) $arguments['element'];
		$pack    = $this->lpAvailable()[$element] ?? null;

		if ($pack === null) {
			return ToolResult::error('Nothing was installed. "' . $element . '" is not on Joomla\'s language list for this version (list_language_packs).');
		}

		$details = simplexml_load_string((string) HttpFactory::getHttp()->get($pack['detailsurl'], [], 20)->getBody(), \SimpleXMLElement::class, LIBXML_NONET);
		$url     = '';

		foreach ($details->update ?? [] as $update) {
			$url = trim((string) ($update->downloads->downloadurl ?? ''));

			if ($url !== '') {
				break;
			}
		}

		if ($url === '') {
			return ToolResult::error('Nothing was installed. The language pack\'s details give no download URL.');
		}

		$file = InstallerHelper::downloadPackage($url);

		if (!$file) {
			return ToolResult::error('Nothing was installed. The language pack could not be downloaded.');
		}

		$tmp     = Factory::getApplication()->get('tmp_path');
		$package = InstallerHelper::unpack($tmp . '/' . $file, true);

		if (!$package) {
			return ToolResult::error('Nothing was installed. The downloaded package could not be unpacked.');
		}

		$installer = Installer::getInstance();
		$ok        = $installer->install($package['dir']);

		InstallerHelper::cleanupInstall($tmp . '/' . $file, $package['extractdir']);

		return $ok
			? ToolResult::json(['ok' => true, 'element' => $element, 'version' => $pack['version']])
			: ToolResult::error('Joomla\'s installer refused the language pack.');
	}
}
