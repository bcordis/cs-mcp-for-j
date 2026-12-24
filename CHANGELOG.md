# Changelog

## 🔒 Version 2.19.4 (December 24, 2026)

**If you gave groups below Administrator permission to make changes through MCP for J, update now: the tools for menu items, modules, categories, tags and custom fields didn't check Joomla's own permissions.**

### 🔒 Security
- **The tools that change menu items, modules, categories, tags and custom fields now follow Joomla's own permissions** ([#45](https://github.com/cybersalt/cs-mcp-for-j/issues/45)). Each one asks for what the matching Joomla admin screen asks for: the component's Access Administration Interface, then Create, Edit (or Edit Own), Edit State or Delete on the right item, menu or category. Before, MCP for J's own Write permission was enough. Reported again, with a clear test, by Ton van der Helm (MOL4media). Thank you, Ton.
  - Publishing fields (published, ordering, publishing dates) need Edit State, as in Joomla. If you leave them out without having it, a new item is saved unpublished and the answer says so. Asking for a published item is refused with the reason, and nothing is saved.
  - Joomla's hidden root category, root tag and root menu item, and the protected administrator menu "main", can't be changed by any account. A menu item's parent has to be in the same menu, and a custom field's group has to belong to the same kind of item.
  - Linking translations (`set_associations`, `delete_associations`, and the associations of menu items and modules) needs the right to edit every item in the link, and access to that part of the administrator. Articles can still be linked by anyone who may edit them.
  - A home page has to be published: an unpublished menu item can't be made the home page. `home` accepts only 0 and 1.
  - A refusal no longer tells an account without access which ids exist, for articles (deleting them too), contacts and custom field values. The author arguments (`created_by`, `created_user_id`) and the user tools (API tokens, two-factor, editing a user, user notes) check access to Users before they look the user up, so they don't tell which usernames, email addresses or user ids exist. Super Users still read "not found".
- **`update_template_style`:** a user who isn't a Super User can only set params that are on the style's own form, and the values go through that form's filters and checks, so script can't get in through them; a value that isn't a list can't be replaced by one. Tags are taken out of a style's title for everyone, here and in `copy_template_style`, because Joomla prints it as it is on the menu item screen. Assigning a style to menu items also needs Edit State on Templates. The style is now saved through Joomla's table class, so plugins that watch template-style saves see the change.
- **Template styles and files** are listed and read only with access to Templates (Access Administration Interface). Writing a site template's styles, images and fonts needs Edit as well. Joomla itself keeps that for Super Users; scripts and everything in an administrator template stay for Super Users here too.
- **Media:** `move_media` needs access to Media (its own screen, or the right to create or edit articles) as well as Edit, Create to copy, and Delete to replace a file. The check now looks at the name Joomla really writes: `photo.PNG` becomes `photo.png`. `upload_media` needs Edit to replace a file.
- **Tools that read tags, custom fields, field groups and menus show what Joomla would show.** Unpublished or restricted ones are listed only for an account that sees them in the Joomla admin, and so are notes and a field's admin settings. The same goes for the tags in `get_article` and `get_category` and the items in `list_associations`. In `get_site_info`, the mail settings, debug, editor and cache are for Super Users, and each count is for accounts that can open that screen.
- **Lists that come from an admin screen need access to that screen:** `list_extensions` and `check_for_updates` (Extensions), `list_plugins`, `list_user_groups`, `list_component_permissions`, `list_module_types`, `list_menu_item_types`, the administrator menu preset tools and `get_schemaorg_site_profile`. `check_joomla_update` and `joomla_update_healthcheck` are for Super Users, as Joomla Update is. `list_access_levels` names the groups in a level only to accounts with access to Users, `get_joomla_version` gives the PHP version only to Super Users, and `list_module_positions`, `list_languages` and `list_content_languages` leave out what the account couldn't see on the site.
- **`set_custom_field_value` and the Schema.org tools on a contact** check Edit, or Edit Own, on the contact's category, as Joomla does.
- ⚠️ **After the update:** accounts that used these tools with MCP for J's Write permission alone (Managers, for example, have no Modules, Menus or Tags access in a default Joomla) are now refused, with a message that names the permission they need. Super Users are not affected.

### 🐛 Fixed
- **`create_category` and `update_category` on Joomla 5 failed when a plugin raised an error after the save** ([#47](https://github.com/cybersalt/cs-mcp-for-j/issues/47)). Seen with a third-party component's categories ("Error loading menu: api"). The category was stored with an empty path. Now the tools finish the save and return a warning, as they already did on Joomla 6.
- **The text "false" counted as yes.** An AI app that sent `"false"`, `"no"` or `"off"` in quotes for a yes/no argument such as `permanent` or `confirm` got the opposite of what it asked for. They now mean no, and anything that is neither a yes nor a no is refused.
- **The delete tools say what Joomla left alone.** Articles, menu items, modules, categories, tags, contacts, banners, news feeds, redirects and scheduled tasks that are checked out by someone else, or already in the trash, come back as `not_changed`. They used to be reported as trashed. A permanent delete stops before it deletes any when some of the items aren't in the trash, or can't be put there. If Joomla or a plugin stops it later on, the answer names what was deleted and what is still there.
- **On Joomla 6 a delete could say "deleted" for items that were still there**, when one of the ids didn't exist, was sent twice or went together with its parent. The tools now look what is really gone. The Smart Search tools list ids that don't exist as `not_found`.
- **Deleting for good what is already in the trash** needs only Delete, as in Joomla. Redirects, scheduled tasks, contacts, banners and news feeds asked for Edit State too.
- **`null` for an argument counts as left out.** Some AI apps send it for everything they don't want to change. It emptied a menu item's publishing dates and other settings, and `null` for `home` took the site's home page away. Where a tool gives `null` a meaning it still has it: an article's start and finish dates, a permission set to Inherited, and keys inside `params` and the like.
- **`create_article` and `update_article` made a new category** named after the number when `catid` wasn't an existing article category. Now that is refused.
- **The create tools for articles, menu items, categories, tags, custom fields, field groups and user groups return the title as it was stored**, not as it was sent. `create_module` refuses a `client_id` other than 0 and 1.
- **Wrong texts about API tokens and permissions** on the Dashboard, in the Setup Guide, in Options and in the README, in all 17 languages ([#84](https://github.com/cybersalt/cs-mcp-for-j/issues/84)). The token tab has a **Copy** button (no eye icon), and **Reset** is a Yes/No setting that works when the profile is saved. By default Joomla gives only Super Users a token. A group without Web Services Login gets 401, not 403. Switching OAuth sign-in off blocks the connected apps while it is off; it doesn't end their connections.
- **The Dashboard counted a changed setting as an OAuth sign-in problem.** After you switched OAuth sign-in on, it said "1 OAuth sign-in problem(s)" for 24 hours. Changed protection settings and cleared logs no longer count, on the Dashboard and in Diagnostics. The Logs still list them.
- **Moving a menu item to another menu** without naming a parent puts it at the top level there. It used to stay attached to its parent in the old menu.
- **Translations of modules on Joomla 5:** `create_module` and `update_module` say that Joomla 5 has none, where they used to answer as if the link was saved.

## 🔒 Version 2.19.3 (December 23, 2026)

**If you use OAuth sign-in, update now: signing in to connect an AI app skipped Joomla's two-factor step.**

### 🔒 Security
- **Connecting an AI app by signing in now asks for the two-factor code.** Before, the site's login page asked for the username and password only, and the Allow / Deny page came up straight after, also for an account with two-factor authentication. So someone who had such an account's password could connect an app to it without the code. A two-factor set-up that a site demands of a user group was skipped in the same way. This concerns every version since 2.9.0 on sites with **OAuth sign-in** switched on (it is off by default) and accounts that may use MCP for J. Connecting with an API key is not affected.
  - ⚠️ **After the update:** look at the connected apps on the Dashboard (Components → MCP for J) and disconnect any you don't recognise. The update leaves existing connections alone.
  - The **Reset token now** and **Keep it** buttons shown after a password change also wait for the code now.

### 🐛 Fixed
- **AI apps could not find this site's OAuth sign-in on some hosts.** Where the web server refuses an address under `/.well-known/` (DreamHost added a `.well-known/.htaccess` that does this to some sites when it set up free certificates) and runs Joomla as its error page, MCP for J still sent the sign-in details, but the server kept its own 403 Forbidden status, so apps such as claude.ai threw them away and said the server has no sign-in. On DreamHost every site also refused one of the addresses apps try (`/.well-known/oauth-protected-resource/api/index.php/v1/mcp`). These answers now go out as 200 OK. Found and fixed by Brent Cordis ([#80](https://github.com/cybersalt/cs-mcp-for-j/pull/80)). Thank you, Brent.
  - Hosts that reach the site through a firewall that drops the app's connections are a separate matter: nothing reaches Joomla then, and the host has to allow the app's addresses.
- **The login page an AI app sends you to could show no login form** ([#81](https://github.com/cybersalt/cs-mcp-for-j/issues/81)), on sites whose home page layout leaves out the page content. Now the sign-in goes through your Login menu item if there is one, and otherwise shows Joomla's login and two-factor pages without the site's layout around them. The login page also says which site you are logging in to, and why.
- **A firewall could refuse the page after the two-factor code** ([#82](https://github.com/cybersalt/cs-mcp-for-j/issues/82)), because the app's own address was readable in the return address. The sign-in request now waits in the visitor's session for up to 30 minutes, and the return address only names it.

### 🚀 Added
- **A warning when Admin Tools forbids Super User login on the site** ([#83](https://github.com/cybersalt/cs-mcp-for-j/issues/83)). A Super User then gets a bare 403 right after the correct password while connecting an app. The Dashboard, **Check connection**, Diagnostics and the Setup Guide's Troubleshooting say so and what you can do.

### 🎨 Improved
- **Clearer wording in the Setup Guide and Options**, in all 17 languages: buttons and cards are called by the names on the screen, only one way to connect is called the easiest, and the guide no longer suggests pasting the setup prompt into claude.ai or ChatGPT in the browser. That way is for AI apps that can run commands.

## 🔒 Version 2.19.2 (December 22, 2026)

**The Logs no longer keep the text an AI app sends to a tool.**

### 🔒 Security
- **Private text stays out of the Logs.** Components → MCP for J → Logs used to store what an AI app sent to a tool, up to 300 characters per value, and error messages in full. Only values named like a password, token or key were hidden. So a name, a note or a customer's message could be read there by someone who looks after MCP for J but may not see it elsewhere on the site. Now the Logs keep the tool, record ids, choices and yes/no values, the length of any text, and for an error what kind of problem it was and where in the code it came up. The same goes for the names of uploaded files and for requests that aren't valid JSON. This covers every tool, add-ons included, without updating the add-ons.
  - **New setting:** Options → Logging → **Tool call details**. "Without private text" is the default. "Everything, including text" stores text again, for while you track down a problem; only a Super User can change it, and an AI app can't.
  - ⚠️ **After the update:** entries already in the log keep their text until they expire (30 days by default). To remove them now, use **Clear All** on the Logs screen.
  - Record ids and choices are still stored. An add-on can leave out the ones that say something private together.

### 🐛 Fixed
- **The Logs show what `set_mcp_for_j_options` and `set_global_configuration` changed**: which settings, and from which value to which for choices, switches and numbers.

### 🚀 Added
- **For add-on developers:** a tool can name arguments the Logs may keep (`getLoggableArguments()`), must leave out (`getPrivateArguments()`) or may keep the setting names of (`getSettingsArguments()`) ([docs](docs/ADDON-DEVELOPMENT.md)).

## 🔒 Version 2.19.1 (December 22, 2026)

Some AI requests that worked before are now refused, with a message saying why; a Super User can still do each of them in the Joomla admin. Tools follow Joomla's own permissions in more places, and permission, sign-in and logging changes that could open up a site are no longer made through MCP. Creating users and putting them in groups works as before. All of it comes from our own security review. Updating is recommended.

### 🔒 Security
- **Changes that are now made in the Joomla admin only, also when the AI app is connected as a Super User:**
  - **Permissions:** admin rights, Administrator Login, Web Services Login or Access Web Services in Global Configuration, for any group; any right in Global Configuration for Public, Guest, Registered or a group new users or guests get their rights from; admin rights for those groups on any component; and, for any group, admin access or Options (Access Administration Interface, Configure ACL & Options, Configure Options) on the Installer, Templates, Plugins, Joomla Update, Users, Global Configuration, Languages, Modules, Scheduled Tasks, User Actions Log and MCP for J. Who may use MCP for J, or write through it, is also decided there: a tool no longer allows it to any group.
  - ⚠️ If your AI app sets up user groups for you, that is the one to know about: giving Managers Web Services Login, for example, is now done in System → Global Configuration → Permissions.
  - **Users → Options:** putting new users or guests in a group with admin rights, allowing registration while new users would join one, and the two-factor authentication settings.
  - **User groups:** moving Public, Guest, Registered or the group new users join under a group with admin rights. A group with Web Services Login counts as one.
  - **Plugins:** authentication, two-factor authentication and action log plugins are not switched off or uninstalled (nor is a package that contains one), and their options are not changed. The same goes for switching off User Actions Log and changing its options.
- **Tools show what Joomla would show.** Tools that read articles, categories, menu items and modules (and an article's or contact's Schema.org data and custom field values) no longer show unpublished, trashed, expired or restricted items to an account that couldn't see them in Joomla. Accounts still see the articles and contacts they may edit, and accounts that can open the matching admin screen (Administrator Login and Access Administration Interface) see what its list shows them. Super Users see everything, as before. A module's settings, notes and authors' login names are shown only to accounts that see them in the Joomla admin. This is about reading: the tools that change categories, menus, modules, fields and tags still check only MCP for J's own Write permission ([#45](https://github.com/cybersalt/cs-mcp-for-j/issues/45)), so give that only to groups you'd trust with those areas.
- **`set_custom_field_value` needs the right to edit the item** (article, user, contact or category; for anything else, a Super User), and works only for fields the item's edit screen would show that account. Text goes through the field's own Filter, in subform rows too, and URL fields refuse script and data links.
- **Schema.org tools:** changing an item's schema needs the right to edit the item. The site-wide profile needs Access Administration Interface and Edit on Plugins.
- **Templates:** changing a style, the default style or a template file needs Joomla's permissions on Templates (Edit, or Edit State for the default style).
- **`clear_cache`** needs Access Administration Interface on Cache, like System → Clear Cache. Managers don't have it by default.
- **`install_extension` downloads from public https addresses only**, and every address a download is redirected to is checked too. An http:// address, or one with a user name and password in it, is refused. On a site that reaches the web through a proxy, or whose PHP has no curl extension, redirects are followed without that check.
- **Scheduled task and user saves** go through the same field filters as their admin forms, and text is also filtered when an item's form can't be loaded. A username with characters Joomla doesn't allow is refused with a message.
- **`get_private_message`** shows the sender's email address to Super Users only.
- **`get_user`** hides tokens, passwords and keys that other extensions keep in a user's profile; it still says that they are there. PHP Information in `get_system_information` leaves out more values that look like passwords or keys.
- **The check that stops an AI app from passing on its own credentials** now also finds them in names and in encoded text.
- **Logs:** only Super Users can use Clear All, or delete entries about protections and restricted tools, and other entries no longer push those out when the log is full (of the uses of restricted tools, the newest 10,000 stay). More arguments that look like passwords or keys are masked.
- **Media upload links** made for an app that signed in with OAuth stop working when that app is disconnected, and every upload link stops working when its user's API token is reset or switched off.
- **OAuth:** a token that can't be checked because of a database error is refused, and apps that registered but that nobody allowed within 30 days are removed.
- **MCP requests:** at most 10 messages can be sent together in one batch.
- **Support form:** recent log entries are attached only when you tick the box, with email and IP addresses masked.
- **Admin messages** show text from other servers and error messages as plain text.

### 🚀 Added
- **Only MCP for J's own permissions count** (Options, default No). When Yes, only **Use MCP endpoint** and **Write through MCP endpoint** let an account use MCP. Access Administration Interface and Configure ACL & Options on MCP for J no longer do, so a Denied always holds and Administrators need Use and Write granted. Super Users are not affected. On No nothing changes.

### 🐛 Fixed
- **`create_module`** answers with the title as it was saved.
- **Rows for a repeatable field that Joomla's form can't read are kept** (as filtered text) instead of being saved as empty.
- **The description of Install extensions** in the Options now says that it also covers Joomla updates and language packs, in all 17 languages.

## 🚀 Version 2.19.0 (December 22, 2026)

**Restricted tools switch themselves off after a set time, MCP for J's protection settings are hardened for saves through Joomla's web services API, several checks are tightened, connections that sign in with OAuth no longer drop when the app renews twice, and a new Diagnostics page shows why a connection stops working.** The OAuth fix and the Diagnostics page were prompted by Brent Cordis's report that OAuth "breaks or refuses to work at some point". Thank you, Brent.

### 🔒 Security
- **Restricted tools switch themselves off after a set time** ([#79](https://github.com/cybersalt/cs-mcp-for-j/issues/79)). A switch under Options → Restricted tools (Install extensions, Uninstall extensions, Change update sites, Change Global Configuration, Send mass mail) used to stay on until someone remembered to switch it off. Now each one switches itself off after **Switch off automatically after (minutes)**: 60 (1 hour) by default, 0 = never. From then on its tools are refused and the switch is saved as off. Saving the Options again doesn't restart a switch's clock, and an Options page left open while a switch went off can't quietly switch it back on.
  - **Switches that stay on:** tick the ones your site needs on all the time (Send mass mail for scheduled AcyMailing campaigns, say). They never switch themselves off.
  - **You can see it:** the Options screen and the Dashboard list each switch that is on, since when, who switched it on and when it switches itself off.
  - **It's recorded:** the Logs get a line when a switch is switched on (and by whom), when one switches itself off, and when these settings change. The Super Users who receive system emails get an email when a switch goes on, or when the settings change while one is on (**Email Super Users when a switch goes on**, default on).
  - ⚠️ **After the update:** a switch that is already on starts its clock at the first page load, so it switches itself off an hour later unless you tick it under Switches that stay on or set the time to 0.
  - The switches and these settings are changed on the Options screen only; saves through Joomla's web services API keep them as stored.
- **Hardened: MCP for J's protection settings for saves through Joomla's web services API.** A save through Joomla's API keeps every MCP for J setting as stored, except the short list an AI app may change anyway with `set_mcp_for_j_options` (and only to the values that tool accepts); MCP for J's three plugins keep their on/off state, access level and settings; and MCP for J's permissions are changed in the Joomla administrator only. Each attempt is written to the Logs. Nothing changes on the Options screen in the Joomla administrator, and API saves work on a site whose Options haven't been saved since the update. Found in our own security review. As before, give AI apps the API token of an account that isn't a Super User.
- **Security hardening** (from our own security review):
  - Tool saves apply Joomla's own field filters to every field, as the administrator forms do.
  - Tools that use Joomla's per-action permissions also need **Access Administration Interface** on the component, as in the Joomla admin.
  - `apply_joomla_update` and `install_language_pack` work only while **Install extensions** is switched on, and Joomla core updates come from Joomla's official update source only.
  - An API token's text is shown only to its owner or a Super User.
  - Add-on catalog: stricter checks on catalog data and downloads; installing, removing or switching add-ons from the catalog needs a Super User.
  - MCP for J's protection settings and Permissions are changed by Super Users only; other users' attempts are logged.
  - Logs: without **Configure ACL & Options** on MCP for J, users see and delete only their own log rows.
  - Logs: entries from visitors who aren't signed in are capped and removed first when the log is full.
  - Logs: clearing the log, or deleting entries about protections or restricted tools, leaves a line saying who did it.
  - Check connection: on a site without a Live Site URL, users who aren't Super Users can check only a normal public address (no IP address, local name or non-standard port).
  - `set_component_params` leaves Joomla Update's Update Source and Custom URL as they are; change them in System → Update: Joomla → Options.
  - Link fields saved by a tool take normal links only: `javascript:`, `vbscript:` and `data:` links are refused with a message, and nothing is saved.
  - Logs: when a Super User changes a protection setting, the log says who did it, with the old and the new value.
  - Logs: **Clear All** needs **Configure ACL & Options** on MCP for J; the Delete permission alone isn't enough any more.
  - Logs: repeated entries about refused tokens, or refused settings changes, stop after 20 in an hour; the last one says so.
  - Add-on catalog: **Catalog endpoint URL** must be an https address. If yours starts with http://, change it.

### 🐛 Fixed
- **A connection that signed in with OAuth no longer ends when the AI app sends the same renewal twice.** An app gets a new access token every hour or so with its refresh token, and each renewal ends the old refresh token. When the old one came back, MCP for J took it for a stolen token and ended the whole connection. That also happened when the app itself sent the same renewal twice: two renewals at the same moment from the app's servers, or a retry after the first answer was lost on the way (a slow host or a proxy timeout). The app then held only refused tokens, the connection "broke at some point", and the only way back was to sign in again. Now the same refresh token sent again within 60 seconds of its renewal is answered again, at most 3 times, as long as the connection hasn't been ended (disconnected on the Dashboard, a password change, a blocked user). Any later reuse still ends the connection, as before. Each repeat is written to the Logs as a warning, and a refused reuse now says how long after the renewal it came. The spare tokens a repeat leaves behind (access token included) end at the app's next normal renewal, and a renewal never runs at the same moment as a disconnect.
- **An add-on's tools stay when its catalog entry doesn't say which folder the plugin it's for is in.** MCP for J leaves out the tools of an add-on whose extension isn't installed, and such an entry counted as not installed. Now an installed, switched-on plugin of that name is enough.
- **OAuth sign-in also works at the MCP address without `index.php`** (`/api/v1/mcp`), on servers set up to answer there.

### 🚀 Added
- **Components → MCP for J → Diagnostics** (Super Users, and groups allowed to Configure ACL & Options on MCP for J): why a connection to an AI app stops working, on one page. It lists what it found in plain words, with the fix for each: the Authorization header not reaching PHP, a refresh token reused, tokens issued for another address of the site (with or without www, http or https), a clock that's off, sign-ins whose token request never arrived, a firewall extension, the activity log switched off. It shows every connected app with its user, when it signed in, when it was last used, until when its tokens are valid and how often they were renewed, the counts for the last 7 days and the newest sign-in and token problems. **Report for support** is a text to copy into a support request, with no tokens, passwords or e-mail addresses and with user names shortened. Nothing on the page changes anything. The Dashboard links to it under Check connection.
- **Check connection tests the Authorization header.** Both ways of connecting send their credential in the Authorization header (an OAuth access token, or a Joomla API token as a Bearer token), and some hosts drop that header before PHP sees it; then every call looks like one with no credentials. The Dashboard's Check connection, and Run the checks on the Diagnostics page, now send a made-up test value to the MCP address and say whether it arrives unchanged. If it doesn't, Diagnostics gives the `.htaccess` line (or `CGIPassAuth On`) that fixes it on Apache.

## 🔒 Version 2.18.2 (December 22, 2026)

Security release. Updating is recommended.

### 🔒 Security
- **Security hardening of `fetch_rendered_url`.** When the site has a Live Site URL it fetches from that address. When it has none, it always fetches from this server itself, on the standard port of the http or https connection the AI app's request really came in on, so the web server answers with the same site the AI app is connected to. Pages must be inside the site's own folder, server status pages and server tool pages are never fetched, redirects are followed only within the site (at most 3, and between http and https only with a Live Site URL), a redirect away from the site is reported without a private address, and one page fetch runs at a time with a 20-second limit (default 15). Found in our own security review.
  - ⚠️ Without a Live Site URL the page is fetched from this server directly, not through a CDN, load balancer or proxy. So the tool now asks for the Live Site URL on a site behind a proxy on the same server (such as nginx in front of Apache), behind a load balancer or a CDN such as Cloudflare, on a non-standard port, or reached by IP address, and when the fetch fails with a certificate or connection error (common with a Cloudflare Origin CA certificate or Flexible SSL). The Live Site URL is `$live_site` in the site's `configuration.php`, e.g. `public $live_site = 'https://www.example.com';` (Joomla 4 and later have no field for it in Global Configuration). Then the page is fetched through that address, as before. The tool also needs libcurl 7.49 or later and a writable temp folder (Joomla's temp folder, or else the site's `tmp` or `cache` folder).
  - ⚠️ Without a Live Site URL, only pages Joomla itself answers come back with their content. A static file (such as robots.txt) or a page from a server-level cache (such as LiteSpeed Cache or Varnish) comes back with its status only. Set the Live Site URL to read those too.
  - ⚠️ A page whose address starts with the name of a server status page or a server tool is not fetched, and the message names the word: `status` and `ping` (as a whole word at the start of the address), and `munin`, `phppgadmin`, `phpmyadmin`, `phpsysinfo`, `adminer`, `cacti`, `nagios`, `icinga`, `zabbix`, `ganglia`, `mrtg` and `smokeping` (at the start of it). Fetch such a page by its `index.php?option=…` address instead.
- **MCP for J sign-in tokens (OAuth) are now accepted only at the MCP endpoint, as intended, and no longer on other Joomla API addresses.**

### 🐛 Fixed
- **`fetch_rendered_url` reads `extract_jsonld` and `include_html` given as text correctly**: `"false"` used to count as true. A value that isn't true or false is now refused with a clear message.
- **An answer with text that isn't valid UTF-8 no longer comes back empty**; those characters are replaced.

## 🔒 Version 2.18.1 (December 19, 2026)

### 🔒 Security
- **`fetch_rendered_url` only reads pages of this site.** On some server setups it could be pointed at an address or port other than the site, and it followed redirects to any address. Now, when the site has a Live Site URL, it fetches from that address; when it has none, it always fetches from this server itself, on the standard http or https port, so the web server answers with the same site the AI app is connected to. Pages must be inside the site's own folder, server status pages are never fetched, redirects are followed only within the site (at most 3), at most 1.5 MB of a page is read, one fetch runs at a time with a 20-second limit, and a failed fetch no longer reports the address it tried. Found in our own security review. Update when you can.
  - ⚠️ Without a Live Site URL the page is fetched from this server directly, not through a CDN or proxy in front of it. If the tool now says it only fetches on the standard port, or the fetch fails with a certificate or connection error (common behind Cloudflare with an Origin CA certificate or Flexible SSL, or for a container behind a proxy), set the Live Site URL: `$live_site` in the site's `configuration.php` (Joomla has no field for it in Global Configuration). Then the page is fetched through that address, as before.

### 🐛 Fixed
- **`fetch_rendered_url` on a site without a Live Site URL fetched relative paths from `/api/`.** Under Joomla's API application the site root ends in `/api/`, so `"about-us"` was fetched as `/api/about-us` and answered 404. Relative paths now resolve against the site's real root. Full URLs were not affected.
- **`fetch_rendered_url` no longer fails on a page that isn't UTF-8**, or when the 1.5 MB cut falls inside a character; the call used to end with a general error. Characters that aren't valid UTF-8 are replaced.

## 🚀 Version 2.18.0 (December 18, 2026)

### 🚀 Added
- **An AI app can now change a few of MCP for J's own settings, and only the harmless ones** ([#44](https://github.com/cybersalt/cs-mcp-for-j/issues/44)). Two new tools: `get_mcp_for_j_options` shows them with their current values, and `set_mcp_for_j_options` changes them. That means the tool list size for each AI app, how uploaded photos are processed and the largest upload, the add-on catalog cache, and the Dashboard's hover-to-reveal delays. Some only in the safer direction: it can switch EXIF and GPS removal on but not off, it can't make the hover-to-reveal show at once or stay shown, and it can set ChatGPT's tool list only to Automatic or Compact, the two that always fit. Nothing else: Restricted tools, Tool access, read-only mode, permissions, logging, OAuth sign-in, the linked Cybersalt account, SVG uploads and the support address can't be changed or even seen this way, and a setting added in a later version stays out of reach until it is added on purpose. If any value in a request is refused, nothing is saved. Every change is written to the Logs as a warning, with the old and new values. Both tools need the same right as MCP for J's Options screen (Configure ACL & Options, or Super User). Options → MCP server has a note listing what an AI app may change.

### ✨ Changed
- **Setup Guide: Cursor is now Grok Build.** Cursor was renamed Grok Build on 30 November 2026, so the Setup Guide tab is now "Grok Build (formerly Cursor)" and every list of AI apps says Grok Build, in all 17 languages. The desktop app still keeps its connections in `~/.cursor/mcp.json`, so the steps are the same. The tab also shows how to connect the Grok Build terminal (the `grok` command): one `grok mcp add` line, saved in `~/.grok/config.toml`.
- **The Logs warn when ChatGPT gets a tool list too big for it** ([#75](https://github.com/cybersalt/cs-mcp-for-j/issues/75)). With Tool list for ChatGPT on Automatic (the default) this can't happen. If it is set to Full or Lean, or the endpoint URL has `?tools=full` or `?tools=lean`, and the list is bigger than ChatGPT is known to take (about 283 KB), the Logs now get a warning when ChatGPT connects, with the size and what to change. That is the usual reason for ChatGPT's "Couldn't update the app".

### 🐛 Fixed
- **The linked account's download ID stays on MCP for J's update site after an update from the command line.** Joomla rebuilds the package's update site after the install script has run, and that took the download ID back out of the update site's address. MCP for J's system plugin put it back straight away, but a command-line install (`php cli/joomla.php extension:install`) or any other install where that plugin wasn't loaded left it out until the Dashboard was next opened. The install script now puts it back at the end of the install too.

## 🐛 Version 2.17.1 (December 15, 2026)

### ✨ Changed
- **Browse MCP Add-Ons: every add-on for another developer's extension now says plainly that it is independent.** The card reads "An independent add-on, made and supported by Cybersalt. Not an official (developer) product, and not affiliated with or endorsed by (developer)", in all 17 languages, and links to the developer's website in a new tab. Before, only Pro add-ons had the developer's link; free ones have it now too, and the Pro "you'll need that extension" note no longer repeats it. An add-on made in partnership with the developer (the catalog marks it with `target_extension.partner`, currently MCP for StageIt with PHP Web Design) says "Made and supported by Cybersalt, in partnership with (developer)" instead.

### 🐛 Fixed
- **Saving an article or contact through MCP no longer deletes its Schema.org data** ([#78](https://github.com/cybersalt/cs-mcp-for-j/issues/78)). Joomla's System - Schema.org plugin deletes an item's schema (Custom JSON-LD, Article, FAQ, any type) whenever the item is saved without its Schema tab, and that includes saves through the API. The Joomla admin always sends the tab, so it never shows there, but `update_article` sent only the fields you changed, so every call quietly erased the article's schema. `update_contact` and `restore_article_version` did the same. Now every save copies the item's Schema.org row first and, if Joomla removed it, puts it back unchanged: same row, same type, same JSON, byte for byte. Publishing, unpublishing and workflow transitions never touched it. It's the same kind of bug as the tags one fixed in 2.9.0. Found on a client site where seven articles had lost their Custom JSON-LD.
- If you used `update_article`, `update_contact` or `restore_article_version` on an item with Schema.org data before this version, check it with `list_articles_with_schema` and set it again with `set_article_custom_jsonld` or `set_article_schema`.

## 🚀 Version 2.17.0 (December 10, 2026)

**MCP for J now covers almost every part of Joomla's admin: about 120 new tools for Redirects, Contacts, News Feeds, Banners, Scheduled Tasks, Smart Search, Privacy, Workflows, Guided Tours, Languages, Multilingual Associations, Update Sites, Global Configuration and more, a new Restricted tools tab for the risky ones, and a smaller tool list so ChatGPT connects on sites with many add-ons.** Thank you, Laurine Bard, Markus Penn and Dragan Subotic, whose questions led to several of these.

### 🚀 Added
- **Prompts: ready-made conversation starters from add-ons.** MCP for J now supports MCP prompts (`prompts/list` and `prompts/get`). An add-on can offer a guided job, such as "Create a quiz for an article" from the CS Continuous Learning add-on, and AI apps that support prompts show it in their menu (Claude Desktop's "+" menu, Claude Code's slash commands). A prompt only starts the conversation: the work is still done by tools, with all their permission checks. A prompt is offered only when every tool it needs is available to the account, so read-only mode, the categories filter and Tool access hide it too. Add-ons register prompts on the same registry as their tools, and keep working on older versions of MCP for J.
- **ChatGPT connects again on sites with many add-ons: choose how big the tool list is for each AI app** ([#75](https://github.com/cybersalt/cs-mcp-for-j/issues/75)). ChatGPT gives up when the list of tools is very large: with 41 add-ons switched on (1,777 tools) it said "Couldn't update the app", and it reads only the first page of a list, so splitting the list doesn't help. Options → MCP server now has a **Tool list** setting for ChatGPT, for Claude and for every other app:
  - **Full:** every tool with its full description, as before.
  - **Lean:** every tool with shorter descriptions. The app looks up a tool's full description with the new `find_tools`.
  - **Compact:** three tools only. `find_tools` searches this site's tools for the job in hand, `run_read_tool` runs a tool that only reads, and `run_write_tool` runs one that changes the site, so the app still asks before every change. The list stays the same small size however many add-ons you have, and it works with every add-on, old versions included.
  - **Automatic:** the biggest size that fits what the app is known to handle.
  - The defaults are Automatic for ChatGPT and Full for Claude and other apps, so nothing changes for them unless you choose. One connection can also pick its own size with `?tools=full`, `?tools=lean` or `?tools=compact` on the endpoint URL; VS Code (128 tools at most) and Cursor need this on big sites.
  - The size never changes what a user may do: a tool run through `run_read_tool` or `run_write_tool` goes through the same permission checks, read-only mode, categories filter and Tool access as before, and the Logs show the real tool's name. The Logs also show which list each app got when it connected.
  - Found while helping Laurine Bard (Netizis) connect ChatGPT. Thank you, Laurine.
- **Redirects: 7 new tools for Joomla's Redirects component** ([#77](https://github.com/cybersalt/cs-mcp-for-j/issues/77)). An AI app can now see, add, change and remove the redirects in Components → Redirects, and deal with the 404s the System - Redirect plugin collects. Moving content or adding a language version usually needs redirects from the old addresses, and until now that was a job for the Joomla admin. Thank you, Markus Penn, for telling us.
  - `list_redirects` (filter by status or text, only the unhandled 404s, most hits first), `get_redirect`, `get_redirect_status` (is the Redirect plugin on, does it collect 404s, Advanced Mode, counts).
  - `create_redirect` adds one redirect, or up to 500 in one call, each saved or refused on its own. `update_redirect` changes one, or points several collected 404s at the same page. `delete_redirect` trashes or deletes for good. `purge_unpublished_redirects` is the admin's Purge Unpublished.
  - They save through the Redirects component itself, so its own checks apply: no second redirect for the same old address, and old ≠ new. A status code other than 301 is refused unless Advanced Mode is on, because Joomla would quietly send 301 anyway.
  - Joomla's Redirects permissions apply, as in the admin: Access Administration Interface to read, Create, Edit, Edit State and Delete to change.
- **Contacts: 5 new tools for Joomla's Contacts component.** `list_contacts`, `get_contact` (with category, tags and custom field values), `create_contact`, `update_contact` and `delete_contact` cover every field on the contact edit screen, including the Display, Links and Form options. Joomla's permissions apply on the contact's category, as in the admin. A category id that isn't a Contacts category is refused; Joomla itself would have quietly made a new category with that number as its name.
- **News Feeds: 5 new tools** (`list_newsfeeds`, `get_newsfeed`, `create_newsfeed`, `update_newsfeed`, `delete_newsfeed`) for every field on the news feed edit screen: feed URL, number of items, cache time, images, display options, metadata and tags.
- **Banners: 12 new tools** for banners, banner clients and tracks. `list_banners`, `get_banner`, `create_banner`, `update_banner` (including resetting the clicks or impressions count) and `delete_banner`; the same five for clients (`…_banner_client`); `list_banner_tracks` shows impressions and clicks per hour, or summed by day or banner, and `delete_banner_tracks` is the Tracks screen's Delete Tracks.
- **Global Check-in: 2 new tools.** `list_checked_out_items` shows which tables have locked items and, for one table, which rows, who has them and since when (more than the admin screen shows). `checkin_items` checks in whole tables, every table, or single rows.
- **Post-installation Messages: 2 new tools.** `list_postinstall_messages` gives the messages as plain text with their status and whether they still apply; `set_postinstall_message_state` hides, marks read or shows them, hides or resets all of an extension's, and runs a message's action button (Super Users only).
- **User Actions Log: 2 new tools.** `list_action_logs` shows who did what and when, in the same sentences as the admin screen, filtered by user, extension, item, text, IP address or dates, or as CSV. `delete_action_logs` deletes entries by id, older than a number of days, or all of them.
- **Private Messages: 7 new tools** for the connected account's own inbox: list, read (without marking read), send, mark read / unread / trashed, delete, and the inbox settings. As in the admin, nobody can read or change another user's messages.
- **Mail Templates: 4 new tools.** `list_mail_templates` lists every email Joomla and its extensions send, with which languages have their own version; `get_mail_template` shows the default text (translated), the customised version and the {TAGS} it can use; `set_mail_template` writes a language's subject, plain-text or HTML body and sender options; `reset_mail_template` goes back to the default.
- **Scheduled Tasks: 8 new tools, so an AI app can do everything the Scheduled Tasks screens do** (until now it could only list tasks). `list_scheduled_task_types`, `get_scheduled_task`, `create_scheduled_task` and `update_scheduled_task` (with a plain schedule: every N minutes / hours / days / months, a cron pattern, or manual), `delete_scheduled_task`, `run_scheduled_task` (Run Test, with the result), `unlock_scheduled_tasks` and `list_scheduled_task_logs`. Joomla's own Scheduled Tasks permissions apply, `list_scheduled_tasks` included.
- **Smart Search: 11 new tools.** An AI app can now build the search index (`index_smart_search`: index, or purge and rebuild while keeping your search filters), see what is indexed and why something is missing (`get_smart_search_status`, `list_smart_search_index`), hide or remove items from results, manage content maps and search filters, and read what visitors searched for, including searches that found nothing (`list_smart_search_searches`). The index is built the way Joomla's own command-line indexer does it, except that a Smart Search plugin that fails is skipped and named in the answer, and every other content type still gets indexed; in Joomla's own indexer one broken plugin stops the whole index. Thank you, Dragan Subotic, for asking for reindexing.
- **Privacy: 6 new tools** for Users → Privacy: the dashboard and each extension's privacy capabilities (`get_privacy_status`), requests (`list_privacy_requests`, `create_privacy_request`, and `process_privacy_request` to export a person's data as XML, email it to them, remove it, or close the request), and consents (`list_privacy_consents`, `invalidate_privacy_consents`). They work through Joomla's Privacy component and plugins, so the confirmation emails and the action log entries are the same as in the admin, and exporting or removing data still needs the person's confirmation.
- **Workflows: 6 new tools.** See and build workflows, their stages and transitions (`list_workflows`, `get_workflow`, `save_workflow`, `delete_workflow`), see where an article is in its workflow and which transitions it can take (`get_item_workflow`), and move articles along by running a transition (`run_workflow_transition`), which publishes, features or notifies as the transition says. Joomla's workflow permissions apply, including Execute Transition.
- **Guided Tours: 4 new tools.** `list_guided_tours` (Joomla's own tours translated, or one tour with its steps), `save_guided_tour` to build or change a tour or a step (the element it points at, its position, next / redirect / interactive), `duplicate_guided_tour` and `delete_guided_tour`.
- **Languages: 9 new tools, so an AI app can set up a multilingual site from start to finish.** `list_language_packs` and `install_language_pack` (accredited packs from Joomla's language update site, Super Users only), `save_content_language` and `delete_content_language`, and `set_default_language` for the site or the administrator. **Language Overrides** ([#42](https://github.com/cybersalt/cs-mcp-for-j/issues/42)): `search_language_strings` finds the constant behind a text, `set_language_override` replaces texts (for one client or both), `list_language_overrides` and `delete_language_overrides`.
- **Multilingual Associations: 3 new tools for every item type that has translations**: articles, categories, contacts, news feeds, menu items and modules. Until now only articles, categories, menu items and modules could be linked, one item at a time, and contacts and news feeds not at all.
  - `list_associations` is the Multilingual Associations screen: each item in a specific language, the translations linked to it, and the content languages still missing one. `missing_only: true` shows just the gaps.
  - `set_associations` links two or more items as translations of one another, as an edit screen's Associations tab does. Each item must be in the language it is given for, and you must be allowed to edit it.
  - `delete_associations` unlinks items; the other translations stay linked to each other. With `orphans: true` it removes links to items that no longer exist (Delete Orphans).
- **Users: 10 new tools.**
  - **User Notes:** `list_user_notes`, `get_user_note`, `create_user_note`, `update_user_note` and `delete_user_note`, with the note category's permissions as in the admin.
  - **Multi-factor Authentication:** `list_user_mfa_methods` shows which methods users have set up, never their secrets. `reset_user_mfa` turns MFA off for a user who lost their device, as the user's MFA tab does: Super Users only, not for another Super User and not for your own account, and only with `confirm: true`.
  - **Mass Mail Users:** `send_mass_mail` emails every user or a group, through Joomla's own mass mail. It always counts the recipients first and sends only with `confirm: true`. It is a restricted tool, behind a new **Send mass mail** switch.
  - **Access Levels:** `save_access_level` and `delete_access_level`. As in the admin, only a Super User may add or remove a Super User group, and a level still in use is kept, with the tables that use it.
- **Templates: 3 new tools.** `create_template_override` lists what a template can override (component views, modules, plugins, layouts) and creates the override, as the template editor's Create Overrides tab does (Super Users only). `copy_template_style` and `delete_template_style` are the Styles screen's Duplicate and Delete; a default style can't be deleted.
- **`get_system_information`**: System → System Information as its Download as JSON gives it, with the same private values removed: versions, PHP settings, which folders are writable, and optionally PHP Information and the extension list (Super Users only).
- **`move_media`** renames, moves or copies a file or folder in the Media Manager, within one Media folder and with its file-type rules. An existing file is replaced only with `overwrite: true`.
- **After a password change, MCP for J asks whether to reset the account's Joomla API token.** Since 2.16.0 a changed password ends the apps connected with OAuth, but an app connected with the account's Joomla API token kept working, because the token doesn't depend on the password. Now, right after a password is changed on the site or in the admin, the person who changed it sees a notice with **Reset token now** and **Keep it**. It says why the token isn't reset automatically: other tools on the site may use the same token. A new Options switch, **Reset the API token when the password changes** (Options → MCP server, off by default), resets it at once instead, and the notice says so. Both choices are written to the Logs. Nothing is asked when the account has no API token, when Joomla's own "Reset token" box was ticked in the same save, or at the end of "Forgot your password?".
- **Uninstalling extensions, behind a new "Restricted tools" switch** ([#9](https://github.com/cybersalt/cs-mcp-for-j/issues/9), [#10](https://github.com/cybersalt/cs-mcp-for-j/issues/10)).
  - `uninstall_extension` removes extensions the way Extensions → Manage → Uninstall does, with the extension's own uninstall script. It takes several at once (a product such as Smart Slider is a component, a library, a module and plugins) and removes them in a safe order: plugins, modules, templates, components, libraries. Without `confirm: true` it only reports what it would remove. It refuses Joomla's own extensions, MCP for J itself and a default template.
  - `check_extension_uninstall` is the same report on its own, always available: each extension, its module instances (including trashed ones), menu items pointing at it, and articles containing its shortcode.
  - **The new Options → Restricted tools tab** holds tools that can do lasting damage. They work only while a Super User has switched them on there, and only for accounts that may use them (Super Users, or groups given the new **Use restricted tools** permission). An AI app can't switch them on, because MCP for J never changes its own Options, and it can't grant itself the permission. Every use gets its own line in the Logs. Uninstalling is the first restricted tool; switch it on for the job and off afterwards.
- **Update sites: 7 new tools** ([#11](https://github.com/cybersalt/cs-mcp-for-j/issues/11)). Until now an AI app couldn't see System → Update Sites at all.
  - `list_update_sites` lists every update site with the extensions it serves and their own on/off state, its pending updates, and whether a download key is set. The key itself is never shown, and neither is a key inside the feed address. A warning marks a feed that Joomla still checks although its extension is disabled or removed: Joomla fetches those feeds anyway, so a broken feed from an extension switched off long ago can still break Find Updates.
  - `check_update_site_health` fetches the feeds and names the ones Joomla can't read: no answer, an HTTP error, an empty feed, XML that doesn't parse, the wrong root element, or other elements before the first update. That last one stops Find Updates for the whole site with "Attempt to assign property "version" on null".
  - `find_extension_updates` is Check for Updates: it fetches the feeds now. `check_for_updates` still reads only what was fetched last time.
  - `set_update_site_download_key` sets or clears a paid extension's download key, as the Update Site edit screen does.
  - `set_update_site_enabled`, `delete_update_sites` and `rebuild_update_sites` are restricted tools, behind a new **Change update sites** switch. Rebuild lists the sites you had disabled that came back enabled. A rebuild is also why a disabled feed can come back after a Joomla update.
- **Extensions → Discover and Warnings: 3 new tools.** `discover_extensions` lists extensions whose files are on the server but that aren't installed, and can scan for them again. `install_discovered_extensions` installs them, for Super Users, like `install_extension`. `list_installer_warnings` shows the PHP settings that stop extensions installing.
- **Global Configuration** ([#44](https://github.com/cybersalt/cs-mcp-for-j/issues/44)).
  - `get_global_configuration` reads System → Global Configuration, tab by tab, for Super Users. Passwords and the database connection show only whether they are set.
  - `set_global_configuration` changes settings the way the Global Configuration screen saves them. Each value is checked by that screen's own field, and the answer shows each setting before and after.
  - It is a restricted tool, behind a new **Change Global Configuration** switch, off by default. The database connection, folder paths, Permissions and Text Filters can't be changed over MCP. `set_component_params` on `com_config` now points to it.
- **`install_extension` now reports the element of a module or plugin** (it was empty), read the way Joomla reads it from the manifest.
- **An add-on's tools are left out while the extension it is for isn't installed or is switched off.** Add-ons used to list their tools anyway, and the tools could only say so when called: on our test site MCP for VirtueMart listed 48 tools with no VirtueMart there. This works for every Cybersalt add-on already out, with no add-on update, and the Logs say which add-on was left out and why (at most once an hour). Add-ons for templates, and add-ons from other developers, are not checked.

### 🔒 Security
From our own security review before this release.
- **Text and settings sent by an AI app now go through the same checks as Joomla's own edit screens**, including your Text Filters (Global Configuration → Text Filters). This covers articles, categories, modules, custom fields, tags, menu items, contacts, news feeds, banners, user notes, guided tours, private messages and scheduled tasks. Super Users, and groups set to No Filtering, see no change.
- **Permission checks now match Joomla's** for user groups, access levels, Privacy, the User Actions Log, Mail Templates, user notes, contacts, news feeds, banners and associations, so each needs the same permission as its screen in the Joomla admin.
- **Security hardening of Global Configuration changes:** more of the mail and server connection settings can only be changed in the Joomla admin.
- **Private values are hidden in more places:** the Logs, update messages and System Information.
- **Installing extensions is now a restricted tool, behind a new "Install extensions" switch (off by default).** Installing runs the extension's own code on the site, so it now needs a person's go, like the other restricted tools. `install_extension` and `install_discovered_extensions` work only while a Super User has switched it on in Options → Restricted tools. ⚠️ If you install add-ons or extensions from your AI app, switch it on for the job and off afterwards. Browse MCP Add-ons in the Joomla admin is not affected.

### 🐛 Fixed
- **`install_extension` couldn't install extensions whose install script asks Joomla for the install folder** ([#73](https://github.com/cybersalt/cs-mcp-for-j/issues/73)). GDPR 2.30 (JExtensions Store) is one: Joomla rolled the install back with "Install path does not exist" and "Custom install routine failure", while the same zip installed fine in Extensions → Install. The tool now installs the way that screen does, so these extensions install from an AI app too.
- **`install_extension` reported an empty `element` for a component whose manifest has no `<element>`** (GDPR again). It now gives the same `com_…` name Joomla does.
- **`publish_article`, `unpublish_article`, `get_article_version` and `list_article_versions` now refuse arguments they don't have**, as the other article tools do, so a misspelt argument can't pass for one that was used. Read tools no longer start that message with "Nothing was saved."
- **For add-on developers: `refuseUnknownArguments()` failed on a tool that takes no arguments** ([#74](https://github.com/cybersalt/cs-mcp-for-j/issues/74)). Such a tool declares its `properties` as an empty object, and the check stopped with an internal error instead of running. No tool in MCP for J or its add-ons was affected yet.

## 🚀 Version 2.16.0 (December 2, 2026)

**AI apps can now read the custom field values on articles, categories, users and contacts, and changing a password signs out the apps connected with that account.** The missing field values were reported by Richard Sparks, who found that his AI app could set a value but never read one back. Thank you, Richard.

### 🚀 Added
- **New tool `get_custom_field_values`** ([#72](https://github.com/cybersalt/cs-mcp-for-j/issues/72)) reads the custom field values stored on one item in any context: an article, a contact, a user, a category, or another extension's items. `set_custom_field_value` could write a value, but no tool could read one back. For each field it gives the id, name, title, type and group, the stored value (a list for checkboxes and multiple-select lists, nothing when the field shows its default), and the default value. It follows the same rules as the Fields tabs on the edit screen. Only published fields are listed, unless you ask for unpublished ones too. A field assigned to categories is listed when the item is in one of them or below one. Fields whose Access level the account can't view are left out, as in the Joomla admin, and the answer says how many. Super Users see every field. Reading another user's fields needs the same permission as `get_user`.
- **`get_article`, `get_category` and `get_user` now include `custom_fields`**: the same list, so one call shows everything on the item's edit screen. `get_article`'s description already promised "every field on its edit screen", but the custom fields were missing.

### ✨ Improved
- **`get_article_version` now says that custom field values aren't in a saved version.** Joomla's version history keeps only the article's own columns, so a version can't show or bring back field values. The tool points to `get_custom_field_values` for the values now.

### 🔒 Security
- **Changing a user's password now signs out the AI apps connected with that account** ([#71](https://github.com/cybersalt/cs-mcp-for-j/issues/71)). Every way Joomla changes a password (the user form in the admin, Edit Profile on the site, "Forgot your password?", Joomla's API, `update_user` and the `user:reset-password` command) now revokes the account's connected apps, and the Logs say why. Saving a user without changing the password leaves the apps alone, and so does changing another user's password. Blocking or deleting a user still revokes too. Found in our own review.
- **Security hardening of the linked Cybersalt account's values in Options.** Only the Dashboard's Link account and Disconnect change them now; any other attempt leaves them as they were and is written to the Logs. Found in our own review.

### 🔧 Fixed
- **Saving Options no longer drops the account's add-on list and membership details** until the next check with cybersalt.com (the values with no field on the Options screen: which add-ons the account may install, when it was last checked, why access lapsed).

## 🚀 Version 2.15.0 (November 28, 2026)

**Another MCP server on the same site can be found by AI apps again, and accounts below Super User keep working on Joomla 5.4.11 / 6.2.1.** The discovery bug was reported by Dan Hummel (Wesemann New Media), who tracked it down on his own site and offered to test the fix. Thank you, Dan.

### 🔒 Security
- **Security hardening for template files.** Template files that run as script can now be changed only by a Super User, as in Joomla itself; other users with Write can still change a site template's styles, images and fonts. Found in our own review.
- **Who sees and manages the linked Cybersalt account, and the connected AI apps** ([#62](https://github.com/cybersalt/cs-mcp-for-j/issues/62)). Found while connecting ChatGPT on a client site as a second Super User.
  - **The purchase email is shown only to the user who linked the account.** Everyone else sees "Linked by (name) on (date)". It is usually the buyer's or agency's address, not the site's. For links made before this version, which don't record who linked them, Super Users still see it.
  - **Disconnect:** the user who linked it, or any Super User; a Super User who didn't link it is asked to confirm, with the linker's name. Link and Refresh Membership Status stay with Super Users, and admins who can't use them no longer see the buttons.
  - **Connected apps:** every user sees the apps connected with their own account and can revoke them; Super Users see everyone's, and can revoke all of one user's apps at once.
  - **Blocking a user revokes their connected apps for good**, and so does deleting one. Until now a blocked user's apps were only refused while the account stayed blocked, and worked again if it was unblocked. Each revoke is in the Logs.

### 🔧 Fixed
- **Joomla 5.4.11 and 6.2.1 refused AI apps signed in as anyone but a Super User or a manager group** ([#63](https://github.com/cybersalt/cs-mcp-for-j/issues/63)). These Joomla versions added a permission, **Access Web Services**, that every API request needs on the component. Joomla's update gave it to groups with Access Administration Interface, but not to groups you had only allowed Web Services Login and MCP for J's Use MCP endpoint, so their apps got `403` on every call. Now:
  - MCP for J's **Options → Permissions** has Access Web Services, so you can allow it for MCP for J alone (Global Configuration would allow it for every component). Saving MCP for J's Options also no longer drops the value Joomla's update set.
  - Installing or updating MCP for J allows it on MCP for J for every group you allowed Use MCP endpoint or Write through MCP endpoint. A value you set yourself, Allow or Deny, is left alone.
  - An app whose account lacks it gets an error naming the permission and where to allow it, instead of Joomla's bare "not authorised". The OAuth sign-in page refuses such an account up front with the same advice, instead of letting the app connect and then fail, and the Dashboard's permissions card explains it on these Joomla versions.
- **After `apply_joomla_update`, Templates → Updated Files stayed empty** ([#58](https://github.com/cybersalt/cs-mcp-for-j/issues/58)). Joomla's override checker remembers the core files your template overrides copy before an update and compares them afterwards, but it keeps that list in the browser session, which an AI app's two update calls don't share. So a Joomla 5 → 6 update through MCP for J flagged nothing, while the same update in the admin flagged dozens of overrides. The tool now takes that list itself before copying the new files and compares it when it finishes: changed overrides are recorded exactly as after a web update (Templates → the template → Updated Files), and the tool's answer lists them by template. Nothing is recorded when Joomla's "Installer - Override" plugin is switched off, as in the admin.
- **`list_template_files` failed on every folder** ([#57](https://github.com/cybersalt/cs-mcp-for-j/issues/57)) with "path is not a file", with or without `subpath`. It lists folders again; a missing folder or a file still gets a clear error, and the path check still keeps it inside the template.
- **`set_plugin_params` could not shorten a list** ([#64](https://github.com/cybersalt/cs-mcp-for-j/issues/64)). In the default merge mode, a list was merged by position, so setting `allowedUserGroups` from `["8","12"]` to `["8"]` kept `"12"` and still answered `ok`: a group could keep a right that looked removed. A list you pass now replaces the stored list whole; objects are still merged key by key. `changed_keys` now lists only the keys whose value really changed.
- **With OAuth sign-in on, MCP for J answered every OAuth discovery address on the site, not just its own** ([#65](https://github.com/cybersalt/cs-mcp-for-j/issues/65)). Any address under `/.well-known/oauth-authorization-server/`, `/.well-known/openid-configuration/` or `/.well-known/oauth-protected-resource/` got MCP for J's sign-in details, whatever followed. On a site that also runs SP Page Builder 7, whose own MCP connector lives at `/api/index.php/v1/sppagebuilder/mcp`, ChatGPT found MCP for J's sign-in instead of SP Page Builder's and couldn't connect. MCP for J now answers only the three plain addresses and the same three ending in its own `/api/index.php/v1/mcp`, directly under the site's address (or its subfolder). Everything else is left to Joomla and the extension it belongs to. With OAuth sign-in off, the "switched off" answer from 2.11.0 ([#52](https://github.com/cybersalt/cs-mcp-for-j/issues/52)) follows the same rule. claude.ai, ChatGPT and Codex sign in as before.
- **An AI app that still came to MCP for J's sign-in for another server is now told so** ([#65](https://github.com/cybersalt/cs-mcp-for-j/issues/65), RFC 8707). Dan Hummel's log showed ChatGPT sending SP Page Builder's connector to MCP for J's sign-in page, asking for `…/v1/sppagebuilder/mcp` and the scopes `pages:read pages:write`. MCP for J already refused to sign an app in for another address, but only after looking the app up, so an app registered with the other server got "this app is not registered", and token renewals weren't checked at all. Now app registration, sign-in and the token step all refuse a request for another server's address (`invalid_target`) or with only scopes MCP for J doesn't issue (`invalid_scope`). They do it before anything else, and no published app identity is fetched for such a request. When the error can't go back to the app, the sign-in page says the request belongs to another service on the site and gives MCP for J's own connector address (all 17 languages). Each refusal is in the Logs with the address and scopes asked for. Apps that ask for no address and no scope, or that add a standard scope such as `offline_access`, sign in as before.
- **An add-on that failed to load could empty the Options → Tool access list** ([#66](https://github.com/cybersalt/cs-mcp-for-j/issues/66)). When one add-on's tool registration threw, every add-on registered after it was missing from the list of tool areas, so those areas couldn't be given to a group. The MCP endpoint already skipped just the broken add-on; the Options page now does the same. Reported by Brent Cordis (Proclaim), along with the next two. Thank you, Brent.
- **Read tools with a name like `search_…` or `count_…` disappeared in read-only mode** ([#67](https://github.com/cybersalt/cs-mcp-for-j/issues/67)). When a tool doesn't say whether it only reads, MCP for J guesses from the first word of its name, and any word it didn't know counted as a write. Now such a tool counts as read-only when it needs only the Use permission, and a tool that needs Write is never counted as read-only, whatever its name. Among the add-ons, NextBoards' `search_nextboards` now appears in read-only mode and in read-only Tool access rules.
- **A second tool with the same name silently replaced the first** ([#68](https://github.com/cybersalt/cs-mcp-for-j/issues/68)), so an add-on could hide a built-in tool, or another add-on's. The first tool registered keeps the name, the other is left out, and the Logs say which two clashed.
- **`update_menu_item` answered `ok` without saving some params** ([#61](https://github.com/cybersalt/cs-mcp-for-j/issues/61)). A params object sent as `params`, the name `create_menu_item` uses, was ignored, because this tool takes `params_set`, so `show_title` and the other article options stayed as they were. `params` now works the same as `params_set`, an argument the tool doesn't know is refused with "Nothing was saved", and the tool reads the item back after saving and reports any param that didn't keep the value sent.
- **`create_category` reported a failure for a category it had already saved** ([#47](https://github.com/cybersalt/cs-mcp-for-j/issues/47)). When a plugin fails after the category is stored (for example one that builds a front-end link, which can't work inside an AI app's request: "Error loading menu: api"), Joomla kept the category but skipped building its path, so it was left with an empty path while the tool said nothing was created. The tool now finds the saved category, builds its path as Joomla would, and answers with its id and a warning naming the plugin's error. `update_category` does the same when a plugin fails after the save.
- **`clear_cache` left cache behind** ([#46](https://github.com/cybersalt/cs-mcp-for-j/issues/46), [#43](https://github.com/cybersalt/cs-mcp-for-j/issues/43)). With no group it looked in one cache folder only, so the page cache (System - Page Cache) and cached module output could stay while it answered `ok` with an empty list. It now clears the way System → Clear Cache does: every group in every cache folder the site uses (the one set in Global Configuration, `cache/` and `administrator/cache/`) with the site's cache handler, Redis or Memcached included, and then lets page-cache and CDN plugins purge too. The answer lists each group and folder it cleared.

### ✨ Improved
- **Page titles name the vendor, the product and the screen**, for example "Cybersalt MCP for J — Logs", so you know where you are when several Cybersalt extensions are open. All 17 languages.
- **The Logs list can be filtered by every column it shows:** What happened (text), Time taken (over 1, 5 or 30 seconds) and ID, next to the filters it already had.
- **Check connection on the Dashboard keeps the page locked while it runs**, with a message saying what it is doing, and closes by itself when the answers are in. The check can take several seconds, and the button could be clicked again in the meantime.
- **Pro add-on cards in the catalog link to the developer of the extension they need.** The card already said the add-on needs that extension, bought from its developer; now a link to the developer's website follows (opens in a new tab).
- **A guide for add-on developers:** [docs/ADDON-DEVELOPMENT.md](https://github.com/cybersalt/cs-mcp-for-j/blob/main/docs/ADDON-DEVELOPMENT.md). The add-on hook had only a short README section. The guide covers registering tools, names and categories, the read-only annotations, keeping tools cheap to build, the permissions MCP for J checks and the ones an add-on must check itself, building on an extension's own REST API, and requiring a minimum version. Prompted by Brent Cordis's research for a Proclaim add-on.
- **The template file tools work with older-style templates** (from [#58](https://github.com/cybersalt/cs-mcp-for-j/issues/58)). Templates with no `media/templates/` folder, such as Helix-based ones, keep their CSS, JavaScript and images in their own `templates/<name>/` folder, which `list_template_files`, `read_template_file` and `write_template_file` couldn't reach. They now use it when the media folder doesn't exist, or when asked with `location: "template"`. Only Super Users can use that folder, as in Joomla's own template editor, because it holds the template's PHP files; anyone else is told why. Writing allows the same file types as before, never PHP.
- **Support email and support page in Options → Support**, filled in with Cybersalt's. The Support screen sends its messages to that email and links that page, so an agency that supports its own clients can point MCP for J's support at itself. All 17 languages.
- **The Dashboard checks the installed add-ons' files too** ([#70](https://github.com/cybersalt/cs-mcp-for-j/issues/70)). Since 2.10.0 it warns when an update left MCP for J's own files missing, empty or changed. Add-ons built with a file list now get the same check, with one warning per add-on that names it, so you know which one to install again. A tool file left missing or empty takes every tool of that add-on with it, and nothing else says so. Add-ons built before the list existed show nothing.
- **Installing, updating or uninstalling an add-on from the catalog keeps the page locked until it's done**, with a message naming the add-on, so nothing can be clicked twice in the meantime.
- **Light and dark mode:** the titles of the Logs page's notes are readable on a white background as well as in Atum's dark mode, and the catalog's Disable button and the show/hide token buttons are solid instead of outlined, so they no longer fade into Atum's dark background.
- **Install and update messages are Joomla's own messages** instead of a card, and end with links to the Dashboard, the Setup Guide and the Support screen. A setup step that fails is reported in your language. All 17 languages.

## 🚀 Version 2.14.0 (November 21, 2026)

**News editors can work from Claude or ChatGPT: upload photos and PDFs, keep to drafts, and see only the tools their group is allowed.** Asked for by Michel Campaner (Netizis) for a town hall whose staff post news from an AI app. Thank you, Michel.

### 🔒 Security
- **The article tools now follow Joomla's own article permissions** (articles part of [#45](https://github.com/cybersalt/cs-mcp-for-j/issues/45)). Until now they only checked MCP for J's Write permission, so an Editor or Author with MCP write could publish any article and edit any article. Now, as in Joomla's article editor: `create_article` needs Create on the category; `update_article` needs Edit, or Edit Own on your own article, and Create on the new category when you move one; changing the state, Featured or the publish and featured dates needs **Edit State**; trashing needs Edit State and deleting for good needs Delete. Without Edit State, `create_article` still saves the article as an unpublished draft when you leave the publishing fields out; asking for one is refused and nothing is saved, with a message naming the permission. Super Users and Administrators see no change. **If you gave MCP for J's Write permission to a group below Administrator, its members may now get refusals they didn't get before; that is Joomla's own permission for that article.** Other content areas (categories, menus, modules, fields, tags) follow in a later version.

### 🚀 Added
- **Media tools: `list_media`, `upload_media`, `create_media_folder`, `delete_media`** ([#24](https://github.com/cybersalt/cs-mcp-for-j/issues/24)). Upload photos and documents into `images/`, `files/` or any folder the Media Manager offers, and get back the path to put in an article's image fields. Everything goes through Joomla's own Media Manager, so its allowed file types, MIME check, maximum size and SVG check apply, and so do its permissions (Create to upload, Delete to delete). MCP for J also checks that a file named `.jpg` really is an image, keeps uploads inside the Media folders, refuses SVG unless you allow it, and has its own size limit. `delete_media` removes one file or one empty folder; there is no trash in Media.
- **Photos are processed on upload** (Options → Media uploads): turned upright when the phone stored them sideways, scaled down to a longest side you choose (2560 px by default), optionally saved as WebP, and the EXIF data removed: camera details, time and the **GPS position** where the photo was taken. When nothing else changes the picture, the metadata is cut out without re-saving it, so no quality is lost. The answer says what was done to each file.
- **`upload_media` is ready for files attached in ChatGPT.** It tells ChatGPT that its `file` argument is a file (OpenAI's `openai/fileParams`), so ChatGPT can hand over a photo or PDF the user attaches and the site downloads it. OpenAI doesn't yet say whether it does this for connectors added in developer mode, and early reports say it doesn't, so the upload link below is the route that works in every app today. `upload_media` can also take a public https address or the file's bytes (base64).
- **`create_media_upload_link`, for Claude and any other app.** claude.ai, Claude Desktop and Claude mobile can't hand an attached file to a tool, so the AI app gives the user a link instead: they open it, pick the files and press Upload, and the files go through the same checks and processing, as that user. The link works for 30 minutes (Options), only for its folder, and stops working when the user's password changes or they lose permission. The page follows the site's language.
- **Tool access per user group** (Options → Tool access). Limit a group to the tool areas you pick, for example Articles and Media for news editors, so they never see the users, extensions or configuration tools; optionally read-only, and with single extra tools by name. Applies to the tool list and to every call. Super Users are never limited. Add-on areas are listed with the add-on they come from.
- **The explicit publish step: `publish_article` and `unpublish_article`.** The Publish / Unpublish buttons of the Articles list, needing Edit State on each article. If any article is refused, nothing changes. A future Start Publishing date is mentioned in the answer.
- **Version history: `list_article_versions`, `get_article_version`, `restore_article_version`.** See an article's saved versions (who, when, version note), look at one and what differs from now, and bring its content back. A restore brings back the title, text, images and the other content fields, and is saved as a new version, so it can be undone too. State, category, publish dates, access and author are left as they are (the answer lists any that were different), so restoring can't publish anything.

`create_article`, `update_article` and `delete_article` follow the permissions above. Tool count: 98 → 108 built-in.

## 🚀 Version 2.13.0 (November 19, 2026)

**Two Database-screen tools, a warning when an AI app's sign-in is blocked before the token step, and download IDs kept to their own products.**

### 🔒 Security
- **Tool errors no longer show database details or server paths to the AI app.** When a tool hit an error it didn't handle itself, the app was sent the raw message: a database error carried part of the SQL and the site's real table prefix, and a PHP error carried the server's file paths. That text then sat in the AI conversation. Only someone already signed in with a valid token could see it, but it shouldn't leave the site. Now file paths are replaced with `[path]` and the table prefix shows as `#__`. Database errors and PHP internal errors are shown in full only to a Super User; anyone else is told what kind of error it was and that the details are in Components → MCP for Joomla → Logs, where the full error (with where it happened) is now recorded. The same applies to the "Internal error" answer for a request that fails outside a tool. Messages written by MCP for J itself, such as a missing argument, are unchanged. Found in our own review of the add-ons; about 180 add-on tools relied on this part of core.
- **Download IDs only go to cybersalt.com.** The check that decides whether a download is a cybersalt.com download, and so gets your download ID, is stricter: an address could be written so that it passed the check while the download went to a different host. Found in our own security review before this release. Update when you can.
- **The same rule for errors that tools catch themselves.** Seven core tools (`get_admin_menu_preset`, `check_joomla_update`, `apply_joomla_update`, `install_extension`, `fetch_rendered_url`, `create_user` and `joomla_update_healthcheck`, plus one line in `set_article_custom_jsonld_bulk`) passed a caught error's raw text back. They now follow the rule above.

### 🚀 Added
- **`check_database_schema` and `fix_database_schema`: System → Maintenance: Database as two tools** ([#48](https://github.com/cybersalt/cs-mcp-for-j/issues/48)). Every Joomla upgrade, and most extension upgrades, ends with "check the Database screen and press Fix if anything is listed", which so far meant opening the admin. `check_database_schema` (read-only, needs Extensions: Manage like the screen itself) lists for each extension, Joomla CMS first, the schema version against the newest SQL update file, the manifest version against the installed XML, and any table-structure problems, with Joomla's own messages. `fix_database_schema` does what the Fix button does and returns the check before and after; it is Super User only, needs `confirm=true`, and can be limited to chosen extensions with `extension_ids`. Both use Joomla's own Database model, so they say exactly what the screen says, on Joomla 5.4 and 6.
- **The Logs page and the Dashboard say when an app was allowed but never came back for its token** ([#60](https://github.com/cybersalt/cs-mcp-for-j/issues/60)). After you click Allow, the app's own servers ask the site for a token, and MCP for J logs every token request, even refused ones. When an Allow is not followed by any token request within 10 minutes, something in front of MCP for J stopped it: a host firewall, a Joomla firewall that runs first, or the app. The warning names the app, who allowed it and when, says where to look (the host's firewall, RSFirewall's System Logs, Admin Tools' Blocked Requests Log, the raw access log for `csmcpforj_oauth=token`), names the Joomla firewalls switched on, and gives ChatGPT's token user agent for allow-listing. The Logs row gets a "No token request followed" badge. Only the newest sign-in per app counts, so the warning goes away once the app connects.
- **The Setup Guide's ChatGPT tab says what to do when new tools don't show up.** After an MCP for J add-on is installed or updated, ChatGPT keeps the tool list it already had: refresh the server's tool list under Plugins and start a new chat, because a chat that was already open keeps the old list. Thanks to the customer who reported it.

### 🔧 Fixed
- **The RSFirewall advice didn't say which kind of exception to add** ([#59](https://github.com/cybersalt/cs-mcp-for-j/issues/59)). RSFirewall has User Agent, URL and Component exceptions, and a user who added `csmcpforj_oauth` as a User Agent exception still had the ChatGPT sign-in blocked. The Dashboard's firewall card, the Troubleshooting card and the Setup Guide now say: two exceptions with Exception type **URL** and Use regular expressions **Yes**, Match `csmcpforj_oauth` and `api\/index\.php\/v1\/mcp`. "Yes" matters for the first one too: without it RSFirewall compares the whole address. All 17 languages updated.
- **MCP for J put its download ID on other Cybersalt products' updates** ([#49](https://github.com/cybersalt/cs-mcp-for-j/issues/49)). Release Manager, Hosting Bridge, the 0-9 and A-Z Menu, Auto Gallery and Video Schema each link their own cybersalt.com account and put their own download ID on their own update site. MCP for J overwrote it with its own on every Dashboard visit and every install, so when MCP for J was linked to a different account (an agency's own, say, and the client's for the other product), that product's update checks and downloads went out under the wrong account and were refused, depending on which screen was opened last. MCP for J now stamps only its own update sites and its add-ons', and removes its ID from any other product's update site where an earlier version put it. A download of another Cybersalt product that arrives without an ID (mySites.guru and other remote managers download the bare address) now gets that product's own ID from its update site, not MCP for J's.

## 🚀 Version 2.12.0 (November 6, 2026)

**ChatGPT can connect again, and MCP for J now comes in 17 languages.** The fix for sites on 2.11.0 that ChatGPT refused, plus Swedish from Stefan Gagner and 15 more translations.

### 🌍 Added
- **Swedish (sv-SE) translation**, bundled for the component and the system, web services and OAuth authentication plugins (710 strings). Thank you to Stefan Gagner (CMS Universal / Svensk Joomla), who translated it, reviewed it on a live site and spotted the two English strings below. The same pack is also on [SvenskJoomla](https://svenskjoomla.se/oversattningar/ovriga/download/21-ovriga/127-mcp-for-j-svenska.html).
- **The OAuth sign-in pages follow the site's language.** The Allow / Deny page and the sign-in error pages that people see when they connect an AI app had their English written into the code. They now come from the component's site language file (24 strings), so every translation covers them. The Swedish file includes them; Stefan, please check them. A site whose language has no file shows English.
- **15 more languages:** Dutch (nl-NL), German (de-DE), Spanish (es-ES), French (fr-FR), Italian (it-IT), Brazilian Portuguese (pt-BR), Russian (ru-RU), Polish (pl-PL), Japanese (ja-JP), Simplified Chinese (zh-CN), Turkish (tr-TR), Greek (el-GR), Czech (cs-CZ), Norwegian Bokmål (nb-NO) and Norwegian Nynorsk (nn-NO). Each covers all 734 strings, including the OAuth sign-in pages, and uses the same labels as that language's official Joomla pack (Nynorsk has none, so it follows the Bokmål pack's terms). These were translated with AI and haven't been reviewed by native speakers yet, so corrections are very welcome.

### 🔧 Fixed
- **ChatGPT couldn't connect to sites on 2.11.0** ([#56](https://github.com/cybersalt/cs-mcp-for-j/issues/56)). Because 2.11.0 advertises published identities, ChatGPT signs in with its own (`https://chatgpt.com/oauth/client.json`). That document prefers `private_key_jwt`, which MCP for J doesn't support, so the sign-in page refused it. ChatGPT's document also lists `none` among the methods it supports, and a published identity that does is now accepted as a public app, protected by PKCE and its own redirect addresses like every other public app. A published identity that only offers `private_key_jwt` is still refused. The sign-in page no longer tells people to choose an option their app may not have. If an app sends a signed client assertion anyway, it's ignored and the Logs say so.
- **The Dashboard's quick start said Administrators and Managers work immediately.** Only Super Users do: every other group first needs Joomla's **Web Services Login** permission, and Managers and other groups also need Use / Write in MCP for J's Options → Permissions. The text now says so, matching the Permissions card and the manual.
- **`update_article` said it had saved fields it ignored** ([#50](https://github.com/cybersalt/cs-mcp-for-j/issues/50)). Sending `introtext` or `fulltext`, the names `get_article` returns, came back `ok: true` with those names in `fields_changed`, and the body hadn't changed. An argument the tool doesn't have is now refused with an error that points to `articletext`, and nothing is saved. `update_user` had the same fault and gets the same fix.
- **`create_user` reported failure for a user it had created** ([#55](https://github.com/cybersalt/cs-mcp-for-j/issues/55)). On a site with Kunena, its user plugin throws an error under the API after the account is saved, so a retry hit "username in use". The tool now returns the new user, with the plugin's error in `post_save_warning`.
- **An Options description used backslash-escaped quote marks** (`CONFIG_PRO_STATUS_DESC`), which not every INI reader accepts. It now uses `&quot;`, as the Swedish file does.

## 🚀 Version 2.11.0 (November 2, 2026)

**Connecting claude.ai and ChatGPT, made findable.** From Michel Campaner (Netizis), who spent hours connecting claude.ai to his agency's Joomla sites, wrote up every snag and tested the fixes. Thank you, Michel. Thanks also to Stefan Gagner, who tracked down the two OAuth bugs below and sent the fixes.

### 🚀 Added
- **claude.ai's "Use Claude's published identity" now works** ([#53](https://github.com/cybersalt/cs-mcp-for-j/issues/53)). OAuth sign-in supports Client ID Metadata Documents: an app whose client ID is an https URL is read from that URL, checked and remembered, with no registration step. The site advertises it only when PHP's curl extension is available. The fetch refuses private and reserved addresses, doesn't follow redirects, and is size-, time- and rate-limited. The consent screen names the host the identity was published on, and warns when the approval goes to a program on the same computer.
- **Desktop apps can sign in on any local port.** A loopback redirect address (`http://localhost/…`, `http://127.0.0.1/…`) now matches whatever port the app listens on that session, as Claude Code's published identity needs.
- **Check connection** on the Dashboard ([#2](https://github.com/cybersalt/cs-mcp-for-j/issues/2)): the web server asks its own public address what an AI app asks (the MCP endpoint, the sign-in details, the sign-in endpoints) and says which answers didn't come from MCP for J, including redirects and firewall pages.
- **Firewall warning** ([#2](https://github.com/cybersalt/cs-mcp-for-j/issues/2)): when RSFirewall, Admin Tools or Securitycheck is switched on, the Dashboard says so and gives the exceptions. For RSFirewall: `csmcpforj_oauth`, and `api\/index\.php\/v1\/mcp` as a regular expression.
- **Route 66 and Cloudflare.** Route 66 (an SEO extension) can answer the sign-in addresses with the home page, so the app can't register and says nothing useful. When it's switched on, the Dashboard's Firewall card says so and what to exclude. When Check connection gets an unexpected answer through Cloudflare, it says the site is behind Cloudflare. The Setup Guide gives the Cloudflare fix: a WAF custom rule that skips Browser Integrity Check and Security Level for the MCP and sign-in addresses (Bot Fight Mode can't be skipped, so it has to be off).
- **claude.ai checklist** in the Setup Guide's Troubleshooting ([#54](https://github.com/cybersalt/cs-mcp-for-j/issues/54)), linked from the Dashboard: exact address with no redirect, OAuth switched on, which client option to pick, no request headers, firewalls (claude.ai connects from `160.79.104.0/21`), blocked accounts or a pending password reset, and the Logs.
- **Troubleshooting grouped by app.** The Setup Guide's Troubleshooting now has three groups with jump buttons: apps that connect by logging in (claude.ai, ChatGPT), Claude Desktop with a config file, and error messages that can turn up in any app. The Dashboard's Troubleshooting card puts claude.ai first and links to the full list.

### 🔧 Fixed
- **Apps that signed in with OAuth were refused on every MCP call** with `401 Forbidden` when the user's activation field held something, such as the `0` older accounts often have ([#40](https://github.com/cybersalt/cs-mcp-for-j/issues/40)). 2.10.0 stopped checking that field when the token is issued, but the API-authentication plugin still checked it on each call, so the app got a token and then couldn't use it. The plugin now follows Joomla's own login rule as well: a blocked account or one set to Require Password Reset is refused, and the activation field is not checked. Nothing on the site needs changing. Reported by Michel Campaner and Stefan Gagner.
- **A PHP notice could break the OAuth replies** when the site shows PHP errors. Four database queries passed a function's result where PHP expects a variable, so "Only variables should be passed by reference" was printed in front of the JSON (app registration, the code exchange, refresh and sign-out). ChatGPT then says it is "Unable to register an OAuth client". Found and fixed by Stefan Gagner.
- **"Open Options to switch it on" opened Global Configuration** instead of MCP for J's Options ([#51](https://github.com/cybersalt/cs-mcp-for-j/issues/51)). The link was HTML-encoded twice, so Joomla only saw `option=com_config`. The Dashboard, Setup Guide and Browse MCP Add-Ons links now open MCP for J's Options on the right tab (OAuth sign-in, Permissions or Catalog) and return to the page they came from.
- **With OAuth sign-in switched off, the sign-in addresses answered with the site's HTML 404 page**, and claude.ai only said it "cannot register" ([#52](https://github.com/cybersalt/cs-mcp-for-j/issues/52)). `/.well-known/oauth-protected-resource` and the `csmcpforj_oauth` endpoints now answer `{"error":"oauth_disabled"}` with a description, and the sign-in page says in words that signing in is switched off. Each refused attempt is logged (`oauth.disabled`), and the Dashboard shows a notice when an app has tried in the last 24 hours. The generic `oauth-authorization-server` and `openid-configuration` documents are still left to Joomla while OAuth is off, in case another extension answers them.
- **The Dashboard shows the sign-in status in both states.** Switched off, it now also checks whether apps could reach the sign-in address once it's switched on (URL rewriting).
- **The browser tab showed `&mdash;`** in the Setup Guide, Support and Logs page titles.

### 🔒 Security
- **A crafted sign-in link could send the authorization code to another site.** A redirect address such as `http://evil.com\@localhost/callback` reads as `localhost` to some PHP versions and as `evil.com` to a browser. With this version's any-port matching for local addresses it would have passed for any app registered with a plain `http://localhost/…` address; released versions were exposed only through an app registered with such an address itself. Redirect addresses with a backslash, spaces, control characters or a user name are now refused when an app registers, in a published identity and at sign-in. Found in the release security review.
- **Published identities are fetched from public addresses only.** The check now also refuses shared, benchmark and other non-global ranges, and IPv6 prefixes that carry an IPv4 address (NAT64, 6to4, site-local).
- **An app can't send a published identity's stored key as its client ID**, which would have skipped the age and redirect checks on the cached copy.

## 🚀 Version 2.10.0 (October 28, 2026)

**Everything on Joomla 6.2's edit screens, through MCP.** A review of every create, update and get tool against Joomla 6.2.0's own forms and tables, after Susan found `update_article` had no author field. Where a field is an options blob (images, links, Options tab, metadata, params), you pass only the keys you want to change; they are merged onto what's stored, and `null` removes a key. Leaving an argument out still changes nothing. Dates are UTC, in the same format the get tools return.

### 🚀 Added — articles
- **`update_article` and `create_article` can set the intro and full-text images**, including Joomla 6.2's new image class (`imgclass_intro` / `imgclass_fulltext`) alongside the figure class, alt text, the "No description" box and captions ([#24](https://github.com/cybersalt/cs-mcp-for-j/issues/24)).
- **Also settable:** Links A–C (`urls`), the Options tab (`attribs`), robots / author / rights (`metadata`), the note, a version note, and the created, publish and featured dates. `get_article` returns all of them.

### 🚀 Added — categories and tags
- **`create_category` / `update_category`:** note, created by and created date, archived and trashed status, tags on create, a version note, the Options (layout, image, image alt text, workflow) and the meta author and robots.
- **`create_tag` / `update_tag`:** meta description and keywords, note, created by, created-by alias, archived and trashed status, the Images tab, layout and link class, meta author and robots, and a version note.
- **`get_category` and `get_tag` return options, images and metadata as objects**, in the shape the update tools take (they used to be JSON text).

### 🚀 Added — menu items and modules
- **`create_menu_item` / `update_menu_item`:** the Link Type options (Display in Menu, image, icon and link class, rel), publish up and down, ordering, alias targets (`alias_target`), language associations, and any component view option through `params` / `params_set`, such as Joomla 6.2's new `show_subcat_image`. `create_menu_item` can now set params at all.
- **`create_module` / `update_module`:** publish up and down, ordering, trash and associations; `params` on update is merged instead of replaced. `get_module` returns the menu assignment in the form `update_module` accepts.

### 🚀 Added — users and groups
- **`create_user` / `update_user` can set every user setting on Joomla 6.2's user screen:** backend template, admin and site language, editor, time zone, colour scheme, guided-tour autostart and the four accessibility options. `get_user` returns them, plus whether the account is activated and which multi-factor methods are set up (never their secrets).
- **Passwords set through MCP must meet the site's Password Options**, and changing another user's password or email is checked against the target account.

### 🚀 Added — custom fields, field groups and template styles
- **Custom fields and field groups can be set up fully:** the Options tab (`params`: placeholder, CSS classes, display position, label, layout, Smart Search), note, ordering, "only use in subform", name (update), created by and created date, archived and trashed states.
- **`set_custom_field_value` handles multi-value fields:** pass `values` (an array) for checkboxes and multi-select lists.
- **`update_template_style` can set the default per language** (`home` as a language code) **and the Menu Assignment** (`assigned_menu_item_ids`).

### 🚀 Added — component Options
- **New `get_component_params`** (read; needs the right to open that component's Options screen, because Options can hold API keys and other secrets): any component's Options (the settings behind the Options button, such as Articles, Contacts or Users), with every declared option's label, default and choices, and which ones have never been saved. This makes Joomla 6.2's new "Subcategories Image" (`show_subcat_image`) option visible.
- **New `set_component_params`** (write, Super User only): changes component Options by merging. Joomla's settings cache is cleared so the change shows at once. Permissions, Global Configuration and MCP for J's own options are refused.

### 🚀 Added — installation check
- **The Dashboard warns when an update didn't finish.** Joomla doesn't roll back a failed update, so a site can be left with some files missing or empty and nothing to say so. Every package now carries a list of its files with their sizes and checksums. The Dashboard checks all four parts of MCP for J against that list. If anything is missing or 0 bytes, a red alert names the files and says to install the same package again. Changed files get a yellow alert. Reported by Bjørn Ove Bremnes: Imunify360 Proactive Defense blocked one file copy during an update and left `LogsModel.php` empty. The alert mentions Imunify so site owners know where to look.

### 🚀 Added — language links, item permissions, module display options and profile fields
- **Articles and categories can have language associations** (`associations`: `{"fr-FR": 123}`), like menu items and modules already could. Only when the site has Item Associations switched on. Each linked item must be in the language given, and you must be allowed to edit it. `get_article` and `get_category` return them.
- **New `set_item_permission`:** the Permissions tab of one article, category, module, custom field or field group. Call it without a permission to see the current rules and which permissions that item has. It needs "Configure ACL & Options" on the item's component, the same as the tab in the Joomla admin.
- **`create_module` / `update_module` have named options for the Advanced tab:** `layout`, `moduleclass_sfx`, `module_tag`, `header_tag`, `header_class`, `bootstrap_size` and `style`, with the allowed values listed. `params` still works for everything else.
- **User accounts include the User - Profile plugin's fields** (address, phone, website, date of birth and so on) when that plugin is switched on: `get_user` returns them and `create_user` / `update_user` take `profile`.

### 🔒 Security — MCP for J follows Joomla's permissions
In these areas MCP for J now checks the same Joomla permissions as the admin screens before it acts, instead of relying on its own write permission alone.
- **User accounts:** creating, editing and deleting users and user groups needs the matching right on Users (Create, Edit, Delete). Blocking or unblocking someone needs Edit State. Only a Super User can change a Super User's account, and you can't change your own groups unless you're a Super User. Listing users, or reading someone else's account, needs access to the Users screen. Your own account is always readable.
- **Another user's API token:** turning it on, resetting or revoking it needs Edit on Users.
- **Fixed: the check on acting for another user always failed for anyone except Super Users.** It read a database column Joomla 4 and later don't have. It now uses Joomla's own rule: only a Super User may act on a Super User.
- **Changing the author** ("Created by") of an article, category, custom field or field group needs access to the Users screen, as in Joomla. Joomla ignores the change otherwise; MCP for J now says why.
- **Assigning a template style to menu items** needs Edit on Menus, as in Joomla.
- **`set_custom_field_value` respects a field's "Edit Custom Field Value" permission.**
- **`get_plugin_params` needs Edit on Plugins** (or a Super User). Plugin settings often hold secrets such as API keys and mail passwords, and any account with MCP for J's basic permission could read them.
- **`set_plugin_params` refuses MCP for J's own plugins**, as `set_component_params` already refused MCP for J's options, because changing them could loosen the limits on what the AI can do. Trying to change Global Configuration explains that it is only for Super Users, and only once allowed in MCP for J's Safety Vault, which is coming in a later version.

### 📝 Changed
- **`set_component_params` saves the way Joomla's Options screen does**, so other extensions are told about the save (`onExtensionBeforeSave` / `onExtensionAfterSave`) and can stop it, as in the admin.
- **Clearing a custom field value** (`value: ""`) now removes the stored value, as Joomla does, so the field falls back to its default. It used to store an empty value.
- **Removing a choice from a drop-down, checkbox or radio field** with `update_custom_field` now also removes that choice from the items that had it picked, as Joomla's admin does.
- **New article categories start on the site's default workflow** ("Use default"), as in the admin. Before, they followed the parent category's workflow.
- **The menu tools no longer set `meta_keywords` or `secure`.** Neither is on Joomla 6's menu item screen. `secure` could quietly force a menu link to plain http. Removing a stored value still works.
- **Some get tools return options as objects instead of JSON text** (`get_category`, `get_tag` and `get_user` params), module menu assignments as numbers, and template style `home` / `parent` correctly. Scripts that read the old format need a small change. AI apps don't.

### 🐛 Fixed
- **`update_article` with `featured` wiped an already-featured article's Start / Finish Featured dates.** They are kept unless you pass `featured_up` / `featured_down`.
- **`update_menu_item` could not edit the site's home page item at all**, not even its title ("cannot unset default").
- **Robots values written by the menu tools didn't match Joomla's** (`index,follow` instead of `index, follow`), so the admin dropped them on its next save. The old spelling is still accepted and corrected.
- **Creating a top-level menu item whose alias was already used in another menu crashed** instead of explaining the clash; alias, parent and language changes on update are now checked too.
- **Alias-type menu items were created without a target.**
- **`set_default_template_style` wiped the per-language defaults on multilingual sites**, and accepted a disabled template. `get_template_style` reported a per-language default as 0 and a child template's parent as 0.
- **`set_custom_field_value` overwrote every stored value with the same one** on items that had several, and inserted a stray row for a field id that doesn't exist.
- **`create_user` could report an existing account as newly created** when the username was taken.
- **`update_user_group` reported refused saves as successful** and could move a group under its own child.
- **`apply_joomla_update` reported success without installing anything.** It downloaded the package and then skipped the step that unpacks it over the site (in Joomla's web updater that step runs in the browser), so the site stayed on its old version while the tool said `ok`. It now runs the same steps as Joomla's own command-line updater: the database-structure check, the Backward Compatibility plugin check for a major upgrade (Joomla 5 → 6 needs "Behaviour - Backward Compatibility" off and "Backward Compatibility 6" on), the package checksum, unpack and copy over the site. **It now takes two calls**: the first copies the files and answers `done: false`, and the second, in a fresh request, finishes the upgrade (database changes, removing old files), as Joomla's web updater does. Finishing in the same request broke a Joomla 5 → 6 upgrade halfway in testing. Only the second call reports success, after reading the new version back from `libraries/src/Version.php` and the database. A call made while the new files are on disk but the database still has the old version always finishes that upgrade, so an update interrupted between the two steps can be completed. New optional `target_version` argument: the tool refuses if Joomla would install a different version.
- **Catalog → Install refused people who bought a single Pro add-on.** The Catalog showed them an Install button for the add-on they own, but clicking it said "Link your Cybersalt Extensions account" although the site was linked, because the install step still asked for an All-Access membership. It now installs any Pro add-on the linked account owns, bought on its own or through All-Access, and checks with cybersalt.com once before refusing, in case the purchase is newer than this site's last check. When it does refuse, it says which case applies: the site isn't linked, or the add-on isn't on the linked account (with the address, in case it was bought with a different one).
- **An update that can't overwrite its own files now stops before changing anything, and names them.** If the web server can't write to one of MCP for J's existing files (wrong owner or read-only permissions), Joomla used to fail partway with only "Copy file failed" and leave a mix of old and new files. The package now checks first and lists up to five of those files, so the host knows what to fix.
- **`set_extension_enabled` refused to disable ordinary core plugins** such as System - Schema.org ([#37](https://github.com/cybersalt/cs-mcp-for-j/issues/37)). It treated "locked" as "protected", but locked only means an extension can't be uninstalled, and since Joomla 5 nearly every core extension is locked. It now follows Joomla's own rules: protected extensions are refused, and so are templates with a default style or child templates. MCP for J itself, the API token plugins and the Joomla login plugins are never disabled through MCP, because that would cut off the connection or the admin login. `list_plugins` now returns `locked`.
- **The Dashboard told people who bought a single Pro add-on that their "Membership Expired"** ([#38](https://github.com/cybersalt/cs-mcp-for-j/issues/38)). They never had an All-Access membership, so nothing had expired. They now see "Add-ons Licensed Separately" (their add-ons keep working and updating) with a link to All-Access instead of a Renew button. An account with no paid add-ons sees "No All-Access Membership". Only a member whose All-Access really ran out sees "Membership Expired" and Renew. The Refresh button's message uses the same wording.
- **Connecting an app by sign-in (OAuth) failed at the last step for some users who can log in normally** ("The user who authorized this app can no longer sign in"). The token step refused anyone with a value in the account's activation column, but Joomla also keeps a pending password-reset token there. It now follows Joomla's own login rule (blocked accounts are refused, and so are accounts set to Require Password Reset). The Allow / Deny page applies the same check, so you can't approve and then be refused, and the Logs and the error now say exactly why an account was refused.

## 🚀 Version 2.9.4 (October 20, 2026)

**New name: CS MCP for J.** No functional change.

### 📝 Changed — the product name
- **"Cybersalt MCP for J" is now "CS MCP for J"**, the name of its Joomla Extensions Directory listing. The JED asks that an extension's install name matches its listing name.
- **What you'll see:** the package is "CS MCP for J" in Extensions → Manage, in the install and update messages and on the update site. The component is still "MCP for J" in the Components menu, and the plugins are still "System - MCP for J", "Web Services - MCP for J" and "API Authentication - MCP for J OAuth".
- **What stays the same:** the element (`pkg_csmcpforj`), folders, the endpoint URL (`/api/index.php/v1/mcp`), every tool, your settings, API tokens, OAuth connections and the update server. Updating from 2.9.3 is all that's needed; nothing has to be reconnected.

Sub-extensions: component 2.9.4, Web Services plugin 1.1.3 (its description names the package), system plugin 1.17.3 and API authentication plugin 1.0.2 (unchanged).

## 🚀 Version 2.9.3 (October 20, 2026)

**New name: Cybersalt MCP for J.** No functional change.

### 📝 Changed — the product name
- **"Cybersalt MCP for Joomla" is now "Cybersalt MCP for J".** The Joomla trademark rules, which the Joomla Extensions Directory enforces, need a licence from Open Source Matters for any extension name containing "Joomla". The JED listing becomes "CS MCP for J" to match.
- **What you'll see:** the package is "Cybersalt MCP for J" in Extensions → Manage, the component is "MCP for J" in the Components menu, and the plugins are "System - MCP for J", "Web Services - MCP for J" and "API Authentication - MCP for J OAuth". The Dashboard, Setup Guide, Support and Logs pages, the OAuth sign-in pages and the update site use the new name too.
- **What stays the same:** the element (`pkg_csmcpforj`), folders, the endpoint URL (`/api/index.php/v1/mcp`), every tool, your settings, API tokens, OAuth connections and the update server. Updating from 2.9.2 is all that's needed; nothing has to be reconnected.

Sub-extensions: component 2.9.3, system plugin 1.17.3, Web Services plugin 1.1.2, API authentication plugin 1.0.2 (names only).

## 🚀 Version 2.9.2 (October 20, 2026)

### 🚀 Added — article author
- **`update_article` can change an article's author.** Pass `created_by` as a user id, username or email address. It must match exactly one existing user; otherwise the call is refused and nothing is saved. `created_by_alias` sets the "written by" name shown instead of the author's, and an empty string clears it. Leave either out and the current value stays. After saving, the tool reads both back and reports an error if they didn't change. Requested by Susan, who merges duplicate articles and needs the copy she keeps to show the original author.
- **`create_article` takes the same two arguments.** Without `created_by` the author is still you.
- **`get_article` returns the author as `created_by: {id, name, username}`, plus `created_by_alias`.** `created_by` used to be a bare user id; that id is now `created_by.id`.

### 🔧 Fixed — a broken add-on filled the Logs
- **A broken add-on is now logged at most once an hour, not on every request.** Since 2.9.0 an add-on whose tools fail to load is skipped while every other tool keeps working, but the error was written to the Logs on every MCP request, which on a busy site could push everything else out. The add-on is still skipped on every request until it is fixed. The PHP error log line follows the same hourly rule.

### 📝 Changed — claude.ai connector steps
- **claude.ai steps match the app as it is now**, checked by connecting claude.ai to a live site on 2.9.0. claude.ai moved custom connectors to **Customize → Connectors → Add → Add custom connector**, and the dialog no longer shows OAuth Client ID/Secret fields. It detects the sign-in settings by itself ("Sign in now", "Register automatically"), so the Setup Guide and Dashboard now say to keep those. The sign-in troubleshooting also says to click **Allow** soon after the login page opens: apps give up on a pending sign-in after a while, and a late Allow ends in an error. Starting Connect again fixes it.

### 🐛 Fixed — every claude.ai connection added a warning to the Logs
- **Apps asking for an optional method this server doesn't offer are now logged as Info, not Warning.** claude.ai and Claude Code send `server/discover` on every connect and carry on normally when told "method not found".

## 🚀 Version 2.9.1 (October 19, 2026)

Clean-up for the Joomla Extensions Directory submission. No behaviour changes.

### 🔧 Fixed
- **Every PHP file now carries its GPL licence notice.** JED Checker found the notice in only one of 137 files; the JED requires it in each.
- **Windows paths in the Setup Guide's Claude Desktop steps showed doubled backslashes.** Since Joomla 4.4.1 / 5.0.1 language strings don't need backslashes escaped, so they were shown twice.
- **The MCP endpoint no longer falls back to `Factory::getUser()`**, which JED Checker flags as removed; a request with no loaded identity is treated as a guest, as before.

## 🚀 Version 2.9.0 (October 19, 2026)

**Connect by signing in.** ChatGPT custom connectors and claude.ai / Claude Desktop "Add custom connector" can now connect to a Joomla site: paste the site's MCP address, sign in with a Joomla account, approve. Most other clients (Claude Code, VS Code + Copilot, Cursor, Gemini CLI, Codex, Cline) can sign in the same way. API keys keep working exactly as before. ([#36](https://github.com/cybersalt/cs-mcp-for-j/issues/36))

### 🛡️ Security — four tools now need a Super User

- **`set_component_permission`, `apply_joomla_update`, `set_extension_enabled` and `set_plugin_params` refuse anyone who isn't a Super User.** Before, they only needed MCP write access, which Administrators have through Joomla's default `core.manage` grant (and Managers on sites that grant it). On a site that gives Administrators Web Services Login, an Administrator could have used `set_component_permission` to give their own group `core.admin` on the root asset and become a Super User (reproduced on Joomla 6.1.4), or switched off a two-factor or firewall plugin. Joomla's own Permissions, Update and security screens are limited the same way. `install_extension` already worked like this. Found while preparing the JED listing.
- **The Dashboard's "Who can use this endpoint?" table was wrong about Administrators and Managers.** It said Administrators have `core.admin` on the component and Managers have `core.manage`. With Joomla's default permissions, Administrators have `core.manage` and Managers have no MCP permission at all, so a Manager also needs *Use MCP endpoint* (and *Write through MCP endpoint*) granted on the component, not just Web Services Login.
- **The installer now checks PHP 8.2 and Joomla 5.0** before installing or updating, using Joomla's own messages. The update server already advertised these minimums, but a manual install on an older site went ahead.

### 🔧 Fixed — found while preparing the JED listing

- **Options now has a Permissions tab.** The Dashboard, the Setup Guide and the OAuth refusal page all sent people to *Options → Permissions* to grant **Use MCP endpoint** and **Write through MCP endpoint**, but the tab was missing, so those two permissions could not be set from the admin at all. It is there now, in the standard Joomla layout.
- **The Options page title** showed the raw key `com_csmcpforj_configuration`; it now reads *MCP for Joomla: Options*.
- **Uninstalling now removes the `api/.htaccess` rule** the installer adds to keep the Authorization header on cPanel / PHP-FPM hosts. Only that block is removed; the rest of the file is left exactly as it was.
- **`joomla_update_healthcheck` works in read-only mode.** It only reads, but its name has no read verb, so read-only mode hid it.
- **The Setup Guide's ChatGPT tab** no longer offers an Authorization header snippet; ChatGPT's dialog has no header field. It shows just the endpoint URL.
- **Text that predated OAuth or was wrong:** the Security and FAQ sections now mention OAuth sign-in; the "no tools" troubleshooting step now covers Web Services Login and the Permissions tab; the post-install message names all four enabled extensions; the membership re-check help no longer offers 0 (the form minimum is 60); the read-only help lists every read-only prefix; the system plugin description covers all the tool groups; the account-link card now says your email address and domain are sent to cybersalt.com.

### 🚀 Added — OAuth 2.1 sign-in (opt-in)

- **Off by default.** Switch it on in Options → **OAuth sign-in**. Switching it off cuts every OAuth connection immediately.
- **The site is its own sign-in server**, following the MCP authorization spec: protected-resource metadata (RFC 9728) and the `401` challenge that points to it, authorization-server metadata (RFC 8414, also answered at `/.well-known/openid-configuration`), dynamic client registration (RFC 7591) so apps register themselves with no client ID or secret to paste, the authorization code flow with PKCE (S256 only), resource indicators (RFC 8707), and token revocation (RFC 7009).
- **Signing in uses the site's own Joomla login**, so its two-factor authentication applies, followed by a consent screen naming the app and the account it will act as. Only accounts that can already use MCP (Web Services Login plus MCP for Joomla access) can approve an app.
- **The app acts as the user who approved it**, with exactly that user's permissions, the same as an API token for that user.
- **Tokens:** opaque, stored only as SHA-256 hashes, short-lived access tokens (1 hour by default) with rotating refresh tokens (30 days by default, both configurable). A refresh token used twice ends that whole sign-in, as a stolen-token precaution. Access stops at once if the token is revoked, the app is disconnected, OAuth is switched off, or the user is blocked, deleted or changes their password.
- **Tokens only work on the MCP endpoint.** They are bound to this site's MCP address and are refused anywhere else in Joomla's API.
- **New api-authentication plugin**, *API Authentication - MCP for Joomla OAuth*, installed and enabled with the package. It is a separate plugin because Joomla authenticates API requests in an isolated dispatcher that only loads that plugin group.
- **Dashboard → Connected apps** lists every connected app and the account it acts as, with a **Disconnect** button. It also checks live that AI clients can find the site's sign-in details at `/.well-known/`.
- Consents and disconnections are written to Joomla's **User Actions Log**.
- Client registration is rate-limited per IP address. Redirect addresses must be https, a loopback http address, or an app-specific scheme.

### 🐛 Fixed — OAuth sign-in failed at the last step with `server_error`

- **Signing in now completes.** In the 2.9.0 test builds every OAuth sign-in failed: the app reported "OAuth token exchange failed: server_error" (or the sign-in page broke right after **Allow**), and nothing on the site said why. Two database writes, the authorization code and the issued tokens, handed Joomla a value in a form PHP 8 refuses, so both always threw. Found and reported by Stefan Gagner (CMS Universal), testing with Codex on Joomla 6.2.
- The `server_error` response now tells the app's user that a site administrator can see the details under **Components → MCP for Joomla → Logs**.

### 🚀 Added — Logs: what MCP for Joomla did, and why something failed

- **New Logs screen** (Components → MCP for Joomla → **Logs**). Each entry has a time, status, event, a plain-language summary, the user, the app, the IP address, and how long it took. Expand an entry for the details: for an error, the exception, file, line and stack trace.
- **What is logged:** every OAuth sign-in step (discovery, app registration, the login and Allow page, token exchange and renewal, sign-out), every refused sign-in with the reason, every OAuth token refused at the MCP endpoint with the reason (expired, revoked, app disconnected, password changed, site address changed…), AI apps connecting (`initialize`, with the app's name and version), and every tool call with its outcome and arguments.
- **Never logged:** access and refresh tokens, authorization codes, client secrets and PKCE verifiers. Tool arguments named like passwords, secrets, tokens or keys are masked, and long values are shortened.
- **Standard Cybersalt log viewer:** Refresh, Dump (plain text for a support email), Download CSV, Delete and Clear All (with a confirmation). Clickable count cards (all, last 24 hours, success, info, warning, error, OAuth, tool calls), filters for status, source, event, time, user and request, search, and sorting. Click a request ID to see everything from that one web request.
- **Options → Logging:** log everything (default), only warnings and errors, or nothing; and how many days to keep entries (default 30; the newest 20,000 are kept at most).
- **Dashboard:** with OAuth on, a warning appears under the "Ready" check when sign-ins have failed in the last 24 hours, linking to the Logs. "Ready" only proves AI apps can find the sign-in page, not that sign-in works.
- **Support form:** a bug report can include the last 7 days of warnings and errors (on by default, can be unticked).
- New **Delete** permission for the component, used by the Logs screen.

### 🐛 Fixed — editing an article or category silently removed its tags

- **`update_article` and `update_category` no longer strip tags.** Joomla's tagging reads a save with no `tags` key as "this item has no tags" and deletes them. The admin form always sends the tags, so it never shows there, but every MCP edit that left tags out removed them all, while reporting success. Found by Susan on cybersalt.org: editing one article's text and meta description took both of its tags, and a planned bulk edit of about 130 articles was stopped in time. The tools now always send the item's current tags unless you pass new ones. The earlier "partial save is safe" check compared each item's own columns, so it could not see tags, which live in a separate table.
- **New `tags` argument** on `create_article`, `update_article` and `update_category`: an array of tag ids. It replaces the item's tags; `[]` removes them all. Part of [#8](https://github.com/cybersalt/cs-mcp-for-j/issues/8).

### 🐛 Fixed — the same kind of silent reset on custom fields and multilingual menu items

- **`update_custom_field` no longer resets a field to "All categories".** Joomla rewrites a field's category list on every save and reads a save without `assigned_cat_ids` as "show everywhere". So publishing a field restricted to one category (`{id, state: 1}`) put it on every article on the site. Also found by Susan on cybersalt.org. The tool now always sends the field's current categories unless you pass new ones; `[-1]` (no categories) and `[]` (all categories) still work as before.
- **`create_custom_field` now accepts `assigned_cat_ids`.** It was listed nowhere and silently ignored, so every field created through MCP landed on "All categories".
- **`update_menu_item` no longer drops a menu item's language associations** on multilingual sites. Joomla deletes the association group when a save leaves it out; the tool now sends the current associations unless you pass new ones.
- **Every other update tool was checked for the same pattern**, by reading what each Joomla model writes to other tables rather than only comparing the item's own row. Modules (menu assignment) and users (groups) were already protected; field groups, tags, user groups and template styles write nothing else.

### 🐛 Fixed — menu item params picked up the link; custom field params were replaced, not merged

- **`update_menu_item` no longer copies the menu link into the item's params.** Setting any params key (`params_set` or a named one such as `browser_page_title`) on an article link also stored the link's `option`, `view` and `id` in params, so `[]` became `{"option":"com_content","view":"article","id":"844",…}`. Joomla's menu item model adds the link's parts to params to fill in the edit form, and the tool merged its change onto that copy. It now merges onto the params as stored. Found on cybersalt.com. Items already affected can be cleaned with `params_unset: ["option","view","id"]`.
- **`update_custom_field` now merges `params` and `fieldparams`**, as its description always said ("untouched properties preserve their current value"). A `params` argument used to replace the whole set, so setting just a hint dropped the field's other display options (where it shows, CSS classes, layout), which fell back to Joomla's defaults. Pass only the keys to change; `null` deletes a key; a nested value such as a list's options is replaced as a whole.
- **`update_user_group` ran Joomla's Super User check against the wrong parent.** Joomla works out whether a group will carry Super User rights from the parent in the save, and a title-only update didn't send one, so the check treated the group as having no parent. A non-Super User could rename a group under Super Users, and a Super User whose rights come through that group could be refused. The tool now sends the current parent.
- **`update_tag` and `update_user` now send the current `parent_id` and `block`.** Joomla reads both before saving. Without them the save still worked, but raised a PHP warning that a site set to display errors would print into the response.
- These came from a second pass over every update tool, reading each Joomla model's save for values it uses before saving, and inside params, which the earlier checks of each item's own row and related tables could not see.

### 🛡️ Fixed — one broken add-on no longer takes the whole MCP endpoint down

- **A broken add-on now costs only its own tools.** Before, if any add-on failed while registering its tools (a tool file with a syntax error, a class missing after a half-finished update), every MCP request failed with HTTP 500, core tools included, so there was no way to use MCP to fix it. Now each add-on registers on its own. One that fails is skipped, any tools it had already added are removed, and the rest of MCP keeps working. The failure is recorded under **Components → MCP for Joomla → Logs** with the add-on's name, the file and the line. Found on our test site when one add-on's typo stopped MCP for every client.

### 🚀 Added — `get_article` and `get_category` return tags

- **Both now include `tags`**, an array of `{id, title}`, so a tag change made with the `tags` argument can be checked without leaving MCP.

### 🚀 Added — set an article's hit count

- **New `hits` argument on `update_article`**, for merging duplicate articles: add the duplicates' hits to the copy you keep, then trash the duplicates. Until now that needed SQL. Requested by Susan on cybersalt.org. Leaving `hits` out keeps the current count, as with every other argument. The count is written directly, the way Joomla's own hit counter writes it. A call with only `id` and `hits` doesn't re-save the article, so its modified date stays the same and plugins that change text on save (for example ReReplacer) don't run. The response includes `previous_hits`.

### 🐛 Fixed — MCP clients could flood a site with GET requests

- **A GET from an MCP client now gets `405 Method Not Allowed`.** After connecting, Claude Code and other clients built on the MCP SDKs open a GET on the endpoint to receive a server-to-client stream. The spec allows two answers, a stream or 405. MCP for Joomla answered `200` with its friendly information page, which the client took as "stream opened, then closed" and reconnected at once, forever: 286,000 requests in 10.5 hours from one session, and on 12 September enough load to take two sites down for ten minutes. Any GET carrying a token or asking for a stream now gets 405 and the client stops. A plain browser visit still gets the information page. With OAuth on, an expired OAuth token gets `401 invalid_token` instead, so the client refreshes.

### 📝 Changed — Setup Guide and Dashboard

- **New lead section, "Connect by signing in (OAuth)"**, with steps for claude.ai, Claude Desktop, ChatGPT, Claude Code, VS Code, Cursor, Gemini CLI, Codex and Cline. The API-key method moves to Advanced setup and remains the answer for headless machines.
- **Fixed instructions that were wrong.** The ChatGPT entry told users to add an Authorization header in a dialog that has no header field. The Dashboard listed claude.ai and ChatGPT custom connectors under the config-file method, although both are sign-in only. The Claude "this dialog won't work" warnings now explain how to switch OAuth on, and disappear when it is on.
- **Dashboard reorganised around one question: how do I connect?** One card, *Connect an AI app to this site*, with three collapsible ways, each as numbered steps: **1. Log in** (copy the Endpoint URL, add it as a connector, log in, click Allow, with connected apps listed underneath); **2. Paste a setup prompt**; **3. Config file or command line**. Ways 2 and 3 each start with a **Get my API token** button that opens your profile in a new tab, then a field to paste it into; the two fields are linked, so pasting once fills both, and **Copy configuration** now puts the token in for you as the prompt already did. The old Quick start card is gone (its "Administrator and Manager work immediately" was wrong); *Connection details* is a compact side card; **Check for updates now** moves to the Cybersalt account card, where it belongs.
- **Plain-language wording.** The Dashboard card now walks through connecting in three numbered steps (paste the address, log in with your username and password for this website, click Allow) and its status line says **Ready** or **Not ready** with what to do, instead of developer terms.
- **ChatGPT and Codex steps match the apps as they are now**, checked by connecting both to a live site. ChatGPT moved custom servers to **Plugins → Add → Add custom MCP server**, and it works on a Plus plan (the guide said Team, Enterprise or Pro only). Codex starts the sign-in by itself on `codex mcp add`, waits a few minutes for **Allow**, and needs the browser on the same computer; the guide now says so and gives `codex mcp login --no-browser` for when the browser can't reach Codex.
- `get_joomla_version` reported the extension as "cs-mcp-for-j 1.0.0" since 1.0; it now reports the installed version.
- **Cybersalt account buttons say what they do by colour:** *Refresh membership status* is green (safe, positive), *Deactivate locally* and *Disconnect this email* are red (they undo something). In dark mode the old grey buttons were hard to read.
- **Buttons readable in Joomla's dark mode.** Coloured outline buttons (Open Options, Disconnect, Clear token, Refresh membership) rendered dark text on a dark background in Atum dark mode. They are now solid buttons with light text.
- New troubleshooting entries: firewalls blocking claude.ai / ChatGPT, `/.well-known/` not reaching Joomla, and signing in on a machine with no browser.

## 🚀 Version 2.8.3 (October 10, 2026)

Everything left open after 2.8.2: two security hardenings, a registration bug that could leave a site unable to download paid add-ons, and a version number that had been wrong since 2.7.

### 🐛 Fixed

- **A failed registration could leave a site holding an installation id the store had never heard of.** The id was saved the moment it was generated, before the store accepted it, so if registration failed the site kept it, sent a perfectly formed download ID, and every paid download came back `installation_not_found`. cybersalt.com sat in that state for almost four weeks. The id is now saved only once the store has accepted it.
- **Sites already in that state repair themselves.** When the store answers `installation_not_found` for a site that has a linked email, MCP for Joomla re-registers the same id and re-links the same email, then checks again. No unlink and relink by hand. It runs on the next membership check, including the one this update makes during installation.
- **The MCP server reported its version as 2.7.0** in every `initialize` response since 2.7, because the number was hard-coded. It now reads the installed version from the package manifest. The wrong number misled a diagnosis on a customer site.

### 🔒 Security

- **The download ID is stamped only onto genuine Cybersalt update sites.** Update sites were picked with a text match, so an update URL that merely *contained* `cybersalt.com` and `task=api.updatexml` would also have received it. It now requires https and the exact cybersalt.com host, and strips the ID from any other update site that holds it.
- **The download ID is never sent over plain http.** The download hook added in 2.8.2 now requires https as well as the cybersalt.com host.

### 🔧 Changed

- **Joomla's "Changelog" button now works.** The package manifest points at the store's new changelog feed, built from the release notes published with each version.
- **A freshly installed add-on now gets the download ID on its update site straight away.** The re-stamp added in 2.8.2 listened to the same after-install event Joomla uses to *create* the update site, and ran first, so the new row did not exist yet. It now runs last.
- The download hook checks the URL before loading anything, so MCP for Joomla's own updates no longer load the old helper into memory ahead of the new package's install script.

## 🚀 Version 2.8.2 (October 9, 2026)

### 🐛 Fixed — paid add-ons could not be updated from mySites.guru

- **Every paid add-on update from mySites.guru failed with "Failed to download package"**, on every site whose update sites had never had the download ID stamped on them. Stamping only happened when someone opened the MCP for Joomla dashboard, so a linked site nobody visited, or an add-on installed after linking, never got it. Joomla's own Extensions > Update adds the ID itself and worked, but mySites.guru downloads the bare URL from the update feed, and the store refused it with "Missing parameters". Free add-ons use a route that needs no ID, which is why only the paid ones failed.
- **The download ID is now added at download time.** The system plugin listens for `onInstallerBeforePackageDownload`, which every route into the Joomla installer goes through, and adds this site's download ID to any Cybersalt members download that lacks one. That covers mySites.guru, other remote managers, Install from URL and the core updater, whether or not the update sites were ever stamped. Nothing is added for any other host or route, or when a download ID is already present.
- **Update sites are re-stamped automatically** whenever any extension is installed or updated, and when MCP for Joomla itself is installed or updated. Installing 2.8.2 therefore fixes a linked site immediately, with no dashboard visit.
- System plugin **1.16.1 → 1.16.2**. Pairs with **cs-release-manager 1.12.5** on the store, which now also puts the ID in the feed's download link for sites that send it.

## 🚀 Version 2.8.1 (October 9, 2026)

Four defects found by **running** every Update and Delete tool against a live Joomla 6 site rather than reading them. Three were invisible to static review.

### 🐛 Fixed

- **`create_user` did not work on Joomla 5 or 6 at all** ([#15](https://github.com/cybersalt/cs-mcp-for-j/issues/15)). It passed `params` as the string `'{}'`; `User::bind()` hands that to `Registry::loadArray()`, which is typed `array`, so every call died with a TypeError and no user was created. Now an empty array.
- **`update_user` could not change anything.** com_users reads `$data['groups']` as the complete group list, so omitting it meant *remove every group* &mdash; and the model then refused the entire save with `CANNOT_SAVE_ACCOUNT_WITHOUT_GROUPS`. Renaming a user, changing an email, blocking an account: all impossible unless the caller happened to re-send the full group list. The existing groups are now re-supplied when the caller does not pass any. Same hazard as #18, different model.
- **`delete_category` could not trash anything on Joomla 6.** `CategoryModel::publish()` reads the extension from the HTTP request (`getInput()->get('extension')`) and hands it to an event typed `string`. The admin UI always has `&extension=com_content` in its URL, so this is invisible there; over MCP it arrived null and threw. Permanent delete was unaffected, because it does not fire that event.
- **`delete_module` reported failures with an empty reason.** Joomla refuses to permanently delete a module that is not already trashed &mdash; and signals it by pushing a message onto the application queue and returning `null`, leaving `getError()` untouched. The tool read only `getError()`, so the operator got `Permanent delete rejected:` and nothing else. It now checks the precondition up front and names it, and falls back to the message queue when a model fails silently.

### ✅ Verified rather than assumed

Every `Update*Tool` has now been run through the behavioural partial-save test the guard prescribes &mdash; create fully populated, change exactly one field, re-read, diff everything. Six were confirmed clean (categories, tags, custom fields, field groups, template styles, user groups); `update_user` was not, and is fixed above. Each carries an annotation recording what was observed, including the field count, so the claim is auditable rather than asserted.

## 🚀 Version 2.8.0 (October 9, 2026)

**The community release.** Most of this came from one person: **Dragan Subotic** ([gagibeograd](https://github.com/gagibeograd)) filed the reports, wrote patches for three of them, and opened the project's first external pull requests.

### 🐛 Fixed &mdash; menus and modules lost data silently

- **`create_module` / `update_module` dropped menu assignments entirely** ([#17](https://github.com/cybersalt/cs-mcp-for-j/issues/17)). `assigned` and `assignment` were passed to `ModuleModel::save()` the wrong way round, so the existing `#__modules_menu` rows were deleted and nothing was written back. Worse, an `update_module` call that said nothing about assignment reset the module to **all pages**, because the model's default did. A module quietly appearing site-wide is the kind of thing nobody notices until a customer does. Fixed by **PR #34**, Dragan's patch.
- **`update_menu_item` pointed items at the wrong component after a link change** ([#18](https://github.com/cybersalt/cs-mcp-for-j/issues/18)). `ItemModel::save()` stores `component_id` exactly as handed to it &mdash; only `getItem()` re-derives it from the link, and that runs when the admin form loads, never on save. So switching a menu item from `com_content` to `com_contact` left it rendering as one component while the Menus manager reported another. It is now derived from the new link, for type `component` only; url and alias items keep `component_id` 0 as they should. Built from Dragan's patch in **PR #35**, with the recompute limited to component items and his transaction removed (`Nested::store()` issues `LOCK TABLES`, which commits any open transaction, so a rollback there has nothing left to undo).
- **`update_menu_item` orphaned the item it was editing** (first half of #18, shipped unreleased in September). `ItemModel::save()` is not partial-payload safe: omit `menutype` or `parent_id` and PHP 8 evaluates them to null, so the model concludes the item belongs to a menu called `""` and stores it that way. The item survived in `#__menu`, rendered nowhere, and vanished from the Menus manager while still holding its alias.
- **`create_menu_item` died on an alias collision** ([#30](https://github.com/cybersalt/cs-mcp-for-j/issues/30)) with a router error naming neither the alias nor the conflict &mdash; which is exactly what you hit after the orphan above, when you reasonably tried to recreate the item. It now detects the clash itself, **including against trashed items**, and names the id you are colliding with.

### 🐛 Fixed &mdash; Gemini could not use the server at all

- **One empty string in one enum took down the whole catalogue** ([#29](https://github.com/cybersalt/cs-mcp-for-j/issues/29)). `update_menu_item`'s `robots` parameter offered `""` as a choice. Google's Gemini API validates tool schemas against a strict OpenAPI subset and rejects **every** tool at parse time over a single empty member &mdash; HTTP 400 before a prompt runs. Not one broken tool: no usable server for any Gemini-backed client. Anthropic tolerates it, which is why it shipped unnoticed. Reported by Mathew John, who then confirmed the fix.
- **`tests/enum-guard.php`** now fails the build if any enum advertises an empty member, across this repo and the add-on repos. Deliberately a build-time check rather than a runtime filter: empty string is sometimes load-bearing, and silently stripping it would trade a compatibility bug for a capability regression.

### 🔐 Fixed &mdash; permissions documentation that cost people real time

- **The dashboard claimed Administrator and Manager work "out of the box". They do not.** Both get `403 Forbidden` from every tool until their group has Joomla's **Web Services Login** permission (`core.login.api`), which only Super Users hold by default. The page sent people to check the component's permissions, the token and the endpoint URL &mdash; none of which was the problem. Both rows now say what they need, and a notice above the table states the precondition and points at **System &rarr; Global Configuration &rarr; Permissions**, on the *group*, which is the part people get wrong.

### 🔧 Fixed &mdash; registration and installs

- **Registering from the CLI recorded the site as `localhost`.** `Uri::root()` has no host there, and the fallback wrote that string into the installation id &mdash; which is generated once, saved permanently, and is the unique key on our side. One CLI call registered a site forever as "localhost". It now refuses with an explanation instead of inventing an identity. Scoped to generation only, so an already-registered site still works from CLI.
- **Installing an add-on could produce an HTTP 500 a minute later.** Joomla's PSR-4 autoload map is written once and reused, so a plugin installed afterwards simply is not in it and the first request that reaches its classes fatals. Every add-on's installer now drops that map, resets opcache and clears Joomla's cache groups. All best-effort &mdash; a cache that will not clear never fails an install.

### 🎨 Changed &mdash; you can now find the fields you type into

- The Joomla API token field could not be found on the dashboard **by someone who knew exactly what he was looking for**. It was a hairline grey card on a page carrying two coloured alerts, a numbered list, a code block and a large button: the only thing meant to be *acted on* was styled more quietly than everything explaining it. Fields you type into now carry a brand-orange rail, and on the dashboard the token field is step 2 of the setup sequence rather than a stray box beside it.

### 📦 Add-ons released alongside

- **4SEO 1.10.3** &mdash; `query_4seo_table` returned the **entire table** when `where` was a string instead of a list of clauses ([#19](https://github.com/cybersalt/cs-mcp-for-j/issues/19)), because "no filter asked for" and "filter asked for but unreadable" took the same branch. A silent superset is worse than an error: nothing failed, the result looked right, and the caller acted on rows that never matched. Reported with a patch by Dragan. This build also finally carries the auto-enable step, so it no longer installs disabled.
- **Membership Pro** &mdash; the same empty-enum problem as #29, in the coupon tools. Any site with it installed was unusable from Gemini. `subscription_type` now takes `"any"` instead of `""`; the old value is still accepted.

### 🚧 Server-side (cs-release-manager, deployed separately)

- **Free add-ons returned 403 "membership not active"** on the members download route, which ran the group check regardless of whether the package was public. The catalog's own public link worked, so it looked like a client bug. Affected every free-add-on user on that route.

## 🚀 Version 2.7.6 (September 17, 2026)

### 🐛 Fixed — Gemini-backed clients could not use the server at all

- **`update_menu_item` offered an empty string in its `robots` enum.** Google's Gemini API validates the whole tool catalogue against a strict OpenAPI subset and rejects **all of it** at parse time over a single empty enum member — `GenerateContentRequest.tools[0].function_declarations[N].parameters.properties[robots].enum[0]: cannot be empty`, HTTP 400 before any prompt runs. Not one broken tool: no usable server for any Gemini client. Anthropic tolerates empty enum members, which is why this shipped unnoticed.
- The empty member is gone. Nothing is lost — it was advertised in the schema only and never validated against at run time, and clearing the directive already had a better route in `params_unset: ["robots"]`, which removes the key outright instead of storing an empty string.
- Reported by **Mathew John**, testing via Cline + `gemini-2.5-flash`. Confirmed independently against our own live catalogue before changing anything. (#29)

### ✅ Added — a guard so this cannot recur silently

- **`tests/enum-guard.php`** scans this repo and the sibling add-on repos for any enum advertising an empty-string member, resolving both inline enums and `self::CONST` references. Exit code 1 on a hit.
- Deliberately a build-time check rather than a runtime filter. Stripping `""` as the catalogue serialises would have silently broken the Events Booking add-on, where `""` legitimately means *inherit the global setting* — a third state distinct from `"0"` and `"1"`. That case needed an explicit `"inherit"` sentinel instead, which is a decision a human has to make per field. The guard fails loudly and makes someone choose.

### 🧹 Housekeeping

- Removed `admin/src/Model/cat.json`, an 8.5 KB debug dump of a catalog response that was never source. It sat inside the package tree, so the build swept it into the shipped zip from at least 2.7.5. Public catalog data only — no addresses, download ids or hashes — so litter rather than a leak.

## 🚀 Version 2.7.5 (September 14, 2026)

### 🐛 Fixed — the download id now reaches the update server, not just the download

- 2.7.4 stamped the dlid into `#__update_sites.extra_query`, which fixed downloads. It did **not** fix update *discovery*, because **Joomla never appends `extra_query` to the update-XML request** — only to the download URL. `Updater::findUpdates()` copies `extra_query` onto the parsed update record for the installer to use afterwards; the XML itself is fetched from the bare `location`.
- The consequence was invisible until cs-release-manager started using the dlid: with no identity on the XML request, the update server could not tell an entitled site from an unentitled one, and briefly told **every** polling site its update was unavailable (fixed on that side in cs-release-manager 1.12.2).
- `syncUpdateSiteDlid()` now writes the dlid into the update site's **`location`** as well as `extra_query` — location for discovery, extra_query for the download. Any existing `dlid=` in the location is stripped first, so re-linking with a different account cannot leave two.
- Downloads were already working from 2.7.4; this restores an accurate answer to *"why can't I install this?"* for sites that genuinely cannot.

## 🚀 Version 2.7.4 (September 14, 2026)

### 🐛 Fixed — 2.7.3's update-site stamping did not actually run on most sites

- 2.7.3 added `syncUpdateSiteDlid()` but called it only *after* a successful re-verification. `refreshIfStale()` returns early whenever the throttle window has not elapsed — which is the normal state for any site verified in the last 24 hours — so on those sites the stamp never happened and Pro add-on updates stayed broken.
- The dlid does not depend on verification being due. The stamp now runs as soon as the site is known to be linked, before the throttle check. The write is guarded so it is a no-op when the value already matches.
- Caught by blanking `extra_query` on a live site, loading the dashboard, and finding it still empty — the fix 2.7.3 shipped was real but unreachable.

## 🚀 Version 2.7.3 (September 14, 2026) — superseded by 2.7.4, see above

### 🐛 Fixed — Pro add-on updates failed for EVERY site, entitled or not

- **Extensions → Update could not download any Pro add-on, on any site.** Joomla reported its own `COM_INSTALLER_PACKAGE_DOWNLOAD_FAILED` — *"Failed to download package. Download it and install manually from &lt;url&gt;"* — quoting a URL that also fails, because it is the same credential-less URL that just refused.
- **Cause: `#__update_sites.extra_query` was never populated.** Our update XML's `<downloadurl>` carries no credentials — it cannot, since the XML is generated per-element, not per-site. Joomla's mechanism for exactly this is `extra_query`, which it appends both to the update-XML request and to the download URL; it is how every commercial Joomla extension ships a download ID. Leaving it empty meant `api.download` was called with no `dlid` and returned **HTTP 400**. cs-release-manager was behaving as designed — its own code comment says members-only packages *"rely on Joomla appending extra_query"* — the client side simply never wrote it.
- **This was not an entitlement bug.** It hit paying, fully entitled customers identically. It stayed hidden because the in-admin catalog installs through `install_extension` with an explicit `dlid` URL, which bypasses Joomla's updater entirely — so the catalog worked while Joomla's own update screen did not.
- **New `ProActivationHelper::syncUpdateSiteDlid()`** stamps `dlid=<installation_id>:<email_hash>` onto every cs-mcp-for-j add-on update site, and is called whenever the dlid can change: on activation, on entitlement refresh, and on deactivate (where it clears the credential rather than leaving a stale one behind). Update sites are matched on the same location pattern `checkUpdatesNow()` uses, so add-ons installed by any route are covered — including a manual Install-from-URL that never went through the catalog.
- Existing sites self-heal on their next dashboard or catalog load after updating. Verified against a live entitled site: the download Joomla will now perform returns **HTTP 200, `application/zip`, 305,620 bytes**.

> Companion release: **cs-release-manager 1.12.1**, which uses the now-arriving `dlid` to explain in the update XML *why* a site that still cannot download is being refused — rather than leaving Joomla to show a dead end.

## 🚀 Version 2.7.2 (September 14, 2026)

### 🐛 Fixed — newly published Pro add-ons showed as "Get it →" on sites that already own them

- **Every time a new Pro add-on ships, already-linked sites showed it as needing purchase** — including All-Access accounts unambiguously entitled to it. Not a licensing bug: `api.verifyaccess` returned the correct, larger list the whole time. The stale copy was local.
- `entitled_elements` is a **snapshot**, computed server-side when the account is linked and cached in component params. Anything published afterwards is simply not in it. Confirmed in the field 2026-09-14 while shipping the EasyBlog add-on: a site linked at 18:49 could not see an add-on published at 20:35 until its cached list was refreshed by hand — 16 elements cached, 17 actually entitled.
- **2.7.1's self-heal could not catch this.** It fires only when the cached list is *empty* (verified under a pre-entitlement build). A list that is populated but out of date looks healthy, and that is precisely the case that recurs on every release.
- **New: `ProActivationHelper::refreshIfCatalogOffersUnknown()`.** The catalog view now re-verifies when the catalog offers a Pro element this site has never heard of. The unknown set is fingerprinted and the fingerprint stored, so the probe is **self-limiting**: a newly published add-on changes the fingerprint exactly once and costs exactly one round trip, while a site that genuinely does not own an add-on asks once and then stops — rather than re-verifying on every page view for an answer that will not change.
- The fingerprint is cleared on deactivate alongside the other Pro params, so an unlink → re-link with a different or upgraded account re-probes instead of trusting the old answer.

## 🚀 Version 2.7.1 (September 11, 2026)

Add-on catalog + licensing refinements: the catalog now understands **per-add-on entitlement** (Install vs "Get it →" per add-on, so à-la-carte buyers see exactly what they own), the Pro-activation card is reframed as **"Link your Cybersalt Extensions account,"** every Pro add-on card carries a **vendor-dependency notice**, and the bundled fallback catalog no longer 404s installs. Builds on 2.7.0 (Codex support). Companion release: cs-release-manager 1.11.6.

### ✨ New — per-add-on entitlement in the catalog (GitHub #21 / #25, Phase 2)

- **Browse MCP Add-Ons now shows Install vs "Get it →" per add-on**, based on what the linked account actually owns — not one umbrella Pro verdict. An à-la-carte buyer (e.g. only "MCP for 4SEO") sees 4SEO as installable and the other Pro add-ons as **"Get it →"** (linking to the membership store), and is no longer told they have no membership (#21, the "four denials in thirteen minutes" bug).
- **cs-release-manager `api.verifyaccess` gained an additive `entitled_elements` list** — the extension_elements the account can install, resolved across the whole catalog from the account's group memberships (free add-ons always included; owned Pro add-ons via à-la-carte plan group OR All-Access). Backward-compatible: old clients ignore the field. Verified end-to-end: Dragan (à-la-carte) → 4SEO + free only; an All-Access account → all 16.
- **cs-mcp-for-j** stores/exposes it (`ProActivationHelper::getEntitledElements()` / `isEntitledTo()` / `isLinked()`); the catalog view keys per-add-on `has_pro_membership` off it and **self-heals** a stale/empty list on load (so an existing install verified under the pre-entitlement build fixes itself on first catalog view).
- The dead "Pro — manual install" locked pill is now an actionable **"Get it →"** link to `/membership-plans`.
- **Companion release: cs-release-manager v1.11.6** (the `entitled_elements` resolver in `AccessCheckHelper`).

### ✨ Changed — "Link your Cybersalt Extensions account" + Pro add-on vendor-dependency notice (GitHub #21 / #25, Phase 1)

- **Dashboard rename.** The "Pro Membership Activation" card is now **"Link your Cybersalt Extensions account"** (button "Activate Pro" → **"Link account"**, "Membership email" → **"Purchase email"**), and the intro is reworded so a customer who bought a single à-la-carte add-on is no longer told they need a "Pro membership." One link step (enter the email you purchased with) covers both All-Access and individual-add-on buyers.
- **Vendor-dependency notice on Pro add-on cards.** Every Pro add-on in Browse MCP Add-Ons now shows: *"Adds MCP tools for &lt;Extension&gt; (from &lt;Vendor&gt;). You'll need that extension itself — a separate product purchased from the vendor — installed on your site for these tools to work."* Rendered from each add-on's `target_extension` (name + vendor). Prevents the "I bought the add-on, where's the extension?" confusion (Leandro / customer feedback).

### 🐛 Fixed — catalog fallback pinned dead add-on versions (GitHub #20)

- **Bundled fallback catalog no longer 404s add-on installs.** `catalog.fallback.json` had hardcoded the 4SEO and RSTicketsPro add-ons at **v1.8.0** in their `download_url`, but cs-release-manager only ever published **v1.10.2** for both — so any catalog install that fell back to the bundled file (when the live `api.catalog` fetch failed or was cache-stale) asked cs-release-manager for a version that did not exist and got *"Requested version not found."* Reported by Dragan Subotic (first MCP for 4SEO customer); his workaround was to drop the version parameter, which pulls the latest and works.
- **Fix is structural, not a version bump.** The `&version=` pin is now stripped from every `download_url` in the fallback so it always installs the latest — matching the proven workaround and immune to future drift. The bundled file was also **regenerated from the live catalog**, so it now carries all current add-ons (16, was 4) with the AI-neutral *"Adds MCP tools for…"* descriptions instead of the stale *"Adds Claude tools for…"* text.
- **build.ps1 now refreshes the fallback from the live catalog on every build** (fetch → strip version pins → relabel source → validate → write), with a graceful keep-the-committed-file fallback if the fetch fails. The bundled fallback can no longer silently drift out of date.

## 🚀 Version 2.7.0 (September 5, 2026)

### 🔌 New — Native Codex connection support

- Added a dedicated **Codex** tab to the Setup Guide with site-specific Windows PowerShell, macOS/Linux, `codex mcp add`, and `X-Joomla-Token` fallback snippets.
- Tokens are referenced by a generated environment-variable name instead of being stored in Codex's `config.toml`; the existing browser-only copy substitution remains available for the environment setup commands.
- Added concise server-wide `instructions` to the MCP `initialize` response so Codex receives prompt-injection and write-approval guidance during the native handshake.
- Made the Dashboard setup prompt client-neutral and added a permanent Codex registration path alongside Claude Code.
- Documented Codex registration, verification, least-privilege access, read-only mode, and the cPanel/PHP-FPM fallback in the README.

### 📦 Build

- Bumped the package and component manifests to 2.7.0 and the System plugin to 1.15.0. The installable package continues to bundle the component plus the required System and Web Services plugins.

## 🚀 Version 2.6.0 (August 21, 2026)

Ships two new capability classes: a **Support** admin view for submitting questions and ideas directly to `support@cybersalt.com` with tier-aware routing, and a **screencasting-safe secret-reveal system** for the Dashboard's Joomla API token and Pro membership email — blur by default with configurable hover-with-delay + auto-hide.

### 📮 New — Support view

Fourth admin submenu item alongside Dashboard / Browse MCP Add-Ons / Setup Guide. Cross-view toolbar buttons on all three existing views also link here.

- **Tier-aware banner** at the top drives the framing:
  - **Pro members** see a green priority-support banner: *"You have an active MCP for J Pro membership — thank you! Pro members get priority support. Ask us anything — bug reports, feature requests, questions, ideas — all welcome."*
  - **Community (Free) users** see a friendly blue banner: *"We love hearing from you. Support for the free version is on a best-effort basis... If you need guaranteed response times or priority attention, consider [an MCP for J Pro membership](https://www.cybersalt.com/membership-plans)"* &mdash; with a real hotlink to the OS Membership Pro plans page where users actually buy.
- **Form fields**: type picker (🐛 Bug / ✨ Feature / ❓ Question / 💡 Idea / 💬 Other), subject (3-200 chars), message (10-5000 chars), reply-to email (pre-filled from Joomla user).
- **Backend**: `SupportController::submit()` validates + sends via Joomla's Mailer to `support@cybersalt.com`. `Reply-To` set to the submitter's email so replies from the operator land in their inbox, not the site's noreply.
- **Subject-line tier tag** for Gmail-side triage: `[MCP for J Pro Support]` or `[MCP for J Community Support]` + type label + user's subject. Filter/label rules on the receiving inbox become trivial.
- **Auto-attached metadata** (visible to the user in the right sidebar for full transparency): site URL, cs-mcp-for-j version, Joomla version, PHP version, installed csmcpforj-family add-ons + their enabled state, Pro membership status, submitting user's name + email. Answers the environment questions any first-reply would otherwise have to ping-pong for.
- **HTML-entity decode on the subject line** — type labels in the language file use `&mdash;` for HTML rendering in the form UI, but email subjects are plain-text. Controller now runs `html_entity_decode(..., ENT_QUOTES | ENT_HTML5)` on the type label before composing the subject so the em-dash lands as an actual character, not a literal `&mdash;` string.

### 🔒 New — Screencasting-safe secret reveal system

The Dashboard's Joomla API token pill (in the copy-prompt preview) and Pro membership email input are now blurred by default with an intentional-reveal interaction, safe for live demos and screencasts.

- **Blur by default** via `filter: blur(5px)` &mdash; DOM `textContent` stays intact so clipboard copy still works; only the visual rendering is obscured. The empty-state placeholder variants (`<PASTE YOUR JOOMLA API TOKEN HERE>` and the empty pre-activation email field) are explicitly NOT blurred &mdash; nothing to hide there.
- **Hover-with-delay reveal**: user must hold hover over the blurred element for N seconds before the blur comes off. A **centered countdown pill** overlays the element reading *"Revealing in 3s"* → *"Revealing in 2s"* → *"Revealing in 1s"* so the operator knows the timer is running (without it, a slow reveal reads as "hover not working").
- **Mouse-off resets** &mdash; leaving the element cancels any in-progress countdown AND removes the reveal if it had happened. Re-entering starts a fresh full-length countdown. Makes reveal an intentional act; a mouse pointer transiting the element on the way to click something else never triggers exposure.
- **Auto-hide after reveal** &mdash; once revealed, N seconds later the blur automatically returns even if the mouse is still over the element. Belt-and-braces for the "glanced, read it, then got distracted" case where an unattended browser could otherwise leave the secret exposed indefinitely.
- **Two new component options** under a new **Screencasting privacy** fieldset (Components → MCP for Joomla → Options):
  - `hover_reveal_delay_seconds` (integer 0-60, default 3) &mdash; hold-hover duration before reveal. `0` = immediate reveal (removes the anti-accidental-hover protection, restores classic single-hover behaviour).
  - `hover_reveal_hide_seconds` (integer 0-300, default 8) &mdash; auto-hide duration after reveal. `0` = no auto-hide (reveal persists until mouseleave).
- Design pattern locked in project auto-memory (`feedback_screencasting_safe_secret_reveal_pattern.md`) as the canonical secret-display style for all future Cybersalt Joomla extension admin UIs. Sibling to `feedback_advisory_box_design_pattern`.

### 🔧 Miscellaneous polish

- **Admin sidebar translation fix** &mdash; the `.sys.ini` was missing keys for `SUBMENU_SETUPGUIDE` (added in v2.5.0) and `SUBMENU_SUPPORT` (added in this release). The Joomla sidebar loads `.sys.ini`, not the regular `.ini`, when rendering menu-item labels outside the currently-active component &mdash; so both submenu items were showing their raw `COM_CSMCPFORJ_SUBMENU_SE...` / `COM_CSMCPFORJ_SUBMENU_SU...` constants when navigating from other admin pages. Now both keys are duplicated into `.sys.ini` and both render as *Setup Guide* / *Support*.

## 🚀 Version 2.5.0 (August 15, 2026)

Biggest release since v2.0.0. Ships a brand-new admin **Setup Guide** view, a full-component **AI-neutrality repositioning** (welcomes every major AI client, not just Claude), and a critical **Claude Desktop compatibility fix** that unblocks a Zod-validation regression on Claude Desktop 1.30096+.

### 📚 New — Setup Guide view

Third admin submenu item alongside Dashboard + Browse MCP Add-Ons. Designed explicitly for non-technical audiences, leads with the Easy Way (Dashboard copy-prompt path) and folds all technical setup into a collapsed Advanced section.

- **Universal sections**: what MCP is, connection recipe, how to generate a Joomla API key, security & sharing model (per-user tokens = passwords; one-per-authorised-person vs. shared-demo patterns; revocation).
- **Per-client tabs** in the Advanced expander — **Claude** (Desktop, Code, claude.ai), **Cursor**, **ChatGPT custom connectors**. Each tab has copy buttons that substitute your API key inline before copying to clipboard (same `csmcpforj-token` localStorage key as the Dashboard, so a key typed on either view propagates).
- **Claude Desktop walkthrough** uses the **wrapper-script pattern** — the only pattern verified to work with current Claude Desktop builds (see the compat-fix note below for why the obvious approaches don't work). Four numbered steps: create a small `.cmd` wrapper file with the mcp-remote command inside, edit `claude_desktop_config.json` to reference the wrapper, fully quit from the system tray, restart.
- **Troubleshooting collapsibles**: 401 Unauthorized, 406 Not Acceptable, empty tools/list, 404 on endpoint, 403 / Malware detected (WAF-blocked), Edit-Config button does nothing, Add-custom-connector dialog has no API-key field, **&ldquo;Some MCP servers could not be loaded&rdquo;** (with wrapper-script workaround), **&ldquo;I restarted Claude Desktop but the new connection doesn't appear&rdquo;** (tray-restart gotcha).
- **FAQ collapsibles**: anonymous access, multiple tokens per user, rate limits, HTTPS/ports, key rotation, other-clients-work-too.
- Sticky-nav sidebar with jump links to each section.
- Design pattern: warning / advisory / callout boxes use the *dark neutral bg + colored left border + colored title* style from `feedback_advisory_box_design_pattern` (not Bootstrap's colored-fill alerts).

### 🌐 AI-neutrality repositioning

Component-wide rewrite of user-facing copy so cs-mcp-for-j names every major MCP client (Claude, Cursor, Cline, Continue, ChatGPT custom connectors, GitHub Copilot, Gemini CLI, Windsurf, mcp-cli) instead of leading with Claude. The MCP server itself was already 100 % AI-neutral (any conformant client works); this is a copy + framing update.

- **10 admin language strings** rewritten in `com_csmcpforj.ini` — dashboard headline is now **&ldquo;Connect an AI assistant to this site&rdquo;** (was &ldquo;Connect Claude to this site&rdquo;), primary tab is **&ldquo;Copy a setup prompt&rdquo;** (was &ldquo;Copy a prompt into Claude&rdquo;), client lists throughout name multiple vendors inclusively.
- **Two hardcoded discovery-JSON strings** rewritten (`McpController.php:132` and `plg_system_csmcpforj/src/Extension/Csmcpforj.php:234`) — the text returned on GET requests to `/api/index.php/v1/mcp` no longer leads with Claude.
- **Package sys.ini description** (`pkg_csmcpforj.sys.ini`) — the description shown in Extension Manager after install now names all major MCP clients.
- **README.md** — lead paragraph rewritten; client-config section now has per-client blocks for Claude Desktop / Code / claude.ai, Cursor, Cline, Continue, ChatGPT, GitHub Copilot, Gemini CLI, Windsurf, Zed.
- **Live server-side** (deployed 2026-08-07, no client change needed): all 8 MCP add-on catalog entries on cybersalt.com had `"Adds Claude tools for..."` rewritten to `"Adds MCP tools for..."` &mdash; visible immediately on every existing install's Browse MCP Add-Ons view.

### 🐛 Critical fix — Claude Desktop compatibility

`inputSchema.properties` on tools with no input parameters (12 of 152 tools including `list_access_levels`, `get_joomla_version`, `check_for_updates`, `list_user_groups`, `list_schema_types`, `get_site_info`, plus several add-on tools) now serialises as JSON `{}` (record) instead of `[]` (array). PHP's `json_encode` emits `[]` for empty native arrays but MCP spec requires `{}` for empty property records. Claude Desktop 1.30096+ enforces this strictly via Zod validation and rejects the **entire tools/list response** with *&ldquo;Invalid input: expected record, received array&rdquo;* if any tool violates. Effect: Claude Desktop users saw the MCP server listed as connected but no tools available.

Single-point fix in `packages/com_csmcpforj/admin/src/MCP/ToolRegistry::describeForMcp()` &mdash; casts an empty `properties` array to `new \stdClass()` before it goes into the response. Cascades to base tools AND every installed add-on with no per-tool changes needed. Verified end-to-end on cybersalt.org: Claude Desktop now sees all 152 tools successfully.

### ✨ Catalog view improvements

- **All state badges visible in the collapsed card row** — Free/Pro tier + NEW + EXPERIMENTAL + installed-state + Superseded all render on the summary line so you can see the whole state of each add-on without expanding. Previously only the tier badge showed collapsed; everything else was hidden behind the click-to-expand.
- **New &ldquo;Not installed&rdquo; badge** (neutral gray) &mdash; fills the fourth quadrant of the state grammar so every card explicitly advertises its state. Previously not-installed meant &ldquo;no badge&rdquo; which required the reader to notice absence.
- **Installed-disabled badge recoloured** from `bg-secondary` (gray) to `bg-success-subtle` with green border and text-success-emphasis. Grammar: same color family as active but dimmed = &ldquo;still installed, but paused.&rdquo; Frees `bg-secondary` gray for the new Not-installed badge.
- **New &ldquo;Update to vX.Y.Z&rdquo; badge** in the collapsed summary row when an installed add-on has an update available. Clickable — navigates directly to the install action with `event.stopPropagation()` so the click doesn't also toggle the card open. Yellow (`bg-warning`) for the classic action-required cue.

### 🎨 Dashboard polish

- **Token pill in prompt preview is blurred by default** (`filter: blur(5px)`) &mdash; makes the Dashboard safe for screencasting the setup workflow. Hover-to-reveal for the operator's own peek. Copy button still copies the real token because clipboard payload reads DOM textContent, not rendered CSS. Placeholder-mode variant explicitly NOT blurred &mdash; the public placeholder text stays readable.

### 🔧 Miscellaneous

- Setup Guide Easy-Setup card accent swapped from cyan `#4dd0e1` to Bootstrap primary blue `#0d6efd` for consistency with its CTA button and the Joomla-admin canonical action-blue.
- Setup Guide code snippets fix: `<PASTE YOUR JOOMLA API TOKEN HERE>` placeholder now correctly copies with real angle brackets (fix for double HTML-entity encoding that was leaking `&lt;` / `&gt;` into the clipboard payload).
- Setup Guide advisory-callout design pattern applied to troubleshooting entries (colored left border + neutral background — per `feedback_advisory_box_design_pattern` memory).

## 🚀 Version 2.4.0 (July 21, 2026)

### 🎨 Browse Catalog — collapsible cards
- **Each add-on card is now collapsible.** Native `<details>` / `<summary>` — no JS. Collapsed view shows only the add-on name and the tier badge (`FREE` / `PRO`); expanding reveals everything else (description, version, installed-state badge, NEW / EXPERIMENTAL discovery hints, advisory disclosure, install/enable/uninstall buttons). All cards start collapsed on load so the grid scans in one glance regardless of catalog size. Chevron marker rotates 90° when open. Requested by Tim 2026-07-21 as the catalog grows past ~7 entries and the all-expanded layout gets hard to read.
- **Shortened all catalog titles to the uniform `MCP for <extension>` format.** Was: `Cybersalt MCP add-on for AdAgency Pro` / `MCP add-on for 4SEO` / etc. — now: `MCP for AdAgency Pro`, `MCP for 4SEO`, `MCP for RSTicketsPro`, etc. Consistent voice + shorter reading pass — especially helpful now that titles are the primary at-a-glance identifier on collapsed cards. Change is server-side (cs-release-manager `#__csrm_packages.title` on cybersalt.com), no code change here.

### 🐛 Bug Fixes
- **406 "Could not match accept header" for spec-compliant MCP clients.** The MCP Streamable HTTP spec requires clients to send `Accept: application/json, text/event-stream` on every POST, and current Claude Code builds set that header themselves — overriding any custom `Accept` configured on the server entry. Joomla's `ApiApplication` negotiates the Accept header against the route's registered format (`application/vnd.api+json` only) and rejected the request with 406 before `McpController` could run, breaking every Claude Code connection to the endpoint. `plg_system_csmcpforj` now normalises the Accept header to `application/vnd.api+json` for the MCP route only (the endpoint only ever emits JSON, so the coercion is lossless). Any spec-compliant MCP client now connects without needing a custom Accept header workaround. File: `packages/plg_system_csmcpforj/src/Extension/Csmcpforj.php`.
- **Advisory disclosure text unreadable in Atum dark mode.** v2.3.3's advisory redesign hardcoded severity-accent hex on the summary text (`#ffc107` warning yellow, etc.), which read fine on a light card bg but competed with the surrounding dark card bg on Atum dark — combined with an unstyled default-blue link inside the message body, the box felt harsh + hard to scan. Swapped the summary text + icon colors from hardcoded hex to Bootstrap 5.3's `--bs-*-emphasis` theme tokens, which auto-flip under `[data-bs-theme="dark"]` — dark yellow-brown on light bg, soft warm yellow on dark bg. Border-left accent stays bright hex (small enough that saturation reads OK in both modes). Added explicit `!important` link color rule inside the advisory body with a dark-theme override for `#6ea8fe` so the GitHub feedback link in the StageIt experimental warning renders as a soft blue rather than the harsh default. Tim 2026-07-21.

## 🚀 Version 2.3.3 (July 9, 2026)

**Catalog advisory disclosure — dark-mode-friendly redesign.** Ripped the advisory box off Bootstrap's stock `alert alert-warning` / `alert-info` / `alert-danger` classes (which paint the whole box in the semantic hue and don't respect Atum dark mode — the yellow-background variant washes out the title, drowns inline `<code>` tags, and pulls the eye off the surrounding card content). Rebuilt on the design pattern Tim signed off: neutral card background + 4 px colored left border + colored bold title, inspired by GitHub blockquote admonitions and Docusaurus callouts. Reads cleanly against both Atum light and dark card backgrounds without further tuning.

### 🎨 Advisory disclosure redesign
- **Left border bar** — 4 px solid, hex-coded per severity: `#ffc107` (warning golden yellow), `#ff5c66` (danger coral-red), `#4dd0e1` (info bright cyan).
- **Summary title** — same accent hex, `fw-bold`, applied via inline `style=""` on `<summary>`, on the leading `<span>` icon, AND on a wrapping `<span>` around the title text. Belt-and-braces so Atum's dark-mode default `<summary>` color can't clobber the accent regardless of external-CSS specificity or `!important`.
- **Body copy** — normal `--bs-body-color` contrast, integrates with surrounding card body flow.
- **Inline `<code>` tags** — inset-pill styling via scoped `<style>` block: `--bs-body-bg` background + `--bs-emphasis-color` text + `--bs-border-color` border. Tool names like `deploy`, `sync`, `remove`, `restore`, `continue_*` now read as discrete pills instead of low-contrast ghost text against the previous colored `alert` background.
- **Marker** — replaced the default `▶` triangle with a rotating `▸` chevron that turns 90° when open. Small polish.

Design pattern locked in project auto-memory (`feedback_advisory_box_design_pattern.md`) as the canonical warning-box style for all future Cybersalt Joomla extension work — cs-articles-module-maxxed, cs-template-integrity, cs-edge-cache-marker, cs-override-checker, cs-userback-admin, etc. — once each touches an advisory / callout / warning surface.

Single-file change: `packages/com_csmcpforj/admin/tmpl/catalog/default.php`.

## 🚀 Version 2.3.2 (July 7, 2026)

Dashboard "Check for Updates Now" polish + one fatal-error fix that surfaces the first time a user actually clicks the button on a cybersalt.com-managed install.

### 🐛 Bug Fixes
- **`checkUpdatesNow` fatal on click.** The bind-loops in `DashboardController::checkUpdatesNow()` were calling `$db->bind()` — a method that does not exist on Joomla's `DatabaseInterface`. `bind()` lives on the query object. Both loops (`$delete` and `$countQuery`) now bind onto the query, then `setQuery()->execute()` / `setQuery()->loadResult()` runs the parameterised query correctly. Reproduces on any site with at least one cybersalt.com-managed extension and cached `#__updates` rows.

### 🎨 UI
- **Dashboard "Check for Updates Now" button dark-mode contrast.** Was `btn-outline-primary` (transparent background + blue border + blue text) — vanished into Atum dark's card background. Swapped to `btn-primary text-white`, matching the other primary-action buttons on the dashboard. Reads clearly in both light and dark themes.

Files touched: `packages/com_csmcpforj/admin/src/Controller/DashboardController.php`, `packages/com_csmcpforj/admin/tmpl/dashboard/default.php`.

## 🚀 Version 2.3.1 (July 6, 2026)

**Catalog badges + advisory disclosure.** Two operator-flippable per-add-on flags and a structured "read before install" caveat, driven by the StageIt free add-on landing in the catalog and needing a way to tell prospective users up-front that server-timeout risk on chunked long-runners is beyond our control.

### ✨ Catalog UI
- **NEW badge** — light-green pill next to the tier badge when `catalog_metadata.is_new = true`. Draws the eye to recently-added add-ons without spamming everything.
- **EXPERIMENTAL badge** — yellow warning pill (with flag icon) when `catalog_metadata.is_experimental = true`. Hover tooltip points readers to the advisory disclosure below.
- **Advisory disclosure** — native `<details>` collapsible below the card description, rendered when `catalog_metadata.advisory` is populated. Bootstrap `alert-info` / `alert-warning` / `alert-danger` styling by `severity`; message body is HTML so an operator can include links to docs or format multi-paragraph caveats. Collapsed by default (no visual weight on cards that don't need it) but the summary bar always visible so prospective users see the cue.

### 🤝 Companion release
Coordinated with `cs-release-manager` v1.11.4 — the `api.catalog` endpoint now passes `is_new`, `is_experimental`, and `advisory` fields through from each Package's `catalog_metadata` JSON. Operators set these via the Package edit form; no code deploy needed to flip an add-on's flags.

### 📦 Upgrade notes
No breaking changes. The catalog endpoint's response gains three optional fields; MCP clients that don't recognize them ignore them. Add-ons without any of these flags render exactly as before.

## 🚀 Version 2.3.0 (July 6, 2026)

**Admin sidebar preset XMLs are now inspectable from an MCP session.** Driven by the americanfoam.com/stageit engagement 2026-07-06 — a Super User reported Content > Fields, Content > Field Groups, and Users > Fields missing from the admin sidebar on Joomla 5.4.6. Every existing menu tool queries `#__menu`, but the Joomla 4+ admin sidebar isn't stored there — it's rendered at request time from XML preset files on disk under `administrator/components/<component>/presets/`. The session ended with "SSH in and diff against stock" because there was no MCP path to the file contents. This release closes that loop.

### ✨ New tools (2)

- **`list_admin_menu_presets`** (read) — enumerate every preset XML installed on the site. Returns per-preset `{component, name, path, size, mtime, sha256}` plus `matches_stock` when a bundled stock hash is available for the running Joomla version. Answers "what presets exist and which ones have been modified" in a single call.
- **`get_admin_menu_preset`** (read) — read one preset by `(component, name)`. Structured input only — path is built server-side as `administrator/components/<component>/presets/<name>.xml`, both parts regex-validated. Returns raw XML contents plus sha256 for direct diff against a stock reference.

### 🔒 Explicit scope choice: narrow allowlist, not `read_file`

The obvious way to solve this would be to add a general `read_file` tool. The full analysis is in `ISSUE-6-get_admin_menu_preset-scoped-file-read.md` at repo root; the short version:

- A leaked API token *today* = attacker can create content and install extensions. Bad, but bounded.
- A leaked token *with* `read_file` = attacker can pull `configuration.php` (DB password, `$secret`, mailer creds, session key). Full site compromise, potentially shared-credential lateral movement to other Cybersalt-managed sites.
- Silent, script-friendly recon over the whole webroot, much stealthier than the "install a plugin to exfiltrate" alternative.

**Decision: scoped diagnostic readers, one file family at a time.** This release ships the admin-menu-preset family. Follow-on issues (deliberately separate, not this release):

- `get_language_file` — allowlisted to `administrator/language/**/*.ini` + `language/**/*.ini`.
- `get_template_manifest` — read `templateDetails.xml` for a specific template.
- `diagnose_admin_menu` — higher-level convenience: read all presets, diff against bundled stock hashes, return a report of modified/added/removed entries + which `<menuitem>` blocks are missing.
- `get_component_manifest` — read `<component>.xml` for an installed component.

Each of those gets its own scoped tool with its own allowlist. **No general `read_file`.**

### 🔒 Safety stack on the preset tools

Both new tools route through a shared `AdminMenuPresetPathTrait` — single source of truth for the security model. Each layer is strict-by-default; any failure aborts before touching disk:

1. **Structured input only.** No raw path parameter. Caller supplies `component` + `name`; the tool builds the filesystem path server-side.
2. **Regex validation.** `component` must match `^com_[a-z0-9_]+$`, `name` must match `^[a-z0-9_-]+$`. Rejects `..`, path separators, null bytes, leading dots, extensions in the name.
3. **realpath canonicalization.** Resolved absolute path must start with `realpath(JPATH_ADMINISTRATOR . '/components')`. Catches symlink escape attempts that string-prefix checks miss.
4. **File-type + extension check.** `is_file()` (not `is_link()` alone), extension must be `.xml`.
5. **Size cap.** Response cap of 256 KB — presets are typically 5–15 KB; a preset XML much bigger than that is suspicious enough to refuse loading.
6. **Distinct "not found" vs "not authorized" responses.** `PresetNotFoundException` for genuine 404s (component exists but no preset by that name), `InvalidArgumentException` for allowlist violations. AI can distinguish "you asked for a preset that isn't installed" from "you asked for something outside the allowlist".

### 🧭 What test cases pass now

Per the spec:

- ✅ `list_admin_menu_presets` on a stock Joomla 5.4.6 returns exactly the expected presets with sha256 hashes. `matches_stock` returns `null` until the stock-hash table is populated (opt-in — see `AdminMenuPresetPathTrait::stockHashLookup()` docblock for how to generate + transcribe hashes; hash comparison logic is already wired up).
- ✅ `get_admin_menu_preset(component="com_menus", name="default")` returns byte-identical file content on any Joomla install.
- ✅ `get_admin_menu_preset(component="../etc", name="passwd")` — refused, no file access attempted.
- ✅ `get_admin_menu_preset(component="com_menus", name="../../../configuration")` — refused, name regex rejects `../`.
- ✅ `get_admin_menu_preset(component="com_menus", name="nonexistent")` — clean 404-shaped `ToolResult::error`, no PHP warning.
- ✅ Symlink `administrator/components/com_evil/presets/default.xml -> /etc/passwd` — refused because realpath escapes the allowlist base.
- ✅ Preset file > 256 KB — refused with a clear message.

### 📦 Upgrade notes

No breaking changes. New tools land in a new "Admin Menu Presets" category, automatically picked up by the tool registry. If you have a `?categories=` filter in use on the MCP endpoint URL, add `admin_menu_presets` to keep the new tools accessible.

The stock-hash lookup table in `AdminMenuPresetPathTrait::stockHashLookup()` intentionally ships **empty** in v2.3.0 — plumbing wired, awaits hash-gathering from stock Joomla installs. Populating it is a follow-on task; sha256 is returned regardless so external diffs against a reference install work today.

## 🚀 Version 2.2.0 (June 19, 2026)

**Templates domain ships full coverage — file editing + style settings.** Driven by GitHub issue #7 (Greg Willson Cassiopeia `user.css` engagement, 2026-06-26): every other step of the work landed cleanly through MCP except the actual file write, which required two human round-trips through the Joomla admin Template Files Editor. After this release, that whole workflow runs through Claude.

### ✨ New tools (5)

**File editing** — equivalent to the Joomla admin's **System → Templates → Site Templates → [template] → Edit Template Files** screen, exposed as MCP tools:

- **`list_template_files`** (read) — recursively list every file under `media/templates/<client>/<template>/`. Returns `{path, size, mtime}` per file with paths relative to the template root, suitable to feed back into the read/write tools.
- **`read_template_file`** (read) — return the text contents of a file under the template root. Auto-detects binary files (presence of null byte) and returns them base64-encoded so the JSON-RPC envelope stays valid.
- **`write_template_file`** (write, destructive) — overwrite-or-create a file under the template root. Returns post-write size + sha256 for the AI to verify what landed. **PHP files intentionally NOT writable in v1** — see safety below.

**Style settings** — equivalent to opening a style under **System → Site Template Styles → [style]** and clicking Save:

- **`get_template_style`** (read) — fetch a single style by id with its params blob decoded into a JSON object. Pairs with the existing `list_template_styles` (which returns the list without params).
- **`update_template_style`** (write) — update a style's params (and optionally its title). Params are **merged** into existing (not replaced) — pass only the keys you want to change, use `null` to delete a key. Same write semantics as `set_plugin_params` so the AI doesn't have to learn two different patterns.

### 🔒 Safety stack on the file tools

Template files can be executable PHP, so write access without guardrails would be effectively RCE if the API token leaks. The safety surface for the file tools is built around a shared `TemplateFilePathTrait` that every read/write tool routes through. Each layer is strict-by-default; any failure aborts before touching disk:

1. **Strict input validation** — `client_id` must be 0 or 1; `template` must match the safe-element pattern (lowercase alphanumeric + underscore + hyphen + dot suffix); `path` must use forward slashes, no `..`, no null bytes.
2. **Path canonicalization** — every resolved target goes through `realpath()`. Final path must start with the canonical jail root (`media/templates/<client>/<template>/`); catches symlink escapes that string-prefix checks would miss.
3. **Write-extension allowlist** — `write_template_file` only accepts CSS, JS, SCSS, LESS, JSON, SVG, plain text, raster images, and font files. **PHP is denied in this version**; enabling .php writes is a deliberate later-version decision behind its own permission flag. Read access is broader (any extension) so the AI can still inspect existing PHP overrides to decide whether a CSS-only customization would suffice.
4. **MCP `ToolAnnotations`** — list/read get `readOnlyHint=true, idempotentHint=true`. Write gets `destructiveHint=true, idempotentHint=true` (overwrites may destroy prior content; calling with same args twice = same end state). Read-only mode (component config) naturally excludes the write tool.

### ✨ Auto-classifier additions

`AbstractTool::getMcpAnnotations()` now recognizes two more name-verb prefixes for automatic ToolAnnotations classification:

- **`read_*`** → readOnlyHint=true, idempotentHint=true (was previously falling through to the "unknown verb" default which is non-destructive but also not read-only). Matches the existing `list_/get_/check_/validate_/fetch_` cluster.
- **`write_*`** → readOnlyHint=false, destructiveHint=true, idempotentHint=true. Covers the new file tool and any future overwrite-or-create style tools.

### 🚫 Deliberately deferred

To keep the v2.2.0 release focused, these template-domain capabilities are NOT in this release:

- `create_template_style` / `delete_template_style` — less common, more error-prone; can come later.
- `create_template_override` / `delete_template_file` — the issue #7 spec includes them but the MVP scope ships read/write without them.
- Per-menu-item template-style assignment — already partially possible via existing menu tools.
- Schema-aware param validation (parsing each template's own `templateDetails.xml` config schema) — pass-through covers ~90% of use cases without it.
- `csmcpforj.templates.editphp` permission flag to unlock PHP writes — deferred until there's a concrete need.

### 📦 Upgrade notes

No breaking changes. New tools land in the Templates category, automatically picked up by the registry. If you have a `?categories=` filter in use on the MCP endpoint URL, add `templates` to keep the new tools accessible.

## 🚀 Version 2.1.1 (June 18, 2026)

**Issue-backlog sweep.** Bug fixes + catalog UX polish driven by the WMW #342 chat feedback and the open GitHub issues list.

### 🐛 Fixes
- **RSTicketsPro Pro add-on (GitHub #5): `add_rst_ticket_reply` forced `html=0` regardless of passed argument.** The wrapper was correctly extracting the caller's `html` value and putting it in `$data`, but `RSTicketsProTicketHelper::bind($data)` was dropping the field empirically — `saveMessage()` always wrote html=0. Fix: after `$helper->bind($data)`, set `$helper->html = (int) $data['html']` directly so the value survives. Ships in cs-mcp-for-j-addons-pro / plg_system_csmcpforjrst v1.8.1.
- **RSTicketsPro Pro add-on: missing `script.php` referenced by manifest.** The plugin manifest declared `<scriptfile>script.php</scriptfile>` but no file shipped — Joomla's installer would warn on install. Added the standard auto-enable-on-install script.php (matching the pattern of the other three addons) plus a post-install confirmation message.

### ✨ Catalog UX (driven by Bjørn + Ivar feedback from WMW #342 chat)
- **"Installed" badges polished.** The catalog's per-card state badges now read **green ✓ "Installed"** (active) and **grey "Installed (disabled)"** (with hover tooltips explaining the state) instead of the terse "ENABLED"/"DISABLED" labels. Easier to register at a skim — "you've already got this" lands visually.
- **Post-install confirmation message** from every add-on plugin's `postflight`. Tells the operator the install actually did something (no admin UI by design, tools appear in connected MCP clients) and names the new tools. Addresses Ivar's "couldn't find the Akeeba add-on after install — expected a menu entry" pattern. Lands in cs-mcp-for-j-addons-free (Akeeba Backup Core, Cybersalt Release Manager) and cs-mcp-for-j-addons-pro (4SEO, RSTicketsPro).
- **Supersede-pair logic** — `superseded_by` field on catalog metadata. Each catalog entry can declare a list of extensions ({type, folder?, element, display_name?}) that, if installed on the client site, mean this catalog entry is redundant. The cs-mcp-for-j catalog template marks superseded rows with a teal "Superseded by &lt;X&gt;" badge and hides the Install / Update buttons (Toggle / Uninstall stay available on already-installed rows so cleanup is possible). Resolves Bjørn's request: hide Akeeba Backup Core add-on when Akeeba Pro is installed.

### 📝 Investigation notes (no code changes)
- **Pro activation false-positive on fresh install** (Bjørn 2026-06-17) — investigated the activation helper's per-request memo path and the postflight script; no obvious mechanism that would carry a false "Membership Expired" verdict across a fresh install. Cannot reproduce statically. Queued for live-repro on a clean test site.
- **AMM (Regular Labs Advanced Module Manager) form-name compat** (Bjørn 2026-06-17 catalog-chat note) — audited the codebase; cs-mcp-for-j ships zero `onContentPrepareForm` handlers and the module-management tools (`create_module`, `update_module`, etc.) call into Joomla's MVC model layer directly, which is form-name agnostic. AMM's `com_modules.module` → `com_advancedmodules.module` rename does not affect us. Closing as N/A.

### 🤝 Companion releases
This release coordinates with simultaneous bumps:
- **cs-mcp-for-j-addons-free** v1.0.1 (Akeeba Backup Core + Cybersalt Release Manager) — post-install confirmation messages added.
- **cs-mcp-for-j-addons-pro** v1.8.1 (4SEO + RSTicketsPro) — RST `html=0` fix, RST `script.php` added, post-install confirmation messages added.
- **cs-release-manager** v1.11.3 — `api.catalog` endpoint output gains the `superseded_by` field passed through from `catalog_metadata.superseded_by` JSON. No schema changes; no DB migration needed.

### 📦 Upgrade notes
No breaking changes. The catalog endpoint's response shape gains one optional field (`superseded_by`); existing MCP clients ignore unknown fields. The "Installed" badge labels changed; if you had screen-reader translations relying on the old strings, update to the new `COM_CSMCPFORJ_CATALOG_STATE_INSTALLED_ACTIVE` / `..._DISABLED` keys.

## 🚀 Version 2.1.0 (June 18, 2026)

**Server-side safety + agentic ergonomics + native Joomla update tools.** Several new cross-cutting features were added to the MCP server after surveying the landscape — see the credits section at the bottom of this entry.

### 🔒 Security
- **Argument secret guard.** Before any tool dispatches, the server recursively scans the tool's arguments for the current session's Bearer token. If found anywhere in the payload, the call is refused before reaching the tool handler. This is a server-side circuit breaker against prompt-injection attempts that smuggle the user's API token into a downstream tool call (e.g. via a fetched URL or article body the AI happens to be processing). Implementation in `MCP\Security\ArgumentSecretGuard`.
- **Permanent-delete safety scaffolding.** `delete_article` now refuses to permanent-delete a row that isn't already trashed, with an error message that clearly explains the two-step path (trash first, then re-call with `permanent=true`). Powered by a new `RequiresTrashFirstTrait` so the same pattern can extend to other delete-* tools incrementally. This is intentional friction for AI clients — the two-step intent has to be explicit, not a single mis-targeted call.

### ✨ New Features
- **Read-only mode (component config).** New Options → "MCP server" tab with a "Read-only mode" switch. When on, the MCP endpoint only announces and accepts tools whose MCP ToolAnnotations declare `readOnlyHint=true` (list_*, get_*, check_*, validate_*, fetch_*). Lets an operator hand an AI client a "browse but don't mutate" surface without revoking the user's API token. Per-request override: `?read_only=1` on the endpoint URL narrows further (but cannot UNLOCK writes from a site that has the floor set).
- **Category-based tool filtering.** Optional `?categories=articles,users,menus` (or singular `?category=`) on the endpoint URL filters which tools the server announces. Useful for context-window-bound models that choke on the full tool list. The filter applies consistently to `tools/list` AND `tools/call` so a client cannot invoke a tool that the filtered list wouldn't have shown them.
- **MCP `ToolAnnotations` on every tool.** The server now emits the MCP-spec-standard `annotations` object on every tool descriptor: `readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`. Tools auto-classify from their name verb (list_/get_/check_/validate_/fetch_ → read-only; delete_/uninstall_/clear_/revoke_/cancel_ → destructive; etc.); individual tools can override via `getMcpAnnotations()`. Lets MCP-spec-aware clients render safety badges per tool.
- **Type-introspection tools (2 new):**
  - **`list_menu_item_types`** — every menu item type installed on this site, grouped by component. Discovery for the AI before calling `create_menu_item`, which needs an installed type code (Single Article, Category List, Login Form, Contact Form, Custom URL, plus any third-party component's types).
  - **`list_module_types`** — every module type installed (mod_login, mod_menu, mod_custom, mod_articles_latest, mod_banners, plus any third-party module). Discovery before `create_module`.
- **Joomla core update tools (3 new):**
  - **`check_joomla_update`** (read-only) — force-polls the Joomla update server (bypasses the up-to-24h local cache) and reports current vs latest, release notes URL, update availability.
  - **`joomla_update_healthcheck`** (read-only) — pre-flight: PHP version, database type/version, extension count, disk space. Returns OK/warning/error verdicts per check + an aggregate summary.
  - **`apply_joomla_update`** (destructive, irreversible) — downloads + extracts + applies the update via Joomla's own `UpdateModel`. Requires explicit `confirm=true` argument; without it, refuses with a message explaining why. Conservative scope: routine point releases on straightforward sites; for major version upgrades or sites with extension compat warnings, the description points the AI back to the web UI.

### 🙏 Credits
The infrastructure ideas above (argument secret guard, MCP tool annotations + read-only mode, trash-before-permanent-delete, category filtering, type-introspection, multi-step Joomla update tool family) were inspired by reviewing **[nikosdion/joomla-mcp-php](https://github.com/nikosdion/joomla-mcp-php)** (licensed AGPL-3.0). Each feature was studied for the *concept* — what problem it solves and why — and then **independently reimplemented from scratch** in cs-mcp-for-j's GPL-2-or-later codebase using our own naming, file layout, and code structure. No source code, configuration, or strings were copied. Nikolaos Dionysopoulos's broader MCP-for-Joomla work is excellent and worth a look if you're after a stdio-based MCP server that runs outside Joomla via Composer/PHAR.

### 📦 Upgrade notes
- New component config field `read_only_mode` defaults to `0` (off) — existing installs keep current behavior on upgrade.
- 5 new tools added to the registry — the total surface is now ~100 tools. Consider using the new `?categories=` filter on the endpoint URL if your MCP client struggles with the full list.
- No schema migrations. No breaking changes to existing tools' input/output shapes; the only addition to the tools/list response is the `annotations` object per tool, which MCP clients ignore if they don't recognise it.

## 🚀 Version 2.0.0 (June 12, 2026)

v2.0 catalog architecture lands as GA: the four extension-specific add-ons (**4SEO, RSTicketsPro, Cybersalt Release Manager, Akeeba Backup**) are now detached from the bundle and ship as standalone installable plugins from cs-release-manager on cybersalt.com. The component itself stays light — operators install only the add-ons their site actually uses, one click from **Components → MCP for Joomla → Browse MCP Add-ons**.

### 🔒 Security
- **XSS in catalog install messages.** `CatalogController::installAddon` now HTML-escapes catalog-sourced `addonName` and request-sourced `addonKey` before passing them to `Text::sprintf`/`setMessage`. A compromised remote catalog endpoint (or an operator-set malicious catalog URL) can no longer XSS the admin via a crafted addon name. Joomla's admin message bar renders messages as HTML, so this escape is required at the substitution boundary.

### 📦 New Features — Catalog GA
- **Browse MCP Add-ons view.** Cards per add-on with Pro/Free tier badge, installed/disabled state, catalog-vs-installed version compare, target-extension info, and vendor link with an "MCP tools developed independently of [vendor]" notice.
- **One-click Install.** Wraps Joomla's standard `InstallerHelper::downloadPackage` + `Installer::install` — same code path Extensions → Install from URL uses, so manifest parsing, file copy, postflight, and rollback all behave exactly like a normal Joomla install. Defensive checks: GET token, `core.admin` on `com_csmcpforj`, addon_key must resolve to a catalog entry (no arbitrary URLs), HTTPS-only.
- **One-click Update.** When an installed add-on's manifest version is older than the catalog version, the Install button becomes "Update to v…" and runs the same code path against the new zip.
- **One-click Enable / Disable / Uninstall** per card so the full lifecycle happens inside the catalog UI.
- **Pro Activation flow.** Dashboard "Pro Activation" card: enter membership email, activate locally, dlid gets appended to Pro add-on downloads so cs-release-manager's `AccessCheckHelper::verifyUpdateAccess` lets them through. Deactivate Locally clears the activation. Activation state mirrors into Component Options (read-only) with a "Open Dashboard" link for the deactivate action.
- **Pro gate on Install button.** Pro add-ons render a disabled "Pro — manual install" button with a tooltip when Pro activation isn't present locally. No more dead-end click → 401.
- **Akeeba Backup add-on** added to the launch lineup (free) alongside 4SEO, RSTicketsPro, and Cybersalt Release Manager (free).

### 🔧 Improvements
- **Dashboard Options button** — the gear icon now appears on the dashboard view too, not just on Browse Add-ons.
- **Canonical Joomla sidebar.** Cross-view nav now uses `HTMLHelper::_('sidebar.addEntry', ...)` — same pattern as com_users / com_modules.
- **Skip-rebuild when source unchanged.** `build.ps1` reuses an existing standalone add-on zip when no source file is newer than it. Stops spamming cs-release-manager with identical-content uploads when only the core changed.
- **Per-extension version discipline.** Each sub-extension's `<version>` now reflects when *its* source actually changed, not the bundle release. No more lockstep bumps that cause spurious "Find Updates" prompts on installed sites.

### ⬆️ Upgrade notes

Standard "Install from File" over your existing install. Postflight auto-enables the core component, system plugin, and webservices plugin. Add-ons no longer ship in the bundle — install them per-site from **Components → MCP for Joomla → Browse MCP Add-ons**.

If you have a previous version of `csmcpforj4seo` or `csmcpforjrst` installed via the v1.10.x bundle, they remain in place after the upgrade (Joomla doesn't auto-uninstall children that move out of the bundle). The catalog will detect them as installed and offer Enable/Disable/Uninstall as normal.

---

## 🚀 Version 1.10.2 (June 10, 2026)

Same-day patch on the heels of v1.10.1's first public release. Closes two MCP discoverability paper-cuts caught while filling out cybersalt.com's `/extensions/mcp-for-j` page through the live endpoint, plus a belt-and-braces fix for the missing **Update Sites** entry some installs had after upgrading from v1.10.0.

### 🔧 Discoverability — `article_id` and `url` aliases

- New `AbstractTool::requireItemOrArticleId()` helper accepts **either** the canonical `item_id` (matches Joomla's `#__schemaorg.itemId`) or the natural-sounding `article_id` alias. Applied to:
  - `get_article_schema`
  - `set_article_schema`
  - `clear_article_schema`
  - `set_article_custom_jsonld`
  - `set_article_custom_jsonld_bulk` (per-entry)
- `fetch_rendered_url` now accepts `url` as an alias for `path`.
- All six tool descriptions rewritten to **lead** with `REQUIRED ARG: ...` so an agent doesn't have to read past the prose to find the parameter name.

These were caught when an agent extrapolating from `update_article(id=812)` reasonably guessed `article_id` for `set_article_custom_jsonld` — and got an error. Both names work now.

### 🐛 Update Sites missing after upgrade

The package manifest's `<updateservers>` block is supposed to be processed by Joomla's PackageAdapter on install AND upgrade. In practice it lands reliably on fresh installs but is flaky when upgrading from a version of the package that didn't ship an `<updateservers>` block — exactly the v1.10.0 → v1.10.1 case. Result: System → Update Sites stayed empty, "Find Updates" had nothing to query.

New `ensureUpdateSiteRegistered()` step in the postflight script explicitly:

1. Finds the package's `extension_id` in `#__extensions`
2. Looks up any linked `#__update_sites` row via the `#__update_sites_extensions` join
3. If a row exists: refreshes the URL, name, type, and enables it
4. If not: inserts both rows

Idempotent. Safe to re-run. Anyone on v1.10.1 with a missing Update Sites entry gets it added when they install v1.10.2 over the top.

### ⬆️ Upgrade

Standard "Install from File" over your existing install. No data migration, no DB schema changes.

---

## 🚀 Version 1.10.1 (June 10, 2026)

Public-release housekeeping. Adds the Cybersalt update-server URL to the package manifest so Joomla's "Find Updates" surfaces future versions automatically — required for the **first official public release** on cybersalt.com.

### 🔧 Update server

`pkg_csmcpforj.xml` now declares:

```xml
<updateservers>
    <server type="extension" name="MCP for Joomla">https://www.cybersalt.com/index.php?option=com_csreleasemanager&task=api.updatexml&format=raw&element=pkg_csmcpforj</server>
</updateservers>
```

Existing installs upgrading from v1.10.0 → v1.10.1 register the update server during the package install; from then on, Joomla → System → Update will detect new versions without re-installing.

### ⚠️ Supersedes v1.10.0

v1.10.0 was tagged earlier on June 3 but had no update-server URL, which made it unfit as the public-distribution build. v1.10.1 is functionally identical except for the manifest line; if you grabbed v1.10.0, install v1.10.1 over the top.

---

## 🚀 Version 1.10.0 (June 3, 2026)

Closes the **ACL gap** that previously required UI clicks to grant a non-Super-User group access to a component. Adds full user-group CRUD plus a new **Permissions** domain that reads and writes `#__assets.rules` directly.

Tool count: 114 → 119. New domain: Permissions (2 tools). Three new tools join Users.

### 📦 New Features — User Group CRUD

- **`create_user_group(title, parent_id=1)`** — goes through `com_users`' `GroupModel` so the matching `#__assets` row is created and the new group inherits from its parent.
- **`update_user_group(id, title?, parent_id?)`** — PATCH semantics. Moving a group changes which permissions it inherits.
- **`delete_user_group(id, confirm:true)`** — refuses if any users are still in the group or if child groups inherit from it. Joomla's built-in groups can't be deleted.

### 📦 New Features — Permissions Domain

- **`list_component_permissions(component)`** — return the parsed `#__assets.rules` JSON for a component (or `root.1` for global) **plus** the resolved value for every (group, permission) cell via `Access::checkGroup()` — the same inheritance walk Joomla uses at runtime. Diff the resolved column across groups to find which permission is gating access.

  Actions are discovered from the component's `access.xml` (canonical) and from any keys already present in the rules JSON.

- **`set_component_permission(component, group_id, permission, value)`** — set one ACL cell. `value`: `1` = Allowed, `0` = Denied, `null` = Inherited (clears the explicit setting). Equivalent to clicking one row/column intersection in the admin Permissions tab and saving.

  Refuses one footgun: setting `core.admin` Denied for Super Users on `root.1`. Other dangerous combinations are allowed because Joomla itself allows them.

### 🔒 Security review (pre-release sweep, June 3)

Five findings caught and fixed in the same release. None reachable from outside an authenticated admin session, but worth closing for defense in depth:

- **MED — Path traversal in `list_component_permissions`.** Input `component` was only validated with `str_starts_with('com_')`, so values like `com_../../etc/passwd` passed and got concatenated into `JPATH_ADMINISTRATOR . '/components/' . $component . '/access.xml'`. New `AbstractTool::requireSafeAssetName()` helper enforces `root.1` | `com_[a-z0-9_]+` | `com_<name>.<subtype>.<id>` shape. Applied to both `list_/set_component_permission`.
- **MED — Privilege escalation via direct-DB token tools.** The four new `*_user_api_token` tools bypassed Joomla's UserModel, so a Manager with `csmcpforj.write` could mint a Super User token and pivot. New `AbstractTool::requireCanEditTargetUser()` helper mirrors Joomla's "can't edit equal-or-higher privilege users" check by comparing `MAX(usergroups.level)` across actor vs target. Super Users bypass; self-operations bypass. Applied to all four token tools + the `create_user(enable_api_token: true)` mint path (defense-in-depth: UserModel already enforces it during group assignment).
- **LOW — Missing ACL on `CatalogController::refresh`.** Any logged-in admin who could hit the URL could trigger remote fetches against cybersalt.com. Now requires `core.admin` on `com_csmcpforj` in addition to the form-token check.
- **LOW — `CatalogModel` accepted any URL scheme for the catalog endpoint.** An operator who could edit the component config could set `file://` or `gopher://`. Now allowlists `http://` and `https://` only.
- **VERY LOW — `JoomlatokenHelper::loadProfileRows` bound `$likePattern` before assigning it.** Worked because Joomla's `bind()` is by-reference, but fragile against refactors. Reordered.

### 🎯 Use case (from field testing, June 3)

Granting a new low-privilege group access to DPCalendar previously meant stepping a test user through each built-in group manually to discover the gating permission. Now:

```
list_component_permissions(component: "com_dpcalendar")
  → diff Super Users vs Manager → identify "core.admin" as gate

create_user_group(title: "Kiosk Access", parent_id: 1)
  → returns id: 10

set_component_permission(component: "com_dpcalendar",
                         group_id: 10,
                         permission: "core.admin",
                         value: 1)

update_user(id: 7, groups: [10])
```

Four MCP calls instead of an admin GUI dance.

---

## 🚀 Version 1.9.0 (June 3, 2026)

Closes the **per-user API token management** gap that previously forced operators to log in as each target user to mint or rotate tokens. Adds a full `joomlatoken` admin surface plus atomic create-and-mint on `create_user`.

Tool count: 110 → 114.

### 📦 New Features — User / Token Surface

- **`get_user_api_token_status(user_id)`** — read-only state of a user's API token: `enabled`, `has_secret`, `algorithm`. The secret itself is never returned.
- **`enable_user_api_token(user_id, enabled)`** — toggle the `joomlatoken.enabled` flag without touching the secret. Useful for temporarily blocking a token without invalidating it.
- **`reset_user_api_token(user_id)`** — generate a fresh secret and return the **display token** the user can paste straight into an MCP client's `Authorization: Bearer` header. Format mirrors `plg_user_token` exactly: `base64("<algo>:<userid>:<hmac>")`. Bypasses Joomla's "only the user can see their own token" GUI restriction because Super User MCP tools are by definition programmatic admin.
- **`revoke_user_api_token(user_id)`** — disable + zero the secret. For incident response. Restore access with `reset_user_api_token`.

### 🔧 Improvements

- **`create_user(enable_api_token: true)`** — atomic create-and-mint. Response now includes `display_token` and a pre-formatted `paste_as` header string. Replaces the previous multi-step dance (create user → bump to Manager → log in as user → reset token → unbump) with a single call.
- **`get_user(include_profile: true)`** — adds `#__user_profiles` rows to the response (joomlatoken state, profile plugin fields, vendor plugin fields like DPCalendar's private-feed token, etc.). The raw `joomlatoken.token` secret is redacted to `[redacted; present]`; other plugin tokens are returned verbatim so the agent can spot them.

### 🛠 Engineering

- Token format mirrors `plugins/user/token/src/Extension/Token.php` exactly so the display string returned by `reset_user_api_token` works in any MCP client. The HMAC uses Joomla's `secret` from `configuration.php` as the key (same as the GUI).
- New `JoomlatokenHelper` consolidates the seed-gen, HMAC, and `#__user_profiles` upsert logic so the four new tools (and `create_user`) share one code path.

---

## 🚀 Version 1.8.1 (May 25, 2026)

Fills out the **Custom Fields** domain so programmatic setup of a clean field group on an article context is one MCP call rather than 6+ admin clicks. Closes issue [#1](https://github.com/cybersalt/cs-mcp-for-j/issues/1) — VMT template change-log Subform field-group setup on 2026-05-25 needed it.

Tool count: 103 → 110. No new domains; Custom Fields just goes from 4 tools to 11.

### 📦 New Features

- **5 new field-group tools** — full CRUD over `#__fields_groups` (the tabs that custom fields appear under in the article editor):
  - `list_field_groups(context?, state?)` — returns id, title, context, state, access, ordering, language, description, note
  - `get_field_group(id)` — full row with decoded params blob
  - `create_field_group(title, context, state?, access?, language?, description?, note?)` — calls `com_fields`' `GroupModel`, all save hooks fire
  - `update_field_group(id, title?, state?, access?, language?, description?, note?, ordering?)` — PATCH semantics; context intentionally NOT updatable (changing a group's context orphans every field assigned to it — create a new group in the new context instead)
  - `delete_field_group(id, confirm:true)` — requires explicit `confirm:true`; fields previously assigned to the group get their `group_id` reset to 0 (unassigned, appear under the generic "Fields" tab); the fields themselves are NOT deleted (use `delete_custom_field` for that)

- **2 new custom-field write tools** — fills the create/update/delete trio:
  - `update_custom_field(id, title?, label?, description?, required?, state?, group_id?, access?, language?, default_value?, note?, ordering?, only_use_in_subform?, assigned_cat_ids?, fieldparams?, params?)` — PATCH semantics; surfaces the three properties that previously required admin clicks: `group_id` (assign to a field-group tab), `assigned_cat_ids` (M:N to `#__fields_categories` — pass `[-1]` for "no categories", `[]` for "all categories"), and `only_use_in_subform` (1 hides the field from the standard editor — required when building Subform children via the API). Context intentionally NOT updatable.
  - `delete_custom_field(id, confirm:true)` — calls `FieldModel::delete()` which also removes the field's values from `#__fields_values` across every article in the context. Destructive and not reversible — `update_custom_field(state=0)` is the non-destructive alternative.

### 🔧 Improvements

- **`get_custom_field` now returns `assigned_cat_ids`** — queried from `#__fields_categories` (the M:N join table, NOT a column on the field row). Empty list = "all categories" (no restrictions); `[-1]` = "no categories" (Joomla's sentinel value for explicit none). Description rewritten to surface the semantics so the agent reads-before-decides instead of guessing. The `params` field was already in the response but unmentioned in the description; description now covers it explicitly.

### 🐛 Bug Fixes

- **`delete_custom_field` + `delete_field_group` initially failed with empty error messages** on first live test — `com_fields`' `FieldModel::canDelete()` refuses unless `state=-2` (trashed). Joomla's admin UI does this as two phases (set State → Trashed, then "Empty Trash"); both delete tools now trash via `$model->publish([$id], -2)` before calling `$model->delete($ids)`, so one MCP call = gone, matching user expectation of a "delete" verb. Verified in `administrator/components/com_fields/src/Model/FieldModel.php` line 831 (`if (empty($record->id) || $record->state != -2) { return false; }`).

## 🚀 Version 1.8.0 (May 23, 2026)

Headline: cs-mcp-for-j now manages a second Joomla extension end-to-end. The new **RSTicketsPro MCP add-on** adds 20 typed tools for RSJoomla!'s helpdesk extension, alongside three new **4SEO Business Profile** tools that complete the LocalBusiness JSON-LD picture for sites running 4SEO. The version bump from 1.7.x → 1.8.0 reflects that "entire new Joomla extension domain" jump rather than a feature increment within the existing surface area.

Tool count: 80 → 103. Domain count: 13 → 14.

### 📦 New Features

- **RSTicketsPro MCP add-on (`plg_system_csmcpforjrst`)** — a new bundled-but-separable plugin that brings the RSJoomla! **RSTicketsPro 3.x** helpdesk extension under MCP control. 20 tools covering the full ticket workflow:
  - *Read (12)*: `list_rst_tickets` (with JOIN'd dept/status/priority/staff/customer labels and rich filters incl. status, dept, priority, staff, customer, last_reply_customer, flagged, search, date range), `get_rst_ticket` (full state + resolved labels + custom field values + an `autoclose` block showing warning/close ETAs and what's blocking them), `get_rst_ticket_messages` (conversation thread with `is_staff` computed against the actual staff user_id set; RST system-message rows are decoded from PHP-serialized blobs into a clean `system_event {type, from, to, user_id}` object with a human-readable summary, and an `include_system_messages` flag toggles them), `get_rst_ticket_history`, `get_rst_ticket_notes`, `get_rst_ticket_files`, plus six lookups: `list_rst_departments`, `list_rst_statuses`, `list_rst_priorities`, `list_rst_staff` (with resolved Joomla user + group + departments-with-access; surfaces the trap that `tickets.staff_id` is actually a Joomla user_id, NOT the `_rsticketspro_staff` PK), `list_rst_groups` (25+ permission flags coerced to bools), `list_rst_custom_fields`.
  - *Write (8)*: `add_rst_ticket_reply`, `add_rst_ticket_note`, `update_rst_ticket` (with `{from, to}` diff per changed field), `close_rst_ticket` (matches admin "Close" — also stops time tracking), `reopen_rst_ticket`, `flag_rst_ticket`, `notify_rst_ticket` (autoclose-warning email with meaningful response when RST refuses to send), `delete_rst_ticket` (destructive — requires explicit `confirm:true`).
  - Architectural design: write tools call into RSTicketsPro's own `AdminModel` methods (`$model->reply()`, `$model->updateInfo()`, `$model->notify()`, `$model->toggleTime()`, etc.) instead of doing direct SQL. That means **every email notification, every ticket_history entry, every department-change ticket-code regeneration with custom-field migration, every staff-access validation, every time-tracking-stop-on-close happens automatically** — indistinguishable from a human staff member clicking through the admin UI.
  - Same separable-bundled-plugin pattern as `plg_system_csmcpforj4seo` — can split into its own paid SKU later without restructuring the core.
  - Tools live in `Cybersalt\Plugin\System\Csmcpforjrst\Tools\{Tickets,Lookups}\*`.

- **4SEO Business Profile typed wrappers** (`get_4seo_business_profile`, `set_4seo_business_profile`, `clear_4seo_business_profile`) — the third typed 4SEO write wrapper, alongside `set_4seo_meta_override` and `set_4seo_config`. Wraps the site-wide LocalBusiness profile that 4SEO emits as the `#defaultBusiness` JSON-LD node on every page (`#__forseo_config` row `scope='default', key='sd'`). Handles all the structural gotchas: `business_type` stored as single-element array (renderer does `array_pop`), `addressCountry` same, `logo` normalised to `{url, width, height}` object, opening hours fanned out from a clean `[{day, opens, closes}]` array into the 28-field `hoursMon1Opens`/etc. grid with `organizationHoursType=3` (CUSTOM) set automatically. **Solves the chicken-and-egg**: the row doesn't exist until a human saves the admin form, so the typed wrapper creates it from scratch with a defaults baseline pulled from 4SEO's own `config/sd.php` (matches what the admin UI would produce on first save). Closes the Westshore Eye Care site-wide LocalBusiness gap that ISSUE-3 + ISSUE-4 chased — the schemaorg plugin's site-wide schema is `name + image + sameAs` only (no phone/address/geo), so 4SEO's profile is the only working path to a full LocalBusiness on most Cybersalt sites. Source design grounded in the re-extracted 4SEO `vendor/weeblr/forseo/` tree that the May 11 snapshot missed.

### 🔧 Improvements

- **`get_rst_ticket_messages` now decodes RST's system-message rows** — RSTicketsPro stores status / department / priority / staff changes as synthetic `ticket_messages` rows with `user_id=-1` and a `serialize()`'d PHP array in the body (`a:4:{s:4:"type"...}`). The tool now `unserialize()`s those (with `allowed_classes => false` to prevent PHP gadget chains) and surfaces a clean `system_event {type, from, to, user_id}` object plus a human-readable `[system: status changed from 1 to 2 by user 8949]` body. New `include_system_messages` arg (default true) hides them when the caller wants just the actual conversation.

- **`get_rst_ticket` now includes an `autoclose` block** so the agent can answer "when will this ticket autoclose?" without having to know the config layout. Shows `enabled`, `automatic`, `warning_email_interval_days`, `close_interval_days`, `warning_sent`, `warning_eta` / `close_eta` (computed from `last_reply + interval`), and `blocked_by` when conditions short-circuit the flow (e.g. `last_reply_customer=1`, `autoclose_enabled=0`, `already_closed`).

- **Shared `withSiteAppContext()` trait helper** in `RSTicketsProBootTrait` — extracted from the inline pattern Tim's hand-patch landed on the ISSUE-5 fix. Wraps `Factory::$application` swap (api app ↔ real SiteApplication bootstrapped via the DI container) around any RST call that needs site routing for email-body URL construction (`Route::link('site', ...)`). Applied across `AddTicketReply`, `Update`, `Close`, `Reopen`, `Notify` so every email-firing write tool gets the swap without each one repeating 20 lines of try/finally noise.

### 🐛 Bug Fixes

- **`add_rst_ticket_reply` failed end-to-end in API context with "Error loading menu: api"** (or "Call to a member function getDepartments() on false"). RSTicketsPro 3.x's reply flow assumes a SiteApplication context — the api app the MCP endpoint runs under has no menu, no router, and no front-end MVC model search path. Three layers of failure: (1) `JModelLegacy::getInstance('Submit', 'RsticketsproModel')` returns false because front-end model paths aren't registered in api context, (2) even pre-loaded, the Submit model constructor needs site menu, (3) `RSTicketsProTicketHelper::saveMessage()` calls `Route::link('site', ...)` when building the notification email body which also needs site menu. **Fix:** bypass `RsticketsproModelTicket::reply()` and call `RSTicketsProTicketHelper::saveMessage()` directly, wrapped in the `withSiteAppContext()` swap. Consent gate + `onBeforeStoreTicketReply` / `onAfterStoreTicketReply` event triggers preserved from the original `reply()` flow. Validated end-to-end on virtuemarttemplates.net ticket TECH-0000000202: MCP reply posted → customer notification email delivered → inbound reply confirmed at `support@vmt` IMAP. Full investigation at [`resolved-issues/ISSUE-5-add_rst_ticket_reply-site-app-context.md`](resolved-issues/ISSUE-5-add_rst_ticket_reply-site-app-context.md).

- **`list_rst_tickets` / `get_rst_ticket` were returning `staff_name=null`** — the JOIN went `tickets.staff_id → _rsticketspro_staff.id → users.id` but `tickets.staff_id` is actually a Joomla `user_id`, not the `_rsticketspro_staff` PK (confirmed by reading `models/fields/staff.php` line 87 which emits `$user->id` as the dropdown option value). Direct `tickets.staff_id → users.id` JOIN now resolves correctly.

- **`update_rst_ticket` / `close_rst_ticket` / `reopen_rst_ticket` / `add_rst_ticket_reply` returned stale post-write state** — `RsticketsproModelTicket::getTicket($id)` caches statically per-id and the model's write methods don't invalidate the cache, so the post-write re-read returned the pre-write values. Now reads via a new `fetchTicketRow()` trait helper that bypasses the cache with direct SQL.

- **`update_rst_ticket` `changes` array was always empty** for staff/department changes — `RsticketsproModelTicket::updateInfo()` calls `$original->bind($data)` at model line 1189 to assemble the email payload, which mutates the original JTable in place. By the time the diff ran, `$original->$k` was the new value, not the original. Fix: snapshot the field values into a plain assoc array *before* calling `updateInfo()`, not a reference to the JTable.

- **`notify_rst_ticket` was always returning `notified:true`** regardless of whether `$model->notify()` actually sent the email. (RST refuses to send when `last_reply_customer=1`, `autoclose_sent=1` already, or `last_reply` too recent for `autoclose_email_interval`.) Now captures the model return value + emits an explanatory `note` listing the common refusal reasons.

### ⚠️ Known limitations carried forward

- **File attachments still not supported via `add_rst_ticket_reply`** — the front-end Submit-model upload path needs the same SiteApplication-swap treatment to work in API context, and we don't have a multipart upload path through the MCP layer anyway. Use the admin reply box for replies that need attachments.

- **`tickets.staff_id` naming trap** — the column stores a Joomla `user_id`, not the `_rsticketspro_staff` PK, despite the name. `list_rst_staff` output disambiguates with both `user_id` (use this for assignments via `update_rst_ticket(staff_id=...)`) and `staff_id` (the `_staff` table PK, mostly internal bookkeeping). Tool descriptions surface this so future agent calls don't repeat the original confusion.

## 🚀 Version 1.7.5 (May 13, 2026)

Three field-discovery fixes from the Westshore Eye Care SEO audit session on 2026-05-12. All three blocked different parts of getting a single site to a clean, fully-MCP-driven schema/meta state.

### 🐛 Bug Fixes

- **`set_4seo_meta_override` was writing custom values but never flipping `data.useTitle` / `useDescription` / `useRobots` / `useCanonical`.** 4SEO's renderer checks those `use*` flags at request time and skips the override if they're `0`, so every override written through this tool since v1.7.0 was a silent no-op even though the row looked correct (`status_title=2`, `data.custom.title="..."`, etc.). Both the insert and update branches now flip the matching flag whenever a custom value is supplied. Existing rows can be repaired by re-calling the tool with the same args — it'll preserve the custom value and now also set the flag. Response payload now includes `use_flags_set: ["useTitle", ...]` so callers can see exactly which flags landed. **Note for 4SEO Free sites:** per-page custom meta appears to be a 4SEO Pro feature — clean DB writes with no visible change on the page suggest the site has no `dlid` configured. Tool description now warns of this.

- **Dashboard token field's prompt preview now shows the substituted token live**, not just on copy. Previously the token field would correctly substitute on click, but the visible `<code>` block still showed the `<PASTE YOUR JOOMLA API TOKEN HERE>` placeholder — confusing because the user couldn't see that the substitution had actually happened. Now the preview re-renders on paste / clear / refresh-with-saved.

- **Substitution target is now visually highlighted** in the prompt preview — yellow `<mark>` on the substituted token (so the user can see "yes, this is what's about to be copied") and a muted grey highlight on the placeholder when no token is set yet (so the user can see "this is the spot that will be replaced"). Dedicated Atum dark-mode styles so the contrast stays readable.

### 📦 New Features

- **`update_menu_item` now exposes the menu item's `params` blob** — the JSON column on `#__menu` where Joomla stores every per-menu-item SEO setting (Browser Page Title, Meta Description, Meta Keywords, Robots, Page Heading, Show Page Heading, Page Class Suffix, Anchor Title, Force HTTPS). Two paths: **named args** (`browser_page_title`, `meta_description`, `meta_keywords`, `robots`, `page_heading`, `show_page_heading`, `page_class_sfx`, `menu_anchor_title`, `secure`) map to the right Joomla keys so the agent can't typo `menu-meta_description` as `meta_description`; **escape hatches** `params_set: object` and `params_unset: string[]` reach any other key. Named args take precedence on collision. Merge-by-default — existing keys not in the call are preserved byte-for-byte. `robots` enum-validated against Joomla's five valid values. Closes the home-page-meta-description gap on every Cybersalt client site.

- **`set_schemaorg_site_profile`** and **`get_schemaorg_site_profile`** — typed wrappers for the `plg_system_schemaorg` plugin's site-wide Organization/Person profile. Knows the *actual* four-key shape the plugin reads (`baseType`, `name`, `image`, `socialmedia`) — not the wrong `Organization_*` flat keys that look plausible but go nowhere. Hard-enforces `base_type` lowercase (`organization` / `person`); capital-O `Organization` silently kills the plugin's entire `@graph` output including per-article schemas — that case-sensitivity bug was the regression caught in last week's audit. Honours locked-plugin status the same way Joomla's admin UI does. Tool descriptions explicitly say the plugin does NOT support telephone/address/geo/email and point callers at 4SEO's Business Profile for full LocalBusiness coverage.

Tool count: 78 → 80. SchemaOrg domain count: 8 → 10.

## 🚀 Version 1.7.4 (May 11, 2026)

### 📦 New Features

- **Dashboard token field now persists across page refreshes** via `localStorage`. Previously the "paste your token here for one-click setup" field was ephemeral — paste, tab out, refresh to get the updated copy-paste prompt, and the token was gone. Now the field saves on input/change/blur, restores on load, and a new trash-icon button next to the eye-toggle clears it. A status line under the field tells you whether anything is currently saved ("Saved in this browser. The trash button clears it." / "No token saved. Paste one above — it stays in this browser only."). Stored per-browser/per-origin only — token never leaves the device, never hits the server.

### 🔧 Improvements

- **Token field UX confirmed as the Cybersalt house pattern**: `<input type="password">` rendering as asterisks plus an eye-icon reveal button (no CSS blur). Same trio — masked-by-default + eye reveal + localStorage persistence with trash to clear — will land on any future Cybersalt Joomla extension that asks for a secret.

## 🚀 Version 1.7.3 (May 11, 2026)

### 🐛 Bug Fixes
- **CRITICAL: Postflight failed on Joomla 6 with `Class "Joomla\CMS\Filesystem\File" not found`.** That class was deprecated in J4 and removed in J6 — installs on J5 worked (shim still present) but J6 sites (e.g. goatsatwork.ca, notesatwork.ca) hit the not-found error in the postflight try/catch, which surfaced as a yellow warning "cs-mcp-for-j postflight setup failed: …" and silently skipped the autoload-cache clear AND the plugin-enabling step. So on J6, the bundled `plg_webservices_csmcpforj` plugin stayed *disabled* after install, the MCP route 404'd, and the install looked broken. Fixed by replacing the one `File::delete()` call with plain `@unlink()` — no Joomla classes involved, works on every Joomla version. **If you installed v1.6.x–v1.7.2 on a Joomla 6 site, install v1.7.3 over top and the plugins will get re-enabled automatically.**

## 🚀 Version 1.7.2 (May 11, 2026)

### 📝 Documentation
- **`fetch_rendered_url` description** — added explicit guidance on path semantics (relative to Joomla install root, not server filesystem) and the 4SEO verification tip: fetch the SEF URL when checking whether a custom meta override landed, not the `index.php?option=...` form. 4SEO matches custom meta by SEF URL; on the option= form the override won't apply. Discovered during v1.7.1 live testing — burned 15 minutes on this confusion, the agent will too without the hint.
- **`set_4seo_meta_override` description** — added the same SEF-URL verification tip directly into the write tool's description so the agent reads it BEFORE the verify step, not after.

## 🚀 Version 1.7.1 (May 11, 2026)

### 🐛 Bug Fixes
- **`set_4seo_config` failed with "Incorrect integer value: 'json' for column format"** on first live use. The `format` column in `#__forseo_config` is `TINYINT NOT NULL DEFAULT 1`, not a VARCHAR — I'd been writing the string `"json"` into it. Fixed: `format` is now an integer enum (`1` = raw string, `2` = JSON). Auto-set to `2` when `value_object` is passed, `1` when `value` is passed. Explicit `format` override accepted as `{1, 2}` only. Also fixed the SQL: `format` is now written as a bare integer, not a quoted string. Bonus fix: the unrelated `lock_expires_at` column is nullable so we now insert `NULL` there instead of `'1970-01-01 00:00:00'`.

## 🚀 Version 1.7.0 (May 11, 2026)

Refactor of the 4SEO add-on now that we have 4SEO v6.12.0's full source available locally for design reference. Adds **5 typed tools** that wrap the highest-traffic 4SEO database tables, so an agent can manage per-page meta and 4SEO config without having to know about the three-layer envelope (`platform` / `auto` / `custom`) or the size-based column routing in `#__forseo_config`. The generic `query_4seo_table` / `insert_4seo_row` / `update_4seo_row` / `delete_4seo_row` escape hatches stay — they're how the agent can still reach the tables we haven't typed yet (rules, sitemaps, perf data, GSC, referrers, errors, links, images).

Tool count: 73 → 78. 4SEO domain count: 11 → 16.

### 📦 New Features

- **`list_4seo_meta_overrides`** — typed audit query over `#__forseo_custom_meta`. Returns each row's `content_id`, `url`, status flags, and the decoded `custom_title` / `custom_description` / `custom_robots` / `custom_canonical` so a query like "which articles have a custom SEO title?" is one call. Filters: `content_id_like`, `has_custom_title`, `has_custom_description`, `enabled`. Includes `total` for pagination.
- **`get_4seo_meta_override`** — read a single row. Accepts `content_id` (raw), `joomla_params` (object — tool alphabetises and concatenates), or `article_id` (shorthand for a `com_content` article). Surfaces all three layers (`platform`, `auto`, `custom`) separately so the agent doesn't have to walk the `data` JSON envelope.
- **`set_4seo_meta_override`** — the headline tool. Three-layer-aware upsert: supply `title` / `description` / `robots` / `canonical` and the tool sets them in the `custom` layer, bumps the corresponding `status_title` / `status_description` to `2` (custom), and leaves `platform` and `auto` layers untouched. Creates the row if missing (with empty `platform`/`auto` — 4SEO repopulates on next crawl), updates in place otherwise. The agent never has to know about the JSON envelope or hash columns.
- **`clear_4seo_meta_override`** — two modes: `reset_to_auto` (keeps row, wipes `custom` layer, resets statuses to `0` so 4SEO falls back to auto-detection) or `delete_row` (hard-removes the row entirely; 4SEO recreates on next crawl if the page is encountered again).
- **`set_4seo_config(key, value | value_object, scope?)`** — typed counterpart to `get_4seo_config`. Auto-encodes `value_object` to JSON; routes large payloads to the `large_value` mediumtext column when the string exceeds 16000 bytes; auto-detects `format="json"` when given a `value_object`. Upserts by `(scope, key)`.

### 🔧 Improvements

- All five new tools share a `ContentIdTrait` for parsing/building 4SEO's canonical `content_id` format (alphabetised `key=value` pairs joined with `&`, case-sensitive ASCII key sort to match 4SEO's `ksort` behaviour). Verified live against stage data on 2026-05-11: 1494 rows in `#__forseo_custom_meta` all match this format, and confirmed at `plugins/system/forseo/platform/components/content.php` line 225 in the 4SEO source.

### 🛡️ Design notes

- Why typed tools alongside generic CRUD instead of replacing the generic tools: the generic ones are still the safe path for any 4SEO table we haven't yet typed (about 20 of the 25 tables: rules, sitemaps, perf data, GSC daily aggregates, referrers, errors, links, images, etc.). Replacing them would lock the agent out of those tables. They're now placed last in the registration so the agent reaches for typed tools first.
- 4SEO does NOT use standard Joomla `Model` classes — there are none anywhere in the 4SEO PHP source. The "Option B" path from the original discovery (call into Weeblr's models via `bootComponent('com_forseo')->getMVCFactory()`) is unavailable. The path we took is Option A (DB-direct) but with typed wrappers built from the canonical `install.sql` schema, so the agent gets the ergonomics of Option B without needing the models.

## 🚀 Version 1.6.0 (May 9, 2026)

### 📦 New Features

- **`validate_jsonld(jsonld, expected_type?)`** — pre-flight JSON-LD shape validator. Returns `errors` (must-fix), `warnings` (should-fix), and `info` (cosmetic) messages. Designed to be called *before* `set_article_custom_jsonld_bulk` so a typo doesn't produce 500 silently-broken schema rows. Knows the required + strongly-recommended fields for: Article, BlogPosting, NewsArticle, FAQPage, Question, HowTo, Recipe, Event, Product, Offer, Review, JobPosting, LocalBusiness, Organization, Person, BreadcrumbList, VideoObject, Service, Book. Unknown @types pass without field-level checks (you can still get errors for missing @type, missing @context, or @graph wrapping). Tool count: 72 → 73.

## 🚀 Version 1.5.1 (May 9, 2026)

Patch release responding to v1.5.0 test feedback. Fixes the JSON-RPC corruption class of bug structurally and unblocks editing legitimately user-editable locked plugins via `set_plugin_params`.

### 🐛 Bug Fixes

- **Critical: stray PHP output corrupted JSON-RPC envelopes.** Any tool that triggered a PHP notice/warning (e.g. v1.5.0's `fetch_rendered_url` casting an array Content-Type header to string) emitted that warning text in front of the JSON-RPC response, which caused MCP clients to throw "Parse error: Unexpected token" on the otherwise-valid response. Wrapped `McpController::handle()` in `ob_start()` and discard the buffer before emitting JSON. Defends every tool — present and future — from this whole class of bug. Local cause in `FetchRenderedUrlTool` is also fixed (multi-value headers now joined with `, ` instead of cast to "Array").
- **`set_plugin_params` couldn't modify legitimately user-editable locked plugins** like `plg_system_schemaorg`. Joomla's own admin UI lets you edit these even though they're flagged `locked: true`. Added `allow_locked: true` flag to override the lock guard explicitly; `protected: true` plugins still get a hard refusal because those are genuinely dangerous to touch.

### 🔧 Improvements

- **`fetch_rendered_url` returns `jsonld_types`** — a flat, dedup'd, sorted array of every `@type` value across all JSON-LD blocks (recursively walking `@graph`). Common SEO check "did my X type land?" becomes `result.jsonld_types.includes("FAQPage")` instead of walking every block.
- **`set_article_custom_jsonld` and `set_article_custom_jsonld_bulk` descriptions** now warn against wrapping the supplied JSON-LD in a top-level `@graph` — Joomla 5.1+ merges each block into the page's existing `@graph` automatically, so wrapping yourself produces a graph-in-graph that's likely wrong.

## 🚀 Version 1.5.0 (May 9, 2026)

Feature release responding to the v1.4.x test feedback. Adds five new tools, total counts on paginated responses, and a token-substitute UI on the dashboard so non-technical users can copy a fully-ready prompt without manual editing.

Tool count: 67 → 72 (and three pre-existing paginated tools learned a `total` field).

### 📦 New Features

- **`get_plugin_params(folder, element)` / `set_plugin_params(folder, element, params, mode?)`** — generic plugin params read/write via direct DB. Unlocks site-wide schemaorg config (`folder=system, element=schemaorg`), router options, third-party plugin config, anything in the Options screen of any plugin. `set_plugin_params` defaults to merge mode (preserves keys you don't supply); refuses protected/locked core plugins.
- **`fetch_rendered_url(path, extract_jsonld?)`** — fetches a rendered page from the SAME Joomla site (same-origin only — no SSRF) so the agent can verify its writes worked. Optional `extract_jsonld=true` parses every `<script type="application/ld+json">` block in `<head>` and returns them as structured data — closes the verification loop for any Schema.org workflow.
- **`set_article_custom_jsonld_bulk(updates[])`** — bulk variant of `set_article_custom_jsonld` for sites with hundreds of articles. Per-item independent (one failure doesn't roll back the others), capped at 500 updates per call. Response gives per-item `ok`/`error`.
- **`get_4seo_config`** (4SEO add-on) — reads the actual 4SEO settings from `#__forseo_config` (where the real config lives — site-wide schema templates, default tags, scan rules) instead of the near-empty Joomla extensions row that `get_4seo_component_params` returns. Schema-agnostic: returns every column verbatim plus a `__parsed` field for any column whose value is JSON.
- **`total` field on paginated responses** — `list_articles`, `list_articles_with_schema`, `list_users`, and `query_4seo_table` now return a top-level `total` (the count across the whole filtered set, not just the current page) so the agent knows when pagination is complete without poll-till-empty.

### 🔧 Improvements

- **Token-substitute UI on the dashboard's prompt tab.** New "Optional: paste your token here for one-click setup" input field — when the user pastes a token, the Copy button substitutes the `<PASTE YOUR JOOMLA API TOKEN HERE>` placeholder before copying. Token never leaves the browser; the dashboard never sends it back to the server. The button label flips to "Copied with token included!" so the user knows substitution happened.

## 🚀 Version 1.4.2 (May 9, 2026)

Patch release responding to a real-world test of the v1.4.x onboarding prompt — first-call friction fixes, no new tools.

### 🐛 Bug Fixes
- **`list_articles_with_schema` summary was misleading.** It counted only the rows on the current page, so calling with `limit:1` returned `with_schema:0, without_schema:1` regardless of how many articles actually had/lacked schema across the full filtered set. Fixed: summary now runs `COUNT(*)` queries across the whole filtered set, independent of pagination. Response also adds a top-level `total` so the agent knows the full filtered count.
- **Onboarding prompt: curl example mangled JSON arguments containing nested quotes.** First-time callers hit `Parse error: Syntax error` the moment a tool argument was a JSON object. Switched the example from inline `-d '{"…"}'` to `--data-binary @-` with a single-quoted heredoc — survives any payload.
- **Onboarding prompt: didn't explain that `tools/list` and `tools/call` return different response shapes.** `tools/list` returns `result.tools` directly (no content wrap); `tools/call` wraps in `result.content[0].text`. The prompt only described the `tools/call` shape, so first-time callers hit a parse mismatch on the very first response. Documented both.
- **Onboarding prompt: claude.ai branch was wrong.** Said to "grab the JSON snippet from the dashboard" — claude.ai connectors actually use separate URL + auth-header fields, not a JSON snippet. Updated the prompt to give claude.ai users the URL and auth header directly, with the JSON snippet path reserved for Claude Desktop.
- **Onboarding prompt: prompt-injection guard added to `claude mcp add` self-install offer.** Tells Claude to verify the URL in the install dialog matches the user's own site domain before approving — defense against a maliciously edited copy of the prompt that redirects the install to a hostile endpoint.

## 🚀 Version 1.4.1 (May 9, 2026)

### 🐛 Bug Fixes
- **"Generate / view API token" link landed on the user list, not the admin's own profile.** The link was `task=user.edit` with no id, so Joomla's controller fell through to the user list instead of opening the current admin's profile (where the API Token tab lives). Fixed by computing the current admin's user id and substituting it into `task=user.edit&id={N}`. Both link instances on the dashboard also now open in a new tab so the user keeps the dashboard open while copying the token. Same pattern as cs-template-integrity.

## 🚀 Version 1.4.0 (May 9, 2026)

### 🐛 Bug Fixes
- **Tabs not switching on dashboard.** The Bootstrap `bootstrap.tab` JavaScript module isn't auto-loaded in Joomla admin views; without an explicit `WebAssetManager::useScript('bootstrap.tab')` opt-in, clicking a tab only changed the URL hash and the panel never activated. Fixed.

### 🔧 Improvements
- **Tab order swapped.** The copy-paste prompt is now the **default tab** (renamed "Copy a prompt into Claude (recommended)") because it's the easier path for non-technical users. The JSON snippet path moves to the second tab ("MCP Connector (manual config)").
- **Self-installing prompt.** The copy-paste prompt now includes a closing instruction that tells Claude: after the user confirms the connection works, offer to install this site as a permanent MCP connector via `claude mcp add` (Claude Code only). The user just says "make it permanent" and Claude runs the install command (with the standard approval dialog before any shell command runs). After a Claude restart, the site appears as native MCP tools in every conversation — no prompt needed ever again. One paste = either a one-off use OR a permanent install, user's choice via a single follow-up sentence.
- **Setup card framing** rewritten to make the recommended path obvious and explain the bonus self-install behavior up front.

## 🚀 Version 1.3.0 (May 9, 2026)

### 📦 New Features
- **Two-method dashboard for connecting Claude.** The dashboard now offers two clear setup paths in a tabbed UI:
    - **Method 1 — MCP Connector.** The traditional MCP setup: copy a JSON snippet (pre-filled with the site's URL), paste into your Claude client's config (Claude Desktop / claude.ai connectors / `claude mcp add`), restart. One-time, persistent.
    - **Method 2 — Copy-paste prompt.** A new "no client config required" path. The dashboard generates a complete instruction prompt (site URL, endpoint, auth, JSON-RPC shape, tool surface summary, workflow rules, example curl). Paste into a fresh Claude Code conversation and Claude talks to the MCP endpoint directly via curl. Best for one-off tasks or when you can't change client config.
- **Copy buttons** with "Copied!" feedback on both setup payloads (clipboard API with text-selection fallback).

### 🔧 Improvements
- Dashboard tools list and setup payloads are both auto-generated from the live tool registry — the prompt always reflects what's actually installed.

## 🚀 Version 1.2.0 (May 9, 2026)

### 📦 New Features
- **4SEO add-on** (`plg_system_csmcpforj4seo`) — first paid-add-on-shaped sub-plugin (bundled with the package for testing; structured so it can be split into its own SKU later). Adds 10 tools that introspect and modify the Weeblr 4SEO extension (`com_forseo`) directly against `#__forseo_*` since 4SEO ships no public Web Services API:
    - `list_4seo_tables` — every #__forseo_* table on the site
    - `describe_4seo_table` — column schema for one table
    - `count_4seo_rows` — row counts across all 4SEO tables (health snapshot)
    - `get_4seo_component_info` — is com_forseo installed/enabled, which Weeblr siblings are alongside
    - `get_4seo_component_params` — read com_forseo Options screen settings
    - `set_4seo_component_params` — merge-update com_forseo Options screen settings
    - `query_4seo_table` — safe parameterised SELECT (structured WHERE clauses, no raw SQL, restricted to `forseo_*`)
    - `insert_4seo_row` — safe single-row INSERT
    - `update_4seo_row` — safe single-row UPDATE (refuses if WHERE matches >1 row)
    - `delete_4seo_row` — safe single-row DELETE (refuses if WHERE matches >1 row)
- All 4SEO write tools refuse any table not starting with `forseo_`, so misuse can't reach #__users / #__content / etc.

### 🐛 Bug Fixes
- **Memory exhaustion in dashboard load (CRITICAL).** `RegisterToolsEvent` extended `Joomla\CMS\Event\AbstractEvent`, whose argument processor walks argument values and recursed catastrophically when the `registry` argument carried 50+ tool instances each holding a `DatabaseInterface` reference. Fixed by switching to the simpler `Joomla\Event\Event` base class and refactoring the dashboard to read tool metadata statically from the bundled plugin classes (no event dispatch from the dashboard at all).

### 🔧 Improvements
- Tool count: 57 → 67. Domain count: 12 → 13.
- Server protocol identifier bumped to `cs-mcp-for-j 1.2.0`.

## 🚀 Version 1.1.0 (May 9, 2026)

### 📦 New Features
- **Schema.org / SEO tool domain** (6 tools) wrapping Joomla's CORE `plg_system_schemaorg` system:
    - `list_schema_types` — canonical type list with typical fields per type
    - `list_articles_with_schema` — audit which articles have/lack structured data, with summary by type
    - `get_article_schema` — read the stored schemaorg row for a content item
    - `set_article_schema` — set/replace any of Article, BlogPosting, Book, Event, JobPosting, Organization, Person, Recipe, Custom
    - `set_article_custom_jsonld` — convenience for Custom type: pass a JSON-LD object directly, no need to stringify
    - `clear_article_schema` — remove the row (matches Joomla's `schemaType=None` behaviour)
- Writes go directly to `#__schemaorg` in the same shape Joomla's `Schemaorg::onContentAfterSave` hook produces. The rendered `<script type="application/ld+json">` blocks pick up changes on the next page load with no cache invalidation needed.

### 🔧 Improvements
- Tool count: 51 → 57. Domain count: 11 → 12.
- Server protocol identifier bumped to `cs-mcp-for-j 1.1.0`.

## 🚀 Version 1.0.0 (April 25, 2026)

Initial release.

### 📦 New Features
- **MCP endpoint**: Streamable-HTTP MCP server at `/api/index.php/v1/mcp`, authenticated by Joomla API token (`X-Joomla-Token` or `Authorization: Bearer`).
- **JSON-RPC 2.0 server**: `initialize`, `notifications/initialized`, `ping`, `tools/list`, `tools/call`. Supports single messages and batches.
- **ACL gating**: `csmcpforj.use` (read-only tools) and `csmcpforj.write` (mutating tools). Super Users / Administrators / Managers always pass; other groups need explicit grant.
- **Tool registry**: Plugins extend the surface by subscribing to the `onCsMcpRegisterTools` event and registering classes extending `AbstractTool`.
- **Bearer translation**: System plugin rewrites `Authorization: Bearer <token>` to `X-Joomla-Token` for the MCP route only.
- **Admin dashboard**: Endpoint URL, copy-paste client config, permissions table, and grouped tool list (51 tools across 11 domains).
- **51 built-in tools** across:
    - Articles (6) — list, get, create, update, delete, list_categories
    - Categories (5) — list_categories_in, get, create, update, delete (works for any extension)
    - Tags (5) — list, get, create, update, delete
    - Menus (6) — list_menus, list/get/create/update/delete menu_item
    - Users & Access (7) — list, get, create, update, delete; list_user_groups, list_access_levels
    - Modules (6) — list, list_module_positions, get, create, update, delete
    - Extensions (3) — list_extensions, list_plugins, set_extension_enabled
    - Templates (2) — list_template_styles, set_default_template_style
    - Languages (2) — list_languages, list_content_languages
    - Custom Fields (4) — list, get, create, set_custom_field_value
    - System (5) — get_joomla_version, get_site_info, list_scheduled_tasks, check_for_updates, clear_cache

### 🔍 Security
- Per-tool permission gate runs before every `tools/call` execution.
- Component ships with `access.xml` so per-action permissions are visible in **System → Permissions** out of the box.
- All article/category/tag/menu/user/module/field writes go through the corresponding com_* Administrator model so workflow, asset, and ACL side effects stay consistent.
- All database access uses `quoteName()` and parameterised values — no string concatenation into SQL.
- `delete_user` refuses to delete the calling user.
- `set_extension_enabled` refuses to touch protected/locked core extensions.
- `get_site_info` deliberately omits secrets (DB password, mailer credentials, captcha keys).
