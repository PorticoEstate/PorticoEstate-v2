<?php

namespace App\modules\phpgwapi\services
{
	class Settings
	{
		public static array $server = [];

		public static function getInstance(): self
		{
			return new self();
		}

		public function get($name)
		{
			return self::$server;
		}
	}
}

namespace
{
	use App\modules\phpgwapi\services\Settings;

	$root = dirname(__DIR__);
	define('PHPGW_API_INC', $root . '/src/modules/phpgwapi/inc');
	require PHPGW_API_INC . '/class.jasper_wrapper.inc.php';

	function lang($message)
	{
		return $message;
	}

	function expectFailure(callable $action, string $message): void
	{
		try
		{
			$action();
		}
		catch (Exception $e)
		{
			if (str_contains($e->getMessage(), $message))
			{
				return;
			}
			throw $e;
		}
		throw new RuntimeException("Expected failure: {$message}");
	}

	$wrapper = (new ReflectionClass(phpgwapi_jasper_wrapper::class))->newInstanceWithoutConstructor();
	$wrapper->db_user = 'dummy';
	$wrapper->db_pass = 'dummy';
	$wrapper->connection_string = 'jdbc:dummy';
	$logical = $root . '/src/modules/booking/jasper/templates/participants_per_activity.jrxml';
	$v7 = PHPGW_API_INC . '/jasper/v7/src/test/resources/smoke.jrxml';
	Settings::$server = ['temp_dir' => sys_get_temp_dir(), 'jasper_v7_reports' => [$logical => $v7]];

	$pdf = $wrapper->execute('PDF', $logical, "'DUMMY|1'", true);
	if ($pdf['mime'] !== 'application/pdf' || $pdf['filename'] !== 'report_participants_per_activity.pdf'
		|| !str_starts_with($pdf['content'], '%PDF-') || !str_contains($pdf['content'], '%%EOF'))
	{
		throw new RuntimeException('Invalid v7 PDF result');
	}

	$html = $wrapper->execute('XHTML', $logical, '"DUMMY|1"', true);
	if ($html['mime'] !== 'text/html' || !str_contains($html['content'], 'Jasper bridge smoke test'))
	{
		throw new RuntimeException('Invalid v7 XHTML result');
	}
	$xls = $wrapper->execute('XLS', $logical, '', true);
	if ($xls['mime'] !== 'application/vnd.ms-excel'
		|| !str_starts_with($xls['content'], "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1"))
	{
		throw new RuntimeException('Invalid v7 XLS result');
	}
	$csv = $wrapper->execute('CSV', $logical, '', true);
	if ($csv['mime'] !== 'text/csv' || !str_contains($csv['content'], 'Jasper bridge smoke test'))
	{
		throw new RuntimeException('Invalid v7 CSV result');
	}
	$docx = $wrapper->execute('DOCX', $logical, '', true);
	if ($docx['mime'] !== 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
		|| !str_starts_with($docx['content'], "PK\x03\x04"))
	{
		throw new RuntimeException('Invalid v7 DOCX result');
	}
	expectFailure(fn() => $wrapper->execute('INVALID', $logical, '', true), 'Invalid output-type provided');
	Settings::$server['jasper_v7_reports'][$logical] = PHPGW_API_INC . '/jasper/v7/src/test/resources/groovy-smoke.jrxml';
	$groovy = $wrapper->execute('XHTML', $logical, '', true);
	if (!str_contains($groovy['content'], 'Groovy 2'))
	{
		throw new RuntimeException('Invalid v7 Groovy report');
	}

	Settings::$server['jasper_v7_reports'][$logical] = '/missing/report.jrxml';
	expectFailure(fn() => $wrapper->execute('PDF', $logical, '', true), 'template is missing');

	Settings::$server['jasper_v7_reports'][$logical] = $logical;
	expectFailure(fn() => $wrapper->execute('PDF', $logical, '', true), 'Corrupt template');

	Settings::$server['jasper_v7_reports'] = [];
	$legacySource = PHPGW_API_INC . '/jasper/v7/src/test/resources/legacy-smoke.jrxml';
	Settings::$server['jasper_v7_reports'][$legacySource] = $v7;
	$beforeRollback = $wrapper->execute('XHTML', $legacySource, '', true);
	unset(Settings::$server['jasper_v7_reports'][$legacySource]);
	expectFailure(fn() => $wrapper->execute('XHTML', $legacySource, '', true), 'Corrupt template');
	if (!str_contains($beforeRollback['content'], 'Jasper bridge smoke test'))
	{
		throw new RuntimeException('Mapped report must use v7');
	}
	$unmapped = $wrapper->execute('XHTML', $v7, '', true);
	if (!str_contains($unmapped['content'], 'Jasper bridge smoke test'))
	{
		throw new RuntimeException('Unmapped v7 reports must work without a version suffix');
	}

	$tempDir = tempnam(sys_get_temp_dir(), 'jasper-compiled-');
	if ($tempDir === false || !unlink($tempDir) || !mkdir($tempDir))
	{
		throw new RuntimeException('Unable to create compiled-report test directory');
	}
	try
	{
		$v7Compiled = $tempDir . '/modern.jasper';
		$invalidCompiled = $tempDir . '/invalid.jasper';
		foreach ([
			[$v7, $v7Compiled, PHPGW_API_INC . '/jasper/v7/target/dependency/*'],
		] as [$source, $destination, $libraries])
		{
			$command = [
				'java', '-Djava.awt.headless=true', '-cp',
				PHPGW_API_INC . "/jasper/v7/target/test-classes:{$libraries}",
				'CompileToFile', $source, $destination
			];
			$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			if (!is_resource($process))
			{
				throw new RuntimeException('Unable to compile test report');
			}
			fclose($pipes[0]);
			$output = stream_get_contents($pipes[1]);
			fclose($pipes[1]);
			$error = stream_get_contents($pipes[2]);
			fclose($pipes[2]);
			if (proc_close($process) !== 0)
			{
				throw new RuntimeException("Unable to compile test report: {$output}{$error}");
			}
		}

		$unmappedCompiled = $wrapper->execute('XHTML', $v7Compiled, '', true);
		if (!str_contains($unmappedCompiled['content'], 'Jasper bridge smoke test'))
		{
			throw new RuntimeException('Unmapped compiled report must use v7');
		}
		Settings::$server['jasper_v7_reports'][$logical] = $v7Compiled;
		$modernCompiled = $wrapper->execute('XHTML', $logical, '', true);
		if (!str_contains($modernCompiled['content'], 'Jasper bridge smoke test'))
		{
			throw new RuntimeException('Mapped compiled report must use v7');
		}
		$compiledPdf = $wrapper->execute('PDF', $logical, '', true);
		if (!str_starts_with($compiledPdf['content'], '%PDF-') || !str_contains($compiledPdf['content'], '%%EOF'))
		{
			throw new RuntimeException('Invalid compiled v7 PDF');
		}

		if (file_put_contents($invalidCompiled, 'not a compiled report') === false)
		{
			throw new RuntimeException('Unable to create invalid test report');
		}
		expectFailure(fn() => $wrapper->execute('XHTML', $invalidCompiled, '', true), 'Corrupt template');
		Settings::$server['jasper_v7_reports'][$logical] = $invalidCompiled;
		expectFailure(fn() => $wrapper->execute('XHTML', $logical, '', true), 'Corrupt template');
	}
	finally
	{
		foreach ([$tempDir . '/modern.jasper', $tempDir . '/invalid.jasper'] as $file)
		{
			if (is_file($file))
			{
				unlink($file);
			}
		}
		rmdir($tempDir);
	}

	echo "Jasper v7 wrapper: OK\n";
}
