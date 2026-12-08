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
require $root . '/src/modules/booking/inc/class.sopurchase_order.inc.php';
$settings = require $configPath;
$config = $settings['phpgw_domain']['default'];
$db = Db::getInstance(Db::CreateDsn($config), $config['db_user'], $config['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->set_config($config);

class PgPurchaseHarness extends booking_sopurchase_order
{
	public function __construct(Db $db) { $this->db = $db; }
}

$db->beginTransaction();
try
{
	$db->exec('CREATE TEMP TABLE bb_purchase_order (id integer, application_id integer, reservation_type text, reservation_id integer, parent_id integer, cancelled integer)');
	$db->exec('CREATE TEMP TABLE bb_purchase_order_line (id integer, order_id integer, status integer, parent_mapping_id integer,
		article_mapping_id integer, quantity numeric(10,2), unit_price numeric(10,2), overridden_unit_price numeric(10,2),
		currency text, amount numeric(10,2), tax_code integer, tax numeric(10,2))');
	$db->exec('CREATE TEMP TABLE bb_article_mapping (id integer, article_id integer, article_cat_id integer, article_code text, article_alternative_code text, unit text)');
	$db->exec('CREATE TEMP TABLE bb_resource (id integer, name text)');
	$db->exec('CREATE TEMP TABLE bb_service (id integer, name text)');
	$db->exec('CREATE TEMP TABLE fm_ecomva (id integer, percent_ integer)');
	$db->exec('CREATE TEMP TABLE bb_payment (order_id integer, payment_method_id integer, status text, posted_to_accounting integer, captured integer, amount numeric(10,2))');
	$db->exec("INSERT INTO fm_ecomva VALUES (9,25),(75,25)");
	$db->exec("INSERT INTO bb_resource VALUES (1,'Room')");
	$db->exec("INSERT INTO bb_service VALUES (2,'Coffee')");
	$db->exec("INSERT INTO bb_article_mapping VALUES (948,1,1,'r','','day'),(953,2,2,'c','','each')");
	$db->exec("INSERT INTO bb_purchase_order VALUES (10,1,'event',3,NULL,NULL),(11,1,'event',3,NULL,NULL),(12,1,'event',4,NULL,NULL)");
	$db->exec("INSERT INTO bb_purchase_order_line VALUES
		(101,10,1,0,948,1,900,900,'NOK',900,9,225),
		(102,11,1,0,953,2,100,100,'NOK',200,75,50),
		(103,12,1,0,953,1,100,100,'NOK',100,75,25)");
	$db->exec("INSERT INTO bb_payment VALUES
		(10,2,'new',NULL,NULL,1125),(11,2,'new',NULL,NULL,250),
		(11,1,'completed',NULL,123,250),(11,2,'completed',NULL,NULL,250),(12,2,'new',NULL,NULL,125)");

	$orders = new PgPurchaseHarness($db);
	$lines = $orders->get_purchase_order(1, 'event', 3)['lines'];
	$hash = hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
	$total = $orders->update_completed_reservation_lines(1, 'event', 3,
		['948_1_9_900.00_0_101', '953_2.3_75_100.00_0_102'], $hash, [948]);
	$payments = $db->prepare('SELECT amount FROM bb_payment ORDER BY order_id, payment_method_id, status');
	$payments->execute();
	$amounts = array_map('floatval', $payments->fetchAll(PDO::FETCH_COLUMN));
	if ($total !== 1412.50 || $amounts !== [1125.0, 250.0, 250.0, 287.5, 125.0])
	{
		throw new RuntimeException('Line totals or invoice payment boundaries are incorrect');
	}
	$lines = $orders->get_purchase_order(1, 'event', 3)['lines'];
	$hash = hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
	try
	{
		$orders->update_completed_reservation_lines(1, 'event', 3,
			['948_0_9_900.00_0_101', '953_2.3_75_100.00_0_102'], $hash, [948]);
		throw new RuntimeException('A fixed resource line was deleted');
	}
	catch (InvalidArgumentException $expected) {}
	$total = $orders->update_completed_reservation_lines(1, 'event', 3,
		['948_1_9_900.00_0_101', '953_0_75_100.00_0_102'], $hash, [948]);
	if ($total !== 1125.00 || count($orders->get_purchase_order(1, 'event', 3)['lines']) !== 1)
	{
		throw new RuntimeException('Deleting an original line did not update its order');
	}
	$db->exec("INSERT INTO bb_purchase_order VALUES
		(20,1,'allocation',30,NULL,NULL),(21,1,'allocation',30,NULL,NULL),(22,1,'allocation',31,NULL,NULL)");
	$db->exec("INSERT INTO bb_purchase_order_line VALUES
		(201,20,1,0,948,1,900,900,'NOK',900,9,225),
		(202,21,1,0,953,2,100,100,'NOK',200,75,50),
		(203,22,1,0,953,1,100,100,'NOK',100,75,25)");
	$db->exec("INSERT INTO bb_payment VALUES
		(20,2,'new',NULL,NULL,1125),(21,2,'new',NULL,NULL,250),(22,2,'new',NULL,NULL,125)");
	$lines = $orders->get_purchase_order(1, 'allocation', 30)['lines'];
	$hash = hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
	$total = $orders->update_completed_reservation_lines(1, 'allocation', 30,
		['948_1_9_900.00_0_201', '953_3_75_100.00_0_202'], $hash, [948]);
	$stmt = $db->prepare('SELECT order_id, amount FROM bb_payment WHERE order_id IN (20,21,22) ORDER BY order_id');
	$stmt->execute();
	$amounts = array_map('floatval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'amount'));
	if ($total !== 1500.00 || $amounts !== [1125.0, 375.0, 125.0]
		|| count($orders->get_purchase_order(1, 'allocation', 31)['lines']) !== 1)
	{
		throw new RuntimeException('Completed allocation edits must update their own multi-order totals only');
	}
	echo "Completed reservation PostgreSQL purchase lines: passed\n";
}
finally
{
	$db->rollBack();
}
