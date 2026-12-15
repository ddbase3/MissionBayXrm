<?php declare(strict_types=1);

// CLI-only fixture. Uses the real ClassMap, preset repository, SettingsStore and displays.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

use Base3\Base3Backend\Translation\ModuleTranslation;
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
use Base3\MissionBayXrm\Resource\XrmStructureAgentTool;
use Base3\MissionBay\Test\Display\Fixture\AgentAdminHitlAuthorization;
use Base3\MissionBay\Test\Display\Fixture\AgentAdminHitlRequest;

$root = dirname(__DIR__, 4);
$operation = $argv[1];
$language = $argv[2];
$directory = $argv[3];
$cacheDirectory = $argv[4];
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
foreach (['DIR_ROOT' => $root . '/', 'DIR_PLUGIN' => $root . '/plugin/', 'DIR_TEST' => $root . '/test/', 'DIR_TMP' => $cacheDirectory . '/'] as $name => $value) {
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
$repository = new AgentComponentPresetRepository($store, $classMap);
$logger = new MaterializerNullLogger();
$resolver = new ConversationConfigValueResolverDouble();
foreach ([$read, $write, $structureTool, new LogAgentTool($resolver, $store, $logger), new ConfiguredAgentToolResource($resolver, $events)] as $resource) {
	$classMap->resources[$resource::class] = $resource;
}
if ($operation === 'export') {
	$mcp = new \Base3\MissionBay\Resource\Mcp\McpClientAgentResource(
		new class implements \Base3\MissionBay\Api\IMcpClientFactory {
			public function create(\Base3\MissionBay\Dto\Mcp\McpClientConfig $config): \Base3\MissionBay\Api\IMcpClient {
				throw new RuntimeException('Remote requests are not allowed in this fixture.');
			}
		}, $resolver, new \Base3\MissionBay\Mcp\Client\McpRemoteToolDefinitionMapper(), new \Base3\MissionBay\Mcp\Client\McpRemoteToolResultMapper(), $logger
	);
	$classMap->resources[$mcp::class] = $mcp;
}
$request = new AgentAdminHitlRequest();
$authorization = new AgentAdminHitlAuthorization();
$authorization->decision = ($input['deny'] ?? false) ? AuthorizationDecision::deny() : AuthorizationDecision::allow();
$view = new MvcView($lang);
$assets = new AssetResolver();
$links = new StandardLinkTargetService();
$display = new AgentComponentPresetAdminDisplay($request, $view, $assets, $store, $links, $classMap, $authorization, $translation, $repository);
$llm = new LlmConfigDisplay($view, $request, $links, $store, $classMap, $authorization, $assets, $translation);

if ($operation === 'repository-check') {
	$catalog = new AgentComponentPresetCatalog($repository, $classMap);
	$materializer = new AgentComponentPresetMaterializer($repository, new AgentResourceFactory($classMap), new MaterializerContextFactoryDouble(), $logger);
	$result = [];
	foreach (['xrm_read', 'xrm_write', 'xrm_structure', 'fixture_log'] as $id) {
		$preset = $repository->getPreset($id);
		$materialized = $materializer->materialize($id, $materializer->createContext());
		$result[$id] = ['preset' => $preset, 'resource' => $materialized->getResource() !== null ? $materialized->getResource()::getName() : null, 'tools' => count($materialized->getTool()?->getToolDefinitions() ?? []), 'warnings' => $materialized->getWarnings()];
	}
	echo json_encode(['presets' => $result, 'catalog' => $catalog->getPresetOptionsByInterface(IAgentTool::class)], JSON_THROW_ON_ERROR);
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
	echo json_encode(['status' => http_response_code(), 'body' => $operation === 'export' ? $output : ($output === '' ? null : json_decode($output, true, 512, JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR);
	return;
}
if ($operation === 'presets' || $operation === 'llms') {
	echo ($operation === 'presets' ? $display : $llm)->getOutput();
	return;
}
if ($operation !== 'tab') throw new InvalidArgumentException('Unknown fixture operation.');
$active = $input['active'];
$initialAjax = $input['ajax'];
$entry = static fn(string $name, string $label): array => ['name' => $name, 'label' => $label, 'href' => '#tab-' . $name, 'url' => 'https://fixture.invalid/tabs/' . $name];
$content = $initialAjax ? '' : ($active === 'presets' ? $display : $llm)->getOutput();
$view = new MvcView($lang);
$view->setPath(DIR_PLUGIN . 'ClientStack');
$view->setTemplate('Display/TabControlDisplay.php');
foreach ([
	'controlId' => 'preset-test-tabs',
	'translations' => ['primary_navigation' => 'Settings', 'secondary_navigation' => 'Sections', 'more_tabs' => 'More', 'loading' => 'Loading', 'load_failed' => 'Tab failed'],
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
