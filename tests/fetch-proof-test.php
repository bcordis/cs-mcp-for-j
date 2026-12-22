<?php

/**
 * FetchProof: how fetch_rendered_url knows this Joomla answered a request
 * (2.18.2). The system plugin must answer only challenges this site signed
 * itself, recently, in exactly one format; the tool must accept only the one
 * right answer to the challenge it just sent.
 *
 * Offline, plain PHP. The curl side is in tests/fetch-live-test.php.
 *
 * Run: php tests/fetch-proof-test.php
 */

declare(strict_types=1);

define('_JEXEC', 1);

$plugin = dirname(__DIR__) . '/packages/plg_system_csmcpforj/src';

require $plugin . '/Helper/FetchProof.php';

use Cybersalt\Plugin\System\Csmcpforj\Helper\FetchProof;

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $ok, string $got = '') use (&$pass, &$fail): void {
	if ($ok) {
		$pass++;

		return;
	}

	$fail++;
	fwrite(STDERR, "FAIL: $name" . ($got !== '' ? " (got: $got)" : '') . "\n");
};

$secret = 'Xy2HlRBNRmJPt3t9';
$folder = '/home/site/public_html';
$now    = 1_797_970_000;

// ---- The round trip.
$c = (string) FetchProof::challenge($secret, $folder, $now);
$a = (string) FetchProof::answer($c, $secret, $folder, $now);
$check('challenge format', preg_match('/\A1\.[0-9]{10}\.[0-9a-f]{64}\.[0-9a-f]{64}\z/', $c) === 1, $c);
$check('answer format', preg_match('/\A[0-9a-f]{64}\z/', $a) === 1, $a);
$check('right answer accepted', FetchProof::verify($c, [$a], $secret, $folder));

// ---- A new nonce every time, and an answer fits only its own challenge.
$c2 = (string) FetchProof::challenge($secret, $folder, $now);
$check('two challenges in the same second differ', $c !== $c2);
$check('old answer refused for a new challenge (replay from a cache)', !FetchProof::verify($c2, [$a], $secret, $folder));

// ---- Not a signing oracle: only a challenge this site signed is answered.
[$v, $t, $n, $m] = explode('.', $c);

foreach ([
	'no signature'              => "$v.$t.$n",
	'made-up signature'         => "$v.$t.$n." . str_repeat('0', 64),
	'one character changed'     => "$v.$t.$n." . ($m[0] === '0' ? '1' : '0') . substr($m, 1),
	'another nonce'             => "$v.$t." . str_repeat('a', 64) . ".$m",
	'another time'              => "$v." . ($t + 1) . ".$n.$m",
	'answer used as signature'  => "$v.$t.$n.$a",
	'another version'           => "2.$t.$n.$m",
	'upper case'                => strtoupper($c),
	'nonce one shorter'         => "$v.$t." . substr($n, 1) . ".$m",
	'nonce one longer'          => "$v.$t.{$n}0.$m",
	'time one digit longer'     => "$v.{$t}0.$n.$m",
	'negative time'             => "$v.-" . substr($t, 1) . ".$n.$m",
	'trailing newline'          => $c . "\n",
	'leading space'             => ' ' . $c,
	'two values joined'         => $c . ', ' . $c,
	'very long'                 => str_repeat('a', 100000),
	'empty text'                => '',
	'an array'                  => [$c],
	'a number'                  => 1,
	'null'                      => null,
] as $label => $bad) {
	$check('not answered: ' . $label, FetchProof::answer($bad, $secret, $folder, $now) === null);
}

$check('not answered: signed with another secret', FetchProof::answer(FetchProof::challenge('other', $folder, $now), $secret, $folder, $now) === null);
$check('not answered: a copy of the site in another folder', FetchProof::answer($c, $secret, '/home/site/staging', $now) === null);
$check('answered after 60 seconds', FetchProof::answer($c, $secret, $folder, $now + 60) !== null);
$check('not answered after 61 seconds', FetchProof::answer($c, $secret, $folder, $now + 61) === null);
$check('not answered 61 seconds early', FetchProof::answer($c, $secret, $folder, $now - 61) === null);

// ---- Only the one right answer counts.
foreach ([
	'no answer'                 => [],
	'empty answer'              => [''],
	'the challenge sent back'   => [$c],
	'its signature sent back'   => [$m],
	'its nonce sent back'       => [$n],
	'two right answers'         => [$a, $a],
	'right and wrong answer'    => [$a, 'x'],
	'answer in upper case'      => [strtoupper($a)],
	'answer cut short'          => [substr($a, 0, 63)],
	'answer with more after it' => [$a . '0'],
] as $label => $answers) {
	$check('not proven: ' . $label, !FetchProof::verify($c, $answers, $secret, $folder));
}

$check('not proven: no challenge was sent', !FetchProof::verify('', [$a], $secret, $folder));
$check('not proven: another folder', !FetchProof::verify($c, [$a], $secret, '/home/site/staging'));

// ---- A site without a secret proves nothing (the content is withheld).
foreach (['', '  '] as $none) {
	$check('no secret: no challenge', FetchProof::challenge($none, $folder, $now) === null);
	$check('no secret: no answer', FetchProof::answer($c, $none, $folder, $now) === null);
	$check('no secret: not proven', !FetchProof::verify($c, [$a], $none, $folder));
}

// ---- siteId(): a copy with the same secret differs in its folder or database.
define('JPATH_ROOT', '/home/site/public_html');
$app = static fn (array $cfg): object => new class ($cfg) {
	public function __construct(private array $cfg) {}

	public function get($key, $default = null)
	{
		return $this->cfg[$key] ?? $default;
	}
};
$own = ['host' => 'localhost', 'db' => 'joomla', 'dbprefix' => 'abc_'];
$id  = FetchProof::siteId($app($own));
$c   = (string) FetchProof::challenge($secret, $id, $now);
$check('siteId has the folder', str_contains($id, '/home/site/public_html'), $id);
$check('same site answers', FetchProof::answer($c, $secret, FetchProof::siteId($app($own)), $now) !== null);

foreach (['db' => 'joomla_staging', 'dbprefix' => 'stg_', 'host' => 'db2'] as $key => $other) {
	$check('not answered: a copy with another ' . $key, FetchProof::answer($c, $secret, FetchProof::siteId($app([$key => $other] + $own)), $now) === null);
}

// ---- Static: how the two sides use it.
$proof = (string) file_get_contents($plugin . '/Helper/FetchProof.php');
$ext   = (string) file_get_contents($plugin . '/Extension/Csmcpforj.php');
$tool  = (string) file_get_contents($plugin . '/Tools/System/FetchRenderedUrlTool.php');

$check('constant-time comparison on both sides', substr_count($proof, 'hash_equals(') === 2);
$check('plugin answers before anything else in onAfterInitialise', preg_match('/function onAfterInitialise\(\): void\s+\{\s+\$app = \$this->getApplication\(\);\s+if \(\$app === null\) \{\s+return;\s+\}\s+\$this->answerFetchChallenge\(\$app\);/', $ext) === 1);
$check('plugin uses header(), so Joomla\'s page cache never stores the answer', str_contains($ext, "header(FetchProof::RESPONSE_HEADER . ': ' . \$answer);") && !preg_match('/setHeader\([^)]*FetchProof/', $ext));
$check('a new challenge in every fetch() call, so for every redirect', preg_match('/private function fetch\(.*FetchProof::challenge\(/s', $tool) === 1 && substr_count($tool, 'FetchProof::challenge(') === 1);

echo "fetch-proof: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
