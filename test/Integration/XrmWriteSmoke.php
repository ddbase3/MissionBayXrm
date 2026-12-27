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
use Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator;

require __DIR__ . '/XrmMutationFixture.php';

$help=$write->callTool('xrm_write_help',['module'=>'dancephotographyshooting'],$ctx);
expect(
	(new JsonSchemaValidator())->validate(
		$help,
		$write->getOutputSchemas()['xrm_write_help']
	)['valid'],
	'Help output schema'
);
expect(
	count(
		$contracts->getProgramContracts(
			array_keys($wrapper->getOutputSchemas()),
			[$wrapper]
		)
	)===11,
	'Eleven program contracts'
);
$create=[
	'module'=>'dancephotographyshooting',
	'name'=>'Fixture new project',
	'data'=>[
		'description'=>'New description',
		'expense'=>100
	],
	'system_tags'=>['interesting'],
	'metadata'=>[
		'rating'=>3,
		'settings'=>['score'=>7]
	],
	'relations'=>[22]
];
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
// Native relation delta regression on the real compiled-query fixture.
// Seed one reverse-oriented allocation with an existing row identity.
$reverseId = (int)sql('SELECT id FROM base3system_sysalloc WHERE entry_id_1=22 AND entry_id_2=' . $id);
expect($reverseId > 0, 'Existing canonical allocation row');
$q->database->nonQuery('UPDATE base3system_sysalloc SET entry_id_1=' . $id . ', entry_id_2=22 WHERE id=' . $reverseId);
$entries->updateEntry($id, ['addallocs' => [22, 28, 22]]);
$peer22 = 'entry_id=' . $id . ' AND peer_id=22';
$peer28 = 'entry_id=' . $id . ' AND peer_id=28';
expect((int)sql('SELECT COUNT(*) FROM base3system_sysallocview WHERE ' . $peer22) === 1,
	'Reverse allocation is not duplicated');
expect((int)sql('SELECT id FROM base3system_sysallocview WHERE ' . $peer22) === $reverseId,
	'Existing reverse allocation identity is retained');
$canonicalId = (int)sql('SELECT id FROM base3system_sysalloc WHERE entry_id_1=28 AND entry_id_2=' . $id);
expect($canonicalId > 0, 'New allocation has canonical orientation');
$relations->addRelations($id, [22, 28]);
expect((int)sql('SELECT COUNT(*) FROM base3system_sysallocview WHERE ' . $peer28) === 1
	&& (int)sql('SELECT id FROM base3system_sysallocview WHERE ' . $peer28) === $canonicalId,
	'Repeated canonical and reverse additions retain their identities');
expect(count(array_filter($q->compiledSql, static fn(string $sql): bool =>
	str_contains($sql, 'FROM `base3system_sysalloc`') && str_ends_with($sql, 'FOR UPDATE'))) > 0,
	'Allocation existence is checked by a native locking read');

// A failed insertion after a planned removal must preserve both old rows.
$eventsBefore = count($changes);
$q->database->failSql = 'INSERT IGNORE INTO `base3system_sysalloc`';
denied(fn() => $entries->updateEntry($id, ['removeallocs' => [22], 'addallocs' => [30]]),
	'Allocation insert failure is propagated');
$q->database->failSql = null;
expect((int)sql('SELECT id FROM base3system_sysallocview WHERE ' . $peer22) === $reverseId
	&& (int)sql('SELECT id FROM base3system_sysallocview WHERE ' . $peer28) === $canonicalId
	&& (int)sql('SELECT COUNT(*) FROM base3system_sysallocview WHERE entry_id=' . $id . ' AND peer_id=30') === 0
	&& count($changes) === $eventsBefore,
	'Failed allocation delta rolls back removal and emits no success event');

// An unavailable existence read is not equivalent to an absent relationship.
$q->database->failSql = 'FROM `base3system_sysalloc`';
denied(fn() => $entries->updateEntry($id, ['addallocs' => [22, 30]]), 'Allocation lookup failure is propagated');
$q->database->failSql = null;
expect((int)sql('SELECT COUNT(*) FROM base3system_sysallocview WHERE ' . $peer22) === 1
	&& (int)sql('SELECT COUNT(*) FROM base3system_sysallocview WHERE entry_id=' . $id . ' AND peer_id=30') === 0
	&& count($changes) === $eventsBefore,
	'Failed lookup also leaves relations and events unchanged');

// A view-only actor may not use native relation writes.
$q->database->nonQuery("INSERT INTO base3system_sysuseraccess (entry_id,user_id,mode) VALUES (" . $id . ",81,'visitor')");
$users->userId = 81;
$users->groupIds = [];
expect(row($id)['access'] === 'view', 'Synthetic view-only access');
try {
	$relations->addRelations($id, [30]);
	throw new LogicException('View-only actor unexpectedly added a relation.');
} catch (\Base3\ResourceFoundation\Exception\AccessDeniedException) {
	expect(true, 'Native edit boundary denies relation mutation');
}
$users->userId = 42;
$users->groupIds = [3];
$q->database->nonQuery('DELETE FROM base3system_sysuseraccess WHERE entry_id=' . $id . ' AND user_id=81');
expect(count($changes) === $eventsBefore, 'Denied relation write emits no event');

// Existing duplicate rows are deliberately not silently merged; a requested
// removal still removes both orientations. No database cleanup is performed.
$q->database->nonQuery('INSERT INTO base3system_sysalloc (entry_id_1,entry_id_2) VALUES (22,' . $id . ')');
$relations->addRelations($id, [22]);
expect((int)sql('SELECT COUNT(*) FROM base3system_sysallocview WHERE ' . $peer22) === 2,
	'Pre-existing duplicate rows are not rewritten');
$relations->removeRelations($id, [22, 28]);
expect($relations->getRelationIds($id) === [], 'Remove clears both orientations');
$relations->addRelations($id, [22]);
expect($relations->getRelationIds($id) === [22], 'Fresh canonical allocation can be added after removal');
$etag=row($id)['etag'];
$update=[
	'entry_id'=>$id,
	'changes'=>[
		'name'=>'Updated project',
		'data'=>['set'=>['expense'=>200]],
		'system_tags'=>['remove'=>['interesting']],
		'metadata'=>[
			'set'=>['rating'=>5],
			'remove'=>['settings']
		],
		'relations'=>[
			'add'=>[28],
			'remove'=>[22]
		],
		'archive'=>true
	]
];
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
denied(
	fn()=>prepare(
		'xrm_update',
		[
			'entry_id'=>$id,
			'changes'=>['system_tags'=>['add'=>['unknown-tag']]]
		]
	),
	'Unknown structural tag'
);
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
expect(
	sql('SELECT COUNT(*) FROM base3system_sysentry')===$before && count($changes)===$eventsBefore,
	'No orphan or rollback event'
);
$comment=mutate('xrm_comment_add',['entry_id'=>$id,'comment'=>'First']);$cid=$comment['comment_id'];
$reply=mutate('xrm_comment_add',['entry_id'=>$id,'comment'=>'Reply','parent_id'=>$cid])['comment_id'];
expect(count($activity->getComments($id))===2,'Comments and replies');
expect((int)$activity->getComments($id)[0]['user_id']===42,'Native comment actor');
// Check the native activity service directly, not just the guarded agent.
$ownerLogs = $activity->getLogs($id);
$ownerComments = $activity->getComments($id);
$ownerSummary = $activity->getActivitySummary($id);
expect($ownerSummary['entry_id'] === $id && $ownerSummary['comment_count'] === 2
	&& $ownerSummary['created'] !== null && $ownerSummary['lastchanged'] !== null,
	'Native activity summary includes creation, latest change and all comments');
expect($ownerLogs !== [], 'Owner sees existing native activity logs');
$nativeActions = array_column($ownerLogs, 'action');
expect(in_array('new', $nativeActions, true) && in_array('change', $nativeActions, true),
	'Native creation and update continue to record audit history');
$assertActivityDenied = static function(string $message) use ($activity, $id, $q): void {
	foreach (['getLogs' => 'base3system_syslog', 'getComments' => 'base3system_syscomment'] as $method => $table) {
		foreach ([[], ['loadfullname' => true]] as $options) {
			$before = count($q->compiledSql);
			try {
				$activity->$method($id, $options);
				throw new LogicException('Unauthorized native activity read succeeded.');
			} catch (\Base3\ResourceFoundation\Exception\AccessDeniedException) {
				expect(true, $message . ': ' . $method);
			}
			expect(count(array_filter(
				array_slice($q->compiledSql, $before),
				static fn(string $sql): bool => str_contains($sql, 'FROM `' . $table . '`')
			)) === 0, 'Denied actor never reaches the activity table: ' . $table);
		}
	}
	$before = count($q->compiledSql);
	try {
		$activity->getActivitySummary($id);
		throw new LogicException('Unauthorized native activity summary succeeded.');
	} catch (\Base3\ResourceFoundation\Exception\AccessDeniedException) {
		expect(true, $message . ': getActivitySummary');
	}
	expect(count(array_filter(array_slice($q->compiledSql, $before), static fn(string $sql): bool =>
		str_contains($sql, 'FROM `base3system_syslog`') || str_contains($sql, 'FROM `base3system_syscomment`'))) === 0,
		'Denied actor never reaches summary activity tables');
};
$users->userId = 81;
$users->groupIds = [];
expect(row($id) === null, 'Activity fixture actor initially has no entry access');
$assertActivityDenied('Unrelated user denied');
$q->database->nonQuery("INSERT INTO base3system_sysuseraccess (entry_id,user_id,mode) VALUES (" . $id . ",81,'visitor')");
expect(row($id)['access'] === 'view', 'Native visitor can view the activity target');
expect($activity->getLogs($id) === $ownerLogs, 'Native visitor sees the same entry logs');
expect($activity->getComments($id) === $ownerComments, 'Native visitor sees the same entry comments');
expect($activity->getActivitySummary($id) === $ownerSummary, 'Native visitor sees the same entry summary');
$q->database->nonQuery('DELETE FROM base3system_sysuseraccess WHERE entry_id=' . $id . ' AND user_id=81');
expect(row($id) === null, 'Activity fixture visitor permission withdrawn');
$assertActivityDenied('Revoked visitor denied');
$users->userId = 42;
$users->groupIds = [3];
expect($activity->getLogs($id) === $ownerLogs, 'Owner log reads recover after actor change');
expect($activity->getComments($id) === $ownerComments, 'Owner comment reads recover after actor change');
expect($activity->getActivitySummary($id) === $ownerSummary, 'Owner summary recovers after actor change');
// Names come from the current stored author profile without hiding old activity.
$q->database->nonQuery("UPDATE base3system_sysuser SET fullname='Fixture Author' WHERE id=42");
$q->database->nonQuery("INSERT INTO base3system_syslog (entry_id,user_id,action,datetime) VALUES (" . $id . ",999,'read','2000-01-01 00:00:00')");
$q->database->nonQuery("INSERT INTO base3system_syscomment (entry_id,user_id,comment,datetime) VALUES (" . $id . ",999,'Historical comment','2000-01-01 00:00:00')");
foreach (['getLogs' => 'base3system_syslog', 'getComments' => 'base3system_syscomment'] as $method => $table) {
	$plain = $activity->$method($id);
	$projected = $activity->$method($id, ['loadfullname' => true]);
	expect(count($plain) === count($projected), 'Author projection preserves every activity row: ' . $method);
	expect((int)$projected[0]['user_id'] === 999 && array_key_exists('fullname', $projected[0])
		&& $projected[0]['fullname'] === null, 'Missing author remains a row with null name: ' . $method);
	$own = array_values(array_filter($projected, static fn(array $row): bool => (int)$row['user_id'] === 42));
	expect($own !== [] && count(array_filter($own, static fn(array $row): bool => $row['fullname'] === 'Fixture Author'))
		=== count($own), 'Existing authors have the stored full name: ' . $method);
	$stripped = array_map(static function(array $row): array {
		unset($row['fullname']);
		return $row;
	}, $projected);
	expect($plain === $stripped, 'Name projection adds only the optional fullname field: ' . $method);
	expect(!array_key_exists('fullname', $plain[0]), 'Default row shape remains unchanged: ' . $method);
	expect($activity->$method($id, ['loadfullname' => true, 'reverse' => true, 'limit' => 1]) === [end($projected)],
		'Projected reverse and limit preserve deterministic ordering: ' . $method);
	$q->database->nonQuery('DELETE FROM ' . $table . ' WHERE entry_id=' . $id . ' AND user_id=999');
}
$projectedReplies = $activity->getComments($id, ['parent_id' => $cid, 'loadfullname' => true]);
expect(count($projectedReplies) === 1 && (int)$projectedReplies[0]['id'] === (int)$reply
	&& $projectedReplies[0]['fullname'] === 'Fixture Author', 'Parent filter combines with author projection');
// Native bounded summary uses the earliest new and latest non-read, including
// deterministic ties and missing authors. All changes below affect only SQLite.
$q->database->nonQuery("INSERT INTO base3system_syslog (entry_id,user_id,action,datetime) VALUES "
	. "($id,999,'new','1900-01-01 00:00:00'),($id,42,'new','1900-01-01 00:00:00'),"
	. "($id,999,'change','2099-12-30 00:00:00'),($id,42,'change','2099-12-30 00:00:00'),"
	. "($id,999,'read','2099-12-31 00:00:00')");
$before = count($q->compiledSql);
$summary = $activity->getActivitySummary($id);
expect($summary === [
	'entry_id' => $id,
	'comment_count' => 2,
	'created' => ['datetime' => '1900-01-01 00:00:00', 'fullname' => null],
	'lastchanged' => ['datetime' => '2099-12-30 00:00:00', 'fullname' => 'Fixture Author']
], 'Summary selects earliest creation and latest non-read with deterministic ties');
$summaryQueries = array_values(array_filter(array_slice($q->compiledSql, $before), static fn(string $sql): bool =>
	str_contains($sql, 'FROM `base3system_syslog`') || str_contains($sql, 'FROM `base3system_syscomment`')));
expect(count($summaryQueries) === 3 && str_ends_with($summaryQueries[0], 'LIMIT 1')
	&& str_ends_with($summaryQueries[1], 'LIMIT 1') && str_contains($summaryQueries[2], 'COUNT(')
	&& !str_contains($summaryQueries[2], '.`comment`'), 'Summary compiles two bounded log queries and count without comment content');
foreach (['FROM `base3system_syslog`', 'FROM `base3system_syscomment`'] as $failure) {
	$q->database->failSql = $failure;
	denied(fn() => $activity->getActivitySummary($id), 'Activity summary query failure must not become an empty result');
	$q->database->failSql = null;
}
$q->database->nonQuery("DELETE FROM base3system_syslog WHERE entry_id=$id AND datetime IN ('1900-01-01 00:00:00','2099-12-30 00:00:00','2099-12-31 00:00:00')");
$q->database->nonQuery('UPDATE base3system_sysuser SET fullname=NULL WHERE id=42');
expect($activity->getActivitySummary($id) === $ownerSummary, 'Owner summary unchanged after synthetic history cleanup');
// A real readable fixture entry with no history does not use base timestamps.
expect($activity->getActivitySummary(24) === [
	'entry_id' => 24, 'comment_count' => 0, 'created' => null, 'lastchanged' => null
], 'Empty native history stays absent despite existing entry timestamps');
expect($activity->getLogs($id) === $ownerLogs && $activity->getComments($id) === $ownerComments,
	'Native activity records are unchanged after the synthetic fixture cleanup');

denied(
	fn()=>prepare(
		'xrm_comment_delete',
		[
			'entry_id'=>$id,
			'comment_id'=>$cid
		]
	),
	'Parent comment cannot be deleted with replies'
);
denied(
	fn()=>prepare(
		'xrm_comment_add',
		[
			'entry_id'=>$id,
			'comment'=>'Wrong',
			'parent_id'=>1
		]
	),
	'Cross-entry parent denied'
);
mutate('xrm_comment_update',['entry_id'=>$id,'comment_id'=>$cid,'comment'=>'Edited']);
expect($activity->getComments($id)[0]['comment']==='Edited','Comment updated');
mutate('xrm_comment_delete',['entry_id'=>$id,'comment_id'=>$reply]);
mutate('xrm_comment_delete',['entry_id'=>$id,'comment_id'=>$cid]);
expect($activity->getComments($id)===[],'Comments deleted');
expect($activity->getActivitySummary($id)['comment_count'] === 0, 'Summary count reflects deleted comments');
mutate('xrm_user_data_update',['entry_id'=>$id,'set'=>['favorite'=>true,'note'=>'mine']]);
expect($userData->getUserDataValue($id,'favorite')===true,'Personal data set');
mutate('xrm_user_data_update',['entry_id'=>$id,'remove'=>['favorite']]);
expect($userData->getUserData($id)===['note'=>'mine'],'Personal data remove');
$readPersonal=$tool->callTool('xrm_user_data_get',['entry_id'=>$id,'keys'=>['note']],$ctx);
expect($readPersonal['ok'] && (array)$readPersonal['user_data']===['note'=>'mine'],'Personal data read tool');
expect(
	(new JsonSchemaValidator())->validate(
		$readPersonal,
		$tool->getOutputSchemas()['xrm_user_data_get']
	)['valid'],
	'Personal data output contract'
);
$q->request(['sql'=>"INSERT INTO base3system_sysuser (id,name,lang_id) VALUES (81,'other',1)"]);
mutate('xrm_entry_grant_set',['entry_id'=>$id,'subject_kind'=>'user','subject_id'=>81,'mode'=>'visitor']);
$users->userId=81;$users->groupIds=[];expect(row($id)['access']==='view','Grant visible to target');
expect(
	(array)$tool->callTool(
		'xrm_user_data_get',
		['entry_id'=>$id],
		$ctx
	)['user_data']===[],
	'Other user cannot read personal values'
);
denied(fn()=>prepare('xrm_update',['entry_id'=>$id,'changes'=>['archive'=>true]]),'Visitor cannot write');
$users->userId=42;$users->groupIds=[3];
mutate('xrm_entry_grant_set',['entry_id'=>$id,'subject_kind'=>'user','subject_id'=>81,'mode'=>null]);
$users->userId=81;$users->groupIds=[];expect(
	row($id)===null,
	'Revocation enforced'
);$users->userId=42;$users->groupIds=[3];
denied(
	fn()=>prepare(
		'xrm_entry_grant_set',
		[
			'entry_id'=>$id,
			'subject_kind'=>'user',
			'subject_id'=>42,
			'mode'=>null
		]
	),
	'Last owner protected'
);
$file=mutate(
	'xrm_file_create',
	[
		'filename'=>'test.txt',
		'encoding'=>'text',
		'content'=>'first',
		'relations'=>[$id]
	]
)['entry']['entry_id'];
expect($files->getFileContent($file,['encoding'=>'raw'])==='first','Native file create');
mutate('xrm_file_replace',['entry_id'=>$file,'encoding'=>'base64','content'=>base64_encode('second')]);
expect($files->getFileContent($file,['encoding'=>'raw'])==='second','Native file replace');
$replace=prepare(
	'xrm_file_replace',
	[
		'entry_id'=>$file,
		'encoding'=>'text',
		'content'=>'failed'
	]
);$eventsBefore=count($changes);$q->database->failSql='UPDATE `base3system_entryfile`';
denied(fn()=>invokeApproved($replace),'File update rollback');$q->database->failSql=null;
expect(
	$files->getFileContent(
		$file,
		['encoding'=>'raw']
	)==='second'&&count($changes)===$eventsBefore,
	'Previous physical file restored'
);
$delete=prepare('xrm_delete',['entry_id'=>$file]);$storage->failDelete=true;
denied(fn()=>invokeApproved($delete),'Failed physical deletion rolls back entry');
expect($files->getFileContent($file,['encoding'=>'raw'])==='second','File remains after failed deletion');
mutate('xrm_delete',['entry_id'=>$file]);
expect(row($file)===null&&count($storage->files)===1,'File and entry deleted');
// Actual interpreter: approve each requested mutation, resume with its declared result.
$program=(new \Base3\MissionBay\Orchestrator\Program\ToolProgramParser())->parse(
	<<<'JS'
let c = tools.xrm_write__xrm_create({type:"project",name:"Program-created"});
if (c.status !== "success" || !c.output.ok) { return null; }
let id = c.output.entry.entry_id;
let u = tools.xrm_write__xrm_update({entry_id:id,changes:{archive:true}});
if (u.status !== "success" || !u.output.ok) { return null; }
return id;
JS
);
$state=new \Base3\MissionBay\Orchestrator\Program\ToolProgramState();$vm=new \Base3\MissionBay\Orchestrator\Program\ToolProgramInterpreter();
while (true) {
	$step=$vm->advance($program,$state,'xrm-write-smoke',static fn():bool=>false);
	if (array_key_exists('result',$step)) { $result=$step['result'];break; }
	$call=$step['call'];$out=invokeApproved(
		prepare(
			substr(
				$call->getName(),
				11
			),
			$call->getArguments(),
			$call->getId()
		)
	);
	$vm->acceptResult($state,AgentToolResult::success($call->getId(),$call->getName(),$call->getArguments(),$out));
}
expect(is_int($result)&&(int)row($result)['archive']===1,'Approved program creates and archives entry');
mutate('xrm_delete',['entry_id'=>$result]);
mutate('xrm_delete',['entry_id'=>$id]);
expect(row($id)===null&&$metadata->getMetadata($id)===[],'Native delete cascade');
expect(end($changes)[0]==='deleted'&&end($changes)[2]===0,'Postcommit delete event');
$locked=mutate('xrm_create',['type'=>'project','name'=>'Locked project'])['entry']['entry_id'];
mutate('xrm_update',['entry_id'=>$locked,'changes'=>['dellock'=>true]]);
denied(
	fn()=>prepare(
		'xrm_update',
		[
			'entry_id'=>$locked,
			'changes'=>['dellock'=>false]
		]
	),
	'Native lock cannot be bypassed'
);
denied(fn()=>prepare('xrm_delete',['entry_id'=>$locked]),'Locked entry cannot be deleted');
expect((int)row($locked)['dellock']===1,'Locked entry remains intact');
expect(
	count(
		array_filter(
			$q->compiledSql,
			static fn(string $sql):bool=>str_ends_with(
				$sql,
				'FOR UPDATE'
			)
		)
	)>0,
	'DataHawk compiles locking reads'
);
echo "XRM write smoke: $n checks passed.\n";
