<?php

/**
 * Offline tests for what the activity log keeps of a tool call (no Joomla needed):
 *
 *  1. CallPrivacy::summarise(): text a person may have written is never kept,
 *     ids, choices and switches are.
 *  2. CallPrivacy::clean() / cleanTrace(): errors don't repeat it either.
 *  3. ActivityLog cleans every entry written during a call, and only then;
 *     "Everything" stores text again, never passwords.
 *  4. Server and the Options screen are wired to it.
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
	$admin = dirname(__DIR__) . '/packages/com_csmcpforj/admin';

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

	// ---- 1. summarise() ----

	$schema = ['properties' => [
		'type'    => ['type' => 'string', 'enum' => ['sick', 'holiday']],
		'half'    => ['type' => 'string', 'enum' => ['am', 'pm']],
		'rows'    => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['kind' => ['enum' => ['a', 'b']]]]],
		'days_in' => ['type' => 'array', 'items' => ['enum' => ['mon', 'tue']]],
	]];
	$args = [
		'employee_id' => 42,
		'type'        => 'sick',
		'half'        => 'Anna told me she is pregnant',
		'hr_notes'    => 'Broken wrist, back in March',
		'phone'       => 6045550123,
		'salary'      => 61000.5,
		'confirm'     => true,
		'end'         => null,
		'comment'     => '',
		'webhook'     => 'https://hooks.example.test/services/T0/B0/abcdef',
		'password'    => 'hunter2hunter2',
		'language'    => 'en-GB',
		'status'      => 'he is on sick leave',
		'rows'        => [['kind' => 'a', 'text' => 'Diagnosis: flu'], ['kind' => 'Diagnosis: flu']],
		'days_in'     => ['mon', 'Tuesday because of chemo'],
		'ids'         => [3, 4],
		'member_ids'  => ['5', 'Anna'],
		'names'       => ['Anna Smith', 'Bo Li'],
		'balances'    => ['Anna Smith' => 22, 'anna@example.test' => 3],
	];
	$out  = CallPrivacy::summarise($args, $schema);
	$json = (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

	foreach (['Anna', 'wrist', 'pregnant', '6045550123', '61000', 'hooks.example', 'hunter2', 'sick leave', 'flu', 'chemo', 'Bo Li', 'example.test', '22'] as $private) {
		$check(!str_contains($json, $private), 'summarise: "' . $private . '" is not kept');
	}

	$check($out['employee_id'] === 42 && $out['ids'] === [3, 4], 'summarise: ids are kept');
	$check($out['type'] === 'sick' && $out['confirm'] === true && $out['end'] === null && $out['comment'] === '', 'summarise: choices, switches and empty values are kept');
	$check($out['hr_notes'] === '[text, 27 characters]' && $out['phone'] === '[number]', 'summarise: text and numbers say what was there');
	$check($out['password'] === '[redacted]', 'summarise: secrets are redacted');
	$check($out['language'] === 'en-GB' && $out['status'] === '[text, 19 characters]', 'summarise: a technical name is kept only when it looks like one');
	$check($out['rows'][0]['kind'] === 'a' && $out['rows'][1]['kind'] === '[text, 14 characters]', 'summarise: choices inside lists follow the schema');
	$check($out['days_in'][0] === 'mon' && $out['member_ids'][0] === '5' && $out['member_ids'][1] === '[text, 4 characters]', 'summarise: lists are judged item by item');

	$plain = (string) json_encode(CallPrivacy::summarise($args));
	$check(!str_contains($plain, 'Anna') && !str_contains($plain, 'wrist') && str_contains($plain, '42'), 'summarise: the same without a schema');

	$long = CallPrivacy::summarise(['ids' => range(1, 80), 'deep' => ['a' => ['b' => ['c' => ['d' => ['e' => 'secret text']]]]]]);
	$check(count($long['ids']) === 51 && !str_contains((string) json_encode($long), 'secret text'), 'summarise: long and deep structures are cut off');

	$url = CallPrivacy::summarise(['url' => 'https://me:pw@dl.example.test/a/pkg_x.zip?dlid=abc123#x', 'token' => 'abc'], [], ['url', 'token']);
	$check($url['url'] === 'https://dl.example.test/a/pkg_x.zip?…', 'summarise: a declared address keeps its path, not its login or query');
	$check($url['token'] === '[redacted]', 'summarise: a tool can\'t declare a secret harmless');

	// ---- 2. clean() ----

	$note = 'Broken wrist, back in March after "surgery" at St. Paul\'s';
	$a    = ['hr_notes' => $note, 'name' => 'Søren', 'language' => 'en-GB', 'id' => 1234567, 'phone' => 6045550123, 'more' => ['deep' => 'inner text here']];

	foreach ([
		'as sent'      => 'Refused: ' . $note . ' is too long',
		'shortened'    => 'Refused: ' . mb_substr($note, 0, 40) . '…',
		'as JSON'      => 'Refused: ' . json_encode($note),
		'as HTML'      => 'Refused: ' . htmlspecialchars($note, ENT_QUOTES),
		'other case'   => 'Refused: ' . strtoupper($note),
		'in SQL'       => "Duplicate entry '" . addslashes($note) . "' for key",
		'in lists'     => 'Refused: inner text here',
		'a short name' => 'No employee called Søren was found',
		'a number'     => 'No such number 6045550123',
	] as $how => $text) {
		$clean = CallPrivacy::clean($text, $a);
		$check(!preg_match('/wrist|March|surgery|Paul|inner text|Søren|6045550123/iu', $clean), 'clean: ' . $how . ' → ' . $clean);
	}

	$check(CallPrivacy::clean('Article 1234567 in en-GB was not found.', $a) === 'Article 1234567 in en-GB was not found.', 'clean: ids and technical names stay');
	$check(CallPrivacy::clean('Mail to anna.smith@example.test failed', []) === 'Mail to [e-mail] failed', 'clean: e-mail addresses go');
	$check(CallPrivacy::clean('It posts to https://u:p@hooks.example.test/T0/B0?k=1 now', []) === 'It posts to https://hooks.example.test/… now', 'clean: only the host of an address stays');
	$check(CallPrivacy::clean('The list "Anna\'s chemo dates" is shared', []) === 'The list "[text]" is shared', 'clean: quoted text goes');
	$check(CallPrivacy::clean('"catid" is required.', []) === '"catid" is required.', 'clean: quoted argument names stay');
	$check(CallPrivacy::clean("bad \xC3( bytes", ['x' => "bad \xC3( bytes"]) !== '', 'clean: broken UTF-8 does no harm');
	$check(!str_contains(CallPrivacy::cleanTrace("#0 /a/b.php(3): save('Broken wrist...', 5)\n#1 {main}"), 'wrist'), 'cleanTrace: arguments go');

	$big   = str_repeat('Lorem ipsum dolor sit amet ', 20000);
	$start = microtime(true);
	CallPrivacy::clean('Error: ' . $big, ['text' => $big, 'more' => array_fill(0, 500, 'some repeated words')]);
	$check(microtime(true) - $start < 2.0, 'clean: a large text is quick');

	// ---- 3. ActivityLog ----

	Factory::$db = new class implements \Joomla\Database\DatabaseInterface {
		public array $rows = [];

		public function insertObject(string $table, object &$row): bool
		{
			$this->rows[] = clone $row;

			return true;
		}

		public function __call(string $name, array $args): mixed
		{
			throw new \RuntimeException('not needed here');
		}
	};
	$last = static fn (): string => json_encode(end(Factory::$db->rows), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

	ActivityLog::beginCall($a);
	ActivityLog::exception('mcp', 'tools/call', new \RuntimeException('Duplicate entry \'' . $note . '\'', 1, new \RuntimeException('caused by Søren')), ['subject' => 'x', 'user_id' => 5]);
	$check(!preg_match('/wrist|Søren/u', $last()) && str_contains($last(), 'Duplicate entry'), 'log: an exception a tool logs itself is cleaned, with its previous one');
	ActivityLog::warning('mcp', 'tools/call', 'x returned an error: ' . $note, ['user_id' => 5, 'details' => ['note' => ['inner' => $note], 'arguments' => ['id' => 7]]]);
	$check(!str_contains($last(), 'wrist') && preg_match('/id\W+7/', $last()) === 1, 'log: summary and nested details are cleaned, the arguments\' summary stays');
	ActivityLog::endCall();

	ActivityLog::info('mcp', 'initialize', 'Claude "My own app" connected', ['user_id' => 5]);
	$check(str_contains($last(), 'My own app'), 'log: entries outside a call are left alone');

	$check(!ActivityLog::keepsText(), 'log: text is left out by default');
	ComponentHelper::$params = ['log_arguments' => 'something else'];
	$check(!ActivityLog::keepsText(), 'log: an unknown setting means without text');
	ComponentHelper::$params = ['log_arguments' => 'full'];
	$check(ActivityLog::keepsText(), 'log: "Everything" keeps text');
	ActivityLog::beginCall($a);
	ActivityLog::warning('mcp', 'tools/call', 'x returned an error: ' . $note, ['user_id' => 5]);
	$check(str_contains($last(), 'wrist'), 'log: "Everything" leaves messages as they are');
	ActivityLog::endCall();
	$full = ActivityLog::redact(['password' => 'hunter2hunter2', 'note' => 'Broken wrist']);
	$check($full['password'] === '[redacted]' && $full['note'] === 'Broken wrist', 'log: "Everything" still redacts secrets');

	// ---- 4. Wiring ----

	$server = (string) file_get_contents($admin . '/src/MCP/Server.php');
	$check(substr_count($server, 'ActivityLog::redact(') === 1, 'Server: raw arguments reach the log only through argumentsForLog()');
	$check(preg_match('/ActivityLog::beginCall\(.{0,200}finally \{\s+ActivityLog::endCall\(\)/s', $server) === 1, 'Server: every call is closed again');
	$check(!preg_match("/'result' => mb_substr\(\(string\)/", $server), 'Server: no answer is stored directly');

	$config = simplexml_load_file($admin . '/config.xml');
	$field  = $config->xpath('//field[@name="log_arguments"]')[0] ?? null;
	$check($field !== null && (string) $field['default'] === 'safe' && (string) $field['validate'] === 'options', 'config.xml: safe by default');

	$guard = (string) file_get_contents($admin . '/src/Helper/ProtectedOptionsGuard.php');
	$check(str_contains($guard, "'log_arguments',"), 'Options: only a Super User changes it');
	$own = (string) file_get_contents($admin . '/src/MCP/OwnOptions.php');
	$check(!str_contains($own, 'log_arguments'), 'Options: an AI app can\'t change it');

	foreach (glob($admin . '/language/*/com_csmcpforj.ini') as $ini) {
		$n = preg_match_all('/^COM_CSMCPFORJ_CONFIG_LOG_ARGUMENTS_(?:LABEL|DESC|SAFE|FULL)=".+"\r?$/m', (string) file_get_contents($ini));
		$check($n === 4, 'language: ' . basename(dirname($ini)));
	}

	echo "call-privacy: $pass passed, $fail failed\n";

	exit($fail === 0 ? 0 : 1);
}
