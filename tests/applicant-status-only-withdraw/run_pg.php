<?php

/**
 * An applicant may only WITHDRAW an application (CANCELLED), and PATCH /partials/{id} does not change its status
 * (operator ruling 2026-11-25).
 *
 *   HD_PG_PASS=... php tests/applicant-status-only-withdraw/run_pg.php
 *
 * What is real: CommentsController::updateApplicationStatus() (PUT /applications/{id}/status),
 * ApplicationController::patchApplication() / updatePartial() / createPartial(), the REAL ApplicationHelper (the gate:
 * secret link, the cart's own session, a logged-in owner), ApplicationCommentsService, ApplicationService,
 * ApplicationRepository, and the SQL: all on a REAL PostgreSQL, a SCRATCH database (status_php_<pid>_<6 hex>) cloned
 * schema-only from the test database (pg_dump -s, read only) and dropped at the end. Nothing of the application's own
 * database is written. Every App\ class is loaded from STATUS_ROOT and nowhere else (a class missing there is a
 * failure), so the result is about that tree only.
 *
 * Replaced: Sessions (one session id), the user helper (login on/off, no ssn lookup), REDIS_HOST (disabled.invalid) and
 * WebSocketHelper. WebSocketHelper is a RECORDER: forkNotification() is what ApplicationCommentsService calls once per
 * committed comment to send the admin mail and the case-officer notification (it runs them in a forked child), so a count
 * of its calls is a count of mail/notification dispatches, and the recorder runs none of them: no mail path is entered
 * (MAIL_TO_DISK / SMTP_HOST are not touched). triggerPartialApplicationsUpdate() is counted too.
 *
 * Every row that REFUSES something compares a digest taken before and after: the whole bb_application row (status,
 * modified, frontend_modified ...), every comment of the application and the total comment count of the table, the
 * linked schedule rows (bb_application_association: active flags), and the recorder's counts. A digest is only evidence
 * if it can differ, so B1 is the control: a CANCELLED request changes EVERY part of it.
 *
 *   B  PUT CANCELLED (unchanged behaviour): B1 secret caller: 200, the same body as before, status stored, two comments by
 *      the contact name, one notification dispatch, frontend_modified moved, the linked allocation deactivated; lower
 *      case; a logged-in owner; the deadline 409 and the «already started» 409 (nothing written, nothing dispatched);
 *      and, PINNED because it is pre-existing and not ours to fix here, the anonymous cart-only session: 500 (the
 *      comment's author is NULL against a NOT NULL column), rolled back.
 *   A  PUT with any other status from each gate: refused 403, BEFORE any side effect (digest unchanged).
 *   P  PATCH /partials/{id} with a status in the body: 200, the status unchanged, the other fields of the same patch saved.
 *   U  PUT /partials/{id} and POST /partials with a status in the body: stored status unchanged (neither route writes one).
 *   I  the internal setter: ApplicationService::patchApplicationMainData(['status' => ...]) (what the checkout and the
 *      Vipps finalisation call) still writes a status: the repository's $allowedFields keeps 'status'.
 *   S  source: the guards sit where they must (before the first write; before the repository call).
 *
 * Env: HD_PG_PASS (required) · HD_PG_HOST 127.0.0.1 · HD_PG_PORT 5435 · HD_PG_USER postgres ·
 *      HD_PG_CONTAINER portico_postgres · HD_PG_SOURCE_DB portico_ebe · STATUS_ROOT = tree holding src/ (default: this
 *      repo) · STATUS_AUTOLOAD = composer's vendor/autoload.php (default: this repo's).
 * Exit code: 0 all pass, 1 any failure, 3 skipped (no password, no docker, no database).
 */

namespace App\modules\phpgwapi\security
{
	/** Stand-in: the controllers and the helper ask it for the session id and nothing else. */
	final class Sessions
	{
		public static string $id = 'status-harness-session';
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

namespace App\modules\bookingfrontend\helpers
{
	/** Recorder: counts what would have been sent, sends nothing. */
	final class WebSocketHelper
	{
		public static int $forks = 0;
		public static int $partialUpdates = 0;
		/** @var string[] any other static call, by name */
		public static array $other = [];

		public static function forkNotification(callable $callback): bool
		{
			self::$forks++;
			return true;
		}

		public static function triggerPartialApplicationsUpdate(?string $sessionId = null): bool
		{
			self::$partialUpdates++;
			return true;
		}

		public static function __callStatic(string $name, array $args)
		{
			self::$other[] = $name;
			return true;
		}
	}
}

namespace
{
	use App\Database\Db;
	use App\modules\bookingfrontend\controllers\applications\ApplicationController;
	use App\modules\bookingfrontend\controllers\applications\CommentsController;
	use App\modules\bookingfrontend\helpers\ApplicationHelper;
	use App\modules\bookingfrontend\helpers\WebSocketHelper;
	use App\modules\bookingfrontend\repositories\ApplicationRepository;
	use App\modules\bookingfrontend\repositories\ArticleRepository;
	use App\modules\bookingfrontend\services\applications\ApplicationCommentsService;
	use App\modules\bookingfrontend\services\applications\ApplicationService;
	use Slim\Psr7\Factory\ResponseFactory;
	use Slim\Psr7\Factory\ServerRequestFactory;
	use Slim\Psr7\Factory\StreamFactory;

	/** Stand-in for the translation function: the key, marked. */
	function lang($key, ...$args): string
	{
		return "lang($key)";
	}

	date_default_timezone_set('Europe/Oslo');
	error_reporting(E_ALL & ~E_DEPRECATED);
	putenv('REDIS_HOST=disabled.invalid');
	ini_set('error_log', '/dev/null');

	$here = dirname(__DIR__, 2);
	$root = rtrim(getenv('STATUS_ROOT') ?: $here, '/');
	$autoload = getenv('STATUS_AUTOLOAD') ?: "$here/vendor/autoload.php";
	$pass = getenv('HD_PG_PASS');
	$host = getenv('HD_PG_HOST') ?: '127.0.0.1';
	$port = getenv('HD_PG_PORT') ?: '5435';
	$user = getenv('HD_PG_USER') ?: 'postgres';
	$container = getenv('HD_PG_CONTAINER') ?: 'portico_postgres';
	$sourceDb = getenv('HD_PG_SOURCE_DB') ?: 'portico_ebe';

	if ($pass === false || $pass === '')
	{
		echo "applicant-status harness: SKIPPED (set HD_PG_PASS; it needs a real Postgres with CREATEDB and docker)\n";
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
			throw new RuntimeException("$class is not in STATUS_ROOT ($file)");
		}
		$loaded[] = substr($file, strlen($root) + 1);
		require $file;
	}, true, true);

	// The global Sanitizer (ApplicationCommentsService::addComment cleans every comment with it) is not in the autoloader
	require_once "$root/src/helpers/Sanitizer.php";

	$scratch = 'status_php_' . getmypid() . '_' . bin2hex(random_bytes(3));
	$dsnFor = static fn(string $db): string => "pgsql:host=$host;port=$port;dbname=$db";
	$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];

	try
	{
		$admin = new PDO($dsnFor('postgres'), $user, $pass, $opts);
		$admin->exec("CREATE DATABASE \"$scratch\" TEMPLATE template0");
	}
	catch (Throwable $e)
	{
		echo 'applicant-status harness: SKIPPED (cannot create a scratch database: ' . $e->getMessage() . ")\n";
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
			echo 'applicant-status harness: SKIPPED (cannot clone the schema: ' . substr($out, 0, 200) . ")\n";
			$exit = 3;
		}
		else
		{
			// The application's connection, opened before anything can ask Db::getInstance() for one without a DSN.
			$db = Db::getInstance($dsnFor($scratch), $user, $pass, $opts);
			$peer = new PDO($dsnFor($scratch), $user, $pass, $opts);
			$exit = status_run($root, $db, $peer);
		}
	}
	catch (Throwable $e)
	{
		echo 'applicant-status harness: ERROR ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
		$exit = 1;
	}
	finally
	{
		$peer = null;
		try
		{
			$admin->exec("DROP DATABASE IF EXISTS \"$scratch\" WITH (FORCE)");
			$left = (int)$admin->query("SELECT count(*) FROM pg_database WHERE datname = " . $admin->quote($scratch))->fetchColumn();
			echo $left === 0 ? "scratch database $scratch dropped\n" : "WARNING: scratch database $scratch still exists\n";
		}
		catch (Throwable $e)
		{
			echo "WARNING: could not drop $scratch: " . $e->getMessage() . "\n";
		}
	}
	exit($exit);

	// ==================================================================================================================
	function status_make(string $class, array $props): object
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

	function status_run(string $root, Db $db, PDO $peer): int
	{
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

		// Sanitizer reads the server's base URL: an in-memory setting of this process, set only now that the scratch
		// connection exists (Settings::getInstance() asks Db::getInstance() for a connection of its own otherwise)
		\App\modules\phpgwapi\services\Settings::getInstance()->set('server', ['webserver_url' => 'https://harness.invalid']);

		// ---- fixtures -------------------------------------------------------------------------------------------
		$peer->exec('SET session_replication_role = replica'); // fixtures only: an allocation needs no organisation/season here
		$peer->exec("INSERT INTO bb_activity (name, description, active) VALUES ('status', '', 1)");
		$activity = (int)$peer->query('SELECT max(id) FROM bb_activity')->fetchColumn();
		$s = $peer->prepare("INSERT INTO bb_building (name, activity_id, homepage, phone) VALUES ('Bygg status', ?, '', '') RETURNING id");
		$s->execute([$activity]);
		$building = (int)$s->fetchColumn();
		$resource = static function (string $name, ?int $deadlineValue, ?string $deadlineUnit) use ($peer, $activity, $building): int {
			$s = $peer->prepare('INSERT INTO bb_resource (name, activity_id, active, simple_booking, cancellation_deadline_value, cancellation_deadline_unit)
				VALUES (?, ?, 1, 1, ?, ?) RETURNING id');
			$s->execute([$name, $activity, $deadlineValue, $deadlineUnit]);
			$id = (int)$s->fetchColumn();
			$peer->prepare('INSERT INTO bb_building_resource (building_id, resource_id) VALUES (?, ?)')->execute([$building, $id]);
			return $id;
		};
		$resOpen = $resource('resource with a 1 day deadline', 1, 'days');
		$resLate = $resource('resource with a 30 day deadline', 30, 'days');
		$owner = (int)$peer->query("INSERT INTO phpgw_accounts (account_lid, account_pwd, account_firstname, account_lastname, account_expires)
			VALUES ('status-owner', 'x', 'Status', 'Owner', -1) RETURNING account_id")->fetchColumn();
		$session = \App\modules\phpgwapi\security\Sessions::$id;
		$ssn = '01010112345';
		$contactName = 'Kari Secret-Holder';

		// ---- the real objects, on the scratch connection ---------------------------------------------------------
		$userHelper = new class extends \App\modules\bookingfrontend\helpers\UserHelper {
			public bool $loggedIn = false;
			public function __construct() {}
			public function is_logged_in() { return $this->loggedIn; }
			public function get_all_delegates($ssn) { return []; }
			public function get_user_id($ssn) { return $this->loggedIn ? 4242 : null; }
			public function read_single($id) { return ['name' => 'Logged In Owner', 'homepage' => '', 'phone' => '']; }
		};
		$articleRepository = status_make(ArticleRepository::class, ['db' => $db]);
		$resourceRepository = status_make(\App\modules\bookingfrontend\repositories\ResourceRepository::class, ['db' => $db]);
		$repository = status_make(ApplicationRepository::class, [
			'db' => $db, 'articleRepository' => $articleRepository, 'userHelper' => $userHelper, 'resourceRepository' => $resourceRepository,
		]);
		$service = status_make(ApplicationService::class, [
			'db' => $db, 'userHelper' => $userHelper, 'userSettings' => ['account_id' => $owner],
			'articleRepository' => $articleRepository, 'applicationRepository' => $repository,
		]);
		$helper = status_make(ApplicationHelper::class, ['userHelper' => $userHelper]); // the REAL gate
		$comments = status_make(ApplicationCommentsService::class, [
			'db' => $db, 'userSettings' => [], 'userHelper' => $userHelper, 'pendingNotifications' => [],
		]);
		$statusController = status_make(CommentsController::class, [
			'commentsService' => $comments, 'applicationService' => $service, 'applicationHelper' => $helper,
		]);
		$controller = status_make(ApplicationController::class, [
			'applicationService' => $service, 'applicationRepository' => $repository, 'userSettings' => ['account_id' => $owner],
			'applicationHelper' => $helper,
		]);

		/** One application for a gate: $o = status, session (the cart's), ssn (the owner's), from (the first date), resource, schedule (a linked allocation). */
		$makeApp = static function (array $o = []) use ($peer, $activity, $building, $resOpen, $owner, $contactName): array {
			$secret = bin2hex(random_bytes(10));
			$s = $peer->prepare("INSERT INTO bb_application (status, session_id, building_name, building_id, activity_id, contact_name, contact_email,
				contact_phone, responsible_street, responsible_zip_code, responsible_city, customer_identifier_type, customer_organization_number,
				customer_ssn, secret, owner_id, name, organizer, description, from_)
				VALUES (?, ?, 'Bygg status', ?, ?, ?, 'kari@example.invalid', '00000000', 'Gata 1', '0001', 'Oslo', 'ssn', '', ?, ?, ?, 'søknad', 'org', 'beskrivelse', ?)
				RETURNING id");
			$from = $o['from'] ?? '2099-03-01 10:00:00';
			$s->execute([$o['status'] ?? 'NEW', $o['session'] ?? null, $building, $activity, $contactName, $o['ssn'] ?? null, $secret, $owner, $from]);
			$id = (int)$s->fetchColumn();
			$peer->prepare('INSERT INTO bb_application_date (application_id, from_, to_) VALUES (?, ?, ?)')
				->execute([$id, $from, date('Y-m-d H:i:s', strtotime($from) + 3600)]);
			$peer->prepare('INSERT INTO bb_application_resource (application_id, resource_id) VALUES (?, ?)')->execute([$id, $o['resource'] ?? $resOpen]);
			$allocation = null;
			if (!empty($o['schedule']))
			{
				$s = $peer->prepare("INSERT INTO bb_allocation (application_id, organization_id, from_, to_, season_id, active, building_name)
					VALUES (?, 1, ?, ?, 1, 1, 'Bygg status') RETURNING id");
				$s->execute([$id, $from, date('Y-m-d H:i:s', strtotime($from) + 3600)]);
				$allocation = (int)$s->fetchColumn();
			}
			return ['id' => $id, 'secret' => $secret, 'allocation' => $allocation];
		};

		/** Everything a request could change, as one comparable value. */
		$digest = static function (int $id) use ($peer): string {
			$row = $peer->query("SELECT * FROM bb_application WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
			return json_encode([
				'row' => $row,
				'comments' => $peer->query("SELECT id, application_id, time, author, comment, type FROM bb_application_comment WHERE application_id = $id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
				'comment_total' => (int)$peer->query('SELECT count(*) FROM bb_application_comment')->fetchColumn(),
				'schedule' => $peer->query("SELECT type, id, active FROM bb_application_association WHERE application_id = $id ORDER BY type, id")->fetchAll(PDO::FETCH_ASSOC),
				'forks' => WebSocketHelper::$forks,
				'other' => WebSocketHelper::$other,
			]);
		};
		$statusOf = static fn(int $id) => (string)$peer->query("SELECT status FROM bb_application WHERE id = $id")->fetchColumn();
		$field = static fn(int $id, string $col) => $peer->query("SELECT $col FROM bb_application WHERE id = $id")->fetchColumn();
		$commentCount = static fn(int $id) => (int)$peer->query("SELECT count(*) FROM bb_application_comment WHERE application_id = $id")->fetchColumn();

		$factory = new ResponseFactory();
		$streams = new StreamFactory();
		$call = static function (object $obj, string $action, string $method, string $path, $body, array $query, array $args) use ($factory, $streams): array {
			$request = (new ServerRequestFactory())->createServerRequest($method, $path)
				->withQueryParams($query)
				->withHeader('Content-Type', 'application/json')
				->withBody($streams->createStream(is_string($body) ? $body : json_encode($body)));
			$response = $obj->$action($request, $factory->createResponse(), $args);
			$response->getBody()->rewind();
			return [$response->getStatusCode(), json_decode((string)$response->getBody(), true)];
		};
		/** PUT /applications/{id}/status; $secret null = no secret on the request. */
		$put = static fn(int $id, $body, ?string $secret = null) => $call($statusController, 'updateApplicationStatus', 'PUT',
			"/bookingfrontend/applications/$id/status", $body, $secret === null ? [] : ['secret' => $secret], ['id' => (string)$id]);
		$patch = static fn(int $id, $body, ?string $secret = null) => $call($controller, 'patchApplication', 'PATCH',
			"/bookingfrontend/applications/partials/$id", $body, $secret === null ? [] : ['secret' => $secret], ['id' => (string)$id]);
		$setLogin = static function (bool $on) use ($userHelper, $ssn): void {
			$userHelper->loggedIn = $on;
			$userHelper->ssn = $on ? $ssn : null;
		};

		// ================= B: CANCELLED, unchanged =============================================================
		// B1 is also the CONTROL for every digest below: it must change each part of it.
		$a = $makeApp(['status' => 'ACCEPTED', 'schedule' => true]);
		$before = $digest($a['id']);
		$frontendModifiedBefore = $field($a['id'], 'frontend_modified');
		$forksBefore = WebSocketHelper::$forks;
		[$code, $body] = $put($a['id'], ['status' => 'CANCELLED', 'comment' => 'Trekker søknaden'], $a['secret']);
		$after = $digest($a['id']);
		$stored = $peer->query("SELECT type, author, comment FROM bb_application_comment WHERE application_id = {$a['id']} ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
		$check('B', 'B1 secret + CANCELLED: 200 with the body it always had', $code === 200 && ($body['status'] ?? null) === 'CANCELLED'
			&& ($body['message'] ?? null) === 'Application status updated successfully' && count($body['comments'] ?? []) === 2, "$code " . $show($body));
		$check('B', 'B1 the status is stored CANCELLED', $statusOf($a['id']) === 'CANCELLED');
		$check('B', 'B1 two comments, by the contact name: the text, then «Status: cancelled»', count($stored) === 2
			&& $stored[0]['type'] === 'comment' && $stored[0]['author'] === $contactName && $stored[0]['comment'] === 'Trekker søknaden'
			&& $stored[1]['type'] === 'status' && $stored[1]['author'] === $contactName && $stored[1]['comment'] === 'Status: cancelled', $show($stored));
		$check('B', 'B1 one notification dispatch (the instrument sees the mail/notification channel)', WebSocketHelper::$forks === $forksBefore + 1, (string)WebSocketHelper::$forks);
		$check('B', 'B1 frontend_modified moved (the instrument sees the row timestamp)', $field($a['id'], 'frontend_modified') !== $frontendModifiedBefore);
		$check('B', 'B1 the linked allocation is deactivated (the instrument sees the schedule channel)',
			(int)$peer->query("SELECT active FROM bb_allocation WHERE id = {$a['allocation']}")->fetchColumn() === 0);
		$check('B', 'B1 the digest DID change (control: a refused row comparing equal means something)', $before !== $after);

		$a = $makeApp(['status' => 'ACCEPTED']);
		[$code, $body] = $put($a['id'], ['status' => 'cancelled'], $a['secret']);
		$check('B', 'B2 lower-case «cancelled» is read as CANCELLED, as before', $code === 200 && $statusOf($a['id']) === 'CANCELLED' && ($body['status'] ?? null) === 'CANCELLED', "$code " . $show($body));

		$setLogin(true);
		$a = $makeApp(['status' => 'NEW', 'ssn' => $ssn]);
		[$code] = $put($a['id'], ['status' => 'CANCELLED']);
		$author = $peer->query("SELECT author FROM bb_application_comment WHERE application_id = {$a['id']} AND type = 'status'")->fetchColumn();
		$check('B', 'B3 a logged-in owner (no secret): 200, CANCELLED, the comment is by the session user', $code === 200 && $statusOf($a['id']) === 'CANCELLED' && $author === 'Logged In Owner', "$code " . $show($author));
		$setLogin(false);

		$late = $makeApp(['status' => 'ACCEPTED', 'resource' => $resLate, 'from' => date('Y-m-d H:i:s', time() + 2 * 86400), 'schedule' => true]);
		$before = $digest($late['id']);
		[$code, $body] = $put($late['id'], ['status' => 'CANCELLED', 'comment' => 'for sent'], $late['secret']);
		$check('B', 'B4 the cancellation deadline: 409 «Cancellation deadline has passed for this booking», nothing changes',
			$code === 409 && ($body['error'] ?? null) === 'Cancellation deadline has passed for this booking' && $digest($late['id']) === $before, "$code " . $show($body));

		$started = $makeApp(['status' => 'ACCEPTED', 'from' => date('Y-m-d H:i:s', time() - 86400), 'schedule' => true]);
		$before = $digest($started['id']);
		[$code, $body] = $put($started['id'], ['status' => 'CANCELLED'], $started['secret']);
		$check('B', 'B5 a booking that has started: 409 «The booking has already started», nothing changes',
			$code === 409 && ($body['error'] ?? null) === 'The booking has already started' && $digest($started['id']) === $before, "$code " . $show($body));

		$cart = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
		$before = $digest($cart['id']);
		[$code, $body] = $put($cart['id'], ['status' => 'CANCELLED']);
		$check('B', 'B6 PINNED, pre-existing (a later fix is deliberate): the anonymous cart-only session cancelling gets 500 (the comment author is NULL), rolled back',
			$code === 500 && ($body['error'] ?? null) === 'Failed to update application status' && $digest($cart['id']) === $before && $statusOf($cart['id']) === 'NEWPARTIAL1', "$code " . $show($body));

		// ================= A: any other status, from each gate ==================================================
		$refused = static fn($code, $body) => $code === 403 && ($body['error'] ?? null) === 'An applicant may only withdraw an application (status CANCELLED)';
		foreach (['ACCEPTED', 'REJECTED', 'PENDING', 'NEW'] as $target)
		{
			foreach (['NEW', 'ACCEPTED', 'REJECTED'] as $from)
			{
				if ($from === $target)
				{
					continue;
				}
				$a = $makeApp(['status' => $from, 'schedule' => true]);
				$before = $digest($a['id']);
				[$code, $body] = $put($a['id'], ['status' => $target], $a['secret']);
				$check('A', "A secret: $from -> $target refused 403, 0 writes (row, comments, schedule, dispatches)",
					$refused($code, $body) && $digest($a['id']) === $before && $statusOf($a['id']) === $from, "$code " . $show($body) . ' now ' . $statusOf($a['id']));
			}
		}
		$a = $makeApp(['status' => 'NEW', 'schedule' => true]);
		$before = $digest($a['id']);
		[$code, $body] = $put($a['id'], ['status' => 'ACCEPTED', 'comment' => 'jeg godkjenner selv'], $a['secret']);
		$check('A', 'A ACCEPTED with a comment in the body: refused, and the comment is NOT written', $refused($code, $body)
			&& $digest($a['id']) === $before && $commentCount($a['id']) === 0, "$code " . $show($body));
		foreach (['accepted', 'Rejected', 'newpartial1', 'FOO'] as $odd)
		{
			$a = $makeApp(['status' => 'NEW']);
			$before = $digest($a['id']);
			[$code, $body] = $put($a['id'], ['status' => $odd], $a['secret']);
			$check('A', "A «{$odd}» (any value that is not CANCELLED) refused 403, 0 writes", $refused($code, $body) && $digest($a['id']) === $before, "$code " . $show($body));
		}
		$a = $makeApp(['status' => 'NEW']);
		$before = $digest($a['id']);
		[$code, $body] = $put($a['id'], ['comment' => 'no status'], $a['secret']);
		$check('A', 'A no status in the body: 400 «Status is required», as before', $code === 400 && ($body['error'] ?? null) === 'Status is required' && $digest($a['id']) === $before, "$code " . $show($body));
		$a = $makeApp(['status' => 'NEW']);
		$before = $digest($a['id']);
		[$code, $body] = $put($a['id'], ['status' => 'ACCEPTED'], 'not-the-secret');
		$check('A', 'A a wrong secret is still refused by the GATE first (403 «Unauthorized to update status»), not by the new guard',
			$code === 403 && ($body['error'] ?? null) === 'Unauthorized to update status of this application' && $digest($a['id']) === $before, "$code " . $show($body));

		$cart = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
		$before = $digest($cart['id']);
		[$code, $body] = $put($cart['id'], ['status' => 'ACCEPTED']);
		$check('A', 'A the cart\'s own session (NEWPARTIAL1, no secret): ACCEPTED refused 403, 0 writes, stays NEWPARTIAL1',
			$refused($code, $body) && $digest($cart['id']) === $before && $statusOf($cart['id']) === 'NEWPARTIAL1', "$code " . $show($body));

		$setLogin(true);
		$owned = $makeApp(['status' => 'NEW', 'ssn' => $ssn]);
		$before = $digest($owned['id']);
		[$code, $body] = $put($owned['id'], ['status' => 'ACCEPTED']);
		$check('A', 'A a logged-in ssn owner (no secret): ACCEPTED refused 403, 0 writes', $refused($code, $body) && $digest($owned['id']) === $before, "$code " . $show($body));
		$setLogin(false);

		// ================= P: PATCH /partials/{id} with a status in the body =====================================
		$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
		$updates = WebSocketHelper::$partialUpdates;
		[$code, $body] = $patch($a['id'], ['status' => 'ACCEPTED', 'name' => 'Nytt navn', 'description' => 'Ny beskrivelse']);
		$check('P', 'P1 the cart owner sends ACCEPTED with other fields: 200 and the response is the same', $code === 200 && ($body['message'] ?? null) === 'Application updated successfully', "$code " . $show($body));
		$check('P', 'P1 the status is unchanged (NEWPARTIAL1)', $statusOf($a['id']) === 'NEWPARTIAL1', $statusOf($a['id']));
		$check('P', 'P1 the other fields of the same patch ARE saved (control: the instrument sees a write)',
			$field($a['id'], 'name') === 'Nytt navn' && $field($a['id'], 'description') === 'Ny beskrivelse');
		$check('P', 'P1 the cart update is still triggered', WebSocketHelper::$partialUpdates === $updates + 1);
		foreach (['REJECTED', 'NEW', 'PENDING', 'CANCELLED', 'NEWPARTIAL1', 'accepted', ''] as $value)
		{
			$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
			[$code] = $patch($a['id'], ['status' => $value, 'organizer' => "med $value"]);
			$check('P', "P PATCH status «{$value}» is ignored: 200, status unchanged, the organizer saved",
				$code === 200 && $statusOf($a['id']) === 'NEWPARTIAL1' && $field($a['id'], 'organizer') === "med $value", "$code " . $statusOf($a['id']));
		}
		$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
		[$code] = $patch($a['id'], ['status' => 'ACCEPTED']);
		$check('P', 'P PATCH with a status and nothing else: 200, status unchanged (it is an ignored key, like any unknown one)', $code === 200 && $statusOf($a['id']) === 'NEWPARTIAL1', "$code " . $statusOf($a['id']));
		$a = $makeApp(['status' => 'NEW']);
		[$code] = $patch($a['id'], ['status' => 'ACCEPTED', 'name' => 'via hemmelig lenke'], $a['secret']);
		$check('P', 'P a SUBMITTED application (NEW) reached by its secret: status ACCEPTED ignored, name saved', $code === 200 && $statusOf($a['id']) === 'NEW' && $field($a['id'], 'name') === 'via hemmelig lenke', "$code " . $statusOf($a['id']));
		$a = $makeApp(['status' => 'REJECTED']);
		[$code] = $patch($a['id'], ['status' => 'NEW'], $a['secret']);
		$check('P', 'P a REJECTED application cannot be re-opened by PATCH', $code === 200 && $statusOf($a['id']) === 'REJECTED', "$code " . $statusOf($a['id']));

		// PINNED, a RECORD (not ours to change here): PATCH has no status precondition. Whoever may modify an application
		// (its secret included) can replace the dates of an ACCEPTED one. The status is not touched; the approved time is.
		$a = $makeApp(['status' => 'ACCEPTED']);
		$dateId = (int)$peer->query("SELECT id FROM bb_application_date WHERE application_id = {$a['id']}")->fetchColumn();
		[$code] = $patch($a['id'], ['dates' => [['id' => $dateId, 'from_' => '2099-05-05 10:00:00', 'to_' => '2099-05-05 11:00:00']]], $a['secret']);
		$movedTo = $peer->query("SELECT from_ FROM bb_application_date WHERE id = $dateId")->fetchColumn();
		$check('P', 'P PINNED (RECORD, unchanged here): a secret holder\'s PATCH re-dates an ACCEPTED application (status stays ACCEPTED)',
			$code === 200 && $statusOf($a['id']) === 'ACCEPTED' && str_starts_with((string)$movedTo, '2099-05-05 10:00'), "$code " . $statusOf($a['id']) . " $movedTo");

		// PINNED, a RECORD (not ours to change here): the repository's $allowedFields also names the fields that say WHOSE an
		// application is and who is billed. The cart owner's PATCH rewrites them (status was the only officer-owned field in it).
		$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session, 'ssn' => $ssn]);
		[$code] = $patch($a['id'], ['customer_ssn' => '99999999999', 'customer_identifier_type' => 'organization_number', 'customer_organization_number' => '123456789']);
		$check('P', 'P PINNED (RECORD, unchanged here): the cart owner\'s PATCH rewrites customer_ssn and customer_organization_number',
			$code === 200 && $field($a['id'], 'customer_ssn') === '99999999999' && $field($a['id'], 'customer_organization_number') === '123456789',
			"$code " . $field($a['id'], 'customer_ssn') . ' ' . $field($a['id'], 'customer_organization_number'));

		// ================= U: the other routes that take the application's data ====================================
		$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
		$put2 = [
			'id' => $a['id'], 'session_id' => $session, 'status' => 'ACCEPTED', 'building_id' => $building, 'activity_id' => $activity,
			'name' => 'via PUT', 'organizer' => 'x', 'contact_name' => 'dummy', 'contact_email' => 'dummy@example.com', 'contact_phone' => 'dummy',
			'responsible_street' => 'dummy', 'responsible_zip_code' => '0000', 'responsible_city' => 'dummy',
			'customer_identifier_type' => 'organization_number', 'customer_organization_number' => '',
		];
		[$code, $body] = $call($controller, 'updatePartial', 'PUT', "/bookingfrontend/applications/partials/{$a['id']}", $put2, [], ['id' => (string)$a['id']]);
		$check('U', 'U PUT /partials/{id} with status ACCEPTED: 200, the other fields saved, status unchanged (the route has no status column in its SET)',
			$code === 200 && $field($a['id'], 'name') === 'via PUT' && $statusOf($a['id']) === 'NEWPARTIAL1', "$code " . $show($body) . ' ' . $statusOf($a['id']));
		[$code, $body] = $call($controller, 'createPartial', 'POST', '/bookingfrontend/applications/partials', [
			'status' => 'ACCEPTED', 'building_id' => $building, 'activity_id' => $activity, 'name' => 'created with a status', 'organizer' => 'x',
			'resources' => [$resOpen], 'dates' => [['from_' => '2099-04-01 10:00:00', 'to_' => '2099-04-01 11:00:00']],
		], [], []);
		$newId = (int)($body['id'] ?? 0);
		$check('U', 'U POST /partials with status ACCEPTED: 201 and the stored status is NEWPARTIAL1 (the controller sets it after the body)',
			$code === 201 && $newId > 0 && $statusOf($newId) === 'NEWPARTIAL1', "$code " . $show($body) . ' ' . ($newId ? $statusOf($newId) : ''));

		// ================= I: the internal setter is untouched ======================================================
		foreach (['REJECTED', 'ACCEPTED', 'NEW'] as $internal)
		{
			$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
			$service->patchApplicationMainData(['status' => $internal, 'session_id' => null], $a['id']);
			$check('I', "I ApplicationService::patchApplicationMainData(['status' => '$internal']) (the checkout, the Vipps finalisation) still writes it", $statusOf($a['id']) === $internal, $statusOf($a['id']));
		}

		// ================= S: source ================================================================================
		$cc = (string)file_get_contents("$root/src/modules/bookingfrontend/controllers/applications/CommentsController.php");
		$repo = (string)file_get_contents("$root/src/modules/bookingfrontend/repositories/ApplicationRepository.php");
		// The guard is found by its 403 text, not by how the test is spelled
		$fnAt = (int)strpos($cc, 'function updateApplicationStatus');
		$guardAt = strpos($cc, 'An applicant may only withdraw an application', $fnAt);
		$check('S', 'S the PUT answers «An applicant may only withdraw an application»', $guardAt !== false);
		// (the deadline check is not listed: it only applies to CANCELLED, so before or after it is the same behaviour)
		foreach (['addStatusChangeComment(', 'deactivateAssociatedEntities('] as $later)
		{
			$at = strpos($cc, $later, $fnAt);
			$check('S', "S the PUT guard comes before $later", $guardAt !== false && $at !== false && $guardAt < $at);
		}
		$check('S', "S the repository's \$allowedFields still names 'status' (the checkout sets it there)",
			preg_match("/\\\$allowedFields = \\[\\s*'status',/", $repo) === 1);

		printf("\n%d checks, %d failed (scratch database cloned schema-only; %d App\\ files loaded from %s)\n", $total, $fail, count($GLOBALS['loaded']), $root);
		return $fail === 0 ? 0 : 1;
	}
}
