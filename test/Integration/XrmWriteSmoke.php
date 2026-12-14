<?php declare(strict_types=1);

use Base3\AssistantFoundation\Dto\{AgentAction, AiToolCall, AgentToolResult};
use Base3\Memora\Api\{IMemoraCreateExtension, IMemoraUpdateExtension};
use Base3\Memora\CreateExtension\{CreateModuleResolverCreateExtension, CreateTypeResolverCreateExtension, CreateBaseEntryCreateExtension, CreateNameCreateExtension, CreateTagsCreateExtension, CreateAllocsCreateExtension, CreateUserAccessCreateExtension, CreateGroupAccessCreateExtension, CreateTypedDataCreateExtension, CreateMetadataCreateExtension, CreateLogCreateExtension};
use Base3\Memora\UpdateExtension\{UpdateBaseEntryUpdateExtension, UpdateUserAccessUpdateExtension, UpdateGroupAccessUpdateExtension, UpdateAllocsUpdateExtension, UpdateNameUpdateExtension, UpdateTypedDataUpdateExtension, UpdateTagsUpdateExtension, UpdateMetadataUpdateExtension, UpdateLogUpdateExtension, UpdateTouchUpdateExtension};
use Base3\Memora\Service\{MemoraActivityService, MemoraEntityFileService, MemoraMetadataService, MemoraRelationService, MemoraUserDataService, MemoraEntryAuthorizationAdministrationService};
use Base3\Memora\Event\MemoraEntryChangedEvent;
use Base3\MissionBay\Context\AgentContext;
use Base3\MissionBay\Audit\AgentToolAuditContext;
use Base3\MissionBay\Orchestrator\AgentActionFingerprint;
use Base3\MissionBay\Orchestrator\Service\{AgentMutationCommitGuardService, AgentToolContractValidationService};
use Base3\MissionBay\Orchestrator\Stage\AgentToolLoopContextKeys;
use Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator;
use Base3\MissionBay\Resource\AgentTool\Configured\ConfiguredAgentToolResource;
use Base3\MissionBayXrm\Resource\XrmWriteAgentTool;

require __DIR__ . '/XrmSqlFixture.php';

$map->instances[IMemoraCreateExtension::class] = [new CreateModuleResolverCreateExtension($q),new CreateTypeResolverCreateExtension($q),new CreateBaseEntryCreateExtension($q),new CreateNameCreateExtension(),new CreateTagsCreateExtension($q,$tags),new CreateAllocsCreateExtension(),new CreateUserAccessCreateExtension($q,$users),new CreateGroupAccessCreateExtension(),new CreateTypedDataCreateExtension($q),new CreateMetadataCreateExtension(),new CreateLogCreateExtension($users)];
$map->instances[IMemoraUpdateExtension::class] = [new UpdateBaseEntryUpdateExtension(),new UpdateUserAccessUpdateExtension(),new UpdateGroupAccessUpdateExtension(),new UpdateAllocsUpdateExtension(),new UpdateNameUpdateExtension($q),new UpdateTypedDataUpdateExtension($q),new UpdateTagsUpdateExtension($q,$tags),new UpdateMetadataUpdateExtension($q),new UpdateLogUpdateExtension($users),new UpdateTouchUpdateExtension()];
$activity = new MemoraActivityService($q,$users,$entries,$auth);
$metadata = new MemoraMetadataService($q,$entries);
$relations = new MemoraRelationService($q,$entries);
$userData = new MemoraUserDataService($q,$users,$entries);
$files = new MemoraEntityFileService($entries,$storage,$q);
$administration = new MemoraEntryAuthorizationAdministrationService($q,$entries);
$write = new XrmWriteAgentTool($entries,$structure,$tags,$tags,$relations,$metadata,$activity,$files,$userData,$auth,$administration,$users,new \Base3\Core\Translation\NoTranslation\NoTranslation());
$ctx = new AgentContext();
$wrapper = new ConfiguredAgentToolResource(new \Base3\MissionBay\Test\Service\ConversationConfigValueResolverDouble(),$events);
$wrapper->setConfig(['namespace'=>'xrm_write']);
$wrapper->init(['tool'=>[$write]],$ctx);
$ctx->setVar(AgentToolLoopContextKeys::TOOLS,[$wrapper]);
$ctx->setVar(AgentToolLoopContextKeys::TOOL_DEFINITIONS,$wrapper->getToolDefinitions());
$guard = new AgentMutationCommitGuardService(new AgentActionFingerprint(),$events);
$contracts = new AgentToolContractValidationService();
$n=0; $serial=0; $changes=[];
$events->on(MemoraEntryChangedEvent::class,function(MemoraEntryChangedEvent $event) use (&$changes,$q):void {
	$changes[] = [$event->operation,$event->entryIds,$q->database->scalarQuery('SELECT COUNT(*) FROM base3system_sysentry WHERE id=' . $event->entryId)];
});
function expect(bool $condition,string $message):void { global $n; if (!$condition) throw new RuntimeException($message); $n++; }
function denied(callable $operation,string $message):void {
	try { $operation(); } catch (Throwable $e) { expect(true,$message); return; }
	throw new RuntimeException('Unexpected success: '.$message);
}
function prepare(string $name,array $args,?string $callId=null):AiToolCall {
	global $guard,$ctx,$serial,$contracts,$wrapper;
	$id=$callId??'write-test-'.(++$serial); $name='xrm_write__'.$name;
	$call=new AiToolCall($id,$name,$args);
	expect($contracts->validateInput($call,[$wrapper])->isValidated(),'Input contract '.$name);
	$action=new AgentAction($id,AgentAction::TYPE_TOOL_CALL,$name,$args);
	$snapshot=$guard->capture($action,$call,$ctx);
	expect($snapshot!==null,'Guard snapshot '.$name);
	$guard->getActionReview($action,$call,$snapshot,$ctx);
	return new AiToolCall($id,$name,$args,[AgentMutationCommitGuardService::TOOL_CALL_METADATA_SNAPSHOT=>$snapshot->toArray(),AgentMutationCommitGuardService::TOOL_CALL_METADATA_APPROVAL_FINGERPRINT=>$snapshot->getActionFingerprint()]);
}
function invokeApproved(AiToolCall $call,bool $validate=true):array {
	global $guard,$ctx,$wrapper,$contracts;
	if ($validate) expect($guard->validate($call,$ctx)->isAllowed(),'Guard allows '.$call->getName());
	$old=AgentToolAuditContext::push($ctx,['call_id'=>$call->getId(),'source'=>'agent']);
	try { $out=$wrapper->callTool($call->getName(),$call->getArguments(),$ctx); }
	finally { AgentToolAuditContext::restore($ctx,$old); }
	expect($contracts->validateOutput($call,$out,[$wrapper])->isValidated(),'Output contract '.json_encode($out));
	return $out;
}
function mutate(string $name,array $args):array { return invokeApproved(prepare($name,$args)); }
function sql(string $sql):mixed { global $q; return $q->database->scalarQuery($sql); }
function row(int $id):?array { global $entries; return $entries->getEntry($id,['loadname'=>true,'name_lang_id'=>1,'loadtype'=>true,'loaddata'=>true,'loadtags'=>true,'loadmetadata'=>true,'loadaccess'=>true,'archive'=>'all']); }
$help=$write->callTool('xrm_write_help',['module'=>'dancephotographyshooting'],$ctx);
expect((new JsonSchemaValidator())->validate($help,$write->getOutputSchemas()['xrm_write_help'])['valid'],'Help output schema');
expect(count($contracts->getProgramContracts(array_keys($wrapper->getOutputSchemas()),[$wrapper]))===11,'Eleven program contracts');
$create=['module'=>'dancephotographyshooting','name'=>'Fixture new project','data'=>['description'=>'New description','expense'=>100],'system_tags'=>['interesting'],'metadata'=>['rating'=>3,'settings'=>['score'=>7]],'relations'=>[22]];
denied(fn()=>$write->callTool('xrm_create',$create,$ctx),'Direct unapproved mutation');
$users->userId=null; denied(fn()=>prepare('xrm_create',$create),'Anonymous create denied'); $users->userId=42;
$call=prepare('xrm_create',$create);
$out=invokeApproved($call); $id=$out['entry']['entry_id'];
expect($out['outcome']==='created' && $id>31,'Native create');
expect(row($id)['data']['description']==='New description','Native typed data');
expect(row($id)['access']==='edit','Native owner');
expect(in_array('dancephotographyproject',$tags->getEntryTags($id),true),'Module tags applied');
expect(array_map('intval',$relations->getRelationIds($id))===[22],'Native relation created');
expect($metadata->getMetadata($id)['rating']===3,'Metadata created');
expect(end($changes)===['created',[$id,22],1],'Postcommit create event');
denied(fn()=>invokeApproved($call,false),'One-time validation handoff');
$etag=row($id)['etag'];
$update=['entry_id'=>$id,'changes'=>['name'=>'Updated project','data'=>['set'=>['expense'=>200]],'system_tags'=>['remove'=>['interesting']],'metadata'=>['set'=>['rating'=>5],'remove'=>['settings']],'relations'=>['add'=>[28],'remove'=>[22]],'archive'=>true]];
$out=mutate('xrm_update',$update);
expect($out['entry']['name']==='Updated project','Name updated');
expect((int)row($id)['data']['expense']===200 && (int)row($id)['archive']===1,'Typed data and archive');
expect(row($id)['etag']===$etag,'Existing ETag unchanged');
expect(!in_array('interesting',$tags->getEntryTags($id),true),'Tag removed');
expect($metadata->getMetadata($id)===['rating'=>5],'Metadata update and remove');
expect(array_map('intval',$relations->getRelationIds($id))===[28],'Relation update');
expect(in_array(22,end($changes)[1],true)&&in_array(28,end($changes)[1],true),'Related peers notified');
mutate('xrm_update',['entry_id'=>$id,'changes'=>['archive'=>false]]);
expect((int)row($id)['archive']===0,'Restore archive');
expect(mutate('xrm_update',['entry_id'=>$id,'changes'=>['archive'=>false]])['outcome']==='unchanged','No-op');
denied(fn()=>prepare('xrm_update',['entry_id'=>$id,'changes'=>['system_tags'=>['add'=>['unknown-tag']]]]),'Unknown structural tag');
denied(fn()=>prepare('xrm_update',['entry_id'=>$id,'changes'=>['relations'=>['add'=>[25]]]]),'Hidden relation denied');
$stale=prepare('xrm_update',['entry_id'=>$id,'changes'=>['data'=>['set'=>['expense'=>300]]]]);
$entries->updateEntry($id,['setdata'=>['expense'=>250]]);
expect(!$guard->validate($stale,$ctx)->isAllowed(),'Stale snapshot denied without ETag change');
$stale=prepare('xrm_update',['entry_id'=>$id,'changes'=>['data'=>['set'=>['expense'=>300]]]]);
expect($guard->validate($stale,$ctx)->isAllowed(),'Initially valid approval');
$entries->updateEntry($id,['setdata'=>['expense'=>260]]);
denied(fn()=>invokeApproved($stale,false),'Recheck at write transaction boundary');
expect((int)row($id)['data']['expense']===260,'No stale write');
$stale=prepare('xrm_update',['entry_id'=>$id,'changes'=>['archive'=>true]]);
$users->userId=99; $users->groupIds=[];
expect(!$guard->validate($stale,$ctx)->isAllowed(),'Actor change denied');
$users->userId=42;$users->groupIds=[3];
$before=sql('SELECT COUNT(*) FROM base3system_sysentry');$eventsBefore=count($changes);
$bad=prepare('xrm_create',$create); $q->database->failSql='INSERT INTO `base3system_entryproject`';
denied(fn()=>invokeApproved($bad),'Failed typed create rolls back base entry');$q->database->failSql=null;
expect(sql('SELECT COUNT(*) FROM base3system_sysentry')===$before && count($changes)===$eventsBefore,'No orphan or rollback event');
$comment=mutate('xrm_comment_add',['entry_id'=>$id,'comment'=>'First']);$cid=$comment['comment_id'];
$reply=mutate('xrm_comment_add',['entry_id'=>$id,'comment'=>'Reply','parent_id'=>$cid])['comment_id'];
expect(count($activity->getComments($id))===2,'Comments and replies');
expect((int)$activity->getComments($id)[0]['user_id']===42,'Native comment actor');
denied(fn()=>prepare('xrm_comment_delete',['entry_id'=>$id,'comment_id'=>$cid]),'Parent comment cannot be deleted with replies');
denied(fn()=>prepare('xrm_comment_add',['entry_id'=>$id,'comment'=>'Wrong','parent_id'=>1]),'Cross-entry parent denied');
mutate('xrm_comment_update',['entry_id'=>$id,'comment_id'=>$cid,'comment'=>'Edited']);
expect($activity->getComments($id)[0]['comment']==='Edited','Comment updated');
mutate('xrm_comment_delete',['entry_id'=>$id,'comment_id'=>$reply]);
mutate('xrm_comment_delete',['entry_id'=>$id,'comment_id'=>$cid]);
expect($activity->getComments($id)===[],'Comments deleted');
mutate('xrm_user_data_update',['entry_id'=>$id,'set'=>['favorite'=>true,'note'=>'mine']]);
expect($userData->getUserDataValue($id,'favorite')===true,'Personal data set');
mutate('xrm_user_data_update',['entry_id'=>$id,'remove'=>['favorite']]);
expect($userData->getUserData($id)===['note'=>'mine'],'Personal data remove');
$readPersonal=$tool->callTool('xrm_user_data_get',['entry_id'=>$id,'keys'=>['note']],$ctx);
expect($readPersonal['ok'] && (array)$readPersonal['user_data']===['note'=>'mine'],'Personal data read tool');
expect((new JsonSchemaValidator())->validate($readPersonal,$tool->getOutputSchemas()['xrm_user_data_get'])['valid'],'Personal data output contract');
$q->request(['sql'=>"INSERT INTO base3system_sysuser (id,name,lang_id) VALUES (81,'other',1)"]);
mutate('xrm_entry_grant_set',['entry_id'=>$id,'subject_kind'=>'user','subject_id'=>81,'mode'=>'visitor']);
$users->userId=81;$users->groupIds=[];expect(row($id)['access']==='view','Grant visible to target');
expect((array)$tool->callTool('xrm_user_data_get',['entry_id'=>$id],$ctx)['user_data']===[],'Other user cannot read personal values');
denied(fn()=>prepare('xrm_update',['entry_id'=>$id,'changes'=>['archive'=>true]]),'Visitor cannot write');
$users->userId=42;$users->groupIds=[3];
mutate('xrm_entry_grant_set',['entry_id'=>$id,'subject_kind'=>'user','subject_id'=>81,'mode'=>null]);
$users->userId=81;$users->groupIds=[];expect(row($id)===null,'Revocation enforced');$users->userId=42;$users->groupIds=[3];
denied(fn()=>prepare('xrm_entry_grant_set',['entry_id'=>$id,'subject_kind'=>'user','subject_id'=>42,'mode'=>null]),'Last owner protected');
$file=mutate('xrm_file_create',['filename'=>'test.txt','encoding'=>'text','content'=>'first','relations'=>[$id]])['entry']['entry_id'];
expect($files->getFileContent($file,['encoding'=>'raw'])==='first','Native file create');
mutate('xrm_file_replace',['entry_id'=>$file,'encoding'=>'base64','content'=>base64_encode('second')]);
expect($files->getFileContent($file,['encoding'=>'raw'])==='second','Native file replace');
$replace=prepare('xrm_file_replace',['entry_id'=>$file,'encoding'=>'text','content'=>'failed']);$eventsBefore=count($changes);$q->database->failSql='UPDATE `base3system_entryfile`';
denied(fn()=>invokeApproved($replace),'File update rollback');$q->database->failSql=null;
expect($files->getFileContent($file,['encoding'=>'raw'])==='second'&&count($changes)===$eventsBefore,'Previous physical file restored');
$delete=prepare('xrm_delete',['entry_id'=>$file]);$storage->failDelete=true;
denied(fn()=>invokeApproved($delete),'Failed physical deletion rolls back entry');
expect($files->getFileContent($file,['encoding'=>'raw'])==='second','File remains after failed deletion');
mutate('xrm_delete',['entry_id'=>$file]);
expect(row($file)===null&&count($storage->files)===1,'File and entry deleted');
// Actual interpreter: approve each requested mutation, resume with its declared result.
$program=(new \Base3\MissionBay\Orchestrator\Program\ToolProgramParser())->parse(<<<'JS'
let c = tools.xrm_write__xrm_create({type:"project",name:"Program-created"});
if (c.status !== "success" || !c.output.ok) { return null; }
let id = c.output.entry.entry_id;
let u = tools.xrm_write__xrm_update({entry_id:id,changes:{archive:true}});
if (u.status !== "success" || !u.output.ok) { return null; }
return id;
JS);
$state=new \Base3\MissionBay\Orchestrator\Program\ToolProgramState();$vm=new \Base3\MissionBay\Orchestrator\Program\ToolProgramInterpreter();
while (true) {
	$step=$vm->advance($program,$state,'xrm-write-smoke',static fn():bool=>false);
	if (array_key_exists('result',$step)) { $result=$step['result'];break; }
	$call=$step['call'];$out=invokeApproved(prepare(substr($call->getName(),11),$call->getArguments(),$call->getId()));
	$vm->acceptResult($state,AgentToolResult::success($call->getId(),$call->getName(),$call->getArguments(),$out));
}
expect(is_int($result)&&(int)row($result)['archive']===1,'Approved program creates and archives entry');
mutate('xrm_delete',['entry_id'=>$result]);
mutate('xrm_delete',['entry_id'=>$id]);
expect(row($id)===null&&$metadata->getMetadata($id)===[],'Native delete cascade');
expect(end($changes)[0]==='deleted'&&end($changes)[2]===0,'Postcommit delete event');
$locked=mutate('xrm_create',['type'=>'project','name'=>'Locked project'])['entry']['entry_id'];
mutate('xrm_update',['entry_id'=>$locked,'changes'=>['dellock'=>true]]);
denied(fn()=>prepare('xrm_update',['entry_id'=>$locked,'changes'=>['dellock'=>false]]),'Native lock cannot be bypassed');
denied(fn()=>prepare('xrm_delete',['entry_id'=>$locked]),'Locked entry cannot be deleted');
expect((int)row($locked)['dellock']===1,'Locked entry remains intact');
expect(count(array_filter($q->compiledSql,static fn(string $sql):bool=>str_ends_with($sql,'FOR UPDATE')))>0,'DataHawk compiles locking reads');
echo "XRM write smoke: $n checks passed.\n";
