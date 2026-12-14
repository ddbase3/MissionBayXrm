<?php declare(strict_types=1);

use Base3\Core\Authorization\No\NoAuthorizationService;
use Base3\Core\Event\EventManager;
use Base3\Core\ServiceLocator;
use Base3\DataHawk\Compiler\MysqlReportQueryCompiler;
use Base3\Memora\Api\{IMemoraQueryService, IMemoraQueryExtension};
use Base3\Memora\Extension\{AccessExtension, BaseFieldsExtension, DefaultGroupingExtension, FilterByAllocExtension, FilterByArchiveExtension, FilterByCustomSqlExtension, FilterByEntryExtension, FilterByModuleExtension, FilterBySpecialSearchExtension, FilterByTagExtension, FilterByTypeExtension, LimitExtension, LoadAccessExtension, LoadDataExtension, LoadMetadataExtension, LoadNameExtension, LoadTagsExtension, LoadTypeExtension, OrderExtension};
use Base3\Memora\Query\MemoraQuerySchemaProvider;
use Base3\Memora\Service\{MemoraActivityService, MemoraEntityDataService, MemoraEntityFileService, MemoraProfileService, MemoraResourceAuthorizationService, MemoraStructureService, MemoraTagService};
use Base3\MissionBay\Context\AgentContext;
use Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator;
use Base3\MissionBayXrm\Resource\XrmReadAgentTool;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestClassMap;
use Base3\ResourceFoundation\Api\IFileStorage;
use Base3\ResourceFoundation\Dto\{QueryResult, TableMetadata};

$root = dirname(__DIR__, 4);
if (!defined('DIR_PLUGIN')) define('DIR_PLUGIN', $root . '/plugin/');
if (!defined('DIR_TMP')) define('DIR_TMP', sys_get_temp_dir() . '/');
require_once $root . '/bootstrap/Autoloader.php';
Base3\Bootstrap\Autoloader::register();

final class XrmReadSqlFixture implements IMemoraQueryService {
	private $process;
	private array $pipes = [];
	private MemoraQuerySchemaProvider $schema;
	public array $compiledSql = [];
	public function __construct() {
		$this->schema = new MemoraQuerySchemaProvider();
		$this->process = proc_open(['python3', __DIR__ . '/XrmReadSqlFixture.py'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => STDERR], $this->pipes);
	}
	public function __destruct() { fclose($this->pipes[0]); fclose($this->pipes[1]); proc_close($this->process); }
	public function request(array $request): array {
		fwrite($this->pipes[0], json_encode($request, JSON_THROW_ON_ERROR) . "\n");
		$result = json_decode(fgets($this->pipes[1]), true, 512, JSON_THROW_ON_ERROR);
		if (isset($result['error'])) throw new RuntimeException($result['error'] . "\n" . ($request['sql'] ?? ''));
		return array_map(static fn(array $row): array => array_map(static fn($v) => is_array($v) && isset($v['blob']) ? hex2bin($v['blob']) : $v, $row), $result['rows']);
	}
	public function executeQuery(array $queryJson): QueryResult {
		$sql = (new MysqlReportQueryCompiler($this->schema))->compile($queryJson)->sql;
		$this->compiledSql[] = $sql;
		return new QueryResult([], $this->request(['sql' => $sql]));
	}
	public function listTables(): array { return $this->schema->getSchema(); }
	public function getTable(string $tableName): ?TableMetadata { return $this->schema->getTable($tableName); }
	public function listDomains(): array { return []; }
	public function listCategories(): array { return []; }
	public function listTags(): array { return []; }
}
final class XrmReadFileFixture implements IFileStorage {
	public function list(string $path = ''): array { return []; }
	public function read(string $path): string { return 'hello'; }
	public function write(string $path, string $content): bool { throw new LogicException('No writes'); }
	public function copy(string $source, string $target): bool { throw new LogicException('No writes'); }
	public function move(string $source, string $target): bool { throw new LogicException('No writes'); }
	public function delete(string $path): bool { throw new LogicException('No writes'); }
	public function mkdir(string $path): bool { throw new LogicException('No writes'); }
	public function rmdir(string $path): bool { throw new LogicException('No writes'); }
	public function exists(string $path): bool { return true; }
	public function stat(string $path): ?array { return ['size' => 5]; }
}
$q = new XrmReadSqlFixture();
$users = new \Base3\MissionBayXrm\Test\Integration\RetrievalReadAccessTestUsermanager();
$users->groupIds = [3];
$roles = new \Base3\Memora\Service\MemoraRoleResolver($q,$users);
$no = new NoAuthorizationService();
$access = new AccessExtension($users, $roles, $no);
$map = new EmbeddingRefreshTestClassMap(new ServiceLocator());
$map->instances[IMemoraQueryExtension::class] = [new BaseFieldsExtension(), new FilterByEntryExtension(), new FilterByTypeExtension(), new FilterByModuleExtension($q), new FilterByTagExtension(), new FilterByAllocExtension(), new FilterByArchiveExtension(), new FilterBySpecialSearchExtension($users,$access), new FilterByCustomSqlExtension(), $access, new LoadNameExtension($users,$q), new LoadTypeExtension(), new LoadAccessExtension($users,$roles,$no), new LoadDataExtension($q), new LoadMetadataExtension($q), new LoadTagsExtension($q), new DefaultGroupingExtension(), new OrderExtension(), new LimitExtension()];
$structure = new MemoraStructureService($q);
$entries = new MemoraEntityDataService($q,$map,new MemoraProfileService($q,$users),new EventManager(),$structure);
$tags = new MemoraTagService($q,$entries);
$auth = new MemoraResourceAuthorizationService($entries);
$tool = new XrmReadAgentTool($entries,$structure,$structure,$tags,$tags,new MemoraActivityService($q,$users),new MemoraEntityFileService($entries,new XrmReadFileFixture()),$auth,new \Base3\Core\Translation\NoTranslation\NoTranslation());
$validator = new JsonSchemaValidator();
$schemas = $tool->getOutputSchemas();
$n = 0;
function expect(bool $condition, string $message): void { global $n; if (!$condition) throw new RuntimeException($message); $n++; }
function callRead(string $name,array $args,bool $ok=true): array {
	global $tool,$validator,$schemas;
	$out=$tool->callTool($name,$args,new AgentContext());
	expect($validator->validate($out,$schemas[$name])['valid'], 'Invalid output schema: '.$name.' '.json_encode($out));
	expect($out['ok']===$ok, 'Unexpected status: '.$name.' '.json_encode($out));
	return $out;
}
foreach ($tool->getToolDefinitions() as $def) {
	$name=$def['function']['name'];
	expect($validator->isProgramSchema($def['function']['parameters']) && $validator->isProgramSchema($schemas[$name]), 'Program schema: '.$name);
}
expect(count(callRead('xrm_help',[])['functions'])===9,'Help lists all operations');
expect(callRead('xrm_count',[])['total']===7,'Count readable native entries only');
expect(array_column(callRead('xrm_search',['query'=>['modules'=>['dancephotographydancer']]])['items'],'entry_id')===[22],'Native module match');
$record=callRead('xrm_get',['entry_ids'=>[22,23,25,29]])['items'];
expect(array_column($record,'entry_id')===[22,23,29],'Live ID selection and group-only access');
expect($record[0]['name']==='Anna Meyer' && $record[0]['entry_uuid']===strtoupper(bin2hex(str_repeat("\0",15).chr(22))),'Stable identity and localized name');
expect(!isset($record[2]['data']->data0) && !isset($record[2]['metadata']->accesstoken),'Sensitive data excluded');
expect(array_column(callRead('xrm_relations',['source_ids'=>[22],'query'=>['types'=>['project']]])['items'],'entry_id')===[23,26],'Direct relation with archive states and native rights');
expect(array_column(callRead('xrm_relations',['source_ids'=>[22],'via'=>[['types'=>['project']]],'query'=>['types'=>['file']]])['items'],'entry_id')===[24],'Nested relation');
expect(callRead('xrm_relations',['source_ids'=>[22],'via'=>[['entry_ids'=>[27]]],'query'=>['entry_ids'=>[30]]])['items']===[],'Hidden intermediate denied');
expect(callRead('xrm_count',['query'=>['types'=>['project'],'archive'=>'none']])['total']===2,'Archive filter');
expect(callRead('xrm_count',['query'=>['entry_ids'=>[]]])['total']===0,'Empty ID list fails closed');
expect(callRead('xrm_count',['query'=>['entry_uuids'=>[$record[0]['entry_uuid']]]])['total']===1,'UUID lookup');
expect(callRead('xrm_count',['query'=>['types'=>['project'],'where'=>['field'=>'data.expense','operator'=>'gte','value'=>260]]])['total']===2,'Typed field');
expect(callRead('xrm_count',['query'=>['where'=>['field'=>'metadata.rating','operator'=>'eq','value'=>5]]])['total']===1,'Numeric metadata');
expect(callRead('xrm_count',['query'=>['where'=>['field'=>'metadata.rating','operator'=>'in','value'=>[4,5]]]])['total']===1,'Numeric metadata IN');
expect(callRead('xrm_count',['query'=>['where'=>['field'=>'metadata.settings','path'=>['score'],'operator'=>'eq','value'=>7]]])['total']===1,'Nested metadata');
expect(callRead('xrm_count',['query'=>['search'=>['query'=>'Portrait shooting','mode'=>'phrase'],'types'=>['project']]])['total']===3,'Phrase search');
expect(callRead('xrm_count',['query'=>['where'=>['field'=>'metadata.accesstoken','operator'=>'exists']]],false)['ok']===false,'Secret metadata filter denied');
$agg=callRead('xrm_aggregate',['query'=>['types'=>['project']],'group_by'=>[],'operation'=>'sum','field'=>'data.expense']);
expect($agg['items'][0]['entry_count']===3 && $agg['items'][0]['value']===790.0,'Database aggregate');
expect(callRead('xrm_catalog',['area'=>'modules','text'=>'Dancer'])['items'][0]['module']==='dancephotographydancer','Module descriptions');
expect(callRead('xrm_catalog',['area'=>'system_tags','text'=>'Promising'])['items'][0]['tag']==='interesting','Tag meaning');
expect(!in_array('hiddenonly',array_column(callRead('xrm_catalog',['area'=>'system_tags'])['items'],'tag'),true),'Hidden tag usage not exposed');
expect(callRead('xrm_catalog',['area'=>'metadata','limit'=>100])['total']===null,'Metadata catalog');
expect(callRead('xrm_catalog',['area'=>'relations','source_ids'=>[22]])['items']!==[],'Relation catalog');
expect(callRead('xrm_catalog',['area'=>'fields','type'=>'contact'])['items']!==[],'Dynamic fields');
expect(callRead('xrm_catalog',['area'=>'types'])['items']!==[],'Type catalog');
callRead('xrm_catalog',['area'=>'scopes']);
expect(count(callRead('xrm_catalog',['area'=>'tag_entries'])['items'])===1,'Separate tag entries');
expect(callRead('xrm_activity',['entry_id'=>23,'kind'=>'comments'])['items'][0]['text']==='Fixture comment','Native activity');
expect(callRead('xrm_file',['entry_id'=>24,'encoding'=>'text'])['content']==='hello','Native file');
// Execute real Program Tool Loop instructions against both concrete tools.
$settings = new \Base3\MissionBay\Test\Service\ConversationSettingsStoreDouble([
	'retrieval-collection' => ['xrm' => ['backend_collection' => 'xrm_content', 'embedding_service' => 'embed', 'vector_store_service' => 'vector', 'definition' => 'xrmretrievalcollectiondefinition']],
	'service-embedding' => ['embed' => ['serviceType' => 'embedding', 'connection' => 'conn', 'driver' => 'test', 'enabled' => true, 'options' => ['dimensions' => 2]]]
]);
$resolver = new \Base3\MissionBay\Test\Service\ConversationConfigValueResolverDouble();
$repository = new \Base3\MissionBay\Service\RetrievalCollectionConfigRepository($settings, new \Base3\MissionBay\Service\ConfiguredServiceRuntimeResolver($settings,$map,$resolver), $map);
$base = new \Base3\MissionBay\Retrieval\DefaultRetrievalCollectionDefinition($repository);
$map->named[\Base3\MissionBay\Api\IRetrievalCollectionSchema::class]['xrmretrievalcollectiondefinition'] = new \Base3\MissionBayXrm\Retrieval\XrmRetrievalCollectionDefinition($base,$roles,$auth);
$definition = new \Base3\MissionBay\Retrieval\RetrievalCollectionDefinition($repository,$map);
$point = static fn(int $id): array => ['id'=>$id,'score'=>0.9,'payload'=>['entry_id'=>$id,'entry_uuid'=>strtoupper(bin2hex(str_repeat("\0",15).chr($id))),'collection_key'=>'xrm','content_uuid'=>str_repeat('A',32),'text'=>'Fixture shooting','chunk_index'=>0,'num_chunks'=>1,'users'=>[42],'groups'=>[3],'archive'=>0,'allocs'=>[22,23],'tags'=>[]]];
$response = static fn(array $points): array => ['http'=>200,'raw'=>json_encode(['result'=>['points'=>$points,'next_page_offset'=>null]])];
$calls = [];
$store = new \Base3\MissionBay\Test\VectorStore\QdrantVectorStoreServiceTestDouble1($definition,[$response([$point(22)]),$response([$point(23)])],$calls);
$store->setOptions(['base_url'=>'https://qdrant.example','auth_type'=>'none']);
$retrieval = new \Base3\MissionBay\Resource\AgentTool\Retrieval\RetrievalAgentTool($resolver,$definition,new \Base3\MissionBay\Retrieval\PhoneticTextMaterializer($map,$definition));
$retrieval->setConfig(['collectionkey'=>'xrm']);
$embedding = new \Base3\MissionBay\Resource\EmbeddingModel\Dummy\DummyEmbeddingModelAgentResource($resolver);
$embedding->setConfig(['dimension'=>2]);
$retrieval->init(['embedding'=>[$embedding],'vectorstore'=>[$store]],new AgentContext());
$contracts = new \Base3\MissionBay\Orchestrator\Service\AgentToolContractValidationService();
$names = [...array_keys($schemas), ...array_keys($retrieval->getOutputSchemas())];
$tools = [$tool,$retrieval];
expect(count($contracts->getProgramContracts($names,$tools))===13,'Both tools expose all thirteen program contracts');
$help = $retrieval->callTool('retrieval_filter_help',[],new AgentContext());
expect($validator->validate($help,$retrieval->getOutputSchemas()['retrieval_filter_help'])['valid'],'Retrieval help output');
$program = (new \Base3\MissionBay\Orchestrator\Program\ToolProgramParser())->parse(<<<'JS'
let r = tools.retrieval_search({query:"dancer",mode:"lexical",phonetic:"off"});
if (r.status !== "success" || !r.output.ok) { return null; }
let ids = r.output.results.map(x => x.context.entry_id);
if (ids.length === 0) { return []; }
let g = tools.xrm_relations({source_ids:ids,query:{modules:["dancephotographyshooting"],archive:"none"}});
if (g.status !== "success" || !g.output.ok) { return null; }
let live = g.output.items.map(x => x.entry_id);
if (live.length === 0) { return []; }
let b = tools.retrieval_search({query:"portrait",mode:"lexical",phonetic:"off",filters:[{field:"entry_id",operator:"in",value:live}]});
if (b.status !== "success" || !b.output.ok) { return null; }
return {live:live,rag:b.output.results.map(x => x.context.entry_id)};
JS);
$state = new \Base3\MissionBay\Orchestrator\Program\ToolProgramState();
$vm = new \Base3\MissionBay\Orchestrator\Program\ToolProgramInterpreter();
while (true) {
	$step=$vm->advance($program,$state,'xrm-read-smoke',static fn():bool=>false);
	if (array_key_exists('result',$step)) { $result=$step['result']; break; }
	$call=$step['call'];
	expect($contracts->validateInput($call,$tools)->isValidated(),'Program call input contract');
	$implementation=str_starts_with($call->getName(),'xrm_')?$tool:$retrieval;
	$out=$implementation->callTool($call->getName(),$call->getArguments(),new AgentContext());
	expect($contracts->validateOutput($call,$out,$tools)->isValidated(),'Program result contract '.json_encode($out));
	$vm->acceptResult($state,\Base3\AssistantFoundation\Dto\AgentToolResult::success($call->getId(),$call->getName(),$call->getArguments(),$out));
}
expect($result instanceof stdClass && $result->live===[23] && $result->rag===[23],'Program retrieval -> native relations -> filtered retrieval: '.json_encode($result).' calls='.json_encode($calls));
expect(count($calls)===2 && str_contains(json_encode($calls[1]['body']), '"key":"entry_id","match":{"any":[23]}'),'Native IDs used in Qdrant filter');
expect(callRead('xrm_search',['query'=>['types'=>['project']],'limit'=>1,'order'=>[['field'=>'data.expense','direction'=>'desc']],'include_count'=>true])['items'][0]['entry_id']===30,'Typed order and pagination');
expect(callRead('xrm_count',['query'=>['system_tags_all'=>['dancephotography','dancephotographyproject'],'system_tags_none'=>['edited']]])['total']===1,'All and excluded system tags');
expect(callRead('xrm_count',['query'=>['types'=>['project'],'related'=>[['operator'=>'not_exists','query'=>['types'=>['contact']]]]]])['total']===1,'Negative relation respects unreadable neighbor');
// Exact projection must affect the native load, not only the final JSON.
$q->compiledSql = [];
$compact = callRead('xrm_get',['entry_ids'=>[23],'fields'=>['name','data.expense','metadata.rating','metadata.missing']])['items'][0];
expect(array_keys($compact) === ['entry_id','entry_uuid','type','name','data','metadata'],'Compact top-level fields');
expect((array)$compact['data'] === ['expense'=>230] && (array)$compact['metadata'] === ['rating'=>5,'missing'=>null],'Selected native values and null for absent metadata: '.var_export($compact,true));
$payloadSql = array_values(array_filter($q->compiledSql,static fn(string $sql):bool=>str_contains($sql,'FROM `base3system_entryproject`')));
expect(count($payloadSql)===1 && str_contains($payloadSql[0],'`expense`') && !str_contains($payloadSql[0],'`description`') && !str_contains($payloadSql[0],'.*'),'Native payload projection');
expect(count(array_filter($q->compiledSql,static fn(string $sql):bool=>str_contains($sql,'FROM `base3system_sysmetadata`') && str_contains($sql,'CAST(') && str_contains($sql,'CHAR(114, 97, 116, 105, 110, 103)')))===1,'Native metadata key selection: '.implode("\n", $q->compiledSql));
$idsOnly = callRead('xrm_search',['query'=>['types'=>['project']],'fields'=>[],'include_count'=>true]);
expect($idsOnly['total']===3 && array_keys($idsOnly['items'][0])===['entry_id','entry_uuid','type'],'Identity-only selection and count');
$mixed = callRead('xrm_get',['entry_ids'=>[22,23],'fields'=>['data.expense']])['items'];
expect($mixed[0]['data']->expense===null && $mixed[1]['data']->expense===230,'Mixed types retain selected nullable keys');
expect(array_keys(callRead('xrm_search',['query'=>['types'=>['project']],'fields'=>[],'order'=>[['field'=>'name','direction'=>'asc']]])['items'][0])===['entry_id','entry_uuid','type'],'Unselected ordering field is not returned');
callRead('xrm_get',['entry_ids'=>[23],'fields'=>['data','data.expense']],false);
callRead('xrm_get',['entry_ids'=>[23],'fields'=>['data.not_a_field']],false);
callRead('xrm_get',['entry_ids'=>[29],'fields'=>['metadata.accesstoken']],false);
callRead('xrm_get',['entry_ids'=>[23],'fields'=>[],'include'=>[]],false);
$q->compiledSql=[];
expect(callRead('xrm_relations',['source_ids'=>[22],'query'=>['modules'=>['dancephotographyshooting'],'types'=>['project'],'system_tags_all'=>['dancephotography'],'system_tags_any'=>['edited','dancephotographyproject'],'system_tags_none'=>['edited']],'fields'=>[],'include_count'=>true])['total']===1,'Combined live module/type/tag filter');
$sqlText=implode("\n",$q->compiledSql);
foreach (['alias','module','tag'] as $column) {
	expect((bool)preg_match('/CAST\([^()]*`'.$column.'` AS CHAR CHARACTER SET UTF8MB4\)/i',$sqlText),'Normalized native '.$column.' operand');
}
// Exercise the pre-existing IEntityDataService surface as used by non-agent callers.
$nativeOptions = ['ignoreprofile'=>true,'archive'=>'all','loadname'=>true,'loadtype'=>true,'loaddata'=>true,'loadmetadata'=>true,'loadtags'=>true,'loadaccess'=>true,'orderfield'=>'id','orderdir'=>'ASC'];
$legacy = $entries->getEntries(['type'=>'project','tag'=>['dancephotography','dancephotographyproject'],'intag'=>['edited','other']] + $nativeOptions);
expect(array_map('intval',array_column($legacy,'id'))===[23],'Legacy type/tag query remains readable');
expect($legacy[0]['type']==='project' && (int)$legacy[0]['data']['expense']===230 && $legacy[0]['metadata']['rating']===5 && $legacy[0]['metadata']['settings']['score']===7 && $legacy[0]['access']==='view','Legacy data, metadata and access shapes');
expect(in_array('dancephotographyproject',$legacy[0]['tags'],true) && in_array('edited',$legacy[0]['tags'],true),'Legacy complete tags projection');
expect(array_map('intval',array_column($entries->getEntries(['module'=>'dancephotographyshooting','excludetag'=>'edited']+$nativeOptions),'id'))===[26],'Legacy module/exclusion and archived selection');
expect(array_map('intval',array_column($entries->getEntries(['type'=>['project','file'],'alloc'=>22,'excludealloc'=>23]+$nativeOptions),'id'))===[23],'Legacy relationship exclusion');
expect(array_map('intval',array_column($entries->getEntries(['type'=>'project','inalloc'=>[22,27]]+$nativeOptions),'id'))===[23,26,30],'Legacy any relation and ACL');
expect(array_map('intval',array_column($entries->getInventoryEntries(0,100,['project']),'id'))===[23,25,26,30],'Trusted inventory still includes private and archived local entries');
expect($entries->getEntry(25,$nativeOptions)===null,'Legacy exact entry lookup denies hidden entry');
$allExtensions=$map->instances[IMemoraQueryExtension::class];
$map->instances[IMemoraQueryExtension::class]=array_values(array_filter($allExtensions,static fn($e)=>!$e instanceof AccessExtension));
callRead('xrm_count',[],false);
$map->instances[IMemoraQueryExtension::class]=$allExtensions;
$q->request(['revoke'=>23]);
expect(callRead('xrm_get',['entry_ids'=>[23]])['items']===[],'Rights withdrawal');
expect(callRead('xrm_relations',['source_ids'=>[22],'via'=>[['types'=>['project']]],'query'=>['types'=>['file']]])['items']===[],'Revoked intermediate');
callRead('xrm_activity',['entry_id'=>23,'kind'=>'comments'],false);
// Reproduce a 295-neighbor traversal without downloading long descriptions.
$q->request(['seed_pagination'=>true]);
$full = callRead('xrm_relations',['source_ids'=>[1000],'query'=>['types'=>['address']],'limit'=>100,'include'=>['data']]);
$compact = callRead('xrm_relations',['source_ids'=>[1000],'query'=>['types'=>['address']],'limit'=>100,'fields'=>['data.country']]);
$fullBytes = strlen(json_encode($full,JSON_THROW_ON_ERROR));
$compactBytes = strlen(json_encode($compact,JSON_THROW_ON_ERROR));
expect($compactBytes*10<$fullBytes,'Native projection avoids irrelevant long payloads');
$program=(new \Base3\MissionBay\Orchestrator\Program\ToolProgramParser())->parse(<<<'JS'
let countries = [];
let offset = 0;
let count = 0;
let pages = 0;
while (true) {
	let r = tools.xrm_relations({source_ids:[1000],query:{types:["address"]},fields:["data.country"],limit:100,offset:offset});
	if (r.status !== "success" || !r.output.ok) { return null; }
	let next = r.output.next_offset;
	let more = r.output.has_more;
	let items = r.output.items;
	r = null;
	count += items.length;
	for (let item of items) {
		countries.push(item.data.country);
	}
	pages++;
	if (!more) { break; }
	if (next <= offset) { return null; }
	offset = next;
}
return {count:count,pages:pages,countries:countries};
JS);
$state=new \Base3\MissionBay\Orchestrator\Program\ToolProgramState();
while (true) {
	$step=$vm->advance($program,$state,'xrm-page-smoke',static fn():bool=>false);
	if (array_key_exists('result',$step)) { $result=$step['result']; break; }
	$call=$step['call'];
	expect($contracts->validateInput($call,[$tool])->isValidated(),'Projected program call input');
	$out=$tool->callTool($call->getName(),$call->getArguments(),new AgentContext());
	expect($contracts->validateOutput($call,$out,[$tool])->isValidated(),'Projected program call output');
	$vm->acceptResult($state,\Base3\AssistantFoundation\Dto\AgentToolResult::success($call->getId(),$call->getName(),$call->getArguments(),$out));
}
expect($result instanceof stdClass && $result->count===295 && $result->pages===3 && count($result->countries)===295 && array_values(array_unique($result->countries))===['de','bg'],'Three-page native traversal respects access: '.json_encode($result));
expect($state->calls===3,'While traversal uses three native calls in one program');
echo "XRM projection: $fullBytes -> $compactBytes bytes for 100 entries; 295 visible neighbors, {$state->calls} calls, {$state->steps} instructions.\n";
echo "XRM live read smoke: $n checks passed.\n";
