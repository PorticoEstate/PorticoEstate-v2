<?php

namespace App\Database {
	class Db
	{
		public static $instance;
		public bool $committed = false;
		public bool $aborted = false;
		public static function getInstance() { return self::$instance; }
		public function transaction_begin() {}
		public function transaction_commit() { return $this->committed = true; }
		public function transaction_abort() { $this->aborted = true; }
	}
}

namespace {
	use App\Database\Db;

	class Sanitizer
	{
		public static function get_var($name)
		{
			return ['selected_articles' => ['948_1_9_900_0_101', '953_2_75_100_0_102'],
				'order_snapshot' => 'snapshot', 'cost_comment' => ''][$name] ?? null;
		}
	}

	class CompletedAllocationOrder
	{
		public ?float $total = 1412.50;
		public string $failure = '';
		public array $arguments = [];
		public array $cost = [];
		public $refreshed;
		public function lock_for_order_update($id, $type, $reservationId)
		{
			$this->arguments['lock'] = [$id, $type, $reservationId];
			if ($this->failure === 'exported') throw new \InvalidArgumentException('exported');
			return ['exported' => 42];
		}
		public function update_order_lines(...$args)
		{
			$this->arguments['lines'] = $args;
			if ($this->failure === 'stale') throw new \InvalidArgumentException('stale');
			return $this->total;
		}
		public function update_order_cost($id, $cost) { $this->cost = [$id, $cost]; }
		public function refresh_export_totals($id) { $this->refreshed = $id; }
	}

	class AllocationSaveHarness
	{
		public $bo;
		public $completed;
		public $db;
		public array $history = [];
		public function __construct()
		{
			$this->bo = new class {
				public array $saved = [];
				public function update($allocation) { $this->saved = $allocation; }
			};
			$this->completed = new CompletedAllocationOrder();
			$this->db = new Db();
			Db::$instance = $this->db;
		}
		public function add_cost_history(&$allocation, $comment, $cost) { $this->history[] = $cost; }
		public function compile_purchase_order(...$args) { throw new \RuntimeException('Completed order was rebuilt'); }
		public function cascade_group_price(...$args) { throw new \RuntimeException('Completed order was cascaded'); }

		public function run(bool $editing, float $posted): array
		{
			$source = file_get_contents(__DIR__ . '/../src/modules/booking/inc/class.uiallocation.inc.php');
			$start = strpos($source, "\t\t\t\t\t\tif (\$completed_order_summary)\n", strpos($source, 'public function edit()'));
			$end = strpos($source, "\n\t\t\t\t\t\t\$this->bo->so->update_id_string", $start);
			if ($start === false || $end === false) throw new \RuntimeException('Allocation save block not found');
			$completed_order_summary = true;
			$completed_order_edit_requested = $editing ? 20 : 0;
			$completed_bo = (object)['so' => $this->completed];
			$order_application_id = 1;
			$order_resources = [7];
			$stored_cost = 1375.00;
			$id = 3;
			$allocation = ['id' => 3, 'cost' => $editing ? $posted : $stored_cost, 'allocation_group_id' => 10];
			$error = null;
			try
			{
				eval(substr($source, $start, $end - $start));
			}
			catch (\InvalidArgumentException $e)
			{
				$error = $e->getMessage();
			}
			return [$this->bo->saved, $error];
		}
	}

	$save = new AllocationSaveHarness();
	[$allocation, $error] = $save->run(true, 1.00);
	if ($error || $allocation['cost'] !== 1412.50 || $save->completed->cost !== [20, 1412.50]
		|| $save->completed->arguments['lock'] !== [20, 'allocation', 3]
		|| $save->completed->arguments['lines'] !== [1, 'allocation', 3, [7],
			['948_1_9_900_0_101', '953_2_75_100_0_102'], 'snapshot']
		|| !$save->db->committed || $save->completed->refreshed !== 42 || $save->history !== [1412.50])
	{
		throw new \RuntimeException('Completed allocation orders were not saved atomically');
	}
	foreach (['exported', 'stale'] as $failure)
	{
		$save = new AllocationSaveHarness();
		$save->completed->failure = $failure;
		[$allocation, $error] = $save->run(true, 1.00);
		if ($error !== $failure || $allocation || !$save->db->aborted || $save->db->committed)
		{
			throw new \RuntimeException("The $failure completed allocation was not rejected");
		}
	}
	$save = new AllocationSaveHarness();
	$save->completed->total = null;
	[$allocation, $error] = $save->run(true, 700.00);
	if ($error || $allocation['cost'] !== 700.00 || $save->completed->cost !== [20, 700.00])
	{
		throw new \RuntimeException('An empty completed order must preserve manual costs');
	}
	$save = new AllocationSaveHarness();
	[$allocation, $error] = $save->run(false, 1.00);
	if ($error || $allocation['cost'] !== 1375.00 || $save->completed->cost || $save->db->committed)
	{
		throw new \RuntimeException('Read-only completed orders must preserve their cost');
	}

	class phpgw { public static function import_class($name) {} }
	class booking_uicommon
	{
		protected $bo;
		protected function current_account_fullname() { return 'Test'; }
	}
	require __DIR__ . '/../src/modules/booking/inc/class.uiallocation.inc.php';

	class AllocationCascadeHarness extends booking_uiallocation
	{
		public array $skipped = [];
		public function __construct()
		{
			$this->bo = new class {
				public $so;
				public array $updated = [];
				public function __construct()
				{
					$this->so = new class {
						public array $updated = [];
						public function get_unlocked_group_member_ids(...$args) { return [2, 3]; }
						public function get_locked_group_member_ids(...$args) { return [4, 5]; }
						public function update_price_only($id, ...$args) { $this->updated[] = $id; }
					};
				}
				public function read_single($id) { return ['id' => $id, 'completed' => in_array($id, [2, 4])]; }
				public function update($member) { $this->updated[] = $member['id']; }
			};
			$this->sopurchase_order = new class {
				public array $copied = [];
				public function get_purchase_order(...$args) { return ['order_id' => 10, 'lines' => [['id' => 1]]]; }
				public function cascade_order_to_allocation($order, $application, $id)
				{
					$this->copied[] = $id;
					return ['status' => 'written', 'sum' => 100];
				}
			};
		}
		protected function add_cost_history(&$allocation, $comment = '', $cost = '0.00') {}
		protected function report_cascade_skips($skipped) { $this->skipped = $skipped; }
		public function verify()
		{
			$moved = $this->cascade_group_price(1, 1, 100, null, true, 1, true);
			if ($moved !== [3, 5] || $this->sopurchase_order->copied !== [3, 5]
				|| $this->bo->updated !== [3] || $this->bo->so->updated !== [5]
				|| $this->skipped !== [2 => 'skipped_completed', 4 => 'skipped_completed'])
			{
				throw new \RuntimeException('Price cascades must not alter completed allocations');
			}
		}
	}
	(new AllocationCascadeHarness())->verify();
	echo "Completed allocation order save: passed\n";
}
