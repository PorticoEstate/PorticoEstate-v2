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
 * Arms: building flag x resource flag, each of  neither (the control) / building / resource / both / a resource
 * held by two buildings of which one is flagged:
 *   P  the predicate: ids refused, and the input shapes a caller can send (numeric string, true, rows with an id,
 *      junk) so an id that PDO would store as a resource cannot slip past as a non-id.
 *   C  POST /partials: 201 for the control, 422 {code, translationKey, resource_ids} and NO application row for the
 *      rest.
 *   U  PUT /partials/{id}: 200 for the control; 422 and the stored resources unchanged otherwise.
 *   T  PATCH /partials/{id} with resources: the same. A PATCH without `resources` is not refused.
 *   K  checkout: a cart made while the flags were 0 and refused AFTER one is set: updateApplicationsWithContactInfo()
 *      throws and every application stays NEWPARTIAL1; with the flag back at 0 the same call passes
 *      (validateCheckout() reports the cart invalid, with the issue, while it is set).
 *   W  the twin: getSimpleBookingResource() carries application_deactivated, checkSimpleBookingAvailability()
 *      refuses a flagged resource and does not refuse the control for that reason.
 *   S  source: the twin's SQL carries the shared predicate, and the controllers answer the exception with 422.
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
	use App\modules\bookingfrontend\helpers\ApplicationDeactivatedException;
	use App\modules\bookingfrontend\helpers\ApplicationDeactivation;
	use App\modules\bookingfrontend\repositories\ApplicationRepository;
	use App\modules\bookingfrontend\repositories\ArticleRepository;
	use App\modules\bookingfrontend\services\applications\ApplicationService;
	use Slim\Psr7\Factory\ResponseFactory;
	use Slim\Psr7\Factory\ServerRequestFactory;
	use Slim\Psr7\Factory\StreamFactory;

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
		$arms = [];
		foreach ([
			'NN' => ['building 0, resource 0 (the control)', 0, [$b0]],
			'BN' => ['building 1, resource 0', 0, [$b1]],
			'NR' => ['building 0, resource 1', 1, [$b0]],
			'BR' => ['building 1, resource 1', 1, [$b1]],
			'SH' => ['resource 0 held by building 0 and building 1', 0, [$b0, $b1]],
		] as $key => [$label, $flag, $buildings])
		{
			$id = $resource($label, $flag);
			foreach ($buildings as $b)
			{
				$place($id, $b);
			}
			$arms[$key] = ['label' => $label, 'id' => $id, 'building' => $buildings[0], 'allowed' => $key === 'NN'];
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

		// ---- P: the predicate ------------------------------------------------------------------------------------
		$guard = new ApplicationDeactivation($db);
		foreach ($arms as $arm)
		{
			$refused = array_column($guard->deactivated([$arm['id']]), 'id');
			$check('P', "{$arm['label']}: " . ($arm['allowed'] ? 'allowed' : 'refused'),
				$arm['allowed'] ? $refused === [] : $refused === [$arm['id']], $show($refused));
		}
		$ids = array_column($arms, 'id');
		$expectedRefused = array_values(array_filter($ids, fn($i) => $i !== $arms['NN']['id']));
		$check('P', 'a list: only the refused ids come back, in id order',
			array_column($guard->deactivated($ids), 'id') === $expectedRefused, $show(array_column($guard->deactivated($ids), 'id')));
		$check('P', 'a numeric string is an id', array_column($guard->deactivated([(string)$arms['BN']['id']]), 'id') === [$arms['BN']['id']]);
		$check('P', 'rows with an id are read', array_column($guard->deactivated([['id' => $arms['NR']['id']]]), 'id') === [$arms['NR']['id']]);
		$check('P', 'junk is no id and no error', $guard->deactivated(['x', null, [], 'abc', 'NaN']) === []);
		$check('P', 'no resources: nothing refused', $guard->deactivated([]) === [] && $guard->deactivated(null) === []);
		// PDO stores `true` as '1': a flagged resource 1 must not slip past as a non-id
		$check('P', 'a bool true counts as the id it is stored as (1)', ApplicationDeactivation::resourceIds([true]) === [1]);
		$threw = null;
		try
		{
			$guard->assertAllowed([$arms['BR']['id'], $arms['NN']['id']]);
		}
		catch (ApplicationDeactivatedException $e)
		{
			$threw = $e;
		}
		$check('P', 'assertAllowed() throws for a list with one refused id, naming only that one',
			$threw !== null && $threw->getResourceIds() === [$arms['BR']['id']], $show($threw?->getResourceIds()));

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

		// ---- U / T: change an existing partial -------------------------------------------------------------------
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
				$check('U', "PUT to {$arm['label']}: refused, the stored resources are unchanged",
					$isDeactivated($status, $body) && $resourcesOf($app) === [$arms['NN']['id']], "$status " . $show($body) . ' ' . $show($resourcesOf($app)));
				[$status, $body] = $send('PATCH', 'patchApplication', ['resources' => [$arm['id']]], ['id' => $app]);
				$check('T', "PATCH to {$arm['label']}: refused, the stored resources are unchanged",
					$isDeactivated($status, $body) && $resourcesOf($app) === [$arms['NN']['id']], "$status " . $show($body) . ' ' . $show($resourcesOf($app)));
			}
			[$status, $body] = $send('PUT', 'updatePartial', $putBody([$arms['NN']['id']], $b0), ['id' => $app]);
			$check('U', 'PUT with the allowed resource: 200 (control)', $status === 200, "$status " . $show($body));
			[$status, $body] = $send('PATCH', 'patchApplication', ['resources' => [$arms['NN']['id']]], ['id' => $app]);
			$check('T', 'PATCH with the allowed resource: 200 (control)', $status === 200, "$status " . $show($body));
			[$status, $body] = $send('PATCH', 'patchApplication', ['name' => 'renamed'], ['id' => $app]);
			$check('T', 'PATCH without resources is not refused (control)', $status === 200, "$status " . $show($body));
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

		// ---- W: the twin -----------------------------------------------------------------------------------------
		foreach ($arms as $arm)
		{
			$row = $service->getSimpleBookingResource($arm['id']);
			$check('W', "getSimpleBookingResource: {$arm['label']} carries application_deactivated = " . ($arm['allowed'] ? 'false' : 'true'),
				is_array($row) && (bool)$row['application_deactivated'] === !$arm['allowed'], $show($row['application_deactivated'] ?? null));
			try
			{
				$availability = $service->checkSimpleBookingAvailability($arm['id'], '2099-04-01 10:00:00', '2099-04-01 11:00:00', 'deact-twin-session');
			}
			catch (Throwable $e)
			{
				$availability = ['error' => $e->getMessage()];
			}
			if ($arm['allowed'])
			{
				// Past the guard the legacy availability code runs, and it needs the legacy bootstrap (it fails on a
				// missing Sanitizer here): the control is that the answer is not the deactivation refusal.
				$check('W', "checkSimpleBookingAvailability: {$arm['label']} is not refused for the deactivation (control)",
					empty($availability['application_deactivated']) && ($availability['message'] ?? '') !== 'Applications are deactivated for this resource', $show($availability));
			}
			else
			{
				$check('W', "checkSimpleBookingAvailability: {$arm['label']} is refused (available false, application_deactivated)",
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
