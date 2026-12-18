<?php

namespace App\modules\phpgwapi\services {
	class Cache
	{
		public static array $messages = [];
		public static array $order = [];
		public static function session_get(...$args) { return self::$order; }
		public static function message_set($message, $type) { self::$messages[] = [$message, $type]; }
	}
}

namespace {
	use App\modules\phpgwapi\services\Cache;

	class phpgw { public static function import_class($name) {} }
	class booking_unauthorized_exception extends \Exception {}
	class TemplateRedirect extends \Exception {}
	class TemplatePreview extends \Exception {}
	class booking_uicommon
	{
		protected $bo;
		public static function handleJsonPost() { return false; }
		public static function redirect($args) { throw new TemplateRedirect(); }
		protected function current_account_fullname() { return 'Test'; }
		protected function flash_form_errors($errors) { throw new TemplatePreview(); }
	}
	class Sanitizer
	{
		public static function get_var($name, $type = null, $source = 'REQUEST', $default = null)
		{
			$values = $source === 'GET' ? $_GET : $_POST;
			$value = $values[$name] ?? $default;
			return $type === 'bool' ? (bool)$value : $value;
		}
	}
	class phpgwapi_datetime
	{
		public static function date_to_timestamp($date) { return strtotime($date); }
	}
	function extract_values($values, $fields) { return array_intersect_key($values, array_flip($fields)); }
	function array_set_default(&$values, $key, $value) { $values[$key] ??= $value; }
	function lang($text, ...$args)
	{
		foreach ($args as $i => $arg) $text .= ' [' . ($i + 1) . ': ' . $arg . ']';
		return $text;
	}
	function createObject($name) { return SeriesTemplateHarness::$orders; }

	require __DIR__ . '/../src/modules/booking/inc/class.uiallocation.inc.php';

	class SeriesTemplateHarness extends booking_uiallocation
	{
		public static $orders;
		public $seasons;
		public $allocations;
		public function __construct()
		{
			$this->fields = ['resources', 'cost', 'building_id', 'season_id', 'organization_id', 'from_', 'to_', 'application_id'];
			$this->bo = $this->allocations = new class {
				public $so;
				public array $saved = [];
				public array $invalid = [];
				public int $validations = 0;
				public function __construct()
				{
					$this->so = new class {
						public function next_allocation_group_id() { return 100; }
						public function update_id_string(...$args) {}
					};
				}
				public function validate($allocation)
				{
					$this->validations++;
					return $this->validations > 1 && in_array(substr($allocation['from_'], 0, 10), $this->invalid)
						? ['allocation' => ['Conflict']] : [];
				}
				public function add($allocation)
				{
					$this->saved[] = $allocation;
					return ['id' => count($this->saved)];
				}
				public function update($allocation) { $this->saved[$allocation['id'] - 1] = $allocation; }
			};
			$this->season_bo = $this->seasons = new class {
				public $so_wtemplate_alloc;
				public array $saved = [];
				public array $invalid = [];
				public array $denied = [];
				public array $dbFailures = [];
				public function __construct()
				{
					$this->so_wtemplate_alloc = new class {
						public $db;
						public function __construct()
						{
							$this->db = new class {
								public bool $Exception_On_Error = false;
								public int $aborts = 0;
								public function transaction_abort() { $this->aborts++; }
							};
						}
						public function get_db() { return $this->db; }
					};
				}
				public function read_single($id)
				{
					return ['id' => 10, 'from_' => '2026-12-01', 'to_' => '2026-12-31'];
				}
				public function read($params) { return ['results' => [['id' => 20, 'resources' => [7, 8]]]]; }
				public function authorize_write($id)
				{
					if (in_array($id, $this->denied)) throw new booking_unauthorized_exception();
				}
				public function validate_wtemplate_alloc($template)
				{
					return in_array($template['season_id'], $this->invalid) ? ['overlaps' => ['Template conflict']] : [];
				}
				public function add_wtemplate_alloc($template)
				{
					if (in_array($template['season_id'], $this->dbFailures)) throw new \PDOException('Simulated template conflict');
					$this->saved[] = $template;
				}
			};
			$this->sopurchase_order = self::$orders = new class {
				public array $created = [];
				public array $lines = [];
				public bool $fromApplication = false;
				public function copy_purchase_order_from_application(...$args) { return $this->fromApplication ? 50 : null; }
				public function get_single_purchase_order($id) { return ['lines' => $this->lines, 'sum' => 375.5]; }
				public function add_purchase_order($order) { $this->created[] = $order; }
				public function get_purchase_order($app, $type, $id) { return ['lines' => $this->lines]; }
			};
		}
		public function templates(array $allocations) { $this->save_series_templates($allocations); }
	}

	function check($condition, $message)
	{
		if (!$condition) throw new \RuntimeException($message);
	}
	function runSeries(SeriesTemplateHarness $ui, array $post = [])
	{
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET = ['skip_conflicts' => 1];
		$_POST = array_merge([
			'step' => 2, 'season_id' => 10, 'building_id' => 1,
			'organization_id' => 3, 'resources' => [7, 8], 'cost' => 0,
			'from_' => '2026-12-14 18:00', 'to_' => '2026-12-14 19:30',
			'weekday' => 'monday', 'field_interval' => 1,
			'repeat_until' => '2027-01-11', 'outseason' => '',
		], $post);
		try { $ui->add(); }
		catch (TemplateRedirect $e) { return; }
		catch (TemplatePreview $e)
		{
			check($_POST['step'] === 1, 'Only the preview should render instead of redirecting');
			return;
		}
		throw new \RuntimeException('Expected create to redirect');
	}

	$ui = new SeriesTemplateHarness();
	runSeries($ui);
	check(count($ui->allocations->saved) === 5 && count($ui->seasons->saved) === 2,
		'Save only one template per season, not one per occurrence');
	$template = $ui->seasons->saved[0];
	check($template['season_id'] === 10 && $ui->seasons->saved[1]['season_id'] === 20
		&& $template['organization_id'] === 3 && $template['resources'] === [7, 8]
		&& $template['wday'] === 1 && $template['from_'] === '18:00:00'
		&& $template['to_'] === '19:30:00' && $template['cost'] === 0,
		'Weekly slot must retain organization, resources, weekday, times and cost');
	check(!array_key_exists('allocation_group_id', $template) && !array_key_exists('application_id', $template),
		'Templates must not retain series or application identity');

	$ui = new SeriesTemplateHarness();
	runSeries($ui, ['step' => 1]);
	check(!$ui->allocations->saved && !$ui->seasons->saved, 'Preview must not create templates or allocations');

	$ui = new SeriesTemplateHarness();
	Cache::$order = ['lines' => [['article_mapping_id' => 99]]];
	SeriesTemplateHarness::$orders->lines = [[
		'article_mapping_id' => 99, 'quantity' => 2, 'tax_code' => 9,
		'overridden_unit_price' => 125.5, 'parent_mapping_id' => 4,
	]];
	runSeries($ui, ['field_interval' => 2, 'cost' => 251]);
	check(count($ui->allocations->saved) === 3 && count($ui->seasons->saved) === 2
		&& count(SeriesTemplateHarness::$orders->created) === 3,
		'Multi-week series with manually selected articles must also save templates');
	check(json_decode($ui->seasons->saved[0]['articles'], true) === ['99_2_9_125.5_4']
		&& $ui->seasons->saved[0]['cost'] === 251,
		'Articles must use the existing template encoding');

	$ui = new SeriesTemplateHarness();
	SeriesTemplateHarness::$orders->fromApplication = true;
	SeriesTemplateHarness::$orders->lines = [[
		'article_mapping_id' => 99, 'quantity' => 3, 'tax_code' => 9,
		'overridden_unit_price' => 100, 'parent_mapping_id' => 0,
	]];
	runSeries($ui, ['application_id' => 42]);
	check($ui->seasons->saved[0]['cost'] === 375.5
		&& json_decode($ui->seasons->saved[0]['articles'], true) === ['99_3_9_100_0'],
		'Application-derived series must retain their saved price and purchase order');

	Cache::$order = [];
	Cache::$messages = [];
	$ui = new SeriesTemplateHarness();
	$ui->seasons->invalid = [10];
	runSeries($ui);
	check(count($ui->allocations->saved) === 5 && count($ui->seasons->saved) === 1
		&& $ui->seasons->saved[0]['season_id'] === 20 && count(Cache::$messages) === 1
		&& str_contains(Cache::$messages[0][0], 'Template conflict'),
		'Template conflicts must warn without stopping allocations or other seasons');

	Cache::$messages = [];
	$ui = new SeriesTemplateHarness();
	$ui->seasons->denied = [10];
	runSeries($ui);
	check(count($ui->allocations->saved) === 5 && count($ui->seasons->saved) === 1
		&& count(Cache::$messages) === 1, 'Template writes must respect season permissions');

	Cache::$messages = [];
	$ui = new SeriesTemplateHarness();
	$ui->seasons->dbFailures = [10];
	runSeries($ui);
	check(count($ui->allocations->saved) === 5 && count($ui->seasons->saved) === 1
		&& count(Cache::$messages) === 1 && $ui->seasons->so_wtemplate_alloc->db->aborts === 1
		&& !$ui->seasons->so_wtemplate_alloc->db->Exception_On_Error,
		'Database template failure must roll back only the template, warn and restore error mode');

	$ui = new SeriesTemplateHarness();
	$ui->allocations->invalid = ['2027-01-04', '2027-01-11'];
	runSeries($ui);
	check(count($ui->seasons->saved) === 1 && $ui->seasons->saved[0]['season_id'] === 10,
		'Do not save a template for a season receiving no allocations');

	$ui = new SeriesTemplateHarness();
	runSeries($ui, ['repeat_until' => '2026-12-01']);
	check(!$ui->allocations->saved && !$ui->seasons->saved, 'Empty series must not create templates');

	$ui = new SeriesTemplateHarness();
	runSeries($ui, ['repeat_until' => '']);
	check(count($ui->allocations->saved) === 1 && !$ui->seasons->saved,
		'Single allocations must not create templates');

	echo "Allocation series templates: OK\n";
}
