<?php

namespace App\modules\booking\repositories {
	class HospitalityOrderRepository
	{
		public static array $orders = [];
		public function getOrdersWithLinesByApplication(int $id): array { return self::$orders; }
	}
}

namespace {
	use App\modules\booking\repositories\HospitalityOrderRepository;
	use App\modules\booking\services\HospitalityOrderDiff;

	require __DIR__ . '/../src/modules/booking/services/HospitalityOrderDiff.php';
	class_alias(HospitalityOrderRepository::class, 'HospitalityOrderRepository');
	class_alias(HospitalityOrderDiff::class, 'HospitalityOrderDiff');

	function lang($key) { return $key; }

	class Sanitizer
	{
		public static array $values = [];
		public static function get_var($key) { return self::$values[$key] ?? null; }
	}

	class PurchaseOrderStub
	{
		public static float $sum = 8937.50;
		public static int $writes = 0;
		public function add_purchase_order($order) { self::$writes++; return 1; }
		public function get_single_purchase_order($id) { return ['sum' => self::$sum]; }
	}

	class EventStub
	{
		public array $saved = [];
		public function update($event) { $this->saved = $event; }
	}

	class CompletedOrderStub
	{
		public ?float $total = 1412.50;
		public string $failure = '';
		public array $arguments = [];
		public array $cost = [];
		public $refreshed = null;
		public function lock_for_order_update($id, $type, $reservationId)
		{
			$this->arguments['lock'] = [$id, $type, $reservationId];
			if ($this->failure === 'exported') throw new \InvalidArgumentException('This reservation has already been exported.');
			return ['exported' => 42];
		}
		public function update_order_lines(...$args)
		{
			$this->arguments['lines'] = $args;
			if ($this->failure === 'stale') throw new \InvalidArgumentException('The purchase order has changed. Reload the page and try again.');
			return $this->total;
		}
		public function refresh_export_totals($id) { $this->refreshed = $id; }
		public function update_order_cost($id, $cost) { $this->cost = [':cost' => $cost, ':id' => $id]; }
	}

	class EventDatabaseStub
	{
		public bool $committed = false;
		public bool $aborted = false;
		public function transaction_begin() {}
		public function transaction_commit() { return $this->committed = true; }
		public function transaction_abort() { $this->aborted = true; }
	}

	class Db
	{
		public static $instance;
		public static function getInstance() { return self::$instance; }
	}

	class EventSaveHarness
	{
		public $sopurchase_order;
		public $bo;
		public $completed;
		public $db;
		public bool $hasInvoiceData = true;
		public array $history = [];
		public function __construct()
		{
			$this->sopurchase_order = new PurchaseOrderStub();
			$this->bo = new EventStub();
			$this->completed = new CompletedOrderStub();
			$this->db = new EventDatabaseStub();
		}
		public function add_cost_history(&$event, $comment, $cost) { $this->history[] = $cost; }
		public function extract_and_validate($event) { $event['cost'] = (float)$_POST['cost']; return [$event, []]; }

		public function run(array $orders, bool $articles, array $selected, float $posted, bool $completed = false, bool $editing = false, bool $allowed = true): array
		{
			$source = file_get_contents(__DIR__ . '/../src/modules/booking/inc/class.uievent.inc.php');
			$calculationStart = strpos($source, "\t\t\$hospitality_cost_ore = 0;");
			$extractStart = strpos($source, "\t\tif (\$_SERVER['REQUEST_METHOD'] == 'POST')\n\t\t{\n\t\t\tlist(\$event, \$errors) = \$this->extract_and_validate(\$event);");
			$calculationEnd = strpos($source, "\t\tif (\$event['description'])", $calculationStart);
			$saveStart = strpos($source, "\t\t\t\t\tif (!\$completed_order_summary)", $calculationEnd);
			$saveEnd = strpos($source, "\n\n\t\t\t\t\tif (!\$errors)", $saveStart);
			if ($extractStart === false || $calculationStart === false || $calculationEnd === false || $saveStart === false || $saveEnd === false)
			{
				throw new \RuntimeException('Event cost blocks not found');
			}
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_POST['cost_orig'] = '8937.50';
			$_POST['cost'] = $posted;
			$config = ['activate_application_articles' => $articles];
			$event = ['application_id' => 1, 'cost' => $posted, 'customer_organization_number' => $this->hasInvoiceData ? '123456789' : '', 'customer_ssn' => ''];
			$completed_order_summary = $articles && $completed;
			$completed_order_edit_requested = $editing ? 20 : 0;
			$can_edit_completed_order = $allowed;
			$completed_reservation = ['id' => 20];
			$completed_bo = (object)['so' => $this->completed];
			$db = $this->db;
			Db::$instance = $this->db;
			$order_resources = [7];
			$order_application_id = 1;
			$stored_cost = $completed ? 11387.50 : $posted;
			$errors = [];
			$id = 1;
			Sanitizer::$values = ['selected_articles' => $selected, 'cost_comment' => '', 'order_snapshot' => 'snapshot'];
			HospitalityOrderRepository::$orders = $orders;
			eval(substr($source, $extractStart, $calculationEnd - $extractStart));
			if (empty($errors))
			{
				eval(substr($source, $saveStart, $saveEnd - $saveStart));
			}
			return [$this->bo->saved, $errors, $this->history];
		}
	}

	$sourceSave = new EventStub();
	function createObject($name)
	{
		global $sourceSave;
		return $name === 'booking.sopurchase_order' ? new PurchaseOrderStub() : $sourceSave;
	}

	$orders = [
		['status' => 'pending', 'lines' => [['amount' => '360.00', 'tax_percent' => 25], ['amount' => '1600.00', 'tax_percent' => 25]]],
		['status' => 'cancelled', 'lines' => [['amount' => '500.00', 'tax_percent' => null]]],
	];
	[$event, $errors, $history] = (new EventSaveHarness())->run($orders, true, ['1_1_75_1'], 11387.50);
	if ($errors !== [] || $event['cost'] !== 11387.50 || $history !== [11387.50])
	{
		throw new \RuntimeException('Combined cost was not saved');
	}

	[$event, $errors] = (new EventSaveHarness())->run($orders, false, [], 7000.00);
	if ($errors !== [] || $event['cost'] !== 7000.00)
	{
		throw new \RuntimeException('Manual cost was not preserved');
	}

	$billedOrders = $orders;
	$billedOrders[0]['billed'] = 1;
	PurchaseOrderStub::$sum = 8937.50;
	[$saved, $errors] = (new EventSaveHarness())->run($billedOrders, true, ['1_1_75_1'], 11387.50);
	if ($errors !== [] || ($saved['cost'] ?? null) !== 11387.50)
	{
		throw new \RuntimeException('Billed hospitality was omitted from event cost');
	}
	PurchaseOrderStub::$writes = 0;
	[$saved, $errors, $history] = (new EventSaveHarness())->run($billedOrders, true, ['1_2_75_1'], 1.00, true);
	if ($errors !== [] || ($saved['cost'] ?? null) !== 11387.50 || $history !== [] || PurchaseOrderStub::$writes !== 0)
	{
		throw new \RuntimeException('Saving a completed event must not rewrite its billed purchase orders');
	}
	$editable = new EventSaveHarness();
	[$saved, $errors, $history] = $editable->run($billedOrders, true, ['948_1_9_900_0_101', '953_2_75_100_0_102'], 1.00, true, true);
	if ($errors || $saved['cost'] !== 1412.50 || $editable->completed->cost !== [':cost' => 1412.50, ':id' => 20]
		|| !$editable->db->committed || $editable->completed->refreshed !== 42
		|| $editable->completed->arguments['lines'] !== [1, 'event', 1, [7], ['948_1_9_900_0_101', '953_2_75_100_0_102'], 'snapshot']
		|| $history !== [1412.50] || PurchaseOrderStub::$writes !== 0)
	{
		throw new \RuntimeException('Editable completed event was not updated atomically');
	}
	foreach (['exported', 'stale'] as $failure)
	{
		$editable = new EventSaveHarness();
		$editable->completed->failure = $failure;
		[$saved, $errors] = $editable->run($billedOrders, true, ['948_1_9_900_0_101'], 1.00, true, true);
		if (!isset($errors['global']) || $saved || !$editable->db->aborted || $editable->db->committed)
		{
			throw new \RuntimeException("The $failure completed order was not rejected");
		}
	}
	$editable = new EventSaveHarness();
	$editable->completed->total = null;
	[$saved, $errors] = $editable->run([], true, [], 7000.00, true, true);
	if ($errors || $saved['cost'] !== 7000.00 || $editable->completed->cost[':cost'] !== 7000.00)
	{
		throw new \RuntimeException('An empty completed order must preserve manual costs');
	}
	$editable = new EventSaveHarness();
	[$saved, $errors] = $editable->run([], true, [], 7000.00, true, true, false);
	if (!isset($errors['global']) || $saved || $editable->db->committed)
	{
		throw new \RuntimeException('Unauthorized completed order edits must be rejected');
	}
	$editable = new EventSaveHarness();
	[$saved, $errors] = $editable->run([], false, [], 7000.00, false, true);
	if (!isset($errors['global']) || $saved || $editable->db->committed)
	{
		throw new \RuntimeException('An editor submission must not rewrite an event that is no longer completed');
	}
	$editable = new EventSaveHarness();
	$editable->hasInvoiceData = false;
	[$saved, $errors] = $editable->run([], true, [], 0.00, true, true);
	if (!isset($errors['global']) || $saved || !$editable->db->aborted)
	{
		throw new \RuntimeException('The calculated order total must be checked against invoice data');
	}
	$orders[0]['lines'][0]['tax_percent'] = null;
	[$event, $errors] = (new EventSaveHarness())->run($orders, true, ['1_1_75_1'], 11387.50);
	if (!isset($errors['cost']) || $event !== [])
	{
		throw new \RuntimeException('Invalid hospitality VAT did not block saving');
	}
	echo "Event hospitality save: passed\n";
}
