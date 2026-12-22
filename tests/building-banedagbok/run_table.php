<?php

/**
 * The court table on the building form (part of GH issue 1583), without a database or a browser: what
 * App\modules\booking\helpers\BanedagbokCourtTable makes of the saved links, the resources and a refused post, and the
 * form markup building_form.xsl gives for it, through the framework's own XML conversion (phpgwapi_xmlhelper).
 *
 *   php tests/building-banedagbok/run_table.php
 *   php tests/building-banedagbok/run_table.php --html=<edit|refused|readonly|empty|novenue|stale|stalereadonly>   print one page's form
 *
 *   TABLE_ROOT = the tree under test (default: this one); point it at a mutated copy or an export of the base commit.
 *
 * Exit code: 0 all pass, 1 any failure.
 */

$root = getenv('TABLE_ROOT') ?: dirname(__DIR__, 2);
require (getenv('TABLE_AUTOLOAD') ?: dirname(__DIR__, 2) . '/vendor/autoload.php');
foreach (['helpers/BanedagbokCourtTable', 'repositories/BanedagbokCourtLinkRepository'] as $file)
{
	if (is_file("$root/src/modules/booking/$file.php"))
	{
		require_once "$root/src/modules/booking/$file.php";
	}
}
require_once "$root/src/modules/phpgwapi/inc/class.xmlhelper.inc.php";

/** The Norwegian text from the tree's own .lang file, or the key itself in brackets when there is none. */
function lang($key, ...$args)
{
	static $texts = null;
	if ($texts === null)
	{
		foreach (file($GLOBALS['root'] . '/src/modules/booking/setup/phpgw_no.lang', FILE_IGNORE_NEW_LINES) as $line)
		{
			$parts = explode("\t", $line);
			if (count($parts) === 4)
			{
				$texts[strtolower($parts[0])] = $parts[3]; // lang() ignores case, as Translation does
			}
		}
	}
	$text = $texts[strtolower($key)] ?? "[$key]";
	foreach ($args as $n => $arg)
	{
		$text = str_replace('%' . ($n + 1), (string)$arg, $text);
	}
	return $text;
}

const VENUE = 33848;
$resource = static fn(int $id, string $name, bool $own = false, bool $active = true): array => ['id' => $id, 'name' => $name, 'active' => $active, 'own_venue' => $own];
$link = static fn(string $court, int $id, string $name, array $flags = [], int $venue = VENUE): array => $flags + [
	'venue_unit_id' => $venue, 'court_name' => $court, 'resource_id' => $id, 'resource_name' => $name,
	'stale' => false, 'resource_in_building' => true, 'resource_own_venue' => false, 'effective' => true];
$resources = [$resource(1, 'Hall A (1. etg.)'), $resource(2, 'Hall B', true), $resource(3, 'Hall C', false, false)];
$links = [
	$link('Bane 10', 1, 'Hall A (1. etg.)'),
	$link('Bane 2', 1, 'Hall A (1. etg.)'),
	$link('Bane 2', 3, 'Hall C'),
	$link('Bane 3', 2, 'Hall B', ['resource_own_venue' => true, 'effective' => false]),
	$link('Bane 4', 9, 'Gone', ['resource_in_building' => false, 'effective' => false]),
	$link('Gammel & bane', 1, 'Hall A (1. etg.)', ['stale' => true, 'effective' => false], 11111),
	$link('Gammel & bane', 3, 'Hall C', ['stale' => true, 'effective' => false], 11111),
	$link('Hall (Mini) & B; «C» "D"', 1, 'Hall A (1. etg.)', ['stale' => true, 'effective' => false], 22222),
];

$table = static function (array $links, array $resources, ?array $posted = null, array $deletions = []): array {
	$class = 'App\\modules\\booking\\helpers\\BanedagbokCourtTable';
	// Not through the autoloader: it would find this tree's class when TABLE_ROOT has none.
	return class_exists($class, false) ? $class::build($links, $resources, $posted, $deletions) : ['courts' => [], 'options' => [], 'stale' => []];
};
$render = static function (array $table, $venue = VENUE, int $mayWrite = 1, string $error = '') use ($root): string {
	$data = ['building' => ['id' => 190, 'name' => 'Test', 'banedagbok_venue_unit_id' => $venue, 'tabs' => ''],
		'banedagbok_courts' => ['building_id' => 190, 'venue_unit_id' => (string)$venue, 'may_write' => $mayWrite, 'error' => $error] + $table];
	$xml = new DOMDocument;
	$xml->loadXML(phpgwapi_xmlhelper::toXML(['data' => $data], 'PHPGW'));
	$xsl = new DOMDocument;
	$xsl->loadXML('<xsl:stylesheet xmlns:xsl="http://www.w3.org/1999/XSL/Transform" version="1.0">'
		. '<xsl:output method="html" version="4.01" encoding="utf-8" indent="yes" omit-xml-declaration="yes"/>'
		. '<xsl:template match="/"><xsl:apply-templates select="PHPGW"/></xsl:template><xsl:template name="msgbox"/>'
		. file_get_contents("$root/src/modules/booking/templates/base/building_form.xsl") . '</xsl:stylesheet>');
	$processor = new XSLTProcessor;
	$processor->registerPHPFunctions();
	$processor->importStyleSheet($xsl);
	return trim($processor->transformToXML($xml));
};

$refusedPost = [['court' => 'bane  2', 'resource_ids' => ['3', '2']], ['court' => 'Ny &amp;#40;bane&amp;#41;', 'resource_ids' => ['1', '77', 'x']], ['court' => ' ', 'resource_ids' => ['1']]];
// As Sanitizer::clean_value gives the posted keys; the second is no link of the building.
$refusedDeletions = ['22222|1|Hall &amp;#40;Mini&amp;#41; &amp; B&amp;#59; «C» &quot;D&quot;', '33333|1|Bane 1'];
$pages = [
	'edit' => fn(): string => $render($table($links, $resources)),
	'refused' => fn(): string => $render($table($links, $resources, $refusedPost, $refusedDeletions), VENUE, 1, lang('banedagbok_building_court_links_invalid')),
	'readonly' => fn(): string => $render($table($links, $resources), VENUE, 0),
	'empty' => fn(): string => $render($table([], $resources)),
	'novenue' => fn(): string => $render($table([], $resources), ''),
	'stale' => fn(): string => $render($table([end($links)], $resources), ''),
	'stalereadonly' => fn(): string => $render($table([end($links)], $resources), '', 0),
];
foreach ($argv as $arg)
{
	if (str_starts_with($arg, '--html='))
	{
		echo $pages[substr($arg, 7)]();
		exit(0);
	}
}

$failed = 0;
$check = static function (string $id, string $what, bool $ok, $got = null) use (&$failed): void {
	$failed += $ok ? 0 : 1;
	echo ($ok ? 'ok    ' : 'FAIL  ') . "$id  $what" . ($ok ? '' : '  got ' . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$linked = static function (array $table): array {
	$out = [];
	foreach ($table['courts'] as $row)
	{
		$out[$row['court']] = [array_column(array_filter($row['options'], static fn(array $o): bool => $o['selected'] === 1), 'id'), array_column($row['inert'], 'name')];
	}
	return $out;
};

$saved = $table($links, $resources);
$check('B1', 'one row per court in natural order, with its linked resources; the inert link is a note, a left resource nothing',
	$linked($saved) === ['Bane 2' => [[1, 3], []], 'Bane 3' => [[], ['Hall B']], 'Bane 10' => [[1], []]], $linked($saved));
$check('B2', 'the options are the resources without a venue of their own, the inactive one marked',
	array_column($saved['options'], 'active', 'id') === [1 => 1, 3 => 0], $saved['options']);
$staleLink = static fn(string $key, string $court, string $resource, int $marked = 0): array => ['key' => $key, 'court' => $court, 'resource' => $resource, 'marked' => $marked];
$check('B3', 'the links made for another venue are apart, per venue, each with its key and none marked',
	$saved['stale'] === [
		['venue_unit_id' => 11111, 'links' => [$staleLink('11111|1|Gammel & bane', 'Gammel & bane', 'Hall A (1. etg.)'), $staleLink('11111|3|Gammel & bane', 'Gammel & bane', 'Hall C')]],
		['venue_unit_id' => 22222, 'links' => [$staleLink('22222|1|Hall (Mini) & B; «C» "D"', 'Hall (Mini) & B; «C» "D"', 'Hall A (1. etg.)')]],
	], $saved['stale']);
$marked = array_merge(...array_column($table($links, $resources, null, $refusedDeletions)['stale'], 'links') ?: [[]]);
$check('B6', 'a link marked in a refused save is still marked, found by its sanitised key, and no other',
	array_column($marked, 'marked', 'key') === ['11111|1|Gammel & bane' => 0, '11111|3|Gammel & bane' => 0, '22222|1|Hall (Mini) & B; «C» "D"' => 1], $marked);
$refused = $linked($table($links, $resources, $refusedPost));
$check('B4', 'a refused post replaces the saved resources of its courts, keeps an own-venue choice as a note, and drops an unknown resource',
	$refused === ['Bane 2' => [[3], ['Hall B']], 'Bane 3' => [[], ['Hall B']], 'Bane 10' => [[1], []], 'Ny (bane)' => [[1], []]], $refused);
$check('B5', 'a court posted with nothing chosen shows nothing chosen, not the saved links',
	($linked($table($links, $resources, [['court' => 'Bane 2', 'resource_ids' => []]]))['Bane 2'] ?? null) === [[], []]);

$dom = static function (string $page) use ($pages): DOMXPath {
	$doc = new DOMDocument;
	@$doc->loadHTML('<?xml encoding="utf-8"?>' . $pages[$page]());
	return new DOMXPath($doc);
};
$values = static fn(DOMXPath $x, string $q): array => array_map(static fn($n): string => trim($n->nodeValue), iterator_to_array($x->query($q), false));

$x = $dom('edit');
$check('X1', 'one select per saved court, named for the save, with the saved resources selected',
	$values($x, '//tbody//select/@name') === ['banedagbok_court_links[1][resource_ids][]', 'banedagbok_court_links[2][resource_ids][]', 'banedagbok_court_links[3][resource_ids][]']
	&& $values($x, '//tbody//input/@value') === ['Bane 2', 'Bane 3', 'Bane 10']
	&& $values($x, '//tbody//option[@selected]/@value') === ['1', '3', '1'], [$values($x, '//tbody//select/@name'), $values($x, '//tbody//option[@selected]/@value')]);
$check('X2', 'no select anywhere offers the own-venue resource', $values($x, '//select[contains(@name, "banedagbok") or ancestor::template]//option[@value="2"]') === []
	&& count($values($x, '//tbody//option[@value="1"]')) === 3, $values($x, '//tbody//option/@value'));
$check('X3', 'the inert link is shown with the resource and the reason', $values($x, '//tbody//p') === [lang('banedagbok_building_court_link_inert', 'Hall B')], $values($x, '//tbody//p'));
$check('X4', 'the marker and the venue the table is for are posted', $values($x, '//input[@name="banedagbok_court_links_posted"]/@value') === ['1']
	&& $values($x, '//input[@name="banedagbok_court_links_venue"]/@value') === ['33848']);
$check('X5', 'the row template posts nothing until it is used (no names)', count($values($x, '//template//select')) === 1 && $values($x, '//template//@name') === [], $values($x, '//template//@name'));
$check('X6', 'the stale links are shown with their venue', str_contains(implode($values($x, '//*[@id="banedagbok_courts_stale"]')), '11111')
	&& $values($x, '//*[@id="banedagbok_courts_stale"]//li') === ['Slett Gammel & bane: Hall A (1. etg.)', 'Slett Gammel & bane: Hall C', 'Slett Hall (Mini) & B; «C» "D": Hall A (1. etg.)'],
	$values($x, '//*[@id="banedagbok_courts_stale"]//li'));
$boxes = '//input[@type="checkbox"][@name="banedagbok_court_links_delete[]"]';
$check('X12', 'each stale link, and no other link, has a delete box of its own with its key, not ticked',
	$values($x, "$boxes/@value") === ['11111|1|Gammel & bane', '11111|3|Gammel & bane', '22222|1|Hall (Mini) & B; «C» "D"'] && $values($x, "{$boxes}[@checked]/@value") === [], $values($x, "$boxes/@value"));
$check('X7', 'no text is a missing translation', !preg_match('/\[banedagbok|\[inactive/', $pages['edit']() . $pages['stale']()) && str_contains($pages['edit'](), 'Hall C (Inaktiv)'));

$x = $dom('refused');
$check('X8', 'a refused save shows the error at the table, and what was chosen', $values($x, '//*[@role="alert"]') === [lang('banedagbok_building_court_links_invalid')]
	&& $values($x, '//tbody//input/@value') === ['Bane 2', 'Bane 3', 'Bane 10', 'Ny (bane)'] && $values($x, '//tbody//option[@selected]/@value') === ['3', '1', '1'], $values($x, '//tbody//option[@selected]/@value'));

$check('X13', 'a refused save keeps the tick of the link that was marked, and only that one', $values($x, "{$boxes}[@checked]/@value") === ['22222|1|Hall (Mini) & B; «C» "D"'], $values($x, "{$boxes}[@checked]/@value"));

$x = $dom('readonly');
$check('X9', 'without write permission: the courts and their resources as text, no select and no marker',
	count($values($x, '//tbody/tr')) === 3 && count($values($x, '//*[@id="banedagbok_courts_stale"]//li')) === 3 && $values($x, '//*[@id="banedagbok_courts"]//select | //*[@id="banedagbok_courts"]//input') === []
	&& str_contains($values($x, '//tbody/tr[1]/td[2]')[0] ?? '', 'Hall A (1. etg.), Hall C (Inaktiv)') && str_contains($values($x, '//tbody/tr[2]/td[2]')[0] ?? '', 'Ikke koblet'), $values($x, '//tbody/tr/td[2]'));

$x = $dom('novenue');
$check('X10', 'without a saved venue: no table and no marker, and the block is hidden until a venue is typed',
	$values($x, '//*[@id="banedagbok_courts"]/@hidden') === ['hidden'] && $values($x, '//*[@id="banedagbok_courts"]//table | //input[@name="banedagbok_court_links_posted"]') === []);
$x = $dom('stale');
$check('X11', 'an emptied venue still shows the kept links with their delete box, and posts the marker with no venue and no courts',
	$values($x, '//*[@id="banedagbok_courts"]/@hidden') === [] && count($values($x, "//li$boxes")) === 1 && $values($x, '//input[@name="banedagbok_court_links_posted"]/@value') === ['1']
	&& $values($x, '//input[@name="banedagbok_court_links_venue"]/@value') === [''] && $values($x, '//*[@id="banedagbok_courts"]//select') === [], $values($x, '//*[@id="banedagbok_courts"]//input/@name'));
$x = $dom('stalereadonly');
$check('X14', 'without write permission: the kept links as text, no delete box, no marker and no word of deleting',
	$values($x, '//*[@id="banedagbok_courts_stale"]//li') === ['Hall (Mini) & B; «C» "D": Hall A (1. etg.)'] && $values($x, '//*[@id="banedagbok_courts"]//input') === []
	&& !preg_match('/slett/i', implode($values($x, '//*[@id="banedagbok_courts"]'))), $values($x, '//*[@id="banedagbok_courts"]//input/@name'));

echo $failed ? "\n$failed FAIL\n" : "\nALL PASS\n";
exit($failed ? 1 : 0);
