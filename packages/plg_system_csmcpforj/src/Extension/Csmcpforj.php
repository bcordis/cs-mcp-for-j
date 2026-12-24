<?php
/**
 * @package     Cybersalt MCP for Joomla
 * @copyright   Copyright (C) 2026 Cybersalt Consulting Ltd.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Cybersalt\Plugin\System\Csmcpforj\Extension;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\Helper\PermissionHelper;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\ProActivationHelper;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\ProParamsGuard;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\ProtectedOptionsGuard;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\AuthHeaderCheck;
use Cybersalt\Component\Csmcpforj\Administrator\OAuth\PasswordChange;
use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ApiSaveGuard;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\Event\RegisterToolsEvent;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\RestrictedTimer;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\MediaUploadLink;
use Cybersalt\Component\Csmcpforj\Administrator\Helper\McpEndpointPath;
use Cybersalt\Component\Csmcpforj\Administrator\OAuth\OAuthServer;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolRegistry;
use Cybersalt\Plugin\System\Csmcpforj\Helper\FetchProof;
use Cybersalt\Plugin\System\Csmcpforj\Helper\RestrictedSwitchWatch;
use Cybersalt\Plugin\System\Csmcpforj\Helper\TokenOnPasswordChange;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;

/**
 * System plugin for cs-mcp-for-j.
 *
 * Two responsibilities:
 *  1. onAfterInitialise — translate Authorization: Bearer <token> into
 *     X-Joomla-Token for our route only, so MCP clients that only support
 *     Bearer auth can still authenticate against Joomla's API token plugin.
 *  2. onCsMcpRegisterTools — register the v1 built-in tool set.
 */
final class Csmcpforj extends CMSPlugin implements SubscriberInterface
{
	use DatabaseAwareTrait;

	protected $autoloadLanguage = true;

	/**
	 * Built-in tool classes, organised by domain. Each entry is the class name
	 * of an AbstractTool subclass. Tools are constructed with the database
	 * dependency only.
	 */
	private const BUILTIN_TOOLS = [
		'Articles' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\ListCategoriesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\ListArticlesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\GetArticleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\CreateArticleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\UpdateArticleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\DeleteArticleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\PublishArticleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\UnpublishArticleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\ListArticleVersionsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\GetArticleVersionTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Articles\RestoreArticleVersionTool::class,
		],
		'Media' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Media\ListMediaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Media\UploadMediaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Media\CreateMediaUploadLinkTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Media\CreateMediaFolderTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Media\DeleteMediaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Media\MoveMediaTool::class,
		],
		'Categories' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Categories\ListCategoriesInTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Categories\GetCategoryTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Categories\CreateCategoryTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Categories\UpdateCategoryTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Categories\DeleteCategoryTool::class,
		],
		'Tags' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Tags\ListTagsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Tags\GetTagTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Tags\CreateTagTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Tags\UpdateTagTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Tags\DeleteTagTool::class,
		],
		'Redirects' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Redirects\ListRedirectsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Redirects\GetRedirectTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Redirects\CreateRedirectTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Redirects\UpdateRedirectTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Redirects\DeleteRedirectTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Redirects\PurgeUnpublishedRedirectsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Redirects\GetRedirectStatusTool::class,
		],
		'Contacts' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Contacts\ListContactsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Contacts\GetContactTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Contacts\CreateContactTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Contacts\UpdateContactTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Contacts\DeleteContactTool::class,
		],
		'News Feeds' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\NewsFeeds\ListNewsfeedsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\NewsFeeds\GetNewsfeedTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\NewsFeeds\CreateNewsfeedTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\NewsFeeds\UpdateNewsfeedTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\NewsFeeds\DeleteNewsfeedTool::class,
		],
		'Banners' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\ListBannersTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\GetBannerTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\CreateBannerTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\UpdateBannerTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\DeleteBannerTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\ListBannerClientsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\GetBannerClientTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\CreateBannerClientTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\UpdateBannerClientTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\DeleteBannerClientTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\ListBannerTracksTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Banners\DeleteBannerTracksTool::class,
		],
		'Global Check-in' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\GlobalCheckin\ListCheckedOutItemsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\GlobalCheckin\CheckinItemsTool::class,
		],
		'Post-installation Messages' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PostInstall\ListPostinstallMessagesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PostInstall\SetPostinstallMessageStateTool::class,
		],
		'User Actions Log' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ActionLogs\ListActionLogsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ActionLogs\DeleteActionLogsTool::class,
		],
		'Workflows' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Workflows\ListWorkflowsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Workflows\GetWorkflowTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Workflows\SaveWorkflowTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Workflows\DeleteWorkflowTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Workflows\GetItemWorkflowTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Workflows\RunWorkflowTransitionTool::class,
		],
		'Guided Tours' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\GuidedTours\ListGuidedToursTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\GuidedTours\SaveGuidedTourTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\GuidedTours\DeleteGuidedTourTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\GuidedTours\DuplicateGuidedTourTool::class,
		],
		'Privacy' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Privacy\GetPrivacyStatusTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Privacy\ListPrivacyRequestsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Privacy\CreatePrivacyRequestTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Privacy\ProcessPrivacyRequestTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Privacy\ListPrivacyConsentsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Privacy\InvalidatePrivacyConsentsTool::class,
		],
		'Smart Search' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\GetSmartSearchStatusTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\IndexSmartSearchTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\ListSmartSearchIndexTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\SetSmartSearchIndexItemsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\ListSmartSearchMapsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\SetSmartSearchMapsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\ListSmartSearchFiltersTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\SaveSmartSearchFilterTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\DeleteSmartSearchFilterTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\ListSmartSearchSearchesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SmartSearch\ResetSmartSearchSearchesTool::class,
		],
		'Scheduled Tasks' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks\ListScheduledTaskTypesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks\GetScheduledTaskTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks\CreateScheduledTaskTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks\UpdateScheduledTaskTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks\DeleteScheduledTaskTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks\RunScheduledTaskTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks\UnlockScheduledTasksTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\ScheduledTasks\ListScheduledTaskLogsTool::class,
		],
		'Mail Templates' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\MailTemplates\ListMailTemplatesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\MailTemplates\GetMailTemplateTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\MailTemplates\SetMailTemplateTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\MailTemplates\ResetMailTemplateTool::class,
		],
		'Private Messages' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PrivateMessages\ListPrivateMessagesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PrivateMessages\GetPrivateMessageTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PrivateMessages\SendPrivateMessageTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PrivateMessages\SetPrivateMessageStateTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PrivateMessages\DeletePrivateMessagesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PrivateMessages\GetPrivateMessageSettingsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\PrivateMessages\SetPrivateMessageSettingsTool::class,
		],
		'Menus' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Menus\ListMenusTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Menus\ListMenuItemsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Menus\ListMenuItemTypesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Menus\GetMenuItemTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Menus\CreateMenuItemTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Menus\UpdateMenuItemTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Menus\DeleteMenuItemTool::class,
		],
		'Admin Menu Presets' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\AdminMenu\ListAdminMenuPresetsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\AdminMenu\GetAdminMenuPresetTool::class,
		],
		'Users' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\ListUsersTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\GetUserTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\CreateUserTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\UpdateUserTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\DeleteUserTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\ListUserGroupsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\ListAccessLevelsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\GetUserApiTokenStatusTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\EnableUserApiTokenTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\ResetUserApiTokenTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\RevokeUserApiTokenTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\ListUserNotesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\GetUserNoteTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\CreateUserNoteTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\UpdateUserNoteTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\DeleteUserNoteTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\ListUserMfaMethodsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\ResetUserMfaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\SendMassMailTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\SaveAccessLevelTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\DeleteAccessLevelTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\CreateUserGroupTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\UpdateUserGroupTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Users\DeleteUserGroupTool::class,
		],
		'Permissions' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Permissions\ListComponentPermissionsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Permissions\SetComponentPermissionTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Permissions\SetItemPermissionTool::class,
		],
		'Modules' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Modules\ListModulesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Modules\ListModulePositionsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Modules\ListModuleTypesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Modules\GetModuleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Modules\CreateModuleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Modules\UpdateModuleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Modules\DeleteModuleTool::class,
		],
		'Extensions' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\ListExtensionsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\ListPluginsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\SetExtensionEnabledTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\GetPluginParamsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\SetPluginParamsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\GetComponentParamsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\SetComponentParamsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\InstallExtensionTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\CheckExtensionUninstallTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\UninstallExtensionTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\DiscoverExtensionsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\InstallDiscoveredExtensionsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Extensions\ListInstallerWarningsTool::class,
		],
		'McpOptions' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\McpOptions\GetMcpForJOptionsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\McpOptions\SetMcpForJOptionsTool::class,
		],
		'UpdateSites' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\UpdateSites\ListUpdateSitesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\UpdateSites\CheckUpdateSiteHealthTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\UpdateSites\FindExtensionUpdatesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\UpdateSites\SetUpdateSiteEnabledTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\UpdateSites\SetUpdateSiteDownloadKeyTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\UpdateSites\DeleteUpdateSitesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\UpdateSites\RebuildUpdateSitesTool::class,
		],
		'Associations' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Associations\ListAssociationsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Associations\SetAssociationsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Associations\DeleteAssociationsTool::class,
		],
		'GlobalConfiguration' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\GlobalConfiguration\GetGlobalConfigurationTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\GlobalConfiguration\SetGlobalConfigurationTool::class,
		],
		'Templates' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\ListTemplateStylesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\GetTemplateStyleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\UpdateTemplateStyleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\SetDefaultTemplateStyleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\ListTemplateFilesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\ReadTemplateFileTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\WriteTemplateFileTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\CreateTemplateOverrideTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\CopyTemplateStyleTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Templates\DeleteTemplateStyleTool::class,
		],
		'Languages' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\ListLanguagesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\ListContentLanguagesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\SaveContentLanguageTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\DeleteContentLanguageTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\SetDefaultLanguageTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\ListLanguagePacksTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\InstallLanguagePackTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\ListLanguageOverridesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\SetLanguageOverrideTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\DeleteLanguageOverridesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Languages\SearchLanguageStringsTool::class,
		],
		'Custom Fields' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\ListCustomFieldsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\GetCustomFieldTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\CreateCustomFieldTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\UpdateCustomFieldTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\DeleteCustomFieldTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\GetFieldValuesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\SetFieldValueTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\ListFieldGroupsTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\GetFieldGroupTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\CreateFieldGroupTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\UpdateFieldGroupTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\Fields\DeleteFieldGroupTool::class,
		],
		'System' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\System\GetJoomlaVersionTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\System\GetSiteInfoTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\System\GetSystemInformationTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\System\ClearCacheTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\System\CheckForUpdatesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\System\ListScheduledTasksTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\System\FetchRenderedUrlTool::class,
		],
		'Joomla Update' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\JoomlaUpdate\CheckJoomlaUpdateTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\JoomlaUpdate\JoomlaUpdateHealthcheckTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\JoomlaUpdate\ApplyJoomlaUpdateTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\JoomlaUpdate\CheckDatabaseSchemaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\JoomlaUpdate\FixDatabaseSchemaTool::class,
		],
		'Schema.org (SEO)' => [
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\ListSchemaTypesTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\ListArticlesWithSchemaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\GetArticleSchemaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\SetArticleSchemaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\SetArticleCustomJsonldTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\SetArticleCustomJsonldBulkTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\ClearArticleSchemaTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\ValidateJsonldTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\GetSchemaorgSiteProfileTool::class,
			\Cybersalt\Plugin\System\Csmcpforj\Tools\SchemaOrg\SetSchemaorgSiteProfileTool::class,
		],
	];

	public static function getSubscribedEvents(): array
	{
		return [
			'onAfterInitialise'                => 'onAfterInitialise',
			'onAfterInitialiseDocument'        => 'onAfterInitialiseDocument',
			'onAfterRoute'                     => 'onAfterRoute',
			'onAfterApiRoute'                  => 'onAfterApiRoute',
			'onPageCacheIsExcluded'            => 'onPageCacheIsExcluded',
			'onContentBeforeValidateData'      => 'onContentBeforeValidateData',
			'onUserBeforeSave'                 => 'onUserBeforeSave',
			'onUserAfterSave'                  => 'onUserAfterSave',
			'onUserAfterDelete'                => 'onUserAfterDelete',
			'onExtensionBeforeSave'            => 'onExtensionBeforeSave',
			'onExtensionAfterSave'             => 'onExtensionAfterSave',
			RegisterToolsEvent::EVENT_NAME     => 'onRegisterTools',
			'onInstallerBeforePackageDownload' => 'onInstallerBeforePackageDownload',
			// Lowest priority: Joomla's own "Extension - Joomla" plugin creates an
			// extension's update site in this same event. System plugins are
			// registered first, so at default priority this ran BEFORE the row
			// existed and a freshly installed add-on stayed unstamped (seen on
			// mcpfree while testing 2.8.3).
			'onExtensionAfterInstall'          => ['onExtensionAfterInstallOrUpdate', Priority::MIN],
			'onExtensionAfterUpdate'           => ['onExtensionAfterInstallOrUpdate', Priority::MIN],
		];
	}

	/** Keep the login page without its template (#81) out of Joomla's page cache. */
	public function onPageCacheIsExcluded(\Joomla\Event\Event $event): void
	{
		if (!method_exists(OAuthServer::class, 'isPlainSignInPage') || !OAuthServer::isPlainSignInPage()) {
			return;
		}

		if (method_exists($event, 'addResult')) {
			$event->addResult(true);

			return;
		}

		$result   = (array) $event->getArgument('result', []);
		$result[] = true;
		$event->setArgument('result', $result);
	}

	/**
	 * Put this site's download ID on any Cybersalt members download that is
	 * about to go out without one.
	 *
	 * Joomla's own Extensions > Update appends the update site's extra_query
	 * itself, but remote managers do not use that code. mySites.guru's
	 * connector (bfnetwork, installExtensionFromUrl) downloads exactly the URL
	 * its server read from our feed, and every paid add-on failed "Missing
	 * parameters" on every site whose update sites had never been stamped —
	 * which was most of them, because stamping only happened on a dashboard
	 * visit. Found 2026-10-09 on a mass update that failed across ten sites.
	 *
	 * Every route into the installer funnels through
	 * InstallerHelper::downloadPackage(), which fires this event, so fixing it
	 * here covers mySites.guru, Watchful, Install from URL and the core
	 * updater alike, stamped or not. A URL that already carries a dlid is left
	 * alone, and nothing is added for any other host or route.
	 *
	 * MCP for J's dlid goes only on MCP for J's own downloads (#49). Another
	 * Cybersalt product's download gets the dlid that product linked onto its
	 * own update site, or nothing.
	 */
	public function onInstallerBeforePackageDownload($event): void
	{
		try {
			if (!method_exists($event, 'updateUrl')) {
				return;
			}

			$url = (string) $event->getUrl();

			// Check the URL BEFORE touching the helper. class_exists() autoloads,
			// and loading ProActivationHelper during MCP for Joomla's own update
			// pins the OLD class in memory, so the new package's postflight would
			// run old code (2.8.3).
			if (!self::isCybersaltMembersDownload($url) || preg_match('/(?:[?&]|&amp;)dlid=/', $url)) {
				return;
			}

			$element = self::urlElement($url);

			if (!self::isOwnElement($element)) {
				// Another Cybersalt product (#49): send the dlid it linked onto
				// its own update site, never MCP for J's, which may belong to a
				// different cybersalt.com account.
				$dlid = $element === '' ? '' : $this->productOwnDlid($element);
			} elseif (!class_exists(ProActivationHelper::class)) {
				return;
			} else {
				$dlid = ProActivationHelper::getDlid();
			}

			if ($dlid === '') {
				return;
			}

			$event->updateUrl($url . (str_contains($url, '?') ? '&' : '?') . 'dlid=' . rawurlencode($dlid));
		} catch (\Throwable $e) {
			// Never break a download over this. The worst case is the
			// pre-2.8.2 behaviour: the store refuses it and says why.
		}
	}

	/**
	 * Re-stamp the dlid onto Cybersalt update sites whenever any extension is
	 * installed or updated. An add-on installed after the site was linked
	 * creates a fresh, unstamped update site; before this it stayed unstamped
	 * until someone happened to open the MCP for Joomla dashboard. The write
	 * is a no-op when every row already matches.
	 */
	public function onExtensionAfterInstallOrUpdate($event): void
	{
		try {
			if (class_exists(ProActivationHelper::class)) {
				ProActivationHelper::syncUpdateSiteDlid();
			}
		} catch (\Throwable $e) {
			// Bookkeeping only; never fail someone else's install over it.
		}
	}

	/**
	 * parse_url() of a URL as it will really be requested. Only `&amp;` is
	 * turned back into `&` (update XML often stores it that way): decoding
	 * every entity let a URL like `https://cybersalt.com&sol;x@evil.example/`
	 * pass the host check while the download went to evil.example. A URL
	 * with user info, or whose host differs between the two readings, gives [].
	 */
	private static function urlParts(string $url): array
	{
		$parts = parse_url(str_replace('&amp;', '&', $url));
		$raw   = parse_url($url);

		if (!is_array($parts) || !is_array($raw)
			|| isset($parts['user']) || isset($parts['pass']) || isset($raw['user']) || isset($raw['pass'])
			|| strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($raw['host'] ?? ''))) {
			return [];
		}

		return $parts;
	}

	private static function isCybersaltMembersDownload(string $url): bool
	{
		$parts = self::urlParts($url);
		$host  = strtolower((string) ($parts['host'] ?? ''));

		// The dlid is a credential: never send it over plain http, even to our
		// own host. (Security review 2026-10-10, LOW.)
		if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
			return false;
		}

		if ($host !== 'cybersalt.com' && $host !== 'www.cybersalt.com') {
			return false;
		}

		parse_str((string) ($parts['query'] ?? ''), $query);

		return ($query['option'] ?? '') === 'com_csreleasemanager'
			&& ($query['task'] ?? '') === 'api.download';
	}

	/**
	 * The `element=` a Cybersalt URL asks for ('' when none).
	 */
	private static function urlElement(string $url): string
	{
		parse_str((string) (self::urlParts($url)['query'] ?? ''), $query);

		return strtolower(trim((string) ($query['element'] ?? '')));
	}

	/**
	 * MCP for J itself and its add-ons. Same rule as
	 * ProActivationHelper::isOwnElement(), kept here so the helper isn't
	 * autoloaded before we know the download is ours (see above).
	 */
	private static function isOwnElement(string $element): bool
	{
		return preg_match('/^(pkg_)?csmcpforj[a-z0-9_]*$/', $element) === 1;
	}

	/**
	 * The dlid another Cybersalt product linked onto its OWN update site
	 * (`extra_query`, else the `location`), or '' when it has none.
	 */
	private function productOwnDlid(string $element): string
	{
		$db   = $this->getDatabase();
		$rows = $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName(['location', 'extra_query']))
				->from($db->quoteName('#__update_sites'))
				->where($db->quoteName('location') . ' LIKE ' . $db->quote('%cybersalt.com%task=api.updatexml%'))
		)->loadAssocList() ?: [];

		foreach ($rows as $row) {
			$parts = self::urlParts((string) $row['location']);
			parse_str((string) ($parts['query'] ?? ''), $query);

			if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
				|| !in_array(strtolower((string) ($parts['host'] ?? '')), ['cybersalt.com', 'www.cybersalt.com'], true)
				|| strtolower(trim((string) ($query['element'] ?? ''))) !== $element) {
				continue;
			}

			$extra = (string) $row['extra_query'];

			if (str_starts_with($extra, 'dlid=') && strlen($extra) > 5) {
				return substr($extra, 5);
			}

			if (!empty($query['dlid'])) {
				return (string) $query['dlid'];
			}
		}

		return '';
	}

	/**
	 * Translate Authorization: Bearer to X-Joomla-Token for the MCP route,
	 * normalise the Accept header so spec-compliant MCP clients survive
	 * Joomla's API content negotiation, AND intercept unauthenticated GETs
	 * to emit the discovery JSON before Joomla's API auth middleware can
	 * 401 them.
	 *
	 * Runs early so Joomla's plg_api-authentication_token sees the header.
	 */
	public function onAfterInitialise(): void
	{
		$app = $this->getApplication();
		if ($app === null) {
			return;
		}

		$this->answerFetchChallenge($app);

		// #79: restricted-tools switches whose time is up are saved as off.
		// Only the cached params are read unless something is due.
		RestrictedSwitchWatch::onRequest();

		$uri = (string) $app->input->server->get('REQUEST_URI', '', 'string');

		// OAuth (#36): the authorization-server endpoints and the well-known
		// metadata documents are answered here, before Joomla routes, because
		// /.well-known/ sits at the site root where no component owns it. The
		// match is a cheap string test so ordinary page loads pay nothing.
		if ($app->isClient('site')) {
			// Upload link page (2.14.0, create_media_upload_link). Its own query
			// key, answered before routing like the OAuth pages.
			if (isset($_GET[MediaUploadLink::QUERY_KEY])) {
				MediaUploadLink::handle($app);

				return;
			}

			$oauthRoute = OAuthServer::matchRequest(
				(string) parse_url($uri, PHP_URL_PATH),
				isset($_GET[OAuthServer::QUERY_KEY]) ? (string) $_GET[OAuthServer::QUERY_KEY] : null
			);

			if ($oauthRoute !== null) {
				// Switched off: a JSON error naming the cause, not the site's
				// HTML 404 page (#52). The generic /.well-known/ authorization-
				// server and openid-configuration documents are left to Joomla,
				// in case another extension on the site answers them; the
				// ?csmcpforj_oauth= form is always ours.
				if (OAuthServer::isEnabled()) {
					OAuthServer::handle($oauthRoute, $app);
				} elseif ($oauthRoute !== 'metadata' || isset($_GET[OAuthServer::QUERY_KEY])) {
					OAuthServer::handleDisabled($oauthRoute, $app);
				}
			}

			return;
		}

		// MCP for J's endpoint only: API application, and the request path is
		// exactly the endpoint path. The query string never counts.
		if (!$app->isClient('api') || !self::isMcpEndpoint((string) $app->input->server->get('REQUEST_URI', '', 'raw'), \Joomla\CMS\Uri\Uri::base(true))) {
			return;
		}

		// ACCEPT NORMALIZATION — the MCP Streamable HTTP spec requires
		// clients to send "Accept: application/json, text/event-stream" on
		// every POST, but Joomla's ApiApplication negotiates the Accept
		// header against the formats registered on the route (only
		// application/vnd.api+json) and throws 406 "Could not match accept
		// header" before McpController ever runs. Claude Code's transport
		// sets the spec header itself and overrides any custom Accept the
		// user configures, so the fix has to live server-side. This endpoint
		// only ever emits JSON, so coercing the header for our route is
		// lossless.
		$accept         = (string) $app->input->server->get('HTTP_ACCEPT', '', 'string');
		$originalAccept = $accept;
		if (stripos($accept, 'application/vnd.api+json') === false) {
			$app->input->server->set('HTTP_ACCEPT', 'application/vnd.api+json');
			$_SERVER['HTTP_ACCEPT'] = 'application/vnd.api+json';
		}

		// Collect the inbound Bearer token (if any) so both branches below can
		// inspect it. Empty string means "no token" — which is the case for
		// browsers landing on the URL via the dashboard.
		$auth = (string) $app->input->server->get('HTTP_AUTHORIZATION', '', 'string');
		if ($auth === '') {
			$auth = (string) $app->input->server->get('REDIRECT_HTTP_AUTHORIZATION', '', 'string');
		}
		$hasBearer = $auth !== '' && stripos($auth, 'Bearer ') === 0
			&& trim(substr($auth, 7)) !== '';

		$method = strtoupper((string) $app->input->server->get('REQUEST_METHOD', 'GET', 'string'));

		// HEADER CHECK (2.19.0): the connection check and the Diagnostics page
		// ask whether the host passes the Authorization header on to PHP. The
		// answer holds only yes/no facts about this request's own headers.
		if (class_exists(AuthHeaderCheck::class) && AuthHeaderCheck::isRequest($_GET, $method)) {
			http_response_code(200);
			header('Content-Type: application/json; charset=utf-8');
			header('Cache-Control: no-store');
			echo json_encode(AuthHeaderCheck::answer($_SERVER, $_GET), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
			$app->close();

			return;
		}

		// OAUTH (#36). Only when the site has switched OAuth on; with it off
		// this block does nothing and API tokens behave exactly as before.
		if (OAuthServer::isEnabled()) {
			$bearer = $hasBearer ? trim(substr($auth, 7)) : '';

			if (str_starts_with($bearer, OAuthServer::ACCESS_PREFIX)) {
				$grant = OAuthServer::validateAccessToken($bearer);

				if ($grant === null) {
					// Expired, revoked or unknown: say so in the challenge so
					// the client refreshes or sends the user to sign in again.
					ActivityLog::warning('auth', 'auth.token', 'OAuth access token refused at the MCP endpoint: ' . OAuthServer::rejectionReason($bearer), [
						// Not in an older component (this plugin updated on its own).
						'user_id' => method_exists(OAuthServer::class, 'rejectionUserId') ? OAuthServer::rejectionUserId($bearer) : 0,
						'details' => ['http_method' => $method, 'answer' => '401 invalid_token'],
					]);
					$this->sendOAuthChallenge($app, 'invalid_token', 'The access token is invalid or has expired.');

					return;
				}

				// Every later log entry in this request names the OAuth app.
				ActivityLog::setRequestContext(['client_id' => $grant['client_id'], 'user_id' => $grant['user_id']]);

				// Valid. A GET is the client trying to open a server stream,
				// which this server does not offer: 405 so it stops asking
				// (see the GET-loop note below).
				if ($method === 'GET') {
					$this->sendMethodNotAllowed($app);

					return;
				}

				// Valid POST. Do NOT translate it into X-Joomla-Token: the
				// MCP for Joomla api-authentication plugin authenticates it.
				return;
			}

			// No credentials at all from an MCP client: answer with the 401
			// challenge the MCP authorization spec requires, naming where the
			// resource metadata lives. A plain browser GET still gets the
			// friendly discovery JSON below.
			$wantsStream = stripos($originalAccept, 'text/event-stream') !== false;

			if (!$hasBearer && $app->input->server->get('HTTP_X_JOOMLA_TOKEN', '', 'string') === ''
				&& ($method === 'POST' || ($method === 'GET' && $wantsStream))) {
				ActivityLog::info('auth', 'auth.challenge', 'An MCP client called without credentials; answered 401 pointing it at OAuth sign-in (normal first step of connecting).', [
					'details' => ['http_method' => $method],
				]);
				$this->sendOAuthChallenge($app);

				return;
			}
		}

		// EARLY GET DISCOVERY — if someone hits the MCP URL with GET and no
		// Bearer token (e.g. a browser opened from the dashboard's "MCP
		// endpoint" link), emit the same discovery JSON our McpController::info()
		// would emit. We have to do it here because Joomla's API auth middleware
		// runs BEFORE the API controller dispatches, and it rejects token-less
		// requests with a bare 401 Forbidden — which makes the dashboard's
		// "public for discovery" hint look like a lie.
		//
		// The actual MCP protocol surface (POST + Bearer token) is untouched —
		// this only fires for GET-without-token. Anyone with a token still
		// goes through normal API dispatch and reaches McpController::info()
		// or ::handle() as before.
		// GET-LOOP FIX (2.9.0). After `initialize`, Streamable-HTTP clients
		// (Claude Code and anything on the MCP SDKs) open a GET on the
		// endpoint, with their credentials, to get a server->client event
		// stream. The spec allows exactly two answers: an event stream, or
		// 405 Method Not Allowed. We used to answer 200 with the discovery
		// JSON, which the client read as "stream opened, then closed" and
		// reconnected at once, forever: 286,000 GETs in 10.5 h from one
		// session, and on 2026-09-12 enough load to take cybersalt.org and
		// cybersalt.com down for ten minutes. 405 makes it stop.
		//
		// A GET carrying a token or asking for a stream is an MCP client; a
		// plain browser GET (no token, no event-stream Accept) still gets the
		// friendly discovery JSON below.
		$hasJoomlaToken = $app->input->server->get('HTTP_X_JOOMLA_TOKEN', '', 'string') !== '';

		if ($method === 'GET' && ($hasBearer || $hasJoomlaToken || stripos($originalAccept, 'text/event-stream') !== false)) {
			$this->sendMethodNotAllowed($app);

			return;
		}

		if ($method === 'GET' && !$hasBearer) {
			$root    = rtrim(\Joomla\CMS\Uri\Uri::root(), '/');
			$payload = [
				'service'         => 'cs-mcp-for-j',
				'description'     => 'Model Context Protocol (MCP) endpoint for this Joomla site. Lets Codex and other conformant MCP clients (Claude, Grok Build, Cline, Continue, ChatGPT custom connectors, GitHub Copilot, Gemini CLI, mcp-cli, etc.) call the site\'s registered tools over JSON-RPC 2.0.',
				'endpoint'        => $root . '/api/index.php/v1/mcp',
				'protocol'        => 'JSON-RPC 2.0 over HTTP',
				'method'          => 'POST (only — GET returns this info response)',
				'content_type'    => 'application/json',
				'authentication'  => 'Bearer <joomla-api-token> in the Authorization header (Joomla API tokens are created at User Profile → Joomla API Token), or OAuth 2.1 sign-in when the site has it switched on (discovery: /.well-known/oauth-protected-resource)',
				'example_request' => [
					'method'  => 'POST',
					'headers' => [
						'Authorization' => 'Bearer YOUR_JOOMLA_API_TOKEN_HERE',
						'Content-Type'  => 'application/json',
					],
					'body' => [
						'jsonrpc' => '2.0',
						'id'      => 1,
						'method'  => 'tools/list',
					],
				],
				'note' => 'You are seeing this because you opened the endpoint in a browser. MCP clients talk to it with POST; a GET from an MCP client (with a token, or asking for an event stream) gets 405 Method Not Allowed, because this server does not offer a server-to-client stream.',
			];

			http_response_code(200);
			header('Content-Type: application/json; charset=utf-8');
			header('Cache-Control: no-store');
			echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
			$app->close();
			return;
		}

		// POST with a Bearer token — fall through into the existing
		// Authorization → X-Joomla-Token translation so the standard
		// plg_api-authentication_token plugin picks it up.
		if ($app->input->server->get('HTTP_X_JOOMLA_TOKEN', '', 'string') !== '') {
			return;
		}

		if (!$hasBearer) {
			return;
		}

		$token = trim(substr($auth, 7));
		$app->input->server->set('HTTP_X_JOOMLA_TOKEN', $token);
		$_SERVER['HTTP_X_JOOMLA_TOKEN'] = $token;
	}

	/**
	 * Password hashes of the accounts being saved in this request, from
	 * onUserBeforeSave, keyed by user id (#71).
	 *
	 * @var array<int,string>
	 */
	private array $passwordsBeforeSave = [];

	/** Remember the stored password hash, to tell in onUserAfterSave whether it changed (#71). */
	public function onUserBeforeSave($event): void
	{
		$old   = method_exists($event, 'getUser') ? (array) $event->getUser() : (array) $event->getArgument('0', []);
		$isNew = method_exists($event, 'getIsNew') ? (bool) $event->getIsNew() : (bool) $event->getArgument('1', false);
		$id    = (int) ($old['id'] ?? 0);

		if (!$isNew && $id > 0) {
			$this->passwordsBeforeSave[$id] = (string) ($old['password'] ?? '');
		}
	}

	/**
	 * A blocked account's AI apps lose their access for good (#62). A blocked
	 * user's tokens were already refused, but they worked again if the account
	 * was unblocked later, for whatever reason. Deleted accounts: the rows are
	 * revoked too, so the Dashboard's Connected apps list doesn't show them.
	 *
	 * A changed password revokes them too (#71): after an account is taken
	 * over, changing the password is the usual fix, and the apps connected
	 * before it must not keep working. Their access tokens were already
	 * refused (password fingerprint), but the apps stayed listed as connected
	 * and an unused sign-in code could still be exchanged.
	 */
	public function onUserAfterSave($event): void
	{
		$user  = method_exists($event, 'getUser') ? (array) $event->getUser() : (array) $event->getArgument('0', []);
		$saved = method_exists($event, 'getSavingResult') ? (bool) $event->getSavingResult() : true;
		$id    = (int) ($user['id'] ?? 0);
		$old   = $this->passwordsBeforeSave[$id] ?? null;

		unset($this->passwordsBeforeSave[$id]);

		if (!$saved) {
			return;
		}

		if ((int) ($user['block'] ?? 0) === 1) {
			$this->revokeUserApps($id, 'the account was blocked');

			return;
		}

		if (!class_exists(PasswordChange::class)) {
			return;
		}

		$why = PasswordChange::reason($old, $user);

		if ($why !== null) {
			$this->revokeUserApps($id, $why);
		}

		// A password typed into a form: ask about (or reset) the Joomla API token.
		if ($why === PasswordChange::REASON_CHANGED) {
			try {
				TokenOnPasswordChange::afterPasswordChange($this->getApplication(), $this->getDatabase(), $user);
			} catch (\Throwable $e) {
				// Never let this stop a user save.
			}
		}
	}

	/** The token notice's buttons (TokenOnPasswordChange), on the site or in the admin, after routing so the user is known. */
	/**
	 * Joomla's com_config API stores posted "rules" (permissions) in
	 * #__assets before any save event runs, so onExtensionBeforeSave can't
	 * keep MCP for J's permissions as they are. Refuse that request here, in
	 * the API application only. See ApiSaveGuard.
	 */
	public function onAfterApiRoute($event = null): void
	{
		$app = $this->getApplication();

		if ($app === null || !$app->isClient('api') || !class_exists(ApiSaveGuard::class)) {
			return;
		}

		$input = $app->input;

		if (strtolower((string) $input->getString('option', '')) !== 'com_config') {
			return;
		}

		$method = strtoupper((string) $input->server->get('REQUEST_METHOD', 'GET', 'string'));
		$body   = \in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) ? null : json_decode((string) $input->json->getRaw(), true);

		// Route variables of a POST request are put in the post input only.
		$component = (string) $input->getString('component_name', '');
		$component = $component !== '' ? $component : (string) $input->post->getString('component_name', '');

		if (!ApiSaveGuard::isPermissionsPatch('com_config', $component, $method, $body)) {
			return;
		}

		// Runs before Joomla signs the token in, so there is no user yet, and
		// anyone can send this. Logged only for a request that carries a
		// credential, and at most once a minute, so it can't be used to fill
		// the log and push older lines out.
		$server     = $input->server;
		$credential = (string) $server->get('HTTP_X_JOOMLA_TOKEN', '', 'string') !== ''
			|| (string) $server->get('HTTP_AUTHORIZATION', '', 'string') !== ''
			|| (string) $server->get('REDIRECT_HTTP_AUTHORIZATION', '', 'string') !== '';

		try {
			$db     = $this->getDatabase();
			$recent = $credential ? (int) $db->setQuery(
				$db->getQuery(true)
					->select('COUNT(*)')
					->from($db->quoteName(ActivityLog::TABLE))
					->where($db->quoteName('event') . ' = ' . $db->quote('protections.api_refused'))
					->where($db->quoteName('created') . ' >= ' . $db->quote(gmdate('Y-m-d H:i:s', time() - 60)))
			)->loadResult() : 1;

			if ($recent === 0) {
				ActivityLog::warning('mcp', 'protections.api_refused', 'A request through Joomla\'s web services API tried to change MCP for J\'s permissions; it was refused (further attempts in the next minute are not logged). Permissions are changed in the Joomla administrator only.', [
					'user_id' => 0,
				]);
			}
		} catch (\Throwable $e) {
		}

		throw new NotAllowed('MCP for J\'s permissions can\'t be changed through the web services API. Change them in Components > MCP for J > Options > Permissions.', 403);
	}

	/**
	 * An API save of MCP for J's Options (com_config PATCH) on a site whose
	 * Options haven't been saved since an update added a required field:
	 * give that field its default before Joomla validates, so the save isn't
	 * refused with "Field required". See ApiSaveGuard::fillMissingRequired().
	 */
	public function onContentBeforeValidateData($event): void
	{
		$app = $this->getApplication();

		if ($app === null || !$app->isClient('api') || !class_exists(ApiSaveGuard::class) || !$event instanceof \Joomla\Event\Event) {
			return;
		}

		$form = $event->getArgument('subject');
		$data = $event->getArgument('data');

		if (!$form instanceof \Joomla\CMS\Form\Form || !\is_array($data) || $form->getName() !== 'com_config.component') {
			return;
		}

		$input     = $app->input;
		$component = (string) $input->getString('component_name', '');
		$component = $component !== '' ? $component : (string) $input->post->getString('component_name', '');

		if (strtolower($component) !== 'com_csmcpforj' || !$form->getXml() instanceof \SimpleXMLElement) {
			return;
		}

		$filled = ApiSaveGuard::fillMissingRequired($form->getXml(), $data);

		if ($filled !== $data) {
			method_exists($event, 'updateData') ? $event->updateData($filled) : $event->setArgument('data', $filled);
		}
	}

	public function onAfterRoute(): void
	{
		$app = $this->getApplication();

		if ($app !== null && ($app->isClient('site') || $app->isClient('administrator')) && isset($_GET[TokenOnPasswordChange::QUERY_KEY])) {
			TokenOnPasswordChange::handle($app, $this->getDatabase());
		}

		if ($app !== null && $app->isClient('site')) {
			try {
				OAuthServer::plainSignInPage($app);
			} catch (\Throwable $e) {
				// Never break routing over this.
			}
		}

		try {
			$this->guardPermissionsPost();
		} catch (\Throwable $e) {
			// Never break routing over this.
		}
	}

	/**
	 * Saving MCP for J's Options (or set_component_params, or Joomla's
	 * com_config API) must not change the account-link values: they are
	 * written by the Dashboard's Link account flow only. See ProParamsGuard.
	 * Nor may anyone but a Super User change the protections: see
	 * guardProtectionKeys().
	 */
	public function onExtensionBeforeSave($event): void
	{
		$table = method_exists($event, 'getItem') ? $event->getItem() : $event->getArgument('1');

		if (!\is_object($table)) {
			return;
		}

		$user    = $this->getApplication()?->getIdentity();
		$isSuper = $user !== null && empty($user->guest) && $user->authorise('core.admin');

		// Someone who is not a Super User: the stored protections go back
		// first, so the restricted-tools clocks below see the switches as
		// they really stay (no clock restarted, no "switched on" for a
		// change that is then kept as stored). A Super User's changes are
		// logged at the end, once every guard has run.
		if (!$isSuper) {
			$this->guardProtectionKeys($table, $user);
		}

		// #79: keep or start the restricted-tools switches' clocks. The keys
		// are independent of ProParamsGuard's, so this runs before it and a
		// failure there can't skip it.
		try {
			RestrictedSwitchWatch::beforeSave($table, $this->getApplication());
		} catch (\Throwable $e) {
			// Fail closed: timer keys as stored, and no switch goes on in
			// this save. The rest of the save goes ahead.
			try {
				RestrictedSwitchWatch::failClosed($table);
			} catch (\Throwable $e2) {
			}
		}

		// API saves (Joomla's com_config / plugins API, with an API token)
		// can't change MCP for J's protections: everything stays as stored
		// except the short list an AI app may change anyway. Not caught: when
		// the stored values can't be read the save stops (fails closed).
		$app = $this->getApplication();

		if ($app !== null && $app->isClient('api') && class_exists(ApiSaveGuard::class) && ApiSaveGuard::isGuarded($table)) {
			// The restricted timer's own keys are set by its guard above, in this
			// save. The account-link (pro_*) values are kept as stored here too,
			// so they don't depend on ProParamsGuard below not failing.
			$attempted = ApiSaveGuard::protectTable(
				$table,
				static fn (string $key): bool => RestrictedTimer::isManagedKey($key)
			);

			if ($attempted !== []) {
				try {
					$user = $app->getIdentity();

					ActivityLog::warning('mcp', 'protections.api_kept', 'A save through Joomla\'s web services API (by '
						. ($user && $user->username !== '' ? $user->username : 'an unknown account') . ') tried to change MCP for J\'s '
						. ((string) ($table->type ?? '') === 'plugin' ? 'plugin "' . (string) ($table->folder ?? '') . '/' . (string) ($table->element ?? '') . '" (' : 'settings (')
						. implode(', ', array_map(static fn (string $k): string => mb_substr($k, 0, 64), \array_slice($attempted, 0, 30)))
						. '); the stored values were kept. These are changed in the Joomla administrator only.', [
						'user_id' => $user ? (int) $user->id : 0,
						'details' => ['keys' => \array_slice($attempted, 0, 30)],
					]);
				} catch (\Throwable $e) {
					// The values are already kept; a failed log line must not stop the save.
				}
			}
		}

		try {
			$changed = class_exists(ProParamsGuard::class) ? ProParamsGuard::protectTable($table) : [];
		} catch (\Throwable $e) {
			// Never let this stop an extension save; the values just aren't re-applied.
			$changed = [];
		}

		if ($changed !== []) {
			ActivityLog::warning('auth', 'auth.pro_values_kept', 'An Options save tried to change the account-link values (' . implode(', ', $changed) . '); the stored values were kept. Use the Dashboard to link or disconnect the account.', [
				'user_id' => $user ? (int) $user->id : 0,
			]);
		}

		if ($isSuper) {
			$this->guardProtectionKeys($table, $user);
		}
	}

	/**
	 * The protections (restricted switches, read-only mode, tool limits,
	 * OAuth, logging, ...) stay as stored unless a Super User saves. Every
	 * change to them is logged with the old and new value. See
	 * ProtectedOptionsGuard.
	 */
	private function guardProtectionKeys(object $table, ?object $user): void
	{
		if (!class_exists(ProtectedOptionsGuard::class)) {
			return;
		}

		$isSuper = $user !== null && empty($user->guest) && $user->authorise('core.admin');

		try {
			$result = ProtectedOptionsGuard::protectTable($table, $isSuper);
		} catch (\Throwable $e) {
			if ($isSuper) {
				// Never let this stop a Super User's save.
				return;
			}

			// Without the guard a delegated save could switch protections off.
			throw new \RuntimeException('MCP for J could not check this Options save, so nothing was saved. Ask a Super User.', 0, $e);
		}

		$who = $user !== null && empty($user->guest) ? (string) $user->username . ' (id ' . (int) $user->id . ')' : 'an unknown user';

		if ($result['kept'] !== []) {
			ActivityLog::warning('auth', 'auth.protection_kept', 'An Options save by ' . $who . ', who is not a Super User, tried to change protection settings; the stored values were kept: ' . ProtectedOptionsGuard::describe($result['kept']), [
				'user_id' => $user ? (int) $user->id : 0,
				'details' => ['kept' => array_keys($result['kept'])],
			]);
		}

		if ($result['changed'] !== []) {
			ActivityLog::warning('auth', 'auth.protection_changed', $who . ' changed protection settings: ' . ProtectedOptionsGuard::describe($result['changed']), [
				'user_id' => $user ? (int) $user->id : 0,
				'details' => ['changed' => array_keys($result['changed'])],
			]);
		}
	}

	/**
	 * com_config stores the Permissions tab (asset rules) BEFORE
	 * onExtensionBeforeSave, so the guard above can't keep them. Drop the
	 * posted rules from the request instead, when someone who is not a Super
	 * User saves MCP for J's Options in the administrator. Any com_config
	 * request for MCP for J counts, whatever its task is called (Joomla
	 * accepts several spellings of the same save).
	 *
	 * The Permissions tab also stores each change the moment it is made
	 * (application.store): JSON that names the component as "comp", with
	 * nothing in the address. That request is refused.
	 */
	private function guardPermissionsPost(): void
	{
		$app = $this->getApplication();

		if ($app === null || !$app->isClient('administrator')
			|| strtolower((string) $app->input->getCmd('option')) !== 'com_config') {
			return;
		}

		$user = $app->getIdentity();

		if ($user !== null && empty($user->guest) && $user->authorise('core.admin')) {
			return;
		}

		// Read as Joomla's own storePermissions() reads it.
		$comp = strtolower((string) $app->input->json->get('comp'));

		if ($comp === ProtectedOptionsGuard::COMPONENT || str_starts_with($comp, ProtectedOptionsGuard::COMPONENT . '.')) {
			$this->refusePermissionsStore($app, $user);

			return;
		}

		if (strtolower((string) $app->input->getCmd('component')) !== ProtectedOptionsGuard::COMPONENT) {
			return;
		}

		$jform = $app->input->get('jform', [], 'array');

		// Joomla's own controller looks in both places.
		if (!isset($jform['rules']) && !isset($jform['params']['rules'])) {
			return;
		}

		unset($jform['rules'], $jform['params']['rules']);
		$app->input->set('jform', $jform);
		$app->input->post->set('jform', $jform);

		ActivityLog::warning('auth', 'auth.protection_kept', 'An Options save by ' . ($user ? (string) $user->username . ' (id ' . (int) $user->id . ')' : 'an unknown user') . ', who is not a Super User, posted MCP for J\'s Permissions; they were left unchanged.', [
			'user_id' => $user ? (int) $user->id : 0,
			'details' => ['kept' => ['rules']],
		]);
	}

	/** Answer a refused Permissions change the way Joomla's script expects: JSON with the message. */
	private function refusePermissionsStore(object $app, ?object $user): void
	{
		// Nothing below may let the request through: the message and the log
		// line are extras, closing the application is what refuses it.
		try {
			ActivityLog::warning('auth', 'auth.protection_kept', ($user ? (string) $user->username . ' (id ' . (int) $user->id . ')' : 'An unknown user') . ', who is not a Super User, tried to change MCP for J\'s Permissions; they were left unchanged.', [
				'user_id' => $user ? (int) $user->id : 0,
				'details' => ['kept' => ['rules']],
			]);

			$app->enqueueMessage(\Joomla\CMS\Language\Text::_('JERROR_ALERTNOAUTHOR'), 'error');
			$app->mimeType = 'application/json';
			$app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
			$app->sendHeaders();
			echo new \Joomla\CMS\Response\JsonResponse(false);
		} catch (\Throwable $e) {
		}

		$app->close();
	}

	public function onExtensionAfterSave($event): void
	{
		$table = method_exists($event, 'getItem') ? $event->getItem() : $event->getArgument('1');

		if (!\is_object($table)) {
			return;
		}

		try {
			RestrictedSwitchWatch::afterSave($table, $this->getApplication());
		} catch (\Throwable $e) {
			// A log line or email that failed must never turn a save into an error.
		}
	}

	public function onUserAfterDelete($event): void
	{
		$user    = method_exists($event, 'getUser') ? (array) $event->getUser() : (array) $event->getArgument('0', []);
		$deleted = method_exists($event, 'getDeletingResult') ? (bool) $event->getDeletingResult() : true;

		if ($deleted) {
			$this->revokeUserApps((int) ($user['id'] ?? 0), 'the account was deleted');
		}
	}

	private function revokeUserApps(int $userId, string $why): void
	{
		if ($userId <= 0) {
			return;
		}

		try {
			$actor = $this->getApplication()?->getIdentity();
			OAuthServer::revokeUserAuthorisations($userId, $actor ? (int) $actor->id : 0, $why);
		} catch (\Throwable $e) {
			// OAuth tables missing (never switched on, or another database type):
			// nothing to revoke. A user save must never fail over this.
		}
	}

	/**
	 * Joomla 5.4.11 / 6.2.1 (#63): the API dispatcher answers a bare 403 ("You
	 * are not authorised to view this resource") when the signed-in account
	 * lacks Access Web Services on MCP for J. This event comes after Joomla's
	 * API sign-in and just before that check, so answer first and say which
	 * permission to allow, and where.
	 */
	public function onAfterInitialiseDocument(): void
	{
		$app = $this->getApplication();

		if ($app === null || !$app->isClient('api') || $app->input->getCmd('option') !== PermissionHelper::COMPONENT) {
			return;
		}

		$user = $app->getIdentity();

		if ($user === null || $user->guest || PermissionHelper::hasApiAccess($user)) {
			return;
		}

		ActivityLog::warning('auth', 'auth.api_access', $user->username . ' signed in, but Joomla refuses the API without Access Web Services on MCP for J (Joomla 5.4.11 / 6.2.1 and later).', [
			'user_id' => (int) $user->id,
		]);

		http_response_code(403);
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');

		echo json_encode([
			'jsonrpc' => '2.0',
			'id'      => null,
			'error'   => [
				'code'    => -32002,
				'message' => 'The account ' . $user->username . ' is signed in, but Joomla 5.4.11 / 6.2.1 and later also need the "Access Web Services" permission '
					. 'before any app can use the API. A Super User can allow it for this account\'s group in the Joomla admin: '
					. 'Components > MCP for J > Options > Permissions (that allows it for MCP for J only).',
			],
		], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

		$app->close();
	}

	/**
	 * 405 for an MCP client's GET: this server does not offer a
	 * server-to-client event stream (MCP Streamable HTTP: on GET the server
	 * MUST either return text/event-stream or 405 Method Not Allowed).
	 * Answered in PHP because a RewriteRule [R=405] in Joomla's .htaccess
	 * falls through to a 404.
	 */
	private function sendMethodNotAllowed($app): void
	{
		http_response_code(405);
		header('Allow: POST');
		header('Cache-Control: no-store');
		header('Content-Type: application/json; charset=utf-8');

		echo json_encode([
			'jsonrpc' => '2.0',
			'id'      => null,
			'error'   => ['code' => -32601, 'message' => 'This server does not offer a server-to-client stream. Use POST.'],
		], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

		$app->close();
	}

	/**
	 * 401 with the MCP authorization challenge (RFC 9728 §5.1).
	 */
	private function sendOAuthChallenge($app, string $error = '', string $description = ''): void
	{
		http_response_code(401);
		header('WWW-Authenticate: ' . OAuthServer::challengeHeader($error, $description));
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: no-store');
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Expose-Headers: WWW-Authenticate');

		echo json_encode([
			'jsonrpc' => '2.0',
			'id'      => null,
			'error'   => [
				'code'    => -32001,
				'message' => $error === ''
					? 'Authentication required. Sign in with OAuth, or send a Joomla API token as a Bearer token.'
					: $description,
			],
		], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

		$app->close();
	}

	public function onRegisterTools(RegisterToolsEvent $event): void
	{
		$registry = $event->getRegistry();
		$db       = $this->getDatabase();

		foreach (self::BUILTIN_TOOLS as $domain => $toolClasses) {
			foreach ($toolClasses as $toolClass) {
				$registry->register(new $toolClass($db));
			}
		}
	}

	/**
	 * Returns the BUILTIN_TOOLS map so the dashboard view can render tools
	 * grouped by domain without re-introspecting.
	 *
	 * @return array<string, array<int, class-string>>
	 */
	public static function getBuiltinTools(): array
	{
		return self::BUILTIN_TOOLS;
	}

	/**
	 * Tell fetch_rendered_url that this Joomla answered its request (see
	 * FetchProof). Any application: the tool may fetch any public page.
	 *
	 * PHP's own header(), not the application's setHeader(): Joomla's page
	 * cache stores the application's headers with the page, and this one is
	 * for this request only. It is sent before routing, so it is also on a
	 * page from Joomla's page cache, on the offline page and on a redirect.
	 * Not on a response another plugin sends earlier in the same event (a
	 * firewall block): that comes back without its content. This handler keeps
	 * its normal place in the order, so such a plugin still goes first.
	 */
	private function answerFetchChallenge($app): void
	{
		if (!isset($_SERVER[FetchProof::SERVER_KEY]) || headers_sent()) {
			return;
		}

		$answer = FetchProof::answer($_SERVER[FetchProof::SERVER_KEY], (string) $app->get('secret', ''), FetchProof::siteId($app));

		if ($answer !== null) {
			header(FetchProof::RESPONSE_HEADER . ': ' . $answer);
			// nginx: don't keep this response in its cache.
			header('X-Accel-Expires: 0');
		}
	}

	/**
	 * Is the request path exactly MCP for J's endpoint? The component's
	 * McpEndpointPath decides; if this plugin was updated on its own and the
	 * component doesn't have it yet, the same exact-path test runs here, so the
	 * endpoint keeps working (only this plugin's request handling depends on
	 * it; the api-authentication plugin refuses OAuth tokens without it).
	 */
	private static function isMcpEndpoint(string $requestUri, string $apiBasePath): bool
	{
		if (class_exists(McpEndpointPath::class)) {
			return McpEndpointPath::matches($requestUri, $apiBasePath);
		}

		if ($requestUri === '' || $requestUri[0] !== '/') {
			return false;
		}

		$path = rawurldecode(substr($requestUri, 0, strcspn($requestUri, '?#')));

		return $path === rtrim($apiBasePath, '/') . '/index.php/v1/mcp';
	}
}
