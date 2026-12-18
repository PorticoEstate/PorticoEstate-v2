<?php

require __DIR__ . '/../vendor/autoload.php';

class phpgw
{
	public static function import_class($name) {}
}

function lang($message, ...$args)
{
	return $message;
}

require __DIR__ . '/../src/modules/property/inc/export/default/Agresso_X114';

class TransferConnection
{
	public $fail = false;
	public $writes = array();

	public function write($path, $contents)
	{
		if ($this->fail)
		{
			throw League\Flysystem\UnableToWriteFile::atLocation($path);
		}
		$this->writes[$path] = $contents;
	}
}

class TransferLog
{
	public $entries = array();

	public function log_transaction($batch, $voucher, $message)
	{
		$this->entries[] = $message;
	}
}

class TransferHarness extends export_conv
{
	public function __construct($connection, $log)
	{
		$this->connection = $connection;
		$this->soXport = $log;
		$this->config = (object) array('config_data' => array(
			'common' => array('method' => 'ssh'),
			'export' => array('remote_basedir' => '/remote')
		));
	}

	public function send($filename)
	{
		return $this->transfer($filename, 1, array(2));
	}
}

$connection = new TransferConnection();
$log = new TransferLog();
$export = new TransferHarness($connection, $log);
$filename = tempnam(sys_get_temp_dir(), 'agresso-');
file_put_contents($filename, 'invoice');

try
{
	if (!$export->send($filename) || $connection->writes[basename($filename)] !== 'invoice'
		|| $log->entries !== array('Invoice transferred %1 to Agresso'))
	{
		throw new RuntimeException('Successful Flysystem transfer was not recorded correctly');
	}

	$connection->fail = true;
	if ($export->send($filename) || file_exists($filename)
		|| $log->entries[1] !== 'Failed to transfere %1 to Agresso')
	{
		throw new RuntimeException('Failed Flysystem transfer was not handled correctly');
	}
}
finally
{
	if (file_exists($filename))
	{
		unlink($filename);
	}
}

echo "Agresso Flysystem transfer checks passed\n";
