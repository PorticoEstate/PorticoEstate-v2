<?php

/**
 * An applicant may only WITHDRAW an application (CANCELLED), PATCH /partials/{id} does not change its status, and
 * PATCH and PUT /partials/{id} change only an application still in the cart, NEWPARTIAL1, and customer_ssn is the SESSION's:
 * PATCH and PUT ignore one in the body, and the checkout and the Vipps payment stamp the session's on every line (operator
 * rulings 2026-11-25: «close both», «Cart only» and «Also overwrite at checkout»).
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
 * Replaced: Sessions (one session id), the user helper (login on/off, no ssn lookup), REDIS_HOST (disabled.invalid), MailDiskWriter
 * (group KA) and WebSocketHelper. WebSocketHelper is a RECORDER: forkNotification() is what ApplicationCommentsService calls once per
 * committed comment to send the admin mail and the case-officer notification (it runs them in a forked child), so a count
 * of its calls is a count of mail/notification dispatches, and the recorder runs none of them: no mail path is entered
 * (MAIL_TO_DISK / SMTP_HOST are not touched). triggerPartialApplicationsUpdate() is counted too.
 *
 * Every row that REFUSES something compares a digest taken before and after: the whole bb_application row (status,
 * modified, frontend_modified ...), every comment of the application and the total comment count of the table, the
 * linked schedule rows (bb_application_association: active flags), the application's dates, resources, age groups,
 * target audience and purchase order with its lines, the row counts of those tables and of bb_block, and the recorder's
 * counts. A digest is only evidence if each part can differ, so there are controls: B1 (a CANCELLED request changes the
 * status parts) and C0 (a PATCH and a PUT on a cart application change the table parts, named in the row).
 *
 *   B  PUT CANCELLED (unchanged behaviour): B1 secret caller: 200, the same body as before, status stored, two comments by
 *      the contact name, one notification dispatch, frontend_modified moved, the linked allocation deactivated; lower
 *      case; a logged-in owner; the deadline 409 and the «already started» 409 (nothing written, nothing dispatched);
 *      and, PINNED because it is pre-existing and not ours to fix here, the anonymous cart-only session: 500 (the
 *      comment's author is NULL against a NOT NULL column), rolled back.
 *   A  PUT with any other status from each gate: refused 403, BEFORE any side effect (digest unchanged).
 *   P  PATCH /partials/{id} with a status in the body, on a cart application: 200, the status unchanged, the other fields
 *      of the same patch saved. (On a submitted application the PATCH is refused outright: group C.)
 *   U  PUT /partials/{id} and POST /partials with a status in the body: stored status unchanged (neither route writes one).
 *   I  the internal setter: ApplicationService::patchApplicationMainData(['status' => ...]) (what the checkout and the
 *      Vipps finalisation call) still writes a status: the repository's $allowedFields keeps 'status'.
 *   C  «Cart only»: PATCH and PUT /partials/{id} on an application whose stored status is NEWPARTIAL1 work as before
 *      (C0 controls, through the cart's session, its secret and its logged-in owner); on NEW, PENDING, ACCEPTED, REJECTED
 *      and CANCELLED they are refused with 403 «Only an application in the cart can be changed» through the secret AND
 *      through a logged-in owner, with 0 writes (the digest above); a wrong secret is still refused by the GATE first;
 *      a cart child never writes into a SUBMITTED parent: the child's dates re-derive the PARENT's from_ only while the
 *      parent is in the cart (the condition is in the UPDATE itself).
 *   R  the guard is atomic with the write: it is a locked read (SELECT ... FOR UPDATE) as the first statement of the
 *      transaction that writes. R1: a status that a checkout has just committed, between the controller's read and the
 *      service's transaction, is seen: refused, 0 writes. R2: a checkout that tries to change the status right after the
 *      guard has read it is BLOCKED by the lock (lock_timeout 300 ms on the other connection), and the status is not changed
 *      under the writes.
 *   D  the sub-routes that write into an existing application by the same gate, as dispositions (see the rows).
 *   K  identity, «Also overwrite at checkout». Writers of customer_ssn on a cart line: (1) PATCH/PUT/POST /partials ignore a body's
 *      (the PATCH did write it before: its repository allowlist names it, so the controller drops it; the PUT's UPDATE
 *      (ApplicationRepository::updateApplication) and the POST's INSERT name their columns and customer_ssn is not one, so they
 *      need no strip: their rows are CONTROLS, green before this change too, and they are the pin: a body's ssn that ever reached
 *      a column there turns KP3/KP4 red, see mutate.py ID13);
 *      (2) updateApplicationsWithContactInfo(), which the checkout (finalize) and the Vipps payment (initiateVippsPayment, not
 *      finalizing) both call: it stamps the session's ssn (NULL when anonymous) on EVERY line, the recurring organisation line
 *      too (K1; its four organisation fields are still preserved). The ssn is read from the session (UserHelper::$ssn, set from
 *      validate_ssn_login(): cached session data, test_ssn, the proxy's UID/OIDC_pid): a client-sent ssn in the checkout body, under
 *      four spellings, is not read (KC10-KC12, KV5). The Vipps client is a STAND-IN (isConfigured/initiatePayment)
 *      that records the ssn the database held at the moment payment was initiated; nothing calls Vipps. PATCH→checkout and
 *      initiate→PATCH are composed (K1 and K2 as they were reached).
 *      KA/KB: K2 END TO END, through the Vipps CALLBACK (CheckoutController::checkVippsPaymentStatus → VippsService::processPaymentStatus →
 *      approveApplications, the legacy booking.* chain: boapplication, souser::collect_users, boevent). initiate → PATCH (the ssn AND a date) →
 *      callback: the bb_event's ssn and the ssn collect_users() was called with are the SESSION's (KA6, KA7), not the PATCHed one and not one
 *      on the callback request; and, PINNED as a RECORD (operator-accepted risk 51113), the event carries the PATCHed DATE (KA3, KA8).
 *      KB: a line ADDED after the initiate is finalised by the callback through checkoutPartials(..., skipContactUpdate = true), which
 *      stamps nothing: its customer_ssn is NULL (KB3, PINNED as a RECORD: a NULL, not a foreign identity; a later fix is deliberate).
 *      Real: the controller, the REAL VippsService (only its HTTP client is a stand-in: it answers POST /ecomm/v2/payments and GET .../details),
 *      the legacy classes (loaded from STATUS_ROOT through PHPGW_SERVER_ROOT, on the scratch database: Db::set_config points the legacy
 *      classes' own second connection there). Stand-ins: the HTTP client, the service's EmailService (a recorder, called once per finalised
 *      line) and MailDiskWriter (a recorder: the host's PHP has no MAIL_TO_DISK, so KA0 shows Send::msg() lands in it). The approve's own
 *      notification mail is NOT composed here (EmailService returns while smtp_server is empty, and the harness does not set it).
 *   S  source: the guards sit where they must (inside the transaction that writes; the lock is FOR UPDATE).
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

namespace App\modules\phpgwapi\services
{
	/**
	 * Recorder: «mail is captured» is true, so Send::msg() and MailerSmtp::postSend() never reach an SMTP server, and what they
	 * would have written to storage/emails is an array entry here. Nothing is written to disk. Group KA runs the legacy approve
	 * chain, whose last step is a notification mail; the count is asserted there. (MAIL_TO_DISK / SMTP_HOST are not touched.)
	 */
	final class MailDiskWriter
	{
		/** @var list<array<string, mixed>> */
		public static array $captured = [];

		public static function isEnabled(): bool
		{
			return true;
		}

		public static function getPath(): string
		{
			return '/dev/null';
		}

		public static function capture($to, $subject, $body, $from = '', $cc = '', $bcc = '', $content_type = '', $attachments = [])
		{
			self::$captured[] = compact('subject', 'content_type');
			return true;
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
	use App\modules\bookingfrontend\services\applications\VippsService;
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
			$exit = status_run($root, $db, $peer, ['host' => $host, 'port' => $port, 'name' => $scratch, 'user' => $user, 'pass' => $pass]);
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

	function status_run(string $root, Db $db, PDO $peer, array $dbConfig): int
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
		// (and Cache, which the cart DELETE's clearBlocksAndLocks() calls: no redis_host = no Redis, and a temp_dir that does not exist
		// = the file cache finds nothing and writes nothing)
		\App\modules\phpgwapi\services\Settings::getInstance()->set('server', [
			'webserver_url' => 'https://harness.invalid', 'install_id' => 'status-harness', 'temp_dir' => '/nonexistent-status-harness',
		]);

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
		$resOther = $resource('resource a patch moves the application to', null, null);
		$agegroup = (int)$peer->query("INSERT INTO bb_agegroup (name, description, active, sort, activity_id) VALUES ('status ag', '', 1, 0, $activity) RETURNING id")->fetchColumn();
		$audience = (int)$peer->query("INSERT INTO bb_targetaudience (name, description, active, sort, activity_id) VALUES ('status aud', '', 1, 0, $activity) RETURNING id")->fetchColumn();
		$audience2 = (int)$peer->query("INSERT INTO bb_targetaudience (name, description, active, sort, activity_id) VALUES ('status aud 2', '', 1, 0, $activity) RETURNING id")->fetchColumn();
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
		// Race hooks (the rows of group R); both pass everything through to the real connection and do nothing unless armed.
		// The service's connection: a checkout COMMITS the status change between the controller's read and the transaction.
		$serviceDb = new class($db, $peer) {
			public ?array $flipOnBegin = null;

			public function __construct(private $db, private PDO $peer) {}

			public function beginTransaction()
			{
				if ($this->flipOnBegin !== null)
				{
					[$id, $to] = $this->flipOnBegin;
					$this->flipOnBegin = null;
					$this->peer->exec("UPDATE bb_application SET status = '$to' WHERE id = $id");
				}
				return $this->db->beginTransaction();
			}

			public function __call($method, $args)
			{
				return $this->db->$method(...$args);
			}
		};
		// The repository's connection: right after the in-cart guard's SELECT has run, a checkout on ANOTHER connection tries to
		// change the status (300 ms lock timeout). $blocked says whether the lock held it back.
		$repoDb = new class($db, $peer) {
			public ?string $tryAfterGuard = null;
			public ?bool $blocked = null;

			public function __construct(private $db, private PDO $peer) {}

			public function prepare($sql, $options = [])
			{
				$stmt = $this->db->prepare($sql, $options);
				if ($this->tryAfterGuard === null || !str_starts_with(ltrim($sql), 'SELECT status FROM bb_application WHERE id = :id'))
				{
					return $stmt;
				}
				return new class($stmt, $this) {
					public function __construct(private $stmt, private $owner) {}

					public function execute($params = null)
					{
						$ok = $this->stmt->execute($params);
						$this->owner->tryFlip((int)$params[':id']);
						return $ok;
					}

					public function __call($method, $args)
					{
						return $this->stmt->$method(...$args);
					}
				};
			}

			public function tryFlip(int $id): void
			{
				$to = $this->tryAfterGuard;
				$this->tryAfterGuard = null;
				$this->peer->exec("SET lock_timeout = '300ms'");
				try
				{
					$this->peer->exec("UPDATE bb_application SET status = '$to' WHERE id = $id");
					$this->blocked = false;
				}
				catch (PDOException $e)
				{
					$this->blocked = $e->getCode() === '55P03'; // lock_not_available
				}
				$this->peer->exec('RESET lock_timeout');
			}

			public function __call($method, $args)
			{
				return $this->db->$method(...$args);
			}
		};
		$repository = status_make(ApplicationRepository::class, [
			'db' => $repoDb, 'articleRepository' => $articleRepository, 'userHelper' => $userHelper, 'resourceRepository' => $resourceRepository,
		]);
		// The service's mail composer (EmailService: application mail, case-officer mail, SMS) is a RECORDER: the callback's finalisation of
		// the rest of the cart (group KA) reaches it; it counts the call by name and composes and sends nothing.
		$emailRecorder = new class {
			/** @var list<string> */
			public array $calls = [];

			public function __call(string $method, array $args): bool
			{
				$this->calls[] = $method;
				return true;
			}
		};
		$service = status_make(ApplicationService::class, [
			'db' => $serviceDb, 'userHelper' => $userHelper, 'userSettings' => ['account_id' => $owner],
			'articleRepository' => $articleRepository, 'applicationRepository' => $repository, 'emailService' => $emailRecorder,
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
		$makeApp = static function (array $o = []) use ($peer, $activity, $building, $resOpen, $owner, $contactName, $agegroup, $audience): array {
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
			// what a PATCH or a PUT can replace besides the row: age groups, target audience, the order and one order line
			$peer->prepare('INSERT INTO bb_application_agegroup (application_id, agegroup_id, male, female) VALUES (?, ?, 1, 1)')->execute([$id, $agegroup]);
			$peer->prepare('INSERT INTO bb_application_targetaudience (application_id, targetaudience_id) VALUES (?, ?)')->execute([$id, $audience]);
			$orderId = (int)$peer->query("INSERT INTO bb_purchase_order (application_id) VALUES ($id) RETURNING id")->fetchColumn();
			$peer->prepare("INSERT INTO bb_purchase_order_line (order_id, article_mapping_id, unit_price, currency, quantity, amount, tax_code, tax)
				VALUES (?, 1, 100, 'NOK', 1, 100, 0, 0)")->execute([$orderId]);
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

		/** Everything a request could change, by part. */
		$digestParts = static function (int $id) use ($peer): array {
			$q = static fn(string $sql) => $peer->query($sql)->fetchAll(PDO::FETCH_ASSOC);
			$count = static fn(string $table) => (int)$peer->query("SELECT count(*) FROM $table")->fetchColumn();
			return [
				'row' => $peer->query("SELECT * FROM bb_application WHERE id = $id")->fetch(PDO::FETCH_ASSOC),
				'comments' => $q("SELECT id, application_id, time, author, comment, type FROM bb_application_comment WHERE application_id = $id ORDER BY id"),
				'comment_total' => $count('bb_application_comment'),
				'schedule' => $q("SELECT type, id, active FROM bb_application_association WHERE application_id = $id ORDER BY type, id"),
				'dates' => $q("SELECT id, from_, to_ FROM bb_application_date WHERE application_id = $id ORDER BY id"),
				'resources' => $q("SELECT resource_id FROM bb_application_resource WHERE application_id = $id ORDER BY resource_id"),
				'agegroups' => $q("SELECT agegroup_id, male, female FROM bb_application_agegroup WHERE application_id = $id ORDER BY agegroup_id"),
				'audience' => $q("SELECT targetaudience_id FROM bb_application_targetaudience WHERE application_id = $id ORDER BY 1"),
				'order' => $q("SELECT o.id AS order_id, l.id AS line_id, l.article_mapping_id, l.quantity, l.amount FROM bb_purchase_order o
					LEFT JOIN bb_purchase_order_line l ON l.order_id = o.id WHERE o.application_id = $id ORDER BY o.id, l.id"),
				'totals' => array_map($count, ['bb_application', 'bb_application_date', 'bb_application_resource', 'bb_application_agegroup',
					'bb_application_targetaudience', 'bb_purchase_order', 'bb_purchase_order_line', 'bb_block']),
				'forks' => WebSocketHelper::$forks,
				'partial_updates' => WebSocketHelper::$partialUpdates,
				'other' => WebSocketHelper::$other,
			];
		};
		$digest = static fn(int $id): string => json_encode($digestParts($id));
		/** The names of the parts that differ between two digests. */
		$changedParts = static function (string $before, string $after): array {
			$b = json_decode($before, true);
			$a = json_decode($after, true);
			return array_keys(array_filter($a, static fn($v, $k) => $v !== $b[$k], ARRAY_FILTER_USE_BOTH));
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
		// a cart application reached by its SECRET (no session): the status is ignored here too, the name saved
		$a = $makeApp(['status' => 'NEWPARTIAL1']);
		[$code] = $patch($a['id'], ['status' => 'ACCEPTED', 'name' => 'via hemmelig lenke'], $a['secret']);
		$check('P', 'P a cart application reached by its secret: status ACCEPTED ignored, name saved', $code === 200 && $statusOf($a['id']) === 'NEWPARTIAL1' && $field($a['id'], 'name') === 'via hemmelig lenke', "$code " . $statusOf($a['id']));

		// (R1, «a secret holder's PATCH re-dates an ACCEPTED application», was PINNED here at 2693a54cf. The operator ruled
		// «Cart only»: it is CLOSED, see group C.)

		// «Also overwrite at checkout» (operator ruling 2026-11-25): the cart owner's PATCH no longer writes customer_ssn (group K has
		// the rest). The fields that say who is BILLED are still PATCHable: PINNED, a RECORD (the PATCH adds no reach there, the
		// checkout takes any checksum-valid number from the billing form).
		$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session, 'ssn' => $ssn]);
		[$code] = $patch($a['id'], ['customer_ssn' => '99999999999', 'customer_identifier_type' => 'organization_number', 'customer_organization_number' => '123456789']);
		$check('P', 'P a cart PATCH naming customer_ssn: 200, the stored ssn is unchanged (the owner\'s)',
			$code === 200 && $field($a['id'], 'customer_ssn') === $ssn, "$code " . $field($a['id'], 'customer_ssn'));
		$check('P', 'P PINNED (RECORD, unchanged here): the same PATCH still rewrites customer_organization_number (the org fields stay PATCHable)',
			$field($a['id'], 'customer_identifier_type') === 'organization_number' && $field($a['id'], 'customer_organization_number') === '123456789',
			$field($a['id'], 'customer_identifier_type') . ' ' . $field($a['id'], 'customer_organization_number'));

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

		// ================= C: PATCH and PUT /partials/{id} change only an application in the cart ======================
		// operator ruling 2026-11-25 «Cart only». The status is the STORED one, read by the controller; who is asking
		// (the secret link, the logged-in owner, the cart's own session) says nothing about it.
		$notInCart = static fn($code, $body) => $code === 403 && ($body['error'] ?? null) === 'Only an application in the cart can be changed';
		$dateIdOf = static fn(int $id) => (int)$peer->query("SELECT id FROM bb_application_date WHERE application_id = $id ORDER BY id LIMIT 1")->fetchColumn();
		$putPartial = static fn(int $id, $body, ?string $secret = null) => $call($controller, 'updatePartial', 'PUT',
			"/bookingfrontend/applications/partials/$id", $body, $secret === null ? [] : ['secret' => $secret], ['id' => (string)$id]);
		/** A PATCH body that would change every table the route writes, the status and the billing identity too. */
		$patchBody = static fn(int $id, array $over = []) => $over + [
			'status' => 'ACCEPTED', 'name' => 'overtatt', 'description' => 'overtatt', 'organizer' => 'overtatt', 'contact_name' => 'Overtaker',
			'customer_ssn' => '99999999999',
			'dates' => [['id' => $dateIdOf($id), 'from_' => '2099-05-05 10:00:00', 'to_' => '2099-05-05 11:00:00'],
				['from_' => '2099-06-06 10:00:00', 'to_' => '2099-06-06 11:00:00']],
			'resources' => [$resOther],
			'agegroups' => [['agegroup_id' => $agegroup, 'male' => 9, 'female' => 9]],
			'articles' => [],
		];
		/** The same for a PUT (it replaces the dates, resources, age groups and target audience). */
		$putBody = static fn(int $id, ?string $sessionId, array $over = []) => $over + [
			'id' => $id, 'session_id' => $sessionId, 'status' => 'ACCEPTED', 'building_id' => $building, 'activity_id' => $activity,
			'name' => 'overtatt', 'organizer' => 'overtatt', 'contact_name' => 'Overtaker', 'contact_email' => 'overtaker@example.invalid',
			'contact_phone' => '1', 'responsible_street' => 'x', 'responsible_zip_code' => '0000', 'responsible_city' => 'x',
			'customer_identifier_type' => 'organization_number', 'customer_organization_number' => '',
			'dates' => [['from_' => '2099-06-06 10:00:00', 'to_' => '2099-06-06 11:00:00']],
			'resources' => [$resOther],
			'agegroups' => [['agegroup_id' => $agegroup, 'male' => 9, 'female' => 9]],
			'audience' => [$audience2],
		];

		// ---- C0: the controls. A cart application IS changed, and every table part the route reaches DOES differ.
		$cart = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
		$before = $digest($cart['id']);
		[$code, $body] = $patch($cart['id'], $patchBody($cart['id']));
		$changed = $changedParts($before, $digest($cart['id']));
		$check('C', 'C0 CONTROL PATCH on a cart application (its own session): 200, status stays NEWPARTIAL1, and row/dates/resources/agegroups/order all change',
			$code === 200 && $statusOf($cart['id']) === 'NEWPARTIAL1' && !array_diff(['row', 'dates', 'resources', 'agegroups', 'order', 'partial_updates'], $changed),
			"$code " . $show($body) . ' changed: ' . implode(',', $changed));
		$cart = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
		$before = $digest($cart['id']);
		[$code, $body] = $putPartial($cart['id'], $putBody($cart['id'], $session));
		$changed = $changedParts($before, $digest($cart['id']));
		$check('C', 'C0 CONTROL PUT on a cart application (its own session): 200, and row/dates/resources/agegroups/audience all change',
			$code === 200 && $statusOf($cart['id']) === 'NEWPARTIAL1' && !array_diff(['row', 'dates', 'resources', 'agegroups', 'audience', 'partial_updates'], $changed),
			"$code " . $show($body) . ' changed: ' . implode(',', $changed));
		// the other gates still let a cart application through
		$cartSecret = $makeApp(['status' => 'NEWPARTIAL1']);
		[$code] = $patch($cartSecret['id'], ['name' => 'cart via secret'], $cartSecret['secret']);
		$check('C', 'C0 PATCH on a cart application reached by its secret: 200, saved', $code === 200 && $field($cartSecret['id'], 'name') === 'cart via secret', (string)$code);
		$before = $digest($cartSecret['id']);
		[$code] = $putPartial($cartSecret['id'], $putBody($cartSecret['id'], null), $cartSecret['secret']);
		$check('C', 'C0 PUT on a cart application reached by its secret: 200, the dates are replaced',
			$code === 200 && in_array('dates', $changedParts($before, $digest($cartSecret['id'])), true), (string)$code);
		$setLogin(true);
		$cartOwner = $makeApp(['status' => 'NEWPARTIAL1', 'ssn' => $ssn]);
		[$code] = $patch($cartOwner['id'], ['name' => 'cart via owner']);
		$check('C', 'C0 PATCH on a cart application reached by its logged-in owner: 200, saved', $code === 200 && $field($cartOwner['id'], 'name') === 'cart via owner', (string)$code);
		$setLogin(false);

		// ---- every status that is not NEWPARTIAL1, through the secret AND through a logged-in owner, PATCH and PUT
		foreach (['NEW', 'PENDING', 'ACCEPTED', 'REJECTED', 'CANCELLED'] as $st)
		{
			foreach (['secret', 'owner'] as $gate)
			{
				$setLogin($gate === 'owner');
				foreach (['PATCH', 'PUT'] as $verb)
				{
					$a = $makeApp(['status' => $st, 'ssn' => $gate === 'owner' ? $ssn : null, 'schedule' => true]);
					$sec = $gate === 'secret' ? $a['secret'] : null;
					$before = $digest($a['id']);
					[$code, $body] = $verb === 'PATCH'
						? $patch($a['id'], $patchBody($a['id']), $sec)
						: $putPartial($a['id'], $putBody($a['id'], null), $sec);
					$check('C', "C $verb on $st via the $gate: refused 403 «Only an application in the cart can be changed», 0 writes (row, dates, resources, age groups, audience, order, comments, schedule, dispatches)",
						$notInCart($code, $body) && $digest($a['id']) === $before && $statusOf($a['id']) === $st,
						"$code " . $show($body) . ' now ' . $statusOf($a['id']) . ' changed: ' . implode(',', $changedParts($before, $digest($a['id']))));
				}
				$setLogin(false);
			}
		}
		// the ones that read hardest: the old pinned R1 (a secret holder re-dates an ACCEPTED application), and a REJECTED
		// one re-opened by a status-only body
		$a = $makeApp(['status' => 'ACCEPTED']);
		$dateId = $dateIdOf($a['id']);
		$before = $digest($a['id']);
		[$code, $body] = $patch($a['id'], ['dates' => [['id' => $dateId, 'from_' => '2099-05-05 10:00:00', 'to_' => '2099-05-05 11:00:00']]], $a['secret']);
		$movedTo = (string)$peer->query("SELECT from_ FROM bb_application_date WHERE id = $dateId")->fetchColumn();
		$check('C', 'C R1 CLOSED: a secret holder\'s PATCH can no longer re-date an ACCEPTED application: 403, the date is where it was',
			$notInCart($code, $body) && !str_starts_with($movedTo, '2099-05-05') && $digest($a['id']) === $before, "$code " . $show($body) . " $movedTo");
		$a = $makeApp(['status' => 'REJECTED']);
		$before = $digest($a['id']);
		[$code, $body] = $patch($a['id'], ['status' => 'NEW'], $a['secret']);
		$check('C', 'C a REJECTED application is not re-opened by a status-only PATCH: 403, 0 writes', $notInCart($code, $body) && $statusOf($a['id']) === 'REJECTED' && $digest($a['id']) === $before, "$code " . $show($body));
		// the gate still comes first: a wrong secret on a submitted application is the GATE's refusal, not the new one
		foreach (['PATCH', 'PUT'] as $verb)
		{
			$a = $makeApp(['status' => 'ACCEPTED']);
			$before = $digest($a['id']);
			[$code, $body] = $verb === 'PATCH' ? $patch($a['id'], $patchBody($a['id']), 'not-the-secret') : $putPartial($a['id'], $putBody($a['id'], null), 'not-the-secret');
			$check('C', "C a wrong secret on an ACCEPTED application, $verb: the GATE's 403 «Unauthorized to modify this application» (the status is not disclosed), 0 writes",
				$code === 403 && ($body['error'] ?? null) === 'Unauthorized to modify this application' && $digest($a['id']) === $before, "$code " . $show($body));
		}
		[$code, $body] = $patch(2147483000, ['name' => 'x']);
		$check('C', 'C an application that does not exist: 404 «Application not found», as before', $code === 404 && ($body['error'] ?? null) === 'Application not found', "$code " . $show($body));

		// ---- the parent_id cascade: a child's dates re-derive the PARENT's from_ (syncApplicationFromDate). A control first: the
		// cascade is real and the digest sees it. Then a SUBMITTED parent, linked by this PATCH or already linked: untouched.
		$setLogin(true);
		$parentCart = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session, 'from' => '2099-03-01 10:00:00']);
		$child = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session, 'from' => '2099-04-01 10:00:00']);
		$childDate = $dateIdOf($child['id']);
		$parentBefore = $digest($parentCart['id']);
		[$code, $body] = $patch($child['id'], ['parent_id' => $parentCart['id'], 'dates' => [['id' => $childDate, 'from_' => '2099-01-01 09:00:00', 'to_' => '2099-01-01 10:00:00']]]);
		$check('C', 'C0 CONTROL parent_id to a cart application: 200, and the PARENT\'s from_ is re-derived from the child\'s date (the digest sees the write into another application)',
			$code === 200 && str_starts_with((string)$field($parentCart['id'], 'from_'), '2099-01-01 09:00') && $digest($parentCart['id']) !== $parentBefore,
			"$code " . $show($body) . ' parent from_ ' . $field($parentCart['id'], 'from_'));
		/** The application's OWN parts (not the global dispatch counters a successful PATCH of ANOTHER application moves). */
		$ownParts = static function (int $id) use ($digestParts): string {
			$parts = $digestParts($id);
			unset($parts['forks'], $parts['partial_updates'], $parts['other'], $parts['totals']);
			return json_encode($parts);
		};
		foreach (['ACCEPTED', 'NEW'] as $parentStatus)
		{
			foreach (['linked by this PATCH', 'already linked'] as $how)
			{
				$parent = $makeApp(['status' => $parentStatus, 'ssn' => $ssn, 'from' => '2099-03-01 10:00:00']);
				$child = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session, 'from' => '2099-04-01 10:00:00']);
				$childDate = $dateIdOf($child['id']);
				$body = ['dates' => [['id' => $childDate, 'from_' => '2099-01-01 09:00:00', 'to_' => '2099-01-01 10:00:00']]];
				if ($how === 'linked by this PATCH')
				{
					$body['parent_id'] = $parent['id'];
				}
				else
				{
					$peer->exec("UPDATE bb_application SET parent_id = {$parent['id']} WHERE id = {$child['id']}");
				}
				$parentBefore = $ownParts($parent['id']);
				[$code, $answer] = $patch($child['id'], $body);
				$check('C', "C a cart child ($how) under a $parentStatus parent: 200, the child's dates saved, the PARENT's row is not written (its from_ is not re-derived)",
					$code === 200 && $field($child['id'], 'parent_id') == $parent['id'] && str_starts_with((string)$field($child['id'], 'from_'), '2099-01-01')
					&& $ownParts($parent['id']) === $parentBefore && str_starts_with((string)$field($parent['id'], 'from_'), '2099-03-01'),
					"$code " . $show($answer) . ' parent from_ ' . $field($parent['id'], 'from_') . ' child from_ ' . $field($child['id'], 'from_'));
			}
		}
		$setLogin(false);

		// ================= R: the guard is atomic with the write ====================================================
		/** Two digests equal in every part, except that the row's status is the one given. */
		$onlyStatus = static function (string $before, string $after, string $status): bool {
			$b = json_decode($before, true);
			$a = json_decode($after, true);
			$b['row']['status'] = $status;
			return $a === $b;
		};
		foreach (['PATCH', 'PUT'] as $verb)
		{
			// R1: a checkout commits NEWPARTIAL1 -> NEW after the controller has read and passed the application, before the
			// service's transaction. A guard that only read the status in the controller would let the write through.
			$cart = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
			$before = $digest($cart['id']);
			$serviceDb->flipOnBegin = [$cart['id'], 'NEW'];
			[$code, $body] = $verb === 'PATCH' ? $patch($cart['id'], $patchBody($cart['id'])) : $putPartial($cart['id'], $putBody($cart['id'], $session));
			$check('R', "R1 $verb: a checkout commits NEWPARTIAL1 -> NEW between the controller's read and the transaction: refused 403, 0 writes (only the checkout's own status change is there)",
				$notInCart($code, $body) && $statusOf($cart['id']) === 'NEW' && $onlyStatus($before, $digest($cart['id']), 'NEW'),
				"$code " . $show($body) . ' now ' . $statusOf($cart['id']) . ' changed: ' . implode(',', $changedParts($before, $digest($cart['id']))));

			// R2: a checkout tries to change the status right after the guard has read it: the row lock holds it back, so the
			// status is NEWPARTIAL1 for the whole of the write
			$cart = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
			$before = $digest($cart['id']);
			$repoDb->tryAfterGuard = 'NEW';
			$repoDb->blocked = null;
			[$code, $body] = $verb === 'PATCH' ? $patch($cart['id'], $patchBody($cart['id'])) : $putPartial($cart['id'], $putBody($cart['id'], $session));
			$changed = $changedParts($before, $digest($cart['id']));
			$check('R', "R2 $verb: a checkout that tries to change the status right after the guard's read is blocked by the row lock (lock_timeout on the other connection); the write goes through on a NEWPARTIAL1 row",
				$code === 200 && $repoDb->blocked === true && $statusOf($cart['id']) === 'NEWPARTIAL1' && in_array('dates', $changed, true),
				"$code " . $show($body) . ' blocked ' . $show($repoDb->blocked) . ' now ' . $statusOf($cart['id']));
		}

		// ================= D: the other sub-routes that write into an existing application ===========================
		// Dispositions, pinned. DELETE /applications/{id}: the repository deletes only a NEWPARTIAL1 row
		// (ApplicationRepository::deletePartial), whoever asks. The control: a cart application IS deleted by the same call.
		$delete = static fn(int $id, ?string $secret) => $call($controller, 'deletePartial', 'DELETE', "/bookingfrontend/applications/$id", '',
			$secret === null ? [] : ['secret' => $secret], ['id' => (string)$id]);
		$cart = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
		[$code] = $delete($cart['id'], null);
		$check('D', 'D0 CONTROL DELETE on a cart application (its own session): the row is gone (the instrument sees a delete)',
			(int)$peer->query("SELECT count(*) FROM bb_application WHERE id = {$cart['id']}")->fetchColumn() === 0, (string)$code);
		foreach (['NEW', 'PENDING', 'ACCEPTED', 'REJECTED', 'CANCELLED'] as $st)
		{
			foreach (['secret', 'owner'] as $gate)
			{
				$setLogin($gate === 'owner');
				$a = $makeApp(['status' => $st, 'ssn' => $gate === 'owner' ? $ssn : null]);
				$before = $digest($a['id']);
				[$code, $body] = $delete($a['id'], $gate === 'secret' ? $a['secret'] : null);
				$check('D', "D DELETE on a $st application via the $gate deletes nothing (answers $code; the repository's SELECT is `status = NEWPARTIAL1`): the row and every table of the digest are as before",
					$digest($a['id']) === $before && (int)$peer->query("SELECT count(*) FROM bb_application WHERE id = {$a['id']}")->fetchColumn() === 1, "$code " . $show($body));
				$setLogin(false);
			}
		}

		// ================= I: the internal setter is untouched ======================================================
		foreach (['REJECTED', 'ACCEPTED', 'NEW'] as $internal)
		{
			$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $session]);
			$service->patchApplicationMainData(['status' => $internal, 'session_id' => null], $a['id']);
			$check('I', "I ApplicationService::patchApplicationMainData(['status' => '$internal']) (the checkout, the Vipps finalisation) still writes it", $statusOf($a['id']) === $internal, $statusOf($a['id']));
		}

		// ================= K: identity, «Also overwrite at checkout» ===================================================
		// customer_ssn is the SESSION's: no body writes it (PATCH/PUT/POST /partials), and the checkout and the Vipps payment
		// stamp the session's on every line. KC = the checkout's writer (updateApplicationsWithContactInfo, finalize), KV = the
		// Vipps payment, KP = PATCH/PUT/POST, KX = composed. Rows marked CONTROL are green before this change too: they show the
		// instrument sees a write and that the unchanged paths are unchanged, they are not evidence of the fix.
		// (51030's «K1» is the recurring organisation line that the checkout used to leave with whatever ssn it held; «K2» is the
		// Vipps window between initiate and callback.)
		$Sessions = \App\modules\phpgwapi\security\Sessions::class;
		$cartSession = $Sessions::$id;
		$otherSsn = '99999999999';
		$kn = 0;
		/** A checkout acts on EVERY NEWPARTIAL1 line of its session, and the groups above leave many in the harness's one session. */
		$freshSession = static function () use (&$kn, $Sessions): string {
			return $Sessions::$id = 'status-harness-K' . ++$kn;
		};
		/** One cart line holding $stored as its ssn. $kind: plain (ssn type), org-recurring (K1's line), recurring-ssn, org (not recurring). */
		$kLine = static function (string $sess, ?string $stored, string $kind = 'plain') use ($makeApp, $peer): array {
			$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $sess, 'ssn' => $stored]);
			$recurring = json_encode(['repeat_until' => '2099-12-31', 'field_interval' => 1]);
			$set = match ($kind) {
				'org-recurring' => ['organization_number', '994239929', 'Arrangør AS', $recurring],
				'recurring-ssn' => ['ssn', '', null, $recurring],
				'org' => ['organization_number', '994239929', 'Arrangør AS', null],
				default => null,
			};
			if ($set !== null)
			{
				$peer->prepare('UPDATE bb_application SET customer_identifier_type = ?, customer_organization_number = ?, customer_organization_name = ?,
					recurring_info = ? WHERE id = ?')->execute([...$set, $a['id']]);
			}
			return $a;
		};
		$identity = static fn(int $id): array => $peer->query("SELECT customer_ssn, customer_identifier_type AS type, customer_organization_number AS orgnr,
			customer_organization_name AS orgname, contact_name, session_id, status, recurring_info FROM bb_application WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
		/** The billing form a checkout posts; the type is SSN unless said, so a preserved organisation field is told from an overwritten one. */
		$formData = static fn(array $over = []) => $over + [
			'contactName' => 'Kari Skjema', 'contactEmail' => 'kari@example.invalid', 'contactPhone' => '12345678', 'street' => 'Skjemagata 2',
			'zipCode' => '0002', 'city' => 'Bergen', 'organizerName' => 'Skjema-arrangør', 'customerType' => 'ssn', 'eventTitle' => 'tittel',
		];
		/** An ssn the CLIENT sends in the billing form, under every spelling a form could carry: never read, the session's is stamped. */
		$sent = ['customer_ssn' => $otherSsn, 'customerSsn' => $otherSsn, 'customerSSN' => $otherSsn, 'ssn' => $otherSsn];
		/** The writer the checkout (finalize) and the Vipps payment (not) share: null, or what it threw. $over = more fields in the form. */
		$stamp = static function (string $sess, bool $finalize, array $over = []) use ($service, $formData): ?string {
			try
			{
				$service->updateApplicationsWithContactInfo($sess, $formData($over), $finalize);
				return null;
			}
			catch (Throwable $e)
			{
				return get_class($e) . ': ' . $e->getMessage();
			}
		};
		$orgKept = static fn(array $i): bool => $i['type'] === 'organization_number' && $i['orgnr'] === '994239929' && $i['orgname'] === 'Arrangør AS' && $i['recurring_info'] !== null;

		// ---- KC: the checkout's writer
		$setLogin(true);
		$s = $freshSession();
		$a = $kLine($s, $otherSsn);
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KC1 CONTROL plain checkout, logged in: a line holding another ssn gets the session\'s; the form is stored and the line leaves the cart (so the checkout DID run)',
			$err === null && $i['customer_ssn'] === $ssn && $i['contact_name'] === 'Kari Skjema' && $i['session_id'] === null, "$err " . $show($i));
		$setLogin(false);
		$s = $freshSession();
		$a = $kLine($s, $otherSsn);
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KC2 CONTROL plain checkout, anonymous: the stored ssn becomes NULL (the session has none)', $err === null && $i['customer_ssn'] === null && $i['session_id'] === null, "$err " . $show($i));
		$setLogin(true);
		$s = $freshSession();
		$a = $kLine($s, null);
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KC3 CONTROL plain checkout, logged in, no ssn stored: the session\'s is stamped', $err === null && $i['customer_ssn'] === $ssn, "$err " . $show($i));
		$s = $freshSession();
		$a = $kLine($s, $otherSsn, 'recurring-ssn');
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KC4 CONTROL a recurring line of type ssn (not organization_number) is overwritten as before: the session\'s ssn, the billing form\'s type',
			$err === null && $i['customer_ssn'] === $ssn && $i['type'] === 'ssn' && $i['session_id'] === null, "$err " . $show($i));
		$s = $freshSession();
		$a = $kLine($s, $otherSsn, 'org');
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KC5 CONTROL an organization_number line that is NOT recurring is overwritten as before: the session\'s ssn, the form\'s type, no organisation number',
			$err === null && $i['customer_ssn'] === $ssn && $i['type'] === 'ssn' && $i['orgnr'] === null && $i['orgname'] === null, "$err " . $show($i));

		// K1: the recurring organisation line. The preserve-branch keeps the four organisation fields; the ssn is the session's.
		$s = $freshSession();
		$a = $kLine($s, $otherSsn, 'org-recurring');
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KC6 K1: a recurring organization_number line whose stored ssn is another one: after the checkout the ssn is the SESSION\'s, the four organisation fields and recurring_info are as they were, the form\'s contact is stored',
			$err === null && $i['customer_ssn'] === $ssn && $orgKept($i) && $i['contact_name'] === 'Kari Skjema' && $i['session_id'] === null, "$err " . $show($i));
		$setLogin(false);
		$s = $freshSession();
		$a = $kLine($s, $otherSsn, 'org-recurring');
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KC7 K1, anonymous: the stored ssn becomes NULL, the organisation fields are kept', $err === null && $i['customer_ssn'] === null && $orgKept($i) && $i['session_id'] === null, "$err " . $show($i));
		$setLogin(true);
		$s = $freshSession();
		$a = $kLine($s, null, 'org-recurring');
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KC8 K1, no ssn stored (the live 2026-11-18 cart\'s lines 85060/85063): the session\'s is stamped, like their same-cart siblings', $err === null && $i['customer_ssn'] === $ssn && $orgKept($i), "$err " . $show($i));
		$s = $freshSession();
		$plain = $kLine($s, $otherSsn);
		$k1 = $kLine($s, '88888888888', 'org-recurring');
		$err = $stamp($s, true);
		$ip = $identity($plain['id']);
		$ik = $identity($k1['id']);
		$check('K', 'KC9 one cart with a plain line and a K1 line: ONE checkout gives both the session\'s ssn; the plain line\'s organisation fields follow the form (type ssn, no number), the K1 line keeps its own',
			$err === null && $ip['customer_ssn'] === $ssn && $ip['type'] === 'ssn' && $ip['orgnr'] === null && $ik['customer_ssn'] === $ssn && $orgKept($ik), "$err " . $show([$ip, $ik]));

		// The ssn is the SESSION's: an ssn the client puts in the billing form (four spellings at once) is never read. KC10 and KC11 are
		// CONTROLS (the checkout never read one: green before this change too); KC12 is K1's line, red before it for its own reason.
		$setLogin(true);
		$s = $freshSession();
		$a = $kLine($s, null);
		$err = $stamp($s, true, $sent);
		$i = $identity($a['id']);
		$check('K', 'KC10 CONTROL a client-sent ssn (customer_ssn, customerSsn, customerSSN, ssn) in the checkout body, logged in: the stored ssn is the SESSION\'s, not the sent one',
			$err === null && $i['customer_ssn'] === $ssn && $i['session_id'] === null, "$err " . $show($i));
		$setLogin(false);
		$s = $freshSession();
		$a = $kLine($s, null);
		$err = $stamp($s, true, $sent);
		$i = $identity($a['id']);
		$check('K', 'KC11 CONTROL a client-sent ssn in the checkout body, ANONYMOUS: the stored ssn is NULL: nobody gets an ssn by sending one', $err === null && $i['customer_ssn'] === null && $i['session_id'] === null, "$err " . $show($i));
		$setLogin(true);
		$s = $freshSession();
		$a = $kLine($s, $otherSsn, 'org-recurring');
		$err = $stamp($s, true, $sent);
		$i = $identity($a['id']);
		$check('K', 'KC12 a client-sent ssn in the checkout body on a K1 line holding another ssn: the stored ssn is the SESSION\'s, the organisation fields are kept', $err === null && $i['customer_ssn'] === $ssn && $orgKept($i), "$err " . $show($i));

		// KX: K1 as it was REACHED: a PATCH puts a line into K1's branch (org type + recurring: both in the allowlist), then the checkout.
		$s = $freshSession();
		$a = $kLine($s, null);
		[$code] = $patch($a['id'], ['customer_ssn' => $otherSsn, 'customer_identifier_type' => 'organization_number', 'customer_organization_number' => '994239929',
			'recurring_info' => ['repeat_until' => '2099-12-31', 'field_interval' => 1]]);
		$armed = $identity($a['id']);
		$check('K', 'KX1 CONTROL the PATCH arms K1\'s branch by itself (200; stored type organization_number and recurring_info set), so KX2 goes through it and not through the plain branch',
			$code === 200 && $armed['type'] === 'organization_number' && $armed['orgnr'] === '994239929' && $armed['recurring_info'] !== null, "$code " . $show($armed));
		$err = $stamp($s, true);
		$i = $identity($a['id']);
		$check('K', 'KX2 K1 composed: PATCH (naming customer_ssn) then checkout: the stored ssn is the SESSION\'s, not the PATCHed one; the branch ran (the PATCHed organisation number survives the form\'s type ssn)',
			$err === null && $i['customer_ssn'] === $ssn && $i['orgnr'] === '994239929' && $i['type'] === 'organization_number', "$err " . $show($i));

		// ---- KV: the Vipps payment. The client is a stand-in: it records the ssn the database holds when payment is initiated.
		$vipps = new class($peer) {
			/** @var array<int, array{ids: array, stored_ssn_at_call: array}> */
			public array $calls = [];

			public function __construct(private PDO $peer) {}

			public function isConfigured(): bool
			{
				return true;
			}

			public function initiatePayment(array $applicationIds): array
			{
				$stored = [];
				foreach ($applicationIds as $id)
				{
					$stored[$id] = $this->peer->query('SELECT customer_ssn FROM bb_application WHERE id = ' . (int)$id)->fetchColumn();
				}
				$this->calls[] = ['ids' => $applicationIds, 'stored_ssn_at_call' => $stored];

				return ['url' => 'https://vipps.invalid/pay', 'orderId' => 'harness-order'];
			}
		};
		$checkoutController = status_make(\App\modules\bookingfrontend\controllers\applications\CheckoutController::class,
			['applicationService' => $service, 'vippsService' => $vipps]);
		$initiate = static function (array $data) use ($call, $checkoutController): array {
			try
			{
				return $call($checkoutController, 'initiateVippsPayment', 'POST', '/bookingfrontend/applications/partials/vipps-payment', $data, [], []);
			}
			catch (Throwable $e)
			{
				return [0, get_class($e) . ': ' . $e->getMessage()];
			}
		};
		$s = $freshSession();
		$a = $kLine($s, $otherSsn, 'org-recurring');
		$err = $stamp($s, false);
		$i = $identity($a['id']);
		$check('K', 'KV1 the Vipps payment\'s call (not finalizing) on a K1 line: the ssn is the session\'s, the organisation fields are kept, the line STAYS in the cart (NEWPARTIAL1, session kept). The controller refuses a recurring cart before this, so this is the writer alone',
			$err === null && $i['customer_ssn'] === $ssn && $orgKept($i) && $i['session_id'] === $s && $i['status'] === 'NEWPARTIAL1', "$err " . $show($i));
		$s = $freshSession();
		$a = $kLine($s, $otherSsn);
		[$code, $body] = $initiate($formData());
		$i = $identity($a['id']);
		$check('K', 'KV2 CONTROL initiateVippsPayment (the real controller, stub Vipps), no direct-booking line: 200, the line holds the session\'s ssn and STAYS in the cart',
			$code === 200 && ($body['success'] ?? null) === true && ($body['normal_applications_submitted'] ?? null) === 1 && $i['customer_ssn'] === $ssn
			&& $i['session_id'] === $s && $i['status'] === 'NEWPARTIAL1', "$code " . $show($body) . ' ' . $show($i));
		[$code] = $patch($a['id'], ['customer_ssn' => $otherSsn, 'name' => 'etter initiate']);
		$i = $identity($a['id']);
		$check('K', 'KV3 K2 composed: after the initiate a PATCH naming customer_ssn is 200, the stored ssn is still the session\'s (what the callback works on), the rest of the patch is saved',
			$code === 200 && $i['customer_ssn'] === $ssn && $field($a['id'], 'name') === 'etter initiate', "$code " . $show($i));
		// a direct-booking line with a price, so the payment is really initiated (the stand-in is reached)
		$resDirect = (int)$peer->query("INSERT INTO bb_resource (name, activity_id, active, simple_booking, direct_booking)
			VALUES ('direct resource', $activity, 1, 1, 1) RETURNING id")->fetchColumn();
		$peer->exec("INSERT INTO bb_building_resource (building_id, resource_id) VALUES ($building, $resDirect)");
		$mapping = (int)$peer->query("INSERT INTO bb_article_mapping (article_cat_id, article_id, article_code, unit, tax_code)
			VALUES (1, $resDirect, 'HARNESS', 'hour', 0) RETURNING id")->fetchColumn();
		$s = $freshSession();
		$a = $kLine($s, $otherSsn);
		$peer->exec("UPDATE bb_application_resource SET resource_id = $resDirect WHERE application_id = {$a['id']}");
		$peer->exec("UPDATE bb_purchase_order_line SET article_mapping_id = $mapping WHERE order_id IN (SELECT id FROM bb_purchase_order WHERE application_id = {$a['id']})");
		$vipps->calls = [];
		[$code, $body] = $initiate($formData());
		$call0 = $vipps->calls[0] ?? null;
		$check('K', 'KV4 a priced direct-booking line: the payment IS initiated (the stand-in is reached once, for that application) and at that moment the stored ssn is the session\'s: stamped BEFORE the payment, not after',
			$code === 200 && ($body['redirect_url'] ?? null) === 'https://vipps.invalid/pay' && count($vipps->calls) === 1 && $call0 !== null
			&& $call0['ids'] == [$a['id']] && ($call0['stored_ssn_at_call'][$a['id']] ?? null) === $ssn, "$code " . $show($body) . ' ' . $show($vipps->calls));

		// the same through the real controller, a client-sent ssn in the body of the payment request: logged in, then anonymous
		foreach ([true, false] as $loggedIn)
		{
			$setLogin($loggedIn);
			$s = $freshSession();
			$a = $kLine($s, $otherSsn);
			[$code, $body] = $initiate($formData($sent));
			$i = $identity($a['id']);
			$check('K', 'KV5 CONTROL initiateVippsPayment with a client-sent ssn in the body, ' . ($loggedIn ? 'logged in: the stored ssn is the session\'s' : 'anonymous: the stored ssn is NULL'),
				$code === 200 && $i['customer_ssn'] === ($loggedIn ? $ssn : null) && $i['session_id'] === $s, "$code " . $show($body) . ' ' . $show($i));
		}
		$setLogin(false);

		// ---- KA: the APPROVE, K2 end to end, and «a line added after initiate» (operator ruling 2026-11-25 «Also overwrite at checkout»;
		// KA1-KA9 are K2 as it is REACHED: initiate → PATCH naming the ssn AND a date → the Vipps callback, CheckoutController::checkVippsPaymentStatus
		// → VippsService::processPaymentStatus → approveApplications (the LEGACY booking.* chain: boapplication, souser::collect_users, boevent).
		// What is real: the controller, the REAL VippsService (initiatePayment writes the bb_payment row, the callback reads the payment
		// details and approves), and the legacy classes, loaded through createObject() from PHPGW_SERVER_ROOT = STATUS_ROOT's src/modules, on the
		// SCRATCH database (the legacy classes open their own second connection from Db::get_config(), set to the scratch database below).
		// What is a stand-in: the Vipps HTTP CLIENT only (VippsService::$client: it answers the two calls the flow makes and records them), the
		// recorder MailDiskWriter above (no mail path can reach SMTP or disk) and the user settings the legacy constructors read.
		$db->set_config(['db_type' => 'pgsql', 'db_host' => $dbConfig['host'], 'db_port' => $dbConfig['port'], 'db_name' => $dbConfig['name'],
			'db_user' => $dbConfig['user'], 'db_pass' => $dbConfig['pass']]);
		require_once "$root/src/helpers/LegacyObjectHandler.php";
		$peer->exec("INSERT INTO bb_payment_method (id, payment_gateway_name, payment_gateway_mode, is_default) VALUES (1, 'vipps', 'live', 1)");
		\App\modules\phpgwapi\services\Settings::getInstance()->update('user', ['account_id' => $owner,
			'preferences' => ['common' => ['dateformat' => 'Y-m-d', 'lang' => 'no', 'timeformat' => '24']]]);
		// The legacy code is not PHP 8 clean: its warnings (undefined keys in booking/inc/class.*.inc.php, a by-reference argument, the
		// session Cache) are COUNTED here, not printed, and only for those files; a warning from anywhere else is still the default.
		$legacyWarnings = [];
		set_error_handler(static function (int $no, string $str, string $file, int $line) use (&$legacyWarnings): bool {
			if (($no & (E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE)) !== 0
				&& (str_contains($file, '/modules/booking/inc/') || str_ends_with($file, '/phpgwapi/services/Cache.php')))
			{
				$legacyWarnings[basename($file) . ':' . $line . ' ' . $str] = true;
				return true;
			}
			return false;
		});
		/** A valid Norwegian number (the check digit sfValidatorNorwegianSSN tests): collect_users() skips an ssn that fails it. */
		$validSsn = static function (string $prefix): string {
			for ($tail = 0; $tail < 1000; $tail++)
			{
				$ten = $prefix . str_pad((string)$tail, 10 - strlen($prefix), '0', STR_PAD_LEFT);
				$sum = 0;
				$w = 2;
				for ($i = 9; $i >= 0; $i--)
				{
					$sum += (int)$ten[$i] * $w;
					$w = $w + 1 > 7 ? 2 : $w + 1;
				}
				$r = 11 - ($sum % 11);
				$r = $r === 11 ? 0 : $r;
				if ($r <= 9)
				{
					return $ten . $r;
				}
			}
			throw new RuntimeException("no valid ssn with the prefix $prefix");
		};
		$ssnS = $validSsn('0101011');
		$ssnD = $validSsn('0202021');
		$http = new class {
			/** @var list<array{string, string}> every call the service made: method, URL */
			public array $calls = [];
			public int $amount = 0;
			public string $orderId = '';

			public function request(string $method, string $url, array $options = [])
			{
				$this->calls[] = [$method, $url];
				if ($method === 'POST' && str_ends_with($url, '/ecomm/v2/payments'))
				{
					$this->amount = (int)$options['json']['transaction']['amount'];
					$this->orderId = (string)$options['json']['transaction']['orderId'];
					$json = ['orderId' => $this->orderId, 'url' => 'https://vipps.invalid/pay'];
				}
				elseif ($method === 'GET' && str_ends_with($url, '/details'))
				{
					$json = ['transactionLogHistory' => [['operation' => 'CAPTURE', 'operationSuccess' => true, 'amount' => $this->amount]]];
				}
				else
				{
					throw new RuntimeException("unexpected Vipps call $method $url");
				}
				return new class(json_encode($json)) {
					public function __construct(private string $body) {}

					public function getBody()
					{
						return $this;
					}

					public function getContents()
					{
						return $this->body;
					}
				};
			}
		};
		$realVipps = status_make(VippsService::class, ['client' => $http, 'accesstoken' => 'harness-token', 'msn' => '999001', 'base_url' => 'https://vipps.invalid',
			'proxy' => '', 'debug' => false, 'client_id' => 'cid', 'client_secret' => 'sec', 'subscription_key' => 'sub']);
		$checkoutReal = status_make(\App\modules\bookingfrontend\controllers\applications\CheckoutController::class,
			['applicationService' => $service, 'vippsService' => $realVipps]);
		$initiateReal = static fn(array $data) => $call($checkoutReal, 'initiateVippsPayment', 'POST', '/bookingfrontend/applications/partials/vipps-payment', $data, [], []);
		$callback = static fn(string $orderId) => $call($checkoutReal, 'checkVippsPaymentStatus', 'POST', '/bookingfrontend/checkout/vipps/payment-status',
			['payment_order_id' => $orderId], [], []);
		/** A priced direct-booking line in a fresh session, logged in as $ssnS: the line a Vipps payment is initiated for. */
		$kaDirectLine = static function () use ($freshSession, $kLine, $peer, $resDirect, $mapping, $setLogin, $userHelper, $ssnS): array {
			$setLogin(true);
			$userHelper->ssn = $ssnS;
			$s = $freshSession();
			$a = $kLine($s, null);
			$peer->exec("UPDATE bb_application_resource SET resource_id = $resDirect WHERE application_id = {$a['id']}");
			$peer->exec("UPDATE bb_purchase_order_line SET article_mapping_id = $mapping WHERE order_id IN (SELECT id FROM bb_purchase_order WHERE application_id = {$a['id']})");
			return [$s, $a];
		};
		$eventsOf = static fn(int $appId): array => $peer->query("SELECT id, customer_ssn, from_ FROM bb_event WHERE application_id = $appId ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
		$userSsns = static fn(): array => $peer->query('SELECT customer_ssn FROM bb_user ORDER BY customer_ssn')->fetchAll(PDO::FETCH_COLUMN);

		// ---- the mail barrier of this group. The harness runs on the host's PHP, where MAIL_TO_DISK / SMTP_HOST are not set, so the ONLY thing
		// between the legacy chain's mail and an SMTP connection is the recorder class declared at the top of this file. KA0 shows it is the class
		// Send::msg() resolves (a control: a captured mail counts here, and the real MailDiskWriter would have failed this row). The approve's own
		// notification is NOT composed in this harness: EmailService returns at once while Settings['server']['smtp_server'] is empty (it is: the
		// scratch database holds no phpgw_config), and the harness does not set it. So «0 mails» below is «the mail path was not entered», not «the
		// approve sends none».
		$mailBefore = count(\App\modules\phpgwapi\services\MailDiskWriter::$captured);
		$sent = (new \App\modules\phpgwapi\services\Send())->msg('email', 'nobody@example.invalid', 'harness control', 'body');
		$check('K', 'KA0 CONTROL the mail barrier: Send::msg() resolves to the harness\'s recorder (declared in run_pg.php), returns true and the mail is an array entry, not an SMTP connection; the instrument counts a mail',
			$sent === true && count(\App\modules\phpgwapi\services\MailDiskWriter::$captured) === $mailBefore + 1
			&& (new ReflectionClass(\App\modules\phpgwapi\services\MailDiskWriter::class))->getFileName() === realpath(__FILE__)
			&& empty(\App\modules\phpgwapi\services\Settings::getInstance()->get('server')['smtp_server']),
			$show($sent) . ' ' . (new ReflectionClass(\App\modules\phpgwapi\services\MailDiskWriter::class))->getFileName());

		// ---- K2: initiate → PATCH (the ssn AND a date) → the callback approves
		$decoy = $makeApp(['status' => 'NEW', 'ssn' => $ssnD]); // somebody else's application holding D, so collect_users(D) WOULD make a user of it
		[$s, $a] = $kaDirectLine();
		$dateId = $dateIdOf($a['id']);
		$dateAtInitiate = (string)$peer->query("SELECT from_ FROM bb_application_date WHERE id = $dateId")->fetchColumn();
		$http->calls = [];
		[$code, $body] = $initiateReal($formData());
		$remote = $http->orderId;
		$paid = $peer->query('SELECT count(*) FROM bb_payment p JOIN bb_purchase_order o ON o.id = p.order_id WHERE o.application_id = ' . (int)$a['id']
			. ' AND p.remote_id = ' . $peer->quote($remote))->fetchColumn();
		$check('K', 'KA1 CONTROL initiate through the REAL VippsService (only its HTTP client is a stand-in): 200, ONE Vipps call (POST /ecomm/v2/payments), a bb_payment row for the line, and the stored ssn is the session\'s',
			$code === 200 && ($body['redirect_url'] ?? null) === 'https://vipps.invalid/pay' && $http->calls === [['POST', 'https://vipps.invalid/ecomm/v2/payments']]
			&& $remote !== '' && (int)$paid === 1 && $field($a['id'], 'customer_ssn') === $ssnS, "$code " . $show($body) . ' ' . $show($http->calls) . ' paid ' . $paid . ' ' . $field($a['id'], 'customer_ssn'));
		[$code] = $patch($a['id'], ['customer_ssn' => $ssnD, 'name' => 'etter initiate',
			'dates' => [['id' => $dateId, 'from_' => '2099-08-08 10:00:00', 'to_' => '2099-08-08 11:00:00']]]);
		$check('K', 'KA2 after the initiate a PATCH naming customer_ssn AND a date: 200, the stored ssn is still the session\'s (the line the callback will approve), the rest of the patch is saved',
			$code === 200 && $field($a['id'], 'customer_ssn') === $ssnS && $field($a['id'], 'name') === 'etter initiate', "$code " . $field($a['id'], 'customer_ssn'));
		$check('K', 'KA3 PINNED, RECORD (operator-accepted risk 51113): the same PATCH MOVED the date of a line whose payment is already initiated (the Vipps paid-vs-approved window is open: no cart lock)',
			str_starts_with((string)$peer->query("SELECT from_ FROM bb_application_date WHERE id = $dateId")->fetchColumn(), '2099-08-08') && !str_starts_with($dateAtInitiate, '2099-08-08'),
			(string)$peer->query("SELECT from_ FROM bb_application_date WHERE id = $dateId")->fetchColumn() . ' was ' . $dateAtInitiate);
		$check('K', 'KA4 CONTROL before the callback: no bb_event for the line, no bb_user holds the session\'s ssn or the decoy\'s (so what is there after comes from the approve)',
			$eventsOf($a['id']) === [] && !array_intersect($userSsns(), [$ssnS, $ssnD]), $show($eventsOf($a['id'])) . ' ' . $show($userSsns()));
		// the callback: the client-sent decoy sits in $_REQUEST/$_POST/$_GET (the only places a request could carry an ssn the code might read)
		$_REQUEST['customer_ssn'] = $_POST['customer_ssn'] = $_GET['customer_ssn'] = $ssnD;
		$http->calls = [];
		[$code, $body] = $callback($remote);
		unset($_REQUEST['customer_ssn'], $_POST['customer_ssn'], $_GET['customer_ssn']);
		$events = $eventsOf($a['id']);
		$check('K', 'KA5 CONTROL the callback APPROVED the line (the instrument reaches approve): 200, «completed», applications_approved, the Vipps details were read, the line is ACCEPTED (no longer a cart line), a bb_event exists',
			$code === 200 && ($body['status'] ?? null) === 'completed' && ($body['applications_approved'] ?? null) === true
			&& $http->calls === [['GET', "https://vipps.invalid/ecomm/v2/payments/$remote/details"]] && $statusOf($a['id']) === 'ACCEPTED' && count($events) >= 1,
			"$code " . $show($body) . ' ' . $show($http->calls) . ' ' . $statusOf($a['id']) . ' events ' . count($events));
		$check('K', 'KA6 K2: every bb_event the approve made carries the SESSION\'s ssn, not the PATCHed one and not the one on the callback request; the application row too',
			$events !== [] && count(array_filter($events, static fn($e) => $e['customer_ssn'] === $ssnS)) === count($events) && $field($a['id'], 'customer_ssn') === $ssnS, $show($events));
		$users = $userSsns();
		$check('K', 'KA7 K2: collect_users() was called with the SESSION\'s ssn: bb_user now holds it, and does not hold the decoy\'s (the ssn the PATCH and the callback request carried)',
			in_array($ssnS, $users, true) && !in_array($ssnD, $users, true), $show($users));
		$check('K', 'KA8 PINNED, RECORD (operator-accepted risk 51113): the bb_event carries the PATCHed DATE (the window of KA3 reaches the event: what was paid for at initiate is not what is approved)',
			$events !== [] && str_starts_with((string)$events[0]['from_'], '2099-08-08') && !str_starts_with($dateAtInitiate, '2099-08-08'), $show($events));
		// the control that makes KA7's second half able to fail: with the decoy application in the table, collect_users(D) DOES make a D user
		CreateObject('booking.souser')->collect_users($ssnD);
		$check('K', 'KA9 CONTROL collect_users() called with the decoy\'s ssn makes a bb_user of the decoy application (so «no decoy user» in KA7 could have failed)', in_array($ssnD, $userSsns(), true), $show($userSsns()));
		$setLogin(false);

		// ---- «a line added after initiate»: the callback finalises the REST of the cart through checkoutPartials(..., skipContactUpdate = true),
		// which stamps nothing. PINNED (pe-pm: accepted as a RECORD, a NULL is not a foreign identity); a later fix is deliberate.
		[$s, $a] = $kaDirectLine();
		$http->calls = [];
		[$code] = $initiateReal($formData());
		$remote = $http->orderId;
		[$code2, $body2] = $call($controller, 'createPartial', 'POST', '/bookingfrontend/applications/partials', [
			'building_id' => $building, 'activity_id' => $activity, 'name' => 'lagt til etter initiate', 'organizer' => 'x',
			'resources' => [$resOpen], 'dates' => [['from_' => '2099-09-09 10:00:00', 'to_' => '2099-09-09 11:00:00']],
		], [], []);
		$added = (int)($body2['id'] ?? 0);
		$check('K', 'KB1 CONTROL the cart after the initiate: the paid line holds the session\'s ssn, a line ADDED now is in the same cart session with no ssn (the INSERT has no such column)',
			$code === 200 && $code2 === 201 && $added > 0 && $field($a['id'], 'customer_ssn') === $ssnS && $field($added, 'customer_ssn') === null
			&& $field($added, 'session_id') === $s && $statusOf($added) === 'NEWPARTIAL1', "$code $code2 " . $show($body2));
		$setLogin(true);
		$userHelper->ssn = $ssnS;
		[$code, $body] = $callback($remote);
		$check('K', 'KB2 CONTROL the callback ran: 200, «completed»; the paid line is ACCEPTED holding the session\'s ssn, and the ADDED line left the cart (finalised by the callback)',
			$code === 200 && ($body['status'] ?? null) === 'completed' && $statusOf($a['id']) === 'ACCEPTED' && $field($a['id'], 'customer_ssn') === $ssnS
			&& $field($added, 'session_id') === null && $statusOf($added) !== 'NEWPARTIAL1', "$code " . $show($body) . ' ' . $statusOf($a['id']) . ' ' . $statusOf($added) . ' ' . $show($field($added, 'session_id')));
		$check('K', 'KB3 PINNED, RECORD (pe-pm: accepted; a NULL, not a foreign identity): the line added after the initiate is finalised with customer_ssn NULL, not the session\'s: checkVippsPaymentStatus → checkoutPartials(..., skipContactUpdate = true) does not stamp. A later fix is deliberate and turns this red',
			$field($added, 'customer_ssn') === null, $show($field($added, 'customer_ssn')));
		$setLogin(false);
		restore_error_handler();
		printf("     (KA: %d distinct PHP warnings from the legacy booking/inc code and the session Cache, counted, not printed; %d mail(s) reached the recorder: KA0's control, and NOT the approve's, whose notification returns before composing while smtp_server is empty; the service's EmailService recorder was called: %s)\n",
			count($legacyWarnings), count(\App\modules\phpgwapi\services\MailDiskWriter::$captured), implode(',', $emailRecorder->calls) ?: 'never');

		// ---- KP: PATCH / PUT / POST /partials. The PATCH wrote customer_ssn before; the PUT and the POST never did (controls).
		$kpCase = 0;
		foreach ([['session', $ssn], ['session', null], ['secret', $ssn], ['secret', null], ['owner', $ssn]] as [$gate, $stored])
		{
			$setLogin($gate === 'owner');
			$sess = $freshSession();
			$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $gate === 'session' ? $sess : null, 'ssn' => $stored]);
			$sec = $gate === 'secret' ? $a['secret'] : null;
			foreach ([$otherSsn, '', null] as $value)
			{
				$name = 'kp-' . ++$kpCase;
				[$code] = $patch($a['id'], ['customer_ssn' => $value, 'name' => $name], $sec);
				$check('K', 'KP1 PATCH via the ' . $gate . ' naming customer_ssn ' . $show($value) . ' on a line holding ' . $show($stored) . ': 200, the stored ssn is unchanged, the rest of the patch is saved',
					$code === 200 && $field($a['id'], 'customer_ssn') === $stored && $field($a['id'], 'name') === $name, "$code " . $show($field($a['id'], 'customer_ssn')));
			}
			$name = 'kp-' . ++$kpCase;
			[$code] = $patch($a['id'], ['customer_ssn' => $otherSsn], $sec);
			$check('K', 'KP2 PATCH via the ' . $gate . ' whose body is ONLY customer_ssn, on a line holding ' . $show($stored) . ': 200, unchanged', $code === 200 && $field($a['id'], 'customer_ssn') === $stored, "$code " . $show($field($a['id'], 'customer_ssn')));
		}
		$setLogin(false);
		$sess = $freshSession();
		$a = $makeApp(['status' => 'NEWPARTIAL1', 'session' => $sess, 'ssn' => $ssn]);
		[$code] = $putPartial($a['id'], $putBody($a['id'], $sess, ['customer_ssn' => $otherSsn, 'name' => 'put-kp']));
		$check('K', 'KP3 CONTROL PUT naming customer_ssn: 200, the name saved, the stored ssn unchanged (green before this change too: the PUT\'s UPDATE has no such column, so no strip is needed; THIS ROW is the pin, it goes red if a body\'s ssn ever reaches a column there)',
			$code === 200 && $field($a['id'], 'name') === 'put-kp' && $field($a['id'], 'customer_ssn') === $ssn, "$code " . $show($field($a['id'], 'customer_ssn')));
		[$code, $body] = $call($controller, 'createPartial', 'POST', '/bookingfrontend/applications/partials', [
			'customer_ssn' => $otherSsn, 'building_id' => $building, 'activity_id' => $activity, 'name' => 'created with a ssn', 'organizer' => 'x',
			'resources' => [$resOpen], 'dates' => [['from_' => '2099-04-01 10:00:00', 'to_' => '2099-04-01 11:00:00']],
		], [], []);
		$newId = (int)($body['id'] ?? 0);
		$check('K', 'KP4 CONTROL POST /partials naming customer_ssn: 201, the stored ssn is NULL (green before this change too: the INSERT has no such column)',
			$code === 201 && $newId > 0 && $field($newId, 'customer_ssn') === null, "$code " . $show($body));
		$Sessions::$id = $cartSession;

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

		$svc = (string)file_get_contents("$root/src/modules/bookingfrontend/services/applications/ApplicationService.php");
		$ctl = (string)file_get_contents("$root/src/modules/bookingfrontend/controllers/applications/ApplicationController.php");
		// Inside the transaction (begin < guard < commit): a refusal rolls back whatever the transaction has written, so where
		// in it the guard sits is not observable; that it is NOT outside it (after the commit) is
		$fn = (int)strpos($svc, 'public function patchApplication(');
		$begin = strpos($svc, 'beginTransaction()', $fn);
		$guard = strpos($svc, 'assertInCart(', $fn);
		$commit = strpos($svc, '$this->db->commit()', $fn);
		$check('S', 'S the service\'s patchApplication() asks assertInCart() inside its transaction (between begin and commit)',
			$begin !== false && $guard !== false && $commit !== false && $begin < $guard && $guard < $commit);
		$fn = (int)strpos($svc, 'public function savePartialApplication(');
		$begin = strpos($svc, 'beginTransaction()', $fn);
		$guard = strpos($svc, 'assertInCart(', $fn);
		$commit = strpos($svc, '$this->db->commit()', $fn);
		$check('S', 'S the service\'s savePartialApplication() asks assertInCart() inside its transaction (between begin and commit)',
			$begin !== false && $guard !== false && $commit !== false && $begin < $guard && $guard < $commit);
		$fn = (int)strpos($repo, 'public function lockApplicationInCart(');
		$check('S', 'S the repository\'s guard is a locked read: SELECT status ... FOR UPDATE',
			$fn > 0 && preg_match('/SELECT status FROM bb_application WHERE id = :id FOR UPDATE/', substr($repo, $fn, 600)) === 1);
		// «Also overwrite at checkout». The PATCH's strip and the checkout's stamp are judged by what they DO (group K), not by how they
		// are spelled; the PUT needs no strip (KP3). What stays pinned by text is that the allowlist the checkout writes through is whole.
		$check('S', "S the repository's \$allowedFields still names 'customer_ssn' (the checkout stamps the session's through it)",
			preg_match("/'parent_id', 'customer_ssn',/", $repo) === 1);
		$check('S', 'S both controller methods answer NotInCartException with 403',
			substr_count($ctl, "catch (NotInCartException \$e) {\n            return ResponseHelper::sendErrorResponse(['error' => \$e->getMessage()], 403);") === 2);

		printf("\n%d checks, %d failed (scratch database cloned schema-only; %d App\\ files loaded from %s)\n", $total, $fail, count($GLOBALS['loaded']), $root);
		return $fail === 0 ? 0 : 1;
	}
}
