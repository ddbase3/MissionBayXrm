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

$map->instances[IMemoraCreateExtension::class] = [
	new CreateModuleResolverCreateExtension($q),
	new CreateTypeResolverCreateExtension($q),
	new CreateBaseEntryCreateExtension($q),
	new CreateNameCreateExtension(),
	new CreateTagsCreateExtension(
		$q,
		$tags
	),
	new CreateAllocsCreateExtension(),
	new CreateUserAccessCreateExtension(
		$q,
		$users
	),
	new CreateGroupAccessCreateExtension(),
	new CreateTypedDataCreateExtension($q),
	new CreateMetadataCreateExtension(),
	new CreateLogCreateExtension($users)
];
$map->instances[IMemoraUpdateExtension::class] = [
	new UpdateBaseEntryUpdateExtension(),
	new UpdateUserAccessUpdateExtension(),
	new UpdateGroupAccessUpdateExtension(),
	new UpdateAllocsUpdateExtension($q),
	new UpdateNameUpdateExtension($q),
	new UpdateTypedDataUpdateExtension($q),
	new UpdateTagsUpdateExtension(
		$q,
		$tags
	),
	new UpdateMetadataUpdateExtension($q),
	new UpdateLogUpdateExtension($users),
	new UpdateTouchUpdateExtension()
];
$activity = new MemoraActivityService($q,$users,$entries,$auth);
$metadata = new MemoraMetadataService($q,$entries);
$relations = new MemoraRelationService($q,$entries);
$userData = new MemoraUserDataService($q,$users,$entries);
$files = new MemoraEntityFileService($entries,$storage,$q);
$administration = new MemoraEntryAuthorizationAdministrationService($q,$entries);
$write = new XrmWriteAgentTool(
	$entries,
	$structure,
	$tags,
	$tags,
	$relations,
	$metadata,
	$activity,
	$files,
	$userData,
	$auth,
	$administration,
	$users,
	new \Base3\Core\Translation\NoTranslation\NoTranslation()
);
$ctx = new AgentContext();
$wrapper = new ConfiguredAgentToolResource(
	new \Base3\MissionBay\Test\Service\ConversationConfigValueResolverDouble(),
	$events
);
$wrapper->setConfig(['namespace'=>'xrm_write']);
$wrapper->init(['tool'=>[$write]],$ctx);
$wrappers = [$wrapper];
$ctx->setVar(AgentToolLoopContextKeys::TOOLS,$wrappers);
$ctx->setVar(AgentToolLoopContextKeys::TOOL_DEFINITIONS,$wrapper->getToolDefinitions());
$guard = new AgentMutationCommitGuardService(new AgentActionFingerprint(),$events);
$contracts = new AgentToolContractValidationService();
$n=0; $serial=0; $changes=[];
$events->on(
	MemoraEntryChangedEvent::class,
	function(MemoraEntryChangedEvent $event) use (&$changes,$q):void {
	$changes[] = [
		$event->operation,
		$event->entryIds,
		$q->database->scalarQuery('SELECT COUNT(*) FROM base3system_sysentry WHERE id=' . $event->entryId)
	];
}
);
function expect(
	bool $condition,
	string $message
):void { global $n; if (!$condition) throw new RuntimeException($message); $n++; }
function denied(callable $operation,string $message):void {
	try { $operation(); } catch (Throwable $e) { expect(true,$message); return; }
	throw new RuntimeException('Unexpected success: '.$message);
}
function prepare(string $name,array $args,?string $callId=null):AiToolCall {
	global $guard,$ctx,$serial,$contracts,$wrappers;
	$id=$callId??'mutation-test-'.(++$serial); if (!str_contains($name,'__')) $name='xrm_write__'.$name;
	$call=new AiToolCall($id,$name,$args);
	expect($contracts->validateInput($call,$wrappers)->isValidated(),'Input contract '.$name);
	$action=new AgentAction($id,AgentAction::TYPE_TOOL_CALL,$name,$args);
	$snapshot=$guard->capture($action,$call,$ctx);
	expect($snapshot!==null,'Guard snapshot '.$name);
	$guard->getActionReview($action,$call,$snapshot,$ctx);
	return new AiToolCall(
		$id,
		$name,
		$args,
		[
			AgentMutationCommitGuardService::TOOL_CALL_METADATA_SNAPSHOT=>$snapshot->toArray(),
			AgentMutationCommitGuardService::TOOL_CALL_METADATA_APPROVAL_FINGERPRINT=>$snapshot->getActionFingerprint()
		]
	);
}
function invokeApproved(AiToolCall $call,bool $validate=true):array {
	global $guard,$ctx,$wrappers,$contracts;
	if ($validate) expect($guard->validate($call,$ctx)->isAllowed(),'Guard allows '.$call->getName());
	$old=AgentToolAuditContext::push($ctx,['call_id'=>$call->getId(),'source'=>'agent']);
	try {
		foreach ($wrappers as $resource) if (isset($resource->getOutputSchemas()[$call->getName()])) {
			$out=$resource->callTool($call->getName(),$call->getArguments(),$ctx); break;
		}
		if (!isset($out)) throw new RuntimeException('Unknown configured fixture tool.');
	}
	finally { AgentToolAuditContext::restore($ctx,$old); }
	expect($contracts->validateOutput($call,$out,$wrappers)->isValidated(),'Output contract '.json_encode($out));
	return $out;
}
function mutate(string $name,array $args):array { return invokeApproved(prepare($name,$args)); }
function sql(string $sql):mixed { global $q; return $q->database->scalarQuery($sql); }
function row(int $id):?array { global $entries; return $entries->getEntry(
	$id,
	[
		'loadname'=>true,
		'name_lang_id'=>1,
		'loadtype'=>true,
		'loaddata'=>true,
		'loadtags'=>true,
		'loadmetadata'=>true,
		'loadaccess'=>true,
		'archive'=>'all'
	]
); }
