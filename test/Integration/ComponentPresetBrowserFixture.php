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

// CLI-only fixture. Uses the real ClassMap, preset repository, SettingsStore and displays.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

use Base3\Base3Backend\Translation\ModuleTranslation;
use Base3\Base3XrmWebsite\Preset\Base3QdrantComponentPresetDefinition;
use Base3\AssistantFoundation\Api\IRetrievalIndex;
use Base3\Core\AssetResolver;
use Base3\Core\Configuration\ArrayConfiguration;
use Base3\Core\Language\SingleLang\SingleLang;
use Base3\Core\LinkTarget\Standard\StandardLinkTargetService;
use Base3\Core\ModuleRegistry;
use Base3\Core\MvcView;
use Base3\Core\PluginClassMap;
use Base3\Core\ServiceLocator;
use Base3\Core\Settings\Json\JsonSettingsStore;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\MissionBay\Display\AgentComponentPresetAdminDisplay;
use Base3\MissionBay\Display\LlmConfigDisplay;
use Base3\MissionBay\Service\AgentComponentPresetRepository;
use Base3\MissionBay\Service\ConnectionConfigurationService;
use Base3\MissionBay\Service\ConfiguredServiceRuntimeResolver;
use Base3\MissionBay\Service\RetrievalCollectionConfigRepository;
use Base3\MissionBay\Resource\VectorStore\Configured\ConfiguredVectorStoreAgentResource;
use Base3\MissionBay\Test\Display\Fixture\ServiceConfigurationFixture;
use Base3\MissionBayXrm\Test\Integration\ComponentPresetTestClassMap;
use Base3\MissionBay\Resource\AgentTool\Log\LogAgentTool;
use Base3\MissionBay\Test\Service\ConversationConfigValueResolverDouble;
use Base3\MissionBay\Test\Service\MaterializerNullLogger;
use Base3\MissionBay\Resource\AgentTool\Configured\ConfiguredAgentToolResource;
use Base3\MissionBay\Test\Service\MaterializerContextFactoryDouble;
use Base3\MissionBay\Service\AgentComponentPresetMaterializer;
use Base3\MissionBay\Agent\AgentResourceFactory;
use Base3\MissionBay\Service\AgentComponentPresetCatalog;
use Base3\MissionBay\Api\IAgentTool;
use Base3\AssistantFoundation\Api\IAgentContextContributor;
use Base3\CoreFoundation\Settings\FixedSettingsDefinitionAvailability;
use Base3\MissionBay\Preset\TimeContextComponentPresetDefinition;
use Base3\MissionBay\Profile\AgentContextProfileResolver;
use Base3\MissionBay\Resource\AgentMemory\Time\TimeMemoryAgentResource;
use Base3\MissionBayXrm\Resource\XrmStructureAgentTool;
use Base3\MissionBay\Test\Display\Fixture\AgentAdminHitlAuthorization;
use Base3\MissionBay\Test\Display\Fixture\AgentAdminHitlRequest;

$root = dirname(__DIR__, 4);
$operation = $argv[1];
$language = $argv[2];
$directory = $argv[3];
$cacheDirectory = $argv[4];
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
foreach ([
	'DIR_ROOT' => $root . '/',
	'DIR_PLUGIN' => $root . '/plugin/',
	'DIR_TEST' => $root . '/test/',
	'DIR_TMP' => $cacheDirectory . '/'
] as $name => $value) {
	define($name, $value);
}
require_once DIR_ROOT . 'bootstrap/Autoloader.php';
Base3\Bootstrap\Autoloader::register();

$configuration = new ArrayConfiguration(['language' => ['main' => $language], 'directories' => ['data' => $directory]]);
$lang = new SingleLang($configuration);
$registry = new ModuleRegistry();
$translation = new ModuleTranslation($lang, $registry);
$container = new ServiceLocator();
$container->set(IModuleRegistry::class, $registry, IContainer::SHARED);
$container->set(ITranslation::class, $translation, IContainer::SHARED);
$classMap = new ComponentPresetTestClassMap($container);
require __DIR__ . "/XrmMutationFixture.php";
$read = $tool;
$structureTool = new XrmStructureAgentTool($structureAdmin, $translation);
$store = new JsonSettingsStore($configuration);
$repository = new AgentComponentPresetRepository(
	$store,
	$classMap,
	new \Base3\CoreFoundation\Settings\FixedSettingsDefinitionAvailability()
);
$logger = new MaterializerNullLogger();
$resolver = new ConversationConfigValueResolverDouble();
$connections = new ConnectionConfigurationService($store, $classMap, new FixedSettingsDefinitionAvailability());
$services = ServiceConfigurationFixture::create($store, $connections, $classMap);
$runtime = new ConfiguredServiceRuntimeResolver($services, $classMap, $resolver, $connections);
$vectorResource = new ConfiguredVectorStoreAgentResource(
	$resolver,
	$runtime,
	new RetrievalCollectionConfigRepository(
		$store,
		$runtime,
		$classMap
	)
);
foreach ([
	$read,
	$write,
	$structureTool,
	new LogAgentTool(
		$resolver,
		$logger
	),
	new TimeMemoryAgentResource($resolver),
	$vectorResource,
	new ConfiguredAgentToolResource(
		$resolver,
		$events
	)
] as $resource) {
	$classMap->resources[$resource::class] = $resource;
}
if ($operation === 'export') {
	$mcp = new \Base3\MissionBay\Resource\Mcp\McpClientAgentResource(
		new class implements \Base3\MissionBay\Api\IMcpClientFactory {
			public function create(\Base3\MissionBay\Dto\Mcp\McpClientConfig $config): \Base3\MissionBay\Api\IMcpClient {
				throw new RuntimeException('Remote requests are not allowed in this fixture.');
			}
		},
		$resolver,
		new \Base3\MissionBay\Mcp\Client\McpRemoteToolDefinitionMapper(),
		new \Base3\MissionBay\Mcp\Client\McpRemoteToolResultMapper(),
		$logger
	);
	$classMap->resources[$mcp::class] = $mcp;
}
$request = new AgentAdminHitlRequest();
$authorization = new AgentAdminHitlAuthorization();
$authorization->decision = ($input['deny'] ?? false) ? AuthorizationDecision::deny() : AuthorizationDecision::allow();
$view = new MvcView($lang);
$assets = new AssetResolver();
$links = new StandardLinkTargetService();
$display = new AgentComponentPresetAdminDisplay(
	$request,
	$view,
	$assets,
	$store,
	$links,
	$classMap,
	$authorization,
	$translation,
	$repository
);
$llm = new LlmConfigDisplay(
	$view,
	$request,
	$links,
	$services,
	$classMap,
	$authorization,
	$assets,
	$translation,
	$connections
);

if ($operation === 'repository-check') {
	$catalog = new AgentComponentPresetCatalog($repository, $classMap);
	$materializer = new AgentComponentPresetMaterializer(
		$repository,
		new AgentResourceFactory($classMap),
		new MaterializerContextFactoryDouble(),
		$logger
	);
	$result = [];
	foreach (['xrm_read', 'xrm_write', 'xrm_structure', 'fixture_log'] as $id) {
		$preset = $repository->getPreset($id);
		$materialized = $materializer->materialize($id, $materializer->createContext());
		$result[$id] = [
			'preset' => $preset,
			'resource' => $materialized->getResource() !== null ? $materialized->getResource()::getName() : null,
			'tools' => count($materialized->getTool()?->getToolDefinitions() ?? []),
			'warnings' => $materialized->getWarnings()
		];
	}
	$context = $materializer->createContext();
	$time = $materializer->materialize('time_context', $context);
	$blocks = $time->getContextContributor() !== null ? [...$time->getContextContributor()->contribute($context)] : [];
	$store->set(
		AgentContextProfileResolver::SETTINGS_GROUP,
		'existing-profile',
		[
			'label' => 'Existing profile',
			'enabled' => true,
			'contexts' => ['time_context']
		]
	);
	$profiles = new AgentContextProfileResolver($store, $repository, new AgentResourceFactory($classMap));
	$hidden = new AgentComponentPresetRepository(
		$store,
		$classMap,
		new FixedSettingsDefinitionAvailability([TimeContextComponentPresetDefinition::getName() => false])
	);
	$hiddenProfiles = new AgentContextProfileResolver($store, $hidden, new AgentResourceFactory($classMap));
	$hiddenMaterializer = new AgentComponentPresetMaterializer(
		$hidden,
		new AgentResourceFactory($classMap),
		new MaterializerContextFactoryDouble(),
		$logger
	);
	$hiddenTime = $hiddenMaterializer->materialize('time_context', $context);
	$qdrant = $materializer->materialize('base3_qdrant', $context);
	$qdrantResource = $qdrant->getResource();
	$qdrantBlocked = false;
	if ($qdrantResource instanceof ConfiguredVectorStoreAgentResource) {
		try { $qdrantResource->getOptions(); }
		catch (RuntimeException $exception) { $qdrantBlocked = str_contains(
			$exception->getMessage(),
			'Connection config is disabled: base3_qdrant_connection'
		); }
	}
	$hiddenQdrant = new AgentComponentPresetRepository(
		$store,
		$classMap,
		new FixedSettingsDefinitionAvailability([Base3QdrantComponentPresetDefinition::getName() => false])
	);
	$hiddenQdrantMaterializer = new AgentComponentPresetMaterializer(
		$hiddenQdrant,
		new AgentResourceFactory($classMap),
		new MaterializerContextFactoryDouble(),
		$logger
	);
	$excludedQdrant = $hiddenQdrantMaterializer->materialize('base3_qdrant', $context);
	$hiddenProfileRejected = false;
	try { $hiddenProfiles->resolveComponents('existing-profile'); }
	catch (RuntimeException $exception) { $hiddenProfileRejected = true; }
	echo json_encode(
		[
			'presets' => $result,
			'catalog' => $catalog->getPresetOptionsByInterface(IAgentTool::class),
			'qdrant' => [
				'preset' => $qdrant->getPreset(),
				'ready' => $qdrant->isReady(),
				'capabilities' => $qdrant->getCapabilities(),
				'config' => $qdrantResource?->getConfig(),
				'index' => $qdrantResource instanceof IRetrievalIndex,
				'catalog' => $catalog->getPresetOptionsByInterface(IRetrievalIndex::class),
				'blocked' => $qdrantBlocked,
				'no_stored_preset' => !$store->has('agent-component-preset', 'base3_qdrant'),
				'excluded' => $hiddenQdrant->hasPreset('base3_qdrant') && $hiddenQdrant->getPreset('base3_qdrant') === [] && $excludedQdrant->getResource() === null && $excludedQdrant->getWarnings() !== []
			],
			'time' => [
				'preset' => $time->getPreset(),
				'capabilities' => $time->getCapabilities(),
				'ready' => $time->isReady(),
				'block' => count($blocks) === 1 ? $blocks[0]->getContent() : null,
				'context_catalog' => $catalog->getPresetOptionsByInterface(IAgentContextContributor::class),
				'components' => $profiles->resolveComponents('existing-profile'),
				'no_stored_preset' => !$store->has('agent-component-preset', 'time_context'),
				'excluded' => $hidden->getPreset('time_context') === [] && !isset($hidden->getPresets()['time_context']) && $hidden->hasPreset('time_context'),
				'excluded_materialization' => $hiddenTime->getResource() === null && $hiddenTime->getWarnings() !== [],
				'excluded_profile_rejected' => $hiddenProfileRejected
			]
		],
		JSON_THROW_ON_ERROR
	);
	return;
}
if ($operation === 'duplicate-definition') {
	$classMap->duplicate = true;
	try { $repository->getPresets(); } catch (LogicException $exception) { echo $exception->getMessage(); return; }
	throw new RuntimeException('Duplicate definition was accepted.');
}
if ($operation === 'repository-save') {
	try {
		$repository->savePreset($input['id'], $input['preset'], $input['old_id'] ?? null);
		echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
	} catch (Throwable $exception) {
		echo json_encode(['ok' => false, 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
	}
	return;
}
if ($operation === 'repository-remove') {
	try {
		$repository->removePreset($input['id']);
		echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
	}
	catch (Throwable $exception) {
		echo json_encode(['ok' => false, 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
	}
	return;
}
if ($operation === 'json' || $operation === 'llm-json' || $operation === 'export') {
	$request->body = $input['payload'];
	$_GET = [];
	$_POST = $input['payload'];
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
	$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
	$request->initFromGlobals();
	http_response_code(200);
	$output = $operation === 'export' ? $display->getOutput('export') : ($operation === 'json' ? $display : $llm)->getOutput('json');
	echo json_encode(
		[
			'status' => http_response_code(),
			'body' => $operation === 'export' ? $output : ($output === '' ? null : json_decode(
				$output,
				true,
				512,
				JSON_THROW_ON_ERROR
			))
		],
		JSON_THROW_ON_ERROR
	);
	return;
}
if ($operation === 'presets' || $operation === 'llms') {
	echo ($operation === 'presets' ? $display : $llm)->getOutput();
	return;
}
if ($operation !== 'tab') throw new InvalidArgumentException('Unknown fixture operation.');
$active = $input['active'];
$initialAjax = $input['ajax'];
$entry = static fn(
	string $name,
	string $label
): array => [
	'name' => $name,
	'label' => $label,
	'href' => '#tab-' . $name,
	'url' => 'https://fixture.invalid/tabs/' . $name
];
$content = $initialAjax ? '' : ($active === 'presets' ? $display : $llm)->getOutput();
$view = new MvcView($lang);
$view->setPath(DIR_PLUGIN . 'ClientStack');
$view->setTemplate('Display/TabControlDisplay.php');
foreach ([
	'controlId' => 'preset-test-tabs',
	'translations' => [
		'primary_navigation' => 'Settings',
		'secondary_navigation' => 'Sections',
		'more_tabs' => 'More',
		'loading' => 'Loading',
		'load_failed' => 'Tab failed'
	],
	'tabs' => [
		['name' => 'provider', 'label' => 'Provider', 'displays' => [$entry('llms', 'LLMs')]],
		['name' => 'agents', 'label' => 'Agents', 'displays' => [$entry('presets', 'Component Presets')]]
	],
	'activeTab' => $active === 'presets' ? 'agents' : 'provider',
	'activeDisplay' => $active,
	'defaultDisplay' => $active,
	'activeUrl' => 'https://fixture.invalid/tabs/' . $active,
	'initialLoadViaAjax' => $initialAjax,
	'content' => $content,
	'emptyMessage' => 'Empty'
] as $key => $value) $view->assign($key, $value);
echo $view->loadTemplate();
