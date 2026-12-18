<?php

/**
 * The PHP side of tests/application-hold/run.mts: runs the PHP REST free-time lane, the legacy free-time lane and the
 * case officer's date rows over fixtures.json, and prints what each answered as JSON. run.mts judges the answers;
 * this file only fails (exit 2) when it cannot run.
 *
 *   php tests/application-hold/lanes.php            (run.mts calls it)
 *
 * What is real and what is replaced:
 *   - bookingfrontend FreeTimeService::addApplicationHolds() and ::checkIfResourceIsTaken(), booking_bobooking's
 *     add_application_holds() and check_if_resurce_is_taken(), booking ApplicationService::slotApplicationHolds() and
 *     ApplicationHold are the REAL code of the tree under test (APP_HOLD_ROOT, default this repository).
 *   - The database is SQLite in memory with the three tables the hold query reads, loaded from fixtures.json; the
 *     query runs as written. Postgres itself is compared in run.mts.
 *   - The services are made without their constructors (those open the real database and session). The legacy class
 *     loads against a stand-in phpgw::import_class and a stand-in parent class, which the methods under test do not use.
 *   - The case officer's repository is replaced by a subclass whose fetchApplicationHolds() runs ApplicationHold::fetch
 *     on the SQLite database.
 */

declare(strict_types=1);

$root = getenv('APP_HOLD_ROOT') ?: dirname(__DIR__, 2);
require (getenv('APP_HOLD_VENDOR') ?: $root . '/vendor') . '/autoload.php';
// App\ from the tree under test, ahead of composer's map (which points wherever vendor/ was installed)
spl_autoload_register(static function (string $class) use ($root): void {
	if (strncmp($class, 'App\\', 4) === 0) {
		$file = $root . '/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
}, true, true);

use App\modules\booking\helpers\ApplicationHold;
use App\modules\booking\repositories\ApplicationRepository;
use App\modules\booking\services\ApplicationService;
use App\modules\bookingfrontend\services\FreeTimeService;

set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
	fwrite(STDERR, "PHP error {$no}: {$message} at {$file}:{$line}\n");
	exit(2);
});

$fixtures = json_decode((string)file_get_contents(__DIR__ . '/fixtures.json'), true, 512, JSON_THROW_ON_ERROR);
$tz = new DateTimeZone('Europe/Oslo');

// ── The database ────────────────────────────────────────────────────────
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE bb_application (id INTEGER PRIMARY KEY, status TEXT, active INTEGER, session_id TEXT, customer_ssn TEXT,
	contact_name TEXT, customer_organization_name TEXT, customer_identifier_type TEXT)');
$db->exec('CREATE TABLE bb_application_resource (application_id INTEGER, resource_id INTEGER)');
$db->exec('CREATE TABLE bb_application_date (application_id INTEGER, from_ TEXT, to_ TEXT)');
foreach ($fixtures['applications'] as $a) {
	$db->prepare('INSERT INTO bb_application VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([
		$a['id'], $a['status'], $a['active'], $a['session_id'], $a['customer_ssn'],
		$a['contact_name'], $a['customer_organization_name'], $a['customer_identifier_type'],
	]);
	$db->prepare('INSERT INTO bb_application_resource VALUES (?, ?)')->execute([$a['id'], $a['resource_id']]);
	$db->prepare('INSERT INTO bb_application_date VALUES (?, ?, ?)')->execute([$a['id'], $a['from_'], $a['to_']]);
}

$windowFrom = new DateTime($fixtures['window']['from'], $tz);
$windowTo = new DateTime($fixtures['window']['to'], $tz);

$call = static function (object $object, string $method, array $args) {
	$m = new ReflectionMethod($object, $method);
	return $m->invokeArgs($object, $args);
};
$set = static function (object $object, string $class, string $property, $value): void {
	$p = new ReflectionProperty($class, $property);
	$p->setValue($object, $value);
};

// The overlap status and hold one lane gives a slot, as [status, hold]
$answer = static function ($result): array {
	if (!is_array($result)) {
		return [$result, null];
	}
	return [$result['status'], $result['hold'] ?? null];
};

$out = ['rest' => [], 'legacy' => [], 'officer' => []];

// ── PHP REST lane: bookingfrontend FreeTimeService ─────────────────────
$rest = (new ReflectionClass(FreeTimeService::class))->newInstanceWithoutConstructor();
$set($rest, FreeTimeService::class, 'db', $db);
$set($rest, FreeTimeService::class, 'dateTimeZone', $tz);

// ── Legacy lane: booking_bobooking ──────────────────────────────────────
if (!class_exists('phpgw', false)) {
	eval('class phpgw { public static function import_class($class) {} }');
}
if (!class_exists('booking_bocommon_authorized', false)) {
	eval('class booking_bocommon_authorized { public $userSettings; public $serverSettings; public $flags; }');
}
require_once $root . '/src/modules/booking/inc/class.bobooking.inc.php';
$legacy = (new ReflectionClass('booking_bobooking'))->newInstanceWithoutConstructor();
$legacy->userSettings = ['preferences' => ['common' => ['timezone' => 'Europe/Oslo']]];

foreach ($fixtures['viewers'] as $viewer => $who) {
	$restEvents = ['results' => []];
	$call($rest, 'addApplicationHolds', [&$restEvents, $fixtures['resources'], $windowFrom, $windowTo, $who['session_id'],
		static fn() => $who['ssn']]);

	$legacyEvents = ['results' => []];
	$call($legacy, 'add_application_holds', [&$legacyEvents, $db, $fixtures['resources'], $windowFrom, $windowTo,
		$who['session_id'], static fn() => $who['ssn']]);

	// No calendar entry may carry who holds the slot: the fields it has besides its time, resources and hold
	foreach (['rest' => $restEvents, 'legacy' => $legacyEvents] as $lane => $events) {
		$out[$lane]['_entries'][$viewer] = count($events['results']);
		foreach ($events['results'] as $entry) {
			foreach ($entry as $field => $value) {
				if (!in_array($field, ['from_', 'to_', 'type', 'hold', 'resources'], true) && $value !== null) {
					$out[$lane]['_leaks'][] = $field;
				}
			}
		}
		$out[$lane]['_leaks'] = $out[$lane]['_leaks'] ?? [];
	}

	foreach ($fixtures['slots'] as $slot) {
		if (!empty($slot['pg_only'])) {
			continue;
		}
		$resource = ['id' => $slot['resource'], 'booking_buffer_deadline' => 0];
		$start = new DateTime($slot['from'], $tz);
		$end = new DateTime($slot['to'], $tz);
		$out['rest'][$viewer][$slot['name']] = $answer($call($rest, 'checkIfResourceIsTaken', [$resource, $start, $end, $restEvents]));
		$out['legacy'][$viewer][$slot['name']] = $answer($legacy->check_if_resurce_is_taken($resource, $start, $end, $legacyEvents));
	}
}

// ── Case officer: booking ApplicationService::slotApplicationHolds ──────
$repo = new class($db) extends ApplicationRepository {
	private $sqlite;
	public function __construct($sqlite) { $this->sqlite = $sqlite; }
	public function fetchApplicationHolds(array $resourceIds, string $from, string $to): array
	{
		return ApplicationHold::fetch($this->sqlite, $resourceIds, $from, $to);
	}
};
$service = (new ReflectionClass(ApplicationService::class))->newInstanceWithoutConstructor();
$set($service, ApplicationService::class, 'repo', $repo);

foreach ($fixtures['officer'] as $case) {
	$holds = $service->slotApplicationHolds($case['app'], [['id' => 1, 'simple_booking' => $case['simple_booking']]],
		$case['from'], $case['to']);
	$out['officer'][$case['name']] = [
		'holds_slot' => $holds['holds_slot'],
		'competing' => array_map(static fn($c) => [$c['id'], $c['status'], $c['applicant']], $holds['competing_applications']),
		'carts' => count($holds['cart_holds']),
		'cart_keys' => array_map(static fn($c) => array_keys($c), $holds['cart_holds']),
	];
}

// ── The hold window's end ──────────────────────────────────────────────
foreach ($fixtures['window_end'] as $case) {
	$resources = array_map(static fn($r) => ['to' => new DateTime($r['to'], $tz), 'booking_day_default_lenght' => $r['booking_day_default_lenght']],
		$case['resources']);
	$out['window_end'][$case['name']] = ApplicationHold::windowEnd(new DateTime($case['to'], $tz), $resources,
		$case['stop_on_end_date'])->format('Y-m-d H:i:s');
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
