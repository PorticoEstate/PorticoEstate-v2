<?php

use App\Database\Db;

$root = dirname(__DIR__);
$configPath = $argv[1] ?? $root . '/config/header.inc.php';
if (!is_file($configPath))
{
	fwrite(STDERR, "PostgreSQL test requires a configuration file\n");
	exit(2);
}
require $root . '/vendor/autoload.php';
class phpgw { public static function import_class($name) {} }
class booking_socommon { protected $db; protected $table_name = 'bb_allocation'; }
require $root . '/src/modules/booking/inc/class.soallocation.inc.php';
$settings = require $configPath;
$config = $settings['phpgw_domain']['default'];
$db = Db::getInstance(Db::CreateDsn($config), $config['db_user'], $config['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->set_config($config);

class FirstAllocationHarness extends booking_soallocation
{
	public array $readParams = [];
	public function __construct(Db $db) { $this->db = $db; }
	public function read($params) { $this->readParams = $params; return ['results' => []]; }
}

$allocations = new FirstAllocationHarness($db);
$allocations->find_expired('2026-01-05');
if ($allocations->readParams['sort'] !== 'from_' || $allocations->readParams['dir'] !== 'ASC')
{
	throw new RuntimeException('Expired allocations must be processed in chronological order');
}

class booking_async_task { public function __construct() {} }
class AsyncAllocationBo
{
	public static string $cutoff = '2026-12-03 23:59:59';
	public function __construct(private Db $db) {}
	public function find_expired($time)
	{
		$stmt = $this->db->prepare('SELECT * FROM bb_allocation WHERE completed = 0 AND active = 1 AND to_ <= :cutoff ORDER BY from_, id');
		$stmt->execute([':cutoff' => self::$cutoff]);
		return ['results' => $stmt->fetchAll(PDO::FETCH_ASSOC)];
	}
	public function read_single($id)
	{
		$stmt = $this->db->prepare('SELECT * FROM bb_allocation WHERE id = :id');
		$stmt->execute([':id' => $id]);
		return $stmt->fetch(PDO::FETCH_ASSOC);
	}
	public function update($reservation) {}
	public function complete_expired(&$reservations)
	{
		$stmt = $this->db->prepare('UPDATE bb_allocation SET completed = 1 WHERE id = :id');
		foreach ($reservations as $reservation) $stmt->execute([':id' => $reservation['id']]);
	}
}
class AsyncCompletedSo
{
	public function create_from($type, $reservation) {}
	public function find_expired_orders($type, $id, $time) { return []; }
}
class AsyncEventBo
{
	private static bool $completed = false;
	public function find_expired($time)
	{
		return ['results' => self::$completed ? [] : [['id' => 31, 'application_id' => 3, 'cost' => 0]]];
	}
	public function read_single($id) { return ['id' => $id, 'cost' => 0]; }
	public function update($reservation) {}
	public function complete_expired(&$reservations) { self::$completed = true; }
}
class AsyncConfig { public function read() { return []; } }
function createObject($name, ...$args)
{
	global $db;
	return match (strtolower($name)) {
		'booking.soapplication', 'booking.sopurchase_order' => new stdClass(),
		'booking.socompleted_reservation' => new AsyncCompletedSo(),
		'booking.boevent' => new AsyncEventBo(),
		'booking.boallocation' => new AsyncAllocationBo($db),
		'phpgwapi.config' => new AsyncConfig(),
		default => throw new RuntimeException("Unexpected object: $name")
	};
}
require $root . '/src/modules/booking/inc/class.async_task_update_reservation_state.inc.php';

$db->exec('CREATE TEMP TABLE bb_allocation (id integer, application_id integer, allocation_group_id integer, active integer, completed integer, from_ timestamp, to_ timestamp, cost numeric)');
$db->exec('CREATE TEMP TABLE bb_hospitality (id integer, include_in_checkout_payment integer)');
$db->exec('CREATE TEMP TABLE bb_hospitality_order (id integer, application_id integer, hospitality_id integer, status text, billed integer, serving_time_iso timestamp)');
$db->exec('CREATE TEMP TABLE bb_hospitality_article (id integer, article_mapping_id integer)');
$db->exec('CREATE TEMP TABLE bb_hospitality_order_line (id integer, order_id integer, hospitality_article_id integer, quantity numeric, unit_price numeric, tax_code integer, amount numeric)');
$db->exec('CREATE TEMP TABLE bb_purchase_order (id serial, application_id integer, status integer, customer_id integer, reservation_type text, reservation_id integer)');
$db->exec('CREATE TEMP TABLE bb_purchase_order_line (order_id integer, status integer, parent_mapping_id integer, article_mapping_id integer, quantity numeric, unit_price numeric, overridden_unit_price numeric, currency text, amount numeric, tax_code integer, tax numeric)');
$db->exec('CREATE TEMP TABLE bb_payment (order_id integer, payment_method_id integer, status text)');
$db->exec('CREATE TEMP TABLE fm_ecomva (id integer, percent_ integer)');
$db->exec("INSERT INTO bb_allocation VALUES
	(10,1,7,0,0,'2026-12-01 16:00','2026-12-01 17:00',0),
	(11,1,7,1,0,'2026-12-03 15:45','2026-12-03 17:00',0),
	(12,1,7,1,0,'2026-12-10 16:00','2026-12-10 17:00',0),
	(13,1,7,1,0,'2026-12-10 16:30','2026-12-10 17:30',0),
	(21,2,8,1,0,'2026-06-03 16:00','2026-06-03 17:00',0)");
$db->exec("INSERT INTO bb_hospitality VALUES (1,0)");
$db->exec("INSERT INTO bb_hospitality_order VALUES
	(1,1,1,'confirmed',0,'2026-12-03 15:00'),
	(2,1,1,'confirmed',0,'2026-12-10 15:00'),
	(3,1,1,'confirmed',0,'2026-12-10 15:40'),
	(4,1,1,'confirmed',0,NULL),
	(5,1,1,'confirmed',0,'2026-12-15 15:00'),
	(6,1,1,'cancelled',0,'2026-12-03 15:00'),
	(7,1,1,'confirmed',1,'2026-12-03 15:00'),
	(8,2,1,'confirmed',0,'2026-06-03 14:00'),
	(9,3,1,'confirmed',0,'2030-01-01 15:00')");
$db->exec("INSERT INTO bb_hospitality_article VALUES
	(1,101), (2,102), (3,103), (4,104), (5,105), (6,106), (7,107), (8,108), (9,109)");
$db->exec("INSERT INTO bb_hospitality_order_line VALUES
	(1,1,1,2,100,75,200), (2,2,2,1,100,75,100), (3,3,3,1,100,75,100),
	(4,4,4,1,100,75,100), (5,5,5,1,100,75,100), (6,6,6,1,100,75,100),
	(7,7,7,1,100,75,100), (8,8,8,1,100,75,100), (9,9,9,1,100,75,100)");
$db->exec("INSERT INTO fm_ecomva VALUES (75,25)");
(new booking_async_task_update_reservation_state())->run();
$stmt = $db->prepare("SELECT l.article_mapping_id, p.reservation_id
	FROM bb_purchase_order p JOIN bb_purchase_order_line l ON l.order_id = p.id ORDER BY l.article_mapping_id");
$stmt->execute();
if ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) !== [101 => 11, 104 => 11, 105 => 11, 108 => 21, 109 => 31])
{
	throw new RuntimeException('First processing must convert only matching and unmatched fallback hospitality orders');
}
AsyncAllocationBo::$cutoff = '2026-12-11 00:00:00';
(new booking_async_task_update_reservation_state())->run();
$stmt->execute();
if ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) !== [101 => 11, 102 => 12, 103 => 12, 104 => 11, 105 => 11, 108 => 21, 109 => 31])
{
	throw new RuntimeException('Hospitality must be billed once for the matching or earliest overlapping allocation');
}
echo "Allocation hospitality serving-time billing: passed\n";
