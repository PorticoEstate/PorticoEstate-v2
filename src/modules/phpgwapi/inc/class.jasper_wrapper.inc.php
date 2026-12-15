<?php

use App\modules\phpgwapi\services\Settings;
use App\Database\Db;


// Java-bin path
//define('JAVA_BIN', '/usr/bin/java');
define('JAVA_BIN', 'java');

// path to JasperEngine.class
define('JASPER_BIN', PHPGW_API_INC . '/jasper/bin/');

# path to the Jasper libraries
# N.B. should always end with a /
define('JASPER_LIBS', PHPGW_API_INC . '/jasper/lib/');

class phpgwapi_jasper_wrapper
{

	var $java_classpath, $db_user, $db_pass, $connection_string;
	public function __construct()
	{
		$serverSettings = Settings::getInstance()->get('server');
		
		if (stristr(PHP_OS, 'WIN'))
		{
			$sep = ';'; // Win 
		}
		else
		{
			$sep = ':'; // Other
		}

		$java_classpath = "{$sep}.{$sep}";
		foreach (glob(JASPER_LIBS . "*.jar") as $filename)
		{
			$java_classpath .=  $filename . $sep;
		}
		$this->java_classpath = $java_classpath;

		$_key = $serverSettings['setup_mcrypt_key'];
		$_iv  = $serverSettings['mcrypt_iv'];
		$crypto = createObject('phpgwapi.crypto', array($_key, $_iv));

		$db_config = Db::getInstance()->get_config();
		$db_host = $crypto->decrypt($db_config['db_host']);
		$db_port =  $crypto->decrypt($db_config['db_port']);
		$db_name = $crypto->decrypt($db_config['db_name']);
		$this->db_user = $crypto->decrypt($db_config['db_user']);
		$this->db_pass = $crypto->decrypt($db_config['db_pass']);
		$this->connection_string = "";

		if ($db_config['db_type'] == "postgres")
		{
			$db_port = $db_port ? $db_port : '5432';
			$this->connection_string = "jdbc:postgresql://{$db_host}:{$db_port}/{$db_name}";
		}
		elseif ($db_config['db_type'] == "mysql")
		{
			$db_port = $db_port ? $db_port : '3306';
			$this->connection_string = "jdbc:mysql://{$db_host}:{$db_port}/{$db_name}";
		}
	}

	/**
	 * create jasper config information used for input for executing the report
	 *
	 * @param string $report_source full path to the JRXML or compiled Jasper report
	 *
	 * @return array Array with referense to the config-file and report name
	 */

	protected static function _create_jasper_info($report_source, $template_source = null)
	{
		$info				= pathinfo($report_source);
		$base_name 			= basename($report_source, '.' . $info['extension']);
		$report_name 		= "report_{$base_name}";

		$memory = xmlwriter_open_memory();
		xmlwriter_start_document($memory, '1.0', 'UTF-8');
		xmlwriter_start_element($memory, 'JasperConfig'); // <JasperConfig>
		xmlwriter_start_element($memory, 'Reports'); // <Reports>	
		xmlwriter_start_element($memory, 'Report'); // <Report>			
		xmlwriter_write_attribute($memory, 'name', $report_name);
		xmlwriter_write_attribute($memory, 'source', $template_source ?? $report_source);
		xmlwriter_end_element($memory); // </Report>
		xmlwriter_end_element($memory); // </Reports>
		xmlwriter_end_element($memory); // </JasperConfig>

		$xml = xmlwriter_output_memory($memory, true);

		$serverSettings = Settings::getInstance()->get('server');

		$jasper_info = array(
			'config'		=> $serverSettings['temp_dir'] . '/' . uniqid('config_') . "{$base_name}.xml",
			'report_name'	=> $report_name
		);

		$fp = fopen($jasper_info['config'], "wb");
		fwrite($fp, $xml);

		if (!fclose($fp))
		{
			throw new Exception('jasper_wrapper::create_jasper_config did not write any config file');
		}
		return $jasper_info;
	}

	/**
	 * 'parameters' will be in the following format:
	 * 'key1|value1;key2|value2;key3|value3' where key1, key2 ... keyX are
	 *  unique
	 */

	public function execute($output_type, $report_source, $parameters = '', $return_content = false)
	{
		$serverSettings = Settings::getInstance()->get('server');
		$v7_reports = $serverSettings['jasper_v7_reports'] ?? [];
		if (!is_array($v7_reports))
		{
			throw new Exception('jasper_v7_reports must be an array');
		}
		$use_v7 = array_key_exists($report_source, $v7_reports);
		$v7_source = $use_v7 ? $v7_reports[$report_source] : null;
		$v7_dir = PHPGW_API_INC . '/jasper/v7/target';
		if ($use_v7)
		{
			$v7_source = is_string($v7_source) ? realpath($v7_source) : false;
			if ($v7_source === false || !is_file($v7_source) || !is_readable($v7_source))
			{
				throw new Exception('JasperReports 7 template is missing or unreadable');
			}
		}
		if ($use_v7 && (!is_readable($v7_dir . '/classes/JasperEngine.class') || !is_dir($v7_dir . '/dependency')))
		{
			throw new Exception('JasperReports 7 runtime is missing; build the v7 bridge');
		}

		if (!$parameters)
		{
			$parameters = '"DUMMY|1"';
		}

		if (!chdir(JASPER_BIN))
		{
			throw new Exception('jasper_wrapper::execute ' . lang('Unable to perform chdir'));
		}

		try
		{
			$jasper_info = self::_create_jasper_info($report_source, $v7_source);
		}
		catch (Exception $e)
		{
			throw $e;
			return false;
		}

		$report_name = $jasper_info['report_name'];
		if ($use_v7)
		{
			if (strlen($parameters) >= 2 && ($parameters[0] === "'" || $parameters[0] === '"')
				&& substr($parameters, -1) === $parameters[0])
			{
				$parameters = substr($parameters, 1, -1);
			}
			$cmd = [
				JAVA_BIN, '-Djava.awt.headless=true', '-cp',
				$v7_dir . '/classes' . PATH_SEPARATOR . $v7_dir . '/dependency/*',
				'JasperEngine', '-p', $parameters, '-t', $output_type, '-n', $report_name,
				'-d', $this->connection_string, '-u', $this->db_user, '-P', $this->db_pass,
				$jasper_info['config']
			];
			$stderr = tmpfile();
			if ($stderr === false)
			{
				unlink($jasper_info['config']);
				throw new Exception('Unable to create JasperReports error stream');
			}
			$process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $stderr], $pipes);
			if (!is_resource($process))
			{
				fclose($stderr);
				unlink($jasper_info['config']);
				throw new Exception('Unable to start JasperReports 7');
			}
			fclose($pipes[0]);
			$v7_output = stream_get_contents($pipes[1]);
			fclose($pipes[1]);
			$retval = proc_close($process);
			fclose($stderr);
			if ($retval !== 0)
			{
				error_log('JasperReports 7 process failed with exit code ' . $retval);
			}
			if ($v7_output === false)
			{
				unlink($jasper_info['config']);
				throw new Exception('Unable to read JasperReports 7 output');
			}
		}
		else
		{
			$cmd = sprintf(
				"CLASSPATH=%s %s -D%s JasperEngine -p %s -t %s -n %s -d %s -u %s -P %s %s",
				$this->java_classpath,
				JAVA_BIN,
				'java.awt.headless=true',
				$parameters,
				$output_type,
				$report_name,
				$this->connection_string,
				$this->db_user,
				$this->db_pass,
				$jasper_info['config']
			);
			exec($cmd, $cmd_output, $retval);
		}

		$keep_config_file = false;
		if (
			!$use_v7 && !empty($serverSettings['log_levels']['module']['booking'])
			&& $serverSettings['log_levels']['module']['booking'] == 'D'
		)
		{
			$keep_config_file = true;
			$jasper_info_config = htmlentities(file_get_contents($jasper_info['config']));
			echo $cmd . ":retval: " . $retval . " jasper_info:<pre>" . $jasper_info_config . "</pre>";
			echo "JASPER_BIN: " . JASPER_BIN;
		}
		//			_debug_array($parameters);
		//			_debug_array( $cmd_output);
		//			exit(0);

		if (!$keep_config_file && is_file($jasper_info['config']))
		{
			unlink($jasper_info['config']);
		}

		switch ($retval)
		{
			case 201:
				$error = lang('Corrupt template');
				break;

			case 202:
				$error = lang('Unable to fill report');
				break;

			case 203:
				$error = lang('Corrupt report object');
				break;

			case 204:
				$error = lang('Unable to export to PDF');
				break;

			case 205:
				$error = lang('Unable to export to CSV');
				break;

			case 206:
				$error = lang('Unable to export to XLS');
				break;

			case 207:
				$error = lang('Unable to parse configuration');
				break;

			case 208:
				$error = lang('Invalid output-type provided');
				break;

			case 209:
				$error = lang('Unable to load the MySQL driver');
				break;

			case 210:
				$error = lang('Unable to load the PostgreSQL driver');
				break;

			case 211:
				$error = lang('Unable to connect to database');
				break;

			case 212:
				$error = lang('Missing report-name');
				break;

			case 213:
				$error = lang('Invalid report-name');
				break;

			case 214:
				$error = lang('Invalid report-name');
				break;

			case 215:
				$error = lang('Missing connection-string');
				break;

			case 216:
				$error = lang('Missing DB-username');
				break;

			case 217:
				$error = lang('Missing DB-password');
				break;

			case 218:
				$error = lang('Unable to export to XHTML');
				break;

			case 219:
				$error = lang('Unable to export to DOCX');
				break;

			case 0:
				$output = $use_v7 ? $v7_output : join("\n", $cmd_output);
				if ($output_type == 'PDF')
				{
					$mime = 'application/pdf';
					$filename = "{$report_name}.pdf";
				}
				else if ($output_type == 'CSV')
				{
					$mime = 'text/csv';
					$filename = "{$report_name}.csv";
				}
				else if ($output_type == 'XLS')
				{
					$mime = 'application/vnd.ms-excel';
					$filename = "{$report_name}.xls";
				}
				else if ($output_type == 'XHTML')
				{
					$mime = 'text/html';
					$filename = "{$report_name}.html";
				}
				else if ($output_type == 'DOCX')
				{
					$mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
					$filename = "{$report_name}.docx";
				}
				else
				{ // should never arise                                                                                                                                                           
					$mime = 'application/octet-stream';
					$filename = "{$report_name}.dat";
				}
				break;

			default:
				$error = 'JasperReports process failed (exit code ' . $retval . ')';
		}
		if (isset($error) && $error)
		{
			throw new Exception($error);
		}
		if ($return_content)
		{
			return array(
				'content'	=> $output,
				'mime'		=> $mime,
				'filename'	=> $filename
			);
		}
		else
		{
			$browser = CreateObject('phpgwapi.browser');
			$browser->content_header($filename, $mime, strlen($output));
			echo $output;
			if ($output)
			{
				$phpgwapi_common = new \phpgwapi_common();
				$phpgwapi_common->phpgw_exit();
			}
			return false;
		}
	}
}
