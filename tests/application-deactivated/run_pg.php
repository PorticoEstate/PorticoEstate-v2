<?php

/**
 * «Deaktiver søknad» on a building or a resource refuses an application on every PHP create path (ref #1567).
 *
 *   HD_PG_PASS=... php tests/application-deactivated/run_pg.php
 *
 * What is real: the controller's createPartial() / updatePartial() / patchApplication(), the stack below the
 * checkout controllers (ApplicationService::updateApplicationsWithContactInfo() / validateCheckout()), the PHP twin
 * getSimpleBookingResource() / checkSimpleBookingAvailability(), the ApplicationRepository and the SQL: all run on a
 * REAL PostgreSQL, a SCRATCH database (deact_php_<pid>_<6 hex>) cloned schema-only from the test database
 * (pg_dump -s, read only) and dropped at the end. Nothing of the application's own database is written.
 * Every App\ class is loaded from DEACT_ROOT and nowhere else (a class missing there is a failure), so the result
 * is about that tree only.
 *
 * Replaced: Sessions (one session id), the permission helper of updatePartial()/patchApplication() (allow: who may
 * modify is not what is tested), the user helper (no login), REDIS_HOST (disabled.invalid: the notification
 * fails inside RedisService, which swallows it).
 *
 * The rule (ApplicationDeactivation): an application for a resource is refused when the resource's flag is set, OR
 * the building the application is booked under has the flag, OR that building does not hold the resource. Where no
 * building is named (absent, 0, no id), ANY holding building's flag refuses instead. Fixtures: building 0 (open),
 * building 1 (closed), building 2 (open, holds nothing); resources NN (0, in building 0), BN (in building 1), NR
 * (flag, in building 0), BR (flag, in building 1) and SH (in building 0 AND building 1).
 *
 *   P  the predicate: each (resource, building) arm, SH under the OPEN building allowed and under the CLOSED one
 *      refused, a named building that does not hold the resource refused, no building named (the any rule, for each
 *      way of naming none), the input shapes a caller can send (numeric string, true, rows with an id, junk) so an id
 *      that PDO would store as a resource cannot slip past as a non-id, and a cart judged per application.
 *   C  POST /partials: 201 for the allowed arms, 422 {code, translationKey, resource_ids} and NO application row for the
 *      rest; a payload that names no building is judged by the any rule.
 *   B  `building_id` sent as a bool: PDO stores `true` as '1', so it is judged under building 1 like the int (POST and
 *      PUT: refused for a resource building 1 does not hold, with nothing written; for one it holds: 201, stored under
 *      building 1 with its name), and `false`, which names no building, is judged by the any rule.
 *   U  PUT /partials/{id} (the payload names the building): 200 for the allowed arms; 422 and the stored resources
 *      unchanged otherwise.
 *   T  PATCH /partials/{id} with resources (a patch cannot change the building, so the application's STORED building is
 *      judged, never a building_id in the payload). A PATCH without `resources` is not refused.
 *   K  checkout: a cart made while the flags were 0 and refused AFTER one is set: updateApplicationsWithContactInfo()
 *      throws and every application stays NEWPARTIAL1; with the flag back at 0 the same call passes
 *      (validateCheckout() reports the cart invalid, with the issue, while it is set).
 *   K2 checkout, each cart item under ITS building: SH under the open building passes; SH under the closed building, and
 *      an item stored under a building that does not hold its resource, are refused; two items with one refused: the
 *      whole checkout is refused and neither changes status.
 *   O  the ORDER, with the price category hidden: the REAL CheckoutController::checkout() / initiateVippsPayment() on the
 *      real service and the scratch database. A cart line waits for a price; with nothing flagged a submit stops 409 and
 *      STORES the price (the control: the instrument sees a write). With the building, or the resource, flagged both
 *      answer 422 and a digest of the four tables they write is unchanged (0 writes, 0 priced lines); the old order
 *      (stopIfPriceSetBeforeSubmit() alone) does store the price.
 *   W  the twin, which has no caller and is given no building: the any rule.
 *   S  source: the twin's SQL carries the shared predicate, the controllers answer the exception with 422, and both
 *      checkout controller methods ask assertCartAllowed() before stopIfPriceSetBeforeSubmit().
 *
 * Env: HD_PG_PASS (required) · HD_PG_HOST 127.0.0.1 · HD_PG_PORT 5435 · HD_PG_USER postgres ·
 *      HD_PG_CONTAINER portico_postgres · HD_PG_SOURCE_DB portico_ebe · DEACT_ROOT = tree holding src/ (default:
 *      this repo) · DEACT_AUTOLOAD = composer's vendor/autoload.php (default: this repo's).
 * Exit code: 0 all pass, 1 any failure, 3 skipped (no password, no docker, no database).
 */

namespace App\modules\phpgwapi\security
{
	/** Stand-in: the controllers ask it for the session id and nothing else. */
	final class Sessions
	{
		public static string $id = 'deact-harness-session';
		private static ?Sessions $instance = null;

		public static function getInstance(): self
		{
			return self::$instance ??= new self();
		}

		public function get_session_id(): string
		{
			return self::$id;
		}
	}
}

namespace
{
	use App\Database\Db;
	use App\modules\bookingfrontend\controllers\applications\ApplicationController;
	use App\modules\bookingfrontend\controllers\applications\CheckoutController;
	use App\modules\bookingfrontend\helpers\ApplicationDeactivatedException;
	use App\modules\bookingfrontend\helpers\ApplicationDeactivation;
	use App\modules\bookingfrontend\repositories\ApplicationRepository;
	use App\modules\bookingfrontend\repositories\ArticleRepository;
	use App\modules\bookingfrontend\services\applications\ApplicationService;
	use Slim\Psr7\Factory\ResponseFactory;
	use Slim\Psr7\Factory\ServerRequestFactory;
	use Slim\Psr7\Factory\StreamFactory;

	/** Stand-in for the translation function (PriceSetException's body asks for a text): the key, marked. */
	function lang($key, ...$args): string
	{
		return "lang($key)";
	}

	date_default_timezone_set('Europe/Oslo');
	error_reporting(E_ALL & ~E_DEPRECATED);
	putenv('REDIS_HOST=disabled.invalid');
	ini_set('error_log', '/dev/null');

	$here = dirname(__DIR__, 2);
	$root = rtrim(getenv('DEACT_ROOT') ?: $here, '/');
	$autoload = getenv('DEACT_AUTOLOAD') ?: "$here/vendor/autoload.php";
	$pass = getenv('HD_PG_PASS');
	$host = getenv('HD_PG_HOST') ?: '127.0.0.1';
	$port = getenv('HD_PG_PORT') ?: '5435';
	$user = getenv('HD_PG_USER') ?: 'postgres';
	$container = getenv('HD_PG_CONTAINER') ?: 'portico_postgres';
	$sourceDb = getenv('HD_PG_SOURCE_DB') ?: 'portico_ebe';

	if ($pass === false || $pass === '')
	{
		echo "PHP deactivation harness: SKIPPED (set HD_PG_PASS; it needs a real Postgres with CREATEDB and docker)\n";
		exit(3);
	}

	require $autoload;
	define('SRC_ROOT_PATH', "$root/src");

	$loaded = [];
	spl_autoload_register(static function (string $class) use ($root, &$loaded): void {
		if (strncmp($class, 'App\\', 4) !== 0)
		{
			return;
		}
		$file = "$root/src/" . str_replace('\\', '/', substr($class, 4)) . '.php';
		if (!is_file($file))
		{
			throw new RuntimeException("$class is not in DEACT_ROOT ($file)");
		}
		$loaded[] = substr($file, strlen($root) + 1);
		require $file;
	}, true, true);

	$scratch = 'deact_php_' . getmypid() . '_' . bin2hex(random_bytes(3));
	$dsnFor = static fn(string $db): string => "pgsql:host=$host;port=$port;dbname=$db";
	$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];

	try
	{
		$admin = new PDO($dsnFor('postgres'), $user, $pass, $opts);
		$admin->exec("CREATE DATABASE \"$scratch\" TEMPLATE template0");
	}
	catch (Throwable $e)
	{
		echo 'PHP deactivation harness: SKIPPED (cannot create a scratch database: ' . $e->getMessage() . ")\n";
		exit(3);
	}

	$exit = 1;
	$peer = null;
	try
	{
		$cmd = sprintf('docker exec %s sh -c %s 2>&1', escapeshellarg($container),
			escapeshellarg("pg_dump -U $user -s $sourceDb | psql -q -U $user -d $scratch"));
		$out = (string)shell_exec($cmd);
		if (preg_match('/no such container|could not|does not exist|Cannot connect/i', $out) === 1)
		{
			echo 'PHP deactivation harness: SKIPPED (cannot clone the schema: ' . substr($out, 0, 200) . ")\n";
			$exit = 3;
		}
		else
		{
			// The application's connection, opened before anything can ask Db::getInstance() for one without a DSN.
			$db = Db::getInstance($dsnFor($scratch), $user, $pass, $opts);
			$peer = new PDO($dsnFor($scratch), $user, $pass, $opts);
			$exit = deact_run($root, $db, $peer, $scratch);
		}
	}
	catch (Throwable $e)
	{
		echo 'PHP deactivation harness: ERROR ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
		$exit = 1;
	}
	finally
	{
		$peer = null;
		try
		{
			$admin->exec("DROP DATABASE IF EXISTS \"$scratch\" WITH (FORCE)");
		}
		catch (Throwable $e)
		{
			echo "WARNING: could not drop $scratch: " . $e->getMessage() . "\n";
		}
	}
	exit($exit);

	// ==================================================================================================================
	function deact_make(string $class, array $props): object
	{
		$r = new ReflectionClass($class);
		$o = $r->newInstanceWithoutConstructor();
		foreach ($props as $name => $value)
		{
			if ($r->hasProperty($name))
			{
				$r->getProperty($name)->setValue($o, $value);
			}
		}

		return $o;
	}

	function deact_run(string $root, Db $db, PDO $peer, string $scratch): int
	{
		global $loaded;
		$fail = 0;
		$total = 0;
		$check = static function (string $group, string $label, bool $ok, string $detail = '') use (&$fail, &$total): void {
			$total++;
			if (!$ok)
			{
				$fail++;
			}
			printf("%s %-2s %s%s\n", $ok ? 'PASS' : 'FAIL', $group, $label, (!$ok && $detail !== '') ? "  [$detail]" : '');
		};
		$show = static fn($v): string => str_replace("\n", '', var_export($v, true));

		// ---- fixtures -------------------------------------------------------------------------------------------
		$peer->exec("INSERT INTO bb_activity (name, description, active) VALUES ('deact', '', 1)");
		$activity = (int)$peer->query('SELECT max(id) FROM bb_activity')->fetchColumn();
		$building = static function (string $name, int $flag) use ($peer, $activity): int {
			$s = $peer->prepare("INSERT INTO bb_building (name, activity_id, homepage, phone, deactivate_application) VALUES (?, ?, '', '', ?) RETURNING id");
			$s->execute([$name, $activity, $flag]);
			return (int)$s->fetchColumn();
		};
		$resource = static function (string $name, int $flag, int $simple = 1) use ($peer, $activity): int {
			$s = $peer->prepare('INSERT INTO bb_resource (name, activity_id, active, simple_booking, deactivate_application) VALUES (?, ?, 1, ?, ?) RETURNING id');
			$s->execute([$name, $activity, $simple, $flag]);
			return (int)$s->fetchColumn();
		};
		$place = static function (int $resourceId, int $buildingId) use ($peer): void {
			$peer->prepare('INSERT INTO bb_building_resource (building_id, resource_id) VALUES (?, ?)')->execute([$buildingId, $resourceId]);
		};
		$setBuildingFlag = static fn(int $b, int $f) => $peer->prepare('UPDATE bb_building SET deactivate_application = ? WHERE id = ?')->execute([$f, $b]);

		$b0 = $building('Bygg 0', 0);
		$b1 = $building('Bygg 1', 1);
		$b2 = $building('Bygg 2', 0); // open, and holds none of the resources below
		$resources = [];
		foreach ([
			'NN' => ['resource 0, held by building 0', 0, [$b0]],
			'BN' => ['resource 0, held by building 1', 0, [$b1]],
			'NR' => ['resource 1, held by building 0', 1, [$b0]],
			'BR' => ['resource 1, held by building 1', 1, [$b1]],
			'SH' => ['resource 0, held by building 0 (open) and building 1 (closed)', 0, [$b0, $b1]],
		] as $key => [$label, $flag, $buildings])
		{
			$id = $resource($label, $flag);
			foreach ($buildings as $b)
			{
				$place($id, $b);
			}
			$resources[$key] = $id;
		}
		// What the rule judges: a resource, booked under a building (the building of the application)
		$arms = [];
		foreach ([
			'NN' => ['building 0, resource 0 (the control)', 'NN', $b0, true],
			'BN' => ['building 1, resource 0', 'BN', $b1, false],
			'NR' => ['building 0, resource 1', 'NR', $b0, false],
			'BR' => ['building 1, resource 1', 'BR', $b1, false],
			'SO' => ['shared resource booked under the OPEN building 0', 'SH', $b0, true],
			'SC' => ['shared resource booked under the CLOSED building 1', 'SH', $b1, false],
			'UB' => ['resource of building 0 booked under building 2 (open, does not hold it)', 'NN', $b2, false],
		] as $key => [$label, $resKey, $buildingId, $allowed])
		{
			$arms[$key] = ['label' => $label, 'id' => $resources[$resKey], 'building' => $buildingId, 'allowed' => $allowed];
		}
		$owner = (int)$peer->query("INSERT INTO phpgw_accounts (account_lid, account_pwd, account_firstname, account_lastname, account_expires)
			VALUES ('deact-owner', 'x', 'Deact', 'Owner', -1) RETURNING account_id")->fetchColumn();

		// ---- the real objects, on the scratch connection ---------------------------------------------------------
		$userHelper = new class {
			public $ssn = null;
			public function get_session_id() { return \App\modules\phpgwapi\security\Sessions::$id; }
		};
		$articleRepository = deact_make(ArticleRepository::class, ['db' => $db]);
		$resourceRepository = deact_make(\App\modules\bookingfrontend\repositories\ResourceRepository::class, ['db' => $db]);
		$repository = deact_make(ApplicationRepository::class, [
			'db' => $db, 'articleRepository' => $articleRepository, 'userHelper' => $userHelper, 'resourceRepository' => $resourceRepository,
		]);
		$service = deact_make(ApplicationService::class, [
			'db' => $db, 'userHelper' => $userHelper, 'userSettings' => ['account_id' => $owner],
			'articleRepository' => $articleRepository, 'applicationRepository' => $repository,
		]);
		$allowAll = new class extends \App\modules\bookingfrontend\helpers\ApplicationHelper {
			public function __construct() {}
			public function canModifyApplication(array $application, \Psr\Http\Message\ServerRequestInterface $request): bool { return true; }
		};
		$controller = deact_make(ApplicationController::class, [
			'applicationService' => $service, 'applicationRepository' => $repository, 'userSettings' => ['account_id' => $owner],
			'applicationHelper' => $allowAll,
		]);

		$send = static function (string $method, string $action, array $body, array $args = []) use ($controller): array {
			$request = (new ServerRequestFactory())->createServerRequest($method, '/bookingfrontend/applications/partials')
				->withHeader('Content-Type', 'application/json')
				->withBody((new StreamFactory())->createStream(json_encode($body)));
			$response = $controller->$action($request, (new ResponseFactory())->createResponse(), ...($args ? [$args] : []));
			$response->getBody()->rewind();
			return [$response->getStatusCode(), json_decode((string)$response->getBody(), true)];
		};
		$dates = [['from_' => '2099-03-01 10:00:00', 'to_' => '2099-03-01 11:00:00']];
		$createBody = static fn(array $resources, int $buildingId) => [
			'resources' => $resources, 'building_id' => $buildingId, 'activity_id' => $activity, 'dates' => $dates,
			'name' => 'deact harness', 'organizer' => 'x',
		];
		// what the client's PUT carries: the whole application, with its session
		$putBody = static fn(array $resources, int $buildingId) => $createBody($resources, $buildingId) + [
			'session_id' => \App\modules\phpgwapi\security\Sessions::$id, 'contact_name' => 'dummy', 'contact_email' => 'dummy@example.com',
			'contact_phone' => 'dummy', 'responsible_street' => 'dummy', 'responsible_zip_code' => '0000', 'responsible_city' => 'dummy',
			'customer_identifier_type' => 'organization_number', 'customer_organization_number' => '',
		];
		$appCount = static fn() => (int)$peer->query('SELECT count(*) FROM bb_application')->fetchColumn();
		$resourcesOf = static function (int $appId) use ($peer): array {
			$s = $peer->prepare('SELECT resource_id FROM bb_application_resource WHERE application_id = ? ORDER BY resource_id');
			$s->execute([$appId]);
			return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
		};
		$isDeactivated = static fn($status, $body) => $status === 422 && is_array($body) && ($body['code'] ?? null) === 'application_deactivated'
			&& ($body['translationKey'] ?? null) === 'application_deactivated';

		// ---- S: source -------------------------------------------------------------------------------------------
		$serviceSrc = (string)file_get_contents("$root/src/modules/bookingfrontend/services/applications/ApplicationService.php");
		preg_match('/function getSimpleBookingResource.*?\n    \}\n/s', $serviceSrc, $m);
		$check('S', 'the twin getSimpleBookingResource() selects the shared predicate', str_contains($m[0] ?? '', 'ApplicationDeactivation::deactivatedSql'));
		foreach (['ApplicationController', 'CheckoutController'] as $c)
		{
			$src = (string)file_get_contents("$root/src/modules/bookingfrontend/controllers/applications/$c.php");
			$check('S', "$c answers ApplicationDeactivatedException with 422",
				preg_match('/catch \(ApplicationDeactivatedException \$e\) \{[^}]*sendErrorResponse\(\$e->toResponseBody\(\), 422\)/s', $src) === 1);
		}

		$checkoutSrc = (string)file_get_contents("$root/src/modules/bookingfrontend/controllers/applications/CheckoutController.php");
		foreach (['checkout', 'initiateVippsPayment'] as $method)
		{
			preg_match('/public function ' . $method . '\(.*?\n    \}\n/s', $checkoutSrc, $m);
			$at = strpos($m[0] ?? '', 'assertCartAllowed(');
			$stop = strpos($m[0] ?? '', 'stopIfPriceSetBeforeSubmit(');
			$check('S', "CheckoutController::$method() asks assertCartAllowed() before stopIfPriceSetBeforeSubmit()", $at !== false && $stop !== false && $at < $stop,
				$show([$at, $stop]));
		}

		// ---- P: the predicate ------------------------------------------------------------------------------------
		$guard = new ApplicationDeactivation($db);
		foreach ($arms as $arm)
		{
			$refused = array_column($guard->deactivated([$arm['id']], $arm['building']), 'id');
			$check('P', "{$arm['label']}: " . ($arm['allowed'] ? 'allowed' : 'refused'),
				$arm['allowed'] ? $refused === [] : $refused === [$arm['id']], $show($refused));
		}
		// No building named (absent, 0, no id): the resource's flag, or ANY holding building's flag
		$anyRefused = ['NN' => false, 'BN' => true, 'NR' => true, 'BR' => true, 'SH' => true];
		foreach ([null, 0, '', 'abc', -3, false, []] as $none)
		{
			$wrong = [];
			foreach ($anyRefused as $key => $expected)
			{
				if ((array_column($guard->deactivated([$resources[$key]], $none), 'id') !== []) !== $expected)
				{
					$wrong[] = $key;
				}
			}
			$check('P', 'no building named (' . $show($none) . '): the resource flag or ANY holding building\'s flag refuses', $wrong === [], 'wrong for ' . implode(',', $wrong));
		}
		$check('P', 'a numeric-string building id is read as the id it is',
			$guard->deactivated([$resources['SH']], (string)$b0) === []
			&& array_column($guard->deactivated([$resources['SH']], (string)$b1), 'id') === [$resources['SH']]);
		$check('P', 'buildingId(): a positive number is an id, everything else is no building',
			ApplicationDeactivation::buildingId('7') === 7 && ApplicationDeactivation::buildingId(7) === 7
			&& ApplicationDeactivation::buildingId(0) === null && ApplicationDeactivation::buildingId(-3) === null
			&& ApplicationDeactivation::buildingId('abc') === null && ApplicationDeactivation::buildingId(false) === null
			&& ApplicationDeactivation::buildingId(null) === null && ApplicationDeactivation::buildingId([]) === null);
		// PDO stores `true` as '1' (a row of the B group stores it): the building judged is the building stored
		$check('P', 'buildingId(): a bool true is the building 1 it is stored as, as resourceIds() reads it, not «no building»',
			ApplicationDeactivation::buildingId(true) === 1);
		$check('P', 'a bool true as the building is judged exactly as the int 1 (the shared resource: open building 1 allows it, ANY would not)',
			$guard->deactivated([$resources['SH']], true) === $guard->deactivated([$resources['SH']], 1)
			&& $guard->deactivated([$resources['SH']], true) === $guard->deactivated([$resources['SH']], $b0)
			&& $guard->deactivated([$resources['SH']]) !== [], $show($guard->deactivated([$resources['SH']], true)));
		$all = array_values($resources);
		$check('P', 'a list under building 0: only what building 0 refuses comes back, in id order',
			array_column($guard->deactivated($all, $b0), 'id') === [$resources['BN'], $resources['NR'], $resources['BR']],
			$show(array_column($guard->deactivated($all, $b0), 'id')));
		$check('P', 'a list with no building: the resource flag or ANY holding building\'s flag, in id order',
			array_column($guard->deactivated($all), 'id') === [$resources['BN'], $resources['NR'], $resources['BR'], $resources['SH']],
			$show(array_column($guard->deactivated($all), 'id')));
		$check('P', 'a numeric string is an id', array_column($guard->deactivated([(string)$resources['BN']], $b1), 'id') === [$resources['BN']]);
		$check('P', 'rows with an id are read', array_column($guard->deactivated([['id' => $resources['NR']]], $b0), 'id') === [$resources['NR']]);
		$check('P', 'junk is no id and no error', $guard->deactivated(['x', null, [], 'abc', 'NaN'], $b0) === []);
		$check('P', 'no resources: nothing refused', $guard->deactivated([], $b0) === [] && $guard->deactivated(null) === []);
		// PDO stores `true` as '1': a flagged resource 1 must not slip past as a non-id
		$check('P', 'a bool true counts as the id it is stored as (1)', ApplicationDeactivation::resourceIds([true]) === [1]);
		$threw = null;
		try
		{
			$guard->assertAllowed([$arms['BR']['id'], $arms['NN']['id']], $b0);
		}
		catch (ApplicationDeactivatedException $e)
		{
			$threw = $e;
		}
		$check('P', 'assertAllowed() throws for a list with one refused id, naming only that one',
			$threw !== null && $threw->getResourceIds() === [$arms['BR']['id']], $show($threw?->getResourceIds()));
		// A cart: every application is judged under ITS building
		$cartRows = [
			['building_id' => $b0, 'resources' => [['id' => $resources['NN']]]],
			['building_id' => $b1, 'resources' => [['id' => $resources['SH']]]],
		];
		$swapped = [
			['building_id' => $b0, 'resources' => [['id' => $resources['SH']]]],
			['building_id' => $b1, 'resources' => [['id' => $resources['NN']]]],
		];
		$check('P', 'deactivatedIn(): each application is judged under its own building (the shared resource under the closed one is refused)',
			array_column($guard->deactivatedIn($cartRows), 'id') === [$resources['SH']], $show(array_column($guard->deactivatedIn($cartRows), 'id')));
		$check('P', 'deactivatedIn(): the same resources under the other buildings (the shared one under the open building passes, the other is not held by the closed one)',
			array_column($guard->deactivatedIn($swapped), 'id') === [$resources['NN']], $show(array_column($guard->deactivatedIn($swapped), 'id')));

		// ---- C: POST /partials -----------------------------------------------------------------------------------
		$created = [];
		foreach ($arms as $key => $arm)
		{
			$before = $appCount();
			[$status, $body] = $send('POST', 'createPartial', $createBody([$arm['id']], $arm['building']));
			if ($arm['allowed'])
			{
				$check('C', "{$arm['label']}: created (201 with an id)", $status === 201 && !empty($body['id']), "$status " . $show($body));
				$check('C', "{$arm['label']}: one application row and the resource saved on it",
					$appCount() === $before + 1 && !empty($body['id']) && $resourcesOf((int)$body['id']) === [$arm['id']]);
				$created[$key] = (int)($body['id'] ?? 0);
			}
			else
			{
				$check('C', "{$arm['label']}: refused (422, code and translationKey application_deactivated)", $isDeactivated($status, $body), "$status " . $show($body));
				$check('C', "{$arm['label']}: the body names the resource", ($body['resource_ids'] ?? null) === [$arm['id']], $show($body['resource_ids'] ?? null));
				$check('C', "{$arm['label']}: no application row was written", $appCount() === $before, 'rows ' . $before . ' -> ' . $appCount());
			}
		}
		$before = $appCount();
		[$status, $body] = $send('POST', 'createPartial', $createBody([$arms['NN']['id'], $arms['NR']['id']], $b0));
		$check('C', 'two resources, one of them flagged: the whole create is refused and nothing is written',
			$isDeactivated($status, $body) && $appCount() === $before && ($body['resource_ids'] ?? null) === [$arms['NR']['id']], "$status " . $show($body));
		[$status, $body] = $send('POST', 'createPartial', $createBody([(string)$arms['BN']['id']], $b1));
		$check('C', 'a numeric-string resource id is refused like the int', $isDeactivated($status, $body), "$status " . $show($body));
		// A payload that names no building is judged by ANY holding building: leaving the building out gains nothing
		foreach (['no building_id' => null, 'building_id 0' => 0, 'building_id "abc"' => 'abc', 'building_id false' => false] as $what => $value)
		{
			$noBuilding = $createBody([$resources['SH']], $b0);
			if ($value === null)
			{
				unset($noBuilding['building_id']);
			}
			else
			{
				$noBuilding['building_id'] = $value;
			}
			$before = $appCount();
			[$status, $body] = $send('POST', 'createPartial', $noBuilding);
			$check('C', "the shared resource with $what: refused (building 1 holds it and is closed), nothing written",
				$isDeactivated($status, $body) && $appCount() === $before, "$status " . $show($body));
		}

		// ---- B: `building_id` sent as a bool ---------------------------------------------------------------------
		// The repository binds the raw value and PDO stores `true` as '1': the application is stored under building 1, so
		// it must be judged under building 1 and not as «no building» (judged = stored). Building 3 is open and holds only
		// RX; building 1 (b0, open) does not hold RX, so under building 1 RX is refused, and under ANY it would not be.
		$b3 = $building('Bygg 3', 0);
		$rX = $resource('resource 0, held by building 3 only', 0);
		$place($rX, $b3);
		$check('B', 'fixture: the first building has id 1, the id `true` is stored as', $b0 === 1, 'b0 = ' . $b0);
		$check('B', 'fixture: building 1 does not hold RX, building 3 does (the any rule allows RX, the named rule under building 1 does not)',
			array_column($guard->deactivated([$rX], $b0), 'id') === [$rX] && $guard->deactivated([$rX], $b3) === [] && $guard->deactivated([$rX]) === []);
		$before = $appCount();
		[$status, $body] = $send('POST', 'createPartial', $createBody([$rX], 1));
		$check('B', 'POST building_id 1 (int, the control): RX is refused under building 1, nothing written',
			$isDeactivated($status, $body) && $appCount() === $before, "$status " . $show($body));
		$tb = $createBody([$rX], $b3);
		$tb['building_id'] = true;
		$before = $appCount();
		[$status, $body] = $send('POST', 'createPartial', $tb);
		$check('B', 'POST building_id true: judged under building 1 as it is stored, so refused exactly like the int, nothing written',
			$isDeactivated($status, $body) && $appCount() === $before, "$status " . $show($body) . ' rows +' . ($appCount() - $before));
		$tb = $createBody([$resources['NN']], $b0);
		$tb['building_id'] = true;
		[$status, $body] = $send('POST', 'createPartial', $tb);
		$storedTrue = ($body['id'] ?? 0) ? $peer->query('SELECT building_id, building_name FROM bb_application WHERE id = ' . (int)$body['id'])->fetch(PDO::FETCH_ASSOC) : null;
		$check('B', 'POST building_id true, NN (held by building 1, open): 201, stored under building 1 with the name of building 1',
			$status === 201 && $storedTrue !== null && (int)$storedTrue['building_id'] === 1 && $storedTrue['building_name'] === 'Bygg 0', "$status " . $show($storedTrue));

		// ---- U / T: change an existing partial -------------------------------------------------------------------
		// U is PUT (the payload names the building the application is stored under); T is PATCH (it cannot change the
		// building, so the resources are judged under the one the application is STORED under).
		$app = $created['NN'] ?? 0;
		if ($app !== 0)
		{
			foreach ($arms as $arm)
			{
				if ($arm['allowed'])
				{
					continue;
				}
				[$status, $body] = $send('PUT', 'updatePartial', $putBody([$arm['id']], $arm['building']), ['id' => $app]);
				$check('U', "PUT, {$arm['label']}: refused, the stored resources are unchanged",
					$isDeactivated($status, $body) && $resourcesOf($app) === [$arms['NN']['id']], "$status " . $show($body) . ' ' . $show($resourcesOf($app)));
			}
			[$status, $body] = $send('PUT', 'updatePartial', $putBody([$arms['SO']['id']], $b0), ['id' => $app]);
			$check('U', 'PUT, shared resource under the OPEN building 0: 200 and stored (the closed building elsewhere does not refuse it)',
				$status === 200 && $resourcesOf($app) === [$arms['SO']['id']], "$status " . $show($body) . ' ' . $show($resourcesOf($app)));
			[$status, $body] = $send('PUT', 'updatePartial', $putBody([$arms['NN']['id']], $b0), ['id' => $app]);
			$check('U', 'PUT with the allowed resource: 200 (control)', $status === 200 && $resourcesOf($app) === [$arms['NN']['id']], "$status " . $show($body));
			// B, PUT: building_id true is stored as building 1, so it is judged under building 1 (RX: held by building 3 only)
			$pb = $putBody([$rX], $b3);
			$pb['building_id'] = true;
			[$status, $body] = $send('PUT', 'updatePartial', $pb, ['id' => $app]);
			$check('B', 'PUT building_id true: RX is refused under building 1 as it is stored, the stored resources are unchanged',
				$isDeactivated($status, $body) && $resourcesOf($app) === [$arms['NN']['id']], "$status " . $show($body) . ' ' . $show($resourcesOf($app)));

			// T: the application is stored under building 0 (open)
			foreach (['BN' => 'resource 0 of building 1 (building 0 does not hold it)', 'NR' => 'resource 1 of building 0', 'BR' => 'resource 1 of building 1'] as $key => $label)
			{
				[$status, $body] = $send('PATCH', 'patchApplication', ['resources' => [$resources[$key]]], ['id' => $app]);
				$check('T', "PATCH to $label, stored under building 0: refused, the stored resources are unchanged",
					$isDeactivated($status, $body) && $resourcesOf($app) === [$arms['NN']['id']], "$status " . $show($body) . ' ' . $show($resourcesOf($app)));
			}
			[$status, $body] = $send('PATCH', 'patchApplication', ['resources' => [$resources['SH']]], ['id' => $app]);
			$check('T', 'PATCH to the shared resource, stored under the OPEN building 0: 200 and stored',
				$status === 200 && $resourcesOf($app) === [$resources['SH']], "$status " . $show($body) . ' ' . $show($resourcesOf($app)));
			[$status, $body] = $send('PATCH', 'patchApplication', ['resources' => [$arms['NN']['id']]], ['id' => $app]);
			$check('T', 'PATCH with the allowed resource: 200 (control)', $status === 200 && $resourcesOf($app) === [$arms['NN']['id']], "$status " . $show($body));
			[$status, $body] = $send('PATCH', 'patchApplication', ['name' => 'renamed'], ['id' => $app]);
			$check('T', 'PATCH without resources is not refused (control)', $status === 200, "$status " . $show($body));

			// T, stored under the CLOSED building 1: an application made while building 1 was open, its flag set since
			$setBuildingFlag($b1, 0);
			[$status, $body] = $send('POST', 'createPartial', $createBody([$resources['BN']], $b1));
			$setBuildingFlag($b1, 1);
			$appC = (int)($body['id'] ?? 0);
			$check('T', 'an application stored under building 1 is made while building 1 is open (fixture)', $status === 201 && $appC > 0, "$status " . $show($body));
			if ($appC > 0)
			{
				[$status, $body] = $send('PATCH', 'patchApplication', ['resources' => [$resources['SH']]], ['id' => $appC]);
				$check('T', 'PATCH to the shared resource, stored under the CLOSED building 1: refused, the stored resources are unchanged',
					$isDeactivated($status, $body) && $resourcesOf($appC) === [$resources['BN']], "$status " . $show($body) . ' ' . $show($resourcesOf($appC)));
				[$status, $body] = $send('PATCH', 'patchApplication', ['resources' => [$resources['SH']], 'building_id' => $b0], ['id' => $appC]);
				$check('T', 'the same PATCH naming the open building 0 in its payload: still refused (a patch cannot change the building, so the payload is not what is judged)',
					$isDeactivated($status, $body) && $resourcesOf($appC) === [$resources['BN']], "$status " . $show($body) . ' ' . $show($resourcesOf($appC)));
				$setBuildingFlag($b1, 0);
				[$status, $body] = $send('PATCH', 'patchApplication', ['resources' => [$resources['SH']]], ['id' => $appC]);
				$setBuildingFlag($b1, 1);
				$check('T', 'building 1 open again: the same PATCH is 200 (control: the flag was the reason)',
					$status === 200 && $resourcesOf($appC) === [$resources['SH']], "$status " . $show($body) . ' ' . $show($resourcesOf($appC)));
			}
		}
		else
		{
			$check('U', 'a partial exists to change', false, 'the create control did not produce one');
		}

		// ---- K: checkout re-validation ---------------------------------------------------------------------------
		$bk = $building('Bygg checkout', 0);
		$rk = $resource('checkout ressurs', 0);
		$place($rk, $bk);
		\App\modules\phpgwapi\security\Sessions::$id = 'deact-checkout-session';
		[$status, $body] = $send('POST', 'createPartial', $createBody([$rk], $bk));
		$cart = (int)($body['id'] ?? 0);
		$check('K', 'a cart is made while both flags are 0', $status === 201 && $cart > 0, "$status " . $show($body));
		$contact = [
			'customerType' => 'ssn', 'contactName' => 'A B', 'contactEmail' => 'a@example.com', 'contactPhone' => '12345678',
			'street' => 'Gate 1', 'zipCode' => '0001', 'city' => 'Oslo', 'organizerName' => 'Arrangør', 'eventTitle' => 'Arrangement', 'documentsRead' => true,
		];
		$statusOf = static fn() => (string)$peer->query("SELECT status FROM bb_application WHERE id = $cart")->fetchColumn();
		$contactOf = static fn() => (string)$peer->query("SELECT contact_name FROM bb_application WHERE id = $cart")->fetchColumn();
		$issueTypes = static function (array $validation): array {
			$types = [];
			foreach ($validation['applications'] ?? [] as $a)
			{
				foreach ($a['issues'] ?? [] as $issue)
				{
					$types[] = $issue['type'] ?? '';
				}
			}
			return $types;
		};

		$setBuildingFlag($bk, 1);
		$thrown = null;
		try
		{
			$service->updateApplicationsWithContactInfo('deact-checkout-session', $contact, false);
		}
		catch (Throwable $e)
		{
			$thrown = $e;
		}
		$check('K', 'building flag set after the cart was made: checkout is refused with ApplicationDeactivatedException',
			$thrown instanceof ApplicationDeactivatedException && $thrown->getResourceIds() === [$rk],
			$thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : 'no exception');
		$check('K', '... and the application is still NEWPARTIAL1, with no contact stored',
			$statusOf() === 'NEWPARTIAL1' && $contactOf() === 'dummy', $statusOf() . ' / ' . $contactOf());
		$validation = $service->validateCheckout('deact-checkout-session', $contact);
		$check('K', 'validateCheckout() reports the cart invalid, with the application_deactivated issue',
			($validation['valid'] ?? null) === false && in_array('application_deactivated', $issueTypes($validation), true),
			$show($validation['valid'] ?? null) . ' ' . $show($issueTypes($validation)));

		$setBuildingFlag($bk, 0);
		$thrown = null;
		$passed = null;
		try
		{
			$passed = $service->updateApplicationsWithContactInfo('deact-checkout-session', $contact, false);
		}
		catch (Throwable $e)
		{
			$thrown = $e;
		}
		$check('K', 'flag back at 0: the same checkout passes the guard and returns the cart (control)',
			$thrown === null && is_array($passed) && count($passed) === 1, $thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : $show($passed));
		$validation = $service->validateCheckout('deact-checkout-session', $contact);
		$check('K', 'flag back at 0: validateCheckout() has no application_deactivated issue (control)',
			!in_array('application_deactivated', $issueTypes($validation), true), $show($issueTypes($validation)));

		$peer->prepare('UPDATE bb_resource SET deactivate_application = 1 WHERE id = ?')->execute([$rk]);
		$thrown = null;
		try
		{
			$service->updateApplicationsWithContactInfo('deact-checkout-session', $contact, false);
		}
		catch (Throwable $e)
		{
			$thrown = $e;
		}
		$check('K', 'resource flag set after the cart was made: checkout is refused too',
			$thrown instanceof ApplicationDeactivatedException, $thrown ? get_class($thrown) : 'no exception');

		// ---- K2: every cart item is judged under ITS building ----------------------------------------------------
		// An application is made while its building is open (the create refuses otherwise), so a cart item under a
		// closed building is one whose flag was set after it was made: the fixture opens the building for the create.
		$cartIn = static function (string $session, int $resourceId, int $buildingId) use ($send, $createBody, $setBuildingFlag, $peer): int {
			\App\modules\phpgwapi\security\Sessions::$id = $session;
			$flag = (int)$peer->query("SELECT deactivate_application FROM bb_building WHERE id = $buildingId")->fetchColumn();
			$setBuildingFlag($buildingId, 0);
			[$status, $body] = $send('POST', 'createPartial', $createBody([$resourceId], $buildingId));
			$setBuildingFlag($buildingId, $flag);
			return $status === 201 ? (int)($body['id'] ?? 0) : 0;
		};
		$tryCheckout = static function (string $session) use ($service, $contact): array {
			try
			{
				return [null, $service->updateApplicationsWithContactInfo($session, $contact, false)];
			}
			catch (Throwable $e)
			{
				return [$e, null];
			}
		};
		$appStatus = static fn(int $id) => (string)$peer->query("SELECT status FROM bb_application WHERE id = $id")->fetchColumn();
		$appContact = static fn(int $id) => (string)$peer->query("SELECT contact_name FROM bb_application WHERE id = $id")->fetchColumn();
		$refusedIds = static fn(?Throwable $e) => $e instanceof ApplicationDeactivatedException ? $e->getResourceIds() : null;

		$session = 'deact-k-shared-open';
		$cartSO = $cartIn($session, $resources['SH'], $b0);
		[$thrown, $passed] = $tryCheckout($session);
		$check('K2', 'a cart item for the shared resource under the OPEN building 0 (building 1 closed): the checkout passes the guard',
			$cartSO > 0 && $thrown === null && is_array($passed) && count($passed) === 1,
			$cartSO . ' ' . ($thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : $show($passed)));
		$check('K2', '... and validateCheckout() has no application_deactivated issue for it',
			!in_array('application_deactivated', $issueTypes($service->validateCheckout($session, $contact)), true),
			$show($issueTypes($service->validateCheckout($session, $contact))));

		$session = 'deact-k-shared-closed';
		$cartSC = $cartIn($session, $resources['SH'], $b1);
		$before = [$appStatus($cartSC), $appContact($cartSC)];
		[$thrown] = $tryCheckout($session);
		$check('K2', 'a cart item for the shared resource under the CLOSED building 1: the checkout is refused, naming that resource',
			$cartSC > 0 && $refusedIds($thrown) === [$resources['SH']], $thrown ? get_class($thrown) : 'no exception');
		$check('K2', '... and the application is still NEWPARTIAL1 with no contact stored',
			$before === ['NEWPARTIAL1', 'dummy'] && [$appStatus($cartSC), $appContact($cartSC)] === $before, $show([$appStatus($cartSC), $appContact($cartSC)]));
		$check('K2', '... and validateCheckout() reports it',
			in_array('application_deactivated', $issueTypes($service->validateCheckout($session, $contact)), true));

		$session = 'deact-k-unrelated';
		$cartUB = $cartIn($session, $resources['NN'], $b0);
		$peer->prepare('UPDATE bb_application SET building_id = ? WHERE id = ?')->execute([$b2, $cartUB]);
		[$thrown] = $tryCheckout($session);
		$check('K2', 'a cart item stored under a building (2, open) that does not hold its resource: the checkout is refused',
			$cartUB > 0 && $refusedIds($thrown) === [$resources['NN']], $thrown ? get_class($thrown) : 'no exception');

		// Two items in one cart, one of them refused: the whole checkout is refused and nothing changes
		$session = 'deact-k-two-items';
		$itemA = $cartIn($session, $resources['NN'], $b0);
		$itemB = $cartIn($session, $resources['SH'], $b1);
		[$thrown] = $tryCheckout($session);
		$check('K2', 'two items, one under the closed building: the checkout is refused as a whole, naming only the refused resource',
			$itemA > 0 && $itemB > 0 && $refusedIds($thrown) === [$resources['SH']], $thrown ? get_class($thrown) . ' ' . $show($refusedIds($thrown)) : 'no exception');
		$check('K2', '... and neither item changed status or got a contact (0 status changes)',
			[$appStatus($itemA), $appStatus($itemB), $appContact($itemA), $appContact($itemB)] === ['NEWPARTIAL1', 'NEWPARTIAL1', 'dummy', 'dummy'],
			$show([$appStatus($itemA), $appStatus($itemB), $appContact($itemA), $appContact($itemB)]));
		$peer->prepare('UPDATE bb_application SET building_id = ? WHERE id = ?')->execute([$b0, $itemB]);
		[$thrown, $passed] = $tryCheckout($session);
		$check('K2', 'the second item moved under the open building 0: the same checkout passes with both items (control)',
			$thrown === null && is_array($passed) && count($passed) === 2, $thrown ? get_class($thrown) : $show(is_array($passed) ? count($passed) : $passed));

		// ---- O: a refusal makes NO write, with the price category hidden -----------------------------------------
		// stopIfPriceSetBeforeSubmit() stores a price on a waiting cart line (a write) while the category is hidden, so the
		// controllers ask assertCartAllowed() first. The REAL CheckoutController::checkout() / initiateVippsPayment()
		// run on the REAL service and the scratch database; the evidence is a digest of every table they write, and
		// the count of priced lines, before and after.
		$bo = $building('Bygg pris', 0);
		$ro = $resource('prisressurs', 0);
		$place($ro, $bo);
		// the schema-only clone has no reference rows: the article category 1 (resource) and a tax code the mapping points at
		$peer->exec("INSERT INTO bb_article_category (id, name) VALUES (1, 'resource') ON CONFLICT DO NOTHING");
		$peer->exec("INSERT INTO fm_ecomva (id, descr, percent_) VALUES (12, 'deact 25%', 25) ON CONFLICT DO NOTHING");
		$mapping = (int)$peer->query("INSERT INTO bb_article_mapping (article_cat_id, article_id, article_code, unit, tax_code)
			VALUES (1, $ro, 'deact-price', 'hour', 12) RETURNING id")->fetchColumn();
		$peer->exec("INSERT INTO bb_article_price (article_mapping_id, from_, price, remark, active, default_) VALUES ($mapping, '2020-01-01', 150, '', 1, 1)");
		$orderSession = 'deact-order-session';
		$orderApp = $cartIn($orderSession, $ro, $bo);
		$orderId = (int)$peer->query("INSERT INTO bb_purchase_order (application_id, status) VALUES ($orderApp, 0) RETURNING id")->fetchColumn();
		$peer->exec("INSERT INTO bb_purchase_order_line (order_id, article_mapping_id, unit_price, currency, quantity, amount, tax_code, tax, status)
			VALUES ($orderId, $mapping, 0, 'NOK', 1, 0, 12, 0, 0)");
		$check('O', 'a cart with one resource line waiting for a price (unit price 0, no price chosen) is set up (fixture)', $orderApp > 0 && $orderId > 0);
		$setHidden = static function (?bool $hidden) use ($articleRepository): void {
			(new ReflectionProperty(ArticleRepository::class, 'hidesPriceChoice'))->setValue($articleRepository, $hidden);
		};
		$pricedLines = static fn() => (int)$peer->query('SELECT count(*) FROM bb_purchase_order_line WHERE unit_price <> 0')->fetchColumn();
		$digest = static function () use ($peer): string {
			$rows = [];
			foreach (['bb_purchase_order_line', 'bb_purchase_order', 'bb_application', 'bb_application_resource'] as $table)
			{
				$rows[$table] = $peer->query("SELECT * FROM $table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
			}
			return md5(json_encode($rows));
		};
		$unprice = static fn() => $peer->exec('UPDATE bb_purchase_order_line SET unit_price = 0, amount = 0, tax = 0');
		$checkoutController = deact_make(CheckoutController::class, ['applicationService' => $service]);
		$submit = static function (string $method) use ($checkoutController, $contact, $orderSession): array {
			\App\modules\phpgwapi\security\Sessions::$id = $orderSession;
			$request = (new ServerRequestFactory())->createServerRequest('POST', '/bookingfrontend/applications/partials/checkout')
				->withHeader('Content-Type', 'application/json')
				->withBody((new StreamFactory())->createStream(json_encode($contact)));
			$response = $checkoutController->$method($request, (new ResponseFactory())->createResponse());
			$response->getBody()->rewind();
			return [$response->getStatusCode(), json_decode((string)$response->getBody(), true)];
		};
		$setHidden(true);

		// the control: nothing is flagged, the category is hidden: the submit stops 409 AFTER storing the price (a write)
		$was = [$digest(), $pricedLines()];
		[$status, $body] = $submit('checkout');
		$check('O', 'control, nothing flagged, price category hidden: checkout stops 409 price_set and the line is priced (the instrument sees a write)',
			$status === 409 && ($body['code'] ?? null) === 'price_set' && $pricedLines() === 1 && $digest() !== $was[0],
			"$status " . $show($body) . ' priced ' . $pricedLines());
		$unprice();

		foreach (['the building' => [$bo, null], 'the resource' => [null, $ro]] as $what => [$flagBuilding, $flagResource])
		{
			if ($flagBuilding !== null)
			{
				$setBuildingFlag($flagBuilding, 1);
			}
			else
			{
				$peer->prepare('UPDATE bb_resource SET deactivate_application = 1 WHERE id = ?')->execute([$flagResource]);
			}
			foreach (['checkout', 'initiateVippsPayment'] as $method)
			{
				$unprice(); // each row starts from the same unpriced line, so one defect's write cannot colour the next row
				$was = [$digest(), $pricedLines()];
				[$status, $body] = $submit($method);
				$check('O', "$what flagged, category hidden, $method(): 422 application_deactivated",
					$isDeactivated($status, $body), "$status " . $show($body));
				$check('O', "$what flagged, category hidden, $method(): NO write (digest of the four tables unchanged, priced lines {$was[1]} -> " . $pricedLines() . ')',
					$digest() === $was[0] && $pricedLines() === $was[1] && $pricedLines() === 0, 'priced ' . $pricedLines());
			}
			// the order is the point: asked the other way round, the price is stored before the refusal
			$was = [$digest(), $pricedLines()];
			$wrote = null;
			try
			{
				$service->stopIfPriceSetBeforeSubmit($orderSession);
			}
			catch (Throwable $e)
			{
				$wrote = $e;
			}
			$check('O', "$what flagged: stopIfPriceSetBeforeSubmit() ALONE (the old order) does store a price (this is what the order prevents)",
				$wrote instanceof \App\modules\bookingfrontend\helpers\PriceSetException && $pricedLines() === 1 && $digest() !== $was[0],
				$wrote ? get_class($wrote) : 'no exception');
			$unprice();
			if ($flagBuilding !== null)
			{
				$setBuildingFlag($flagBuilding, 0);
			}
			else
			{
				$peer->prepare('UPDATE bb_resource SET deactivate_application = 0 WHERE id = ?')->execute([$flagResource]);
			}
		}

		[$status, $body] = $submit('checkout');
		$check('O', 'flags back at 0: the same checkout stops 409 price_set again (the refusals were not sticky)',
			$status === 409 && ($body['code'] ?? null) === 'price_set', "$status " . $show($body));
		$unprice();

		$setHidden(false);
		$setBuildingFlag($bo, 1);
		$was = [$digest(), $pricedLines()];
		[$status, $body] = $submit('checkout');
		$check('O', 'price category shown, building flagged: 422 application_deactivated and no write',
			$isDeactivated($status, $body) && $digest() === $was[0], "$status " . $show($body));
		$setBuildingFlag($bo, 0);
		$setHidden(null);

		// ---- W: the twin (given no building: the any rule) -------------------------------------------------------
		$twinArms = [
			'NN' => 'resource 0, held by building 0',
			'BN' => 'resource 0, held by building 1 (closed)',
			'NR' => 'resource 1, held by building 0',
			'BR' => 'resource 1, held by building 1 (closed)',
			'SH' => 'resource 0, held by building 0 (open) and building 1 (closed)',
		];
		foreach ($twinArms as $key => $label)
		{
			$id = $resources[$key];
			$expectRefused = $anyRefused[$key];
			$row = $service->getSimpleBookingResource($id);
			$check('W', "getSimpleBookingResource: $label carries application_deactivated = " . ($expectRefused ? 'true' : 'false'),
				is_array($row) && (bool)$row['application_deactivated'] === $expectRefused, $show($row['application_deactivated'] ?? null));
			try
			{
				$availability = $service->checkSimpleBookingAvailability($id, '2099-04-01 10:00:00', '2099-04-01 11:00:00', 'deact-twin-session');
			}
			catch (Throwable $e)
			{
				$availability = ['error' => $e->getMessage()];
			}
			if (!$expectRefused)
			{
				// Past the guard the legacy availability code runs, and it needs the legacy bootstrap (it fails on a
				// missing Sanitizer here): the control is that the answer is not the deactivation refusal.
				$check('W', "checkSimpleBookingAvailability: $label is not refused for the deactivation (control)",
					empty($availability['application_deactivated']) && ($availability['message'] ?? '') !== 'Applications are deactivated for this resource', $show($availability));
			}
			else
			{
				$check('W', "checkSimpleBookingAvailability: $label is refused (available false, application_deactivated)",
					($availability['available'] ?? null) === false && ($availability['application_deactivated'] ?? null) === true, $show($availability));
			}
		}

		// ---- the tree under test is the one asked for -----------------------------------------------------------
		$fromRoot = array_values(array_filter($loaded, fn($f) => str_ends_with($f, 'ApplicationService.php')));
		$check('S', 'ApplicationService came from DEACT_ROOT', count($fromRoot) === 1, $show($fromRoot));
		echo "     App files loaded from $root: " . count($loaded) . "\n";

		echo "\n" . ($total - $fail) . "/$total passed\n";
		return $fail === 0 ? 0 : 1;
	}
}
