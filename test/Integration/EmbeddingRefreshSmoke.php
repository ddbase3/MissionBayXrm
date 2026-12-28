<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of MissionBayXrm for BASE3 Framework.
 *
 * MissionBayXrm integrates XRM content with MissionBay agent workflows.
 * Its pipeline indexes XRM sysentries into a vector database.
 * Incremental updates, deduplication and deletions are coordinated.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de/v/missionbayxrm
 * https://github.com/ddbase3/MissionBayXrm
 **********************************************************************/

use Base3\AssistantFoundation\Api\IEmbeddingContentProvider;
use Base3\AssistantFoundation\Dto\ContentCursorDto;
use Base3\DataHawk\Compiler\MysqlReportQueryCompiler;
use Base3\Memora\Query\MemoraQuerySchemaProvider;
use Base3\AssistantFoundation\Api\IEmbeddingFilterCriterion;
use Base3\Core\Event\EventManager;
use Base3\Core\ServiceLocator;
use Base3\Core\Usermanager\No\NoUsermanager;
use Base3\CoreFoundation\Api\IContainer;
use Base3\ResourceFoundation\Api\IEntityInventoryReader;
use Base3\ResourceFoundation\Api\IEntityInventoryGrantReader;
use Base3\ResourceFoundation\Event\EntryChangedEvent;
use Base3\CoreFoundation\Authorization\Dto\ResourceReference;
use Base3\CoreFoundation\Authorization\Dto\SubjectReference;
use Base3\CoreFoundation\Event\Api\IEventManager;
use Base3\Memora\Api\IMemoraCreateExtension;
use Base3\Memora\Api\IMemoraQueryExtension;
use Base3\Memora\Api\IMemoraUpdateExtension;
use Base3\Memora\CreateExtension\CreateAllocsCreateExtension;
use Base3\Memora\CreateExtension\CreateBaseEntryCreateExtension;
use Base3\Memora\CreateExtension\CreateTypeResolverCreateExtension;
use Base3\Memora\CreateExtension\CreateTypedDataCreateExtension;
use Base3\Memora\Event\MemoraEntryChangedEvent;
use Base3\Memora\Extension\BaseFieldsExtension;
use Base3\Memora\Extension\FilterByEntryExtension;
use Base3\Memora\Extension\FilterByCustomSqlExtension;
use Base3\Memora\Extension\LimitExtension;
use Base3\Memora\Extension\OrderExtension;
use Base3\Memora\Extension\DefaultGroupingExtension;
use Base3\Memora\Extension\FilterByArchiveExtension;
use Base3\Memora\Extension\FilterByTypeExtension;
use Base3\Memora\Extension\LoadTypeExtension;
use Base3\Memora\Extension\LoadDataExtension;
use Base3\Memora\Extension\LoadNameExtension;
use Base3\Memora\Service\MemoraEntityDataService;
use Base3\Memora\Service\MemoraEntryAuthorizationAdministrationService;
use Base3\Memora\Service\MemoraProfileService;
use Base3\Memora\Service\MemoraRelationService;
use Base3\Memora\Service\MemoraStructureService;
use Base3\Memora\Service\MemoraTagService;
use Base3\Memora\UpdateExtension\UpdateAllocsUpdateExtension;
use Base3\Memora\UpdateExtension\UpdateBaseEntryUpdateExtension;
use Base3\Memora\UpdateExtension\UpdateTagsUpdateExtension;
use Base3\Memora\UpdateExtension\UpdateUserAccessUpdateExtension;
use Base3\Memora\UpdateExtension\UpdateGroupAccessUpdateExtension;
use Base3\MissionBay\Api\IEmbeddingOrchestratorScheduler;
use Base3\MissionBay\Context\AgentContext;
use Base3\MissionBay\Resource\Extractor\EmbeddingQueue\EmbeddingQueueExtractorAgentResource;
use Base3\MissionBay\Service\EmbeddingFilterEvaluator;
use Base3\MissionBay\Service\EmbeddingInventoryRunner;
use Base3\MissionBay\Service\EmbeddingOrchestratorConfigRepository;
use Base3\MissionBay\Service\EmbeddingOrchestratorScheduler;
use Base3\MissionBay\Test\Service\ConversationConfigValueResolverDouble;
use Base3\MissionBay\Test\Service\ConversationSettingsStoreDouble;
use Base3\MissionBayXrm\EmbeddingFilter\XrmIncludeTagsEmbeddingFilterCriterion;
use Base3\MissionBayXrm\EmbeddingFilter\XrmEntryTypeEmbeddingFilterCriterion;
use Base3\MissionBayXrm\Hook\XrmEmbeddingEventRegistrationHookListener;
use Base3\MissionBayXrm\MissionBayXrmPlugin;
use Base3\MissionBayXrm\Provider\XrmEntryContentProvider;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestClassMap;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestFactory;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestNativeQuery;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestQueueDatabase;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestState;

$root = dirname(__DIR__, 4);
if (!defined('DIR_PLUGIN')) define('DIR_PLUGIN', $root . '/plugin/');
if (!defined('DIR_TMP')) define('DIR_TMP', sys_get_temp_dir() . '/');
require_once $root . '/bootstrap/Autoloader.php';
Base3\Bootstrap\Autoloader::register();
$checks = 0;
function check(bool $condition, string $message): void {
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}
function nativeRow(int $id): array {
	return [
		'id' => $id,
		'type_id' => 2,
		'uuid' => str_repeat(
			chr(65 + $id % 20),
			16
		),
		'etag' => str_repeat(
			'V',
			16
		),
		'created' => '2026-12-07 10:00:00',
		'changed' => '2026-12-08 10:00:00',
		'archive' => 0,
		'dellock' => 0,
		'access' => 'edit',
		'type' => 'text',
		'data' => [
			'name' => 'Entry ' . $id,
			'text' => 'Body'
		]
	];
}
$container = new ServiceLocator();
$map = new EmbeddingRefreshTestClassMap($container);
$native = new EmbeddingRefreshTestNativeQuery();
$native->entries = [22 => nativeRow(22), 23 => nativeRow(23)];
$native->tags = [22 => ['keep'], 23 => []];
$native->users = [22 => [['user_id' => 42, 'mode' => 'owner'], ['user_id' => 81, 'mode' => 'visitor']]];
$map->instances[IMemoraQueryExtension::class] = [
	new BaseFieldsExtension(),
	new FilterByEntryExtension(),
	new FilterByCustomSqlExtension(),
	new LoadTypeExtension(),
	new LimitExtension(),
	new OrderExtension(),
	new DefaultGroupingExtension(),
	new FilterByArchiveExtension(),
	new FilterByTypeExtension()
];
$map->instances[IMemoraCreateExtension::class] = [
	new CreateTypeResolverCreateExtension($native),
	new CreateBaseEntryCreateExtension($native),
	new CreateAllocsCreateExtension()
];
$events = new EventManager();
$structure = new \Base3\Memora\Service\MemoraStructureService($native);
$entries = new MemoraEntityDataService(
	$native,
	$map,
	new MemoraProfileService(
		$native,
		new NoUsermanager()
	),
	$events,
	$structure
);
$tags = new MemoraTagService($native, $entries, $structure);
$map->instances[IMemoraUpdateExtension::class] = [
	new UpdateBaseEntryUpdateExtension(),
	new UpdateTagsUpdateExtension(
		$native,
		$tags
	),
	new UpdateUserAccessUpdateExtension(),
	new UpdateGroupAccessUpdateExtension(),
	new UpdateAllocsUpdateExtension($native)
];
$relations = new MemoraRelationService($native, $entries);
$grants = new MemoraEntryAuthorizationAdministrationService($native, $entries);
$provider = new XrmEntryContentProvider($entries, $grants, $tags, $relations);
$map->instances[IEmbeddingContentProvider::class] = [$provider];
$criterion = new XrmIncludeTagsEmbeddingFilterCriterion($tags, $provider);
$map->instances[IEmbeddingFilterCriterion::class] = [$criterion];
$filters = [['criterion' => $criterion::getName(), 'config' => ['values' => ['keep']]]];
$repo = new EmbeddingOrchestratorConfigRepository(new ConversationSettingsStoreDouble([]));
$repo->saveConfig('scope-a', 'embedding', 'vectors', 'a', $filters, true);
$repo->saveConfig('scope-b', 'embedding', 'vectors', 'b', [], true);
$repo->saveConfig('scope-c', 'embedding', 'vectors', 'c', [], false);
$state = new EmbeddingRefreshTestState();
foreach (['scope-a', 'scope-b'] as $scope) {
	$prefix = 'missionbay.embedding.enqueue.' . $scope . '.';
	$state->set($prefix . 'scan_selection', EmbeddingFilterEvaluator::selectionHash($repo->getConfig($scope)));
	$state->set($prefix . 'completed_selection', EmbeddingFilterEvaluator::selectionHash($repo->getConfig($scope)));
	$state->set($prefix . 'last_run_at', date('Y-m-d H:i:s'));
}
$db = new EmbeddingRefreshTestQueueDatabase();
$factory = new EmbeddingRefreshTestFactory();
$runner = new EmbeddingInventoryRunner($db, $state, $repo, new EmbeddingFilterEvaluator($map), $map);
$scheduler = new EmbeddingOrchestratorScheduler($repo, $factory, $state, $runner);
$container->set(IEntityInventoryReader::class, $entries, IContainer::SHARED)
	->set(IEntityInventoryGrantReader::class, $grants, IContainer::SHARED)
	->set(IEventManager::class, $events, IContainer::SHARED)
	->set(IEmbeddingOrchestratorScheduler::class, $scheduler, IContainer::SHARED)
	->set(MissionBayXrmPlugin::getName(), new MissionBayXrmPlugin($container), IContainer::SHARED);
$observed = [];
$events->on(
	MemoraEntryChangedEvent::class,
	static function(MemoraEntryChangedEvent $event) use (&$observed, $native): void { $observed[] = [
		$event,
		$native->commits
	]; }
);
$hook = new XrmEmbeddingEventRegistrationHookListener($container);
$hook->handle('bootstrap.start');
check($db->requests === [], 'Event integration ran before migrations.');
$hook->handle('bootstrap.migrated');
$hook->handle('bootstrap.migrated');
$events->fire(new EntryChangedEvent('foreign', 'updated', 22));
check($db->requests === [], 'Foreign source must not trigger XRM inventory refresh.');
$native->applyTransaction = static function(array $queries) use ($native): void { $native->tags[22] = [
	'keep',
	'new'
]; };
$tags->addEntryTags(22, ['new']);
check(count($observed) === 1 && $observed[0][1] === 1, 'Tag notification did not follow successful transaction.');
check($observed[0][0]->entryIds === [22], 'Tag event identity is incorrect.');
check(count($db->requests) === 2, 'Each enabled scope must receive exactly one request.');
check($state->has('missionbay.embedding.enqueue.scope-c.requested_scan'), 'Disabled scope must retain scan request.');
check(count($db->writes) === 2 && $db->reads === [], 'Notification performed inventory/embedding work.');
$source = $factory->resolveSourceForCollection('a');
check($provider->fetchUnitBySourceIntId(22)?->sourceIntId === 22, 'Point lookup identity failed.');
check($provider->fetchUnitBySourceIntId(99) === null, 'Authoritative absence must return null.');
check(str_contains($runner->run('scope-a', $source), 'changed:1'), 'Targeted initial upsert missing.');
$cid = strtoupper(md5('xrm|entry|' . $provider->fetchUnitBySourceIntId(22)->sourceLocator));
check(isset($db->seen['scope-a'][$cid]), 'Current content identity not recorded.');
check(
	count($db->requests) === 1 && current($db->requests)['scope'] === 'scope-b',
	'Processing crossed orchestrator scope.'
);
check(str_contains($runner->run('scope-b', $source), 'changed:1'), 'Second orchestrator lost its own work.');
$originalFingerprint = $db->seen['scope-a'][$cid]['last_seen_version_token'];
$native->applyTransaction = static function(array $queries) use ($native): void { $native->users[22] = [
	[
		'user_id' => 42,
		'mode' => 'owner'
	]
]; };
$grants->replaceGrants(new ResourceReference('xrm', 'entry', 22), new SubjectReference('xrm', 'user', 81), []);
check(count($observed) === 2 && count($db->requests) === 2, 'Native grant revocation did not enqueue.');
check(
	$provider->fetchContent(
		$provider->fetchUnitBySourceIntId(22)->sourceLocator,
		null,
		22
	)['metadata']['users'] === [42],
	'Revoked user remains in current payload.'
);
check(str_contains($runner->run('scope-a', $source), 'changed:1'), 'ACL change did not replace fingerprint.');
check(
	$originalFingerprint !== $db->seen['scope-a'][$cid]['last_seen_version_token'],
	'ACL fingerprint did not change.'
);
$runner->run('scope-b', $source);
$native->groups[22] = [['group_id' => 5, 'mode' => 'visitor']];
$native->applyTransaction = static function(array $queries) use ($native): void { $native->groups[22] = []; };
$grants->replaceGrants(new ResourceReference('xrm', 'entry', 22), new SubjectReference('xrm', 'group', 5), []);
check(count($db->requests) === 2, 'Group grant revocation did not enqueue.');
$runner->run('scope-a', $source); $runner->run('scope-b', $source);
$scheduler->requestRefreshForSource('xrm', 'entry', [22, 22]);
$scheduler->requestRefreshForSource('xrm', 'entry', [22]);
check(count($db->requests) === 4, 'Repeated notifications must remain distinguishable.');
check(
	str_contains(
		$runner->run(
			'scope-a',
			$source
		),
		'processed:2 changed:0'
	),
	'Duplicate refresh did not reuse the existing fingerprint.'
);
$runner->run('scope-b', $source);
$native->applyTransaction = static function(array $queries) use ($native): void { $native->tags[22] = ['new']; };
$tags->removeEntryTags(22, ['keep']);
$native->failRead = true;
$writesBefore = count($db->writes);
check(str_contains($runner->run('scope-a', $source), 'errors:1'), 'Source failure was not reported.');
check(
	count($db->requests) === 2 && $db->seen['scope-a'][$cid]['missing_since'] === null,
	'Failed read was treated as a deletion or acknowledged.'
);
check(count($db->writes) === $writesBefore + 1, 'Failed lookup performed unexpected writes.');
$native->failRead = false;
check(
	str_contains(
		$runner->run(
			'scope-a',
			$source
		),
		'deleted:1'
	),
	'Removing the last include tag did not queue a deletion.'
);
check($db->seen['scope-a'][$cid]['missing_since'] !== null, 'Excluded content was not marked missing.');
check(
	str_contains(
		$runner->run(
			'scope-b',
			$source
		),
		'changed:1'
	),
	'Unfiltered collection failed to receive changed tags.'
);
$native->applyTransaction = static function(array $queries) use ($native): void { $native->tags[22] = ['keep']; };
$tags->replaceEntryTags(22, ['keep']);
$db->failUpsert = true;
check(
	str_contains(
		$runner->run(
			'scope-a',
			$source
		),
		'errors:1'
	) && $db->rollbacks === 1,
	'Failed queue write did not roll back.'
);
check(
	$db->seen['scope-a'][$cid]['missing_since'] !== null && count($db->requests) === 2,
	'Rollback lost pending refresh or restored stale content.'
);
$db->failUpsert = false;
$native->afterRead = static function() use ($scheduler): void { $scheduler->requestRefreshForSource(
	'xrm',
	'entry',
	[22]
); };
check(str_contains($runner->run('scope-a', $source), 'changed:1'), 'Restored include tag did not requeue upsert.');
check(
	count(
		array_filter(
			$db->requests,
			static fn(array $r): bool => $r['scope'] === 'scope-a'
		)
	) === 1,
	'Concurrent event was acknowledged with an older snapshot.'
);
check(str_contains($runner->run('scope-a', $source), 'changed:0'), 'Later event did not reconcile idempotently.');
$runner->run('scope-b', $source);
$native->failTransaction = true;
$beforeEvents = count($observed);
try { $tags->replaceEntryTags(22, []); throw new LogicException('Expected transaction error.'); }
catch (RuntimeException $e) { check(
	$e->getMessage() === 'Native transaction failed.',
	'Unexpected mutation failure.'
); }
check(
	count($observed) === $beforeEvents && $db->requests === [],
	'Failed native transaction produced a successful event.'
);
$native->failTransaction = false;
$native->entries[22]['access'] = 'read';
try { $entries->updateEntry(22, ['set' => ['archive' => 1]]); throw new LogicException('Expected denied update.'); }
catch (Base3\ResourceFoundation\Exception\AccessDeniedException) { check(true, 'Native update denial.'); }
check(count($observed) === $beforeEvents && $db->requests === [], 'Denied change emitted an event.');
$native->entries[22]['access'] = 'edit';
$native->relations[22] = [23];
$native->applyTransaction = null;
$native->entries[24] = nativeRow(24);
$relations->replaceRelations(22, [24]);
check(end($observed)[0]->entryIds === [22, 23, 24], 'Relation replacement omitted old/new peers.');
$runner->run('scope-a', $source); $runner->run('scope-b', $source);
$native->relations[23] = [22];
$scheduler->requestRefreshForSource('xrm', 'entry', [22, 23]);
$runner->run('scope-a', $source); $runner->run('scope-b', $source);
$peerCid = strtoupper(md5('xrm|entry|' . $provider->fetchUnitBySourceIntId(23)->sourceLocator));
$originVersion = $db->seen['scope-b'][$cid]['last_seen_version_token'];
$peerVersion = $db->seen['scope-b'][$peerCid]['last_seen_version_token'];
$native->applyTransaction = static function(array $queries) use ($native): void { $native->relations[22] = []; $native->relations[23] = []; };
$relations->removeRelations(22, [23]);
check(end($observed)[0]->entryIds === [22, 23], 'Last allocation removal must notify both endpoints.');
$runner->run('scope-a', $source);
check(
	str_contains(
		$runner->run(
			'scope-b',
			$source
		),
		'changed:2'
	),
	'Both indexed endpoints must be refreshed when a relation is removed.'
);
check(
	$db->seen['scope-b'][$cid]['last_seen_version_token'] !== $originVersion && $db->seen['scope-b'][$peerCid]['last_seen_version_token'] !== $peerVersion,
	'Relation removal did not change both fingerprints.'
);
check(
	$provider->fetchContent(
		$provider->fetchUnitBySourceIntId(22)->sourceLocator,
		null,
		22
	)['metadata']['allocs'] === [],
	'Last allocation remains in payload.'
);
$native->relations[22] = [23];
$native->relations[23] = [22];
$native->applyTransaction = null;
check($entries->deleteEntry(22), 'Native deletion failed.');
check(
	end($observed)[0]->operation === 'deleted' && end($observed)[0]->entryIds === [
		22,
		23
	],
	'Delete event omitted identity/peers.'
);
check(
	str_contains(
		$runner->run(
			'scope-a',
			$source
		),
		'deleted:1'
	),
	'Deleted native entry did not queue vector deletion.'
);
check($db->seen['scope-a'][$cid]['missing_since'] !== null, 'Deleted entry remains active in inventory.');
$runner->run('scope-b', $source);
$native->applyTransaction = static function(array $queries) use ($native): void { $native->entries[22] = nativeRow(22); $native->tags[22] = ['keep']; };
check((int)$entries->createEntry(['type' => 'text', 'allocs' => [23]]) === 22, 'Native create failed.');
check(
	end($observed)[0]->operation === 'created' && end($observed)[0]->entryIds === [
		22,
		23
	],
	'Create event omitted peers.'
);
$extractor = new EmbeddingQueueExtractorAgentResource(
	$db,
	new ConversationConfigValueResolverDouble(),
	$map,
	$factory,
	$repo,
	$state
);
$extractor->setConfig(['orchestrator_id' => 'scope-a', 'collection_key' => 'a', 'claim_limit' => 5]);
check($extractor->extract(new AgentContext()) === [], 'Refresh jobs reached the vector extractor.');
// A complete inventory still reconciles sources without events.
$state->set('missionbay.embedding.enqueue.scope-a.requested_scan', 'manual');
check(str_contains($runner->run('scope-a', $source), 'inventory complete'), 'Full inventory no longer completes.');
check($db->seen['scope-a'][$cid]['missing_since'] === null, 'Current source was swept after refresh.');
check(
	$state->get('missionbay.embedding.enqueue.scope-a.completed_scan_request') === 'manual',
	'Scan request completion not recorded.'
);
check($runner->run('scope-c', $source) === 'Skip (orchestrator disabled)', 'Disabled scope was processed.');
// Simulate a previously advanced cursor and a live entry not yet touched by this scan.
$prefix = 'missionbay.embedding.enqueue.scope-a.';
$state->set($prefix . 'scan_started_at', 'next-scan');
$state->set($prefix . 'scan_request', 'manual');
$state->set($prefix . 'provider.xrmentrycontentprovider.xrm.entry.cursor', '1970-01-01 00:00:00|100');
$native->entries[22]['data']['text'] = 'Changed behind cursor';
$before = $db->seen['scope-a'][$cid]['last_seen_version_token'];
check(str_contains($runner->run('scope-a', $source), 'inventory complete'), 'Lookup sweep did not complete.');
check(
	$db->seen['scope-a'][$cid]['missing_since'] === null && $db->seen['scope-a'][$cid]['inventory_scan_token'] === 'next-scan',
	'Live source behind cursor was incorrectly deleted.'
);
check(
	$db->seen['scope-a'][$cid]['last_seen_version_token'] !== $before,
	'Sweep failed to refresh changed content behind cursor.'
);
// The native XRM relation-placeholder type is not a local content entry.
$placeholder = static function(int $id): array {
	return array_replace(nativeRow($id), ['type_id' => 1, 'type' => '', 'data' => null]);
};
$native->entries[20] = $placeholder(20);
$native->entries[21] = $placeholder(21);
$native->entries[23] = nativeRow(23);
$native->entries[24] = $placeholder(24);
$native->entries[25] = array_replace(nativeRow(25), ['archive' => 1, 'access' => 'none']);
$native->entries[26] = $placeholder(26);
$cursor = new ContentCursorDto('1970-01-01 00:00:00', 0);
$batch = $provider->fetchChanged($cursor, 2);
check(
	array_map(
		static fn($unit): int => $unit->sourceIntId,
		$batch->units
	) === [
		22,
		23
	],
	'Placeholders consumed the first SQL page limit.'
);
check($batch->nextCursor->changedId === 23, 'Content page cursor did not advance to the last actual entry.');
$sql = (new MysqlReportQueryCompiler(new MemoraQuerySchemaProvider()))->compile(end($native->queries))->sql;
check(
	str_contains(
		$sql,
		'`base3system_sysentry`.`type_id` != 1'
	) && str_contains(
		$sql,
		'LIMIT 2'
	) && str_contains(
		$sql,
		'ORDER BY `base3system_sysentry`.`id` ASC'
	),
	'Native placeholder exclusion was not compiled before the page limit.'
);
$batch = $provider->fetchChanged($batch->nextCursor, 2);
check(
	array_map(
		static fn($unit): int => $unit->sourceIntId,
		$batch->units
	) === [25],
	'Archived/private entry after a placeholder was lost.'
);
check($provider->fetchChanged($batch->nextCursor, 2)->units === [], 'A trailing reference placeholder is not content.');
check($provider->fetchUnitBySourceIntId(24) === null, 'Exact lookup treated a reference placeholder as content.');
$sql = (new MysqlReportQueryCompiler(new MemoraQuerySchemaProvider()))->compile(end($native->queries))->sql;
check(
	str_contains(
		$sql,
		'`base3system_sysentry`.`type_id` != 1'
	) && str_contains(
		$sql,
		'`base3system_sysentry`.`id` = 24'
	),
	'Exact content lookup did not compile both native constraints.'
);
check(
	$provider->fetchContent(
		strtoupper(bin2hex($native->entries[24]['uuid'])),
		null,
		24
	) === [],
	'Placeholder body lookup must report absence of local content.'
);
check(
	array_column(
		$entries->getInventoryEntriesByIds(
			[
				23,
				24
			]
		),
		'id'
	) === [
		23,
		24
	],
	'Relation lookup discarded a reference placeholder.'
);
$sql = (new MysqlReportQueryCompiler(new MemoraQuerySchemaProvider()))->compile(end($native->queries))->sql;
check(
	!str_contains(
		$sql,
		'`base3system_sysentry`.`type_id` != 1'
	),
	'The content exclusion leaked into the native reference lookup.'
);
$native->relations[22] = [24, 23, 24];
$beforeQueries = count($native->queries);
$metadata = $provider->fetchContent($provider->fetchUnitBySourceIntId(22)->sourceLocator, null, 22)['metadata'];
check(
	$metadata['allocs'] === [
		23,
		24
	] && !array_key_exists(
		'ref_uuids',
		$metadata
	),
	'Native allocations must use one sorted peer-ID list.'
);
check(
	count(
		array_filter(
			array_slice(
				$native->queries,
				$beforeQueries
			),
			static fn(array $q): bool => ($q['table'] ?? '') === 'base3system_sysentry'
		)
	) === 2,
	'Allocation projection must not load each peer entry.'
);
// A native reference can exist without local indexable content or a usable UUID.
// The selected entry is valid; the old UUID projection failed its entire scan.
$native->entries[24]['uuid'] = null;
check(
	$provider->fetchContent(
		$provider->fetchUnitBySourceIntId(22)->sourceLocator,
		null,
		22
	)['metadata']['allocs'] === [
		23,
		24
	],
	'An unrelated peer UUID must not prevent indexing a valid local entry.'
);
$native->entries[24] = $placeholder(24);
$native->entries[25]['uuid'] = null;
try { $provider->fetchChanged(
	new ContentCursorDto(
		'1970-01-01 00:00:00',
		23
	),
	2
); throw new LogicException('Unexpected valid entry with missing UUID.'); }
catch (RuntimeException $e) { check(
	$e->getMessage() === 'Invalid native XRM entry UUID for entry ID 25 (hex length 0).',
	'Actual invalid content identity must fail with its ID.'
); }
$native->entries[25]['uuid'] = nativeRow(25)['uuid'];
$native->entries[25]['type'] = '';
try { $provider->fetchChanged(
	new ContentCursorDto(
		'1970-01-01 00:00:00',
		23
	),
	2
); throw new LogicException('Unexpected valid content entry with blank alias.'); }
catch (RuntimeException $e) { check(
	$e->getMessage() === 'Native XRM entry type unavailable for entry ID 25.',
	'A genuinely invalid content type must fail with its ID.'
); }
$native->entries[25]['type'] = 'text';
// Moving an entry away leaves its UUID but removes its local content.
$native->entries[22] = array_replace($native->entries[22], ['type_id' => 1, 'type' => '', 'data' => null]);
$scheduler->requestRefreshForSource('xrm', 'entry', [22]);
check(
	str_contains(
		$runner->run(
			'scope-a',
			$source
		),
		'deleted:1'
	),
	'A moved entry was not withdrawn from the local index.'
);
check($db->seen['scope-a'][$cid]['missing_since'] !== null, 'Moved entry still present in inventory.');
$runner->run('scope-b', $source);
$native->entries[22] = nativeRow(22);
$scheduler->requestRefreshForSource('xrm', 'entry', [22]);
check(str_contains($runner->run('scope-a', $source), 'changed:1'), 'Restored local content was not requeued.');
check($db->seen['scope-a'][$cid]['missing_since'] === null, 'Restored entry remains missing.');
$runner->run('scope-b', $source);
$beforeEvents = count($observed);
check(!$entries->deleteEntry(999) && count($observed) === $beforeEvents, 'Absent entry produced a delete event.');
// Reproduce the initial XRM load: excluded types, 700 projects and one text.
// Use the existing inventory and extractor, and populate the fixture's claimable
// queue rows from the inventory generated by the actual runner.
$typeCriterion = new XrmEntryTypeEmbeddingFilterCriterion($structure, $provider);
$map->instances[IEmbeddingFilterCriterion::class] = [$typeCriterion];
$repo->saveConfig(
	'scope-a',
	'embedding',
	'vectors',
	'a',
	[
		[
			'criterion' => $typeCriterion::getName(),
			'config' => [
				'values' => [
					'project',
					'text'
				]
			]
		]
	],
	true
);
$native->typeCatalogue = [
	['id' => 2, 'alias' => 'text', 'dbtable' => '', 'primary' => 'id'],
	['id' => 3, 'alias' => 'contact', 'dbtable' => '', 'primary' => 'id'],
	['id' => 4, 'alias' => 'project', 'dbtable' => '', 'primary' => 'id']
];
$native->entries = $native->tags = $native->groups = $native->users = $native->relations = [];
for ($i = 1; $i <= 2101; $i++) {
	$alias = $i >= 891 && $i <= 1590 ? 'project' : ($i === 2101 ? 'text' : 'contact');
	$native->entries[$i] = array_replace(
		nativeRow($i),
		[
			'uuid' => hex2bin(
				str_pad(
					dechex($i),
					32,
					'0',
					STR_PAD_LEFT
				)
			),
			'type_id' => $alias === 'project' ? 4 : ($alias === 'text' ? 2 : 3),
			'type' => $alias,
			'archive' => $i === 2101 ? 1 : 0
		]
	);
}
$state = new EmbeddingRefreshTestState();
$db = new EmbeddingRefreshTestQueueDatabase();
$evaluator = new EmbeddingFilterEvaluator($map);
$runner = new EmbeddingInventoryRunner($db, $state, $repo, $evaluator, $map);
$prefix = 'missionbay.embedding.enqueue.scope-a.';
$cursorKey = $prefix . 'provider.xrmentrycontentprovider.xrm.entry.cursor';
$compiled = $evaluator->compile($repo->getConfig('scope-a')['filters'], 'xrm');
$first = $provider->fetchChanged($cursor, 2, $compiled);
check(
	array_map(
		static fn($unit): int => $unit->sourceIntId,
		$first->units
	) === [
		891,
		892
	],
	'Excluded types consumed the native page.'
);
$sql = (new MysqlReportQueryCompiler(new MemoraQuerySchemaProvider()))->compile(end($native->queries))->sql;
// The actual compiler encodes text as UTF-8 byte literals, not quoted SQL strings.
check(
	str_contains(
		$sql,
		'CAST(CHAR(112, 114, 111, 106, 101, 99, 116) AS CHAR CHARACTER SET UTF8MB4)'
	) && str_contains(
		$sql,
		'CAST(CHAR(116, 101, 120, 116) AS CHAR CHARACTER SET UTF8MB4)'
	) && str_contains(
		$sql,
		'CAST(`base3system_systype`.`alias` AS CHAR CHARACTER SET UTF8MB4)'
	) && str_contains(
		$sql,
		'`base3system_sysentry`.`type_id` IN (SELECT'
	) && str_contains(
		$sql,
		'LIMIT 2'
	),
	'Native type filter not compiled before the limit: ' . $sql
);
$second = $provider->fetchChanged($first->nextCursor, 2, $compiled);
check(
	array_map(
		static fn($unit): int => $unit->sourceIntId,
		$second->units
	) === [
		893,
		894
	],
	'Filtered native cursor skipped or repeated entries.'
);
$intersected = [...$compiled, ['criterion' => $typeCriterion, 'config' => ['values' => ['text']]]];
check(
	array_map(
		static fn($unit): int => $unit->sourceIntId,
		$provider->fetchChanged(
			$cursor,
			2,
			$intersected
		)->units
	) === [2101],
	'Several type criteria must intersect.'
);
$beforeQueries = count($native->queries);
check(
	$provider->fetchChanged(
		$cursor,
		2,
		[
			...$compiled,
			[
				'criterion' => $typeCriterion,
				'config' => ['values' => ['contact']]
			]
		]
	)->units === [],
	'Disjoint type selection must admit none.'
);
check(count($native->queries) === $beforeQueries, 'Disjoint selection accidentally queried the whole inventory.');
check(
	array_map(
		static fn($unit): int => $unit->sourceIntId,
		$provider->fetchChanged(
			$cursor,
			2
		)->units
	) === [
		1,
		2
	],
	'Unfiltered scan changed behavior.'
);
// All selected content UUIDs are valid. One related, excluded peer has no UUID.
$native->entries[1]['uuid'] = null;
$native->relations[891] = [1, 2, 1];
$beforeQueries = count($native->queries);
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'inventory complete - changed:701'
	) && str_contains(
		$status,
		'scanned:701'
	) && str_contains(
		$status,
		'errors:0'
	),
	'701 selected entries were not reconciled in one native page: ' . $status
);
check(
	count($db->seen['scope-a']) === 701 && $state->get($cursorKey) === '1970-01-01 00:00:00|2101',
	'Selected inventory or cursor incorrect.'
);
foreach (array_slice($native->queries, $beforeQueries) as $query) {
	if (($query['table'] ?? '') !== 'base3system_sysentry') continue;
	// Only the selected rows may be resolved individually; excluded rows
	// must not trigger a type or content lookup.
	$assertIds = static function(array $condition) use (&$assertIds): void {
		if (!isset($condition['type'])) {
			foreach ($condition as $child) if (is_array($child)) $assertIds($child);
			return;
		}
		if (($condition['operator'] ?? '') === 'AND') { $assertIds($condition['params']); return; }
		if (($condition['operator'] ?? '') === '=' && ($condition['params'][0]['field'] ?? '') === 'id') {
			$id = (int)$condition['params'][1];
			if (!(($id >= 891 && $id <= 1590) || $id === 2101)) throw new RuntimeException('Excluded entry was loaded individually: ' . $id);
		}
	};
	$assertIds($query['where'] ?? []);
}
check(true, 'Excluded types were not individually loaded.');
$entry891 = $provider->fetchUnitBySourceIntId(891);
$entry891Cid = strtoupper(md5('xrm|entry|' . $entry891->sourceLocator));
$beforeToken = $db->seen['scope-a'][$entry891Cid]['last_seen_version_token'];
check(
	$provider->fetchContent(
		$entry891->sourceLocator,
		null,
		891
	)['metadata']['allocs'] === [
		1,
		2
	],
	'Excluded peer relations were lost.'
);
// The existing event path refreshes both ends and updates a metadata-only fingerprint.
$native->applyTransaction = static function(array $queries) use ($native): void { $native->relations[891] = [2]; };
$relations->removeRelations(891, [1]);
$native->applyTransaction = null;
$runner->requestRefresh('scope-a', 'xrm', 'entry', [891]);
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'changed:1'
	) && str_contains(
		$status,
		'errors:0'
	),
	'Allocation removal did not reconcile: ' . $status
);
check(
	$db->seen['scope-a'][$entry891Cid]['last_seen_version_token'] !== $beforeToken,
	'Allocation removal did not change the inventory fingerprint.'
);
check(
	$provider->fetchContent(
		$entry891->sourceLocator,
		null,
		891
	)['metadata']['allocs'] === [2],
	'Removed relation remains in the current metadata.'
);
$native->entries[1]['uuid'] = hex2bin(str_pad(dechex(1), 32, '0', STR_PAD_LEFT));
// A larger selected inventory still obeys the existing 1000-unit budget and
// permits already-reconciled upserts while subsequent pages are pending.
for ($i = 701; $i <= 2100; $i++) {
	$native->entries[$i]['type'] = 'project';
	$native->entries[$i]['type_id'] = 4;
}
$state = new EmbeddingRefreshTestState();
$db = new EmbeddingRefreshTestQueueDatabase();
$runner = new EmbeddingInventoryRunner($db, $state, $repo, $evaluator, $map);
$extractor = new EmbeddingQueueExtractorAgentResource(
	$db,
	new ConversationConfigValueResolverDouble(),
	$map,
	$factory,
	$repo,
	$state
);
$extractor->setConfig(['orchestrator_id' => 'scope-a', 'collection_key' => 'a', 'claim_limit' => 5]);
check(
	$extractor->extract(new AgentContext()) === [] && $db->reads === [],
	'An unstarted selection must not claim work.'
);
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'inventory continuing - changed:1000'
	) && str_contains(
		$status,
		'scanned:1000'
	),
	'First bounded native page did not reconcile 1000 selected entries: ' . $status
);
check(
	$state->get($cursorKey) === '1970-01-01 00:00:00|1700' && !$state->has($prefix . 'completed_selection'),
	'First page incorrectly completed the full scan.'
);
$rows = array_values($db->seen['scope-a']);
check(count($rows) === 1000, 'First page inventory count.');
$queueRow = static function(int $id, array $seen): array {
	return [
		'job_id' => $id,
		'scope' => 'scope-a',
		'job_type' => 'upsert',
		'state' => 'pending',
		'priority' => 1,
		'attempts' => 0,
		'content_id_hex' => $seen['cid'],
		'source_kind' => $seen['source_kind'],
		'source_locator' => $seen['source_locator'],
		'source_int_id' => $seen['source_int_id'],
		'source_version' => $seen['last_seen_version'],
		'source_version_token' => $seen['last_seen_version_token']
	];
};
foreach (range(10, 17) as $index => $id) $db->vectorJobs[$id] = $queueRow($id, $rows[$index]);
$db->vectorJobs[1] = array_replace($queueRow(1, $rows[0]), ['source_version_token' => 'obsolete']);
$db->vectorJobs[2] = array_replace($queueRow(2, $rows[1]), ['job_type' => 'delete']);
$db->vectorJobs[3] = array_replace($queueRow(3, $rows[2]), ['scope' => 'scope-b']);
$db->vectorJobs[4] = array_replace($queueRow(4, $rows[3]), ['content_id_hex' => str_repeat('F', 32)]);
$db->seen['scope-a'][$rows[0]['cid']]['inventory_scan_token'] = str_repeat('f', 32);
$runner->requestRefresh('scope-a', 'xrm', 'entry', [$rows[4]['source_int_id']]);
$db->afterVectorSelect = static function() use ($runner, $rows): void { $runner->requestRefresh(
	'scope-a',
	'xrm',
	'entry',
	[$rows[1]['source_int_id']]
); };
$items = $extractor->extract(new AgentContext());
check(
	array_map(
		static fn($item): int => (int)$item->id,
		$items
	) === [
		12,
		13,
		15,
		16
	],
	'Partial scan claimed stale, foreign, deleted, refreshing or unverified work.'
);
check(
	$db->vectorJobs[11]['state'] === 'pending' && $db->vectorJobs[14]['state'] === 'pending',
	'Refresh arriving during claim must block that claim.'
);
foreach ($items as $item) $extractor->ack($item);
check(
	$db->vectorJobs[12]['state'] === 'done' && !$state->has($prefix . 'completed_selection'),
	'A valid upsert could not finish while inventory remained pending.'
);
// The remaining selected page (and targeted requests) completes the scan.
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'inventory complete'
	) && str_contains(
		$status,
		'errors:0'
	),
	'Final inventory page did not complete: ' . $status
);
check(
	$state->get($cursorKey) === '1970-01-01 00:00:00|2101' && count($db->seen['scope-a']) === 1401,
	'Selected projects/text or cursor were lost.'
);
check(
	$state->has($prefix . 'completed_selection') && !$state->has($prefix . 'scan_started_at'),
	'Completion state was not retained.'
);
// Completed selection uses the ordinary bounded claim for both job types.
$db->vectorJobs = [
	20 => $queueRow(
		20,
		$rows[8]
	),
	21 => array_replace(
		$queueRow(
			21,
			$rows[9]
		),
		['job_type' => 'delete']
	)
];
$items = $extractor->extract(new AgentContext());
check(
	array_map(
		static fn($item): int => (int)$item->id,
		$items
	) === [
		20,
		21
	] && !$items[0]->isDelete() && $items[1]->isDelete(),
	'Completed selection did not release ordinary upsert and delete claims.'
);
$extractor->ack($items[0]);
$db->vectorJobs[22] = $queueRow(22, $rows[10]);
// A new selection must not reuse another selection's claims.
$repo->saveConfig(
	'scope-a',
	'embedding',
	'vectors',
	'a',
	[
		[
			'criterion' => $typeCriterion::getName(),
			'config' => ['values' => ['text']]
		]
	],
	true
);
$beforeReads = count($db->reads);
check(
	$extractor->extract(new AgentContext()) === [] && count($db->reads) === $beforeReads,
	'New selection claimed old pending jobs before its scan started.'
);
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'scanned:1'
	) && str_contains(
		$status,
		'changed:0'
	) && str_contains(
		$status,
		'inventory continuing'
	),
	'Restricted selection must enumerate only text, then reconcile the remaining old project entries: ' . $status
);
check($extractor->extract(new AgentContext()) === [], 'Unreconciled old jobs escaped the new selection.');
// Native entries can exist without a typed data row, even for a type with a
// configured data table. Exercise the actual Memora load extension rather
// than returning a preassembled data array from the inventory query double.
$map->instances[IMemoraQueryExtension::class][] = new LoadDataExtension($native);
$map->instances[IMemoraQueryExtension::class][] = new LoadNameExtension(new NoUsermanager(), $native);
$typedCreate = new CreateTypedDataCreateExtension($native);
check(
	!$typedCreate->isApplicable(
		[
			'type' => 'project',
			'name' => 'Name only'
		]
	),
	'Native create requires a typed payload.'
);
check(
	!$typedCreate->isApplicable(
		[
			'type' => 'text',
			'data' => []
		]
	),
	'Native create requires a nonempty typed payload.'
);
$native->typeCatalogue = [
	['id' => 4, 'alias' => 'project', 'dbtable' => 'test_project_data', 'primary' => 'id'],
	['id' => 2, 'alias' => 'text', 'dbtable' => 'test_text_data', 'primary' => 'id']
];
$native->entries = $native->tags = $native->groups = $native->users = $native->relations = [];
$native->typedRows = ['test_project_data' => [], 'test_text_data' => []];
for ($i = 1; $i <= 1100; $i++) {
	$type = $i <= 854 ? 'project' : 'text';
	// The second page contains both kinds, including a project without data
	// after 33 successful entries and a text without data at the last ID.
	if ($i === 1034) $type = 'project';
	if ($i === 854) $type = 'text';
	$native->entries[$i] = array_replace(
		nativeRow($i),
		[
			'uuid' => hex2bin(
				str_pad(
					dechex($i),
					32,
					'0',
					STR_PAD_LEFT
				)
			),
			'type_id' => $type === 'project' ? 4 : 2,
			'type' => $type,
			'name' => 'Native name ' . $i
		]
	);
	unset($native->entries[$i]['data']);
	if (!in_array(
		$i,
		[
			1034,
			1100
		],
		true
	)) $native->typedRows['test_' . $type . '_data'][] = [
		'id' => $i,
		'name' => 'Native name ' . $i,
		'body' => 'Body ' . $i
	];
}
$native->tags[1034] = ['keep'];
$native->relations[1034] = [1, 1100];
$native->users[1034] = [['user_id' => 42, 'mode' => 'visitor']];
$native->groups[1034] = [['group_id' => 5, 'mode' => 'owner']];
$repo->saveConfig(
	'scope-a',
	'embedding',
	'vectors',
	'a',
	[
		[
			'criterion' => $typeCriterion::getName(),
			'config' => [
				'values' => [
					'project',
					'text'
				]
			]
		]
	],
	true
);
$state = new EmbeddingRefreshTestState();
$db = new EmbeddingRefreshTestQueueDatabase();
$runner = new EmbeddingInventoryRunner($db, $state, $repo, $evaluator, $map);
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'inventory continuing - changed:1000'
	) && count($db->seen['scope-a']) === 1000,
	'First page did not reconcile: ' . $status
);
check($state->get($cursorKey) === '1970-01-01 00:00:00|1000', 'Initial cursor mismatch.');
check(
	!array_key_exists(
		'data',
		$entries->getInventoryEntry(
			1034,
			true
		)
	),
	'Native absence must be represented by an omitted data field.'
);
// A failed data query must never be mistaken for the successful absence of a row.
$native->failTypedReadAt = 1034;
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'errors:1'
	) && str_contains(
		$status,
		'Native typed data query failed.'
	),
	'Typed data query failure was swallowed: ' . $status
);
check(
	count($db->seen['scope-a']) === 1033 && !$state->has($prefix . 'completed_selection') && $state->get($cursorKey) === '1970-01-01 00:00:00|1000',
	'Failed data query lost committed entries or advanced the cursor.'
);
$native->failTypedReadAt = null;
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'inventory complete - changed:67'
	) && str_contains(
		$status,
		'errors:0'
	) && str_contains(
		$status,
		'scanned:100'
	),
	'Optional typed data must not stop inventory: ' . $status
);
check(
	count($db->seen['scope-a']) === 1100 && $state->get($cursorKey) === '1970-01-01 00:00:00|1100' && $state->has($prefix . 'completed_selection'),
	'The complete selected native inventory was not recorded.'
);
$unit = $provider->fetchUnitBySourceIntId(1034);
$content = $provider->fetchContent($unit->sourceLocator, null, 1034);
check(
	$content['content']['payload'] === [] && $content['content']['name'] === 'Native name 1034',
	'Name-only project content was not preserved.'
);
check(
	$content['metadata']['tags'] === ['keep'] && $content['metadata']['allocs'] === [
		1,
		1100
	] && $content['metadata']['users'] === [42] && $content['metadata']['groups'] === [5],
	'Name-only entry lost native graph or ACL metadata.'
);
$unit = $provider->fetchUnitBySourceIntId(1100);
check(
	$provider->fetchContent(
		$unit->sourceLocator,
		null,
		1100
	)['content']['payload'] === [],
	'Name-only text entry was not preserved.'
);
$unit = $provider->fetchUnitBySourceIntId(1035);
check(
	$provider->fetchContent(
		$unit->sourceLocator,
		null,
		1035
	)['content']['payload']['body'] === 'Body 1035',
	'Existing typed data was discarded.'
);
// The ordinary worker claims and builds the same source content, without a new path.
$entryId = 1034;
$unit = $provider->fetchUnitBySourceIntId($entryId);
$cid = strtoupper(md5('xrm|entry|' . $unit->sourceLocator));
$db->vectorJobs = [1 => $queueRow(1, $db->seen['scope-a'][$cid])];
$extractor = new EmbeddingQueueExtractorAgentResource(
	$db,
	new ConversationConfigValueResolverDouble(),
	$map,
	$factory,
	$repo,
	$state
);
$extractor->setConfig(['orchestrator_id' => 'scope-a', 'collection_key' => 'a', 'claim_limit' => 5]);
$items = $extractor->extract(new AgentContext());
check(
	count($items) === 1 && $items[0]->content['name'] === 'Native name 1034' && $items[0]->content['payload'] === [] && $items[0]->metadata['allocs'] === [
		1,
		1100
	],
	'Worker could not extract the same name-only entry.'
);
$parser = new \Base3\MissionBayXrm\Resource\XrmProjectMetaParserAgentResource();
check($parser->supports($items[0]), 'The existing project parser rejected the name-only item.');
$parsed = $parser->parse($items[0]);
$chunker = new \Base3\MissionBay\Resource\Chunker\Xrm\XrmChunkerAgentResource(new ConversationConfigValueResolverDouble());
check(
	$chunker->supports($parsed) && $parsed->structured['name'] === 'Native name 1034' && $parsed->metadata['allocs'] === [
		1,
		1100
	],
	'Name-only item lost native content before chunking.'
);
// Adding a real data row later must update the existing identity/fingerprint.
$beforeToken = $db->seen['scope-a'][$cid]['last_seen_version_token'];
$native->typedRows['test_project_data'][] = ['id' => $entryId, 'body' => 'New real body'];
$runner->requestRefresh('scope-a', 'xrm', 'entry', [$entryId]);
$status = $runner->run('scope-a', $source);
check(
	str_contains(
		$status,
		'changed:1'
	) && str_contains(
		$status,
		'errors:0'
	) && $db->seen['scope-a'][$cid]['last_seen_version_token'] !== $beforeToken,
	'New typed data was not reconciled at the existing identity: ' . $status
);
echo "Embedding refresh integration smoke: $checks checks passed (database doubles)\n";
