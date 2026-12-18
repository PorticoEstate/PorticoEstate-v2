<?php

namespace League\Flysystem
{
	class Filesystem
	{
		public static $file;
		public static $failure;

		public function __construct($adapter) {}
		public function listContents($path)
		{
			return array(new class {
				public function path() { return Filesystem::$file; }
				public function type() { return 'file'; }
			});
		}
		public function fileSize($path) { return 7; }
		public function read($path) { return 'invoice'; }
		public function fileExists($path) { return true; }
		public function delete($path)
		{
			if (self::$failure === 'delete')
			{
				throw UnableToDeleteFile::atLocation($path);
			}
		}
		public function move($source, $destination)
		{
			if (self::$failure === 'move')
			{
				throw UnableToMoveFile::fromLocationTo($source, $destination);
			}
		}
	}
}

namespace
{
	require __DIR__ . '/../vendor/autoload.php';

	class property_cron_parent
	{
		protected $receipt = array();
	}
	function include_class(...$args) {}

	require __DIR__ . '/../src/modules/property/inc/cron/default/Import_fra_agresso_X205.php';
	require __DIR__ . '/../src/modules/property/inc/cron/default/Import_fra_agresso_X205_BK.php';
	require __DIR__ . '/../src/modules/property/inc/cron/default/Import_fra_agresso_X205_BK_vedlegg.php';

	trait ImportHarness
	{
		public function __construct($directory)
		{
			$this->config = (object) array('config_data' => array(
				'common' => array('method' => 'ftp', 'host' => 'localhost', 'user' => 'test', 'password' => 'test'),
				'import' => array('remote_basedir' => '/', 'local_path' => $directory)
			));
		}
		public function run() { $this->get_files(); }
		public function errors() { return $this->receipt['error'] ?? array(); }
	}
	class SftpImportHarness extends Import_fra_agresso_X205 { use ImportHarness; }
	class FtpImportHarness extends Import_fra_agresso_X205_BK { use ImportHarness; }
	class AttachmentImportHarness extends Import_fra_agresso_X205_BK_vedlegg { use ImportHarness; }

	$directory = sys_get_temp_dir() . '/agresso-import-' . bin2hex(random_bytes(8));
	mkdir($directory);
	try
	{
		foreach (array(
			SftpImportHarness::class => 'Px205.xml',
			FtpImportHarness::class => 'X205.xml',
			AttachmentImportHarness::class => 'Portico.xml'
		) as $class => $filename)
		{
			League\Flysystem\Filesystem::$file = $filename;
			$localFile = $directory . '/' . $filename;

			League\Flysystem\Filesystem::$failure = 'move';
			$import = new $class($directory);
			ob_start();
			$import->run();
			$output = ob_get_clean();
			if (file_exists($localFile) || strpos($output, 'failed to move') === false)
			{
				throw new RuntimeException("$class did not handle a failed archive move");
			}

			League\Flysystem\Filesystem::$failure = 'delete';
			$import = new $class($directory);
			ob_start();
			$import->run();
			ob_end_clean();
			if (count($import->errors()) !== 1 || strpos($import->errors()[0]['msg'], 'Unable to delete') === false)
			{
				throw new RuntimeException("$class did not report a failed archive deletion");
			}
			unlink($localFile);
		}
	}
	finally
	{
		foreach (glob($directory . '/*') as $file)
		{
			unlink($file);
		}
		rmdir($directory);
	}

	echo "Agresso Flysystem import checks passed\n";
}
