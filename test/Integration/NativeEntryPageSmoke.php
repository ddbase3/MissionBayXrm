<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of MissionBayXrm for BASE3 Framework.
 * It integrates native Memora data with MissionBay.
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 **********************************************************************/

use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Extension\FilterByAllocExtension;
use Base3\Memora\Search\SearchIndexWords;

require __DIR__ . '/XrmSqlFixture.php';

$checks = 0;
$expect = static function(bool $ok, string $message) use (&$checks): void {
	if (!$ok) throw new RuntimeException($message);
	$checks++;
};
$reject = static function(callable $operation, string $type) use ($expect): void {
	try { $operation(); }
	catch (Throwable $error) {
		$expect($error instanceof $type, 'Wrong exception: ' . $error::class);
		return;
	}
	throw new RuntimeException('Expected ' . $type);
};
$options = [
	'alloc' => 22, 'archive' => 'none', 'loadname' => true, 'localizedname' => true,
	'loadtype' => true, 'loadtypename' => true, 'limitcount' => 1,
	'readorder' => [['element' => ['type' => 'fld', 'field' => 'name'], 'direction' => 'DESC']]
];
// Duplicate undirected rows must not create duplicates or inflate the count.
$q->request(['sql' => 'INSERT INTO base3system_sysalloc(id,entry_id_1,entry_id_2) VALUES(99,23,22)']);
$q->request(['sql' => "INSERT INTO base3system_systypedesc(type_id,lang_id,name,description) VALUES(3,2,'Projekt','Local')"]);
$first = $entries->getEntriesPage($options);
$expect($first['total'] === 2, 'Total must exclude hidden and archived peers, and count a duplicated pair once.');
$expect(count($first['items']) === 1 && (int)$first['items'][0]['id'] === 23, 'First sorted row');
$expect($first['items'][0]['typename'] === 'Projekt', 'Current native language type label');
$second = $entries->getEntriesPage($options + ['limitoffset' => 1]);
$expect($second['total'] === 2 && (int)$second['items'][0]['id'] === 28, 'Second bounded page');
$expect($second['items'][0]['typename'] === 'tag', 'Default native language type label');
$expect($entries->getEntriesPage($options + ['limitoffset' => 99]) === ['items' => [], 'total' => 2], 'Empty page preserves filtered total');
$all = $entries->getEntriesPage(array_replace($options, ['archive' => 'all', 'limitcount' => 10]));
$expect($all['total'] === 3 && count($all['items']) === 3, 'Archive selection applies identically to page and total');
$byType = $entries->getEntriesPage(array_replace($options, [
	'readorder' => [['element' => ['type' => 'fld', 'field' => 'typename'], 'direction' => 'ASC']]
]));
$expect((int)$byType['items'][0]['id'] === 23, 'Order by localized type name');

// The pre-existing fixture has no physical search index table because it
// normally exercises typed/structured queries. Populate only its synthetic DB.
$q->request(['sql' => 'CREATE TABLE IF NOT EXISTS base3system_syssearch(entry_id INTEGER,lang_id INTEGER,word INTEGER)']);
$code = SearchIndexWords::queryCode('Müler');
$q->request(['sql' => 'INSERT INTO base3system_syssearch(entry_id,lang_id,word) VALUES(23,1,' . $code . '),(25,1,' . $code . ')']);
$searched = $entries->getEntriesPage($options + ['specialsearch' => 'Müler', 'specialsearchmode' => 'phonetic']);
$expect($searched['total'] === 1 && (int)$searched['items'][0]['id'] === 23, 'Phonetic matches are filtered before count and limit');
$expect($entries->getEntriesPage($options + ['specialsearch' => 'Müler Nacht', 'specialsearchmode' => 'phonetic']) === ['items' => [], 'total' => 0], 'All search terms must match');

// Repeat after native permission withdrawal, without a change to the relation.
$q->request(['revoke' => 23]);
$after = $entries->getEntriesPage($options);
$expect($after['total'] === 1 && (int)$after['items'][0]['id'] === 28, 'Withdrawn peer is absent from page and total');
$expect($entries->getEntriesPage($options + ['specialsearch' => 'Müler', 'specialsearchmode' => 'phonetic']) === ['items' => [], 'total' => 0], 'Search count cannot disclose a withdrawn peer');

// Existing profile applies once, consistently to both count and page.
$q->request(['sql' => "INSERT INTO base3system_sysprofile(id,user_id,name,profile,standard,protected,active,archive) VALUES(90,42,'Fixture','[archive=all][excludetag=dancephotographyproject]',0,0,1,0)"]);
$profiled = $entries->getEntriesPage($options);
$expect($profiled['total'] === 1 && (int)$profiled['items'][0]['id'] === 28, 'Active native profile filters both');
$q->request(['seed_pagination' => true]);
$wide = array_replace($options, ['alloc' => 1000, 'limitcount' => 100, 'orderfield' => 'id']);
$ids = [];
foreach ([0, 100, 200, 300] as $offset) {
	$page = $entries->getEntriesPage($wide + ['limitoffset' => $offset]);
	$expect($page['total'] === 295, 'Multi-page native filtered total');
	array_push($ids, ...array_column($page['items'], 'id'));
}
$expect(count($ids) === 295 && count(array_unique($ids)) === 295, 'All visible neighbors visited exactly once');

foreach ([['limitcount' => 0], ['limitcount' => 101], ['limitoffset' => -1], ['limitcount' => '10']] as $invalid) {
	$reject(fn() => $entries->getEntriesPage(array_replace($options, $invalid)), InvalidArgumentException::class);
}
$q->database->failSql = 'COUNT(DISTINCT';
$reject(fn() => $entries->getEntriesPage($options), RuntimeException::class);
$q->database->failSql = 'native_type_name_current';
$reject(fn() => $entries->getEntriesPage($options), RuntimeException::class);
$q->database->failSql = null;
$allExtensions = $map->instances[IMemoraQueryExtension::class];
$map->instances[IMemoraQueryExtension::class] = array_values(array_filter($allExtensions, static fn($ext) => !($ext instanceof FilterByAllocExtension)));
$reject(fn() => $entries->getEntriesPage($options), RuntimeException::class);
$map->instances[IMemoraQueryExtension::class] = $allExtensions;
$expect($entries->getEntriesPage($options)['total'] === 1, 'Native reads recover after failed queries');
echo "Native entity page smoke: $checks checks passed.\n";
