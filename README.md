# MissionBayXrm

XRM-specific resources for the BASE3 MissionBay embedding and retrieval architecture.

## Current integration status

MissionBay owns the shared `base3_embedding_seen` and `base3_embedding_job` tables, the generic inventory and indexing jobs, orchestration settings, collections and administration. The former standalone XRM enqueue job, JSON-flow worker and queue extractor have been retired. They used a different queue schema and must not be enabled alongside the shared implementation.

`XrmEntryContentProvider` uses Memora's server-internal inventory reader, the existing native direct-grant reader, and entity tag and relation services. All local content entries, including private and archived entries, are eligible. Memora excludes native reference placeholders (`type_id = 1`) before pagination and exact content lookup; their native numeric IDs remain available in allocation metadata. The ID-ordered cursor reads up to 1,000 native entries per inventory invocation (previously 200). A pending refresh batch uses part of this existing budget. Current upserts can be processed immediately after their inventory page has reconciled them; the complete inventory no longer blocks all embedding work. The enqueue job reports `scanned` separately from `changed`. The stable source locator is the native UUID, distinct from the shared queue content UUID. The shared queue claims up to five entries per indexing invocation. There is no XRM-specific queue, worker or schema migration.

`XrmEmbeddingSourceDefinition` declares the existing type-specific parsers and XRM chunker through the common indexing flow. `XrmRetrievalCollectionDefinition` adds entry identity, native type, archive state, tags, native allocation IDs, and the native direct grants to the generic payload. The `users` and `groups` integer arrays contain sorted, unique positive native reader IDs, without write-permission modes. Native visitor, moderator and owner grants permit reading ordinary entries; public user 1 is a reader only for visitor/moderator grants. The `public` integer flag is 1 exactly when user 1 is in `users`. The native group 1 remains an ordinary group ID whose membership is resolved by Memora. Empty arrays grant no direct access. These fields are not projected into the agent context or exposed as agent-controlled filters. This is an index projection, not a second ACL authority; current native access is enforced on retrieval as described below. Reader and tag changes affect the existing inventory fingerprint. `tags` is the current, deduplicated, sorted native tag-name array, carried through every chunk. `tags` has a keyword payload index and supports `eq` (one exact tag) and `in` (any listed tag) in the existing retrieval filter syntax.

Select **XRM collection** when creating a new collection. **Entry types (XRM)** dynamically lists Memora type aliases. **Include tags (XRM)** and **Exclude tags (XRM)** use Memora's native tag catalogue and the current entry's assigned tags. Include admits entries having any selected tag (an empty selection includes none). Exclude rejects entries having any selected tag (an empty selection excludes none). Configured criteria are combined with AND. No configured criteria means all local content entries; a configured type criterion with an empty selection includes none. No implicit active/public restriction is applied. Configure a new orchestrator disabled and keep the generic indexing jobs disabled until controlled acceptance. Do not attach this collection to a retrieval preset before mandatory native authorization and revocation handling have been verified. Existing credential redaction for account entries is retained; file records retain their native stored text and metadata, excluding internal temporary names and preview storage fields. The provider does not load separate physical file bytes. Memora allows local content entries without a typed data row, even for types with a configured data table. Its successful load omits the `data` field in this case. Such entries retain their real native name, type, tags, allocation IDs and ACL metadata in the existing indexing flow, with an empty business payload. No business values or source rows are created. Malformed present data and native query failures remain errors. Later addition or removal of a typed data row is reconciled through the normal fingerprint and event/scan path. Native query failures abort or retry the inventory operation; no user ACL, job priority or source mutation is introduced by the inventory reader.

## Installation and existing installations

Stop the worker and back up the database and deployment configuration before replacing the old queue implementation. Install the matching MissionBay release and remove the retired files. Run the regular BASE3 database migration runner with a regenerated ClassMap. The shared schema is created and validated by `EmbeddingQueueMigrationProvider` in MissionBay. No XRM job creates or alters tables at runtime.

The reader payload replaces `user_grants` and `group_grants`; the old fields are neither emitted nor indexed by the new definition. For a new installation, create the collection using the updated XRM definition. For an already populated test collection, stop its worker and keep retrieval disabled while the existing complete inventory reconciles all content fingerprints with the new payload. The existing Qdrant service creates the declared payload indexes on upsert when `create_payload_indexes` is enabled; obsolete backend indexes are not automatically removed. For a clean index schema, use a new, empty test collection. Do not reset shared SQL tables or delete unrelated collections. Verify all old points have been replaced before enabling retrieval.

A legacy standalone XRM queue is incompatible with the shared schema. The migration rejects it without writing to either table. If the operator explicitly approves rebuilding derived embedding data from the native XRM entries, back up and drop **only** `base3_embedding_job` and `base3_embedding_seen` in the standalone XRM database before applying the new migration. Never do this to shared or ILIAS inventory tables. Do not drop the source entries, provider settings, presets, embedding cache or unrelated tables. The old vector collections are not modified or deleted by this change. Do not use them as the destination for a clean rebuild.

After installing the source definition, keep indexing disabled until the controlled initial import is authorized. Existing Memora entries and unrelated application operations are not changed.

## Resource catalogue

The XRM domain metadata parsers retain their existing priority and supported type-specific normalization. The `XrmPublicActiveVectorFilterAgentResource` uses the current `IRetrievalFilterProvider` contract with `public = 1` and `archive = 0`. Its existing resource ID and optional public/active selection are retained. It is not required for read authorization and is not automatically enabled. Without it, readable private and archived entries remain eligible.

## License

GNU GPL v3 or later. See `LICENSE`.

## Memora events and targeted refresh

`XrmEmbeddingEventRegistrationHookListener` subscribes to `MemoraEntryChangedEvent` once, after `bootstrap.migrated`. It forwards only native entry IDs to the shared scheduler. Native create/update/delete, assigned tags, direct user/group grants and relation changes use Memora's existing mutation owner. `XrmEntryContentProvider` implements `IEmbeddingContentLookup` through the existing `IMemoraInventoryReader::getInventoryEntry()` and shares unit construction with the complete scan. The shared queue rechecks the current selection and fingerprint. Removing the last included tag schedules a delete; tag/ACL changes in an included entry schedule updated payloads. The source inventory page size is 1,000 candidates and the vector batch size remains five. The generic migration `20261208004` adds refresh requests to the shared queue; there is no XRM-specific migration or worker. `XrmAiIndexingJob` and `xrmglobal` are not part of this integration and are unchanged.

A refresh is asynchronous. Native read failures retain the pending request, and the periodic scan reconciles missed notifications or writes outside the Memora lifecycle. The collection-owned native retrieval check below denies stale hits after rights withdrawal even before queue completion. Keep the new orchestrator disabled until controlled initial indexing is authorized, and keep retrieval unavailable to end users until live acceptance.

Local integration test from the XRM root: `php plugin/MissionBayXrm/test/Integration/EmbeddingRefreshSmoke.php`. It exercises the actual Memora lifecycle, event manager, listener, scheduler, XRM provider, tag criteria and inventory runner using native-query and queue-database doubles. It does not replace live MySQL/MariaDB and Qdrant tests.

## Mandatory native retrieval access

The XRM collection definition implements MissionBay's `IRetrievalCollectionReadAccess`. On every retrieval read, the prefilter uses `IMemoraRoleResolver::getCurrentUserIds()` and `getCurrentGroupIds()` from the existing trusted host identity, including Memora's public user and default group semantics. The structured condition is `users IN current native user IDs OR groups IN current native group IDs`, ANDed with all other query restrictions. Memora's existing native `base3 entry/admin` permission can omit that prefilter, as in Memora's own query extensions; it never omits the subsequent native decision. No additional permission, configuration profile or agent dock is needed.

All candidate chunks must pass `IAuthorizationService::decideMany()` for native `xrm entry/view` before being returned. The existing Memora authorization service resolves the numeric entry identity and native access. Invalid or missing entry IDs, invalid UUID syntax, mismatched collection keys, deleted entries, native denial and indeterminate decisions are omitted. Duplicate chunks share one native decision per batch. No authorization decision is retained between calls. Search, browse, context (including direct known point IDs and neighboring chunks) and technical point inspection all use the same Qdrant read path. The protected Points administration also retains its existing feature authorization. Source lookup failure denies candidates; failed identity resolution must not issue an unrestricted search. Indexing and deletion remain independent from the current interactive user. Reader ACL metadata is not sent to the agent context; the optional authorized technical inspector retains its raw payload view.

The native decision checks current read authorization, not the current content or tag version. Rights grants may be invisible until vector refresh, and tags reflect the indexed snapshot until reconciliation. A result page may be short after denial, while the existing browse cursor still allows continuation. Already delivered content cannot be recalled by a later read denial. Use the XRM schema and the current reader payload, not a generic schema or a legacy external collection.

Local retrieval integration test from the XRM root: `php plugin/MissionBayXrm/test/Integration/RetrievalReadAccessSmoke.php`. It uses the actual collection resolver, Qdrant read path, retrieval tool, Memora role resolver and native authorization adapter with HTTP, identity and native-query test doubles. Live MySQL/MariaDB and Qdrant verification, including rights revocation, remains part of controlled acceptance.

## Stable collection schema for flexible Memora types

The XRM collection schema declares only the generic retrieval fields and stable native entry metadata: `entry_uuid`, `entry_id`, `type_alias`, `public`, `archive`, `name`, `created`, `changed`, `tags`, `allocs`, `users`, and `groups`. The collection additionally indexes the derived `phonetic_phrase_v1` representation. Reader IDs and tags keep their existing exact filter indexes. The definition no longer declares or copies the hard-coded business-domain fields such as `task.done`, `contact.firstname`, or `project.projid`, nor the old standalone `mime` projection. Business content is processed by the existing structured parser and XRM chunker into searchable text. Adding an entry type or a field in Memora does not require a new collection definition or payload index. Existing type-specific parser resources are retained; they are not a mandatory schema catalogue. Exact structured retrieval filtering on arbitrary business fields is not part of this change; use the native XRM query path for structured business queries. Existing native read checks, redaction, tags and event/inventory reconciliation remain in force.

Existing physical indexes are not dropped automatically. The Collections row details show expected and actual schemas separately, including any previously created extra indexes. A confirmed empty test collection can be explicitly deleted and recreated through the existing collection administration if the operator wants to remove those indexes. Do not delete a populated collection merely to update its schema without an explicitly planned rebuild of the derived data. The multilingual retrieval upgrade below requires such a controlled rebuild. New upserts no longer write the removed business-domain payload fields.

## Native filter catalogues

The XRM filter criteria project only selectable nonempty type aliases and tag names from the existing Memora catalogues. Null, empty and whitespace-only names are not choices; named options are trimmed, deduplicated and sorted, consistent with the existing configuration and entry matching. Missing catalogue columns, unexpected value types and native query failures remain errors. This is only a projection for the existing configuration display; it never changes native catalogue records, stored filter settings or inventory eligibility. An actual local content entry without a valid type still fails the inventory read and reports its native ID rather than being silently skipped. The native reserved reference type is not a local content entry. A previously indexed entry moved away from the local XRM is withdrawn by the existing inventory reconciliation.

Local regression from the XRM root: `php plugin/MissionBayXrm/test/Integration/EmbeddingCatalogueBootstrapSmoke.php`. Exercises the actual JSON bootstrap, plugin registrations, ClassMap and native structure/tag services with catalogue and queue database fixtures, including empty names, malformed columns, source failure, unchanged authorization and recovery. It does not test the deployed database.

### Native type selection before inventory pagination

`XrmEntryContentProvider` uses `IEmbeddingSelectionAwareContentProvider` to intersect configured type criteria and pass the resulting aliases to the existing Memora inventory reader. Values within a criterion are ORed; separate criteria are ANDed. Type restrictions are applied by Memora before the 1,000-candidate page limit. Without a type criterion, all local content types remain eligible. Empty type selection admits none. The existing current-entry matching (including tag criteria), native ACL snapshot, fingerprint and deletion reconciliation remain authoritative. A continuing ID cursor from the previous unfiltered scan remains valid because both scans use the same ascending native ID order and content identity. The indexing batch remains five. The queue counter reports generated jobs, not total native matching entries; `scanned` counts enumerated candidates for the current page. Live database throughput is not established by the local integration test.

### Native allocations in retrieval

The provider uses `IEntityRelationService::getRelationIds()` directly. Each point contains `allocs`, a sorted unique list of positive native peer entry IDs, including connections to reference placeholders and entries outside the configured embedding selection. This replaces the previous UUID-only `ref_uuids` projection, which unnecessarily loaded and validated every connected entry. The own entry UUID remains the stable source locator; malformed content identity still fails with its numeric ID and hex length. Peer content is not fetched or added to embedding text. The local graph is traversable using the integer indexes `entry_id` and `allocs` with `eq` or `in`; IDs are scoped to the XRM represented by the collection. Every retrieved target still requires the existing native `entry/view` decision. Related entries not indexed in the collection cannot be returned by vector retrieval.

The existing Memora relation events and content fingerprint detect changes to the adjacency list, including removal of the last allocation. The ordinary full inventory scan replaces existing payloads with the new schema even if the source timestamps are unchanged. A scan that was already running may have passed some entries before deployment; the next complete scan from its start reconciles those too. Pending upserts fetch the current metadata. The configured Qdrant service creates the integer payload index during its existing collection initialization when payload-index creation is enabled. Old `ref_uuids` values disappear as points are replaced; the obsolete physical index is not automatically deleted. No native records, queue tables, cursor, or existing collection need to be reset. Do not use the former `ref_uuids` retrieval filter in new configurations.

## Multilingual and phonetic retrieval

The existing `xrmretrievalcollectiondefinition` specializes the generic MissionBay collection without replacing its resolver, indexing flow or `retrievalagenttool`. The configured embedding dimensions, native content IDs, tags, allocations, optional public/active restrictions and mandatory native read decisions remain unchanged. The two native reader arrays `users` and `groups` are the XRM counterpart to ILIAS reader-role metadata. Do not copy ILIAS role IDs or introduce a second authorization path.

| Representation | Purpose |
| --- | --- |
| `dense_text_v1` | Semantic retrieval with the configured dense model |
| `bm25_text_v1` | Language-neutral lexical BM25, sparse IDF |
| `phonetic_bm25_v1` | Phonetic BM25, sparse IDF |
| `text` | Multilingual full-text and ordered phrase matching |
| `phonetic_phrase_v1` | Ordered matching of namespaced phonetic tokens |

Both sparse channels use `qdrant/bm25`, multilingual tokenization, ASCII folding, no stemming and an empty stopwords object, matching the ILIAS collection settings. The existing `PhoneticTextMaterializer` uses the existing Cologne and Soundex encoders for every XRM chunk and every phonetic query; no authoritative XRM content-language metadata is assumed. The materializer retains its existing token exclusions (including short words, common stopwords, URLs and email addresses). Phonetic phrase matching uses the resulting ordered token stream, not character equality or a separate fuzzy-name algorithm. Empty phonetic representations are omitted by the existing indexing path. The phonetic phrase payload is internal and is not included in agent context.

The shared retrieval tool supports `semantic`, `lexical`, `phonetic`, `exact`, `hybrid`, and `auto`. The existing `phonetic` argument (`on`, `off`, `auto`) controls the phonetic channel; hybrid and auto use all three available channels when phonetic materialization is enabled and nonempty. The existing `phrases`, `required_terms` and `excluded_terms` arguments retain their semantics. In `phonetic` mode, `phrases` are materialized by the same encoders before matching. The `name` field is now a multilingual text index instead of a keyword index and exposes `text` and `phrase` operators, matching ILIAS title search. Use `entry_uuid` or `entry_id` for exact entry identity. No existing agent filter previously exposed `name`; review any deployment-specific direct backend use of the former keyword index.

Native `created` and `changed` timestamps from `XrmEntryContentProvider` are retained in the vector payload and projected to authorized context. They are the entry creation and last-change timestamps, not dates in arbitrary typed business fields. They use the existing native timestamp string convention (`YYYY-MM-DD HH:MM:SS`) without inventing a timezone conversion, and support datetime range filters (`gt`, `gte`, `lt`, `lte`). Confirm the native database and Qdrant datetime interpretation for the deployment. No new business field catalogue is introduced.

### Qdrant server requirement

**Qdrant >= 1.19.0 is required for the multilingual and phonetic XRM collection definition.** This is a server-side requirement for `xrmretrievalcollectiondefinition`, not a new global MissionBay requirement. Both `bm25_text_v1` and `phonetic_bm25_v1` use the following language-neutral `qdrant/bm25` inference options during indexing and retrieval:

```json
{
	"stemmer": {"type": "none"},
	"stopwords": {},
	"tokenizer": "multilingual",
	"ascii_folding": true
}
```

The explicit disabled stemmer and empty stopwords object are supported by the language-neutral BM25 configuration introduced in Qdrant 1.19.0. The earlier `language: "none"` option is deprecated as of that version. See the [Qdrant sparse vector search documentation, Language-neutral Text Processing](https://qdrant.tech/documentation/search/text-search/sparse-vector-search/). Keep the same inference options for indexing and querying; do not remove them or substitute an older configuration to bypass a server compatibility error.

Before enabling the embedding jobs, check the actual connected Qdrant server version (`GET /` on the Qdrant HTTP endpoint). Collection creation alone does not establish that the server accepts the BM25 inference options. An incompatible server can reject an upsert with HTTP 400, `Invalid BM25 config`, and a `StemmingAlgorithm` deserialization error. Upgrade the affected Qdrant deployment before resuming indexing. In the XRM deployment on 2026-12-14, the operator reported that indexing resumed after upgrading to Qdrant 1.20.3; complete indexing and retrieval acceptance were not yet verified.

For this version incompatibility alone, do not delete the collection or reset seen and inventory state again if the required collection schema is already present and the inference options remain unchanged. After the upgrade, inspect the existing embedding queue and retry affected failed upserts through its existing lifecycle. Verify successful upserts and lexical, phonetic and hybrid searches against the upgraded server before accepting the rebuild.

### Required controlled rebuild

The shared Qdrant store rejects an existing collection without the new sparse vector. Existing text indexes also need different tokenizer parameters. Use the existing Collections administration to delete and recreate the affected collection from the new definition. Do not retain an old collection in production or add a new schema resolver, migration path, or indexing job. Verify the Qdrant server requirement above before starting the rebuild and keep `create_payload_indexes` enabled in the configured vector store. PHP must provide `mbstring` for the shared phonetic materializer.

1. Stop `embeddingenqueuejob` and `embeddingworkerjob` and drain all in-flight invocations, including long-running worker processes. Temporarily disable the affected embedding orchestrator(s) so native mutation events do not enqueue refresh requests during maintenance. Stop the queue cleanup job too if enabled. Keep the affected retrieval collection unavailable to agents during the rebuild and acceptance checks.
2. Save the original source revision, collection configuration, Qdrant snapshot and the relevant SQL rows (job, seen and inventory state) for a consistent rollback. Install the patch. Ensure the affected collection still explicitly selects `xrmretrievalcollectiondefinition`; keep its logical key, backend name, embedding and vector presets unchanged.
3. Delete the affected Qdrant collection and recreate it through the existing Collections administration. Check that the actual schema has all three vector names, both sparse IDF modifiers, multilingual `text` and `name` phrase indexes, whitespace `phonetic_phrase_v1` phrase index, `created` and `changed` datetime indexes and the unchanged reader/identity/graph indexes. The point count must be zero. Do not restart the worker on an incompatible collection.
4. Reset the shared inventory and queue data for the exact orchestrator that owns this collection. Delete rows, not tables: migrations have already registered their schema. `base3_statestore` stores independent inventory scan state; merely emptying seen and job does not restart an active inventory from the beginning. Run the following in the XRM database after identifying the correct orchestrator ID in the existing embedding administration. Repeat for each rebuilt collection's orchestrator. `xrm` below is an example, not an assumed production ID. Do not run this for other orchestrators or delete unrelated state.

```sql
SET @orchestrator_id = 'xrm';
SET @prefix = CONCAT('missionbay.embedding.enqueue.', @orchestrator_id, '.');
SET @provider = CONCAT(@prefix, 'provider.xrmentrycontentprovider.xrm.entry.');

SELECT orchestrator_id, COUNT(*) AS jobs
FROM base3_embedding_job GROUP BY orchestrator_id;
SELECT orchestrator_id, COUNT(*) AS seen
FROM base3_embedding_seen GROUP BY orchestrator_id;

START TRANSACTION;
DELETE FROM base3_embedding_job WHERE orchestrator_id = @orchestrator_id;
DELETE FROM base3_embedding_seen WHERE orchestrator_id = @orchestrator_id;
DELETE FROM base3_statestore WHERE `key` IN (
	CONCAT(@prefix, 'requested_scan'),
	CONCAT(@prefix, 'completed_scan_request'),
	CONCAT(@prefix, 'scan_started_at'),
	CONCAT(@prefix, 'scan_request'),
	CONCAT(@prefix, 'scan_selection'),
	CONCAT(@prefix, 'completed_selection'),
	CONCAT(@prefix, 'last_run_at'),
	CONCAT(@provider, 'cursor'),
	CONCAT(@provider, 'scan_done')
);
COMMIT;
```

The SQL targets the current XRM provider and the exact global inventory keys from `EmbeddingInventoryRunner`, rather than a wildcard prefix that might match a different orchestrator ID. There is no need to reset the scheduler's round-robin marker, global worker state, settings, migration history or dense embedding cache. Existing dense embeddings for identical input may be reused safely; lexical and phonetic representations are produced for the new collection by the same indexing flow.

5. Re-enable the affected orchestrator(s) and the existing jobs after recreation and reset. The missing selection marker causes the next inventory invocation to start at the initial cursor (native ID 0), and empty seen/job records force fresh upsert work. The queue's current scan eligibility and existing batch sizes (1,000 inventory candidates, five indexing claims) remain in force. Do not change filters or introduce a second job. A stopped worker alone is not sufficient if another instance is still running the old code.
6. Observe the complete inventory and queue processing, including pending, running and error counts. Verify actual stored vectors and representative semantic, BM25, exact/phrase, phonetic and hybrid searches, required/excluded terms, name and date filters, allocations, browse and context. Verify native read denial and rights withdrawal for each retrieval mode before making the collection available again. Restore the cleanup job's previous setting if it was stopped.

Rollback before acceptance: stop and drain the affected jobs again, disable affected orchestrators and retrieval, restore the original complete MissionBayXrm revision (remove any files introduced by the patch), the original Qdrant snapshot and the matching scoped job/seen/inventory-state backup. Do not combine old code with a partially rebuilt collection or queue. Restart the old worker processes with the restored code and verify their original behavior. If native entries changed during maintenance, reconcile the restored snapshot through a complete scan of the existing source before exposing retrieval. Backup retention and deletion remain operator-controlled. These maintenance steps require the deployment's real database and Qdrant connection; local HTTP doubles do not prove live behavior or rollback.

Local regression: `php plugin/MissionBayXrm/test/Integration/RetrievalReadAccessSmoke.php`. The test exercises fresh collection creation requests, rejection of the old sparse schema, vector and payload upserts, explicit search modes, RRF, agent name/date filters, ACL conjunction and native decisions. With `mbstring` installed it additionally exercises the actual phonetic materializer and phonetic/automatic/hybrid tool calls. The provider unit test also checks native timestamp propagation. Live Qdrant matching/ranking and the SQL reset require controlled deployment verification.

## Direct native XRM read tool and Program Tool Loop

The three native XRM tool presets are automatically available in Agents > Component Presets:

| Fixed preset ID | Resource | Editable | Deletable |
| --- | --- | --- | --- |
| `xrm_read` | `xrmreadagenttool` | No | No |
| `xrm_write` | `xrmwriteagenttool` | No | No |
| `xrm_structure` | `xrmstructureagenttool` | No | No |

All three use the normal `IAgentComponentPresetDefinition` extension point and existing resource translation catalogs. The admin may open details or duplicate to a separate custom ID, but cannot alter or delete a fixed definition. Discovery creates no settings rows. Existing custom IDs and references stay intact, and no agent receives a new attachment or permission automatically. For a legacy custom record occupying one of these exact IDs, the existing repository requires the same type and enabled state as the fixed definition; otherwise it reports a conflict rather than silently changing the deployed behavior. Verify those IDs in the actual deployment before installation. No database migration or bootstrap setup is required.

`xrmreadagenttool` is a read-only agent resource that delegates all entry selections to the existing native Memora services. The ClassMap-discovered fixed preset `xrm_read` already supplies this resource with the `tool` capability and no docks or resource settings. Select it in the existing MissionBay configuration for an authorized agent; creating a preset first is no longer necessary. Keep the existing `retrievalagenttool` preset with its embedding and vector store docks. Use the existing `program-tool-loop` orchestrator profile for program execution. Do not configure another agent registry, executor or embedding flow. Module registration/classmap discovery and DI use the normal BASE3 mechanisms. Complete or cancel existing paused programs before deploying changed contracts; a new turn uses the new definitions.

| Function | Successful output (in addition to `ok: true`) |
| --- | --- |
| `xrm_help` | `functions` with input/output schemas, `guidance` |
| `xrm_catalog` | `area`, `items`, `total`, `limit`, `offset`, `has_more`, `next_offset` |
| `xrm_search` | Entry page: `items`, `total`, `limit`, `offset`, `has_more`, `next_offset` |
| `xrm_get` | Same entry page, selected by native IDs/UUIDs |
| `xrm_relations` | Same entry page, matching readable related entries |
| `xrm_count` | `total` (distinct readable entries before pagination) |
| `xrm_aggregate` | Group page `items` (`group`, `entry_count`, `value`), `operation`, `group_by`, pagination |
| `xrm_activity` | `entry_id`, `kind`, `items`, `limit`, `has_more` |
| `xrm_file` | `entry`, `encoding`, `content`, `bytes` |
| `xrm_user_data_get` | `entry_id`, `user_data` for the current native user |

All nine functions provide explicit program input/output schemas. Errors return `ok: false`, `error_code` and `error`; successful empty results remain distinguishable from failure. Entry pages always include `entry_id`, `entry_uuid` and `type` per item. The existing section-selection parameter `include` retains the full record shape: `name`, `archive`, `dellock`, `created`, `changed`, `etag`, `data`, `metadata`, `system_tags`, `access`, with unrequested sections set to null. Alternatively, `xrm_search`, `xrm_get` and `xrm_relations` accept `fields` for an exact compact projection. Do not combine `fields` and `include`. With `fields: []` only the three identity fields are returned. `fields: ["name", "data.country", "metadata.rating"]` additionally returns the name and objects with those selected keys; requested keys absent on a row are null. Whole `data`/`metadata` sections may also be selected, but not together with individual keys of that section. The output schemas distinguish required identity fields from optional projected fields. Dynamic data and metadata are objects or null; discover the permitted keys and their types in `xrm_catalog`. Read `xrm_help` (optionally with `function`) for the current machine-readable contracts and `xrm_catalog` for the installed types, fields, modules, scopes, system tag meanings, metadata keys, relation counts and separate tag entries. No installation-specific aliases are fixed in the implementation. For example, the supplied installation defines `dancephotographydancer` as contact plus its required system tags, and `dancephotographyshooting` as project plus its required system tags. These are sample module names, not built-in assumptions.

Search/count/aggregate share Memora's domain query grammar described in Memora's README. Page sizes are bounded (100), as are nested relations (three hops), expression depth and list sizes. Relation paths can be followed by multiple calls within a program; this is not an unlimited graph crawler. File metadata is the default; explicit text or base64 content is limited to 65,536 bytes. Access checks use the current native actor; the read tool intentionally does not limit results to the active UI profile. Archive defaults to all. Protected credential fields/keys and technical file paths are omitted; arbitrary free-text secrets are not automatically detected. No native writes are offered.

### Program example: retrieval to native relations and back

The program below was executed by the existing ToolProgramParser and ToolProgramInterpreter in the integration fixture. It locates initial chunks, follows their native XRM IDs to shooting entries in the current database, and restricts a second retrieval search to those native IDs. The actual configured module must exist in the installation. `entry_uuid` and `entry_uuids` may be used instead. `retrieval_ref` is only for chunk context. The same collection and installation must be used; current Memora results can differ from an asynchronously updated index. A successful empty native selection must not become an unfiltered retrieval request.

```javascript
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
```

A Memora-first program can use `xrm_search` with `query.modules`, `system_tags_all`, `where` and `related`, then pass `items.map(x => x.entry_id)` to a retrieval `entry_id`/`in` filter. Process additional pages explicitly using `next_offset`; a page is not the complete data set. `xrm_count` provides exact counts without downloading all entries. Retrieval and native calls both enforce their respective existing native read boundaries.

### Compact native program reads

For structured questions, prefer `query.modules`, `types`, exact system-tag and relation filters over a broad free-text search. Use `xrm_count` or `include_count:true` for the complete matching count; do not infer a total from a truncated page. Request only the fields needed for local computation. Both the technical call `status` and the domain `output.ok` must be checked before accessing `items`. The current tool name can be prefixed by the configured preset; use the discovered active name.

The existing parser now also supports `while (condition) { ... }`. This example is the locally tested three-page synthetic relation traversal (fixture source ID 1000, 295 readable addresses and one hidden address). Replace the ID and selection with the actual domain values. It collects the country codes without returning complete records. For distinct country counts, prefer the existing native aggregation when the relation criteria are expressible in one query.

```javascript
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
```

The fixture processes three native calls in one program, without changing VM limits. It compares a full 100-entry page containing long descriptions with the selected-country projection (644,691 versus 10,791 JSON bytes in the fixture). These are synthetic data sizes, not a production benchmark. Keep the existing instruction, state, cumulative processing and result limits. Release unneeded intermediate results and use native filtering/counting/aggregation rather than repeatedly iterating large objects. No vector index changes are needed.

### Deployment and verification

The original direct-read installation requires the Memora, DataHawk, MissionBay and MissionBayXrm changes together. The incremental compact-read/while/collation patch updates only Memora, MissionBay and MissionBayXrm; DataHawk is unchanged. Back up the exact files overwritten by the incremental patch before extraction. It introduces no new classes or files that need removal; rollback restores these complete files from that backup (not a pre-direct-read revision). Complete or cancel affected paused programs before changing the tool contracts; no settings, grants or source data should be deleted. The existing read resource preset remains valid.

For the original installation: No new tables, migrations, embedding jobs, queue/seen reset or collection recreation is required. The `archive` filter and projection use the already indexed native field. Existing jobs can continue using their established lifecycle after the deployment has been completed consistently. Back up the overwritten source files (including previous retrieval/Qdrant documentation updates) before installing. To roll back, first finish/cancel affected agent programs, detach the new read resource from configured agents, restore overwritten files from the exact pre-install revision and run `bash rollback-xrm-read-tool-new-files.sh` from the installation root to remove only added source/test/language files. Refresh the existing classmap if necessary. Do not delete native data or the vector index as part of this source rollback. Existing agent and retrieval configuration remains under the usual administration.

Local checks from XRM root:

```sh
php plugin/MissionBayXrm/test/Integration/XrmReadSmoke.php
php plugin/MissionBayXrm/test/Integration/RetrievalReadAccessSmoke.php
python3 plugin/Memora/test/Search/search_query_fixture.py
php plugin/Memora/test/Service/MemoraSearchIndexSmoke.php
```

The first integration test uses production Memora extensions and the DataHawk compiler against a synthetic SQLite fixture translating MySQL-specific functions, plus a mocked Qdrant transport and the actual program parser/interpreter. It checks query composition, dynamic catalog, metadata, native access, archive states, paths, count, grouping, files and bidirectional identity chaining. The second checks retrieval query construction and its output contracts. The updated native fixture also checks the previous `getEntries()` options and result shapes, inventory visibility, mixed projection schemas, and a 295-neighbor `while` program. The existing MissionBay `ProgramToolLoopTest` exercises loop control, cancellation, instruction limits and approval/resume. The native SQL regression `plugin/Memora/test/Search/SearchCollationRegression.sql` can be executed in a test MySQL/MariaDB session. The SQLite fixture verifies the generated SQL shape, not native collation semantics. These local checks do not establish native MySQL/MariaDB compatibility, Qdrant ranking, LLM program generation, staging/live performance or deployment-level revocation. Test representative data and authorization withdrawal on the real installation before enabling broad use.

## Guarded native XRM write tool

`xrmwriteagenttool` is a separate tool resource, in addition to the existing read resource. The fixed preset `xrm_write` already supplies capability `tool`, no docks and no extra resource settings. Select it through the existing MissionBay agent tool configuration. A configured namespace such as `xrm_write` exposes names such as `xrm_write__xrm_create`. Keep the existing `program-tool-loop` orchestrator and its approval handling. Discover actual configured names through the existing function search; do not introduce a new approval path or executor. The new read function `xrm_user_data_get` returns the current user's personal entry data for one readable entry, optionally selected by keys. It does not expose another user's data.

| Write function | Purpose |
| --- | --- |
| `xrm_write_help` | Read-only help, function contracts and writable native fields by type or module |
| `xrm_create` | Create one entry of an existing type/module, with known tags, metadata and connections |
| `xrm_update` | Update typed fields, name, existing module classification, tags, metadata, connections, archive state and delete lock |
| `xrm_delete` | Permanently delete one native entry (file entries include native file deletion) |
| `xrm_comment_add` | Add a comment or reply as the current native actor |
| `xrm_comment_update` | Update a comment belonging to an editable entry |
| `xrm_comment_delete` | Delete a comment without replies |
| `xrm_file_create` | Create a native file and entry from text or strict base64 |
| `xrm_file_replace` | Replace file content and optionally name, filename or description |
| `xrm_user_data_update` | Set/remove the current user's personal entry data |
| `xrm_entry_grant_set` | Set/revoke one direct native user/group grant using existing native administration |

All ten mutation functions declare `mutation`, `requiresApproval`, and `commitGuardRequired`. Their successful output contains `ok`, `operation`, `outcome` and `entry` (`entry_id`, `entry_uuid`, `type`, `name`); comment operations additionally return `comment_id`. Outcomes are `created`, `updated`, `unchanged` or `deleted`, depending on the operation. Invalid requests, denial, stale approval and execution failures use the established tool/guard error status, not a fabricated successful output. Check both `status` and `output.ok`. Do not retry an uncertain commit blindly. The current native actor and approved change are checked again inside the native transaction, against the concrete native state captured in the existing commit snapshot. There is no new persistent revision or approval store. ETag handling is unchanged.

Use the existing read catalog to identify registered modules, structural tags and types. The existing native module resolver adds required tags. `xrm_update.changes` supports `data.set`/`unset`, `system_tags.add`/`remove` or `replace`, `metadata.set`/`remove` or `replace`, and `relations.add`/`remove` or `replace`; `modules` adds required structural tags and does not change module definitions. Omitted areas remain unchanged. Remove actual tags explicitly and review the resulting module memberships. Unknown structural tags are rejected; entry type `tag` remains an ordinary native content type. Replacement of relations is rejected if the full existing set cannot be inspected under native rights. No arbitrary credentials, server paths, identity fields, schema changes, group administration or structure editing are offered. `dellock:true` activates the existing native edit/delete lock; the tool cannot bypass that lock to remove it. Direct grants require native administration rights; the last owner cannot be removed. Comments require native entry edit permission; reply parents must be in the same entry and cannot be deleted before their replies. File data must be nonempty and at most 65,536 decoded bytes. Replacement invalidates the previous inline text/preview. File rollback covers ordinary exceptions, not process crashes or uncertain commits.

Example with the existing configured tool namespace (adapt to discovered names). Each mutation requires its own existing approval; no program-wide database transaction is implied:

```javascript
let c = tools.xrm_write__xrm_create({type:"project",name:"Fixture project"});
if (c.status !== "success" || !c.output.ok) { return null; }
let id = c.output.entry.entry_id;
let u = tools.xrm_write__xrm_update({entry_id:id,changes:{archive:true}});
if (u.status !== "success" || !u.output.ok) { return null; }
return id;
```

This sequence was executed with the actual program parser/interpreter and configured mutation guard in the local fixture. Approvals were simulated through the existing guard, not a live approval UI. A refused later call does not roll back earlier committed calls. Each approved write delegates to Memora; post-commit entry-change events remain the source of the existing embedding refresh and index maintenance. Do not reset the embedding queue, Seen state or Qdrant collection. Live embedding reconciliation is not part of this fixture.

### Write patch deployment and rollback

Install the complete DataHawk, Memora and MissionBayXrm patch together, on the accepted native-read/optimization baseline. Complete or cancel affected paused programs, briefly stop affected workers and prevent concurrent requests during file replacement. Back up the existing three plugin directories before extraction, including local changes. Refresh the classmap by the existing mechanism if required. No database migration or trigger is included. Do not enable the resource on an agent until the real native writes, denied permissions, approval/resume, conflict handling and representative consuming applications have been checked. The optional rollback script `rollback-xrm-write.sh BACKUP_ROOT` restores only files changed by this patch from a pre-install backup with `plugin/DataHawk`, `plugin/Memora`, `plugin/MissionBayXrm`, and removes newly added files if they did not exist in that backup. Stop affected programs/workers and detach the write preset before rollback. It does not reverse committed user changes, remove native records, or delete embeddings. Rollback is a source rollback to the actual backup, not a database undo operation.

Local verification from the installation root:

```sh
php plugin/MissionBayXrm/test/Integration/XrmWriteSmoke.php
php plugin/MissionBayXrm/test/Integration/XrmReadSmoke.php
php plugin/MissionBayXrm/test/Integration/RetrievalReadAccessSmoke.php
```

The write fixture includes native CRUD, relation and tag changes, comments, personal data, grants, file writes, ordinary rollback, denial, changed-state rejection, and execution through the actual commit guard. The SQLite fixture translates MySQL-specific SQL; `FOR UPDATE` is compiled and recorded but SQLite does not exercise MySQL row locks. The production database schema, concurrency/isolation, storage failure recovery, configured approval UI, live event consumers and operational revocation remain deployment checks. No change to MissionBay, AssistantFoundation, AssistantRuntime, ETag management, structure tools or pseudonymization is included.

## Native XRM structure resource

`xrmstructureagenttool` is the optional `XrmStructureAgentTool` resource for the existing configured tool mechanism. The fixed preset `xrm_structure` already supplies capability `tool`, an empty resource configuration and no docks; the optional attachment namespace `xrm_structure` is configured through the existing tool mechanism. Attach it separately from `xrmreadagenttool`, `xrmwriteagenttool` and retrieval. The existing native `base3` `system/admin` authorization decision and verified user identity are required for all sixteen functions, including diagnosis and impact. No new administrator role, grant scheme or tool orchestrator is needed. The existing catalogue search/selection, Program Tool Loop, approval, resume and mutation commit guard are reused. Existing user and credential operation permissions for legacy structure microservices are not altered.

| Function | Native behavior |
| --- | --- |
| `xrm_structure_help` | Functions, native language IDs, prepared type schema candidates; optional `function` retrieves one detailed contract. |
| `xrm_structure_check` | Bounded diagnostic findings (`area`, `scope`, `include_overlap`, `limit`, `offset`). |
| `xrm_structure_impact` | Exact one-operation preview with `operation` and `arguments`; no write. |
| `xrm_scope_create` | `scope`, `description`, optional `modules`, `system_tags`. |
| `xrm_scope_update` | `scope`, `changes` containing description and module/tag deltas. |
| `xrm_scope_delete` | Remove the scope definition and its assignments. |
| `xrm_module_create` | `module`, existing `type`, `description`, `system_tags_all`, optional `single`, `scopes`. |
| `xrm_module_update` | `module`, `changes` containing type, description, single and required-tag/scope deltas. |
| `xrm_module_delete` | Remove the module definition and assignments, not entry contents. |
| `xrm_system_tag_create` | `tag`, `description`, optional `scopes`; no module requirement or actual entry tag is added. |
| `xrm_system_tag_update` | `tag`, `changes` containing description and scope deltas. Existing usage-only tags may be described. |
| `xrm_system_tag_delete` | Remove unused tag definition and scope assignments; reject entry or module usage. |
| `xrm_type_create` | `type`, `dbtable`, `primary` (id); matching installed, empty native payload and registered schema only. |
| `xrm_type_update` | `type`, `changes` containing the corrected `dbtable`/`primary`, only for unused mappings. |
| `xrm_type_describe` | `type`, `descriptions` with native `lang_id`, `name`, `description`, optional `remove_lang_ids`. |
| `xrm_type_delete` | Deregister unused type, never drop payload table. |

Use the existing Read Tool `xrm_catalog` to discover current native names and definitions. Assignment deltas accept `add` and/or `remove`, or explicit `replace`. Omitted values remain untouched. Lists are bounded to 100 input identifiers/descriptions; no automatic renames, schema file changes, arbitrary SQL, DDL, new metadata/relationship models, credential or role changes. The type preparation probe verifies registered columns and empty table, not full physical DDL compatibility. Native prepared schemas must be installed through the existing development and migration process.

A module matches its native type and every required system tag. Additional entry status tags are permitted. For example, a shooting can have exactly its two existing module requirements plus independent editing or delivery status tags; do not make those additional tags mandatory unless specifically requested. To define a new status tag, call `xrm_system_tag_create`, optionally assign it to the relevant scope, then use the existing `xrm_update` for actual entries. To describe an existing tag without a description, use `xrm_system_tag_update`. No installation-specific tags or modules are hardcoded.

All thirteen mutations are guarded. Reviews show the concrete before/after definition and aggregate impact, including native usage and dependency blockers. The native commit rechecks authority, exact approved state and membership fingerprint in the existing transaction. A successful result contains `ok`, `operation`, `kind`, `identifier`, `outcome`, `definition` (null on deletion) and `impact`. Diagnostic and impact output schemas are explicit. Administrative counts include private/archived records but do not disclose their identities or content, and do not grant ordinary entry-read access. Usage-only tag findings count names without revealing hidden-only names. External application dependencies cannot be completely discovered, so check existing external consumers before deleting or changing classification. Module overlap analysis is optional and can be costly. The `single` flag retains existing semantics, without a new count restriction.

Example of dependent structure and entry operations in the existing Program Tool Loop (use unused names in an isolated test installation; each mutation has its own existing approval):

```javascript
let s = tools.xrm_structure__xrm_scope_create({scope:"fixture_scope",description:"Test scope"});
if (s.status !== "success" || !s.output.ok) { return null; }
let t = tools.xrm_structure__xrm_system_tag_create({tag:"fixture_tag",description:"Test classification",scopes:[s.output.identifier]});
if (t.status !== "success" || !t.output.ok) { return null; }
let m = tools.xrm_structure__xrm_module_create({module:"fixture_module",type:"project",description:"Test project",system_tags_all:[t.output.identifier],scopes:[s.output.identifier]});
if (m.status !== "success" || !m.output.ok) { return null; }
let e = tools.xrm_write__xrm_create({module:m.output.identifier,name:"Test entry"});
if (e.status !== "success" || !e.output.ok) { return null; }
return e.output.entry.entry_id;
```

Prepare each dependent operation only after its predecessor commits. Program execution is not one database transaction; earlier commits remain if later approval is refused. No new MissionBay runtime, embedding scheduler, vector collection or migration is introduced. Structure changes alone do not modify indexed entry content; existing actual entry changes retain the existing asynchronous refresh path.

### Structure patch acceptance and deployment

This patch is based on the supplied XRM source plus the accepted retrieval, read, optimization and write patches, not a live Git checkout. Install all affected DataHawk, Memora and MissionBayXrm files together in a backed-up test/staging installation. Stop affected programs, workers and concurrent requests during source replacement; refresh the existing classmap if needed. No SQL DDL, trigger, ETag change or reindex is needed. The added schema file describes the existing `syslang` table. Keep the optional structure resource detached until checks pass. Use the existing native administrator account and only synthetic test definitions/entries for the initial approval and conflict tests.

```sh
php plugin/MissionBayXrm/test/Integration/XrmStructureSmoke.php
php plugin/MissionBayXrm/test/Integration/XrmWriteSmoke.php
php plugin/MissionBayXrm/test/Integration/XrmReadSmoke.php
php plugin/MissionBayXrm/test/Integration/RetrievalReadAccessSmoke.php
```

The local shared SQL fixture compiles and executes the real native query/service path and uses the existing configured tools, guard, and interpreter. SQLite substitutes for the database and does not enforce MySQL/InnoDB locking or production collations. The DI test uses actual Memora plugin wiring and the existing eager authorization multiplexer with a controlled native decision. The existing microservice forwarding methods are exercised directly, not the live HMAC transport. The local test does not establish live approval UI behavior, production schema constraints, actual actor revocation through the host, or concurrent capacity.

Before enabling on the production agent, verify on a native InnoDB staging copy:

1. Confirm existing definitions and consumers, including the language table, actual table constraints, and whether direct Core `IXrm`/SQL writers are still used. Those writers do not participate in the Memora transaction boundary; do not enable concurrent structure mutations with them without an agreed native integration. No change to those legacy paths is included.
2. Compare representative simultaneous ordinary create/update/delete requests against the accepted baseline, including legacy authorized Memora microservices. While independent writes are active, perform impact and structure commits and observe completion, lock waits, deadlocks, throughput and latency. Verify native locking queries participate in the same InnoDB transaction and no native work becomes partially committed. Large catalogue impact scans take exclusive locks briefly and can block writers; actual acceptable contention is a deployment decision.
3. Prepare a module change, then change its existing tags or matching entries in another authorized request before confirmation; including a swap with unchanged counts. Verify old approval fails, native data is unchanged by the rejected operation, and a fresh approval works. Also prepare entry creation, change the module requirements, then confirm the old creation and verify rejection. Exercise simultaneous native writer and structure mutation with real independent connections, both orderings. Repeat permission revocation before commit. Verify entry reads do not gain additional access.
4. Exercise scope, module, tag and prepared type operations, independent status tags, full rollback on failed assignments and the actual approval UI. Check ordinary native and remote clients on the new source. If tests fail, restore the accepted source backup; do not add fallback lock or authorization paths.

Use `sh rollback-xrm-structure.sh BACKUP_ROOT` from the XRM root for source rollback after detaching the preset and stopping affected programs/workers. The backup must contain the three plugin directories as `plugin/DataHawk`, `plugin/Memora`, `plugin/MissionBayXrm`. The script validates all replaced-file backups before restoring, restores new paths that already existed in the actual backup, and removes only paths introduced by this patch if absent in the backup. It does not undo committed structure or entry changes, remove native records, or erase embeddings. An actual source and runtime rollback on the deployed installation still requires verification.

The three fixed XRM component preset definitions extend `AbstractFixedSettingsDefinition`, retaining default availability. Final project composition can override them by exact definition name without changing XRM resource implementations or rights.


## Memora 5.1.3 allocation delta regression

The existing integration fixtures instantiate the native allocation update
extension with its existing Memora query service. The write smoke uses a
synthetic reverse-oriented allocation to verify idempotent native addition,
retention of allocation IDs, canonical insertion of missing relationships,
both-orientation removal, read failure, transaction rollback and view-only
denial. It uses the actual Memora/DataHawk query path over a synthetic SQLite
database. No agent tool, approval, embedding or runtime protocol changes.
Run from the XRM application root:

```sh
php plugin/MissionBayXrm/test/Integration/XrmWriteSmoke.php
php plugin/MissionBayXrm/test/Integration/XrmStructureSmoke.php
php plugin/MissionBayXrm/test/Integration/EmbeddingRefreshSmoke.php
```

Actual InnoDB concurrency and Oldservice coexistence require verification
on a disposable native database; SQLite strips locking clauses.

## ResourceFoundation 5.1.0 page regression

The existing native SQL fixture now also tests the generic bounded entity
page contract using `NativeEntryPageSmoke.php`, including a duplicate
undirected relationship, native language labels, archive and profile
selection, phonetic search, permission withdrawal, 295 visible peers
over three pages, and count/data failure. The read-access double explicitly
rejects unexpected page calls. There is no change to agent tools,
embeddings or their native authorization.

```sh
php plugin/MissionBayXrm/test/Integration/NativeEntryPageSmoke.php
php plugin/MissionBayXrm/test/Integration/XrmReadSmoke.php
php plugin/MissionBayXrm/test/Integration/RetrievalReadAccessSmoke.php
```

## Native activity read authorization regression (5.0.3)

The native write smoke now exercises MemoraActivityService directly,
independently of the agent tool's existing checks. It confirms existing
logs and comments are available to the owner and an explicitly granted
visitor, denies an unrelated user and the same visitor after revocation,
verifies denied reads do not access the activity tables, and confirms the
owner's reads still succeed. All earlier native write, file rollback,
comment and permission tests remain active. The synthetic grant changes
are fixture-only; no production authorization behavior is changed here.

## Native activity author regression (5.0.4)

The native write smoke extends the synthetic activity fixtures to verify
the optional author name, preservation of rows with missing authors,
unchanged default fields, reverse order, limit, parent filtering and denied
name reads after permission withdrawal. Native write and delete assertions
remain active. The fixture removes its added synthetic activity rows.

## Bounded native activity summary regression (5.0.5)

`test/Integration/XrmWriteSmoke.php` keeps the existing native regression
fixture and adds checks of the bounded activity summary contract. With
synthetic SQLite history the actual DataHawk compiler selects the earliest
creation and latest non-read with deterministic ties and missing names,
then counts comments and replies. The test verifies two limited queries
plus one count, permission denial/withdrawal, owner/visitor equivalence,
failed queries, absent logs and changed counts after deletion. Existing
native read and write behavior is retained. The test does not connect to
production data or introduce an agent tool or new service.

## Backend-independent composition

MissionBayXrm depends on ResourceFoundation, not Memora. The read, guarded
write and structure tools consume exactly the existing promoted capability
contracts. Their names, input/output schemas, mutation approval, transaction
and authorization paths stay unchanged. Fixed presets retain their identity
and settings; tools expose no callable operations if required capabilities
are not bound. Missing local inventory cannot be mistaken for an empty
inventory or authorize a sweep. Retrieval requires the actual native reader
identity and per-entry authorization, including for administrators.

XRM installs Memora and binds the shared capabilities through its existing
composition. A remote consumer such as Contourz must not install Memora or
run a second XRM inventory. The publication proxy is not a personal
actor-scoped data service. This refactoring does not turn its existing
technical credential into user authority, expose inventory or issue user
tokens. A remote actor-authenticated service binding is required before
personal XRM tool calls can be enabled on that consumer. Guarded callback
transactions remain at the native backend; they cannot be executed remotely
by serializing a callback. Existing external MCP/KeyHarbor integrations are
not modified.
