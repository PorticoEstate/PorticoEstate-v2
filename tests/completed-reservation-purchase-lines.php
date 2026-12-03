<?php

require __DIR__ . '/../src/modules/booking/services/HospitalityOrderAmount.php';
require __DIR__ . '/../src/modules/booking/inc/class.sopurchase_order.inc.php';

class phpgw { public static function import_class($name) {} }
class phpgwapi_bocommon {}
class booking_socommon { protected $db; }
function include_class(...$args) {}
function lang($value) { return $value; }
function get_phpgw_info($key) { return 'pure'; }
function js_lang(...$keys) { return '{}'; }
function pretty_timestamp($value) { return ''; }
function get_phpgw_link(...$args) { return ''; }
require __DIR__ . '/../src/modules/booking/inc/class.boarticle_mapping.inc.php';
require __DIR__ . '/../src/modules/booking/inc/class.socompleted_reservation.inc.php';
require __DIR__ . '/../src/modules/phpgwapi/inc/class.xmlhelper.inc.php';

class ArticleHarness extends booking_boarticle_mapping
{
	public function __construct() {}
	public function group(array $articles, array $lines): array
	{
		return $this->completed_reservation_articles($articles, $lines);
	}
}

class FakeStatement
{
	public function __construct(private FakeDatabase $db, private string $sql) {}
	public function execute(array $params = []): void
	{
		if (str_starts_with($this->sql, 'UPDATE bb_purchase_order_line'))
		{
			$this->db->writes[$params[':id']] = $params;
		}
		elseif (str_starts_with($this->sql, 'DELETE FROM bb_purchase_order_line'))
		{
			$this->db->deletes[] = $params[':id'];
		}
	}
	public function fetchAll(int $mode): array
	{
		return str_contains($this->sql, 'fm_ecomva')
			? [['id' => 9, 'percent_' => 25], ['id' => 75, 'percent_' => 25]]
			: [10, 11];
	}
	public function fetchColumn(): string { return '1412.50'; }
}

class FakeDatabase
{
	public array $writes = [];
	public array $deletes = [];
	public array $queries = [];
	public function prepare(string $sql): FakeStatement { return new FakeStatement($this, $sql); }
	public function query(string $sql, ...$args): void { $this->queries[] = $sql; }
}

class PurchaseHarness extends booking_sopurchase_order
{
	public function __construct(public FakeDatabase $fake, public array $lines) { $this->db = $fake; }
	public function get_purchase_order($application_id = 0, $reservation_type = '', $reservation_id = 0, $collection = false)
	{
		return ['lines' => $this->lines];
	}
}

class CompletedLockStatement
{
	public function __construct(private CompletedLockDatabase $db, private string $sql) {}
	public function execute(array $params): void { $this->db->params = $params; }
	public function fetch(int $mode) { return $this->db->row; }
	public function fetchAll(int $mode): array { return $this->db->rows; }
}

class CompletedLockDatabase
{
	public $row = ['export_file_id' => null, 'exported' => 42];
	public array $rows = [];
	public array $params = [];
	public array $queries = [];
	public string $prepared = '';
	public function prepare(string $sql): CompletedLockStatement
	{
		$this->prepared = $sql;
		return new CompletedLockStatement($this, $sql);
	}
	public function query(string $sql, ...$args): void { $this->queries[] = $sql; }
}

class CompletedLockHarness extends booking_socompleted_reservation
{
	public function __construct(public CompletedLockDatabase $fake) { $this->db = $fake; }
}

$lockDb = new CompletedLockDatabase();
$completed = new CompletedLockHarness($lockDb);
if ($completed->find_for_order_edit('event', 3) !== null || $lockDb->params !== [':type' => 'event', ':id' => 3])
{
	throw new RuntimeException('Missing completed reservation must not be editable');
}
$lockDb->rows = [['id' => 20, 'building_id' => 7, 'export_file_id' => 123]];
if ($completed->find_for_order_edit('event', 3) !== $lockDb->rows[0])
{
	throw new RuntimeException('Completed reservation lookup must include exported records');
}
$lockDb->rows[] = $lockDb->rows[0];
try
{
	$completed->find_for_order_edit('event', 3);
	throw new RuntimeException('Duplicate completed reservations were accepted');
}
catch (RuntimeException $expected)
{
	if ($expected->getMessage() !== 'Multiple completed reservations found for this reservation.') throw $expected;
}
$completed->update_order_cost(20, 1412.50);
if ($lockDb->params !== [':cost' => 1412.50, ':id' => 20]
	|| !str_contains($lockDb->prepared, 'UPDATE bb_completed_reservation SET cost = :cost'))
{
	throw new RuntimeException('Completed reservation cost was not updated');
}
if ($completed->lock_for_order_update(20, 'event', 3)['exported'] !== 42
	|| $lockDb->params !== [':id' => 20, ':type' => 'event', ':reservation_id' => 3]
	|| !str_contains($lockDb->prepared, 'FOR UPDATE')
	|| !str_contains($lockDb->prepared, 'reservation_type = :type')
	|| !str_contains($lockDb->prepared, 'reservation_id = :reservation_id'))
{
	throw new RuntimeException('Editable completed reservation was not locked');
}
foreach ([false, ['export_file_id' => 123, 'exported' => 42]] as $lockedRow)
{
	$lockDb->row = $lockedRow;
	try
	{
		$completed->lock_for_order_update(20, 'event', 3);
		throw new RuntimeException('Missing or exported completed reservation was accepted');
	}
	catch (InvalidArgumentException $expected) {}
}
$completed->refresh_export_totals(42);
if (count($lockDb->queries) !== 2 || !str_contains($lockDb->queries[0], 'FOR UPDATE')
	|| !str_contains($lockDb->queries[1], 'SUM(cost)') || !str_contains($lockDb->queries[1], 'exported = 42'))
{
	throw new RuntimeException('Pending export totals were not recalculated under lock');
}

$lines = [
	['line_id' => 101, 'order_id' => 10, 'article_mapping_id' => 948, 'parent_mapping_id' => 0,
		'quantity' => 1.0, 'unit_price' => 900.0, 'tax_code' => 9, 'tax_percent' => 25,
		'amount' => 900.0, 'tax' => 225.0, 'name' => 'Room', 'unit' => 'day'],
	['line_id' => 102, 'order_id' => 11, 'article_mapping_id' => 953, 'parent_mapping_id' => 0,
		'quantity' => 2.0, 'unit_price' => 100.0, 'tax_code' => 75, 'tax_percent' => 25,
		'amount' => 200.0, 'tax' => 50.0, 'name' => 'Coffee', 'unit' => 'each'],
];
$rows = (new ArticleHarness())->group([
	['id' => 948, 'parent_mapping_id' => '', 'resource_id' => 1, 'name' => 'Room', 'unit' => 'day']
], $lines);
if (count($rows) !== 3 || $rows[1]['id'] !== 'hospitality' || $rows[2]['line_id'] !== 102
	|| $rows[2]['parent_mapping_id'] !== 0 || $rows[0]['line_id'] !== 101
	|| $rows[0]['mandatory'] !== 1 || $rows[2]['mandatory'] !== '')
{
	throw new RuntimeException('Purchase lines were not grouped by their original mapping and line ID');
}
$xsl = new DOMDocument();
$fragment = file_get_contents(__DIR__ . '/../src/modules/booking/templates/base/completed_reservation.xsl');
$xsl->loadXML('<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
	xmlns:php="http://php.net/xsl" xmlns:func="http://exslt.org/functions"
	xmlns:phpgw="http://www.phpgroupware.org" extension-element-prefixes="func">
	<func:function name="phpgw:booking_customer_identifier_show"><xsl:param name="entity"/><xsl:param name="label"/><func:result select="\'\'"/></func:function>'
	. file_get_contents(__DIR__ . '/../src/modules/booking/templates/base/purchase_order_summary.xsl')
	. $fragment . '</xsl:stylesheet>');
$processor = new XSLTProcessor();
$processor->registerPHPFunctions(['lang', 'get_phpgw_info', 'js_lang', 'ucfirst']);
$processor->importStylesheet($xsl);
foreach ([$rows, []] as $articleRows)
{
	$xml = new DOMDocument();
	$xml->loadXML(phpgwapi_xmlhelper::toXML(['data' => [
		'reservation' => ['articles' => $articleRows, 'article_total' => '1375.00', 'resources_json' => '[]', 'application_id' => 1],
		'config' => ['activate_application_articles' => 1]
	]], 'PHPGW'));
	$html = new DOMDocument();
	$html->loadHTML($processor->transformToXML($xml), LIBXML_NOERROR | LIBXML_NOWARNING);
	$xpath = new DOMXPath($html);
	$rendered = $xpath->query('//*[@id="articles_container"]//tbody/tr');
	if ($articleRows && ($rendered->length !== 3 || trim($rendered->item(1)->textContent) !== 'hospitality'
		|| $xpath->query('//*[@id="sum_price_table"]')->item(0)->textContent !== '1375.00'))
	{
		throw new RuntimeException('The completed reservation show table does not render all grouped lines');
	}
	if ($articleRows && ($xpath->query('//*[@id="articles_container"]//tbody/tr[contains(@class, "completed-article-parent")]')->length !== 2
		|| $rendered->item(2)->getAttribute('class') !== ''))
	{
		throw new RuntimeException('Only parent articles should be highlighted');
	}
	if (!$articleRows && ($rendered->length !== 1 || trim($rendered->item(0)->textContent) !== 'no_results'))
	{
		throw new RuntimeException('The completed reservation show table does not handle empty orders');
	}
	if ($xpath->query('//*[@id="hospitality_orders_container"]')->length)
	{
		throw new RuntimeException('The completed reservation show table duplicates hospitality orders');
	}
}
$xml = new DOMDocument();
$xml->loadXML(phpgwapi_xmlhelper::toXML(['data' => [
	'reservation' => ['application_id' => 1, 'resources_json' => '[]'], 'config' => []
]], 'PHPGW'));
$html = new DOMDocument();
$html->loadHTML($processor->transformToXML($xml), LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($html);
if ($xpath->query('//*[@id="hospitality_orders_container"]')->length !== 1)
{
	throw new RuntimeException('Hospitality display must remain available when articles are disabled');
}
$eventXsl = file_get_contents(__DIR__ . '/../src/modules/booking/templates/base/event_edit.xsl');
$label = strpos($eventXsl, '<label for="articles_container">');
$start = strrpos(substr($eventXsl, 0, $label), '<div class="pure-control-group">');
$end = strpos($eventXsl, '<div class="heading">', $label);
if ($label === false || $start === false || $end === false)
{
	throw new RuntimeException('Event article controls not found');
}
$eventStylesheet = new DOMDocument();
$eventStylesheet->loadXML('<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform" xmlns:php="http://php.net/xsl">'
	. file_get_contents(__DIR__ . '/../src/modules/booking/templates/base/purchase_order_summary.xsl')
	. '<xsl:template match="data"><div>' . substr($eventXsl, $start, $end - $start) . '</div></xsl:template></xsl:stylesheet>');
$eventProcessor = new XSLTProcessor();
$eventProcessor->registerPHPFunctions(['lang', 'get_phpgw_info']);
$eventProcessor->importStylesheet($eventStylesheet);
foreach (['unprocessed', 'readonly', 'editable'] as $state)
{
	$event = ['articles' => $rows, 'article_total' => '1375.00'];
	if ($state !== 'unprocessed') $event['completed_order_summary'] = 1;
	if ($state === 'editable') $event['completed_order_editable'] = 1;
	$xml = new DOMDocument();
	$xml->loadXML(phpgwapi_xmlhelper::toXML(['data' => ['event' => $event]], 'PHPGW'));
	$html = new DOMDocument();
	$html->loadHTML($eventProcessor->transformToXML($xml), LIBXML_NOERROR | LIBXML_NOWARNING);
	$xpath = new DOMXPath($html);
	if (($xpath->query('//*[@id="hospitality_orders_container"]')->length === 0) !== ($state !== 'unprocessed')
		|| ($xpath->query('//*[@id="articles_container"]//tbody/tr')->length === 3) !== ($state === 'readonly')
		|| $xpath->query('//*[@id="articles_container"]')->length !== 1)
	{
		throw new RuntimeException('Event order display must follow the completed state');
	}
}
foreach (['allocation_edit.xsl', 'allocation.xsl'] as $allocationTemplate)
{
	$sheet = new DOMDocument();
	$sheet->loadXML('<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform" xmlns:php="http://php.net/xsl">'
		. '<xsl:template name="msgbox"/><xsl:template name="jquery_phpgw_i18n"/>'
		. file_get_contents(__DIR__ . '/../src/modules/booking/templates/base/purchase_order_summary.xsl')
		. file_get_contents(__DIR__ . '/../src/modules/booking/templates/base/' . $allocationTemplate)
		. '</xsl:stylesheet>');
	$allocationProcessor = new XSLTProcessor();
	$allocationProcessor->registerPHPFunctions(['lang', 'get_phpgw_info', 'js_lang', 'pretty_timestamp', 'get_phpgw_link']);
	$allocationProcessor->importStylesheet($sheet);
	foreach (['unprocessed', 'readonly', 'editable'] as $state)
	{
		$allocation = ['id' => 3, 'application_id' => 1, 'resources_json' => '[]', 'articles' => $rows, 'article_total' => '1375.00'];
		if ($state !== 'unprocessed') $allocation += ['completed' => 1, 'completed_order_summary' => 1];
		if ($state === 'editable' && $allocationTemplate === 'allocation_edit.xsl') $allocation += ['completed_order_editable' => 1, 'completed_reservation_id' => 20];
		$xml = new DOMDocument();
		$xml->loadXML(phpgwapi_xmlhelper::toXML(['data' => ['allocation' => $allocation,
			'config' => ['activate_application_articles' => 1], 'tax_code_list' => '[]']], 'PHPGW'));
		$html = new DOMDocument();
		$html->loadHTML($allocationProcessor->transformToXML($xml), LIBXML_NOERROR | LIBXML_NOWARNING);
		$xpath = new DOMXPath($html);
		$editable = $state === 'editable' && $allocationTemplate === 'allocation_edit.xsl';
		if (($xpath->query('//*[@id="hospitality_orders_container"]')->length === 1) !== ($state === 'unprocessed')
			|| ($xpath->query('//*[@id="articles_container"]//tbody/tr')->length === 3) !== ($state !== 'unprocessed' && !$editable)
			|| ($xpath->query('//input[@name="completed_reservation_id"]')->length === 1) !== $editable
			|| ($xpath->query('//input[@type="submit" and @disabled]')->length === 1) !== $editable)
		{
			throw new RuntimeException("Allocation $allocationTemplate does not render the $state order state correctly");
		}
	}
}
$duplicate = $lines[0];
$duplicate['line_id'] = 104;
$duplicate['order_id'] = 11;
$rows = (new ArticleHarness())->group([
	['id' => 948, 'parent_mapping_id' => '', 'name' => 'Room', 'unit' => 'day']
], [$lines[0], $duplicate]);
if (array_column($rows, 'line_id') !== [101, 104])
{
	throw new RuntimeException('Lines from different orders were merged');
}

$db = new FakeDatabase();
$orders = new PurchaseHarness($db, $lines);
$snapshot = hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR));
$total = $orders->update_completed_reservation_lines(1, 'event', 3,
	['948_1_9_900.00_0_101', '953_2.3_75_100.00_0_102'], $snapshot, [948]);
if ($total !== 1412.50 || count($db->writes) !== 1 || $db->writes[102][':amount'] !== '230.00'
	|| $db->writes[102][':tax'] !== '57.50')
{
	throw new RuntimeException('The original purchase line or total was not updated correctly');
}
if (!str_contains(end($db->queries), "payment_method_id = 2 AND status = 'new'"))
{
	throw new RuntimeException('Payment updates were not restricted to unprocessed invoices');
}
$parentDb = new FakeDatabase();
(new PurchaseHarness($parentDb, $lines))->update_completed_reservation_lines(1, 'event', 3,
	['948_1_9_800.00_0_101', '953_2_75_100.00_0_102'], $snapshot, [948]);
if (($parentDb->writes[101][':amount'] ?? null) !== '800.00')
{
	throw new RuntimeException('A fixed resource line must still allow price changes');
}

foreach ([
	[['948_1_9_900.00_0_101'], $snapshot],
	[['948_1_9_900.00_0_101', '953_2_75_100.00_0_999'], $snapshot],
	[['948_2_9_900.00_0_101', '953_2_75_100.00_0_102'], $snapshot],
	[['948_0_9_900.00_0_101', '953_2_75_100.00_0_102'], $snapshot],
	[['948_1_9_900.00_0_101', '953_2_75_100.00_0_102'], str_repeat('0', 64)]
] as [$selected, $hash])
{
	try
	{
		$orders->update_completed_reservation_lines(1, 'event', 3, $selected, $hash, [948]);
		throw new RuntimeException('Invalid or stale purchase lines were accepted');
	}
	catch (InvalidArgumentException $expected) {}
}
if ((new PurchaseHarness(new FakeDatabase(), []))->update_completed_reservation_lines(1, 'event', 3, [], null, [948]) !== null)
{
	throw new RuntimeException('Empty orders must preserve manual costs');
}
echo "Completed reservation purchase lines: passed\n";
