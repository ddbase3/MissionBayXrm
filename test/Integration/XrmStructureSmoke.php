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

use Base3\AssistantFoundation\Dto\AgentToolResult;
use Base3\Memora\Query\EntryQueryExpression as Q;
use Base3\MissionBay\Orchestrator\Stage\AgentToolLoopContextKeys;
use Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator;
use Base3\MissionBay\Resource\AgentTool\Configured\ConfiguredAgentToolResource;
use Base3\MissionBayXrm\Resource\XrmStructureAgentTool;

require __DIR__ . '/XrmMutationFixture.php';

$adminTool = new XrmStructureAgentTool($structureAdmin,new \Base3\Core\Translation\NoTranslation\NoTranslation());
$adminWrapper = new ConfiguredAgentToolResource(
	new \Base3\MissionBay\Test\Service\ConversationConfigValueResolverDouble(),
	$events
);
$adminWrapper->setConfig(['namespace'=>'xrm_structure']);
$adminWrapper->init(['tool'=>[$adminTool]],$ctx);
$wrappers[] = $adminWrapper;
$ctx->setVar(AgentToolLoopContextKeys::TOOLS,$wrappers);
$ctx->setVar(
	AgentToolLoopContextKeys::TOOL_DEFINITIONS,
	array_merge(
		...array_map(
			static fn($r)=>$r->getToolDefinitions(),
			$wrappers
		)
	)
);
function structureCall(string $name,array $args=[]):array {
	global $adminTool,$ctx;
	$out=$adminTool->callTool($name,$args,$ctx);
	$validation=(new JsonSchemaValidator())->validate($out,$adminTool->getOutputSchemas()[$name]);
	expect($validation['valid'],'Structure output: '.json_encode($validation));
	return $out;
}
function change(string $name,array $args):array { return mutate('xrm_structure__xrm_'.$name,$args); }
function review(
	string $name,
	array $args
):array { return structureCall(
	'xrm_structure_impact',
	[
		'operation'=>'xrm_'.$name,
		'arguments'=>$args
	]
); }
function approve(string $name,array $args) { return prepare('xrm_structure__xrm_'.$name,$args); }

expect(
	count(
		$contracts->getProgramContracts(
			array_keys($adminWrapper->getOutputSchemas()),
			$wrappers
		)
	)===16,
	'All sixteen program contracts'
);
expect(
	count(
		array_filter(
			$adminTool->getToolDefinitions(),
			static fn($d)=>$d['commitGuardRequired']
		)
	)===13,
	'Thirteen guarded mutations'
);
denied(fn()=>structureCall('xrm_structure_help'),'Native administrator required');
denied(
	fn()=>review(
		'scope_create',
		[
			'scope'=>'fixture',
			'description'=>'Fixture'
		]
	),
	'Impact does not bypass native authorization'
);
$structureAuthority->allow=true;
$help=structureCall('xrm_structure_help');
expect(count($help['functions'])===16,'Help advertises all functions');
expect(in_array(['lang_id'=>2,'code'=>'de'],$help['languages'],true),'Native language catalog');
expect(
	in_array(
		[
			'type'=>'address',
			'dbtable'=>'base3system_entryaddress',
			'primary'=>'id'
		],
		$help['prepared_types'],
		true
	),
	'Prepared registered address schema'
);
expect(
	count(
		structureCall(
			'xrm_structure_help',
			['function'=>'xrm_module_update']
		)['functions']
	)===1,
	'Bounded single contract help'
);
$scope=['scope'=>'fixture','description'=>'Fixture domain'];
denied(fn()=>$adminTool->callTool('xrm_scope_create',$scope,$ctx),'No direct unapproved structure write');
$users->userId=null;denied(
	fn()=>approve(
		'scope_create',
		$scope
	),
	'Anonymous administrative write denied'
);$users->userId=42;
$revoked=approve('scope_create',$scope);$structureAuthority->allow=false;
expect(!$guard->validate($revoked,$ctx)->isAllowed(),'Revocation before commit guard');$structureAuthority->allow=true;
$revoked=approve(
	'scope_create',
	$scope
);expect(
	$guard->validate(
		$revoked,
		$ctx
	)->isAllowed(),
	'Initially authorized'
);$structureAuthority->allow=false;
denied(fn()=>invokeApproved($revoked,false),'Native recheck after validation');$structureAuthority->allow=true;
expect($structure->getScope('fixture')===null,'Revoked operation did not write');
$call=approve('scope_create',$scope);expect(invokeApproved($call)['outcome']==='created','Native scope created');
denied(fn()=>invokeApproved($call,false),'One-time handoff');
denied(fn()=>approve('scope_create',$scope),'Duplicate scope rejected');
$tag='fixture_shooting_editdone';
// A status tag already used on entries is a known tag, even without a description.
denied(
	fn()=>approve(
		'system_tag_create',
		[
			'tag'=>'edited',
			'description'=>'Duplicate definition'
		]
	),
	'Existing usage-only tag is not a new tag'
);
change('system_tag_update',['tag'=>'edited','changes'=>['description'=>'Editing complete']]);
expect(
	$tags->getSystemTagDefinitions()['edited']['modules']===[],
	'Describing an existing status tag does not make it required'
);
change('system_tag_create',['tag'=>$tag,'description'=>'Editing complete','scopes'=>['fixture']]);
expect($tags->getSystemTagDefinitions()[$tag]['scopes']===['fixture'],'Same native tag catalogue');
change('system_tag_update',['tag'=>$tag,'changes'=>['description'=>'Editing finished']]);
expect($tags->getSystemTagDefinitions()[$tag]['description']==='Editing finished','Tag meaning changed');
$module=[
	'module'=>'fixture_shooting',
	'type'=>'project',
	'description'=>'Fixture shooting',
	'single'=>true,
	'system_tags_all'=>[
		'dancephotography',
		'dancephotographyproject'
	],
	'scopes'=>['fixture']
];
$impact=review('module_create',$module);
expect(
	$impact['impact']['entries_before']===0&&$impact['impact']['entries_after']===2&&$impact['impact']['entries_gained']===2,
	'Exact membership includes archived records'
);
expect(
	!array_key_exists(
		'actor',
		$impact
	)&&!array_key_exists(
		'fingerprint',
		$impact
	),
	'No internal fingerprint or actor in public impact'
);
change('module_create',$module);
expect(count($structure->getModuleScopes('fixture_shooting'))===1,'Native scope assignment');
expect(count($structure->getModuleTags('fixture_shooting'))===2,'Required tags exactly two');
change(
	'scope_update',
	[
		'scope'=>'fixture',
		'changes'=>[
			'description'=>'Revised domain',
			'modules'=>['add'=>['dancephotographydancer']],
			'system_tags'=>['add'=>['interesting']]
		]
	]
);
expect(count($structure->getScopeModules('fixture'))===2,'Scope module delta');
expect(in_array('fixture',$tags->getSystemTagDefinitions()['interesting']['scopes'],true),'Scope tag delta');
// Actual Write Tool uses the new module. Optional status tags are never part of its predicate.
$id=mutate(
	'xrm_create',
	[
		'module'=>'fixture_shooting',
		'name'=>'Fixture with optional status',
		'system_tags'=>[$tag]
	]
)['entry']['entry_id'];
expect(
	in_array(
		$tag,
		$tags->getEntryTags($id),
		true
	)&&count($tags->getEntryTags($id))===3,
	'Status tag coexists with required tags'
);
$found=$tool->callTool('xrm_search',['query'=>['modules'=>['fixture_shooting']],'fields'=>['name'],'limit'=>100],$ctx);
expect(
	in_array(
		$id,
		array_column(
			$found['items'],
			'entry_id'
		),
		true
	),
	'Native Read Tool still recognizes module member with extra tag'
);
$modCatalog=$tool->callTool('xrm_catalog',['area'=>'modules'],$ctx);
expect(str_contains(json_encode($modCatalog),'fixture_shooting'),'New module visible in existing read catalogue');
$proposed=['module'=>'fixture_shooting','changes'=>['system_tags_all'=>['add'=>[$tag]]]];
$impact=review('module_update',$proposed);
expect(
	$impact['impact']['entries_before']===3&&$impact['impact']['entries_after']===1&&$impact['impact']['entries_lost']===2,
	'Native before/after counts with optional status made required'
);
expect(
	review(
		'system_tag_delete',
		['tag'=>$tag]
	)['blockers']===['system_tag_in_use'],
	'Used status tag cannot be deleted'
);
expect(
	review(
		'system_tag_delete',
		['tag'=>'hiddenonly']
	)['blockers']===['system_tag_in_use'],
	'Hidden-only tag use blocks deletion'
);
denied(fn()=>approve('system_tag_delete',['tag'=>'hiddenonly']),'Hidden dependency blocks commit snapshot');
// A same-count membership swap must invalidate the approved fingerprint.
$stale=approve('module_update',$proposed);
$q->request(['sql'=>"DELETE FROM base3system_systag WHERE entry_id=26 AND tag='dancephotographyproject'"]);
$q->request(['sql'=>"INSERT INTO base3system_systag (entry_id,tag) VALUES (30,'dancephotography'),(30,'dancephotographyproject')"]);
$after=review('module_update',$proposed);
expect($after['impact']===$impact['impact'],'Counts unchanged after membership swap');
expect(!$guard->validate($stale,$ctx)->isAllowed(),'Membership digest detects same-count swap');
$stale=approve(
	'module_update',
	$proposed
);expect(
	$guard->validate(
		$stale,
		$ctx
	)->isAllowed(),
	'Current structure approval valid'
);
$tags->describeTag($tag,'Changed by native legacy caller');
denied(fn()=>invokeApproved($stale,false),'Native commit catches stale tag definition');
expect(count($structure->getModuleTags('fixture_shooting'))===2,'Stale commit leaves module unchanged');
change('module_update',$proposed);
expect(count($structure->getModuleTags('fixture_shooting'))===3,'Explicit module requirement change');
change('module_update',['module'=>'fixture_shooting','changes'=>['system_tags_all'=>['remove'=>[$tag]]]]);
expect(count($structure->getModuleTags('fixture_shooting'))===2,'Restore independent status tag semantics');
expect(
	change(
		'module_update',
		[
			'module'=>'fixture_shooting',
			'changes'=>['description'=>'Fixture shooting']
		]
	)['outcome']==='unchanged',
	'No-op update'
);
// Rollback an entire combined mutation, including the initial module definition.
$bad=$module;$bad['module']='fixture_rollback';$badCall=approve('module_create',$bad);
$q->database->failSql='INSERT IGNORE INTO `base3system_sysmoduletag`';
denied(fn()=>invokeApproved($badCall),'Injected assignment failure');$q->database->failSql=null;
expect($structure->getModule('fixture_rollback')===null,'Native combined mutation rolled back');
$diag=structureCall('xrm_structure_check',['scope'=>'fixture','include_overlap'=>true,'limit'=>100]);
expect(is_array($diag['items']),'Scope diagnosis succeeds');
$all=structureCall('xrm_structure_check',['include_overlap'=>true,'limit'=>100]);
expect(in_array('module_overlap',array_column($all['items'],'code'),true),'Native module overlap advisory');
expect(
	in_array(
		'usage_only_tags_without_definition',
		array_column(
			$all['items'],
			'code'
		),
		true
	)&&!str_contains(
		json_encode($all),
		'hiddenonly'
	),
	'Usage-only diagnosis counts without exposing hidden tag names'
);
// Native impact includes a hidden project, but ordinary search still cannot disclose it.
$q->request(['sql'=>"INSERT INTO base3system_systag (entry_id,tag) VALUES (25,'dancephotography'),(25,'dancephotographyproject')"]);
$hiddenImpact=review('module_update',$proposed);
expect(
	$hiddenImpact['impact']['entries_before']===4&&$hiddenImpact['impact']['entries_after']===1,
	'Global module impact includes hidden entries'
);
$found=$tool->callTool('xrm_search',['query'=>['modules'=>['fixture_shooting']],'fields'=>['name'],'limit'=>100],$ctx);
expect(
	!in_array(
		25,
		array_column(
			$found['items'],
			'entry_id'
		),
		true
	),
	'Structure authorization does not widen native entry visibility'
);
$staleWrite=prepare('xrm_create',['module'=>'fixture_shooting','name'=>'Stale create']);
change('module_update',$proposed);
expect(!$guard->validate($staleWrite,$ctx)->isAllowed(),'Existing Write Tool detects changed required module tags');
change('module_update',['module'=>'fixture_shooting','changes'=>['system_tags_all'=>['remove'=>[$tag]]]]);
$small=structureCall('xrm_structure_check',['limit'=>1]);
expect($small['has_more']&&$small['next_offset']===1&&count($small['items'])===1,'Bounded diagnostic page');
$next=structureCall('xrm_structure_check',['limit'=>1,'offset'=>1]);
expect($next['items']!==$small['items']&&$next['total']===$small['total'],'Diagnostic pagination');
expect(review('type_delete',['type'=>'project'])['blockers']===['type_in_use'],'Used type cannot be deregistered');
denied(
	fn()=>approve(
		'type_create',
		[
			'type'=>'fixture',
			'dbtable'=>'base3system_sysuser',
			'primary'=>'id'
		]
	),
	'System table rejected'
);
$type=change('type_create',['type'=>'address','dbtable'=>'base3system_entryaddress','primary'=>'id']);
expect($type['definition']['type_id']>6,'Prepared type registered');
change(
	'type_describe',
	[
		'type'=>'address',
		'descriptions'=>[
			[
				'lang_id'=>1,
				'name'=>'Address',
				'description'=>'Native address'
			],
			[
				'lang_id'=>2,
				'name'=>'Adresse',
				'description'=>'Native Adresse'
			]
		]
	]
);
expect(count($structure->getTypeDescriptions())===8,'Localized type definitions written');
change('type_describe',['type'=>'address','remove_lang_ids'=>[2]]);
expect(count($structure->getTypeDescriptions())===7,'One language removed');
denied(
	fn()=>approve(
		'type_describe',
		[
			'type'=>'address',
			'descriptions'=>[
				[
					'lang_id'=>99,
					'name'=>'Unknown',
					'description'=>'Unknown'
				]
			]
		]
	),
	'Unknown native language'
);
// Simulate an existing, unused misregistered type via the unchanged legacy primitive.
$structure->updateType($type['definition']['type_id'],['dbtable'=>'base3system_entryproject']);
change('type_update',['type'=>'address','changes'=>['dbtable'=>'base3system_entryaddress','primary'=>'id']]);
expect($structure->getType('address')['dbtable']==='base3system_entryaddress','Repair unused technical mapping');
change('type_delete',['type'=>'address']);
expect(
	$structure->getType('address')===null&&sql('SELECT COUNT(*) FROM base3system_entryaddress')===0,
	'Deregister without dropping physical table'
);
$entryCount=sql('SELECT COUNT(*) FROM base3system_sysentry');
change('module_delete',['module'=>'fixture_shooting']);
expect(
	$structure->getModule('fixture_shooting')===null&&sql('SELECT COUNT(*) FROM base3system_sysentry')===$entryCount,
	'Delete definition only'
);
change('scope_delete',['scope'=>'fixture']);
expect(
	$structure->getScope('fixture')===null&&$tags->getSystemTagDefinitions()[$tag]['scopes']===[],
	'Delete scope assignments only'
);
expect(in_array($tag,$tags->getEntryTags($id),true),'Entry tag preserved');
mutate('xrm_update',['entry_id'=>$id,'changes'=>['system_tags'=>['remove'=>[$tag]]]]);
change('system_tag_delete',['tag'=>$tag]);
expect(!isset($tags->getSystemTagDefinitions()[$tag]),'Unused tag definition deleted');
// Actual interpreter: dependent approvals are prepared one at a time.
$program=(new \Base3\MissionBay\Orchestrator\Program\ToolProgramParser())->parse(
	<<<'JS'
let s = tools.xrm_structure__xrm_scope_create({scope:"program_scope",description:"Program scope"});
if (s.status !== "success" || !s.output.ok) { return null; }
let t = tools.xrm_structure__xrm_system_tag_create({tag:"program_tag",description:"Program tag",scopes:[s.output.identifier]});
if (t.status !== "success" || !t.output.ok) { return null; }
let m = tools.xrm_structure__xrm_module_create({module:"program_module",type:"project",description:"Program module",system_tags_all:[t.output.identifier],scopes:[s.output.identifier]});
if (m.status !== "success" || !m.output.ok) { return null; }
let e = tools.xrm_write__xrm_create({module:m.output.identifier,name:"Program entry"});
if (e.status !== "success" || !e.output.ok) { return null; }
return e.output.entry.entry_id;
JS
);
$state=new \Base3\MissionBay\Orchestrator\Program\ToolProgramState();$vm=new \Base3\MissionBay\Orchestrator\Program\ToolProgramInterpreter();
while (true) {
	$step=$vm->advance($program,$state,'xrm-structure-smoke',static fn():bool=>false);
	if (array_key_exists('result',$step)) { $result=$step['result'];break; }
	$call=$step['call'];$out=invokeApproved(prepare($call->getName(),$call->getArguments(),$call->getId()));
	$vm->acceptResult($state,AgentToolResult::success($call->getId(),$call->getName(),$call->getArguments(),$out));
}
expect(
	is_int($result)&&in_array(
		'program_tag',
		$tags->getEntryTags($result),
		true
	),
	'Dependent approved structure and write program'
);
expect(
	count(
		array_filter(
			$q->compiledSql,
			static fn(string $sql):bool=>str_ends_with(
				$sql,
				'LOCK IN SHARE MODE'
			)
		)
	)>0,
	'Entry transactions share native catalogue locks'
);
expect(
	count(
		array_filter(
			$q->compiledSql,
			static fn(string $sql):bool=>str_contains(
				$sql,
				'base3system_systype'
			)&&str_ends_with(
				$sql,
				'FOR UPDATE'
			)
		)
	)>0,
	'Structure transactions use exclusive native catalogue locks'
);
$locking=['type'=>'select','table'=>Q::ENTRY,'fields'=>[['element'=>Q::field(Q::ENTRY,'id')]],'for_share'=>true];
denied(fn()=>$q->executeQuery($locking),'Shared lock outside transaction denied');
denied(
	fn()=>$q->runInTransaction(fn()=>$q->executeQuery($locking+['for_update'=>true])),
	'Conflicting lock modes denied'
);
// Actual Memora plugin DI and eager project-style authorization multiplexer.
$container=new \Base3\Core\ServiceLocator();
$container->set('database',$q->database,true);
$container->set(\Base3\CoreFoundation\Api\IClassMap::class,$map,true);
$container->set(\Base3\CoreFoundation\Usermanager\Api\IUsermanager::class,$users,true);
$container->set(\Base3\CoreFoundation\Event\Api\IEventManager::class,$events,true);
$container->set(
	\Base3\CoreFoundation\Authorization\Api\IAuthorizationService::class,
	fn($c)=>new \Base3\Core\Authorization\AuthorizationMultiplexer(
		'base3',
		[
			'base3'=>$structureAuthority,
			'xrm'=>$c->get(\Base3\Memora\Service\MemoraResourceAuthorizationService::class)
		],
		['xrm'=>$c->get(\Base3\Memora\Service\MemoraEntryAuthorizationAdministrationService::class)]
	),
	true
);
(new \Base3\Memora\MemoraPlugin($container))->init();
$nativeStructure=$container->get(\Base3\ResourceFoundation\Api\IEntityStructureService::class);
expect(
	$nativeStructure===$container->get(\Base3\Memora\Api\IMemoraStructureService::class),
	'Native structure alias is same instance'
);
$nativeAdmin=$container->get(\Base3\Memora\Api\IMemoraStructureAdministrationService::class);
expect(
	$nativeAdmin->getStructureOptions()['languages']===$help['languages'],
	'Actual DI resolves eager native authority without a cycle'
);
$oldStructure=new \Base3\Base3XrmWebsite\Microservice\EntityStructureMicroservice($nativeStructure);
$oldTags=new \Base3\Base3XrmWebsite\Microservice\EntityTagMicroservice($container->get(\Base3\ResourceFoundation\Api\IEntityTagService::class));
$oldStructure->createScope(['scope'=>'legacy_scope','description'=>'Legacy scope']);
$oldTags->describeTag('legacy_tag','Legacy description');
$oldTags->assignTagToScope('legacy_tag','legacy_scope');
expect(
	$oldStructure->getScope('legacy_scope')['description']==='Legacy scope'&&$oldTags->getTags('legacy_scope')[0]['tag']==='legacy_tag',
	'Existing authorized microservice forwarding contracts unchanged'
);
$oldStructure->assignModuleToScope('program_module','legacy_scope');
expect(
	$oldStructure->getScopeModules('legacy_scope')[0]['module']==='program_module',
	'Legacy module assignment shares native owner'
);
echo "XRM structure smoke: $n checks passed.\n";
