<?php

/**
 * The activity log under a flood of anonymous requests (entries with no
 * signed-in user and no OAuth app, which anyone can cause):
 *  - throttle(): write / last / skip around ANON_PER_HOUR;
 *  - write(): at most ANON_PER_HOUR anonymous entries per event, status and
 *    address per hour, the last one saying so; other addresses, other
 *    statuses, older entries and entries with a user or an app are not held
 *    back;
 *  - purge(): over MAX_ROWS, anonymous info/success rows go first, then
 *    anonymous warning/error rows, and only then rows with a user or app.
 *
 * Offline: a small in-memory stand-in for Joomla's database and the few
 * Joomla classes ActivityLog calls (stubs below).
 *
 * Run: php tests/activity-log-flood-test.php
 */

declare(strict_types=1);

namespace Joomla\Database {
	interface DatabaseInterface {}
}

namespace Joomla\Utilities {
	class IpHelper
	{
		public static string $ip = '203.0.113.1';

		public static function getIp(): string
		{
			return self::$ip;
		}
	}
}

namespace Joomla\CMS\Component {
	class ComponentHelper
	{
		public static function getParams(string $option): object
		{
			return new class {
				public function get(string $key, $default = null)
				{
					return $default;
				}
			};
		}
	}
}

namespace Joomla\CMS {
	class Factory
	{
		public static $db;

		public static function getContainer(): object
		{
			return new class {
				public function get(string $id)
				{
					return Factory::$db;
				}
			};
		}
	}
}

namespace {
	define('_JEXEC', 1);

	require dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/Log/ActivityLog.php';

	use Cybersalt\Component\Csmcpforj\Administrator\Log\ActivityLog;
	use Joomla\CMS\Factory;
	use Joomla\Database\DatabaseInterface;
	use Joomla\Utilities\IpHelper;

	/** Just enough of Joomla's query builder for ActivityLog. */
	final class FakeQuery
	{
		public string $type = 'select';
		public string $select = '';
		public array $where = [];
		public string $order = '';
		public int $limit = 0;
		public int $offset = 0;

		public function select($s): self { $this->select = (string) $s; return $this; }
		public function from($t): self { return $this; }
		public function delete($t = null): self { $this->type = 'delete'; return $this; }
		public function where($c): self { $this->where[] = (string) $c; return $this; }
		public function order($o): self { $this->order = (string) $o; return $this; }
		public function setLimit($limit = 0, $offset = 0): self { $this->limit = (int) $limit; $this->offset = (int) $offset; return $this; }
	}

	/** An in-memory table that understands the conditions ActivityLog writes. */
	final class FakeDb implements DatabaseInterface
	{
		public array $rows = [];
		public int $nextId = 1;
		private ?FakeQuery $query = null;

		public function getQuery($new = false): FakeQuery { return new FakeQuery(); }
		public function quoteName($name, $as = null): string { return '`' . $name . '`'; }
		public function quote($text, $escape = true): string { return "'" . str_replace("'", "''", (string) $text) . "'"; }
		public function setQuery($query, $offset = 0, $limit = 0): self { $this->query = $query; return $this; }

		public function insertObject($table, &$object, $key = null): bool
		{
			$object->id = $this->nextId++;
			$this->rows[$object->id] = clone $object;

			return true;
		}

		private function matches(object $row, string $cond): bool
		{
			if (!preg_match("/^`(\\w+)` (>=|<=|=|<|NOT IN|IN) (.+)$/", $cond, $m)) {
				throw new \RuntimeException('Fake DB cannot read: ' . $cond);
			}

			$value = static fn (string $v) => str_starts_with($v, "'") ? str_replace("''", "'", substr($v, 1, -1)) : (int) $v;
			$have  = $row->{$m[1]};

			if ($m[2] === 'IN' || $m[2] === 'NOT IN') {
				$list = array_map($value, array_map('trim', explode(',', trim($m[3], '()'))));

				return in_array($have, $list, true) === ($m[2] === 'IN');
			}

			$want = $value($m[3]);

			return match ($m[2]) {
				'='  => $have == $want,
				'>=' => $have >= $want,
				'<=' => $have <= $want,
				'<'  => $have < $want,
			};
		}

		private function selected(): array
		{
			$rows = array_filter($this->rows, function (object $r): bool {
				foreach ($this->query->where as $cond) {
					if (!$this->matches($r, $cond)) {
						return false;
					}
				}

				return true;
			});

			ksort($rows);

			if (str_contains($this->query->order, 'DESC')) {
				$rows = array_reverse($rows, true);
			}

			$rows = array_values($rows);

			return $this->query->limit > 0 ? array_slice($rows, $this->query->offset, $this->query->limit) : $rows;
		}

		public function execute(): bool
		{
			foreach ($this->selected() as $row) {
				unset($this->rows[$row->id]);
			}

			return true;
		}

		public function loadColumn(): array
		{
			return array_map(static fn ($r) => $r->id, $this->selected());
		}

		public function loadResult()
		{
			$rows = $this->selected();

			if ($this->query->select === 'COUNT(*)') {
				return count($rows);
			}

			if (str_starts_with($this->query->select, 'MAX(')) {
				return $rows === [] ? null : max(array_map(static fn ($r) => $r->id, $rows));
			}

			return $rows === [] ? null : $rows[0]->id;
		}
	}

	$pass = 0;
	$fail = 0;

	$check = static function (bool $ok, string $what) use (&$pass, &$fail): void {
		if ($ok) {
			$pass++;
		} else {
			$fail++;
			echo "FAIL: $what\n";
		}
	};

	$limit = ActivityLog::ANON_PER_HOUR;

	// 1. throttle() and isAnonymous().
	$check(ActivityLog::throttle(0, $limit) === 'write', 'first entry written');
	$check(ActivityLog::throttle($limit - 2, $limit) === 'write', 'below the limit written');
	$check(ActivityLog::throttle($limit - 1, $limit) === 'last', 'the last one says the limit is reached');
	$check(ActivityLog::throttle($limit, $limit) === 'skip', 'at the limit skipped');
	$check(ActivityLog::throttle($limit + 5, $limit) === 'skip', 'over the limit skipped');
	$check(ActivityLog::isAnonymous((object) ['user_id' => 0, 'client_id' => '']), 'no user, no app: anonymous');
	$check(!ActivityLog::isAnonymous((object) ['user_id' => 7, 'client_id' => '']), 'user: not anonymous');
	$check(ActivityLog::isAnonymous((object) ['user_id' => 0, 'client_id' => 'abc']), 'an app with no signed-in user: anonymous (anyone can register an app)');

	// 2. write() throttling.
	$db          = new FakeDb();
	Factory::$db = $db;
	$count       = static fn (callable $f): int => count(array_filter($db->rows, $f));

	for ($i = 0; $i < $limit + 30; $i++) {
		ActivityLog::info('oauth', 'oauth.discovery', 'Sent the metadata.');
	}

	$discovery = array_values(array_filter($db->rows, static fn ($r) => $r->event === 'oauth.discovery'));
	$check(count($discovery) === $limit, 'one address: ' . $limit . ' discovery entries kept per hour (got ' . count($discovery) . ')');
	$check(str_ends_with(end($discovery)->summary, ActivityLog::THROTTLE_NOTE), 'the last one written says further ones are not logged');
	$check(!str_contains($discovery[0]->summary, 'Limit reached'), 'earlier ones carry no note');

	ActivityLog::warning('oauth', 'oauth.discovery', 'Refused.');
	$check($count(static fn ($r) => $r->event === 'oauth.discovery' && $r->status === 'warning') === 1, 'another status has its own allowance');

	ActivityLog::info('auth', 'auth.challenge', 'Answered 401.');
	$check($count(static fn ($r) => $r->event === 'auth.challenge') === 1, 'another event has its own allowance');

	IpHelper::$ip = '198.51.100.9';
	ActivityLog::info('oauth', 'oauth.discovery', 'Sent the metadata.');
	$check($count(static fn ($r) => $r->ip === '198.51.100.9') === 1, 'another address has its own allowance');
	IpHelper::$ip = '203.0.113.1';

	for ($i = 0; $i < $limit + 10; $i++) {
		ActivityLog::info('mcp', 'mcp.call', 'Called a tool.', ['user_id' => 42]);
		ActivityLog::info('oauth', 'oauth.discovery', 'Sent the metadata.', ['client_id' => 'app-1']);
	}

	$check($count(static fn ($r) => $r->event === 'mcp.call') === $limit + 10, 'entries with a user are never throttled');
	$check($count(static fn ($r) => $r->client_id === 'app-1') === 0, 'entries with an app but no user share the anonymous allowance');

	foreach ($db->rows as $row) {
		if ($row->event === 'oauth.discovery' && $row->client_id === '') {
			$row->created = gmdate('Y-m-d H:i:s', time() - 7200);
		}
	}

	ActivityLog::info('oauth', 'oauth.discovery', 'Sent the metadata.');
	$check($count(static fn ($r) => $r->event === 'oauth.discovery' && $r->client_id === '' && $r->ip === '203.0.113.1' && $r->status === 'info') === $limit + 1, 'entries older than an hour do not count');

	// 3. purge(): anonymous rows go first.
	$make = static function (FakeDb $db, int $n, int $userId, string $status, string $clientId = ''): void {
		for ($i = 0; $i < $n; $i++) {
			$row = (object) ['created' => gmdate('Y-m-d H:i:s'), 'status' => $status, 'source' => 'oauth', 'event' => 'e', 'subject' => '',
				'summary' => '', 'details' => '', 'user_id' => $userId, 'client_id' => $clientId, 'ip' => '', 'request_id' => '', 'elapsed_ms' => null];
			$db->insertObject(ActivityLog::TABLE, $row);
		}
	};

	$max = 20000;

	// Real entries first (oldest), then a flood of anonymous ones.
	$db = new FakeDb();
	$make($db, 3000, 5, 'success');
	$make($db, 500, 5, 'warning');
	$make($db, 200, 0, 'success', 'app-1');
	$make($db, 300, 0, 'warning');
	$make($db, 18000, 0, 'info');
	ActivityLog::purge($db);

	$check(count($db->rows) === $max, 'purge: down to MAX_ROWS (got ' . count($db->rows) . ')');
	$check(count(array_filter($db->rows, static fn ($r) => $r->user_id === 5)) === 3500, 'purge: every entry with a user kept');
	$check(count(array_filter($db->rows, static fn ($r) => $r->client_id === 'app-1')) === 0, 'purge: entries with an app but no user go with the anonymous ones (oldest first)');
	$check(count(array_filter($db->rows, static fn ($r) => $r->user_id === 0 && $r->client_id === '' && $r->status === 'warning')) === 300, 'purge: anonymous warnings kept while anonymous info rows remain');
	$check(count(array_filter($db->rows, static fn ($r) => $r->user_id === 0 && $r->client_id === '' && $r->status === 'info')) === 16200, 'purge: oldest anonymous info rows removed');
	$check(min(array_keys(array_filter($db->rows, static fn ($r) => $r->status === 'info'))) === 5801, 'purge: the oldest anonymous info rows are the ones removed');

	// Anonymous info rows run out: anonymous warnings go next, then the oldest of any kind.
	$db = new FakeDb();
	$make($db, 17000, 5, 'success');
	$make($db, 3500, 0, 'warning');
	$make($db, 500, 0, 'info');
	ActivityLog::purge($db);

	$check(count($db->rows) === $max, 'purge: down to MAX_ROWS, second case');
	$check(count(array_filter($db->rows, static fn ($r) => $r->status === 'info')) === 0, 'purge: all anonymous info rows gone first');
	$check(count(array_filter($db->rows, static fn ($r) => $r->status === 'warning')) === 3000, 'purge: then the oldest anonymous warnings');
	$check(count(array_filter($db->rows, static fn ($r) => $r->user_id === 5)) === 17000, 'purge: entries with a user untouched');

	$db = new FakeDb();
	$make($db, 20500, 5, 'success');
	$make($db, 100, 0, 'info');
	ActivityLog::purge($db);

	$check(count($db->rows) === $max, 'purge: down to MAX_ROWS, third case');
	$check(count(array_filter($db->rows, static fn ($r) => $r->user_id === 0)) === 0, 'purge: anonymous rows gone before any row with a user');
	$check(min(array_keys($db->rows)) === 501, 'purge: then the oldest rows of any kind');

	// The protection audit trail is not evicted by other entries.
	$db = new FakeDb();
	$make($db, 5, 7, 'warning');
	foreach ($db->rows as $r) {
		$r->event = 'auth.protection_kept';
	}
	$make($db, 3, 7, 'warning');
	foreach (array_slice($db->rows, 5, null, true) as $r) {
		$r->event = 'protections.api_refused';
	}
	$make($db, 2, 0, 'warning');
	foreach (array_slice($db->rows, 8, null, true) as $r) {
		$r->event = 'protections.api_refused';
	}
	$make($db, 3000, 0, 'warning');
	$make($db, 20500, 5, 'success');
	ActivityLog::purge($db);
	$check(count(array_filter($db->rows, static fn ($r) => $r->event !== 'e')) === 10, 'purge: protection audit rows survive the row cap');
	$check(count($db->rows) === $max, 'purge: the cap is reached by removing other rows');

	$db = new FakeDb();
	$make($db, 100, 0, 'info');
	ActivityLog::purge($db);
	$check(count($db->rows) === 100, 'purge: under MAX_ROWS nothing is removed');

	// Refused credentials are logged under the user the token belonged to, but
	// whoever sends them isn't signed in: same hourly limit, per user.
	$db          = new FakeDb();
	Factory::$db = $db;
	$count       = static fn (callable $f): int => count(array_filter($db->rows, $f));

	for ($i = 0; $i < $limit + 30; $i++) {
		ActivityLog::warning('auth', 'auth.token', 'OAuth access token refused at the MCP endpoint: revoked', ['user_id' => 42]);
		ActivityLog::warning('oauth', 'oauth.token', 'Refresh token was already used', ['user_id' => 42]);
		ActivityLog::success('oauth', 'oauth.token', 'Renewed tokens', ['user_id' => 42]);
	}

	$check($count(static fn ($r) => $r->event === 'auth.token') === $limit, 'refused access tokens: ' . $limit . ' per hour, address and user');
	$check($count(static fn ($r) => $r->event === 'oauth.token' && $r->status === 'warning') === $limit, 'refused renewals: ' . $limit . ' per hour, address and user');
	$check($count(static fn ($r) => $r->event === 'oauth.token' && $r->status === 'success') === $limit + 30, 'renewals that worked are never throttled');
	ActivityLog::warning('auth', 'auth.token', 'OAuth access token refused at the MCP endpoint: revoked', ['user_id' => 43]);
	$check($count(static fn ($r) => $r->event === 'auth.token' && $r->user_id === 43) === 1, 'another user has its own allowance');

	// Refused attempts to change a protection: anyone in the administrator can
	// repeat them. Real changes are never limited.
	for ($i = 0; $i < $limit + 30; $i++) {
		foreach (['auth.protection_kept', 'auth.pro_values_kept', 'protections.api_kept', 'restricted.api_kept', 'auth.protection_changed', 'restricted.switched_on'] as $event) {
			ActivityLog::warning('auth', $event, 'x', ['user_id' => 42]);
		}
	}

	foreach (['auth.protection_kept', 'auth.pro_values_kept', 'protections.api_kept', 'restricted.api_kept'] as $event) {
		$check($count(static fn ($r) => $r->event === $event) === $limit, $event . ': ' . $limit . ' per hour and user');
	}

	IpHelper::$ip = '198.51.100.77';
	ActivityLog::warning('auth', 'auth.protection_kept', 'x', ['user_id' => 42]);
	$check($count(static fn ($r) => $r->event === 'auth.protection_kept') === $limit, 'refused changes: another address gives the same account no new allowance');
	ActivityLog::warning('auth', 'auth.protection_kept', 'x', ['user_id' => 44]);
	$check($count(static fn ($r) => $r->event === 'auth.protection_kept' && $r->user_id === 44) === 1, 'refused changes: another account has its own');
	IpHelper::$ip = '203.0.113.1';

	$check($count(static fn ($r) => $r->event === 'auth.protection_changed') === $limit + 30 && $count(static fn ($r) => $r->event === 'restricted.switched_on') === $limit + 30, 'real changes are never throttled');

	// purge(): after the anonymous rows, refused credentials go, then ordinary
	// rows; the record of what was done to the protections goes last.
	$row = static function (FakeDb $db, int $n, string $event, string $status = 'warning'): void {
		for ($i = 0; $i < $n; $i++) {
			$r = (object) ['created' => gmdate('Y-m-d H:i:s'), 'status' => $status, 'source' => 'auth', 'event' => $event, 'subject' => '',
				'summary' => '', 'details' => '', 'user_id' => 5, 'client_id' => '', 'ip' => '', 'request_id' => '', 'elapsed_ms' => null];
			$db->insertObject(ActivityLog::TABLE, $r);
		}
	};
	$have = static fn (FakeDb $db, string $event): int => count(array_filter($db->rows, static fn ($r) => $r->event === $event));

	$db = new FakeDb();
	$row($db, 50, 'auth.protection_changed');
	$row($db, 50, 'restricted.switched_on');
	$row($db, 1000, 'tools/call', 'success');
	$row($db, 19500, 'auth.token');
	ActivityLog::purge($db);
	$check(count($db->rows) === $max && $have($db, 'auth.token') === 18900 && $have($db, 'tools/call') === 1000, 'purge: refused credentials go before ordinary rows');

	$db = new FakeDb();
	$row($db, 50, 'auth.protection_changed');
	$row($db, 50, 'restricted.switched_on');
	$row($db, 25000, 'tools/call', 'success');
	ActivityLog::purge($db);
	$check(count($db->rows) === $max && $have($db, 'auth.protection_changed') === 50 && $have($db, 'restricted.switched_on') === 50, 'purge: a flood of ordinary calls never pushes out the protection rows');

	$db = new FakeDb();
	$row($db, 20010, 'auth.protection_kept');
	ActivityLog::purge($db);
	$check(count($db->rows) === $max && min(array_keys($db->rows)) === 11, 'purge: with nothing else left, the oldest refused attempts go');

	// Settings can be switched back and forth by an AI app: only the newest stay.
	$db = new FakeDb();
	$row($db, 50, 'auth.protection_changed');
	$row($db, 21000, 'options.changed');
	$row($db, 3000, 'global_config.changed');
	$row($db, 1000, 'tools/call', 'success');
	ActivityLog::purge($db);
	$check($have($db, 'options.changed') === 2000 && $have($db, 'global_config.changed') === 2000 && $have($db, 'auth.protection_changed') === 50 && $have($db, 'tools/call') === 1000,
		'purge: settings changed over and over keep the newest 2000 and push nothing out');
	$check(min(array_keys(array_filter($db->rows, static fn ($r) => $r->event === 'options.changed'))) === 19051, 'purge: of the changed settings the newest stay');

	// A change that did happen stays for the retention period, however full
	// the table is, and so does one with no user on it (a switch that went off by itself).
	$db = new FakeDb();
	$row($db, 40, 'auth.protection_changed');
	$row($db, 10, 'log.cleared');
	$row($db, 10, 'restricted.auto_off');
	foreach (array_slice($db->rows, 50, null, true) as $r) {
		$r->user_id = 0;
	}
	$row($db, 20100, 'auth.protection_kept');
	$make($db, 300, 0, 'warning');
	ActivityLog::purge($db);
	$check(count($db->rows) === $max && $have($db, 'auth.protection_changed') === 40 && $have($db, 'log.cleared') === 10 && $have($db, 'restricted.auto_off') === 10 && $have($db, 'e') === 0,
		'purge: refused attempts never push out the record of a change that happened');
	foreach ($db->rows as $r) {
		$r->created = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
	}
	ActivityLog::purge($db);
	$check($db->rows === [], 'purge: the retention period applies to every entry');

	// Uses of restricted tools: the newest 10,000 keep their place, and don't
	// cost the ordinary entries theirs.
	$db = new FakeDb();
	$row($db, 40, 'restricted.switched_on');
	$row($db, 3000, 'tools/call', 'success');
	$row($db, 18000, 'restricted');
	ActivityLog::purge($db);
	$check($have($db, 'restricted') === 10000 && $have($db, 'tools/call') === 3000 && $have($db, 'restricted.switched_on') === 40, 'purge: a flood of restricted tool calls keeps its newest 10,000 and nothing else is lost');
	$check(min(array_keys(array_filter($db->rows, static fn ($r) => $r->event === 'restricted'))) === 3041 + 8000, 'purge: the oldest uses are the ones that go');

	// Clear All leaves who cleared it.
	$logs = (string) file_get_contents(dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/Controller/LogsController.php');
	$check((bool) preg_match("/TRUNCATE TABLE.{0,300}'log\.cleared'/s", $logs), 'Clear All: the new log starts with who cleared it');
	$check(str_contains($logs, 'if ($protections > 0) {') && str_contains($logs, "'log.deleted'"), 'Delete selected: deleting protection entries is logged');

	// Failed token exchanges of a known code or refresh token are logged under
	// its user, so the anonymous cap never hides them from Diagnostics.
	$oauth = (string) file_get_contents(dirname(__DIR__) . '/packages/com_csmcpforj/admin/src/OAuth/OAuthServer.php');
	$code  = substr($oauth, (int) strpos($oauth, 'function grantAuthorizationCode'), 4000);
	$check(strpos($code, "self::\$logCtx['user_id']") !== false && strpos($code, "self::\$logCtx['user_id']") < strpos($code, 'Authorization code already used.'), 'code grant: user attached before the checks that can fail');
	$ref   = substr($oauth, (int) strpos($oauth, 'function grantRefreshToken('), 3000);
	$check(strpos($ref, "self::\$logCtx['user_id']") !== false && strpos($ref, "self::\$logCtx['user_id']") < strpos($ref, 'lockFamilies('), 'refresh grant: user attached before the lock and checks');

	echo "activity-log-flood: $pass passed, $fail failed\n";

	exit($fail === 0 ? 0 : 1);
}
