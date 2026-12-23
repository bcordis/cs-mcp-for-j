<?php

/**
 * Offline tests for what the activity log keeps of a tool call (no Joomla needed):
 *
 *  1. CallPrivacy::summarise(): text a person may have written is never kept,
 *     ids, choices, switches and what a tool declares are.
 *  2. CallPrivacy::reason() / exception(): errors say what kind of problem it
 *     was, never their text.
 *  3. ActivityLog: during a call an entry is stored as written only when its
 *     writer says it holds no private text; "Everything" stores text again,
 *     without passwords.
 *  4. Server, the endpoint, the upload tools and the Options screen use it.
 *
 * Run: php tests/call-privacy-test.php
 */

declare(strict_types=1);

namespace {
	define('_JEXEC', 1);
}

// Just enough of Joomla for ActivityLog to write a row.
namespace Joomla\CMS\Component {
	class ComponentHelper
	{
		public static array $params = [];

		public static function getParams(string $option): object
		{
			return new class (self::$params) {
				public function __construct(private array $p)
				{
				}

				public function get(string $key, mixed $default = null): mixed
				{
					return $this->p[$key] ?? $default;
				}
			};
		}
	}
}

namespace Joomla\Database {
	interface DatabaseInterface
	{
	}
}

namespace Joomla\Utilities {
	class IpHelper
	{
		public static function getIp(): string
		{
			return '192.0.2.1';
		}
	}
}

namespace Joomla\CMS {
	class Factory
	{
		public static ?object $db = null;

		public static function getContainer(): object
		{
			return new class {
				public function get(string $id): object
				{
					return Factory::$db;
				}
			};
		}
	}
}

namespace {
	$root  = dirname(__DIR__);
	$admin = $root . '/packages/com_csmcpforj/admin';
	$tools = $root . '/packages/plg_system_csmcpforj/src/Tools';

	require $admin . '/src/Log/CallPrivacy.php';
	require $admin . '/src/Log/ActivityLog.php';

	use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
	use Cybersalt\Component\Csmcpforj\Administrator\Log\CallPrivacy;
	use Joomla\CMS\Component\ComponentHelper;
	use Joomla\CMS\Factory;

	$fail = 0;
	$pass = 0;

	$check = static function (bool $ok, string $name) use (&$fail, &$pass): void {
		if ($ok) {
			$pass++;

			return;
		}

		$fail++;
		fwrite(STDERR, "FAIL: $name\n");
	};
	$plain = static fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

	// ---- 1. summarise() ----

	$schema = ['properties' => [
		'employee_id' => ['type' => 'integer'],
		'type'        => ['type' => 'string', 'enum' => ['sick', 'holiday']],
		'half'        => ['type' => 'string', 'enum' => ['am', 'pm']],
		'language'    => ['type' => 'string'],
		'rows'        => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['kind' => ['enum' => ['a', 'b']], 'text' => []]]],
		'days_in'     => ['type' => 'array', 'items' => ['enum' => ['mon', 'tue']]],
		'balances'    => ['type' => 'object'],
	]];
	$args = [
		'employee_id'    => 42,
		'type'           => 'sick',
		'half'           => 'Anna told me she is pregnant',
		'hr_notes'       => 'Broken wrist, back in March',
		'phone'          => 6045550123,
		'salary'         => 61000.5,
		'confirm'        => true,
		'end'            => null,
		'comment'        => '',
		'webhook'        => 'https://hooks.example.test/services/T0/B0/abcdef',
		'password'       => 'hunter2hunter2',
		'pwd'            => 'hunter3hunter3',
		'language'       => 'en-GB',
		'context'        => 'Smith',
		'status'         => 'pregnant',
		'rows'           => [['kind' => 'a', 'text' => 'Diagnosis: flu'], ['kind' => 'Diagnosis: flu']],
		'days_in'        => ['mon', 'Tuesday because of chemo'],
		'ids'            => [3, 4],
		'groups'         => [2, 8],
		'member_ids'     => ['5', 'Anna'],
		'national_id'    => '1985021412',
		'tax_id'         => 850214123,
		'phone_id'       => 6045550123,
		'transaction_id' => '884421',
		'names'          => ['Anna Smith', 'Bo Li', '王芳'],
		'balances'       => ['Anna Smith' => 22, 'Smith' => 21, '6045550124' => true],
		'Ann Lee is ill' => 1,
	];
	$out  = CallPrivacy::summarise($args, $schema);
	$json = $plain($out);

	foreach (['Ann', 'wrist', 'pregnant', '604555', '61000', 'hooks.example', 'hunter', 'flu', 'chemo', 'Bo Li', '王芳', 'Smith', '22', '21', '1985', '850214', '884421'] as $private) {
		$check(!str_contains($json, $private), 'summarise: "' . $private . '" is not kept');
	}

	$check($out['employee_id'] === 42 && $out['ids'] === [3, 4] && $out['groups'] === [2, 8], 'summarise: record ids are kept, user groups too');
	$check($out['type'] === 'sick' && $out['confirm'] === true && $out['end'] === null && $out['comment'] === '', 'summarise: choices, switches and empty values are kept');
	$check($out['hr_notes'] === '[text, 27 characters]' && $out['phone'] === '[number]', 'summarise: text and numbers say what was there');
	$check($out['password'] === '[redacted]' && $out['pwd'] === '[redacted]', 'summarise: secrets are redacted');
	$check($out['language'] === 'en-GB' && $out['context'] === '[text, 5 characters]', 'summarise: a technical name is kept only when the schema has that argument');
	$check($out['rows'][0]['kind'] === 'a' && $out['rows'][1]['kind'] === '[text, 14 characters]', 'summarise: choices inside lists follow the schema');
	$check($out['days_in'][0] === 'mon' && $out['member_ids'] === ['5', '[text, 4 characters]'], 'summarise: lists are judged item by item');

	$none = $plain(CallPrivacy::summarise($args));
	$check(!preg_match('/Ann|wrist|Smith|pregnant/', $none) && str_contains($none, '42'), 'summarise: the same without a schema');

	$long = CallPrivacy::summarise(['ids' => range(1, 80), 'deep' => ['a' => ['b' => ['c' => ['d' => ['e' => 'secret text']]]]]]);
	$check(count($long['ids']) === 51 && !str_contains($plain($long), 'secret text'), 'summarise: long and deep structures are cut off');

	$told = CallPrivacy::summarise([
		'url' => 'https://me:pw@dl.example.test/a/pkg_x.zip?dlid=abc123#x', 'token' => 'abc', 'leave_type_id' => 3, 'employee_id' => 42,
		'rows' => [['employee_id' => 43, 'leave_type_id' => 3]],
		'settings' => ['sitename' => 'My site', 'redis_server_auth' => 'hunter2', 'debug' => false, 'smtpport' => 465, 'Zelda Privtest' => 'is pregnant', 'more' => ['Smith' => 1]],
	], ['properties' => ['rows' => ['items' => ['properties' => ['employee_id' => [], 'leave_type_id' => []]]]]], ['url', 'token'], ['leave_type_id'], ['settings']);
	$check($told['url'] === 'https://dl.example.test/a/pkg_x.zip?…', 'declared: an address keeps its path, not its login or query');
	$check($told['token'] === '[redacted]', 'declared: a tool can\'t declare a secret harmless');
	$check($told['leave_type_id'] === '[private]' && $told['employee_id'] === 42, 'declared: a private argument stays out');
	$check($told['rows'] === [['employee_id' => 43, 'leave_type_id' => '[private]']], 'declared: a private argument stays out inside lists too');
	$check($told['settings'] === ['sitename' => '[text, 7 characters]', 'redis_server_auth' => '[redacted]', 'debug' => false, 'smtpport' => '[number]',
		'[name 5, 14 characters]' => '[text, 11 characters]', 'more' => ['[name 1, 5 characters]' => '[number]']], 'declared: of settings the names stay, not the text → ' . $plain($told['settings']));

	foreach ([' https://me:pw@dl.example.test/a.zip?dlid=abc' => 'https://dl.example.test/a.zip?…', 'me:pw@dl.example.test/a.zip?dlid=abc' => 'dl.example.test/a.zip?…',
		'https://me:pw@dl.example.test/My Package.zip?dlid=abc123' => 'https://dl.example.test/My Package.zip?…', "https://me:pw@h.test/a\nb?key=abc" => "https://h.test/a\nb?…",
		'//u:p@h.test/x' => '//h.test/x', 'com_content/article/default.php' => 'com_content/article/default.php'] as $given => $kept) {
		$check(CallPrivacy::summarise(['url' => $given], [], ['url'])['url'] === $kept, 'declared: ' . $kept);
	}

	$names = CallPrivacy::summarise(['params' => ['MetaAuthor' => true, 'menu-meta_description' => 'x y', 'Anna Smith' => 1]], [], [], [], ['params'])['params'];
	$check(array_keys($names) === ['MetaAuthor', 'menu-meta_description', '[name 3, 10 characters]'], 'declared: setting names with capitals and hyphens stay');

	// ---- 2. reason() and exception() ----

	$errors = [
		'You sent: Anna Smith is pregnant and will be away from March',
		"Duplicate entry 'anna-smith-sick-note' for key 'alias'",
		'Employee Anna Smith (604-555-0123) has no sick days left',
		'Nothing was done: this mails “Anna Smith” and \'Bo Li\'. Pass confirm: true to go ahead.',
		'A file named Zelda-Privtest-sick-note.txt already exists.',
		'SØREN was not found.',
		'near \'Smith is pregnant\' at line 1',
		str_repeat('"', 20000) . 'Anna',
	];

	foreach ($errors as $i => $text) {
		$check(!preg_match('/Anna|Smith|pregnant|Zelda|Bo Li|SØREN|604|sick/iu', CallPrivacy::reason($text)), 'reason: private text ' . $i . ' stays out → ' . CallPrivacy::reason($text));
	}

	$check(CallPrivacy::reason('Article 9 not found.') === 'not found [20 characters, not stored]', 'reason: not found');
	$check(str_starts_with(CallPrivacy::reason('x refused by Next Leave (409): it changed since you read it'), 'changed in the meantime, status 409 ['), 'reason: with an HTTP status');
	$check(str_contains(CallPrivacy::reason('leave_type_id is required.', ['properties' => ['leave_type_id' => [], 'note' => []]]), 'argument missing, about leave_type_id'), 'reason: names the tool\'s own argument');
	$check(str_starts_with(CallPrivacy::reason('Hello Anna'), 'no known reason ['), 'reason: says when it doesn\'t know');
	$check(str_starts_with(CallPrivacy::reason('com_content rejected Anna: COM_CONTENT_ERROR_UNIQUE_ALIAS'), 'COM_CONTENT_ERROR_UNIQUE_ALIAS ['), 'reason: a message code stays');
	$check(!str_contains(CallPrivacy::reason('ANNA_SMITH_IS_ILL and COM_ANNA'), 'ANNA'), 'reason: other capitals don\'t');
	$check(str_contains(CallPrivacy::reason("bad \xC3( bytes not found"), 'not found'), 'reason: broken UTF-8 does no harm');

	$start = microtime(true);
	$mem   = memory_get_usage();
	$big   = str_repeat('Lorem ipsum dolor sit amet ', 800000);
	$base  = memory_get_usage() - $mem;
	memory_reset_peak_usage();
	CallPrivacy::reason($big);
	CallPrivacy::summarise(['content_base64' => $big]);
	$check(microtime(true) - $start < 2.0 && memory_get_peak_usage() - $mem < $base + 8388608, 'a 20 MB value costs no extra memory or time');

	$thrower = static function (string $secret, int $phone): void {
		throw new \RuntimeException("O'Brien has chemo: $secret", 7, new \InvalidArgumentException('caused by Søren'));
	};

	try {
		$thrower("Anna's diagnosis", 6045550123);
	} catch (\Throwable $e) {
		$where = CallPrivacy::exception($e, $root);
	}

	$check(!preg_match('/Brien|chemo|Anna|Søren|604/u', $plain($where)), 'exception: message, previous one and trace arguments stay out');
	$check($where['class'] === 'RuntimeException' && $where['code'] === 7 && str_starts_with($where['at'], '/tests/call-privacy-test.php:') && $where['trace'] !== [], 'exception: where it happened stays');

	try {
		(static fn (int $n) => $n)('Anna');
	} catch (\Throwable $e) {
		$typed = CallPrivacy::exception($e)['reason'];
	}

	$check(str_contains($typed, 'must be of type int, string given') && !str_contains($typed, 'Anna'), 'exception: PHP\'s own words about types stay');
	$check(!str_contains($typed, 'call-privacy-test'), 'exception: a closure named after its file (PHP 8.4) is just a closure');

	try {
		intdiv(...['Anna' => 1]);
	} catch (\Throwable $e) {
		$check(!str_contains($plain(CallPrivacy::exception($e)), 'Anna'), 'exception: other PHP messages can hold values and stay out');
	}

	$check(!str_contains(CallPrivacy::reason('Call (416) 555-0123 now'), 'status'), 'reason: a phone number is no status');
	$check(CallPrivacy::name('list_articles') === 'list_articles' && CallPrivacy::method('server/discover') === 'server/discover'
		&& CallPrivacy::method('logging/setLevel') === 'logging/setLevel', 'name: a tool or method name stays');
	$check(str_starts_with(CallPrivacy::reason('x has no argument named y'), 'unknown argument ['), 'reason: an unknown argument is not "not found"');
	$check(CallPrivacy::name('anna-smith-is-pregnant') === '[name, 22 characters]' && CallPrivacy::method('anna-smith') === '[name, 10 characters]', 'name: words with hyphens don\'t');
	$check(CallPrivacy::name('Anna Smith is ill') === '[name, 17 characters]', 'name: anything else doesn\'t');
	$check(CallPrivacy::file('images/Zelda-Privtest.sick/note.PDF') === '….pdf' && CallPrivacy::file('images/a.Anna Smith') === '….?', 'file: only the extension');

	$masked = CallPrivacy::maskSecrets('{"password":"hunter2","note":"x","api_key" : "k1","url":"https://a.test/?dlid=abc123&x=1","token":"cut o');
	$check(!preg_match('/hunter2|k1|abc123|cut o/', $masked) && str_contains($masked, '"note":"x"') && str_contains($masked, 'x=1'), 'maskSecrets: → ' . $masked);

	foreach (['{"name":"x","arguments":"{\\"password\\":\\"hunter2\\",\\"note\\":\\"x\\"}"}', '{"pin_token": 48151623}', 'Authorization: Bearer hunter2hunter2', 'ftp://me:hunter2@h.test/'] as $text) {
		$check(!preg_match('/hunter2|48151623/', CallPrivacy::maskSecrets($text)), 'maskSecrets: → ' . CallPrivacy::maskSecrets($text));
	}

	// Lists, objects and name/value pairs under such a name, in JSON that is whole, cut off, or inside other text.
	foreach (['{"api_keys":["sk_A","sk_B"],"n":1}', '{"secrets":{"stripe":{"live":"sk_A"},"b":"sk_B"},"n":1}', '[{"name":"api_key","value":"sk_A"}]',
		'{"a":"{\\"tokens\\":[\\"sk_A\\",\\"sk_B\\"]}"}', '{"n":1,"api_keys":["sk_A","sk_', 'Failed with {"tokens":{"a":["sk_A"],"b":"sk_B"},"n":1} twice',
		'Failed: [{"name":"api_key","value":"sk_A"},{"name":"secret","value":"sk_B"}] x', 'x {\\"secrets\\":{\\"s\\":{\\"t\\":\\"sk_A\\"},\\"b\\":\\"sk_B\\"}} x',
		'x {\\"name\\":\\"api_key\\",\\"value\\":\\"sk_A\\"} x', 'x {"licence":"sk_A","card_pin":"sk_B"} x', '{"api_key":"sk_A","fill":"' . str_repeat('x', 300000) . '"}',
		"{\n  \"encryption_key\": \"sk_A\"\n}", 'Sent {\\"api_keys\\":[\\"sk_A\\",\\"sk_B\\"]} there'] as $text) {
		$check(!str_contains(CallPrivacy::maskSecrets($text), 'sk_'), 'maskSecrets, lists and objects: → ' . mb_substr(CallPrivacy::maskSecrets($text), 0, 200));
	}

	$check(CallPrivacy::maskSecrets('{"author":"Tim","n":1.0,"list":[1,2],"u":"a/b é"}') === '{"author":"Tim","n":1.0,"list":[1,2],"u":"a/b é"}', 'maskSecrets: JSON without secrets stays as it is');
	$check(CallPrivacy::maskSecrets('x {"shipping":"fast","keywords":"a b","name":"Tim","value":3} x') === 'x {"shipping":"fast","keywords":"a b","name":"Tim","value":3} x', 'maskSecrets: names that only look a bit like one stay');
	$check(str_contains(CallPrivacy::maskSecrets('Failed with {"tokens":["sk_A"],"n":17} twice'), '"n":17} twice'), 'maskSecrets: what follows a list stays');

	$named = ['properties' => ['context' => ['type' => 'string'], 'driver' => ['type' => 'string'], 'extension' => ['type' => 'string'], 'component' => ['type' => 'string']]];
	$check(CallPrivacy::summarise(['context' => 'HIV', 'driver' => 'Smith', 'extension' => 'com_content', 'component' => 'root.1'], $named)
		=== ['context' => '[text, 3 characters]', 'driver' => '[text, 5 characters]', 'extension' => 'com_content', 'component' => 'root.1'], 'summarise: a context or an extension only when it looks like one');

	// ---- 3. ActivityLog ----

	Factory::$db = new class implements \Joomla\Database\DatabaseInterface {
		public array $rows = [];

		public function insertObject(string $table, object &$row): bool
		{
			$this->rows[] = clone $row;

			return true;
		}

		/** One write in fifty also purges old rows (at random): the query builder's calls, and an empty log. */
		public function __call(string $name, array $args): mixed
		{
			return match ($name) {
				'getQuery', 'setQuery', 'select', 'from', 'where', 'delete', 'execute' => $this,
				'quoteName', 'quote' => $args[0],
				'loadResult' => 0,
				default => throw new \RuntimeException('not needed here: ' . $name),
			};
		}
	};
	$last = static fn (): string => $plain(end(Factory::$db->rows));
	$me   = ['user_id' => 5];

	ActivityLog::beginCall();
	ActivityLog::info('mcp', 'addon.note', 'Broken wrist of Anna was not found', $me + ['subject' => 'images/Anna Smith', 'details' => ['note' => 'Broken wrist']]);
	$check(!preg_match('/wrist|Anna/', $last()) && str_contains($last(), 'not found'), 'log: an entry an add-on writes during a call loses its text');
	ActivityLog::exception('mcp', 'tools/call', $e = new \RuntimeException('Broken wrist'), $me + ['subject' => 'x']);
	$check(!str_contains($last(), 'wrist') && str_contains($last(), 'RuntimeException') && str_contains($last(), 'call-privacy-test.php'), 'log: an exception during a call says where, not what');
	ActivityLog::exception('mcp', 'tools/call', $e, $me + ['subject' => 'Anna Smith', 'details' => ['note' => 'Broken wrist']]);
	$check(!preg_match('/wrist|Anna/', $last()), 'log: an exception keeps no subject or details of its writer');
	ActivityLog::beginCall();
	ActivityLog::endCall();
	ActivityLog::info('mcp', 'addon.note', 'Broken wrist', $me);
	$check(!str_contains($last(), 'wrist'), 'log: a call inside a call doesn\'t end the protection');
	ActivityLog::warning('mcp', 'tools/call', 'x returned an error: not found', $me + ['no_private_text' => true, 'details' => ['arguments' => ['id' => 7]]]);
	$check(str_contains($last(), 'x returned an error') && preg_match('/id\W+7/', $last()) === 1, 'log: an entry marked as harmless is stored as written');
	ActivityLog::warning('mcp', 'restricted.switched_on', 'Restricted tools: "Install extensions" was switched on by tim', $me);
	$check(str_contains($last(), 'Install extensions'), 'log: the audit entries stay as they are');
	ActivityLog::warning('auth', 'auth.token_reset', 'The Joomla API token of tim was reset', $me);
	$check(str_contains($last(), 'token of tim'), 'log: sign-in entries stay as they are');
	ActivityLog::endCall();

	ActivityLog::info('mcp', 'initialize', 'Claude "My own app" connected', $me);
	$check(str_contains($last(), 'My own app'), 'log: entries outside a call are left alone');
	ActivityLog::exception('mcp', 'media.upload_link', new \RuntimeException('Zelda-note.txt'), $me + ['private' => true]);
	$check(!str_contains($last(), 'Zelda'), 'log: an exception can be marked private outside a call');

	$check(!ActivityLog::keepsText(), 'log: text is left out by default');
	ComponentHelper::$params = ['log_arguments' => 'something else'];
	$check(!ActivityLog::keepsText(), 'log: an unknown setting means without text');
	ComponentHelper::$params = ['log_arguments' => 'full'];
	$check(ActivityLog::keepsText(), 'log: "Everything" keeps text');
	ActivityLog::beginCall();
	ActivityLog::warning('mcp', 'tools/call', 'x returned an error: Broken wrist', $me);
	$check(str_contains($last(), 'wrist'), 'log: "Everything" leaves entries as they are');
	ActivityLog::endCall();
	$full = ActivityLog::redact(['password' => 'hunter2', 'note' => 'Broken wrist', 'url' => 'https://a.test/x?dlid=abc123']);
	$check($full['password'] === '[redacted]' && $full['note'] === 'Broken wrist' && !str_contains($full['url'], 'abc123'), 'log: "Everything" still leaves secrets out');

	// ---- 4. Wiring ----

	$server = (string) file_get_contents($admin . '/src/MCP/Server.php');
	$check(substr_count($server, 'ActivityLog::redact(') === 1, 'Server: raw arguments reach the log only through argumentsForLog()');
	$check(preg_match('/ActivityLog::beginCall\(\);.{0,200}finally \{\s+ActivityLog::endCall\(\)/s', $server) === 1, 'Server: every call is closed again');
	$check(str_contains($server, "\$method === 'tools/call' || \$method === 'prompts/get'"), 'Server: prompts are covered too');
	$check(substr_count($server, '$tool->execute(') === 1 && preg_match('/\$this->running = true;\s+\$result\s+= \$tool->execute\(/', $server) === 1, 'Server: what a running tool throws is its text');
	$config = (string) file_get_contents($tools . '/GlobalConfiguration/SetGlobalConfigurationTool.php');
	$check(!str_contains($config, 'getLoggableArguments') && str_contains($config, "'global_config.changed'"), 'Global Configuration: says what changed, not what was sent');

	require $admin . '/src/MCP/ToolResult.php';
	$made = \Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult::error('Anna is ill');
	$check(str_starts_with($made->madeAt, 'call-privacy-test.php:') && $made->isError && !str_contains($plain($made->toArray()), 'call-privacy'), 'ToolResult: knows where an error was made, the app isn\'t told');
	$made = \Cybersalt\Component\Csmcpforj\Administrator\MCP\ToolResult::error('x', $e);
	$check($made->madeAt === basename($e->getFile()) . ':' . $e->getLine(), 'ToolResult: or where the exception came from');
	$check(substr_count($server, '$e->getMessage(),') <= 1 && !str_contains($server, "' refused: ' . \$e->getMessage()"), 'Server: no exception text goes straight into an entry');
	$check(preg_match_all('/mb_substr\(CallPrivacy::maskSecrets\(\$text\), 0, \d+\)/', $server) === 2 && !str_contains($server, 'mb_substr($text') && substr_count($server, 'ActivityLog::keepsText()') >= 4, 'Server: answers are stored only when text is kept');

	$endpoint = (string) file_get_contents($root . '/packages/com_csmcpforj/api/src/Controller/McpController.php');
	$check(preg_match("/ActivityLog::keepsText\(\) \? \['body_start'/", $endpoint) === 1, 'endpoint: a request that isn\'t valid JSON is not stored');

	foreach (['/Media/UploadMediaTool.php', '/Media/CreateMediaUploadLinkTool.php'] as $file) {
		$check(str_contains((string) file_get_contents($tools . $file), 'ActivityLog::keepsText() ?'), 'uploads: ' . basename($file) . ' leaves names out');
	}

	$check(str_contains((string) file_get_contents($admin . '/src/Helper/MediaUploadLink.php'), 'CallPrivacy::file('), 'uploads: files sent through a link too');

	// Anything new that writes to the log from a tool must have thought about it.
	foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tools, \FilesystemIterator::SKIP_DOTS)) as $file) {
		$code = (string) file_get_contents((string) $file);

		if (preg_match('/ActivityLog::(?:success|info|warning|error)\(/', $code) === 1) {
			$check(str_contains($code, "'no_private_text' => true"), 'tools: ' . basename((string) $file) . ' says its entry holds no private text');
		}
	}

	$config = simplexml_load_file($admin . '/config.xml');
	$field  = $config->xpath('//field[@name="log_arguments"]')[0] ?? null;
	$check($field !== null && (string) $field['default'] === 'safe' && (string) $field['validate'] === 'options', 'config.xml: safe by default');
	$check(str_contains((string) file_get_contents($admin . '/src/Helper/ProtectedOptionsGuard.php'), "'log_arguments',"), 'Options: only a Super User changes it');
	$check(!str_contains((string) file_get_contents($admin . '/src/MCP/OwnOptions.php'), 'log_arguments'), 'Options: an AI app can\'t change it');

	foreach (glob($admin . '/language/*/com_csmcpforj.ini') as $ini) {
		$n = preg_match_all('/^COM_CSMCPFORJ_CONFIG_LOG_ARGUMENTS_(?:LABEL|DESC|SAFE|FULL)=".+"\r?$/m', (string) file_get_contents($ini));
		$check($n === 4, 'language: ' . basename(dirname($ini)));
	}

	echo "call-privacy: $pass passed, $fail failed\n";

	exit($fail === 0 ? 0 : 1);
}
