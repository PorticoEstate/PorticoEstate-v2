<?php

namespace App\modules\phpgwapi\services {
	class Settings
	{
		public static $instance;
		public $values = [];
		public static function getInstance() { return self::$instance ?? (self::$instance = new self()); }
		public function get($name) { return $this->values[$name] ?? null; }
		public function update($name, $value) { $this->values[$name] = $value; }
	}
}

namespace {
	use App\modules\phpgwapi\services\Settings;

	class phpgw { public static function import_class($name) {} }
	class phpgwapi_css { public static function getInstance() { return new self(); } }
	class phpgwapi_js
	{
		public static $instance;
		public $files = [];
		public $code = [];
		public static function getInstance() { return self::$instance ?? (self::$instance = new self()); }
		public function add_url_file($url) {}
		public function validate_file($package, $file) { $this->files[] = [$package, $file]; return true; }
		public function add_code($name, $code) { $this->code[] = $code; }
	}

	define('PHPGW_SERVER_ROOT', dirname(__DIR__) . '/src/modules');
	require PHPGW_SERVER_ROOT . '/phpgwapi/inc/class.jquery.inc.php';
	require PHPGW_SERVER_ROOT . '/phpgwapi/inc/class.uicommon_jquery.inc.php';

	function check($condition, $message)
	{
		if (!$condition) throw new \RuntimeException($message);
	}

	$settings = Settings::getInstance();
	$settings->values = [
		'server' => ['default_lang' => 'en'],
		'flags' => ['currentapp' => 'admin'],
		'user' => ['preferences' => ['common' => ['rteditor' => 'ckeditor', 'lang' => 'no']]]
	];
	phpgwapi_uicommon_jquery::rich_text_editor(['first', 'second']);
	$js = phpgwapi_js::getInstance();
	check(count($js->code) === 2, 'Legacy preference must initialize both editors');
	check(strpos($js->code[0], 'document.getElementById("first")') !== false, 'First target is missing');
	check(strpos($js->code[1], 'document.getElementById("second")') !== false, 'Second target is missing');
	check(strpos($js->code[0], 'language: "nb-NO"') !== false, 'Norwegian language pack not selected');
	check(in_array(['tinymce', 'tinymce.min'], $js->files, true), 'TinyMCE script not loaded');

	$settings->values['user']['preferences']['common'] = ['rteditor' => 'tinymce', 'lang' => 'en'];
	$js->code = [];
	phpgwapi_uicommon_jquery::rich_text_editor('summary');
	check(count($js->code) === 1 && strpos($js->code[0], 'document.getElementById("summary")') !== false, 'TinyMCE preference not initialized');
	check(strpos($js->code[0], 'language:') === false, 'English should use the built-in language');
	if (in_array('--emit', $argv, true))
	{
		echo $js->code[0];
		exit;
	}

	$settings->values['user']['preferences']['common']['rteditor'] = 'none';
	$js->code = [];
	phpgwapi_uicommon_jquery::rich_text_editor('summary');
	check($js->code === [], 'None preference should not initialize TinyMCE');

	$test = [];
	require PHPGW_SERVER_ROOT . '/phpgwapi/setup/tables_update.inc.php';
	check(in_array('0.9.17.571', $test, true) && function_exists('phpgwapi_upgrade0_9_17_571'), 'Preference migration is not registered');
	$db = new class {
		public $committed = false;
		public function transaction_begin() {}
		public function transaction_commit() { return $this->committed = true; }
	};
	$proc = new class($db) {
		public $m_odb;
		public $sql;
		public function __construct($db) { $this->m_odb = $db; }
		public function query($sql) { $this->sql = $sql; }
	};
	check(phpgwapi_upgrade0_9_17_571($proc) === '0.9.17.572' && $db->committed, 'Preference migration failed');
	check(strpos($proc->sql, "preference_app = 'common'") !== false && strpos($proc->sql, "= 'ckeditor'") !== false, 'Preference migration is not scoped to legacy common preferences');
	echo "TinyMCE integration tests passed\n";
}
