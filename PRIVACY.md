# MissionBayXrm privacy and data processing

This document describes source behavior, not a legal privacy notice.

The server-internal Memora inventory reads all local content entries, including private and archived entries. Native reference placeholders are not indexed as content; their native numeric IDs may be retained in allocation metadata. Previously indexed content that is moved away from the local XRM is withdrawn through the existing reconciliation. The existing interactive access checks are unchanged. The shared orchestrator's configured criteria determine which entries enter the embedding pipeline. Native UUID, numeric ID, type, title, structured entry data, tags, native allocation IDs, archive status, and direct native user/group grants are processed. The reader arrays `users` and `groups` preserve only the native numeric IDs having direct read permission, not edit modes. Public user 1 with an owner-only grant is excluded. The `public` flag indicates a public visitor or moderator grant; it is not an authorization decision. Reader IDs are indexed as metadata, not included in the text sent to the embedding model or exposed as agent-controlled filter fields. Tags are carried in chunk text and filterable vector payloads. The native tag catalogue is used for optional inclusion/exclusion criteria; removing a tag can withdraw an entry from indexing. Native account credential redaction (description and data0 through data4) applies before fingerprinting and parsing. File records retain native stored text and metadata, excluding temporary storage names and preview storage fields. Separate physical file bytes are not loaded. A successful native lookup may return a local entry without typed business data. The existing indexing flow processes the available native name, type, tags, allocation IDs and ACL metadata with no business fields in that case. Failed reads are not interpreted as missing business data. No new source records, recipients or retention intervals are introduced.

When explicitly activated, the configured embedding and vector providers receive selected content and vector payload metadata respectively, including potentially sensitive personal or business data. Configure lawful scope, approved providers, access restrictions, retention, and deletion before activation. The queue and inventory use the existing MissionBay schema; no extra storage or external recipient is configured automatically. The complete scan detects exclusions, ACL changes and missing entries and schedules updates/deletions. It does not modify native entries. The Memora event listener now schedules identity-only refresh requests via the existing MissionBay queue for entry changes, including tag/ACL changes and deletion. It sends no entry data to external providers itself. Successful requests are removed; failed requests remain pending, with native IDs and technical diagnostics protected by existing queue administration. A disabled scope receives the existing scan marker. Notifications are post-commit and the queue is asynchronous. The protected XRM schema now independently enforces native read access at retrieval time. Keep the new XRM orchestrator disabled until controlled initial indexing is authorized; do not expose its collection through a retrieval agent until live authorization and revocation are verified. The previous external collections and backups are not removed automatically.

The internal reader is not a user-facing query or permission grant. The normal Memora query and grant-administration methods retain their actor-dependent authorization checks. Failed reads must not produce empty inventory results. See the MissionBay and Memora privacy documents for existing queue, cache, logging and retention responsibilities. Operator-managed access, provider agreements, backups and log protection remain deployment responsibilities.

### Current native read decisions

The configured vector backend receives the current trusted native user and group IDs as query-filter values, with the existing Memora public user and default group semantics. These are personal data where they identify a person. The existing native entry-admin permission may omit the query prefilter, but never the native read decision. The bounded candidate batch is checked through `IAuthorizationService::decideMany()` and the existing Memora authorization adapter. This reads native entry access in the host; no new external authorization recipient or persisted ACL store is introduced. Only explicitly allowed entries are returned, including in context and authorized technical point inspection. The latter can expose raw reader metadata and retains its existing administrative protection. Normal agent context does not expose reader arrays. Source or identity failures must not permit unverified reads.

The check prevents retrieval of a stale vector hit when current native read access is denied at the decision point. It does not guarantee immediate physical deletion, reflect every newly granted permission before reindexing, or verify that indexed tag values and content are current. It cannot recall content already returned, logged or transferred to an existing agent, chat provider, history or backup. Existing retention and deletion duties therefore remain. The new behavior has local integration coverage with test doubles, not live deployment verification.

The collection definition no longer stores separate normalized business-domain payload fields or the old standalone MIME projection. Eligible native business data continues through the existing redaction and structured text chunking path to the configured embedding and vector providers. Stable native metadata, including reader IDs and tags, remains in the protected index. This reduces redundant field copies in new vector payloads; it does not retroactively erase prior payloads, physical payload indexes, provider records or backups. Existing native read authorization, event scheduling and operator-controlled deletion remain unchanged.

The protected orchestrator administration projects only nonempty native type aliases and tag names as selectable filter values. It does not change or remove native records, alter configured filters, or extend access to entry content. Failed native catalogue reads remain errors. No additional persistence, external recipient, or personal-data fields are introduced by the catalogue projection.

### Bounded initial inventory and indexing

The XRM source reads up to 1,000 native entries per existing inventory invocation. Already reconciled current upserts can be processed while the first or changed selection is incomplete, using the shared queue and its existing scan and version markers. This changes processing timing and the bounded batch size, not the data fields, recipients, authorization, retention or deletion rules. Native retrieval authorization and the existing pending-refresh exclusion remain in force.

The existing native type selection is applied before the inventory page limit, so excluded type entries no longer require individual inventory lookups. The same native access metadata, tag filters, redaction and retrieval authorization are retained. No additional data store, processor, recipient or retention interval is introduced.

### Native allocation metadata

The indexed `allocs` list replaces the UUID-only `ref_uuids` projection with native local peer IDs read from the existing Memora relation service. Peer identifiers can themselves reveal relationships, including links to entries that are not indexed or are not readable by the querying user. As with Memora's native allocation projection, they describe the readable origin entry; they do not grant read access to linked entries. Agent context may contain this list for graph traversal. No peer names, bodies or ACLs are loaded as part of this projection or sent to the embedding model. The configured vector backend receives the IDs as filterable metadata. Retrieval of any linked content remains subject to native entry authorization. Allocation changes are reconciled via existing events and inventory scans; old vector payloads are replaced asynchronously. Old physical indexes, backups and already returned relation metadata are not erased automatically. There are no new data stores, recipients or retention intervals.

### Multilingual and phonetic retrieval

The existing MissionBay indexing node derives additional phonetic tokens from the already selected and redacted chunk text using the existing Cologne and Soundex encoders. Qdrant receives a phonetic BM25 inference document and the ordered `phonetic_phrase_v1` payload, in addition to the existing lexical and dense representations. The lexical and phonetic inference options and the text and name payload indexes are aligned with the ILIAS search configuration. The vector backend also receives the existing native `created` and `changed` entry timestamps as filterable metadata; authorized agent context may include those timestamps. No additional native source is queried, and no new provider, transport or credential is configured. The existing dense embedding text and recipient are unchanged. Phonetic codes are derived from personal and business content, including names, and remain personal data where linkable; they are not anonymization. Raw phonetic phrase tokens and native reader arrays are not projected into normal agent context. Search requests may transmit phonetic query tokens, name conditions and timestamp ranges to the existing configured vector backend. No new query history or logging path is added.

Every search channel remains subject to the existing native user/group prefilter and current native `entry/view` decision. Neither phonetic matching nor the new name/date filters confer read access. Stored representations share the existing point identity, deletion, replacement, event refresh and periodic reconciliation lifecycle. The authorized maintenance rebuild deletes the affected derived Qdrant collection and only the corresponding shared queue, seen and inventory-state records; native content, grants and migration history remain unchanged. The operator must stop concurrent writes to the derived index during reset, protect any snapshots and SQL backups as sensitive data, and define their retention and deletion. The rebuild does not erase provider-side records, external backups, previous responses or histories. No separate retention period or recipient is introduced. Live Qdrant behavior, revocation, provider processing terms and backup/restore remain deployment verification tasks.

## Live Memora read resource

The optional `xrmreadagenttool` returns currently readable native XRM identities, content, structural tags, metadata, relationships, catalog descriptions, aggregate values, comment/activity data and explicitly requested bounded file content. These may contain personal data, business information and author identifiers. Native authorization applies to each read and relation hop; no inventory identity is used. Known credential fields/keys and technical file paths are omitted, but unrecognized secrets in arbitrary metadata or free text are not guaranteed to be detected. The existing configured agent/model recipient may receive tool results, and the established MissionBay history/event/program mechanisms may retain them according to their deployment configuration. A program may transfer native IDs to the already configured Qdrant recipient in a filtered search. No new recipient, data store, indexing pass or retention interval is configured by this resource. The operator must verify purpose, provider terms, access revocation, histories/logging, retention, deletion and any transfers before enabling it. Later deletion or rights withdrawal in XRM does not automatically erase previously delivered results or provider-side records. No write operation or change to native grants is offered.

The optional exact `fields` projection of native search, get and relation pages reduces the content/metadata transferred through the existing tool result and program paths. Native identity remains present. Requested values may still be sensitive or identify people. The projection is not pseudonymization and does not erase previously recorded tool outputs, provider records or conversation history. It introduces no additional processing recipient, store or retention interval and does not change native access checks.

## Guarded native write resource

The optional write tool processes proposed and confirmed native XRM data, structural tag assignments, relation identities, metadata, comments, current actor identity, file content, personal entry data and individual entry grants. The existing MissionBay tool input, review, commit snapshot, approval, execution and program/history paths may retain these values according to the existing deployment configuration; the configured agent/model may receive the proposed values or compact results. Preview values use the existing protected-field rules, but unknown sensitive data in free text or arbitrary values may still be included. This is not pseudonymization. The existing authorization service governs native mutations and the existing approval system must authorize the concrete change. No new persistent approval store, processor, credential, recipient or retention interval is introduced. File writes use the existing native storage; ordinary rollback can temporarily retain prior file bytes in process memory. The tool does not guarantee erasure of prior histories, provider records or backups. The operator must verify retention, deletion, provider terms, access revocation and approval use. The added personal-data read function returns only the current authenticated native user's values for a readable entry. Native entry-change notifications continue to schedule existing asynchronous derived-index maintenance; no direct write to Qdrant is made by this resource.

## Native structure administration resource

The optional structure resource requires the existing native administrative authorization and current verified actor. It processes proposed and confirmed native scope, module, type and structural tag definitions, descriptions, assignments, native language IDs and aggregate membership/dependency counts. Administrative impact can include private and archived entries in aggregate, but never returns their entry IDs, payloads or ACLs. The ordinary Read Tool retains its independent native content checks. Identifiers, descriptions and aggregates may still contain or disclose personal and business information. The existing MissionBay action review, snapshot, approval, program, tool logging and history paths may retain these values and actor identifiers; configured model recipients may receive tool arguments and results under the existing deployment configuration. The fingerprint binds native state but is not a persisted revision or anonymization. No separate approval store, ontology, new external processor, recipient, credential, retention interval or vector index is introduced. Existing deletion/retention, purpose, backups, provider terms, access revocation and prior result disclosure remain operator responsibilities. The optional structure resource does not change physical schemas, entry contents, or the embedding recipient. Native concurrency and actual deployed access/approval behavior must be verified before activation.

## Permanent native tool presets

The installed `xrm_read`, `xrm_write` and `xrm_structure` definitions contain resource identity, translated descriptions, capability declarations and empty resource/dock settings. They are read from source through MissionBay's existing repository. Discovery does not create stored settings or attach the tools to agents. No native grants, consent, action approvals or model recipients change; the native read, write and structure checks described above still apply. Existing custom preset records and references are preserved. No new processing purpose, storage, recipient, credential, transfer or retention interval is introduced. Actual deployed settings, agent selection, native permissions, approval behavior and retained historical data must be verified by the operator.

Fixed XRM preset composition controls effective availability only. Excluded presets are not materialized through their definition; their saved settings are not deleted. Existing XRM native access checks, resource processing, storage and recipients remain unchanged.


## Native allocation regression fixtures (5.0.1)

The integration fixtures exercise the Memora 5.1.3 allocation delta using
synthetic entries, identities and relations. They do not connect to the
production database or to the model/vector provider. No new production
processing, grants, recipient, transfer, storage, or retention is
introduced by the fixture change.

## Native page regression (5.0.2)

The page smoke uses only synthetic entries, native groups, test-language
descriptions and test search codes in the existing SQL fixture. It
verifies the exclusion of hidden peers and the removal of withdrawn
peers from the total. No agent data, external recipient, runtime
processing, real identities, storage or retention behavior is changed.

## Native activity read authorization smoke (5.0.3)

The additional fixture uses in-memory synthetic activity records and
synthetic user/grant changes to check the native activity read boundary,
including withdrawal. It does not read or modify deployment accounts,
logs, comments, grants or personal information. No new production
processing, recipient, storage or retention behavior is introduced by
these tests.

## Native activity author regression fixture

The regression uses a synthetic stored author name and a synthetic missing
author in the isolated in-memory test database. It does not retrieve real
account names or create a production endpoint, store, recipient or
retention rule. The existing native authorization and write checks remain
part of the regression.

## Bounded native activity summary regression (5.0.5)

The smoke extends the existing isolated synthetic database fixture only.
It uses fictional history, comment counts, names and grant changes to
verify the native read boundary and summary query semantics. No real
account or content is accessed, no production data, service, tool,
recipient, retention or deletion policy is changed.

## Backend-independent consumer

No transfer, additional data store, additional indexing, or credential
issuance is added. Native XRM remains the source of truth for entry data,
permissions and vectors. A consumer lacking the actor-scoped capability
receives no personal tool operations. An existing publication credential
does not authorize an arbitrary user identity, and internal inventory and
ACL snapshots are not remotely exposed. The existing native retrieval
authorization checks and guarded mutation transaction are preserved.
