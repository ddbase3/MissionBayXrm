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

namespace Base3\MissionBayXrm\Resource;

use Base3\AssistantFoundation\Api\IAgentContext;
use Base3\AssistantFoundation\Dto\AgentAction;
use Base3\AssistantFoundation\Dto\AgentActionReview;
use Base3\AssistantFoundation\Dto\AgentMutationCommitDecision;
use Base3\AssistantFoundation\Dto\AgentMutationCommitSnapshot;
use Base3\CoreFoundation\Api\IOutputSchemaProvider;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationAdministrationService;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Authorization\Dto\ResourceReference;
use Base3\CoreFoundation\Authorization\Dto\SubjectReference;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\ResourceFoundation\Api\IEntityTransactionalWriteService;
use Base3\ResourceFoundation\Api\IEntitySystemTagCatalog;
use Base3\ResourceFoundation\Model\EntityFieldPolicy;
use Base3\MissionBay\Api\IAgentMutationGuardedTool;
use Base3\MissionBay\Api\IAgentTool;
use Base3\MissionBay\Audit\AgentToolAuditContext;
use Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator;
use Base3\MissionBay\Resource\AbstractAgentResource;
use Base3\ResourceFoundation\Api\IEntityActivityService;
use Base3\ResourceFoundation\Api\IEntityFileService;
use Base3\ResourceFoundation\Api\IEntityMetadataService;
use Base3\ResourceFoundation\Api\IEntityRelationService;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\ResourceFoundation\Api\IEntityTagService;
use Base3\ResourceFoundation\Api\IEntityUserDataService;

/**
 * Approval-bound native XRM mutations. Memora remains the owner of all persistence.
 */
final class XrmWriteAgentTool extends AbstractAgentResource implements IAgentTool, IOutputSchemaProvider, IAgentMutationGuardedTool {

	private const MAX_FILE_BYTES = 65536;

	/**
	 * One execution hand-off from the existing MissionBay commit guard; never persisted.
	 */
	private ?array $validated = null;

	public function __construct(
		private readonly ?IEntityTransactionalWriteService $entries,
		private readonly ?IEntityStructureService $structure,
		private readonly ?IEntityTagService $tags,
		private readonly ?IEntitySystemTagCatalog $tagCatalog,
		private readonly ?IEntityRelationService $relations,
		private readonly ?IEntityMetadataService $metadata,
		private readonly ?IEntityActivityService $activity,
		private readonly ?IEntityFileService $files,
		private readonly ?IEntityUserDataService $userData,
		private readonly ?IAuthorizationService $authorization,
		private readonly ?IAuthorizationAdministrationService $administration,
		private readonly ?IUsermanager $users,
		private readonly ITranslation $translation,
		?string $id = null
	) {
		parent::__construct($id);
	}

	public static function getName(): string { return 'xrmwriteagenttool'; }

	public function getDescription(): string { return $this->text('description'); }

	private function text(string $key): string {
		return $this->translation->translate('AgentResourceTypes', self::getName(), $key);
	}

	private static function object(array $properties, ?array $required = null): array {
		return [
			'type' => 'object',
			'properties' => $properties,
			'required' => $required ?? array_keys($properties),
			'additionalProperties' => false
		];
	}

	private static function listOf(array $items, int $max = 100): array {
		return ['type' => 'array', 'items' => $items, 'maxItems' => $max, 'uniqueItems' => true];
	}

	private function isAvailable(): bool {
		return $this->entries !== null &&
			$this->structure !== null &&
			$this->tags !== null &&
			$this->tagCatalog !== null &&
			$this->relations !== null &&
			$this->metadata !== null &&
			$this->activity !== null &&
			$this->files !== null &&
			$this->userData !== null &&
			$this->authorization !== null &&
			$this->administration !== null &&
			$this->users !== null;
	}

	public function getToolDefinitions(): array {
		if (!$this->isAvailable()) return [];
		$id = ['type' => 'integer', 'minimum' => 1];
		$string = ['type' => 'string', 'minLength' => 1, 'maxLength' => 512];
		$long = ['type' => 'string', 'maxLength' => 65536];
		$strings = self::listOf($string);
		$ids = self::listOf($id);
		$map = [
			'type' => 'object',
			'maxProperties' => 100,
			'additionalProperties' => [
				'type' => [
					'string',
					'integer',
					'number',
					'boolean',
					'array',
					'object',
					'null'
				]
			]
		];
		$setRemove = self::object(['set' => $map, 'remove' => $strings], []);
		$setRemoveReplace = self::object(['set' => $map, 'remove' => $strings, 'replace' => $map], []);
		$delta = static fn(array $list): array => self::object(
			[
				'add' => $list,
				'remove' => $list,
				'replace' => $list
			],
			[]
		);
		$create = [
			'type' => $string,
			'module' => $string,
			'name' => $string,
			'data' => $map,
			'system_tags' => $strings,
			'metadata' => $map,
			'relations' => $ids
		];
		$file = [
			'filename' => $string,
			'name' => $string,
			'description' => $long,
			'encoding' => [
				'enum' => [
					'text',
					'base64'
				]
			],
			'content' => [
				'type' => 'string',
				'minLength' => 1,
				'maxLength' => 87384
			]
		];
		$entry = ['entry_id' => $id];
		$comment = ['comment' => $long + ['minLength' => 1]];
		$operations = [
			'xrm_write_help' => [
				'Discover write functions, input/output contracts and registered writable fields by exact type or module. Use xrm_catalog to discover module and tag meanings.',
				self::object(
					[
						'type' => $string,
						'module' => $string
					],
					[]
				)
			],
			'xrm_create' => [
				'Create one native entry. Supply an existing module or registered type. Module tags are applied automatically. Use xrm_write_help for writable fields, xrm_catalog for structural tags and xrm_search for existing peers. Files use xrm_file_create.',
				self::object(
					$create,
					['name']
				)
			],
			'xrm_update' => [
				'Change one native entry in a single transaction. Omitted values remain untouched. Data.set/unset modify typed fields. Tags and relations support add/remove or explicit replace. Metadata supports set/remove or explicit replace. Modules add required tags; remove concrete tags explicitly. Archive is boolean. Existing delete locks prohibit edits. No structure or credential changes.',
				self::object(
					$entry + [
						'changes' => self::object(
							[
								'name' => $string,
								'data' => self::object(
									[
										'set' => $map,
										'unset' => $strings
									],
									[]
								),
								'metadata' => $setRemoveReplace,
								'system_tags' => $delta($strings),
								'modules' => $strings,
								'relations' => $delta($ids),
								'archive' => ['type' => 'boolean'],
								'dellock' => ['type' => 'boolean']
							],
							[]
						)
					]
				)
			],
			'xrm_delete' => [
				'Permanently delete one existing native entry, including native dependent records; file entries use the native file deletion service. Requires approval. Prefer archive when permanent removal is not requested.',
				self::object($entry)
			],
			'xrm_comment_add' => [
				'Add a comment or reply on an editable entry as the current native user. Parent comment must belong to this entry.',
				self::object(
					$entry + $comment + ['parent_id' => $id],
					[
						'entry_id',
						'comment'
					]
				)
			],
			'xrm_comment_update' => [
				'Edit a native comment on the specified editable entry.',
				self::object($entry + ['comment_id' => $id] + $comment)
			],
			'xrm_comment_delete' => [
				'Delete a native comment without replies on the specified editable entry.',
				self::object($entry + ['comment_id' => $id])
			],
			'xrm_file_create' => [
				'Store a new nonempty file (up to 65536 bytes, text or base64). Name, metadata, known tags, module and native peer IDs are optional. No server paths or remote fetches.',
				self::object(
					$file + array_intersect_key(
						$create,
						array_flip(
							[
								'module',
								'system_tags',
								'metadata',
								'relations'
							]
						)
					),
					[
						'filename',
						'encoding',
						'content'
					]
				)
			],
			'xrm_file_replace' => [
				'Replace binary content of an existing editable file (up to 65536 new bytes). Omitted name, filename and description retain their current values. No server paths or remote fetches.',
				self::object(
					$entry + $file,
					[
						'entry_id',
						'encoding',
						'content'
					]
				)
			],
			'xrm_user_data_update' => [
				'Set or remove personal entry data for the current authenticated native user only; requires readable entry. Read current values with xrm_user_data_get.',
				self::object(
					$entry + $setRemove['properties'],
					['entry_id']
				)
			],
			'xrm_entry_grant_set' => [
				'Set one direct native entry grant or revoke it with mode null. Uses native user/group IDs and authority. Existing native restrictions, including last owner protection, apply. No global user, role or group changes.',
				self::object(
					$entry + [
						'subject_kind' => [
							'enum' => [
								'user',
								'group'
							]
						],
						'subject_id' => $id,
						'mode' => [
							'enum' => [
								'visitor',
								'moderator',
								'owner',
								null
							]
						]
					]
				)
			]
		];
		$out = [];
		foreach ($operations as $name => [$description, $parameters]) {
			$write = $name !== 'xrm_write_help';
			$out[] = [
				'type' => 'function',
				'category' => 'xrm',
				'tags' => ['xrm', 'memora', 'write'],
				'readOnlyHint' => !$write,
				'mutation' => $write,
				'requiresApproval' => $write,
				'commitGuardRequired' => $write,
				'sideEffectHint' => $write,
				'destructiveHint' => $write && !in_array(
					$name,
					[
						'xrm_create',
						'xrm_comment_add',
						'xrm_file_create'
					],
					true
				),
				'function' => [
					'name' => $name,
					'description' => $description,
					'parameters' => $parameters
				]
			];
		}
		return $out;
	}

	public function getOutputSchemas(): array {
		$string = ['type' => 'string'];
		$id = ['type' => 'integer', 'minimum' => 1];
		$entry = self::object(
			[
				'entry_id' => $id,
				'entry_uuid' => [
					'type' => 'string',
					'pattern' => '^[0-9A-Fa-f]{32}$'
				],
				'type' => $string,
				'name' => [
					'type' => [
						'string',
						'null'
					]
				]
			]
		);
		$field = self::object(
			[
				'field' => $string,
				'type' => $string,
				'description' => $string,
				'nullable' => ['type' => 'boolean'],
				'required' => ['type' => 'boolean']
			]
		);
		$contract = self::object(
			[
				'name' => $string,
				'description' => $string,
				'input_schema' => ['type' => 'object'],
				'output_schema' => ['type' => 'object']
			]
		);
		$out = [
			'xrm_write_help' => self::object(
				[
					'ok' => ['const' => true],
					'type' => [
						'type' => [
							'string',
							'null'
						]
					],
					'fields' => self::listOf(
						$field,
						1000
					),
					'functions' => self::listOf($contract),
					'guidance' => self::listOf($string)
				]
			)
		];
		foreach ([
			'xrm_create',
			'xrm_update',
			'xrm_delete',
			'xrm_comment_add',
			'xrm_comment_update',
			'xrm_comment_delete',
			'xrm_file_create',
			'xrm_file_replace',
			'xrm_user_data_update',
			'xrm_entry_grant_set'
		] as $name) {
			$outcome = match ($name) {
				'xrm_create', 'xrm_comment_add', 'xrm_file_create' => ['created'],
				'xrm_delete', 'xrm_comment_delete' => ['deleted'],
				default => ['updated', 'unchanged']
			};
			$properties = [
				'ok' => ['const' => true],
				'operation' => ['const' => $name],
				'outcome' => ['enum' => $outcome],
				'entry' => $entry
			];
			if (str_starts_with($name, 'xrm_comment_')) $properties['comment_id'] = $id;
			$out[$name] = self::object($properties);
		}
		return $out;
	}

	private function requireArguments(string $name, array $arguments): void {
		if (!$this->isAvailable()) throw new \DomainException($this->text('denied'));
		foreach ($this->getToolDefinitions() as $definition) {
			if ($definition['function']['name'] !== $name) continue;
			if (!(new JsonSchemaValidator())->validate(
				$arguments,
				$definition['function']['parameters']
			)['valid']) throw new \InvalidArgumentException('Invalid XRM arguments. Call xrm_write_help.');
			return;
		}
		throw new \InvalidArgumentException('Unsupported XRM write function.');
	}

	public function captureMutationCommitSnapshot(
		AgentAction $action,
		string $actionFingerprint,
		IAgentContext $context
	): AgentMutationCommitSnapshot {
		$plan = $this->prepare($action->getName(), $action->getInput());
		return new AgentMutationCommitSnapshot(
			$action->getId(),
			$actionFingerprint,
			['actor' => $plan['actor']],
			[
				'state' => $this->fingerprint($plan),
				'locks' => $plan['locks']
			],
			'',
			['review' => $plan['review']]
		);
	}

	public function getActionReview(
		AgentAction $action,
		AgentMutationCommitSnapshot $snapshot,
		IAgentContext $context
	): AgentActionReview {
		if (!$this->isAvailable()) throw new \DomainException($this->text('denied'));
		if ($snapshot->getActionId() !== $action->getId() || !is_array($snapshot->getMetadata()['review'] ?? null)) throw new \InvalidArgumentException('Invalid XRM review snapshot.');
		$review = $snapshot->getMetadata()['review'];
		return new AgentActionReview(
			$this->text($action->getName()),
			$this->text('review_message'),
			[
				$this->text('entry') => $review['entry'],
				$this->text('before') => $review['before'],
				$this->text('after') => $review['after']
			]
		);
	}

	public function validateMutationCommit(
		AgentAction $action,
		AgentMutationCommitSnapshot $snapshot,
		IAgentContext $context
	): AgentMutationCommitDecision {
		$this->validated = null;
		if ($snapshot->getActionId() !== $action->getId()) return AgentMutationCommitDecision::deny(
			AgentMutationCommitDecision::CODE_INVALID_SNAPSHOT,
			$this->text('conflict')
		);
		try {
			$plan = $this->prepare($action->getName(), $action->getInput());
			if (($snapshot->getAuthorization()['actor'] ?? null) !== $plan['actor']) return AgentMutationCommitDecision::deny(
				AgentMutationCommitDecision::CODE_UNAUTHORIZED,
				$this->text('denied')
			);
			if (!$this->matches(
				$snapshot,
				$plan
			)) return AgentMutationCommitDecision::deny(
				AgentMutationCommitDecision::CODE_STALE,
				$this->text('conflict')
			);
			$this->validated = ['context' => $context, 'action' => $action, 'snapshot' => $snapshot];
			return AgentMutationCommitDecision::allow();
		} catch (\DomainException $e) {
			return AgentMutationCommitDecision::deny(
				AgentMutationCommitDecision::CODE_UNAUTHORIZED,
				$this->text('denied')
			);
		} catch (\Throwable $e) {
			return AgentMutationCommitDecision::deny(
				AgentMutationCommitDecision::CODE_STALE,
				$this->text('conflict')
			);
		}
	}

	public function callTool(string $name, array $arguments, IAgentContext $context): array {
		$this->requireArguments($name, $arguments);
		if ($name === 'xrm_write_help') return $this->help($arguments);
		$validated = $this->validated;
		$this->validated = null;
		if ($validated === null || $validated['context'] !== $context || $validated['action']->getName() !== $name ||
			$validated['action']->getInput() !== $arguments || (AgentToolAuditContext::read($context)['call_id'] ?? null) !== $validated['action']->getId()) {
			throw new \DomainException($this->text('denied'));
		}
		$snapshot = $validated['snapshot'];
		try {
			return $this->entries->withWriteTransaction(
				$snapshot->getResourceVersions()['locks'],
				function() use ($name, $arguments, $snapshot): array {
				$plan = $this->prepare($name, $arguments);
				if (!$this->matches(
					$snapshot,
					$plan
				)) throw new \DomainException($this->text('conflict'));
				return $this->execute($name, $plan);
			}
			);
		} catch (\DomainException $e) {
			throw $e;
		} catch (\Throwable $e) {
			error_log('XRM native write failed: ' . $e::class);
			throw new \RuntimeException($this->text('failed'), 0, $e);
		}
	}

	private function matches(AgentMutationCommitSnapshot $snapshot, array $plan): bool {
		$versions = $snapshot->getResourceVersions();
		return ($snapshot->getAuthorization()['actor'] ?? null) === $plan['actor'] &&
			($versions['locks'] ?? null) === $plan['locks'] && ($versions['state'] ?? null) === $this->fingerprint($plan);
	}

	private function fingerprint(array $plan): string {
		// Protect the exact normalized native operation and values reviewed by the user, not an invented revision.
		return hash('sha256', serialize($this->canonical($plan)));
	}

	private function canonical(mixed $value): mixed {
		if (!is_array($value)) return $value;
		if (!array_is_list($value)) ksort($value, SORT_STRING);
		foreach ($value as &$item) $item = $this->canonical($item);
		return $value;
	}

	private function actor(): array {
		$user = $this->users->getUser();
		if (!$user || !ctype_digit((string)$user->id) || (int)$user->id <= 1) throw new \DomainException($this->text('denied'));
		return ['id' => (int)$user->id, 'login' => (string)$user->userid];
	}

	private function requirePermission(string $permission, ?int $id = null): void {
		if (!$this->authorization->decide(
			new AuthorizationRequest(
				'xrm',
				Permission::for('entry', $permission),
				$id === null ? null : new ResourceReference(
					'xrm',
					'entry',
					$id
				)
			)
		)->isAllowed()) throw new \DomainException($this->text('denied'));
	}

	private function entry(int $id): array {
		$row = $this->entries->getEntry(
			$id,
			[
				'archive' => 'all',
				'loadname' => true,
				'name_lang_id' => 1,
				'loadtype' => true,
				'loaddata' => true,
				'loadaccess' => true
			]
		);
		if (!$row || (int)($row['id'] ?? 0) !== $id || !is_string($row['type'] ?? null) || !preg_match(
			'/^[0-9a-f]{32}$/iD',
			(string)($row['uuid'] ?? '')
		)) throw new \DomainException($this->text('denied'));
		return $row;
	}

	private function identity(array $row): array {
		return [
			'entry_id' => (int)$row['id'],
			'entry_uuid' => strtoupper((string)$row['uuid']),
			'type' => $row['type'],
			'name' => isset($row['name']) ? (string)$row['name'] : null
		];
	}

	private function typeDefinition(?string $type, ?string $module): array {
		$required = [];
		if ($module !== null) {
			$row = $this->structure->getModule($module);
			$resolved = $row ? $this->structure->getType((int)$row['type_id']) : null;
			if (!$row || $row['module'] !== $module || !$resolved || ($type !== null && $resolved['alias'] !== $type)) throw new \InvalidArgumentException('Unknown or incompatible native module.');
			$type = (string)$resolved['alias'];
			$required = $this->strings(array_column($this->tags->getModuleTags($module), 'tag'));
		}
		$row = $type === null ? null : $this->structure->getType($type);
		if (!$row || ($row['alias'] ?? null) !== $type || (int)$row['id'] <= 1) throw new \InvalidArgumentException('Specify an existing content type or module.');
		return [
			'type' => $type,
			'fields' => $this->entries->getWriteFields($type),
			'required_tags' => $required
		];
	}

	private function help(array $args): array {
		$definition = isset($args['type']) || isset($args['module']) ? $this->typeDefinition(
			$args['type'] ?? null,
			$args['module'] ?? null
		) : null;
		$functions = [];
		foreach ($this->getToolDefinitions() as $tool) {
			$f = $tool['function'];
			$functions[] = [
				'name' => $f['name'],
				'description' => $f['description'],
				'input_schema' => $f['parameters'],
				'output_schema' => $this->getOutputSchemas()[$f['name']]
			];
		}
		return [
			'ok' => true,
			'type' => $definition['type'] ?? null,
			'fields' => $definition['fields'] ?? [],
			'functions' => $functions,
			'guidance' => [
				'Use xrm_catalog for installed modules, tags and readable fields. Never invent structural classifications.',
				'Write approval is supplied by MissionBay; never attempt to bypass it or retry an uncertain commit blindly.',
				'Every successful mutation returns native entry_id and entry_uuid; failures are reported through the tool result status and commit guard codes.',
				'One write call is transactional. A multi-call program is not an all-or-nothing transaction.',
				'Known credentials and storage-managed fields are not writable through generic data changes. Only explicitly specified fields change.',
				'File content is nonempty UTF-8 text or strict base64, at most 65536 new bytes. Native file metadata is managed by Memora.',
				'Existing entry locks cannot be bypassed. Set/remove operations are preferable to complete replacement.'
			]
		];
	}

	private function prepare(string $name, array $args): array {
		$this->requireArguments($name, $args);
		if ($name === 'xrm_write_help') throw new \InvalidArgumentException('Help is not a mutation.');
		$actor = $this->actor();
		$create = in_array($name, ['xrm_create', 'xrm_file_create'], true);
		$id = $create ? null : $args['entry_id'];
		$this->requirePermission(
			$create ? 'create' : ($name === 'xrm_user_data_update' ? 'view' : 'edit'),
			$id
		);
		$row = $id === null ? null : $this->entry($id);
		$entry = $row === null ? null : $this->identity($row);
		$locks = $id === null ? [] : [$id];
		$before = [];
		$after = [];
		$state = $row;
		$payload = [];
		$noop = false;
		if ($create) {
			$definition = $this->typeDefinition(
				$name === 'xrm_file_create' ? 'file' : ($args['type'] ?? null),
				$args['module'] ?? null
			);
			$type = $definition['type'];
			if ($name === 'xrm_create' && $type === 'file') throw new \InvalidArgumentException('Use xrm_file_create for native file entries.');
			$tags = $this->strings([...($args['system_tags'] ?? []), ...$definition['required_tags']]);
			$this->tagCatalog->requireKnownSystemTags($tags);
			$peers = $this->ids($args['relations'] ?? []);
			$peerRows = $this->readPeers($peers, null);
			$locks = $peers;
			$meta = $this->metadataValues($args['metadata'] ?? []);
			$payload = [
				'type' => $type,
				'tags' => $tags,
				'allocs' => $peers,
				'metadata' => $meta,
				'existing_tags_only' => true
			];
			if (isset($args['module'])) $payload['module'] = $args['module'];
			if ($name === 'xrm_create') {
				$payload['name'] = $this->nonempty($args['name']);
				$data = $args['data'] ?? [];
				if (!array_key_exists(
					'name',
					$data
				) && in_array(
					'name',
					array_column(
						$definition['fields'],
						'field'
					),
					true
				)) $data['name'] = $payload['name'];
				$payload['data'] = $this->typedValues($definition['fields'], $data, true);
				$after = ['type' => $type, 'name' => $payload['name'], 'data' => $payload['data']];
			} else {
				$payload['file'] = $this->filePayload($args, null);
				$after = ['type' => $type, 'file' => $this->fileReview($payload['file'])];
			}
			$after += [
				'module' => $args['module'] ?? null,
				'system_tags' => $tags,
				'metadata' => $meta,
				'relations' => $peerRows
			];
			$state = ['type' => $definition, 'peers' => $peerRows];
		} elseif ($name === 'xrm_update') {
			[
				$payload,
				$before,
				$after,
				$extraState,
				$peers,
				$noop
			] = $this->updatePlan(
				$row,
				$args['changes']
			);
			$state = [$row, $extraState];
			$locks = [...$locks, ...$peers];
		} elseif ($name === 'xrm_delete') {
			$peers = $this->ids($this->relations->getRelationIds($id));
			$locks = [...$locks, ...$peers];
			$comments = $this->comments($id);
			$meta = $this->metadata->getMetadata($id);
			$tags = $this->strings($this->tags->getEntryTags($id));
			$grants = $this->grants($id);
			$state = [$row, $peers, $comments, $meta, $tags, $grants];
			$before = [
				'entry' => $entry,
				'system_tags' => $tags,
				'relations_count' => count($peers),
				'comments_count' => count($comments),
				'metadata_count' => count($meta),
				'grants_count' => count($grants)
			];
			if ($row['type'] === 'file') $state[] = $before['file'] = $this->currentFile($id, $row);
		} elseif (str_starts_with($name, 'xrm_comment_')) {
			$comments = $this->comments($id);
			$commentId = $args['comment_id'] ?? $args['parent_id'] ?? null;
			$comment = $commentId === null ? null : ($comments[$commentId] ?? null);
			if ($commentId !== null && $comment === null) throw new \InvalidArgumentException('Comment does not belong to this entry.');
			$payload = $args;
			if (isset($args['comment'])) $payload['comment'] = $this->nonempty($args['comment']);
			$before = $comment === null ? [] : ['comment' => $comment];
			$after = array_intersect_key($payload, array_flip(['comment', 'parent_id', 'comment_id']));
			if ($name === 'xrm_comment_delete') {
				foreach ($comments as $item) if ((int)($item['parent_id'] ?? 0) === $commentId) throw new \InvalidArgumentException('Delete replies before deleting their parent comment.');
				$after = [];
			}
			$state = [$row, $comments];
			$noop = $name === 'xrm_comment_update' && $comment['comment'] === $payload['comment'];
		} elseif ($name === 'xrm_file_replace') {
			if ($row['type'] !== 'file') throw new \InvalidArgumentException('Not a file entry.');
			$payload = $this->filePayload($args, $row);
			$before = ['file' => $this->currentFile($id, $row)];
			$after = ['file' => $this->fileReview($payload)];
			$state = [$row, $before];
		} elseif ($name === 'xrm_user_data_update') {
			$current = $this->userData->getUserData($id, $actor['id']);
			[$set, $remove, $target] = $this->mapDelta($current, $args, false);
			$payload = ['set' => $set, 'remove' => $remove];
			foreach ([
				...array_keys($set),
				...$remove
			] as $key) if (isset($current[$key]) && is_array($current[$key])) $this->jsonValue($current[$key]);
			$before = $this->reviewKeys($current, [...array_keys($set), ...$remove]);
			$after = $this->reviewKeys($target, [...array_keys($set), ...$remove]);
			$state = [$row, $current];
			$noop = $target === $current;
		} elseif ($name === 'xrm_entry_grant_set') {
			$grants = $this->grants($id);
			$subject = $args['subject_kind'] . ':' . $args['subject_id'];
			$mode = $args['mode'];
			if ($args['subject_kind'] === 'group' && $mode === 'owner') throw new \InvalidArgumentException('Groups cannot hold the owner mode.');
			if (($grants[$subject] ?? null) === 'owner' && $mode !== 'owner' && count(
				array_filter(
					$grants,
					static fn($v) => $v === 'owner'
				)
			) === 1) throw new \InvalidArgumentException('The last entry owner cannot be removed.');
			$payload = $args;
			$before = ['subject' => $subject, 'mode' => $grants[$subject] ?? null];
			$after = ['subject' => $subject, 'mode' => $mode];
			$state = [$row, $grants];
			$noop = ($grants[$subject] ?? null) === $mode;
		} else {
			throw new \InvalidArgumentException('Unsupported XRM mutation.');
		}
		return [
			'name' => $name,
			'actor' => $actor,
			'locks' => $this->ids($locks),
			'entry' => $entry,
			'payload' => $payload,
			'state' => $state,
			'noop' => $noop,
			'review' => [
				'entry' => $entry,
				'before' => $this->safeReview($before),
				'after' => $this->safeReview($after)
			]
		];
	}

	private function updatePlan(array $row, array $changes): array {
		$id = (int)$row['id'];
		$type = $row['type'];
		$fields = $this->entries->getWriteFields($type);
		$patch = [];
		$before = [];
		$after = [];
		$state = [];
		$locks = [];
		if (isset($changes['name'])) {
			$name = $this->nonempty($changes['name']);
			$patch['setname'] = $name;
			$before['name'] = $row['name'] ?? null;
			$after['name'] = $name;
		}
		if (isset($changes['data'])) {
			$set = $this->typedValues($fields, $changes['data']['set'] ?? [], false);
			$unset = $this->strings($changes['data']['unset'] ?? []);
			if (array_intersect(
				array_keys($set),
				$unset
			)) throw new \InvalidArgumentException('Do not set and unset the same data field.');
			foreach ($unset as $key) $this->typedValues($fields, [$key => null], false);
			$patch['setdata'] = $set;
			$patch['unsetdata'] = $unset;
			$keys = [...array_keys($set), ...$unset];
			$before['data'] = $this->reviewKeys($row['data'] ?? [], $keys);
			foreach ($fields as $field) if ($field['type'] === 'json' && in_array(
				$field['field'],
				$keys,
				true
			)) {
				$value = $before['data'][$field['field']];
				if ($value !== null) $this->jsonValue(
					is_string($value) ? json_decode(
						$value,
						false,
						512,
						JSON_THROW_ON_ERROR
					) : $value
				);
			}
			$after['data'] = $set + array_fill_keys($unset, null);
			$state['fields'] = $fields;
		}
		if (isset($changes['metadata'])) {
			$current = $this->metadata->getMetadata($id);
			[$set, $remove, $target] = $this->mapDelta($current, $changes['metadata'], true);
			$patch['setmetadata'] = $set;
			$patch['unsetmetadata'] = $remove;
			$keys = [...array_keys($set), ...$remove];
			foreach ($keys as $key) if (isset($current[$key]) && is_array($current[$key])) $this->jsonValue($current[$key]);
			$before['metadata'] = $this->reviewKeys($current, $keys);
			$after['metadata'] = $this->reviewKeys($target, $keys);
			$state['metadata'] = $current;
		}
		if (isset($changes['system_tags']) || isset($changes['modules'])) {
			$current = $this->strings($this->tags->getEntryTags($id));
			$delta = $changes['system_tags'] ?? [];
			$required = [];
			foreach ($changes['modules'] ?? [] as $module) $required = [
				...$required,
				...$this->typeDefinition(
					$type,
					$module
				)['required_tags']
			];
			if (array_intersect(
				$required,
				$delta['remove'] ?? []
			)) throw new \InvalidArgumentException('Cannot add a module and remove its required tags.');
			$target = $this->listDelta($current, $delta);
			$target = $this->strings([...$target, ...$required]);
			$this->tagCatalog->requireKnownSystemTags(
				$this->strings(
					[
						...array_diff(
							$target,
							$current
						),
						...$required
					]
				)
			);
			$patch['existing_tags_only'] = true;
			$patch['addtags'] = array_values(array_diff($target, $current));
			$patch['removetags'] = array_values(array_diff($current, $target));
			$before['system_tags'] = $current;
			$after['system_tags'] = $target;
			$before['modules'] = $this->modulesFor($type, $current);
			$after['modules'] = $this->modulesFor($type, $target);
			$state['tags'] = $current;
		}
		if (isset($changes['relations'])) {
			$current = $this->ids($this->relations->getRelationIds($id));
			$target = $this->ids($this->listDelta($current, $changes['relations']));
			$add = $this->ids(array_diff($target, $current));
			$remove = $this->ids(array_diff($current, $target));
			$affected = $this->ids([...$add, ...$remove]);
			$requested = $this->ids(array_merge(...array_values($changes['relations'])));
			$rows = $this->readPeers(
				$this->ids(
					[
						...$requested,
						...$affected,
						...(isset($changes['relations']['replace']) ? $current : [])
					]
				),
				$id
			);
			$patch['addallocs'] = $add;
			$patch['removeallocs'] = $remove;
			$before['relations_count'] = count($current);
			$before['relations'] = array_values(
				array_filter(
					$rows,
					static fn($r) => in_array(
						$r['entry_id'],
						$remove,
						true
					)
				)
			);
			$after['relations_count'] = count($target);
			$after['relations'] = array_values(
				array_filter(
					$rows,
					static fn($r) => in_array(
						$r['entry_id'],
						$add,
						true
					)
				)
			);
			$state['relations'] = [$current, $rows];
			$locks = $this->ids(array_column($rows, 'entry_id'));
		}
		foreach (['archive', 'dellock'] as $key) if (array_key_exists($key, $changes)) {
			$patch['set'][$key] = $changes[$key];
			$before[$key] = !empty($row[$key]);
			$after[$key] = $changes[$key];
		}
		if ($before === []) throw new \InvalidArgumentException('No update fields specified.');
		$noop = $this->canonical($before) === $this->canonical($after);
		return [$patch, $before, $after, $state, $locks, $noop];
	}

	private function modulesFor(string $type, array $tags): array {
		$row = $this->structure->getType($type);
		$byModule = [];
		foreach ($this->tags->getModuleTags() as $assignment) $byModule[$assignment['module']][] = $assignment['tag'];
		$out = [];
		foreach ($this->structure->getModules() as $module) {
			if ((int)$module['type_id'] === (int)$row['id'] && !array_diff(
				$byModule[$module['module']] ?? [],
				$tags
			)) $out[] = $module['module'];
		}
		return $this->strings($out);
	}

	private function typedValues(array $fields, array $data, bool $create): array {
		$definitions = array_column($fields, null, 'field');
		$out = [];
		foreach ($data as $name => $value) {
			$field = $definitions[$name] ?? null;
			if (!$field) throw new \InvalidArgumentException('Unknown or non-writable typed field.');
			$type = $field['type'];
			if ($value === null) {
				if (!$field['nullable']) throw new \InvalidArgumentException('Required field cannot be cleared.');
			} elseif (in_array($type, EntityFieldPolicy::TEXT_TYPES, true)) {
				if (!is_string($value) || !preg_match(
					'//u',
					$value
				)) throw new \InvalidArgumentException('Expected text.');
			} elseif (in_array($type, ['int', 'integer'], true)) {
				if (!is_int($value)) throw new \InvalidArgumentException('Expected integer.');
			} elseif (in_array($type, EntityFieldPolicy::NUMERIC_TYPES, true)) {
				if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value)) throw new \InvalidArgumentException('Expected finite number.');
			} elseif (in_array($type, ['bool', 'boolean'], true)) {
				if (!is_bool($value)) throw new \InvalidArgumentException('Expected boolean.');
			} elseif (in_array($type, EntityFieldPolicy::DATE_TYPES, true)) {
				$format = match ($type) { 'date' => 'Y-m-d', 'time' => 'H:i:s', default => 'Y-m-d H:i:s' };
				$date = is_string($value) ? \DateTimeImmutable::createFromFormat(
					'!' . $format,
					$value
				) : false;
				if (!$date || $date->format($format) !== $value) throw new \InvalidArgumentException('Invalid date or time value.');
			} elseif ($type === 'json') {
				$value = json_encode(
					$this->jsonValue($value),
					JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
				);
			} else throw new \InvalidArgumentException('Unsupported native field type.');
			$out[$name] = $value;
		}
		if ($create) foreach ($fields as $field) if ($field['required'] && !isset($out[$field['field']])) throw new \InvalidArgumentException('Missing required typed field: ' . $field['field']);
		return $out;
	}

	private function jsonValue(mixed $value): mixed {
		if ($value instanceof \stdClass) return (object)$this->jsonValue(get_object_vars($value));
		if (is_array($value)) foreach ($value as $key => $child) {
			if (is_string($key) && !EntityFieldPolicy::allowedMetadataKey($key)) throw new \InvalidArgumentException('Protected metadata field.');
			$value[$key] = $this->jsonValue($child);
		}
		return $value;
	}

	private function metadataValues(array $values): array {
		$out = [];
		foreach ($values as $key => $value) {
			if (!is_string($key) || $key === '' || $key !== trim($key) || !EntityFieldPolicy::allowedMetadataKey($key) || $value === null) throw new \InvalidArgumentException('Invalid metadata key or value; use remove to delete.');
			$out[$key] = $this->jsonValue($value);
		}
		return $out;
	}

	private function mapDelta(array $current, array $delta, bool $replaceAllowed): array {
		if (array_key_exists('replace', $delta)) {
			if (!$replaceAllowed || isset($delta['set']) || isset($delta['remove'])) throw new \InvalidArgumentException('Use replace or set/remove, not both.');
			$set = $this->metadataValues($delta['replace']);
			$remove = array_keys(array_diff_key($current, $set));
		} else {
			$set = $this->metadataValues($delta['set'] ?? []);
			$remove = $this->strings($delta['remove'] ?? []);
		}
		foreach ($remove as $key) if (!EntityFieldPolicy::allowedMetadataKey($key) || $key !== trim($key)) throw new \InvalidArgumentException('Protected or invalid metadata key.');
		if (array_intersect(
			array_keys($set),
			$remove
		)) throw new \InvalidArgumentException('Do not set and remove the same key.');
		$target = array_replace($current, $set);
		foreach ($remove as $key) unset($target[$key]);
		return [$set, $remove, $target];
	}

	private function listDelta(array $current, array $delta): array {
		if (isset($delta['replace'])) {
			if (isset($delta['add']) || isset($delta['remove'])) throw new \InvalidArgumentException('Use replace or add/remove, not both.');
			return $delta['replace'];
		}
		if (array_intersect(
			$delta['add'] ?? [],
			$delta['remove'] ?? []
		)) throw new \InvalidArgumentException('Do not add and remove the same item.');
		return array_values(
			array_unique(
				array_diff(
					[
						...$current,
						...($delta['add'] ?? [])
					],
					$delta['remove'] ?? []
				)
			)
		);
	}

	private function nonempty(string $value): string {
		if (trim($value) === '' || !preg_match(
			'//u',
			$value
		)) throw new \InvalidArgumentException('Expected nonempty UTF-8 text.');
		return trim($value);
	}

	private function strings(array $values): array {
		foreach ($values as $value) if (!is_string($value) || $value === '' || trim($value) !== $value) throw new \InvalidArgumentException('Invalid exact native identifier.');
		$values = array_values(array_unique($values));
		sort($values, SORT_STRING);
		return $values;
	}

	private function ids(array $ids): array {
		foreach ($ids as $id) if (!ctype_digit((string)$id) || (int)$id <= 0) throw new \InvalidArgumentException('Invalid native ID.');
		$ids = array_values(array_unique(array_map('intval', $ids)));
		sort($ids, SORT_NUMERIC);
		return $ids;
	}

	private function safeReview(array $values): array {
		foreach ($values as $key => $value) {
			if (is_string($key) && !EntityFieldPolicy::allowedMetadataKey($key)) unset($values[$key]);
			elseif (is_array($value)) $values[$key] = $this->safeReview($value);
			elseif ($value instanceof \stdClass) $values[$key] = (object)$this->safeReview(get_object_vars($value));
		}
		return $values;
	}

	private function reviewKeys(array $values, array $keys): array {
		return array_intersect_key($values, array_flip($keys)) + array_fill_keys($keys, null);
	}

	private function readPeers(array $ids, ?int $source): array {
		$out = [];
		foreach ($ids as $id) {
			if ($id === $source) throw new \InvalidArgumentException('Self relation is not supported.');
			$this->requirePermission('view', $id);
			$out[] = $this->identity($this->entry($id));
		}
		return $out;
	}

	private function comments(int $id): array {
		$out = [];
		foreach ($this->activity->getComments($id) as $row) $out[(int)$row['id']] = $row;
		ksort($out, SORT_NUMERIC);
		return $out;
	}

	private function grants(int $id): array {
		$out = [];
		foreach ($this->administration->getGrants(
			new ResourceReference(
				'xrm',
				'entry',
				$id
			)
		) as $grant) $out[$grant->subject->kind . ':' . $grant->subject->id] = $grant->permission->permission;
		ksort($out, SORT_STRING);
		return $out;
	}

	private function filePayload(array $args, ?array $row): array {
		$raw = $args['encoding'] === 'text' ? $args['content'] : base64_decode($args['content'], true);
		if (!is_string($raw) || $raw === '' || strlen($raw) > self::MAX_FILE_BYTES || ($args['encoding'] === 'text' && !preg_match(
			'//u',
			$raw
		))) throw new \InvalidArgumentException('Invalid or oversized file content.');
		$filename = $args['filename'] ?? ($row['data']['filename'] ?? '');
		if ($filename === '' || trim($filename) !== $filename || str_contains(
			$filename,
			'/'
		) || str_contains(
			$filename,
			'\\'
		) || preg_match(
			'/[\x00-\x1f\x7f]/',
			$filename
		) || in_array(
			$filename,
			[
				'.',
				'..'
			],
			true
		)) throw new \InvalidArgumentException('Specify a filename without path components.');
		return [
			'filename' => $filename,
			'name' => $this->nonempty($args['name'] ?? ($row['data']['name'] ?? $filename)),
			'description' => $args['description'] ?? ($row['data']['description'] ?? ''),
			'content_base64' => base64_encode($raw),
			'mime' => '',
			'content' => '',
			'preview' => ''
		];
	}

	private function fileReview(array $file): array {
		$raw = base64_decode($file['content_base64'], true);
		return [
			'filename' => $file['filename'],
			'name' => $file['name'],
			'description' => $file['description'],
			'bytes' => strlen($raw),
			'sha256' => hash(
				'sha256',
				$raw
			)
		];
	}

	private function currentFile(int $id, array $row): array {
		$raw = $this->files->getFileContent($id, ['encoding' => 'raw', 'archive' => 'all']);
		return [
			'filename' => $row['data']['filename'] ?? null,
			'name' => $row['data']['name'] ?? null,
			'description' => $row['data']['description'] ?? null,
			'bytes' => $raw === null ? null : strlen($raw),
			'sha256' => $raw === null ? null : hash(
				'sha256',
				$raw
			)
		];
	}

	private function execute(string $name, array $plan): array {
		$entry = $plan['entry'];
		$id = $entry['entry_id'] ?? null;
		$p = $plan['payload'];
		$outcome = $plan['noop'] ? 'unchanged' : 'updated';
		$commentId = $p['comment_id'] ?? null;
		if (!$plan['noop']) switch ($name) {
			case 'xrm_create':
				$id = (int)$this->entries->createEntry($p);
				$entry = $this->identity($this->entry($id));
				$outcome = 'created';
				break;
			case 'xrm_update':
				$this->entries->updateEntry($id, $p);
				$entry = $this->identity($this->entry($id));
				break;
			case 'xrm_delete':
				$deleted = $entry['type'] === 'file' ? $this->files->deleteFile($id) : $this->entries->deleteEntry($id);
				if (!$deleted) throw new \RuntimeException('Native deletion failed.');
				$outcome = 'deleted';
				break;
			case 'xrm_comment_add':
				$commentId = (int)$this->activity->addComment(
					$id,
					$p['comment'],
					$p['parent_id'] ?? null
				);
				if ($commentId <= 0) throw new \RuntimeException('Comment creation failed.');
				$outcome = 'created';
				break;
			case 'xrm_comment_update': $this->activity->updateComment($commentId, $p['comment']); break;
			case 'xrm_comment_delete':
				$this->activity->deleteComment($commentId);
				$outcome = 'deleted';
				break;
			case 'xrm_file_create':
				$file = $p['file'];
				unset($p['file']);
				$row = $this->files->createFile($file, $p);
				$entry = $this->identity($this->entry((int)$row['id']));
				$outcome = 'created';
				break;
			case 'xrm_file_replace':
				$this->files->replaceFile($id, $p);
				$entry = $this->identity($this->entry($id));
				break;
			case 'xrm_user_data_update':
				$this->userData->setUserData($id, $p['set'], $plan['actor']['id']);
				$this->userData->removeUserData($id, $p['remove'], $plan['actor']['id']);
				break;
			case 'xrm_entry_grant_set':
				$this->administration->replaceGrants(
					new ResourceReference(
						'xrm',
						'entry',
						$id
					),
					new SubjectReference(
						'xrm',
						$p['subject_kind'],
						$p['subject_id']
					),
					$p['mode'] === null ? [] : [Permission::for('entry', $p['mode'])]
				);
				break;
		}
		$result = ['ok' => true, 'operation' => $name, 'outcome' => $outcome, 'entry' => $entry];
		if (str_starts_with($name, 'xrm_comment_')) $result['comment_id'] = $commentId;
		if (!(new JsonSchemaValidator())->validate(
			$result,
			$this->getOutputSchemas()[$name]
		)['valid']) throw new \RuntimeException('Native mutation output invalid.');
		return $result;
	}
}
