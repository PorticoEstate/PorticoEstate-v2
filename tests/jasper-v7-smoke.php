<?php

$root = dirname(__DIR__);
$jasper = $root . '/src/modules/phpgwapi/inc/jasper';
$v7 = $jasper . '/v7';
$config = tempnam(sys_get_temp_dir(), 'jasper-test-');
if ($config === false)
{
	throw new RuntimeException('Unable to create Jasper test configuration');
}

try
{
	$source = htmlspecialchars($v7 . '/src/test/resources/smoke.jrxml', ENT_QUOTES | ENT_XML1, 'UTF-8');
	if (file_put_contents($config, "<JasperConfig><Reports><Report name=\"smoke\" source=\"{$source}\"/></Reports></JasperConfig>") === false)
	{
		throw new RuntimeException('Unable to write Jasper test configuration');
	}

	$checks = [
		'PDF' => static fn($output) => str_starts_with($output, '%PDF-'),
		'CSV' => static fn($output) => str_contains($output, 'Jasper bridge smoke test'),
		'XLS' => static fn($output) => str_starts_with($output, "\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1"),
		'XHTML' => static fn($output) => str_contains($output, 'Jasper bridge smoke test'),
		'DOCX' => static fn($output) => str_starts_with($output, "PK\x03\x04"),
	];
	foreach ($checks as $format => $check)
	{
		$command = [
			'java', '-Djava.awt.headless=true', '-cp', "{$v7}/target/classes:{$v7}/target/dependency/*",
			'JasperEngine', '-p', 'DUMMY|1', '-t', $format, '-n', 'smoke', '-d', 'jdbc:dummy',
			'-u', 'dummy', '-P', 'dummy', $config
		];
		$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $jasper . '/bin');
		if (!is_resource($process))
		{
			throw new RuntimeException("Unable to start {$format} report");
		}
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[2]);
		$status = proc_close($process);
		if ($status !== 0 || !$check($output))
		{
			throw new RuntimeException("{$format} report failed (exit {$status}): {$error}");
		}
		if ($format === 'PDF')
		{
			$tagCheck = proc_open([
				'java', '-cp', "{$v7}/target/test-classes:{$v7}/target/dependency/*", 'UntaggedPdfCheck'
			], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tagPipes);
			if (!is_resource($tagCheck))
			{
				throw new RuntimeException('Unable to start PDF structure check');
			}
			$written = fwrite($tagPipes[0], $output);
			fclose($tagPipes[0]);
			$tagOutput = stream_get_contents($tagPipes[1]);
			fclose($tagPipes[1]);
			$tagError = stream_get_contents($tagPipes[2]);
			fclose($tagPipes[2]);
			if (proc_close($tagCheck) !== 0 || $written !== strlen($output))
			{
				throw new RuntimeException("PDF structure check failed: {$tagOutput}{$tagError}");
			}
		}
		echo "{$format}: OK\n";
	}
}
finally
{
	unlink($config);
}
