<?php

/**
 * A resource's Banedagbok court name is stored as typed, and an empty one as NULL, by update() as well as add()
 * (part of GH issue 1583).
 *
 *   HD_PG_PASS=... php tests/resource-court-name/run_pg.php
 *
 * Why: socommon::update() turns every value into a trimmed string before it is marshalled, so the NULL that
 * soresource::preValidate() sets for an empty court was written as '', which bb_resource_banedagbok_court_name_check
 * refuses: every admin save of a resource without a court failed. soresource::marshal_field_value() writes NULL for
 * an empty court; this harness holds it to that. And the form's sanitiser encodes «(», «)», «;», «=» and «--» twice,
 * so a single decode stored «Hall &#40;Mini&#41;», which matches no court of Banedagboka's.
 *
 * What is real: booking_socommon (add, update, get_table_values, the marshalling) and booking_soresource (its
 * constructor's field list, preValidate, doValidate, marshal_field_value) and Sanitizer from COURT_ROOT,
 * App\Database\Db, and PostgreSQL: a
 * SCRATCH database (court_php_<pid>_<6 hex>) holding bb_resource and seq_bb_resource cloned schema-only from the test
 * database (pg_dump -s, read only), so the CHECK is the migration's own; dropped at the end. Nothing of the
 * application's own database is written.
 *
 * Replaced: phpgw::import_class (loads booking.socommon from COURT_ROOT; the other imports are not used by add() and
 * update()), Db2 and Settings (socommon's constructor makes them; add() and update() use neither, and a real Db2 opens
 * the application's own database), and lang().
 *
 *   K  control: the scratch table has the CHECK, and '' written straight to it is refused (the instrument can fail).
 *   A  add() with an empty court stores NULL (add() never cast to a string: a control that passes on both trees).
 *   U  update() of a resource with an empty court stores NULL and throws nothing: the form's '' after preValidate,
 *      a NULL read back from the table (no preValidate), and whitespace only.
 *   S  update() with a court stores it, collapsed and trimmed; clearing it again stores NULL.
 *   V  the other nullable column with a CHECK on bb_resource, banedagbok_venue_unit_id, stays NULL through update():
 *      its type is int, which marshals '' as NULL (a control that passes on both trees).
 *   M  marshal_field_value(): NULL for an empty court only; every other field (name '') as before.
 *   N  a court posted through the real Sanitizer::clean_value is stored as typed, with every other column of the row
 *      (row_to_json) unchanged; an ordinary name and an empty one are controls that pass on both trees.
 *   L  the 200 characters are counted after decoding, and 201 are refused.
 *   R  a court stored with entities by the old rule is stored as typed by the next save of the unchanged form.
 *
 * Env: HD_PG_PASS (required) · HD_PG_HOST 127.0.0.1 · HD_PG_PORT 5435 · HD_PG_USER postgres ·
 *      HD_PG_CONTAINER portico_postgres · HD_PG_SOURCE_DB portico_ebe · COURT_ROOT = tree holding src/ (default: this
 *      repo) · COURT_AUTOLOAD = composer's vendor/autoload.php (default: this repo's).
 * Exit code: 0 all pass, 1 any failure, 3 skipped (no password, no docker, no database).
 */

namespace App\Database
{
	/** Stand-in: socommon's constructor makes one; add() and update() never use it. */
	class Db2
	{
	}
}

namespace App\modules\phpgwapi\services
{
	/** Stand-in: socommon's constructor reads three settings; add() and update() use none of them. */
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

	function lang($key)
	{
		return $key;
	}

	$here = dirname(__DIR__, 2);
	$root = rtrim(getenv('COURT_ROOT') ?: $here, '/');
	$autoload = getenv('COURT_AUTOLOAD') ?: "$here/vendor/autoload.php";
	$pass = getenv('HD_PG_PASS');
	$host = getenv('HD_PG_HOST') ?: '127.0.0.1';
	$port = getenv('HD_PG_PORT') ?: '5435';
	$user = getenv('HD_PG_USER') ?: 'postgres';
	$container = getenv('HD_PG_CONTAINER') ?: 'portico_postgres';
	$sourceDb = getenv('HD_PG_SOURCE_DB') ?: 'portico_ebe';

	if ($pass === false || $pass === '')
	{
		echo "Resource court harness: SKIPPED (set HD_PG_PASS; it needs a real Postgres with CREATEDB and docker)\n";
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
	spl_autoload_register(static function (string $class) use ($root): void {
		if (strncmp($class, 'App\\', 4) !== 0)
		{
			return;
		}
		$file = "$root/src/" . str_replace('\\', '/', substr($class, 4)) . '.php';
		if (!is_file($file))
		{
			throw new RuntimeException("$class is not in COURT_ROOT ($file)");
		}
		require $file;
	}, true, true);
	phpgw::$root = $root;

	$scratch = 'court_php_' . getmypid() . '_' . bin2hex(random_bytes(3));
	$dsnFor = static fn(string $db): string => "pgsql:host=$host;port=$port;dbname=$db";
	$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];

	try
	{
		$admin = new PDO($dsnFor('postgres'), $user, $pass, $opts);
		$admin->exec("CREATE DATABASE \"$scratch\" TEMPLATE template0");
	}
	catch (Throwable $e)
	{
		echo 'Resource court harness: SKIPPED (cannot create a scratch database: ' . $e->getMessage() . ")\n";
		exit(3);
	}

	$exit = 1;
	$peer = null;
	try
	{
		// Foreign keys to tables that are not cloned are refused by psql and skipped; the table and its CHECK are made.
		$cmd = sprintf('docker exec %s sh -c %s 2>&1', escapeshellarg($container),
			escapeshellarg("pg_dump -U $user -s -t bb_resource -t seq_bb_resource $sourceDb | psql -q -U $user -d $scratch"));
		$out = (string)shell_exec($cmd);
		if (preg_match('/no such container|Cannot connect|database ".*" does not exist/i', $out) === 1)
		{
			echo 'Resource court harness: SKIPPED (cannot clone the schema: ' . substr($out, 0, 200) . ")\n";
			$exit = 3;
		}
		else
		{
			$db = Db::getInstance($dsnFor($scratch), $user, $pass, $opts);
			$peer = new PDO($dsnFor($scratch), $user, $pass, $opts);
			$exit = court_run($root, $peer);
			echo "(legacy warnings and notices counted, not shown: $suppressed)\n";
		}
	}
	catch (Throwable $e)
	{
		echo 'Resource court harness: ERROR ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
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
	function court_run(string $root, PDO $peer): int
	{
		require_once "$root/src/modules/booking/inc/class.soresource.inc.php";
		require_once "$root/src/modules/booking/inc/class.errorstack.inc.php";
		require_once "$root/src/helpers/Sanitizer.php";
		$so = new booking_soresource();
		$failures = 0;
		$check = static function (string $id, string $what, bool $ok, string $detail = '') use (&$failures): void {
			echo ($ok ? 'PASS ' : 'FAIL ') . "$id  $what" . ($ok || $detail === '' ? '' : "  — $detail") . "\n";
			$failures += $ok ? 0 : 1;
		};
		$stored = static function (int $id) use ($peer) {
			$st = $peer->prepare('SELECT banedagbok_court_name FROM bb_resource WHERE id = ?');
			$st->execute([$id]);
			return $st->fetchColumn();
		};
		$preValidate = static function (array $entity) use ($so): array {
			(new ReflectionMethod($so, 'preValidate'))->invokeArgs($so, [&$entity]);
			return $entity;
		};
		// update() as the application calls it; an exception is the result, and the transaction it left is rolled back.
		$update = static function (array $entity) use ($so): ?string {
			try
			{
				$so->update($entity);
				return null;
			}
			catch (Throwable $e)
			{
				if (Db::getInstance()->get_transaction())
				{
					Db::getInstance()->transaction_abort();
				}
				$state = preg_match('/SQLSTATE\[(\w+)\][^:]*:[^:]*:\s*\d*\s*ERROR:\s*([^\n<]{0,90})/', $e->getMessage(), $m) === 1
					? "SQLSTATE[{$m[1]}] {$m[2]}" : 'no SQLSTATE';
				$sql = preg_match('/(UPDATE bb_resource SET [^<]{0,120})/', $e->getMessage(), $s) === 1 ? $s[1] : '';
				return trim(preg_replace('/\s+/', ' ', "$state | $sql"));
			}
		};

		// K: the CHECK is the migration's, and the instrument can see a refusal
		$def = $peer->query("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'bb_resource_banedagbok_court_name_check'")->fetchColumn();
		$check('K1', 'the scratch bb_resource has bb_resource_banedagbok_court_name_check', is_string($def) && str_contains($def, 'btrim'), (string)$def);
		$id = (int)$peer->query("INSERT INTO bb_resource (name) VALUES ('court harness K') RETURNING id")->fetchColumn();
		try
		{
			$peer->exec("UPDATE bb_resource SET banedagbok_court_name = '' WHERE id = $id");
			$check('K2', "'' written straight to the table is refused", false, 'it was stored');
		}
		catch (PDOException $e)
		{
			$check('K2', "'' written straight to the table is refused", $e->getCode() === '23514', $e->getCode());
		}

		// A: add() with an empty court
		$receipt = $so->add($preValidate(['name' => 'court harness A', 'active' => 1, 'banedagbok_court_name' => '']));
		$added = (int)$receipt['id'];
		$check('A1', 'add() with an empty court stores NULL', $added > 0 && $stored($added) === null, var_export($stored($added), true));

		// U: update() with an empty court
		$error = $update($preValidate(['id' => $added, 'name' => 'court harness U1', 'banedagbok_court_name' => '']));
		$check('U1', "update() with the form's empty court throws nothing and stores NULL", $error === null && $stored($added) === null, (string)$error);
		$error = $update(['id' => $added, 'name' => 'court harness U2', 'banedagbok_court_name' => null]);
		$check('U2', 'update() with a NULL court read back from the table (no preValidate) stores NULL', $error === null && $stored($added) === null, (string)$error);
		$error = $update(['id' => $added, 'name' => 'court harness U3', 'banedagbok_court_name' => " \t "]);
		$check('U3', 'update() with a court of whitespace only stores NULL', $error === null && $stored($added) === null, (string)$error);

		// S: update() with a court, then cleared
		$error = $update($preValidate(['id' => $added, 'name' => 'court harness S1', 'banedagbok_court_name' => '  Eidsvåghallen  -  Mini 1 ']));
		$check('S1', 'update() with a court stores it collapsed and trimmed', $error === null && $stored($added) === 'Eidsvåghallen - Mini 1', $error ?? var_export($stored($added), true));
		$error = $update($preValidate(['id' => $added, 'name' => 'court harness S2', 'banedagbok_court_name' => '']));
		$check('S2', 'clearing a set court through update() stores NULL', $error === null && $stored($added) === null, $error ?? var_export($stored($added), true));

		// V: the other nullable column with a CHECK on bb_resource; its type is int, which marshals '' as NULL
		$error = $update(['id' => $added, 'name' => 'court harness V1', 'banedagbok_venue_unit_id' => null]);
		$venue = $peer->query("SELECT banedagbok_venue_unit_id FROM bb_resource WHERE id = $added")->fetchColumn();
		$check('V1', 'update() with no venue (NULL) stores NULL: the int column is not hit by the string cast', $error === null && $venue === null, $error ?? var_export($venue, true));

		// M: the marshalling, field by field
		$check('M1', "marshal_field_value('banedagbok_court_name', '') is NULL", $so->marshal_field_value('banedagbok_court_name', '') === 'NULL');
		$check('M2', "marshal_field_value('banedagbok_court_name', 'Eidsvåghallen') is the quoted text", $so->marshal_field_value('banedagbok_court_name', 'Eidsvåghallen') === "'Eidsvåghallen'");
		$check('M3', "marshal_field_value('name', '') is unchanged: ''", $so->marshal_field_value('name', '') === "''");

		// N: the form's whole save: every column as read_single gives it, the post merged onto it, preValidate, update.
		$columns = array_filter($so->fields, static fn(array $f): bool => empty($f['join']) && empty($f['manytomany']));
		$row = static fn(): array => json_decode((string)$peer->query("SELECT row_to_json(r)::text FROM bb_resource r WHERE id = $added")->fetchColumn(), true);
		$read = static function () use ($so, $columns, $row): array {
			$entity = [];
			foreach (array_intersect_key($row(), $columns) as $field => $value)
			{
				$entity[$field] = $so->_unmarshal(is_array($value) ? json_encode($value) : $value, $columns[$field]['type']);
			}
			return $entity;
		};
		$formSave = static function (string $typed) use ($read, $preValidate, $update): ?string {
			return $update($preValidate(array_merge($read(), ['banedagbok_court_name' => Sanitizer::clean_value($typed, 'string')])));
		};
		$changed = static fn(array $a, array $b): array => array_keys(array_filter($b, static fn($v, $k): bool => $v !== $a[$k], ARRAY_FILTER_USE_BOTH));
		$formSave(''); // the first save turns the row's NULL texts into '', on any tree
		$names = ['Hall (Mini) & B; «C» "D"', 'Bane -- 1', "O'Hall = 1", 'Eidsvåghallen - Mini 1', ''];
		foreach ($names as $n => $typed)
		{
			$before = $row();
			$error = $formSave($typed);
			$expect = $typed === '' ? null : $typed;
			$check('N' . ($n + 1), "«{$typed}» posted through the form's sanitiser is stored " . ($typed === '' ? 'as NULL' : 'as typed'),
				$error === null && $stored($added) === $expect, $error ?? var_export($stored($added), true));
			$diff = $changed($before, $row());
			$check('N' . ($n + 1) . 'r', 'no other column of the row changed', $diff === ['banedagbok_court_name'], implode(',', $diff));
		}

		// L: the length, counted on what is stored
		$lengthRefused = static function (string $typed) use ($so, $preValidate): bool {
			$errors = new booking_errorstack();
			(new ReflectionMethod($so, 'doValidate'))->invoke($so, $preValidate(['banedagbok_court_name' => Sanitizer::clean_value($typed, 'string')]), $errors);
			return isset($errors['banedagbok_court_name']);
		};
		$check('L1', '200 characters «(» are accepted: the length is counted after decoding', !$lengthRefused(str_repeat('(', 200)));
		$check('L2', '201 characters are refused', $lengthRefused(str_repeat('(', 201)));

		// R: what the old rule stored for N1 and N2, saved again from the form without touching the field
		foreach (['Hall &#40;Mini&#41; & B&#59; «C» "D"' => $names[0], 'Bane &#8722;&#8722; 1' => $names[1]] as $bad => $typed)
		{
			$st = $peer->prepare('UPDATE bb_resource SET banedagbok_court_name = ? WHERE id = ?');
			$st->execute([$bad, $added]);
			$shown = $read()['banedagbok_court_name'];
			$error = $formSave($shown);
			$check('R', "«{$bad}» is shown as typed in the form, and stored as typed by the next save", $error === null && $shown === $typed && $stored($added) === $typed,
				$error ?? "shown $shown, stored " . $stored($added));
		}

		echo $failures === 0 ? "ALL PASS\n" : "$failures FAILED\n";
		return $failures === 0 ? 0 : 1;
	}
}
