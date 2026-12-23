# Writing an MCP for J add-on

An add-on gives AI apps tools for one more extension. MCP for J's own add-ons (AcyMailing, DPCalendar, jDownloads, VirtueMart and the rest in [cs-mcp-for-j-addons-free](https://github.com/cybersalt/cs-mcp-for-j-addons-free)) are built exactly as described here, and nothing in the contract is private to Cybersalt.

This page covers MCP for J **2.15.0** and later. Where older versions behave differently it says so. If your add-on depends on 2.15.0 behaviour, say so in your own requirements and check for it (see [Minimum version](#minimum-version)).

## The short version

- Write a **system plugin** that subscribes to `onCsMcpRegisterTools`.
- Register one object per tool. Each one extends `AbstractTool` (or implements `ToolInterface`).
- Give every tool a **unique name** that includes your extension's name, for example `list_proclaim_messages`, and a **category** of your own, for example `proclaim`.
- **Declare the annotations** (read-only, destructive, idempotent) in each tool. Don't rely on the name.
- Keep **constructors cheap**. Do the work in `run()`.
- **Check your own extension's permissions in every tool.** MCP for J checks only its own.

## 1. The plugin

It has to be a **system** plugin. MCP for J fires `onCsMcpRegisterTools` in two places:

- on every MCP request, in the API application;
- on **Components → MCP for J → Options → Tool access**, in the administrator, to list the tool areas a site owner can give a user group.

Joomla loads system plugins in both applications. It loads `webservices` plugins only in the API application. So a webservices listener would serve tools, but its areas would never appear in Tool access, and they could never be given to a restricted group.

```php
namespace Acme\Plugin\System\Acmemcp\Extension;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\Event\RegisterToolsEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;

final class Acmemcp extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    private const TOOLS = [
        \Acme\Plugin\System\Acmemcp\Tools\Messages\ListMessagesTool::class,
        \Acme\Plugin\System\Acmemcp\Tools\Messages\GetMessageTool::class,
    ];

    public static function getSubscribedEvents(): array
    {
        // Runs on every page of the site. Without MCP for J installed, touching
        // RegisterToolsEvent::EVENT_NAME would autoload a missing class and
        // stop the whole site. class_exists() just returns false.
        if (!class_exists(RegisterToolsEvent::class)) {
            return [];
        }

        return [RegisterToolsEvent::EVENT_NAME => 'onRegisterTools'];
    }

    public function onRegisterTools(RegisterToolsEvent $event): void
    {
        $registry = $event->getRegistry();
        $db       = $this->getDatabase();

        foreach (self::TOOLS as $class) {
            $registry->register(new $class($db));
        }
    }
}
```

The `class_exists()` guard matters: your plugin is loaded on every page, and a site owner can remove MCP for J while your plugin stays enabled.

### If your listener throws

Since 2.9.0 the MCP endpoint runs each add-on's listener on its own. If one throws, that add-on's tools are dropped, the error goes to **MCP for J → Logs** (naming the plugin, file and line, at most once an hour) and every other add-on keeps working. Since 2.15.0 the Tool access list in Options does the same. Before 2.15.0, a throw there removed every add-on registered after yours from the list.

So a throw no longer breaks anyone else, but it still drops all of your tools. Catch what you can in `run()`, and keep the listener itself to constructing tools.

## 2. A tool

```php
namespace Acme\Plugin\System\Acmemcp\Tools\Messages;

\defined('_JEXEC') or die;

use Cybersalt\Component\Csmcpforj\Administrator\MCP\AbstractTool;
use Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult;
use Joomla\CMS\User\User;

final class ListMessagesTool extends AbstractTool
{
    public function getName(): string { return 'list_acme_messages'; }

    public function getDescription(): string
    {
        return 'List published messages, newest first. Filter by teacher, series or year. '
            . 'Returns ids, titles, dates and site URLs; use get_acme_message for the full text.';
    }

    public function getInputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'teacher_id' => ['type' => 'integer'],
                'limit'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20],
            ],
        ];
    }

    public function getRequiredPermission(): string { return 'use'; }

    public function getCategory(): string { return 'acme'; }

    public function getMcpAnnotations(): array
    {
        return [
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ];
    }

    protected function run(array $arguments, User $actor): ToolResult
    {
        if (!$actor->authorise('core.manage', 'com_acme')) {
            return ToolResult::error('You need access to Acme to list its messages.');
        }

        $model = $this->getModel('com_acme', 'Messages');
        // ... set state from $arguments, read the items, keep only the fields you mean to expose ...

        return ToolResult::json(['items' => $items, 'total' => $total]);
    }
}
```

What each part does:

| Method | Purpose |
|---|---|
| `getName()` | The name the AI app calls. Lowercase `verb_extension_noun`. Must be unique across MCP for J and every add-on (see [Names and categories](#4-names-and-categories)). |
| `getDescription()` | What the AI app reads to decide when to use the tool. Say what it returns and which tool to call next. |
| `getInputSchema()` | JSON Schema for the arguments. An empty `properties` is fine; MCP for J sends it as `{}`. |
| `getRequiredPermission()` | `use` for tools that only read, `write` for tools that change anything. See [Permissions](#5-permissions). |
| `getCategory()` | The tool's area, used by `?categories=` and by Options → Tool access. |
| `getMcpAnnotations()` | MCP's behaviour hints. `readOnlyHint` also decides what read-only mode keeps. |
| `run()` | The work. `AbstractTool::execute()` wraps it: an uncaught exception becomes a tool error, with SQL, the table prefix and server paths hidden from anyone but a Super User. |

`AbstractTool` also gives you:

- `getModel($component, $name, $client = 'Administrator')`: another component's model, with its form and table paths registered. The API application doesn't register them for you.
- `saveAdminModel($model, $data)`: saves through an admin model and returns `ok`, `id` and `error`. `AdminModel::save()` returns false when any content plugin throws after the row was already stored, so check `id`: a positive id means the row exists. Otherwise an AI app retries a "failed" create and makes duplicates.
- `refuseUnknownArguments($arguments)`: refuses an argument your schema doesn't declare, so a misspelt field name isn't reported back as saved.
- `requireString()`, `requirePositiveInt()`: argument checks that give the AI app a clear message.
- `exceptionTextForClient($e, $actor)`: the same safe error text for an exception you catch yourself.

Return `ToolResult::json($data)` for data, `ToolResult::text($text)` for prose, and `ToolResult::error($message)` for a refusal or failure. A tool may also add a public `getMcpMeta(): array`, which becomes the tool's `_meta` in the tool list (for example ChatGPT's `openai/fileParams`).

## 3. Read-only, and the annotations

Site owners can switch MCP for J to **read-only mode** (Options), a client can ask for it with `?read_only=1`, and a Tool access rule can be read-only. In all three cases MCP for J keeps only the tools whose `readOnlyHint` is `true`.

If a tool doesn't declare annotations, `AbstractTool` guesses them from the first word of the name:

| Name starts with | Guess |
|---|---|
| `list_` `get_` `read_` `check_` `validate_` `fetch_` | read-only |
| `delete_` `uninstall_` `clear_` `revoke_` `cancel_` `write_` | destructive |
| `create_` `update_` `set_` `enable_` `disable_` `reset_` `install_` | write |
| anything else (`search_`, `count_`, `publish_`...) | 2.15.0+: read-only when `getRequiredPermission()` is not `write`, otherwise write. Before 2.15.0: always write. |

Since 2.15.0 a tool that needs `write` is never marked read-only, whatever its name. Before 2.15.0 a read tool named `search_acme_messages` vanished in read-only mode.

**Declare `getMcpAnnotations()` in every tool.** The guess is a safety net, not a contract, and it can't tell that `check_in_ticket` changes data.

## 4. Names and categories

**Tool names must be unique.** Since 2.15.0 the first tool registered under a name keeps it, the other one is left out, and the clash is written to the Logs. Before 2.15.0 the later one silently replaced the earlier, so an add-on could hide a core tool without anyone noticing. Which one comes first depends on plugin order, so don't rely on either: put your extension's name in every tool name (`list_proclaim_messages`, not `list_messages`).

**Categories should be yours alone.** Tool access matches categories by name alone, across MCP for J and every add-on. If two add-ons both use `config`, a rule that allows `config` allows both. The Options list shows which add-ons share a name, but the rule can't tell them apart.

`AbstractTool::getCategory()` derives a category from the folder after `Tools` in your namespace (`...\Tools\Messages\ListMessagesTool` → `messages`), which is easy to clash with. A tool class placed directly in `Tools\` gets its own class name as its category. Override `getCategory()` and return one category for your add-on (`proclaim`), or a prefixed one per area (`proclaim_messages`, `proclaim_teachers`).

A user who passes `?categories=proclaim` on the endpoint address gets only your tools, which helps AI models with small context windows. MCP for J has more than 100 built-in tools, so mention this in your own documentation.

## 5. Permissions

MCP for J checks two things before it calls `run()`:

1. **Use MCP endpoint** (`csmcpforj.use`) for a tool whose `getRequiredPermission()` is `use`, or **Write through MCP endpoint** (`csmcpforj.write`) for one that is `write`. Both are in MCP for J's Options → Permissions. `core.manage` on MCP for J also passes either check, and Super Users pass both.
2. **Tool access** (Options → Tool access), if the site owner limited the user's group.

On Joomla 5.4.11 / 6.2.1 and later, Joomla itself also requires **Access Web Services** (`core.api`) on `com_csmcpforj` for every API request. MCP for J 2.15.0 declares it and grants it on install to the groups allowed Use or Write.

**That is all MCP for J checks.** Whether this user may see this message or edit that teacher is up to your tool. MCP for J doesn't know your extension's ACL. In particular:

- An MCP request is a Joomla API request to **MCP for J**, not to your component. Joomla's `core.api` check, and anything your own REST API controllers enforce, doesn't run for it. If you want "may use our API" to mean the same over MCP, check `core.api` on your own component in your tools.
- Check your component's own actions in every tool: `core.manage` or a read rule for reads; `core.create`, `core.edit` / `core.edit.own`, `core.edit.state` and `core.delete` for writes, the way your admin controllers do.
- Read through models that already filter by view level (and anything else your extension restricts, such as campus or language), so a read never returns what the user couldn't see on the site.
- Leave out stored secrets (API keys, server credentials) and personal data no AI app needs (commenter email addresses).
- Text written by site visitors (comments, form submissions) is the easiest way to get instructions in front of an AI model. Leave it out unless the tool is for moderating it, and label it as visitor text when you return it.
- Joomla's action log entries are usually written by controllers, not models. A write tool that saves through a model must log the change itself.

### What the Logs keep of a call

You don't have to do anything to keep private data out of MCP for J's Logs. By default a call is stored with its record ids, `true` / `false`, and values your schema lists in an `enum`. A few technical arguments your schema lists (`language`, `element`, `sort`, `order_by`, `direction`, `format`, `target_version`) keep a value of one word, and `extension`, `component`, `context` and `option` one like `com_content`: use those names only for that. Any other text or number becomes `[text, 212 characters]` or `[number]`, and an answer only its length. Of an error the Logs keep which known kinds of problem its text names ("not found", "needs confirm", "status 409"), which of your arguments it mentions, and the file and line that called `ToolResult::error()`.

- Put fixed choices in an `enum`, so they show up in the Logs, and use plain words in errors ("… was not found", "Pass confirm: true").
- Your tool can say more about its arguments with these optional methods. Values under a name like password, token or key stay hidden whatever you list.

```php
/** Harmless and useful for support, such as the address a package was installed from. Stored as sent. */
public function getLoggableArguments(): array { return ['url']; }

/** Objects of settings: the names in them are stored, the values as described above. */
public function getSettingsArguments(): array { return ['params']; }

/** Ids and choices that say something private together (an employee and the leave type "sick"). Left out wherever they appear in the arguments. */
public function getPrivateArguments(): array { return ['leave_type_id']; }
```

- An entry your add-on writes itself with `ActivityLog` while a call runs is stored without its text and details, unless its context has `'no_private_text' => true`. Set that only when it holds nothing the app sent and nothing from the site's records. Entries with the source `auth` and the audit events of MCP for J (`ActivityLog::AUDIT_EVENTS`) are always stored as written: don't use those names for your own.

## 6. Constructors must be cheap

All tools are built on **every** MCP request (including `tools/list` and every single tool call) and on the Options page. A constructor that boots a component, queries the database or reads files slows down every request, for every add-on on the site.

Keep the constructor to storing what you're given (`AbstractTool`'s constructor takes the database object), and do everything else in `run()`, which runs only when the tool is called.

## 7. Building on your extension's own REST API

If your extension already has a Joomla Web Services API, your add-on can use the same pieces. Proclaim's documented [REST API](https://github.com/Joomla-Bible-Study/Proclaim/wiki/REST-API) is a good example: its models filter by view level and campus, its field lists leave out server credentials and commenter emails, and its write rules force unpublished without Edit State, ignore `created_by` without Super User rights, and write action log entries.

Reuse those **classes**, not the HTTP endpoints. An MCP tool already runs inside a Joomla API request, as the signed-in user. Calling your REST API over HTTP from there would need a second token, a request back to the same server (which hosts and firewalls often block) and twice the work. Instead:

- read through the models your API controllers use, and keep to the fields your API views render;
- move the write rules and the action logging out of the API controllers into a class your controllers and your MCP tools can both call, so the two can't drift apart.

## 8. Prompts (since 2.17.0)

A prompt is a ready-made conversation starter an AI app can offer in its menu (Claude Desktop's "+" menu, Claude Code's slash commands), for a guided job such as "Create a quiz for an article". Implement `Cybersalt\Component\Csmcpforj\Administrator\MCP\PromptInterface` and register it in the same listener as your tools:

```php
if (method_exists($registry, 'registerPrompt')
    && interface_exists(\Cybersalt\Component\Csmcpforj\Administrator\MCP\PromptInterface::class)) {
    $registry->registerPrompt(new MyPrompt());
}
```

The check keeps your add-on working on older versions of MCP for J, which have no prompts. Keep the prompt class outside your `Tools` folder so it is only loaded when that check passes.

- A prompt only returns text that starts the conversation. Put the work, and every permission check, in tools.
- `getRequiredTools()` names the tools the prompt needs. The prompt is offered only when all of them are available to the session, so read-only mode, `?categories=` and Tool access hide it too.
- Not every AI app supports prompts (ChatGPT doesn't). Put anything the AI must know into a tool the prompt tells it to call, so asking in plain words works the same way. The CS Continuous Learning add-on's `cslearning_create_quiz` prompt and `start_cslearning_quiz_builder` tool are an example.

## Minimum version

Each section above says which version added the behaviour it describes. To require a version:

- In your installer script, read the version of the `pkg_csmcpforj` package from `#__extensions` (`manifest_cache`) and warn, or leave your plugin disabled, when it's older. MCP for J's own add-ons leave themselves disabled with a message when MCP for J isn't installed at all; see `script.php` in any of them.
- At run time, check for a feature rather than a version: `method_exists(ToolRegistry::class, 'collect')` is true from 2.15.0.

MCP for J's add-on hook dates from 1.0.0; the annotations from 2.1.0.

## Testing

- `tools/list` with your add-on enabled: your tools appear, with the annotations you meant. Then with `?read_only=1`: only your read tools are left.
- Options → Tool access lists your category, with your add-on named beside it.
- A restricted user (not a Super User) with only Use: your read tools work and refuse what that user can't see on the site; your write tools are refused.
- Make your listener throw on purpose once: your tools disappear, the Logs name your plugin, and every other tool still works.

## Getting listed in Browse MCP Add-ons

MCP for J's admin has a **Browse MCP Add-ons** catalog. If you'd like your add-on listed there, open an [issue on this repository](https://github.com/cybersalt/cs-mcp-for-j/issues) or use the [Cybersalt support form](https://www.cybersalt.com/services/support-request-form).
