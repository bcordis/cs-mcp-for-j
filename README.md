# CS MCP for J (`cs-mcp-for-j`)

Turns a Joomla 5/6 site into its own [MCP](https://modelcontextprotocol.io) server, so an AI app can work on the site directly: articles, categories, menus, modules, users, custom fields, templates, extensions, Schema.org and more. It works with any MCP-capable app: ChatGPT, Claude (claude.ai, Desktop, Code), Codex, Grok Build (formerly Cursor), VS Code + GitHub Copilot, Gemini CLI, Cline, Windsurf and others. The site itself is the server. There's no separate server process to run and no third-party proxy.

**Documentation:** <https://docs.cybersalt.com/extensions/mcp-for-j> · **Download:** <https://www.cybersalt.com/extensions/mcp-for-j>

> **Status:** v2.19.4. Since 2.9.0: optional OAuth sign-in (so ChatGPT and claude.ai can connect), an activity log, and Super-User-only gates on the tools that can change who has power over a site. 2.11.0 adds claude.ai's "published identity" sign-in, a **Check connection** button and firewall warnings on the Dashboard; 2.12.0 fixes ChatGPT's connection and adds 16 translations. 2.13.0 adds the Database-screen tools and a warning when a sign-in is blocked before the token step; 2.14.0 adds media uploads, tool access per user group, Joomla's article permissions and article version history; 2.15.0 adds who-sees-what for the linked account and connected apps, Joomla 6.2.1's Access Web Services permission, template files for older-style templates, a configurable support email and page, and a file check for add-ons; 2.16.0 adds reading custom field values and revokes connected apps when a password changes; 2.17.0 covers almost all of Joomla's admin (231 built-in tools), adds the Restricted tools tab and a tool-list size per AI app; 2.17.1 keeps an item's Schema.org data when MCP saves it; 2.18.0 lets an AI app change a short allowlist of MCP for J's own settings (233 built-in tools) and renames Cursor to Grok Build in the Setup Guide; 2.19.0 switches restricted tools off after a set time, hardens MCP for J's protection settings for saves through Joomla's web services API, keeps OAuth connections alive when an app renews twice, and adds a Diagnostics page and an Authorization-header check; 2.19.1 makes tools follow Joomla's own permissions in more places and keeps permission, sign-in and logging changes that could open up the site in the Joomla admin; 2.19.3 makes the OAuth sign-in ask for the two-factor code; 2.19.4 makes the menu, module, category, tag and field tools follow Joomla's own permissions. Free and fully featured; optional add-ons extend it to specific third-party extensions.

> **Name:** this extension was called "Cybersalt MCP for Joomla" until 2.9.3. The Joomla trademark rules, which the Joomla Extensions Directory enforces, need a licence from Open Source Matters for any extension name containing "Joomla", so 2.9.3 renamed it "Cybersalt MCP for J". Since 2.9.4 its install name is **CS MCP for J**, matching its JED listing (the JED asks that the two match). The component is "MCP for J" in the Components menu. Only the name changed: the element (`pkg_csmcpforj`), the endpoint, settings, tokens and updates are all the same.

## What it ships

| Element | Type | Job |
|---|---|---|
| `com_csmcpforj` | Component | The JSON-RPC MCP server at `/api/index.php/v1/mcp`, the tool registry and permission checks, the OAuth server, the activity log, and the admin screens (Dashboard, Browse MCP Add-ons, Setup Guide, Logs, Diagnostics, Support). |
| `plg_webservices_csmcpforj` | Web Services plugin | Registers the `/v1/mcp` API route. **Required**: without it the route returns 404. |
| `plg_system_csmcpforj` | System plugin | Registers the built-in tools and turns `Authorization: Bearer` into `X-Joomla-Token` for Joomla's token plugin. |
| `plg_api-authentication_csmcpforj` | API authentication plugin | Accepts MCP for J OAuth access tokens on the MCP route, only when OAuth sign-in is switched on. |

All four are in `pkg_csmcpforj` and are enabled automatically on install. **Requirements:** Joomla 5.0+ (native on Joomla 5 and 6), PHP 8.2+, MySQL or MariaDB for OAuth and the activity log.

## Connecting an AI app

Open **Components → MCP for J → Dashboard**. The *Connect an AI app to this site* card has three ways in:

1. **Log in (easiest).** Switch on **OAuth sign-in** in Options. Then paste the site's Endpoint URL into the AI app, log in with your normal Joomla username and password (and two-factor code, if your account has one), and click **Allow**. This is the only way **ChatGPT** (Plugins → Add → Add custom MCP server; works on Plus) and **claude.ai / Claude Desktop** (Settings → Connectors → Add custom connector) can connect. Claude Code, Codex, Grok Build (desktop and terminal), VS Code + Copilot, Gemini CLI and Cline can sign in the same way. Connected apps are listed on the Dashboard, where each can be disconnected. If an app can't connect, click **Check connection** on the Dashboard: it shows whether a firewall, Cloudflare, a redirect or an SEO extension such as Route 66 answers in place of MCP for J. It also says when Admin Tools forbids Super User login on the site, which gives a Super User a 403 right after the password. The Setup Guide's Troubleshooting has a claude.ai checklist.
2. **Paste a setup prompt**, for AI apps that can run commands (Codex, Claude Code, Grok Build, Cline, Copilot agent mode). Paste your API token into the Dashboard, copy the prompt, and paste it into a new chat. The AI tests the connection and can offer to save it.
3. **Config file or command line.** Copy the ready-made configuration, which has your token filled in, into the app's settings. The **Setup Guide** has step-by-step instructions for each app.

### API tokens

Each Joomla user has their own token, in their own profile: **User Menu → Edit Account → Joomla API Token → Copy**. If there is none yet, save the profile first; to replace it, set **Reset** to Yes and save. Joomla shows it in full, so don't open that tab while you share your screen, and it never shows anyone else's token. Only the groups under **Allowed User Groups** in the plugin *User - Joomla API Token* get one (Super Users by default); OAuth sign-in works without a token. The endpoint accepts it as `Authorization: Bearer <token>` or as `X-Joomla-Token: <token>`. Use `X-Joomla-Token` if your client can't send an Authorization header. On cPanel / PHP-FPM hosts, which strip the Authorization header, the installer adds a small rule to `api/.htaccess` to keep it; uninstalling removes it again.

A typical client configuration:

```json
{
  "mcpServers": {
    "joomla-mysite": {
      "type": "http",
      "url": "https://yoursite.com/api/index.php/v1/mcp",
      "headers": { "Authorization": "Bearer YOUR_JOOMLA_API_TOKEN" }
    }
  }
}
```

**Codex** supports the endpoint natively. Keep the token in an environment variable rather than in Codex's configuration:

```sh
export JOOMLA_YOURSITE_COM_MCP_TOKEN='<your-token>'      # Windows: [Environment]::SetEnvironmentVariable('JOOMLA_YOURSITE_COM_MCP_TOKEN', '<your-token>', 'User')
codex mcp add yoursite-com-joomla --url 'https://yoursite.com/api/index.php/v1/mcp' --bearer-token-env-var JOOMLA_YOURSITE_COM_MCP_TOKEN
codex mcp list
```

If the host strips `Authorization`, use `env_http_headers = { "X-Joomla-Token" = "JOOMLA_YOURSITE_COM_MCP_TOKEN" }` in `~/.codex/config.toml` instead. **Claude Desktop** with an API key needs a small `mcp-remote` wrapper (Windows, Node.js); the Setup Guide generates it. With OAuth sign-in on, use Add custom connector instead.

## Permissions

The Joomla user who owns the token (or who signed in) is the actor on every tool call. The goal is that MCP for J never grants anything that user couldn't do in the Joomla admin. Since 2.10.0 the user, user group, API token, plugin settings, component Options, permissions and custom field value tools check the same Joomla permissions as the admin screens. The article tools have followed Joomla's article permissions since 2.14.0, and contacts, banners, news feeds, redirects, scheduled tasks, privacy, workflows and the other areas added in 2.17.0 follow theirs. Since 2.19.1 the tools that read articles, categories, menu items and modules show what Joomla would show that user, and template style, template file, Schema.org and custom field value changes need the matching Joomla permission. Since 2.19.4 the tools that change categories, menu items, modules, custom fields, field groups and tags do too ([#45](https://github.com/cybersalt/cs-mcp-for-j/issues/45)), and the tools that read tags, fields, field groups and menus show what Joomla would show that user. Lists that come from an admin screen (extensions, plugins, updates, user groups, component permissions, module and menu item types, administrator menu presets, the Schema.org profile, the Joomla update check) need access to that screen. Two differences are on purpose: an account with access to Templates and Edit there may write a site template's styles, images and fonts, which Joomla's own template editor keeps for Super Users; and writing doesn't ask for Administrator Login (nor do the lists just named, the template style and file tools and the translation tools), so an account you make for an AI app can work without being able to log in to the administrator.

- **Web Services Login** (`core.login.api`) gates all of Joomla's API, MCP included. Only Super Users have it by default; without it every request gets 401. Grant it to other groups in **System → Global Configuration → Permissions**. From Joomla 5.4.11 / 6.2.1 on, a group also needs **Access Web Services** (`core.api`) in **Components → MCP for J → Options → Permissions**, or it gets 403.
- **Use MCP endpoint** (`csmcpforj.use`) allows read tools; **Write through MCP endpoint** (`csmcpforj.write`) allows tools that change things. Set them in **Components → MCP for J → Options → Permissions**. `core.manage` or `core.admin` on the component also pass, so with Joomla's defaults Super Users and Administrators have both. Managers and other groups need them granted. To make only these two count (so a Denied always holds, and Administrators need them granted too), set **Only MCP for J's own permissions count** to Yes in Options (default No).
- **Nineteen tools are limited to Super Users** whatever the permissions say, because they can change who has power over the site or show its inner workings: `install_extension`, `uninstall_extension`, `install_discovered_extensions`, `set_extension_enabled`, `set_component_permission`, `set_component_params`, `set_plugin_params`, `get_global_configuration`, `set_global_configuration`, `reset_user_mfa`, `create_template_override`, `install_language_pack`, `get_system_information`, `apply_joomla_update`, `fix_database_schema`, `check_joomla_update`, `joomla_update_healthcheck`, `list_action_logs`, `delete_action_logs`. The tool table marks them "(Super User)". `rebuild_update_sites` needs Configure ACL & Options on the Installer.
- The user tools follow Joomla's Users permissions: creating, editing and deleting users or groups needs the matching right on Users (plus access to the Users screen), blocking needs Edit State, and only a Super User can change a Super User's account. Reading another user's account, or another user's API token, needs the same rights.
- `get_plugin_params` needs Edit on Plugins, because plugin settings often hold secrets. `set_item_permission` needs "Configure ACL & Options" on the item's component.
- MCP for J changes its own settings through MCP only for a short allowlist of harmless ones (`set_mcp_for_j_options`, since 2.18.0); everything else is done in the Joomla admin. Global Configuration can be changed only by a Super User, and only while that restricted tool is switched on (see below).
- **Permission, sign-in and logging changes that could open up the site are made in the Joomla admin only** (since 2.19.1), also when the AI app is connected as a Super User: site-wide admin and login rights, admin rights for groups every visitor or new user belongs to, admin access to the components that install code or change sign-in, rights on MCP for J itself, an admin group as the group new users join, the two-factor settings in Users → Options, and switching off, removing or reconfiguring authentication, two-factor and action log plugins. The tool says so and names the reason. Creating users and putting them in groups still works for a Super User.

**Read-only mode** (Options → MCP server) makes the endpoint announce and accept read-only tools only. A client can also add `?read_only=1` to the endpoint URL to narrow a session further, but can't unlock writes on a site set to read-only. `?categories=articles,users` limits a session to some tool groups.

**Tool access** (Options → Tool access) limits the members of a user group to the tool areas you pick (for example Articles and Media for news editors), optionally read-only. A user is limited as soon as one of their groups has a rule; Super Users never are.

**Restricted tools** (Options → Restricted tools, since 2.17.0). Tools that can do lasting damage (installing and uninstalling extensions, including language packs and Joomla core updates, changing update sites, changing Global Configuration, sending mass mail; one switch each) work only while a Super User has switched them on there, for accounts that may use restricted tools (Super Users, or groups given **Use restricted tools** under Permissions). An AI app can't switch them on: they are not on the short allowlist `set_mcp_for_j_options` may change, and the permission tools refuse that permission. Every use is logged.

**Restricted tools switch themselves off** (since 2.19.0). Each switch switches itself off after the time set under Options → Restricted tools → **Switch off automatically after (minutes)** (default 60 = 1 hour; 0 = never), and its tools are refused from then on. Saving the Options again doesn't restart a switch's clock. Tick a switch under **Switches that stay on** if your site needs it on all the time (Send mass mail for scheduled AcyMailing campaigns, say). The Options screen and the Dashboard show which switches are on, since when, by whom and when each switches itself off. Switching one on, the automatic switch-off and any change to these settings are logged, and the Super Users who receive system emails get an email when a switch goes on (Options → Restricted tools → **Email Super Users when a switch goes on**, default on). A switch that was already on when you update starts its clock at the first page load after the update. The switches and these settings are changed on the Options screen only; saves through Joomla's web services API keep them as stored.

**API saves keep MCP for J's protection settings as stored** (since 2.19.0). A save through Joomla's own web services API keeps every MCP for J setting as stored (read-only mode, Tool access, logging, OAuth, Restricted tools, SVG uploads, the support address...) except the short list `set_mcp_for_j_options` may change, and only to the values that tool accepts. MCP for J's own three plugins keep their on/off state, access level and settings, and MCP for J's permissions are changed in the Joomla administrator only. Each attempt is logged. The Options screen in the Joomla administrator works as before, and API saves work on a site whose Options haven't been saved since the update. These checks run in the system plugin (System - MCP for J), so only let people you trust with MCP for J's settings edit plugins: with that plugin switched off they don't run. Give AI apps the API token of an account that isn't a Super User: a Super User's token has every power Joomla gives that account.

**Password changes and API tokens** (since 2.17.0). A changed password ends the account's OAuth connections. Its Joomla API token keeps working, so right after the change MCP for J asks the person who changed it whether to reset the token (Reset token now / Keep it). With Options → MCP server → **Reset the API token when the password changes** on, it is reset at once instead.

**Tool list size** (Options → MCP server, since 2.17.0). Some AI apps can't take a very large tool list: ChatGPT fails to connect when many add-ons are switched on, VS Code takes at most 128 tools. Each app can get one of three sizes:

- **Full:** every tool with its full description.
- **Lean:** every tool with shorter descriptions, plus `find_tools` for a tool's full description.
- **Compact:** three tools only. `find_tools` searches the site's tools for a job, `run_read_tool` runs a read-only one and `run_write_tool` one that changes the site. The list stays about 2 KB however many add-ons are installed.

The defaults are **Automatic** for ChatGPT (the biggest size that fits) and **Full** for Claude and other apps. The app is recognised by the OAuth app it signed in with (ChatGPT's comes back to chatgpt.com), otherwise by its User-Agent. A connection can pick its own size with `?tools=full`, `?tools=lean` or `?tools=compact` on the endpoint URL. The size never changes what a user may do: a tool run through `run_read_tool` or `run_write_tool` passes every check above, and the Logs show the real tool. An add-on's tools are also left out while the extension it is for isn't installed or is switched off.

## Built-in tools (233)

`read` = Use MCP endpoint, `write` = Write through MCP endpoint, `write (Super User)` = also needs a Super User. Every tool publishes its JSON schema and MCP annotations through `tools/list`.

### Articles (11)

The article tools follow Joomla's article permissions as well: Create on the category, Edit or Edit Own, Edit State for publishing (state, featured, publish dates), Delete to delete for good. Without Edit State an article is saved as an unpublished draft.

| Tool | Access | What it does |
|---|---|---|
| `create_article` | write | Create a new article in com_content. |
| `delete_article` | write | Delete or trash an article (or several at once). |
| `get_article` | read | Fetch a single article by id, returning its core fields, resolved category title, and tags (array of {id, title}). |
| `get_article_version` | read | One saved version of an article and which fields differ from now. |
| `list_article_versions` | read | An article's version history: version id, date, who saved it, version note. |
| `list_articles` | read | List articles with optional filters: search by title substring, by category, by author, by state, by language. |
| `list_categories` | read | List com_content categories so an article can be assigned to a valid catid. |
| `publish_article` | write | Publish one or more articles (needs Edit State on each). |
| `restore_article_version` | write | Bring an article's content back from a saved version; state, category and dates are left as they are. |
| `unpublish_article` | write | Unpublish one or more articles (needs Edit State on each). |
| `update_article` | write | Update an existing article. |

### Media (6)

Through Joomla's Media Manager: its allowed file types, MIME check, size limit and permissions apply. Photos are processed as set in Options → Media uploads (turned upright, resized, EXIF/GPS removed, optionally WebP).

| Tool | Access | What it does |
|---|---|---|
| `create_media_folder` | write | Create a folder in a Media folder (needs Create in Media). |
| `create_media_upload_link` | write | A short-lived link where the user uploads files in their browser, for chat apps that can't pass attachments to tools (Claude). |
| `delete_media` | write | Delete one file or one empty folder (needs Delete in Media). |
| `list_media` | read | List a Media folder's subfolders and files, with paths, URLs, sizes and image dimensions. |
| `upload_media` | write | Upload a file: a ChatGPT attachment, a public https address, or base64 content (needs Create in Media). |
| `move_media` | write | Rename, move or copy a file or folder within one Media folder. |

### Categories (any extension) (5)

| Tool | Access | What it does |
|---|---|---|
| `create_category` | write | Create a new category. |
| `delete_category` | write | Trash or permanently delete a category. |
| `get_category` | read | Fetch a single category by id, returning its full record (title, alias, extension, parent, level, language, access, description, params)... |
| `list_categories_in` | read | List categories belonging to a specific Joomla extension. |
| `update_category` | write | Update an existing category. |

### Tags (5)

| Tool | Access | What it does |
|---|---|---|
| `create_tag` | write | Create a new tag. |
| `delete_tag` | write | Trash or permanently delete a tag. |
| `get_tag` | read | Fetch a single tag by id. |
| `list_tags` | read | List Joomla tags. |
| `update_tag` | write | Update an existing tag. |

### Redirects (7)

Joomla's Redirects component (com_redirect) and the 404s its System - Redirect plugin collects. Joomla's Redirects permissions apply: Access Administration Interface to read, Create, Edit, Edit State and Delete to change.

| Tool | Access | What it does |
|---|---|---|
| `create_redirect` | write | Add a redirect (old URL → new URL), or up to 500 in one call. Refuses an address that already has one, as a path or a full URL. |
| `delete_redirect` | write | Trash redirects, or delete them for good. |
| `get_redirect` | read | One redirect by id. |
| `get_redirect_status` | read | Is the Redirect plugin on, does it collect 404s, Advanced Mode, counts by status, unhandled 404s. |
| `list_redirects` | read | List redirects: filter by status or text, only the unhandled 404s, sort by hits. |
| `purge_unpublished_redirects` | write | Delete every disabled redirect for good (the admin's Purge Unpublished). |
| `update_redirect` | write | Change a redirect, or point several collected 404s at one page. |

### Contacts (5)

Joomla's Contacts component (com_contact), every field on the contact edit screen. Joomla's permissions apply on the contact's category: Create, Edit or Edit Own, Edit State for status / featured / ordering, Delete.

| Tool | Access | What it does |
|---|---|---|
| `create_contact` | write | Add a contact: details, Display / Links / Form options, metadata, tags. |
| `delete_contact` | write | Trash contacts, or delete them for good. |
| `get_contact` | read | One contact with its category, tags and custom field values. |
| `list_contacts` | read | List contacts: filter by text, category, status, featured, language, linked user. |
| `update_contact` | write | Change a contact; options merge into what is stored. |

### News feeds (5)

Joomla's News Feeds component (com_newsfeeds). Permissions on the feed's category, as in the admin.

| Tool | Access | What it does |
|---|---|---|
| `create_newsfeed` | write | Add a news feed: feed URL, items, cache, images, display options, metadata, tags. |
| `delete_newsfeed` | write | Trash news feeds, or delete them for good. |
| `get_newsfeed` | read | One news feed with its category and tags. |
| `list_newsfeeds` | read | List news feeds: filter by text, category, status, language. |
| `update_newsfeed` | write | Change a news feed; options merge into what is stored. |

### Banners (12)

Joomla's Banners component (com_banners): banners, clients and tracks. Banner permissions are on the banner's category; clients and tracks on Banners.

| Tool | Access | What it does |
|---|---|---|
| `create_banner` | write | Add an image or custom-code banner, with client, tracking, keywords and dates. |
| `create_banner_client` | write | Add a banner client. |
| `delete_banner` | write | Trash banners, or delete them for good. |
| `delete_banner_client` | write | Trash banner clients, or delete them for good. |
| `delete_banner_tracks` | write | Delete impression and click history matching filters (Delete Tracks). |
| `get_banner` | read | One banner with its category. |
| `get_banner_client` | read | One banner client. |
| `list_banner_clients` | read | List banner clients. |
| `list_banner_tracks` | read | Impressions and clicks per banner per hour, or summed by day or banner, with totals. |
| `list_banners` | read | List banners: filter by text, category, client, status, pinned, language; sort by clicks or impressions. |
| `update_banner` | write | Change a banner; reset its clicks or impressions. |
| `update_banner_client` | write | Change a banner client. |

### Global check-in (2)

| Tool | Access | What it does |
|---|---|---|
| `checkin_items` | write | Check in locked items: whole tables, every table, or single rows of one table. |
| `list_checked_out_items` | read | Which tables have checked-out items; for one table, the rows, who has them and since when. |

### Post-installation messages (2)

| Tool | Access | What it does |
|---|---|---|
| `list_postinstall_messages` | read | The post-installation messages as plain text, with status and whether they still apply. |
| `set_postinstall_message_state` | write | Hide, mark read or show a message; hide or reset all of an extension's; run a message's action (Super Users). |

### User actions log (2)

| Tool | Access | What it does |
|---|---|---|
| `delete_action_logs` | write (Super User) | Delete log entries by id, older than N days, or all (Purge). |
| `list_action_logs` | read (Super User) | Who did what and when, as on the admin screen; filter by user, extension, item, text, IP, dates; CSV export. |

### Private messages (7)

Every tool works on the connected account's own inbox, as in the admin.

| Tool | Access | What it does |
|---|---|---|
| `delete_private_messages` | write | Delete messages for good. |
| `get_private_message` | read | One message, without marking it read. |
| `get_private_message_settings` | read | Inbox locked, email on new message, auto-purge days. |
| `list_private_messages` | read | The inbox: sender, subject, date, read or unread. |
| `send_private_message` | write | Send a message to another administrator. |
| `set_private_message_settings` | write | Change those settings. |
| `set_private_message_state` | write | Mark read or unread, or trash. |

### Mail templates (4)

| Tool | Access | What it does |
|---|---|---|
| `get_mail_template` | read | One template: default text (translated), the customised version for a language, its {TAGS} and options. |
| `list_mail_templates` | read | Every email Joomla and its extensions send, with which languages are customised. |
| `reset_mail_template` | write | Remove a language's customised version, back to the default. |
| `set_mail_template` | write | Customise a template for a language: subject, body, HTML body, sender options. |

### Scheduled tasks (8)

With `list_scheduled_tasks` (under System). Joomla's Scheduled Tasks permissions apply: Create, and Edit, Edit State, Delete and Test Run on each task.

| Tool | Access | What it does |
|---|---|---|
| `create_scheduled_task` | write | Add a task: type, title, schedule (interval, cron or manual), its options. |
| `delete_scheduled_task` | write | Trash tasks, or delete them for good. |
| `get_scheduled_task` | read | One task: schedule, options, next and last run, exit code, counts, lock. |
| `list_scheduled_task_logs` | read | The run history (Joomla 5+): exit code, duration, when; only failed runs. |
| `list_scheduled_task_types` | read | The task types the enabled Task plugins offer. |
| `run_scheduled_task` | write | Run a task now (Run Test), even if disabled, and return the result. |
| `unlock_scheduled_tasks` | write | Release tasks stuck as "running". |
| `update_scheduled_task` | write | Change a task's title, schedule, options, status, priority, note. |

### Smart Search (11)

Joomla's Smart Search (com_finder). Access to read; Edit State to index and publish / unpublish; Delete to delete, purge and reset.

| Tool | Access | What it does |
|---|---|---|
| `delete_smart_search_filter` | write | Delete search filters. |
| `get_smart_search_status` | read | Items indexed by type, terms, content maps, filters, and which Smart Search plugins are on. |
| `index_smart_search` | write | Build the index (Index), or purge and rebuild it keeping filters. A broken Smart Search plugin is skipped and named instead of stopping the run. |
| `list_smart_search_filters` | read | Search filters with their content map nodes and options. |
| `list_smart_search_index` | read | The indexed items: title, URL, type, published, state, language, date. |
| `list_smart_search_maps` | read | Content map branches, or one branch's nodes, with item counts. |
| `list_smart_search_searches` | read | What visitors searched for, how often, with how many results. |
| `reset_smart_search_searches` | write | Clear the search statistics. |
| `save_smart_search_filter` | write | Create or change a search filter: title, status, nodes, date options. |
| `set_smart_search_index_items` | write | Publish, unpublish or delete items in the index. |
| `set_smart_search_maps` | write | Publish, unpublish or delete content map branches or nodes. |

### Privacy (6)

Joomla's Privacy component (com_privacy): information requests and consents, through its own models and the Privacy plugins (which also log and email, as in the admin).

| Tool | Access | What it does |
|---|---|---|
| `create_privacy_request` | write | Record an export or remove request; Joomla emails the person to confirm. |
| `get_privacy_status` | read | Requests by status, urgent requests, consents, and each extension's privacy capabilities. |
| `invalidate_privacy_consents` | write | Invalidate some consents, or all for a subject (after a policy change). |
| `list_privacy_consents` | read | Who agreed to what and when; valid, obsolete or invalidated. |
| `list_privacy_requests` | read | Requests with email, type, status, date and urgency. |
| `process_privacy_request` | write | Export the person's data (XML), email it, remove it, or mark the request complete or invalid. |

### Workflows (6)

Joomla's Workflows (com_workflow) for articles or any extension that uses them. Permissions as in the admin, on each workflow, stage and transition, including Execute Transition.

| Tool | Access | What it does |
|---|---|---|
| `delete_workflow` | write | Delete workflows, stages or transitions (not the default, not with items in them). |
| `get_item_workflow` | read | An item's stage and the transitions it can take next. |
| `get_workflow` | read | One workflow with its stages and transitions and what each transition does. |
| `list_workflows` | read | The workflows, with stage, transition and item counts, and whether workflows are on. |
| `run_workflow_transition` | write | Move items along their workflow by running a transition. |
| `save_workflow` | write | Create or change a workflow, a stage or a transition (with its options). |

### Guided tours (4)

| Tool | Access | What it does |
|---|---|---|
| `delete_guided_tour` | write | Delete tours (with their steps) or single steps. |
| `duplicate_guided_tour` | write | Copy tours with their steps (Duplicate). |
| `list_guided_tours` | read | The tours, translated; with id, one tour and all its steps. |
| `save_guided_tour` | write | Create or change a tour (start URL, where offered, autostart) or a step (target, position, type, interactive type). |

### Menus (7)

| Tool | Access | What it does |
|---|---|---|
| `create_menu_item` | write | Create a menu item. |
| `delete_menu_item` | write | Trash or permanently delete menu item(s). |
| `get_menu_item` | read | Fetch a single menu item by id, including its params/link. |
| `list_menu_item_types` | read | List every menu item type installed on this Joomla site, grouped by component. |
| `list_menu_items` | read | List menu items, optionally filtered by menutype, parent, language, or published state. |
| `list_menus` | read | List menu types (menu containers) — for example "mainmenu", "usermenu". |
| `update_menu_item` | write | Update a menu item. |

### Modules (7)

| Tool | Access | What it does |
|---|---|---|
| `create_module` | write | Create a new module instance. |
| `delete_module` | write | Trash or permanently delete module(s). |
| `get_module` | read | Fetch a single module by id, including content, params, and the menu assignments. |
| `list_module_positions` | read | List module positions currently in use, optionally filtered by client_id (0=site, 1=admin). |
| `list_module_types` | read | List every module type installed on this Joomla site (mod_login, mod_menu, mod_custom, mod_articles_latest, etc.). |
| `list_modules` | read | List published/unpublished modules. |
| `update_module` | write | Update an existing module. |

### Custom fields (12)

| Tool | Access | What it does |
|---|---|---|
| `create_custom_field` | write | Create a custom field. |
| `create_field_group` | write | Create a custom-field group. |
| `delete_custom_field` | write | Delete a custom field. |
| `delete_field_group` | write | Delete a custom-field group. |
| `get_custom_field` | read | Fetch a single custom field by id. |
| `get_custom_field_values` | read | Read the custom field values stored on one item (article, contact, user, category...), respecting field access levels. |
| `get_field_group` | read | Fetch a single custom-field group by id, including its decoded params blob. |
| `list_custom_fields` | read | List custom fields, optionally filtered by context (e.g. "com_content.article", "com_users.user", "com_contact.contact"). |
| `list_field_groups` | read | List custom-field groups from #__fields_groups, optionally filtered by context (e.g. "com_content.article", "com_users.user", "com_contac... |
| `set_custom_field_value` | write | Set a custom field value on an item (article/user/contact/...). |
| `update_custom_field` | write | Update a custom field. |
| `update_field_group` | write | Update a custom-field group. |

### Users, groups and API tokens (24)

| Tool | Access | What it does |
|---|---|---|
| `create_user` | write | Create a new Joomla user. |
| `create_user_group` | write | Create a new Joomla user group under #__usergroups. |
| `delete_user` | write | Delete one or more users by id. |
| `delete_user_group` | write | Delete a user group. |
| `enable_user_api_token` | write | Toggle a user's API token enabled flag without touching the secret. |
| `get_user` | read | Fetch a single user by id (or by username). |
| `get_user_api_token_status` | read | Report whether a user has an API token configured. |
| `list_access_levels` | read | List viewing access levels (Public, Registered, Special, Super Users, Guest, custom). |
| `list_user_groups` | read | List Joomla user groups (Public, Registered, Author, Editor, Manager, Administrator, Super Users, custom groups). |
| `list_users` | read | List Joomla users. |
| `reset_user_api_token` | write | Generate a fresh API token for a user and return the new display string (format "<algo>:<userid>:<hmac>", base64-encoded). |
| `revoke_user_api_token` | write | Disable a user's API token and zero the stored secret. |
| `update_user` | write | Update an existing user. |
| `update_user_group` | write | Update an existing user group. Moving Public, Guest, Registered or the group new users join under a group with administrator rights is refused. |
| `list_user_notes` | read | User Notes, by user, text, category or status. |
| `get_user_note` | read | One user note. |
| `create_user_note` | write | Add a note about a user. |
| `update_user_note` | write | Change a user note. |
| `delete_user_note` | write | Trash or delete user notes. |
| `list_user_mfa_methods` | read | Which MFA methods users have set up (never the secrets). |
| `reset_user_mfa` | write (Super User) | Turn MFA off for a user who lost their device; not for another Super User or yourself; confirm: true. |
| `send_mass_mail` | write (restricted) | Mass Mail Users: everyone or a group; counts first, sends with confirm: true. |
| `save_access_level` | write | Create or change a viewing access level and its groups. |
| `delete_access_level` | write | Delete access levels (ones still in use are kept). |

### Permissions (3)

| Tool | Access | What it does |
|---|---|---|
| `list_component_permissions` | read | Return the ACL state for a component or the root asset. |
| `set_component_permission` | write (Super User) | Set one ACL cell on a component or the root asset. Granting core.admin, core.manage, admin or API login on root.1 to any group, or any right on root.1 to Public, Guest, Registered or the groups new users and guests join, is refused (done in the Joomla admin). So are admin-type rights for those groups on any asset, and Access Administration Interface or Options on components that install code or change sign-in (Installer, Templates, Plugins, Joomla Update, Users, Global Configuration, Languages, Modules, Scheduled Tasks, User Actions Log, MCP for J). |
| `set_item_permission` | write (Configure ACL & Options) | The Permissions tab of one article, category, module, custom field or field group: see it, or set one cell. |

### Extensions and plugins (13)

| Tool | Access | What it does |
|---|---|---|
| `get_component_params` | read (needs the component's Options right) | Read a component's Options (the settings behind its Options button), with each option's label, default and choices. |
| `get_plugin_params` | read | Read a Joomla plugin's params (its Options screen settings). |
| `install_extension` | write (Super User, restricted) | Install (or upgrade) a Joomla extension from a public https address or a zip already in the site's tmp folder. Only while "Install extensions" is switched on under Options → Restricted tools. |
| `check_extension_uninstall` | read | What uninstalling would do: removal order, module instances, menu items, articles with its shortcode, what can't be removed. |
| `uninstall_extension` | write (Super User, restricted) | Uninstall extensions as Extensions → Manage does, several in a safe order. Only while switched on under Options → Restricted tools, and only with confirm: true. |
| `list_extensions` | read | List installed extensions of any type (component, plugin, module, template, library, package, language, file). |
| `list_plugins` | read | List installed plugins, optionally filtered by group (system, content, authentication, etc.) and enabled state. |
| `set_component_params` | write (Super User) | Change a component's Options; only the keys you pass change. Permissions, Global Configuration (see `set_global_configuration`), MCP for J's own options and Joomla Update's update source are refused, and so is putting new users or guests in a group with administrator rights (com_users). |
| `set_extension_enabled` | write (Super User) | Enable or disable an installed extension by extension_id. Authentication, two-factor and action log plugins are never switched off through MCP. |
| `set_plugin_params` | write (Super User) | Modify a Joomla plugin's params (its Options screen settings). Authentication, two-factor and action log plugins are refused. |
| `discover_extensions` | write | Extensions → Discover: extensions whose files are on the server but aren't installed; refresh: true scans again. |
| `install_discovered_extensions` | write (Super User, restricted) | Install discovered extensions, with their own install scripts. Only while "Install extensions" is switched on. |
| `list_installer_warnings` | read | Extensions → Warnings: PHP settings that stop extensions installing. |

### MCP for J's own settings (2)

| Tool | Access | What it does |
|---|---|---|
| `get_mcp_for_j_options` | read (Configure ACL & Options on MCP for J) | The MCP for J settings an AI app may change, with current value, default and allowed values. |
| `set_mcp_for_j_options` | write (Configure ACL & Options on MCP for J) | Change only these: the tool list size per AI app, how uploaded photos are processed and the largest upload, the catalog cache, the Dashboard's hover-to-reveal delays. Some only in the safer direction (EXIF/GPS removal only on, hover-to-reveal at least 1 second, ChatGPT only Automatic or Compact). Any other setting is refused, nothing is partly saved, and every change is written to the Logs. |

### Update sites (7)

| Tool | Access | What it does |
|---|---|---|
| `list_update_sites` | read | System → Update Sites with each site's extensions and their own state; warns about feeds still checked for a disabled or removed extension. Download keys are never shown. |
| `check_update_site_health` | read | Fetch the feeds and name the ones Joomla can't read (no answer, HTTP error, empty, bad XML, stray elements that break Find Updates for the whole site). |
| `find_extension_updates` | read | Check for Updates now (`check_for_updates` reads the last fetch). |
| `set_update_site_download_key` | write | Set or clear a paid extension's download key. |
| `set_update_site_enabled` | write (restricted) | Enable or disable update sites. Only while switched on under Options → Restricted tools. |
| `delete_update_sites` | write (restricted) | Delete update sites (not Joomla's own), with confirm: true. |
| `rebuild_update_sites` | write (Super User, restricted) | Rebuild, with confirm: true; lists the disabled sites that came back enabled. |

### Global Configuration (2)

| Tool | Access | What it does |
|---|---|---|
| `get_global_configuration` | read (Super User) | System → Global Configuration by tab; passwords and the database connection show only whether they are set. |
| `set_global_configuration` | write (Super User, restricted) | Change settings as the Global Configuration screen saves them, each checked by its own field; before and after. Never the database connection, folder paths, Permissions or Text Filters. |

### Multilingual associations (3)

| Tool | Access | What it does |
|---|---|---|
| `list_associations` | read | For articles, categories, contacts, news feeds, menu items or modules: each item's linked translations and the languages still missing one. |
| `set_associations` | write | Link items as translations of one another (each in its own language, each one you may edit). |
| `delete_associations` | write | Unlink items, or remove links to items that no longer exist (orphans, Configure ACL & Options). |

### Templates (10)

| Tool | Access | What it does |
|---|---|---|
| `get_template_style` | read | Fetch a single template style by id. |
| `list_template_files` | read | Recursively list every file under a Joomla template's media root (media/templates/<client>/<template>/), or, for older-style templates with no media folder, its own templates/<template>/ folder (Super Users only). |
| `list_template_styles` | read | List template styles. |
| `read_template_file` | read | Return the text contents of a file under a Joomla template's media root (media/templates/<client>/<template>/<path>), or its own templates/<template>/ folder (Super Users only). |
| `set_default_template_style` | write | Make a template style the default for its client (site or admin). |
| `update_template_style` | write | Update a template style's params (and optionally its title). |
| `write_template_file` | write | Save contents to a file under a Joomla template's media root (media/templates/<client>/<template>/<path>), or its own templates/<template>/ folder (Super Users only). Never PHP. |
| `create_template_override` | write (Super User) | List what a template can override, or create an override (component view, module, plugin, layout). |
| `copy_template_style` | write | Duplicate a template style, optionally with a new title. |
| `delete_template_style` | write | Delete template styles (never a default one). |

### Languages (11)

| Tool | Access | What it does |
|---|---|---|
| `list_content_languages` | read | List content languages (the records in #__languages used to tag articles, menu items, modules with a language). |
| `list_languages` | read | List installed languages (the language packs in #__extensions). |
| `delete_content_language` | write | Delete content languages (not the default). |
| `delete_language_overrides` | write | Remove language overrides. |
| `install_language_pack` | write (Super User, restricted) | Install or update an accredited language pack from Joomla's language update site. Only while "Install extensions" is switched on. |
| `list_language_overrides` | read | The texts one language overrides, for the site or the administrator. |
| `list_language_packs` | read | The accredited language packs for this Joomla version, and which are installed. |
| `save_content_language` | write | Create or change a content language (tag, URL code, flag, site name). |
| `search_language_strings` | read | Find the constant behind a text, to override it. |
| `set_default_language` | write | Make an installed language the site's or administrator's default. |
| `set_language_override` | write | Override texts (constant to your text), for one client or both. |

### Schema.org / SEO (10)

| Tool | Access | What it does |
|---|---|---|
| `clear_article_schema` | write | Remove the Schema.org row for a content item (sets schemaType=None internally, which Joomla handles by deleting the row). |
| `get_article_schema` | read | Fetch the stored Schema.org data for a content item. |
| `get_schemaorg_site_profile` | read | Read the site-wide Organization/Person profile that plg_system_schemaorg emits on every page. |
| `list_articles_with_schema` | read | List articles with their current Schema.org type assignment. |
| `list_schema_types` | read | List CORE Joomla Schema.org types (Article, BlogPosting, Book, Custom, Event, JobPosting, Organization, Person, Recipe, None) with the ty... |
| `set_article_custom_jsonld` | write | Attach a fully-formed JSON-LD object as Custom schema to a content item. |
| `set_article_custom_jsonld_bulk` | write | Bulk attach Custom JSON-LD to many articles in one call. |
| `set_article_schema` | write | Set/replace the Schema.org data for a content item. |
| `set_schemaorg_site_profile` | write | Set the site-wide Organization/Person profile for plg_system_schemaorg, which renders into every page's JSON-LD <head>. |
| `validate_jsonld` | read | Validate the shape of a JSON-LD object before writing it. |

### System (7)

| Tool | Access | What it does |
|---|---|---|
| `check_for_updates` | read | List extensions with pending updates from the locally cached update sites. |
| `clear_cache` | write | Clear Joomla cache like System → Clear Cache (and with the same permission, Access Administration Interface on Cache): every group in every cache folder, page cache included, or one group. |
| `fetch_rendered_url` | read | Fetch a rendered page from this same Joomla site (same-origin only — no SSRF). Without a Live Site URL (`$live_site` in `configuration.php`), a static file or a page from a server-level cache comes back with its status only (`content_withheld`). |
| `get_joomla_version` | read | Returns the running Joomla version, codename and release/dev statuses, and, for Super Users, the PHP version. |
| `get_site_info` | read | Returns site name, base URL, locale, timezone, SEF flag and basic counts; Super Users also get the mailer-from settings, debug, default editor and cache. |
| `list_scheduled_tasks` | read | List Joomla scheduled tasks (System → Manage → Scheduled Tasks). |
| `get_system_information` | read (Super User) | System Information as its Download as JSON gives it: versions, PHP settings, writable folders, optional PHP info and extensions. |

### Joomla update (5)

| Tool | Access | What it does |
|---|---|---|
| `apply_joomla_update` | write (Super User, restricted) | Apply the currently-available Joomla core update: download the package, extract it, and run the upgrade in sequence. Only while "Install extensions" is switched on, and only from Joomla's official update source (refused while Joomla Update uses a custom URL). |
| `check_database_schema` | read (Extensions: Manage) | The check on System → Maintenance: Database: schema versions, manifest versions and table-structure problems per extension, Joomla CMS first. |
| `check_joomla_update` | read (Super User) | Check whether a Joomla core update is available. |
| `fix_database_schema` | write (Super User) | The Fix button on System → Maintenance: Database, with `confirm=true`; returns the check before and after. |
| `joomla_update_healthcheck` | read (Super User) | Run pre-update health checks before applying a Joomla core update. |

### Admin menu presets (2)

| Tool | Access | What it does |
|---|---|---|
| `get_admin_menu_preset` | read | Read one admin-sidebar preset XML by (component, name). |
| `list_admin_menu_presets` | read | List every admin-sidebar preset XML installed on this site (files under administrator/components/<component>/presets/*.xml). |

## Add-ons

**Browse MCP Add-ons** (Components → MCP for J) lists optional add-ons that give the AI tools for specific third-party extensions: AcyMailing, Akeeba Backup, Akeeba Ticket System, Community Builder, Convert Forms, DPCalendar, J2Commerce, JCE, Maximenu CK, Page Builder CK, VirtueMart and more (63 in mid-December 2026: 27 free, 36 Pro). Each add-on is a separate plugin; install only the ones you need.

- **Free add-ons** install with one click.
- **Pro add-ons**, for commercial third-party extensions, are sold separately at [cybersalt.com](https://www.cybersalt.com/membership-plans). Link your Cybersalt account once on the Dashboard and they install and update from the same screen.

The add-ons are built independently by Cybersalt; you need the third-party extension itself from its own vendor.

**What contacts cybersalt.com, and when:** opening Browse MCP Add-ons fetches the add-on catalog (cached for 24 hours; a copy is bundled for when it can't be reached). If you link a Cybersalt account, the site registers an installation ID with your domain and email address, and re-checks membership about once a day. Updates come through Joomla's normal update server. The core MCP endpoint itself never calls home.

## Activity log

**Components → MCP for J → Logs** records connections, every tool call (which tool, ids, choices and timing), refusals and OAuth sign-in steps, with filters and CSV export. The text an AI app sends to a tool (names, notes, messages, amounts) is not stored, only its length, and of an error only what kind of problem it was ("not found", "needs confirm") and where in the code it came up. A few harmless values are kept because support needs them: the address a package was installed from (without login or query), the name of a plugin or removed extension, and the template file that was changed. A Super User can store the text too, while tracking down a problem: Options → Logging → **Tool call details**. Entries are kept 30 days by default (never more than the newest 20,000). OAuth tokens, codes and client secrets, and arguments named like a password, token or key, are never written to it.

## Diagnostics

**Components → MCP for J → Diagnostics** (2.19.0; Super Users, and groups allowed to Configure ACL & Options on MCP for J) answers "why does the connection keep dropping?". It puts together the activity log, the OAuth token table and the web server's setup: findings in plain words with the fix for each (the Authorization header not reaching PHP, refresh tokens reused, tokens issued for another address of the site, clock drift, sign-ins whose token request never arrived, firewall extensions, logging switched off), every connected app with its token times and renewals, counts for the last 7 days and the newest problems. **Run the checks** sends a made-up test value in the Authorization header to the site's own MCP address and says whether it arrives (the Dashboard's Check connection does the same). **Report for support** is a copyable text with no tokens, passwords or e-mail addresses and with user names shortened. The page only reads.

The header check is answered by the system plugin at `POST /api/index.php/v1/mcp?csmcpforj_selftest=auth-header&nonce=<32 hex>`, with `Authorization: Bearer mcpj_selftest_<nonce>`. The answer holds only yes/no facts about the request's own headers (`received`, `intact`, `via`, `x_joomla_token_received`), never a header value.

Refresh tokens rotate with reuse detection. Since 2.19.0 the same refresh token presented again within 60 seconds of its renewal (two renewals at once, or a retry after a lost answer) is answered again, at most 3 times, while the connection is still alive; any other reuse ends the connection.

## Safety features

- The endpoint tells every AI app to treat tool results as untrusted site data and to ask before changing anything.
- Deletes go to the trash by default, and permanently deleting an article or module requires it to be trashed first. Deleting custom fields and applying a Joomla update need an explicit `confirm`.
- Template file tools are confined to `media/templates/<client>/<template>/`, or, for Super Users only, an older-style template's own `templates/<template>/` folder. They can't write PHP, and only Super Users can change script files.
- `fetch_rendered_url` only fetches pages from the site itself. Without a Live Site URL it returns the content only of pages Joomla itself answers.
- A tool argument containing the request's own token is refused, a common prompt-injection pattern.
- One broken add-on drops only its own tools; the rest of the endpoint keeps working.
- An AI app can change only a short allowlist of MCP for J's own settings (`set_mcp_for_j_options`). Restricted tools, Tool access, read-only mode, permissions, logging, OAuth sign-in, the linked account and the support address are not on it; a setting added later stays off it until someone adds it on purpose.

## Extending: custom tools

The system plugin registers the built-in tools by subscribing to the `onCsMcpRegisterTools` event. Any other plugin can subscribe to the same event and register its own `ToolInterface` implementations. See [packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php](packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php) for the pattern.

```php
public function onCsMcpRegisterTools(\Cybersalt\Component\Csmcpforj\Administrator\MCP\Event\RegisterToolsEvent $event): void
{
    $event->getRegistry()->register(new MyCustomTool($this->getDatabase()));
}
```

`MyCustomTool` should extend `Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool` and implement the abstract `run()` method.

**Writing an add-on? Read [docs/ADDON-DEVELOPMENT.md](docs/ADDON-DEVELOPMENT.md)** first: why it must be a system plugin, unique tool names and categories, declaring the read-only annotations, cheap constructors, the permissions MCP for J checks (and the ones your add-on must check itself), building on your extension's own REST API, and requiring a minimum version.

## Building

```powershell
& .\build.ps1            # test build: pkg_csmcpforj_v{version}_{yyyymmdd}_{hhmm}.zip
& .\build.ps1 -Release   # release build: pkg_csmcpforj_v{version}.zip
```

## Uninstalling

Uninstall the **CS MCP for J** package in System → Manage → Extensions. That removes all four parts, the OAuth and log tables, and the `api/.htaccess` rule. Add-ons are separate extensions and are uninstalled on their own.

## Licensing

GPL-2.0-or-later. See [LICENSE.txt](LICENSE.txt) and [NOTICE.txt](NOTICE.txt).

This extension is a **clean-room** implementation. It does not derive from, copy, or include any code from Nicholas Dionysopoulos's [MCP4Joomla](https://github.com/nikosdion/joomla-mcp-php) (AGPL-3.0). See `BUILD-NOTES.md` for reference provenance.

## Support

[Cybersalt support form](https://www.cybersalt.com/services/support-request-form), the **Support** screen inside the extension, or [GitHub issues](https://github.com/cybersalt/cs-mcp-for-j/issues).
