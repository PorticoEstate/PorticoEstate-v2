<?php

use App\Database\Db;
use App\modules\booking\repositories\ApplicationRepository;

$root = dirname(__DIR__);
$configPath = $argv[1] ?? $root . '/config/header.inc.php';
if (!is_file($configPath))
{
	fwrite(STDERR, "PostgreSQL test requires a configuration file\n");
	exit(2);
}
require $root . '/vendor/autoload.php';
$settings = require $configPath;
$config = $settings['phpgw_domain']['default'];
$db = Db::getInstance(Db::CreateDsn($config), $config['db_user'], $config['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->set_config($config);

$db->exec('CREATE TEMP TABLE bb_application (id integer primary key, name text, building_name text, status text, parent_id integer, case_officer_id integer)');
$db->exec('CREATE TEMP TABLE bb_application_comment (id serial primary key, application_id integer, time timestamp, author text, comment text CHECK (comment <> \'fail\'), type text, element_type text, element_id integer)');
$db->exec('CREATE TEMP TABLE phpgw_accounts (account_id integer, account_firstname text, account_lastname text, account_status text, account_type text)');
$db->exec('CREATE TEMP TABLE bb_permission (subject_id integer, object_type text)');
$db->exec("INSERT INTO phpgw_accounts VALUES (1,'Old','Officer','A','u'), (2,'New','Officer','A','u'), (3,'Inactive','Officer','I','u')");
$db->exec("INSERT INTO bb_permission VALUES (2,'building'), (2,'building'), (3,'building')");
$db->exec("INSERT INTO bb_application VALUES (1,'Parent','Hall','NEW',NULL,1), (2,'Child','Hall','PENDING',1,1), (3,'Other','Hall','ACCEPTED',NULL,1), (4,'Other officer','Hall','NEW',NULL,2)");

$repo = new ApplicationRepository();
if (array_column($repo->fetchBulkAssignmentTargets(), 'id') !== [2]
	|| count($repo->fetchApplicationsForCaseOfficer(1)) !== 3)
{
	throw new RuntimeException('Unexpected users or source applications');
}

$repo->bulkReassignCaseOfficer([1, 2], 1, 2, 'Editor', 'Assigned');
$stmt = $db->prepare('SELECT id, case_officer_id, status FROM bb_application ORDER BY id');
$stmt->execute();
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt = $db->prepare('SELECT application_id, author, type FROM bb_application_comment ORDER BY application_id');
$stmt->execute();
$comments = $stmt->fetchAll(PDO::FETCH_ASSOC);
if (array_map('intval', array_column($rows, 'case_officer_id')) !== [2, 2, 1, 2]
	|| array_column($rows, 'status') !== ['NEW', 'PENDING', 'ACCEPTED', 'NEW']
	|| array_map('intval', array_column($comments, 'application_id')) !== [1, 2]
	|| array_column($comments, 'author') !== ['Editor', 'Editor']
	|| array_column($comments, 'type') !== ['ownership', 'ownership'])
{
	throw new RuntimeException('Selected applications or ownership history were incorrect');
}

foreach ([[3, 4], [3]] as $ids)
{
	try
	{
		$repo->bulkReassignCaseOfficer($ids, 1, 2, 'Editor', count($ids) === 1 ? 'fail' : 'Assigned');
		throw new RuntimeException('An invalid reassignment was accepted');
	}
	catch (Throwable $e)
	{
		if ($e->getMessage() === 'An invalid reassignment was accepted')
		{
			throw $e;
		}
	}
	$stmt = $db->prepare('SELECT case_officer_id FROM bb_application WHERE id = 3');
	$stmt->execute();
	$row = $stmt->fetch(PDO::FETCH_ASSOC);
	$stmt = $db->prepare('SELECT count(*) FROM bb_application_comment');
	$stmt->execute();
	if ((int)$row['case_officer_id'] !== 1 || (int)$stmt->fetchColumn() !== 2)
	{
		throw new RuntimeException('Failed reassignment was not rolled back');
	}
}

echo "Bulk assignment tests passed\n";
