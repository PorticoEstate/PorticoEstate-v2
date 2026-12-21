<?php

/**
 * The building's Banedagbok venue and court links (part of GH issue 1583): every writer of
 * bb_building.banedagbok_venue_unit_id stores NULL for an empty value and refuses what the building form refuses, and
 * a court link applies only while it was made for the building's current venue.
 *
 *   HD_PG_PASS=... php tests/building-banedagbok/run_pg.php
 *
 * What is real: booking_socommon and booking_sobuilding (validate, add, update, read_single), the link repository
 * (App\modules\booking\repositories\BanedagbokCourtLinkRepository), property's generic table import
 * (import_conversion, driven the way property.uiimport drives it: one transaction per file, aborted on the first
 * error) and property's database copy tool (booking_bomigrate::copy_data, with the table definition from
 * Process::sql_to_array as bomigrate::migrate builds it), all from BUILDING_ROOT; App\Database\Db; PostgreSQL: a
 * SCRATCH database (bbv_php_<pid>_<6 hex>) holding bb_building, bb_resource, bb_building_resource, bb_activity,
 * fm_locations and fm_location1 cloned schema-only from the test database (pg_dump -s, read only), with this tree's
 * migrations m20261221_* applied to it, so the CHECKs are the migrations' own; a second scratch database is the copy
 * tool's target. Both are dropped at the end. Nothing of the application's own database is written.
 *
 * Replaced: phpgw::import_class, CreateObject (booking.errorstack only), Db2 and Settings (constructors make them; the
 * paths run here use neither), lang(), _debug_array() (the import's dry run prints its SQL with it: captured), and
 * the copy tool's target connection (a PDO adapter with the four methods copy_data calls; the SQL values are
 * formatted by the real Db::validate_insert).
 *
 * BUILDING_ROOT = the tree under test (default: this one). Point it at an export of the base commit for the base arm.
 * The migrations always come from this tree.
 *
 *   K  controls: the scratch tables have the migrations' CHECKs, and 0 / a blank court written straight to them are
 *      refused (the instrument can fail).
 *   A  add() (as uibuilding::add: validate, then add) with an empty venue stores NULL.
 *   U  update() (as uibuilding::edit: read_single, merge the post, validate, update) with an empty venue, a NULL
 *      read back from the table and whitespace only: NULL.
 *   S  '33848' and ' 33848 ' are stored as 33848.
 *   E  abc, 0, -1, 033848, +33848, 3.5, 1e3, 2147483648: the validation error, and the row is unchanged.
 *   F  every save above: the full row (row_to_json) differs from the one before in the venue only, or not at all.
 *      F0 records what the first edit save after add() changes anyway (NULL text columns become ''), on any tree.
 *   L  links: replace for the current venue, dedupe by case and spacing, entities decoded; refused as a whole for an
 *      own-venue resource, a resource outside the building, a blank or too long court, a bad id.
 *   T  what the court table on the edit form reads: the building's resources with own_venue and active, names decoded.
 *   R  effective links: a court linked to a resource without own venue (shown), to an own-venue resource (inert), to a
 *      resource that left the building (ignored), to a hidden resource (shown: Q3 needs it); per building.
 *   V  a venue change makes the old links inert by construction, through the form, the import and SQL: 0 effective
 *      links after each, the rows are kept (stale), and the same rows apply again when the venue is changed back.
 *   I  the property import: I1 a file without the column leaves it untouched; I2 an empty or #N/A cell stores NULL;
 *      I3 a 0 aborts the whole file; I4 033848 is refused and aborts the file; I5 -1, abc, +33848, 2147483648 abort.
 *      Each has a positive control: the same import writes the column when it is valid.
 *   M  the database copy tool copies the venue as stored: a NULL stays NULL, 33848 stays 33848 (a regression guard).
 *
 * Env: HD_PG_PASS (required) · HD_PG_HOST 127.0.0.1 · HD_PG_PORT 5435 · HD_PG_USER postgres ·
 *      HD_PG_CONTAINER portico_postgres · HD_PG_SOURCE_DB portico_ebe · BUILDING_ROOT · BUILDING_AUTOLOAD.
 * Exit code: 0 all pass, 1 any failure, 3 skipped (no password, no docker, no database).
 */

namespace App\Database
{
	/** Stand-in: socommon's constructor makes one; the paths run here never use it. */
	class Db2
	{
	}
}

namespace App\modules\phpgwapi\services
{
	/** Stand-in: socommon and import_conversion read settings; the paths run here use none of them. */
	final class Settings
	{
		private static ?Settings $instance = null;

		public static function getInstance(): self
		{
			return self::$instance ??= new self();
		}

		public function get($name): array
		{
			return [];
		}
	}
}

namespace
{
	use App\Database\Db;

	/** Stand-in: loads booking.socommon from the tree under test. */
	final class phpgw
	{
		public static string $root = '';

		public static function import_class($name): void
		{
			if ($name === 'booking.socommon')
			{
				require_once self::$root . '/src/modules/booking/inc/class.socommon.inc.php';
			}
		}
	}

	function CreateObject($class, ...$args)
	{
		if ($class === 'booking.errorstack')
		{
			require_once phpgw::$root . '/src/modules/booking/inc/class.errorstack.inc.php';
			return new booking_errorstack($args[0] ?? []);
		}
		throw new RuntimeException("CreateObject($class) is not stubbed");
	}

	function lang($key)
	{
		return $key;
	}

	/** The import's dry run prints its SQL with this; the harness reads it. */
	function _debug_array($value)
	{
		$GLOBALS['bbv_debug'][] = is_string($value) ? $value : print_r($value, true);
	}

	/** The copy tool's target database: the four methods copy_data calls, on a PDO. */
	final class bbv_target_db
	{
		public string $Type = 'postgres';
		private array $rows = [];

		public function __construct(private PDO $pdo)
		{
		}

		public function query($sql)
		{
			$st = $this->pdo->query($sql);
			$this->rows = $st->columnCount() > 0 ? $st->fetchAll(PDO::FETCH_ASSOC) : [];
			return true;
		}

		public function next_record()
		{
			$this->record = array_shift($this->rows);
			return $this->record !== null;
		}

		public ?array $record = null;

		public function f($name)
		{
			return $this->record[$name] ?? null;
		}

		public function validate_insert($values)
		{
			return Db::getInstance()->validate_insert($values);
		}
	}

	$here = dirname(__DIR__, 2);
	$root = rtrim(getenv('BUILDING_ROOT') ?: $here, '/');
	$autoload = getenv('BUILDING_AUTOLOAD') ?: "$here/vendor/autoload.php";
	$pass = getenv('HD_PG_PASS');
	$host = getenv('HD_PG_HOST') ?: '127.0.0.1';
	$port = getenv('HD_PG_PORT') ?: '5435';
	$user = getenv('HD_PG_USER') ?: 'postgres';
	$container = getenv('HD_PG_CONTAINER') ?: 'portico_postgres';
	$sourceDb = getenv('HD_PG_SOURCE_DB') ?: 'portico_ebe';

	if ($pass === false || $pass === '')
	{
		echo "Building venue harness: SKIPPED (set HD_PG_PASS; it needs a real Postgres with CREATEDB and docker)\n";
		exit(3);
	}

	require $autoload;
	// The legacy classes raise warnings outside the application (undefined keys in their field lists), which the
	// application does not show; they are counted, not printed. Errors are not swallowed.
	$suppressed = 0;
	set_error_handler(static function (int $no) use (&$suppressed): bool {
		if (($no & (E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE | E_USER_DEPRECATED)) === 0)
		{
			return false;
		}
		$suppressed++;
		return true;
	});
	// App\ classes come from the tree under test, except the migration framework, which runs this tree's migrations.
	spl_autoload_register(static function (string $class) use ($root, $here): void {
		if (strncmp($class, 'App\\', 4) !== 0)
		{
			return;
		}
		$relative = str_replace('\\', '/', substr($class, 4)) . '.php';
		$base = str_starts_with($class, 'App\\modules\\phpgwapi\\services\\Migration\\') ? $here : $root;
		$file = "$base/src/$relative";
		if (!is_file($file))
		{
			throw new RuntimeException("$class is not in the tree under test ($file)");
		}
		require $file;
	}, true, true);
	phpgw::$root = $root;

	$tag = getmypid() . '_' . bin2hex(random_bytes(3));
	$scratch = "bbv_php_$tag";
	$target = "bbv_copy_$tag";
	$dsnFor = static fn(string $db): string => "pgsql:host=$host;port=$port;dbname=$db";
	$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];

	try
	{
		$admin = new PDO($dsnFor('postgres'), $user, $pass, $opts);
		$admin->exec("CREATE DATABASE \"$scratch\" TEMPLATE template0");
		$admin->exec("CREATE DATABASE \"$target\" TEMPLATE template0");
	}
	catch (Throwable $e)
	{
		echo 'Building venue harness: SKIPPED (cannot create a scratch database: ' . $e->getMessage() . ")\n";
		exit(3);
	}

	$exit = 1;
	$peer = null;
	$targetPdo = null;
	try
	{
		// Foreign keys to tables that are not cloned are refused by psql and skipped; the tables and CHECKs are made.
		$tables = '-t bb_building -t seq_bb_building -t bb_resource -t seq_bb_resource -t bb_building_resource'
			. ' -t bb_activity -t seq_bb_activity -t fm_locations -t seq_fm_locations -t fm_location1';
		$out = '';
		foreach ([$scratch, $target] as $db)
		{
			$cmd = sprintf('docker exec %s sh -c %s 2>&1', escapeshellarg($container),
				escapeshellarg("pg_dump -U $user -s $tables $sourceDb | psql -q -U $user -d $db"));
			$out .= (string)shell_exec($cmd);
		}
		if (preg_match('/no such container|Cannot connect|database ".*" does not exist/i', $out) === 1)
		{
			echo 'Building venue harness: SKIPPED (cannot clone the schema: ' . substr($out, 0, 200) . ")\n";
			$exit = 3;
		}
		else
		{
			$db = Db::getInstance($dsnFor($scratch), $user, $pass, $opts);
			// The copy tool's table definition (SchemaProcPgsql::_GetColumns) opens its own connection from this config.
			$db->set_config(['db_type' => 'postgres', 'db_host' => $host, 'db_port' => $port, 'db_name' => $scratch, 'db_user' => $user, 'db_pass' => $pass]);
			$peer = new PDO($dsnFor($scratch), $user, $pass, $opts);
			$targetPdo = new PDO($dsnFor($target), $user, $pass, $opts);
			bbv_migrate($here, $db, $targetPdo);
			echo "Tree under test: $root\n";
			$exit = bbv_run($root, $peer, $targetPdo);
			echo "(legacy warnings and notices counted, not shown: $suppressed)\n";
		}
	}
	catch (Throwable $e)
	{
		echo 'Building venue harness: ERROR ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
		$exit = 1;
	}
	finally
	{
		$peer = null;
		$targetPdo = null;
		foreach ([$scratch, $target] as $db)
		{
			try
			{
				$admin->exec("DROP DATABASE IF EXISTS \"$db\" WITH (FORCE)");
			}
			catch (Throwable $e)
			{
				echo "WARNING: could not drop $db: " . $e->getMessage() . "\n";
			}
		}
	}
	exit($exit);

	// ==================================================================================================================
	/** This tree's two migrations, run on the scratch database as the migration runner runs them (one transaction each). */
	function bbv_migrate(string $here, Db $db, PDO $targetPdo): void
	{
		$schemaProc = new \App\modules\phpgwapi\services\SchemaProc\SchemaProc('postgres');
		$schemaProc->m_odb = $db;
		foreach (['m20261221_add_banedagbok_venue_unit_id_to_bb_building.php', 'm20261221_create_bb_building_banedagbok_court.php'] as $file)
		{
			$migration = require "$here/src/modules/booking/migrations/$file";
			$migration->setDependencies($db, $schemaProc);
			$db->transaction_begin();
			$migration->up();
			$db->transaction_commit();
		}
		// The copy tool's target gets the column too, as bomigrate::migrate creates it from the source's definition.
		$targetPdo->exec('ALTER TABLE bb_building ADD COLUMN IF NOT EXISTS banedagbok_venue_unit_id integer');
	}

	function bbv_run(string $root, PDO $peer, PDO $targetPdo): int
	{
		require_once "$root/src/modules/booking/inc/class.sobuilding.inc.php";
		$so = new booking_sobuilding();
		$failures = 0;
		$check = static function (string $id, string $what, bool $ok, string $detail = '') use (&$failures): void {
			echo ($ok ? 'PASS ' : 'FAIL ') . "$id  $what" . ($ok || $detail === '' ? '' : "  — $detail") . "\n";
			$failures += $ok ? 0 : 1;
		};
		$snap = static function (int $id) use ($peer): array {
			return json_decode((string)$peer->query("SELECT row_to_json(b)::text FROM bb_building b WHERE id = $id")->fetchColumn(), true) ?? [];
		};
		$venue = static function (int $id) use ($peer) {
			$v = $peer->query("SELECT banedagbok_venue_unit_id FROM bb_building WHERE id = $id")->fetchColumn();
			return $v === null ? null : (int)$v;
		};
		/** The keys whose values differ between two full rows. */
		$changed = static function (array $before, array $after): array {
			$keys = [];
			foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key)
			{
				if (($before[$key] ?? null) !== ($after[$key] ?? null))
				{
					$keys[] = $key;
				}
			}
			return $keys;
		};
		$activity = (int)$peer->query("INSERT INTO bb_activity (name, description) VALUES ('venue harness', '') RETURNING id")->fetchColumn();
		$newBuilding = static function (string $name, ?int $venueId = null) use ($peer, $activity): int {
			$st = $peer->prepare('INSERT INTO bb_building (name, homepage, phone, activity_id, banedagbok_venue_unit_id) VALUES (?, ?, ?, ?, ?) RETURNING id');
			$st->execute([$name, 'https://example.invalid', '', $activity, $venueId]);
			return (int)$st->fetchColumn();
		};
		$newResource = static function (string $name, array $buildings, ?int $venueId = null, int $hidden = 0) use ($peer): int {
			$st = $peer->prepare('INSERT INTO bb_resource (name, active, hidden_in_frontend, banedagbok_venue_unit_id) VALUES (?, 1, ?, ?) RETURNING id');
			$st->execute([$name, $hidden, $venueId]);
			$id = (int)$st->fetchColumn();
			foreach ($buildings as $building)
			{
				$peer->exec("INSERT INTO bb_building_resource (building_id, resource_id) VALUES ($building, $id)");
			}
			return $id;
		};
		// uibuilding::add: extract_values gives the post, validate() runs preValidate and the checks, add() if no errors.
		$formAdd = static function (array $post) use ($so): array {
			$entity = $post;
			$errors = $so->validate($entity);
			if ($errors)
			{
				return ['errors' => $errors, 'id' => null];
			}
			$receipt = $so->add($entity);
			return ['errors' => [], 'id' => (int)$receipt['id']];
		};
		// uibuilding::edit: read_single, merge the post onto it, validate (which runs preValidate on it), then
		// bo->update, whose authorize_write passes on the table's columns only (socommon::get_columns: no joins) for
		// an admin, who may write every column.
		$formEdit = static function (int $id, array $post) use ($so): array {
			$entity = array_merge($so->read_single($id), $post);
			$errors = $so->validate($entity);
			if (!$errors)
			{
				$so->update(array_intersect_key($entity, array_flip($so->get_columns())));
			}
			return $errors;
		};

		// ---- K: the instrument can fail
		$def = $peer->query("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'bb_building_banedagbok_venue_unit_id_check'")->fetchColumn();
		$check('K1', 'the scratch bb_building has bb_building_banedagbok_venue_unit_id_check (> 0)', is_string($def) && str_contains($def, '> 0'), (string)$def);
		$k = $newBuilding('venue harness K');
		$refused = static function (string $sql) use ($peer): string {
			try
			{
				$peer->exec($sql);
				return 'stored';
			}
			catch (PDOException $e)
			{
				return (string)$e->getCode();
			}
		};
		$check('K2', '0 written straight to bb_building is refused by the CHECK', ($r = $refused("UPDATE bb_building SET banedagbok_venue_unit_id = 0 WHERE id = $k")) === '23514', $r);
		$kr = $newResource('venue harness K resource', [$k]);
		$check('K3', 'a link with venue 0 is refused by the CHECK', ($r = $refused("INSERT INTO bb_building_banedagbok_court VALUES ($k, 0, 'Bane 1', $kr)")) === '23514', $r);
		$check('K4', 'a link with a blank court is refused by the CHECK', ($r = $refused("INSERT INTO bb_building_banedagbok_court VALUES ($k, 33848, '  ', $kr)")) === '23514', $r);
		$check('K5', 'a link to a missing resource is refused by the foreign key', ($r = $refused("INSERT INTO bb_building_banedagbok_court VALUES ($k, 33848, 'Bane 1', 2147483000)")) === '23503', $r);

		// ---- A: add() with an empty venue
		$added = $formAdd(['name' => 'venue harness A', 'homepage' => 'https://example.invalid', 'activity_id' => $activity, 'phone' => '', 'active' => '1', 'banedagbok_venue_unit_id' => '']);
		$check('A1', "add with an empty venue stores NULL", $added['id'] !== null && $venue($added['id']) === null, json_encode($added));
		$id = (int)$added['id'];

		// ---- U / S / E, each with the full-row snapshot (F)
		$save = static function (string $arm, string $what, array $post, ?int $expect, bool $expectError) use ($id, $formEdit, $snap, $venue, $changed, $check): void {
			$before = $snap($id);
			$errors = $formEdit($id, $post);
			$after = $snap($id);
			$hasError = isset($errors['banedagbok_venue_unit_id']);
			$ok = $expectError ? $hasError : ($errors === [] && $venue($id) === $expect);
			$check($arm, $what, $ok, 'errors=' . json_encode($errors) . ' stored=' . var_export($venue($id), true));
			$diff = $changed($before, $after);
			$allowed = $expectError ? [] : ['banedagbok_venue_unit_id'];
			$check("F-$arm", 'the full row differs in ' . ($expectError ? 'nothing' : 'the venue at most'), array_diff($diff, $allowed) === [], 'changed: ' . implode(',', $diff));
		};
		// F0: the first edit save of a row that add() made also turns its NULL text columns into '' (and
		// description_json into '""'): socommon::update casts every value to a trimmed string. That is the existing
		// save path, on base as on this branch; it is recorded here, and the F checks below start after it.
		$before = $snap($id);
		$errors = $formEdit($id, ['name' => 'venue harness A']);
		$diff = $changed($before, $snap($id));
		echo 'INFO F0  the first edit save after add() changed: ' . implode(',', $diff) . "\n";
		$check('F0', 'the first edit save (venue not posted) leaves the venue NULL', $errors === [] && !in_array('banedagbok_venue_unit_id', $diff, true) && $venue($id) === null, 'changed: ' . implode(',', $diff));
		$save('S1', "'33848' is stored", ['banedagbok_venue_unit_id' => '33848'], 33848, false);
		$save('U1', "an emptied venue stores NULL", ['banedagbok_venue_unit_id' => ''], null, false);
		$save('S2', "' 33848 ' is stored trimmed", ['banedagbok_venue_unit_id' => ' 33848 '], 33848, false);
		$save('U2', "whitespace only stores NULL", ['banedagbok_venue_unit_id' => " \t "], null, false);
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 33848 WHERE id = $id");
		$save('U3', "a save without the field keeps the stored venue", ['name' => 'venue harness A'], 33848, false);
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = NULL WHERE id = $id");
		$save('U4', "a NULL read back from the table stays NULL (no post of the field)", ['name' => 'venue harness A'], null, false);
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 33848 WHERE id = $id");
		foreach (['abc', '0', '-1', '033848', '+33848', '3.5', '1e3', '2147483648'] as $n => $bad)
		{
			$save('E' . ($n + 1), "'$bad' is refused with the validation error and the row is unchanged", ['banedagbok_venue_unit_id' => $bad], null, true);
		}
		$check('E9', 'the venue stored before the refusals is still 33848', $venue($id) === 33848, var_export($venue($id), true));
		$save('S3', '2147483647 (the int4 maximum) is stored', ['banedagbok_venue_unit_id' => '2147483647'], 2147483647, false);

		// ---- L / R / V need the link repository
		$repoClass = 'App\\modules\\booking\\repositories\\BanedagbokCourtLinkRepository';
		try
		{
			$hasRepo = class_exists($repoClass);
		}
		catch (Throwable $e)
		{
			$hasRepo = false;
		}
		$check('L0', 'the tree under test has the court link repository', $hasRepo, 'absent: no link save, no effective links');

		// Fixture: building X (venue 33848) with r1 (no venue), r2 (own venue), r3 (no venue), r4 (hidden), r6 (also in Y);
		// r5 is in building Y only.
		$x = $newBuilding('venue harness X', 33848);
		$y = $newBuilding('venue harness Y', 33848);
		$r1 = $newResource('X r1', [$x]);
		$r2 = $newResource('X r2 own venue', [$x], 40000);
		$r3 = $newResource('X r3', [$x]);
		$r4 = $newResource('X r4 hidden', [$x], null, 1);
		$r5 = $newResource('Y r5', [$y]);
		$r6 = $newResource('X+Y r6', [$x, $y]);
		$rows = static function (int $building) use ($peer): array {
			return $peer->query("SELECT venue_unit_id || '|' || court_name || '|' || resource_id FROM bb_building_banedagbok_court WHERE building_id = $building ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
		};

		if ($hasRepo)
		{
			$repo = new $repoClass();
			$effective = static fn(int $b): array => $repo->effectiveLinks($b);

			// L: replace + dedupe + normalise
			$prepared = $repo->prepareLinks($x, [
				['court' => 'Bane 1', 'resource_ids' => [(string)$r1]],
				['court' => '  bane   1 ', 'resource_ids' => [(string)$r1, (string)$r3]],
				['court' => 'Bane 2', 'resource_ids' => []],
				['court' => 'Hall &amp; Mini', 'resource_ids' => [(string)$r3]],
			]);
			$repo->replaceForVenue($x, 33848, $prepared ?? []);
			$check('L1', 'replace stores one spelling per court (dedupe by case and spacing), entities decoded, a court without resources gives no row',
				$rows($x) === ["33848|Bane 1|$r1", "33848|Bane 1|$r3", "33848|Hall & Mini|$r3"], implode(' ; ', $rows($x)));
			$repo->replaceForVenue($x, 33848, $repo->prepareLinks($x, [['court' => 'Bane 3', 'resource_ids' => [(string)$r1]]]));
			$check('L2', 'a second replace for the same venue replaces the set', $rows($x) === ["33848|Bane 3|$r1"], implode(' ; ', $rows($x)));
			$peer->exec("INSERT INTO bb_building_banedagbok_court VALUES ($x, 11111, 'Gammel bane', $r1)");
			$repo->replaceForVenue($x, 33848, $repo->prepareLinks($x, [['court' => 'Bane 3', 'resource_ids' => [(string)$r3]]]));
			$check('L3', 'a replace keeps the rows made for another venue', $rows($x) === ["11111|Gammel bane|$r1", "33848|Bane 3|$r3"], implode(' ; ', $rows($x)));
			$peer->exec("DELETE FROM bb_building_banedagbok_court WHERE building_id = $x AND venue_unit_id = 11111");

			$before = $rows($x);
			$refusals = [
				'an own-venue resource' => [['court' => 'Bane 1', 'resource_ids' => [(string)$r2]]],
				'a resource outside the building' => [['court' => 'Bane 1', 'resource_ids' => [(string)$r5]]],
				'a blank court' => [['court' => '   ', 'resource_ids' => [(string)$r1]]],
				'a court of 201 characters' => [['court' => str_repeat('å', 201), 'resource_ids' => [(string)$r1]]],
				'a resource id that is not a number' => [['court' => 'Bane 1', 'resource_ids' => ['abc']]],
				'a resource id 0' => [['court' => 'Bane 1', 'resource_ids' => ['0']]],
				'a court that is not text' => [['court' => ['x'], 'resource_ids' => [(string)$r1]]],
				'one bad resource among good ones' => [['court' => 'Bane 1', 'resource_ids' => [(string)$r1]], ['court' => 'Bane 2', 'resource_ids' => [(string)$r2]]],
			];
			$n = 0;
			foreach ($refusals as $what => $courts)
			{
				$n++;
				$result = $repo->prepareLinks($x, $courts);
				$check("L4.$n", "refused as a whole: $what", $result === null, json_encode($result));
			}
			$check('L5', 'nothing was written by the refusals', $rows($x) === $before, implode(' ; ', $rows($x)));
			$check('L6', 'a court of exactly 200 characters is accepted (the boundary control)',
				$repo->prepareLinks($x, [['court' => str_repeat('å', 200), 'resource_ids' => [(string)$r1]]]) !== null);
			// What the edit form really posts: the court through the legacy sanitiser, which encodes «(» twice.
			require_once "$root/src/helpers/Sanitizer.php";
			$posted = Sanitizer::clean_value('Hall (Mini) ; «A» & "B"', 'string');
			$prepared = $repo->prepareLinks($x, [['court' => $posted, 'resource_ids' => [(string)$r1]]]);
			$check('L7', 'a court as the form sanitiser posts it is stored as typed, with no entity left',
				($prepared[0]['court'] ?? null) === 'Hall (Mini) ; «A» & "B"', 'posted ' . $posted . ' -> ' . json_encode($prepared));

			$posted = Sanitizer::clean_value("O'Hall = 1 -- 2", 'string');
			$prepared = $repo->prepareLinks($x, [['court' => $posted, 'resource_ids' => [(string)$r1]]]);
			$check('L8', 'a court with «--» is stored as typed, not with minus signs',
				($prepared[0]['court'] ?? null) === "O'Hall = 1 -- 2", 'posted ' . $posted . ' -> ' . json_encode($prepared));

			// T: what the court table on the edit form reads
			$check('T0', 'the repository lists the building\'s resources', method_exists($repo, 'buildingResources'), 'absent');
			if (method_exists($repo, 'buildingResources'))
			{
				$peer->exec("UPDATE bb_resource SET active = 0 WHERE id = $r4");
				$peer->exec("UPDATE bb_resource SET name = 'X r3 &amp;#40;1. etg.&amp;#41;' WHERE id = $r3");
				$resources = array_column($repo->buildingResources($x), null, 'id');
				$check('T1', "buildingResources lists X's resources, inactive ones too, and no other building's",
					array_diff([$r1, $r2, $r3, $r4, $r6], array_keys($resources)) === [] && !isset($resources[$r5]), json_encode($resources));
				$check('T2', 'only the resource with a venue of its own is marked own_venue, only the inactive one inactive',
					array_keys(array_filter($resources, static fn(array $r): bool => $r['own_venue'])) === [$r2]
					&& array_keys(array_filter($resources, static fn(array $r): bool => !$r['active'])) === [$r4], json_encode($resources));
				$check('T3', 'a resource name is given as typed, with no entity left, by buildingResources and by allLinks',
					$resources[$r3]['name'] === 'X r3 (1. etg.)' && ($repo->allLinks($x)[0]['resource_name'] ?? null) === 'X r3 (1. etg.)',
					json_encode([$resources[$r3], $repo->allLinks($x)]));
				$peer->exec("UPDATE bb_resource SET active = 1 WHERE id = $r4");
			}

			// R: effective links (A5): C1 -> r1 shown; C2 -> r2 own venue (inert); C3 -> r3 which leaves X; C4 -> hidden r4 shown
			$peer->exec("DELETE FROM bb_building_banedagbok_court WHERE building_id IN ($x, $y)");
			$peer->exec("INSERT INTO bb_building_banedagbok_court VALUES ($x, 33848, 'C1', $r1), ($x, 33848, 'C2', $r2), ($x, 33848, 'C3', $r3), ($x, 33848, 'C4', $r4), ($x, 33848, 'C6', $r6)");
			$check('R0', 'control: while r3 is in X, its link is effective', in_array(['court' => 'C3', 'resource_ids' => [$r3]], $effective($x), true), json_encode($effective($x)));
			$peer->exec("DELETE FROM bb_building_resource WHERE building_id = $x AND resource_id = $r3");
			$expected = [['court' => 'C1', 'resource_ids' => [$r1]], ['court' => 'C4', 'resource_ids' => [$r4]], ['court' => 'C6', 'resource_ids' => [$r6]]];
			$check('R1', 'effective links: C1 (no own venue) and C4 (hidden) are listed; C2 (own venue) and C3 (left the building) are not', $effective($x) === $expected, json_encode($effective($x)));
			$check('R2', "a resource in two buildings (r6) linked in X is absent from Y's links", $effective($y) === [], json_encode($effective($y)));
			$all = $repo->allLinks($x);
			$byCourt = array_column($all, null, 'court_name');
			$check('R3', 'allLinks lists every row with why it does not apply',
				count($all) === 5 && $byCourt['C1']['effective'] && !$byCourt['C2']['effective'] && $byCourt['C2']['resource_own_venue']
				&& !$byCourt['C3']['resource_in_building'] && $byCourt['C4']['effective'] && !$byCourt['C1']['stale'], json_encode($all));

			// V: a venue change makes the links inert by construction (form, import, SQL), and changing back revives them
			$v0 = count($effective($x));
			$check('V0', 'control: X has effective links before the venue changes', $v0 === 3, (string)$v0);
			$errors = $formEdit($x, ['banedagbok_venue_unit_id' => '44444']);
			$check('V1', 'after a venue change through the form: 0 effective links', $errors === [] && $effective($x) === [], 'errors=' . json_encode($errors) . ' links=' . json_encode($effective($x)));
			$stale = array_filter($repo->allLinks($x), static fn(array $l): bool => $l['stale']);
			$check('V2', 'the rows are kept, marked stale (made for an earlier venue)', count($stale) === 5 && count($rows($x)) === 5, count($stale) . ' stale of ' . count($rows($x)));
			$formEdit($x, ['banedagbok_venue_unit_id' => '33848']);
			$check('V3', 'changed back to the venue they were made for, the same links apply again', count($effective($x)) === 3, json_encode($effective($x)));
			$formEdit($x, ['banedagbok_venue_unit_id' => '']);
			$check('V4', 'after emptying the venue through the form: 0 effective links', $effective($x) === [], json_encode($effective($x)));
			$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 33848 WHERE id = $x");
			$check('V5', 'control: back on 33848 by SQL, the links apply again', count($effective($x)) === 3);
			$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 55555 WHERE id = $x");
			$check('V6', 'after a venue change by SQL: 0 effective links', $effective($x) === [], json_encode($effective($x)));
			$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 33848 WHERE id = $x");
		}

		// ---- I: the property import, the way property.uiimport runs a file
		require_once "$root/src/modules/property/inc/import/import_update_generic.php";
		$import = static function (array $fields, array $lines, bool $dryRun = false) use ($peer): array {
			$GLOBALS['bbv_debug'] = [];
			$db = Db::getInstance();
			$conversion = new import_conversion(0, $dryRun);
			$conversion->set_table('bb_building');
			$conversion->set_metadata($db->metadata('bb_building'));
			$conversion->fields = $fields;
			$db->transaction_begin();
			foreach ($lines as $data)
			{
				try
				{
					$conversion->add($data);
				}
				catch (Exception $e)
				{
					$db->transaction_abort();
					return ['ok' => false, 'error' => preg_replace('/\s+/', ' ', substr($e->getMessage(), 0, 160)), 'sql' => $GLOBALS['bbv_debug']];
				}
			}
			if ($dryRun)
			{
				$db->transaction_abort();
			}
			else
			{
				$conversion->update_sequence();
				$db->transaction_commit();
			}
			return ['ok' => true, 'error' => '', 'sql' => $GLOBALS['bbv_debug']];
		};
		$ia = $newBuilding('venue harness IA', 33848);
		$ib = $newBuilding('venue harness IB', 33848);
		$importArm = static function (string $arm, string $what, array $fields, array $lines, array $expectVenues, bool $expectOk, array $allowedChanges)
			use ($import, $snap, $venue, $changed, $check, $ia, $ib): void {
			$before = [$ia => $snap($ia), $ib => $snap($ib)];
			$result = $import($fields, $lines);
			$stored = [$ia => $venue($ia), $ib => $venue($ib)];
			$ok = $result['ok'] === $expectOk;
			foreach ($expectVenues as $bid => $v)
			{
				$ok = $ok && $stored[$bid] === $v;
			}
			$check($arm, $what, $ok, 'import ' . ($result['ok'] ? 'committed' : 'aborted: ' . $result['error']) . ' stored=' . json_encode($stored));
			foreach ([$ia, $ib] as $bid)
			{
				$diff = $changed($before[$bid], $snap($bid));
				$allowed = $allowedChanges[$bid] ?? [];
				$check("F-$arm.$bid", 'the full row differs in ' . ($allowed ? implode(',', $allowed) . ' at most' : 'nothing'), array_diff($diff, $allowed) === [], 'changed: ' . implode(',', $diff));
			}
		};

		// I1: a file without the column leaves it untouched; the dry run shows the UPDATE does not name it
		$dry = $import(['id', 'name'], [[(string)$ia, 'venue harness IA renamed']], true);
		$sql = implode("\n", $dry['sql']);
		$check('I1a', "the dry run's UPDATE for a file without the column does not name banedagbok_venue_unit_id",
			$dry['ok'] && str_contains($sql, 'UPDATE bb_building SET') && !str_contains($sql, 'banedagbok_venue_unit_id'), $sql);
		$importArm('I1', 'a file without the column: the venue stays 33848', ['id', 'name'], [[(string)$ia, 'venue harness IA renamed']], [$ia => 33848], true, [$ia => ['name']]);
		$importArm('I1c', 'control: the same import with the column writes it', ['id', 'banedagbok_venue_unit_id'], [[(string)$ia, '44444']], [$ia => 44444], true, [$ia => ['banedagbok_venue_unit_id']]);
		// I2: empty or #N/A -> NULL
		$importArm('I2a', 'an empty cell stores NULL', ['id', 'banedagbok_venue_unit_id'], [[(string)$ia, '']], [$ia => null], true, [$ia => ['banedagbok_venue_unit_id']]);
		$importArm('I2c', 'control: a valid cell stores the value', ['id', 'banedagbok_venue_unit_id'], [[(string)$ia, ' 33848 ']], [$ia => 33848], true, [$ia => ['banedagbok_venue_unit_id']]);
		$importArm('I2b', 'a #N/A cell stores NULL', ['id', 'banedagbok_venue_unit_id'], [[(string)$ia, '#N/A']], [$ia => null], true, [$ia => ['banedagbok_venue_unit_id']]);
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 33848 WHERE id IN ($ia, $ib)");
		// I3: 0 aborts the whole file (both rows unchanged), with the valid-file control
		$importArm('I3', "a 0 on the second row aborts the whole file: the first row's change is rolled back", ['id', 'name', 'banedagbok_venue_unit_id'],
			[[(string)$ia, 'venue harness IA I3', '44444'], [(string)$ib, 'venue harness IB I3', '0']], [$ia => 33848, $ib => 33848], false, []);
		$importArm('I3c', 'control: the same file with a valid second row commits both', ['id', 'name', 'banedagbok_venue_unit_id'],
			[[(string)$ia, 'venue harness IA I3', '44444'], [(string)$ib, 'venue harness IB I3', '55555']], [$ia => 44444, $ib => 55555], true,
			[$ia => ['name', 'banedagbok_venue_unit_id'], $ib => ['name', 'banedagbok_venue_unit_id']]);
		// I4: 033848 is refused (the building form's rule) and aborts the file. The row starts at 44444, so a 033848
		// stored as 33848 (what PostgreSQL does with it) shows as a change.
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 33848 WHERE id = $ib");
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 44444 WHERE id = $ia");
		$importArm('I4', "'033848' is refused and aborts the file", ['id', 'banedagbok_venue_unit_id'], [[(string)$ia, '033848']], [$ia => 44444], false, []);
		$importArm('I4c', "control: '33848' is stored", ['id', 'banedagbok_venue_unit_id'], [[(string)$ia, '33848']], [$ia => 33848], true, [$ia => ['banedagbok_venue_unit_id']]);
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 44444 WHERE id = $ia");
		foreach (['-1', 'abc', '+33848', '2147483648', '3.5'] as $n => $bad)
		{
			$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 44444 WHERE id = $ia");
			$importArm('I5.' . ($n + 1), "'$bad' aborts the file", ['id', 'banedagbok_venue_unit_id'], [[(string)$ia, $bad]], [$ia => 44444], false, []);
		}
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 33848 WHERE id = $ia");

		// V7: a venue change through the import makes the links inert too
		if ($hasRepo)
		{
			$check('V7c', 'control: X has effective links before the import', count($effective($x)) === 3, json_encode($effective($x)));
			$result = $import(['id', 'banedagbok_venue_unit_id'], [[(string)$x, '66666']]);
			$check('V7', 'after a venue change through the import: 0 effective links', $result['ok'] && $effective($x) === [], json_encode($result) . ' ' . json_encode($effective($x)));
			$result = $import(['id', 'banedagbok_venue_unit_id'], [[(string)$x, '']]);
			$check('V8', 'after emptying the venue through the import: 0 effective links', $result['ok'] && $effective($x) === [], json_encode($effective($x)));
		}

		// ---- M: property's database copy tool copies the venue as stored
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = 33848 WHERE id = $ia");
		$peer->exec("UPDATE bb_building SET banedagbok_venue_unit_id = NULL WHERE id = $ib");
		require_once "$root/src/modules/property/inc/class.bomigrate.inc.php";
		$process = (new ReflectionClass(\App\modules\phpgwapi\services\setup\Process::class))->newInstanceWithoutConstructor();
		(new ReflectionProperty($process, 'db'))->setValue($process, Db::getInstance());
		$tableinfo = $process->sql_to_array('bb_building');
		$fd = null;
		eval('$fd = array(' . str_replace("\t", '', $tableinfo[0]) . ');');
		$migrate = (new ReflectionClass('property_bomigrate'))->newInstanceWithoutConstructor();
		$migrate->oProc = (object)['m_odb' => new bbv_target_db($targetPdo)];
		Db::getInstance()->fetchmode = 'ASSOC';
		$migrate->copy_data(['bb_building' => ['fd' => $fd, 'pk' => $tableinfo[1]]]);
		$copied = static function (int $id) use ($targetPdo) {
			$v = $targetPdo->query("SELECT banedagbok_venue_unit_id FROM bb_building WHERE id = $id")->fetchColumn();
			return $v === null ? null : ($v === false ? 'missing' : (int)$v);
		};
		$sourceCount = (int)$peer->query('SELECT count(*) FROM bb_building')->fetchColumn();
		$targetCount = (int)$targetPdo->query('SELECT count(*) FROM bb_building')->fetchColumn();
		$check('M0', 'control: the copy tool copied every bb_building row', $sourceCount > 0 && $sourceCount === $targetCount, "$sourceCount source, $targetCount target");
		$check('M1', 'a venue 33848 is copied as 33848', $copied($ia) === 33848, var_export($copied($ia), true));
		$check('M2', 'a NULL venue is copied as NULL', $copied($ib) === null, var_export($copied($ib), true));
		$check('M3', 'the definition the copy tool builds lists the column as a nullable int', isset($fd['banedagbok_venue_unit_id']) && !empty($fd['banedagbok_venue_unit_id']['nullable']), json_encode($fd['banedagbok_venue_unit_id'] ?? null));

		echo $failures === 0 ? "ALL PASS\n" : "$failures FAILED\n";
		return $failures === 0 ? 0 : 1;
	}
}
