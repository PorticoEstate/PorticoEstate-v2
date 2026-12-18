<?php

namespace App\Database {
	class Db
	{
		public $join = '';
		public $like = '';
		public array $queries = [];
		private array $rows = [];
		private array $row = [];

		public static function getInstance() { static $db; return $db ??= new self(); }
		public function query($sql, ...$args)
		{
			$this->queries[] = $sql;
			$this->rows = str_starts_with($sql, 'SELECT ')
				? [['id' => 75, 'cost' => '24.50', 'from_' => '2022-05-15 00:00:00', 'to_' => '2022-05-15 01:00:00']]
				: [];
		}
		public function next_record() { $this->row = array_shift($this->rows) ?? []; return (bool)$this->row; }
		public function f($name, $strip_slashes = false) { return $this->row[$name] ?? ''; }
		public function stripslashes(&$value) { return stripslashes($value); }
		public function db_addslashes($value) { return addslashes((string)$value); }
		public function get_transaction() { return true; }
	}

	class Db2 extends Db
	{
		private array $rows = [];
		private array $row = [];

		public function query($sql, ...$args)
		{
			$this->rows = str_contains($sql, '_cost WHERE')
				? [
					['time' => '2022-05-15 00:00:18', 'author' => 'Cron-job', 'comment' => 'update from order', 'cost' => null],
					['time' => '2022-05-16 00:00:00', 'author' => 'User', 'comment' => 'zero', 'cost' => '0.00'],
					['time' => '2022-05-17 00:00:00', 'author' => 'User', 'comment' => 'price', 'cost' => '24.50'],
				]
				: [];
		}
		public function next_record() { $this->row = array_shift($this->rows) ?? []; return (bool)$this->row; }
		public function f($name, $strip_slashes = false) { return $this->row[$name] ?? ''; }
	}
}

namespace App\modules\phpgwapi\services {
	class Settings
	{
		public static function getInstance() { return new self(); }
		public function get($key) { return []; }
	}
}

namespace {
	require __DIR__ . '/../vendor/autoload.php';

	class phpgw { public static function import_class($name) {} }
	class booking_soorganization {}
	function lang($message, ...$args) { return $message; }

	require __DIR__ . '/../src/modules/booking/inc/class.socommon.inc.php';
	require __DIR__ . '/../src/modules/booking/inc/class.soevent.inc.php';
	require __DIR__ . '/../src/modules/booking/inc/class.soallocation.inc.php';
	require __DIR__ . '/../src/modules/booking/inc/class.sobooking.inc.php';

	// Legacy storage code accesses optional field metadata without isset checks.
	error_reporting(E_ERROR | E_PARSE);
	$db = \App\Database\Db::getInstance();
	foreach (['event', 'allocation', 'booking'] as $type)
	{
		$class = 'booking_so' . $type;
		$storage = new $class();
		$reservation = $storage->read_single(75);
		if (array_column($reservation['costs'], 'cost') !== [null, 0.0, 24.5])
		{
			throw new \RuntimeException("$type cost history did not preserve NULL, zero and numeric values");
		}
		$reservation['costs'][] = [
			'time' => 'now', 'author' => 'Cron-job', 'comment' => 'update from order', 'cost' => 30.75,
		];
		$db->queries = [];
		$storage->update($reservation);
		$inserts = array_values(array_filter($db->queries, fn($sql) => str_starts_with($sql, "INSERT INTO bb_{$type}_cost ")));
		foreach (["'update from order',NULL)", "'zero',0)", "'price',24.5)", "'update from order',30.75)"] as $index => $expected)
		{
			if (!isset($inserts[$index]) || !str_ends_with($inserts[$index], $expected))
			{
				throw new \RuntimeException("$type cost history insert $index did not preserve its value");
			}
		}
		if (count($inserts) !== 4)
		{
			throw new \RuntimeException("$type cost history rows were lost or duplicated");
		}
	}
	echo "Reservation cost history: passed\n";
}
