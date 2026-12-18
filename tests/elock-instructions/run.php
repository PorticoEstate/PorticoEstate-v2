<?php

/**
 * Hermetic tests for the e-lock instructions in the application mails.
 *
 *   php tests/elock-instructions/run.php
 *
 * EmailService::getELockInstructions() collects the instruction of every lock system on the
 * application's resources, and application_accepted.twig and application_group_status.twig show
 * them under the heading «Instruksjoner for e-lås» whenever the list is not empty, each one
 * through |safe_html (which passes the HTML on unchanged). Covered here, with no database and
 * no mail transport:
 *   - which instructions the getter keeps: a lock system with no instruction (a NULL column is
 *     read back as '' by Db::f()), whitespace, markup with no text in it (<p></p>, <p>&nbsp;</p>,
 *     <p><br></p>, a zero-width space, a link with no text) are dropped; text, a link with text and
 *     an image-only instruction are kept, with the HTML exactly as stored;
 *   - that an identical instruction is kept once (two resources on the same lock system, or two
 *     lock systems with the same text), and that different instructions keep their order;
 *   - the two real templates, rendered through the real EmailTwigHelper with the getter's
 *     output: no box at all for a blank instruction, the box with the text for a real one.
 *
 * The lock-system read is a stand-in for booking.bogeneric::read_single() that hands each column of
 * the row through the real App\Database\Db::f(), as property_sogeneric_::read_single() does, so a
 * NULL instruction reaches the getter as the '' Db::f() makes of it; no such row gives an empty
 * array. No database is opened: the row is set on a Db made without its constructor.
 * The heading is read from the real phpgw_no.lang by a stand-in for the global lang().
 * Mail is never sent and storage/emails is never touched.
 *
 * Environment (all optional): HD_ROOT = tree holding src/ (default: this repo);
 * VENDOR_AUTOLOAD = composer autoload with Twig (default: HD_ROOT/vendor/autoload.php).
 *
 * Exit code: 0 all pass, 1 any failure.
 */

$root = getenv('HD_ROOT') ?: dirname(__DIR__, 2);
require_once getenv('VENDOR_AUTOLOAD') ?: $root . '/vendor/autoload.php';

define('PHPGW_SERVER_ROOT', $root . '/src/modules');

// Loaded from HD_ROOT before the autoloader can resolve them from another tree
require_once $root . '/src/Database/Db.php';
require_once $root . '/src/modules/phpgwapi/helpers/EmailTwigHelper.php';
require_once $root . '/src/modules/booking/services/EmailService.php';

use App\Database\Db;
use App\modules\booking\services\EmailService;
use App\modules\phpgwapi\helpers\EmailTwigHelper;

// --- a stand-in for the global lang(), backed by the real phpgw_no.lang ----------------------------------
$GLOBALS['__lang_table'] = [];
foreach (file($root . '/src/modules/booking/setup/phpgw_no.lang') as $line) {
    $f = explode("\t", rtrim($line, "\r\n"));
    if (count($f) === 4) {
        $GLOBALS['__lang_table'][strtolower($f[0])] = $f[3];
    }
}
if (!function_exists('lang')) {
    function lang($key, ...$args)
    {
        $dot = strpos($key, '.');
        if ($dot !== false && strpos(substr($key, 0, $dot), ' ') === false) {
            $key = substr($key, $dot + 1);
        }
        return $GLOBALS['__lang_table'][strtolower($key)] ?? '';
    }
}

// --- the lock-system read --------------------------------------------------------------------------------
final class FakeBogeneric
{
    /** @var list<array> */
    public array $reads = [];

    /** @param array<int, ?string> $rows lock system id => its instruction column (null = NULL) */
    public function __construct(private array $rows)
    {
    }

    public function read_single(array $data): array
    {
        $this->reads[] = $data;
        $id = (int)$data['id'];
        if (!array_key_exists($id, $this->rows)) {
            return [];
        }
        return readRow(['id' => $id, 'name' => "System {$id}", 'webservicehost' => null, 'instruction' => $this->rows[$id], 'sms_alert' => null]);
    }
}

/**
 * A row of bb_e_lock_system as property_sogeneric_::read_single() returns it: every field through
 * Db::f(), with $strip_slashes for all but int fields (the e_lock_system fields are varchar,
 * varchar, html, checkbox).
 */
function readRow(array $record): array
{
    $db = (new ReflectionClass(Db::class))->newInstanceWithoutConstructor();
    $db->resultSet = true;
    $db->Record = $record;
    $values = ['id' => $db->f('id')];
    foreach (['name', 'webservicehost', 'instruction', 'sms_alert'] as $field) {
        $values[$field] = $db->f($field, true);
    }
    return $values;
}

if (!function_exists('CreateObject')) {
    function CreateObject($class)
    {
        if ($class !== 'booking.bogeneric') {
            throw new RuntimeException("unexpected CreateObject({$class})");
        }
        return $GLOBALS['__bogeneric'];
    }
}

// --- tiny assertion kit ----------------------------------------------------------------------------------
$failures = [];
$passed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failures, &$passed): void {
    if ($ok) {
        $passed++;
        return;
    }
    $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
};
$same = static function (string $name, $actual, $expected) use ($check): void {
    $check($name, $actual === $expected, 'got ' . var_export($actual, true) . ', want ' . var_export($expected, true));
};

$loadedFrom = (new ReflectionClass(EmailService::class))->getFileName();
$check('setup: EmailService is loaded from HD_ROOT', realpath($loadedFrom) === realpath($root . '/src/modules/booking/services/EmailService.php'), $loadedFrom);

// The read the getter is given: Db::f() makes '' of a NULL column, and passes markup through
$same('read: a NULL instruction column is read back as \'\'', readRow(['id' => 1, 'instruction' => null])['instruction'], '');
$same('read: an instruction is read back as stored', readRow(['id' => 1, 'instruction' => '<p>Kode&nbsp;1</p>'])['instruction'], '<p>Kode&nbsp;1</p>');

// --- the getter ------------------------------------------------------------------------------------------
$service = (new ReflectionClass(EmailService::class))->newInstanceWithoutConstructor();
$getter = new ReflectionMethod(EmailService::class, 'getELockInstructions');

/** @param array<int, ?string> $rows */
$instructionsFor = static function (array $rows, array $resources) use ($service, $getter): array {
    $GLOBALS['__bogeneric'] = new FakeBogeneric($rows);
    return $getter->invoke($service, $resources);
};
// A resource as booking.soresource reads it: the ids come back as strings
$resource = static function (int $id, array $systemIds): array {
    return ['id' => (string)$id, 'e_locks' => array_map(
        static fn($s) => ['e_lock_system_id' => (string)$s, 'e_lock_resource_id' => "door-{$id}-{$s}"],
        $systemIds
    )];
};

$TEXT = '<p>Bruk koden fra SMS-en på panelet ved hoveddøra.</p>';
$TEXT2 = '<p>Garderoben låses opp med samme kode.</p>';
$IMG = '<p><img src="https://example.invalid/qr.png" alt=""></p>';
$LINK = '<p><a href="https://example.invalid/app">Åpne appen</a></p>';

// Each row: one resource on lock system 1, whose instruction column holds the value
$single = [
    'NULL column (read back as \'\')' => [null, []],
    'empty string' => ['', []],
    'whitespace only' => [" \n\t ", []],
    '<p></p>' => ['<p></p>', []],
    '<p>&nbsp;</p>' => ['<p>&nbsp;</p>', []],
    'raw no-break space' => ["<p>\u{00A0}</p>", []],
    '<p><br></p>' => ['<p><br></p>', []],
    'zero-width space' => ['<p>&#8203;</p>', []],
    'several empty blocks' => ["<p> &nbsp; </p>\n<div><br /></div>", []],
    'link without text' => ['<p><a href="https://example.invalid/app"></a></p>', []],
    'a paragraph of text' => [$TEXT, [$TEXT]],
    'plain text, no markup' => ['Koden kommer på SMS.', ['Koden kommer på SMS.']],
    'image only' => [$IMG, [$IMG]],
    'link with text' => [$LINK, [$LINK]],
    'text not valid UTF-8 (kept as stored)' => ["<p>Kode \xC3\x28</p>", ["<p>Kode \xC3\x28</p>"]],
];
foreach ($single as $name => [$column, $expected]) {
    $same("getter: {$name}", $instructionsFor([1 => $column], [$resource(10, [1])]), $expected);
}

$same('getter: two resources on the same lock system give its instruction once',
    $instructionsFor([1 => $TEXT], [$resource(10, [1]), $resource(11, [1])]), [$TEXT]);
$same('getter: two lock systems with the same instruction give it once',
    $instructionsFor([1 => $TEXT, 2 => $TEXT], [$resource(10, [1]), $resource(11, [2])]), [$TEXT]);
$same('getter: mixed, one resource on a blank lock system and one on a real one, gives the real one',
    $instructionsFor([1 => '<p>&nbsp;</p>', 2 => $TEXT], [$resource(10, [1]), $resource(11, [2])]), [$TEXT]);
$same('getter: mixed, one resource with a NULL instruction and one with an image, gives the image',
    $instructionsFor([1 => null, 2 => $IMG], [$resource(10, [1]), $resource(11, [2])]), [$IMG]);
$same('getter: two different instructions are both kept, in order',
    $instructionsFor([1 => $TEXT2, 2 => $TEXT], [$resource(10, [1]), $resource(11, [2])]), [$TEXT2, $TEXT]);
$same('getter: a lock system that does not exist gives nothing',
    $instructionsFor([], [$resource(10, [99])]), []);
$same('getter: a resource without e-locks gives nothing',
    $instructionsFor([1 => $TEXT], [['id' => '10', 'e_locks' => []], ['id' => '11']]), []);

$GLOBALS['__bogeneric'] = new FakeBogeneric([1 => $TEXT]);
$noIds = $getter->invoke($service, [['id' => '10', 'e_locks' => [
    ['e_lock_system_id' => '', 'e_lock_resource_id' => 'door'],
    ['e_lock_system_id' => '1', 'e_lock_resource_id' => ''],
]]]);
$same('getter: an e-lock without a system id or lock id is skipped, unread', [$noIds, count($GLOBALS['__bogeneric']->reads)], [[], 0]);

// --- the two templates -----------------------------------------------------------------------------------
$HEADING = 'Instruksjoner for e-lås';
$same('setup: the heading text comes from phpgw_no.lang', lang('booking.e lock instructions'), $HEADING);

$twig = new EmailTwigHelper('booking');
$templates = [
    'application_accepted.twig' => static fn(array $instructions): string => $twig->render('@views/emails/application_accepted.twig', [
        'systemname' => 'Aktiv kommune', 'resourcename' => 'Gymsal', 'building_name' => 'Skolen',
        'link' => 'https://example.invalid/s', 'application_id' => 1, 'status_text' => 'Godkjent',
        'approved_dates' => [], 'not_approved_dates' => [], 'cost' => 0, 'agreement_requirements' => '',
        'mail_accepted' => 'Søknaden er godkjent.', 'signature' => 'Med vennlig hilsen',
        'e_lock_instructions' => $instructions,
    ]),
    'application_group_status.twig' => static fn(array $instructions): string => $twig->render('@views/emails/application_group_status.twig', [
        'systemname' => 'Aktiv kommune', 'resourcename' => 'Gymsal', 'link' => 'https://example.invalid/s',
        'application_id' => 1, 'signature' => 'Med vennlig hilsen', 'status' => 'ACCEPTED', 'status_text' => 'Godkjent',
        'applications' => [], 'approved_count' => 1, 'rejected_count' => 0, 'has_mixed_results' => false,
        'total_cost' => 0, 'agreement_requirements' => '', 'mail_accepted' => 'Søknaden er godkjent.',
        // As the group mail passes them: merged over the applications, then array_unique()
        'e_lock_instructions' => array_unique($instructions),
    ]),
];

$BOX = 'background-color: #eef4fa';
foreach ($templates as $template => $render) {
    foreach (['NULL column' => null, '<p></p>' => '<p></p>', '<p>&nbsp;</p>' => '<p>&nbsp;</p>'] as $blank => $column) {
        $html = $render($instructionsFor([1 => $column], [$resource(10, [1])]));
        $same("{$template}: {$blank} gives no e-lock box", [substr_count($html, $HEADING), substr_count($html, $BOX)], [0, 0]);
    }

    $html = $render($instructionsFor([1 => $TEXT], [$resource(10, [1])]));
    $same("{$template}: a real instruction gives the box with its text",
        [substr_count($html, $HEADING), substr_count($html, $BOX), substr_count($html, $TEXT)], [1, 1, 1]);

    $html = $render($instructionsFor([1 => $TEXT], [$resource(10, [1]), $resource(11, [1])]));
    $same("{$template}: two resources on the same lock system show its text once",
        [substr_count($html, $HEADING), substr_count($html, $TEXT)], [1, 1]);

    $html = $render($instructionsFor([1 => '', 2 => $TEXT], [$resource(10, [1]), $resource(11, [2])]));
    $box = substr($html, (int)strpos($html, $BOX));
    $same("{$template}: mixed blank and real show the box with exactly one instruction, the real one",
        [substr_count($html, $HEADING), substr_count($box, '<div style="font-size: 13px; color: #002c54;">'), substr_count($html, $TEXT)], [1, 1, 1]);

    $html = $render($instructionsFor([1 => $IMG], [$resource(10, [1])]));
    $same("{$template}: an image-only instruction gives the box with the image",
        [substr_count($html, $HEADING), substr_count($html, $IMG)], [1, 1]);
}

// --- result ----------------------------------------------------------------------------------------------
if ($failures) {
    fwrite(STDERR, "E-lock instructions harness: FAIL — " . count($failures) . " of " . ($passed + count($failures)) . " checks\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  ✗ {$f}\n");
    }
    exit(1);
}
echo "E-lock instructions harness: PASS {$passed} checks on PHP " . PHP_VERSION . "\n";
