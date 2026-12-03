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
	public function __construct(private Db $db) {}
	public function find_expired($time)
	{
		$stmt = $this->db->prepare('SELECT * FROM bb_allocation WHERE completed = 0 AND active = 1 ORDER BY from_, id');
		$stmt->execute();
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
class AsyncEventBo { public function find_expired($time) { return ['results' => []]; } }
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

$db->exec('CREATE TEMP TABLE bb_allocation (id integer, application_id integer, allocation_group_id integer, active integer, completed integer, from_ timestamp, cost numeric)');
$db->exec('CREATE TEMP TABLE bb_hospitality (id integer, include_in_checkout_payment integer)');
$db->exec('CREATE TEMP TABLE bb_hospitality_order (id integer, application_id integer, hospitality_id integer, status text, billed integer)');
$db->exec('CREATE TEMP TABLE bb_hospitality_article (id integer, article_mapping_id integer)');
$db->exec('CREATE TEMP TABLE bb_hospitality_order_line (id integer, order_id integer, hospitality_article_id integer, quantity numeric, unit_price numeric, tax_code integer, amount numeric)');
$db->exec('CREATE TEMP TABLE bb_purchase_order (id serial, application_id integer, status integer, customer_id integer, reservation_type text, reservation_id integer)');
$db->exec('CREATE TEMP TABLE bb_purchase_order_line (order_id integer, status integer, parent_mapping_id integer, article_mapping_id integer, quantity numeric, unit_price numeric, overridden_unit_price numeric, currency text, amount numeric, tax_code integer, tax numeric)');
$db->exec('CREATE TEMP TABLE bb_payment (order_id integer, payment_method_id integer, status text)');
$db->exec('CREATE TEMP TABLE fm_ecomva (id integer, percent_ integer)');
$db->exec("INSERT INTO bb_allocation VALUES (11,1,7,1,0,'2026-01-02',0), (12,1,7,1,0,'2026-01-03',0)");
$db->exec("INSERT INTO bb_hospitality VALUES (1,0)");
$db->exec("INSERT INTO bb_hospitality_order VALUES (1,1,1,'confirmed',0)");
$db->exec("INSERT INTO bb_hospitality_article VALUES (1,953)");
$db->exec("INSERT INTO bb_hospitality_order_line VALUES (1,1,1,2,100,75,200)");
$db->exec("INSERT INTO fm_ecomva VALUES (75,25)");
(new booking_async_task_update_reservation_state())->run();
$stmt = $db->prepare("SELECT reservation_id FROM bb_purchase_order ORDER BY id");
$stmt->execute();
if ($stmt->fetchAll(PDO::FETCH_COLUMN) !== [11])
{
	throw new RuntimeException('Hospitality must be transferred only to the first allocation');
}
$db->exec("INSERT INTO bb_allocation VALUES (13,1,7,1,0,'2026-01-04',0)");
(new booking_async_task_update_reservation_state())->run();
$stmt->execute();
if ($stmt->fetchAll(PDO::FETCH_COLUMN) !== [11])
{
	throw new RuntimeException('A later allocation must not create another hospitality claim');
}
echo "First allocation hospitality billing: passed\n";
