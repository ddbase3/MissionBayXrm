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

use Base3\Core\CorePlugin;
use Base3\Core\ModuleRegistry;
use Base3\Core\PluginClassMap;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Api\IAssetResolver;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Api\IMvcView;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\LinkTarget\Api\ILinkTargetService;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\CoreFoundation\Settings\Api\ISettingsStore;
use Base3\CoreFoundation\State\Api\IStateStore;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\CoreFoundation\Util\DynamicMockFactory;
use Base3\Memora\Api\IMemoraQueryService;
use Base3\Memora\MemoraPlugin;
use Base3\MissionBay\Display\EmbeddingOrchestratorConfigAdminDisplay;
use Base3\MissionBay\MissionBayPlugin;
use Base3\MissionBay\Test\Display\Fixture\AgentAdminHitlAuthorization;
use Base3\MissionBay\Test\Display\Fixture\AgentAdminHitlRequest;
use Base3\MissionBay\Test\Display\Fixture\AgentAdminHitlTranslation;
use Base3\MissionBay\Test\Service\ConversationSessionDouble;
use Base3\MissionBay\Test\Service\ConversationSettingsStoreDouble;
use Base3\MissionBayXrm\EmbeddingFilter\XrmEntryTypeEmbeddingFilterCriterion;
use Base3\MissionBayXrm\EmbeddingFilter\XrmIncludeTagsEmbeddingFilterCriterion;
use Base3\MissionBayXrm\EmbeddingFilter\XrmExcludeTagsEmbeddingFilterCriterion;
use Base3\MissionBayXrm\MissionBayXrmPlugin;
use Base3\MissionBayXrm\Provider\XrmEntryContentProvider;
use Base3\MissionBayXrm\Retrieval\XrmRetrievalCollectionDefinition;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestNativeQuery;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestQueueDatabase;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestState;

$root = dirname(__DIR__, 4);
$tmp = sys_get_temp_dir() . '/base3-embedding-catalogue-' . bin2hex(random_bytes(8));
if (!mkdir($tmp, 0700)) throw new RuntimeException('Cannot create isolated test directory.');
$completed = false;
register_shutdown_function(
	static function() use ($tmp, &$completed): void {
		foreach (glob($tmp . '/*') as $file) unlink($file);
		rmdir($tmp);
		// ClassMap can exit during instantiation without a nonzero exit code.
		if (!$completed) {
			fwrite(STDERR, "Embedding catalogue bootstrap did not complete.\n");
			exit(1);
		}
	}
);
define('DIR_PLUGIN', $root . '/plugin/');
define('DIR_TMP', $tmp . '/');
require_once $root . '/bootstrap/Autoloader.php';
Base3\Bootstrap\Autoloader::register();

$checks = 0;
function check(bool $condition, string $message): void {
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}
function bootstrap(EmbeddingOrchestratorConfigAdminDisplay $display): array {
	return json_decode($display->getOutput('json'), true, 512, JSON_THROW_ON_ERROR);
}
function choices(array $response, string $criterion): array {
	foreach ($response['criteria'] as $row) {
		if ($row['id'] === $criterion) return array_column(
			$row['schema']['properties']['values']['items']['oneOf'],
			'const'
		);
	}
	throw new RuntimeException('Missing criterion: ' . $criterion);
}

$container = new ServiceLocator();
$map = new PluginClassMap($container);
$request = new AgentAdminHitlRequest();
$request->body = ['action' => 'bootstrap'];
$auth = new AgentAdminHitlAuthorization();
$auth->decision = AuthorizationDecision::allow();
$container->set(IContainer::class, $container, IContainer::SHARED)
	->set(IClassMap::class, $map, IContainer::SHARED)
	->set(IModuleRegistry::class, new ModuleRegistry(), IContainer::SHARED)
	->set(IRequest::class, $request, IContainer::SHARED)
	->set(IAuthorizationService::class, $auth, IContainer::SHARED)
	->set(ISession::class, new ConversationSessionDouble(), IContainer::SHARED)
	->set(ITranslation::class, new AgentAdminHitlTranslation(), IContainer::SHARED)
	->set(IStateStore::class, new EmbeddingRefreshTestState(), IContainer::SHARED);
foreach ([IMvcView::class, IAssetResolver::class, ILinkTargetService::class, IUsermanager::class] as $class) {
	$container->set($class, DynamicMockFactory::createMock($class), IContainer::SHARED);
}
$database = new EmbeddingRefreshTestQueueDatabase();
$container->set(IDatabase::class, $database, IContainer::SHARED);
$settings = new ConversationSettingsStoreDouble(
	[
		'retrieval-collection' => [
			'xrm' => [
				'backend_collection' => 'base3xrm',
				'embedding_service' => 'e',
				'vector_store_service' => 'v',
				'definition' => XrmRetrievalCollectionDefinition::getName()
			]
		],
		'embedding-orchestrator' => [
			'xrm' => [
				'embedding_preset' => 'e',
				'vector_store_preset' => 'v',
				'collection_key' => 'xrm',
				'filters' => [],
				'enabled' => false,
				'label' => 'XRM'
			]
		]
	]
);
$container->set(ISettingsStore::class, $settings, IContainer::SHARED);
(new CorePlugin($container))->init();
(new MissionBayPlugin($container))->init();
(new MemoraPlugin($container))->init();
(new MissionBayXrmPlugin($container))->init();
$native = new EmbeddingRefreshTestNativeQuery();
$container->set(IMemoraQueryService::class, $native, IContainer::SHARED);
$map->generate(true);
$display = $map->instantiate(EmbeddingOrchestratorConfigAdminDisplay::class);

$validTypes = [['id' => 2, 'alias' => 'text'], ['id' => 3, 'alias' => 'project'], ['id' => 4, 'alias' => 'text']];
$native->typeCatalogue = [
	...$validTypes,
	[
		'id' => 1,
		'alias' => ''
	],
	[
		'id' => 5,
		'alias' => '  '
	],
	[
		'id' => 6,
		'alias' => null
	]
];
$response = bootstrap($display);
check($response['ok'] === true, 'Bootstrap failed for empty native type aliases.');
check(
	choices(
		$response,
		XrmEntryTypeEmbeddingFilterCriterion::getName()
	) === [
		'project',
		'text'
	],
	'Type choices must be sorted, unique and nonempty.'
);
check(
	$response['rows'][0]['id'] === 'xrm' && $response['rows'][0]['enabled'] === false,
	'Existing orchestrator configuration lost.'
);
check(
	$response['collections'] === [
		[
			'key' => 'xrm',
			'backend_collection' => 'base3xrm',
			'source_system' => 'xrm'
		]
	],
	'Existing collection lost.'
);
check(strlen($response['csrf']) === 64, 'Missing existing CSRF token.');
check(
	$response['progress_error'] === false && $response['rows'][0]['progress']['total'] === 0,
	'Existing empty inventory status lost.'
);

$native->tagCatalogue = [
	['tag' => 'z'],
	['tag' => ' base3 '],
	['tag' => 'base3'],
	['tag' => ''],
	['tag' => '  '],
	['tag' => null]
];
$response = bootstrap($display);
check($response['ok'] === true, 'Bootstrap failed for empty native tag names.');
foreach ([
	XrmIncludeTagsEmbeddingFilterCriterion::getName(),
	XrmExcludeTagsEmbeddingFilterCriterion::getName()
] as $criterion) {
	check(
		choices(
			$response,
			$criterion
		) === [
			'base3',
			'z'
		],
		'Tag choices must match native nonempty tag normalization.'
	);
}

$native->typeCatalogue = [['id' => 1, 'alias' => null]];
$native->tagCatalogue = [['tag' => '']];
$response = bootstrap($display);
check($response['ok'] === true, 'A successful catalogue without selectable values must not break the grid.');
foreach ([
	XrmEntryTypeEmbeddingFilterCriterion::getName(),
	XrmIncludeTagsEmbeddingFilterCriterion::getName(),
	XrmExcludeTagsEmbeddingFilterCriterion::getName()
] as $criterion) {
	check(choices($response, $criterion) === [], 'Empty catalogue manufactured an option.');
}

$native->typeCatalogue = [['id' => 1]];
check(bootstrap($display)['ok'] === false, 'Missing alias column must remain a source error.');
$native->typeCatalogue = [['id' => 1, 'alias' => 123]];
check(bootstrap($display)['ok'] === false, 'Invalid alias type must remain a source error.');
$native->typeCatalogue = $validTypes;
$native->tagCatalogue = [['description' => 'missing name']];
check(bootstrap($display)['ok'] === false, 'Missing tag column must remain a source error.');
$native->tagCatalogue = [['tag' => []]];
check(bootstrap($display)['ok'] === false, 'Invalid tag type must remain a source error.');
$native->tagCatalogue = [['tag' => 'base3']];
$native->failCatalogue = true;
check(bootstrap($display)['ok'] === false, 'Failed native query must not appear as an empty successful catalogue.');
$native->failCatalogue = false;
check(bootstrap($display)['ok'] === true, 'Bootstrap must recover after a successful native read.');

$criterion = $container->get(XrmEntryTypeEmbeddingFilterCriterion::class);
try {
	$criterion->normalizeConfig(['values' => [' ']]);
	throw new RuntimeException('Blank configured type accepted.');
} catch (InvalidArgumentException $e) {
	check(true, 'Blank configured types remain invalid.');
}
$native->entries = [
	22 => [
		'id' => 22,
		'type_id' => 2,
		'uuid' => str_repeat(
			'A',
			16
		),
		'etag' => str_repeat(
			'B',
			16
		),
		'type' => '',
		'archive' => 0,
		'created' => '2026-12-08 10:00:00',
		'changed' => '2026-12-08 10:00:00'
	]
];
try {
	$container->get(XrmEntryContentProvider::class)->fetchUnitBySourceIntId(22);
	throw new LogicException('Invalid inventory entry accepted.');
} catch (RuntimeException $e) {
	check(
		$e->getMessage() === 'Native XRM entry type unavailable for entry ID 22.',
		'Expected the actual invalid inventory type error.'
	);
}
$auth->decision = AuthorizationDecision::deny();
$before = count($native->queries);
check($display->getOutput('json') === '' && http_response_code() === 403, 'Existing authorization was bypassed.');
check(count($native->queries) === $before, 'Denied bootstrap must not read the native catalogue.');
check($database->writes === [], 'Bootstrap must not mutate the queue.');
check(
	$settings->get(
		'embedding-orchestrator',
		'xrm'
	)['enabled'] === false,
	'Bootstrap must not enable an orchestrator.'
);
$completed = true;
echo 'Embedding catalogue bootstrap checks passed: ' . $checks . PHP_EOL;
