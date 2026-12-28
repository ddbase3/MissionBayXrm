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
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\ResourceFoundation\Api\IEntityStructureAdministrationService;
use Base3\MissionBay\Api\IAgentMutationGuardedTool;
use Base3\MissionBay\Api\IAgentTool;
use Base3\MissionBay\Audit\AgentToolAuditContext;
use Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator;
use Base3\MissionBay\Resource\AbstractAgentResource;

/**
 * Approval-bound administration of native XRM structure definitions, not entry contents.
 */
final class XrmStructureAgentTool extends AbstractAgentResource implements IAgentTool, IOutputSchemaProvider, IAgentMutationGuardedTool {

	private ?array $validated = null;

	public function __construct(
		private readonly ?IEntityStructureAdministrationService $structure,
		private readonly ITranslation $translation,
		?string $id = null
	) {
		parent::__construct($id);
	}

	public static function getName(): string { return 'xrmstructureagenttool'; }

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

	private static function listOf(array $items, ?int $max = null): array {
		return [
			'type' => 'array',
			'items' => $items,
			'uniqueItems' => true
		] + ($max === null ? [] : ['maxItems' => $max]);
	}

	private static function localizedDescription(): array {
		return self::object(
			[
				'lang_id' => [
					'type' => 'integer',
					'minimum' => 1
				],
				'name' => [
					'type' => 'string',
					'minLength' => 1,
					'maxLength' => 512
				],
				'description' => [
					'type' => 'string',
					'maxLength' => 8192
				]
			]
		);
	}

	private function operations(): array {
		$string = ['type' => 'string', 'minLength' => 1, 'maxLength' => 512];
		$description = ['type' => 'string', 'maxLength' => 8192];
		$strings = self::listOf($string, 100);
		$delta = self::object(['add' => $strings, 'remove' => $strings, 'replace' => $strings], []);
		$scope = ['scope' => $string];
		$module = ['module' => $string];
		$tag = ['tag' => $string];
		$type = ['type' => $string];
		$payload = ['dbtable' => $string, 'primary' => ['const' => 'id']];
		$single = ['single' => ['type' => 'boolean']];
		$desc = ['description' => $description];
		$operations = [
			'xrm_scope_create' => [
				'Create one native scope with optional existing module and structural tag assignments. No entry creation.',
				self::object(
					$scope + $desc + [
						'modules' => $strings,
						'system_tags' => $strings
					],
					[
						'scope',
						'description'
					]
				)
			],
			'xrm_scope_update' => [
				'Change a scope description or its existing module/tag assignments. Use add/remove or explicit replace. Omitted values remain untouched.',
				self::object(
					$scope + [
						'changes' => self::object(
							$desc + [
								'modules' => $delta,
								'system_tags' => $delta
							],
							[]
						)
					]
				)
			],
			'xrm_scope_delete' => [
				'Delete only a native scope and its assignments. Modules, tags and entries remain. External consumers cannot be enumerated completely.',
				self::object($scope)
			],
			'xrm_module_create' => [
				'Define a native module using an existing content type and required system tags. All required tags must be present on matching entries; additional status tags are allowed. Use existing scopes and tags. single retains native semantics.',
				self::object(
					$module + $type + $desc + $single + [
						'system_tags_all' => $strings,
						'scopes' => $strings
					],
					[
						'module',
						'type',
						'description',
						'system_tags_all'
					]
				)
			],
			'xrm_module_update' => [
				'Change one module definition. Required tags use add/remove or explicit replace; this changes membership, never entry tags. Keep optional workflow/status tags separate unless explicitly requested as requirements. Review exact native impact.',
				self::object(
					$module + [
						'changes' => self::object(
							$type + $desc + $single + [
								'system_tags_all' => $delta,
								'scopes' => $delta
							],
							[]
						)
					]
				)
			],
			'xrm_module_delete' => [
				'Delete a module definition and its scope and required-tag assignments, never entries or actual entry tags. Review membership impact and external dependencies.',
				self::object($module)
			],
			'xrm_system_tag_create' => [
				'Define a new structural system tag and its meaning, optionally assign it to existing scopes. This does not add the tag to entries or make it required by modules. Use Write Tool for entry tags, module_update for requirements.',
				self::object(
					$tag + $desc + ['scopes' => $strings],
					[
						'tag',
						'description'
					]
				)
			],
			'xrm_system_tag_update' => [
				'Describe an existing structural tag (including one without a description), or change its scope assignments. Does not rename, alter entry tags or change module requirements.',
				self::object(
					$tag + [
						'changes' => self::object(
							$desc + ['scopes' => $delta],
							[]
						)
					]
				)
			],
			'xrm_system_tag_delete' => [
				'Delete an unused structural tag and scope assignments. Reject if any native entry or module uses the tag, including hidden and archived entries. Never removes actual entry tags.',
				self::object($tag)
			],
			'xrm_type_create' => [
				'Register an already installed, empty, matching native content payload table and registered schema. Discover candidates via xrm_structure_help. No SQL, DDL, arbitrary tables or schema file writes.',
				self::object($type + $payload)
			],
			'xrm_type_update' => [
				'Correct the native payload mapping of an unused technical type to its matching prepared schema. No type rename or physical schema changes. Reject if entries or modules use the type.',
				self::object(
					$type + [
						'changes' => self::object(
							$payload,
							[]
						)
					]
				)
			],
			'xrm_type_describe' => [
				'Set localized names and descriptions of one existing technical content type, or explicitly remove selected languages. Discover native lang_id values with xrm_structure_help; omitted languages remain unchanged.',
				self::object(
					$type + [
						'descriptions' => self::listOf(
							self::localizedDescription(),
							100
						),
						'remove_lang_ids' => self::listOf(
							[
								'type' => 'integer',
								'minimum' => 1
							],
							100
						)
					],
					['type']
				)
			],
			'xrm_type_delete' => [
				'Deregister an unused native technical type and its descriptions. Reject reserved, referenced or used types. Never drops a physical table or deletes entries.',
				self::object($type)
			]
		];
		$mutationSchemas = array_column($operations, 1);
		$names = [
			'xrm_structure_help',
			'xrm_structure_check',
			'xrm_structure_impact',
			...array_keys($operations)
		];
		return [
			'xrm_structure_help' => [
				'Discover structure functions, native languages and unregistered prepared schema candidates. Specify function to obtain one detailed input/output contract. Use xrm_catalog from the Read Tool for existing definitions.',
				self::object(
					['function' => ['enum' => $names]],
					[]
				)
			],
			'xrm_structure_check' => [
				'Diagnose native structure consistency and advisory findings without modifying anything. Optional scope, area and paginated findings; include_overlap requests pairwise module membership analysis. Overlaps and empty modules may be intentional.',
				self::object(
					[
						'area' => [
							'enum' => [
								'all',
								'scope',
								'module',
								'system_tag',
								'type'
							]
						],
						'scope' => $string,
						'include_overlap' => ['type' => 'boolean'],
						'limit' => [
							'type' => 'integer',
							'minimum' => 1,
							'maximum' => 100
						],
						'offset' => [
							'type' => 'integer',
							'minimum' => 0
						]
					],
					[]
				)
			],
			'xrm_structure_impact' => [
				'Read-only native before/after impact of exactly one planned structure mutation. Global aggregate counts include archived and non-readable entries; no entry IDs or contents. Blockers prevent execution. Operation arguments must match its exact contract. This is not approval.',
				self::object(
					[
						'operation' => ['enum' => array_keys($operations)],
						'arguments' => ['anyOf' => $mutationSchemas]
					]
				)
			]
		] + $operations;
	}

	private function isAvailable(): bool {
		return $this->structure !== null;
	}

	public function getToolDefinitions(): array {
		if (!$this->isAvailable()) return [];
		$out = [];
		foreach ($this->operations() as $name => [$description, $parameters]) {
			$write = in_array(substr($name, 4), IEntityStructureAdministrationService::MUTATIONS, true);
			$destructive = $write && (str_ends_with(
				$name,
				'_delete'
			) || in_array(
				$name,
				[
					'xrm_module_update',
					'xrm_type_update'
				],
				true
			));
			$out[] = [
				'type' => 'function',
				'category' => 'xrm',
				'tags' => ['xrm', 'memora', 'structure'],
				'readOnlyHint' => !$write,
				'mutation' => $write,
				'requiresApproval' => $write,
				'commitGuardRequired' => $write,
				'sideEffectHint' => $write,
				'destructiveHint' => $destructive,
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
		$strings = self::listOf($string);
		$count = ['type' => ['integer', 'null'], 'minimum' => 0];
		$kind = ['enum' => ['scope', 'module', 'system_tag', 'type']];
		$description = ['type' => ['string', 'null']];
		$definition = [
			'anyOf' => [
				['type' => 'null'],
				self::object(
					[
						'scope' => $string,
						'description' => $string,
						'modules' => $strings,
						'system_tags' => $strings
					]
				),
				self::object(
					[
						'module' => $string,
						'type' => $description,
						'type_id' => $count,
						'single' => ['type' => 'boolean'],
						'description' => $string,
						'system_tags_all' => $strings,
						'scopes' => $strings
					]
				),
				self::object(
					[
						'tag' => $string,
						'description' => $description,
						'modules' => $strings,
						'scopes' => $strings
					]
				),
				self::object(
					[
						'type' => $string,
						'type_id' => $count,
						'dbtable' => $string,
						'primary' => $string,
						'descriptions' => self::listOf(
							self::object(
								[
									'lang_id' => ['type' => 'integer'],
									'name' => $string,
									'description' => $string
								]
							)
						)
					]
				)
			]
		];
		$impact = self::object(
			array_fill_keys(
				[
					'entries_before',
					'entries_after',
					'entries_gained',
					'entries_lost'
				],
				$count
			) + [
				'modules' => $strings,
				'scopes' => $strings,
				'system_tags' => $strings,
				'entry_data_changes' => ['const' => false],
				'warnings' => $strings
			]
		);
		$ok = ['ok' => ['const' => true]];
		$identity = ['kind' => $kind, 'identifier' => $string];
		$contract = self::object(
			[
				'name' => $string,
				'description' => $string,
				'input_schema' => ['type' => 'object'],
				'output_schema' => ['type' => 'object']
			],
			[
				'name',
				'description'
			]
		);
		$issue = self::object(
			[
				'severity' => [
					'enum' => [
						'error',
						'advisory'
					]
				],
				'code' => $string
			] + $identity + [
				'references' => $strings,
				'count' => $count
			]
		);
		$out = [
			'xrm_structure_help' => self::object(
				$ok + [
					'functions' => self::listOf($contract),
					'languages' => self::listOf(
						self::object(
							[
								'lang_id' => ['type' => 'integer'],
								'code' => $string
							]
						)
					),
					'prepared_types' => self::listOf(
						self::object(
							[
								'type' => $string,
								'dbtable' => $string,
								'primary' => $string
							]
						)
					),
					'guidance' => $strings
				]
			),
			'xrm_structure_check' => self::object(
				$ok + [
					'items' => self::listOf(
						$issue,
						100
					),
					'total' => [
						'type' => 'integer',
						'minimum' => 0
					],
					'limit' => ['type' => 'integer'],
					'offset' => ['type' => 'integer'],
					'has_more' => ['type' => 'boolean'],
					'next_offset' => $count
				]
			),
			'xrm_structure_impact' => self::object(
				$ok + [
					'operation' => [
						'enum' => array_map(
							static fn(string $op): string => 'xrm_' . $op,
							IEntityStructureAdministrationService::MUTATIONS
						)
					]
				] + $identity + [
					'before' => $definition,
					'after' => $definition,
					'impact' => $impact,
					'blockers' => $strings
				]
			)
		];
		foreach (IEntityStructureAdministrationService::MUTATIONS as $operation) {
			$name = 'xrm_' . $operation;
			$outcome = str_ends_with(
				$operation,
				'_create'
			) ? ['created'] : (str_ends_with(
				$operation,
				'_delete'
			) ? ['deleted'] : [
				'updated',
				'unchanged'
			]);
			$out[$name] = self::object(
				$ok + ['operation' => ['const' => $name]] + $identity + [
					'outcome' => ['enum' => $outcome],
					'definition' => $definition,
					'impact' => $impact
				]
			);
		}
		return $out;
	}

	private function requireArguments(string $name, array $arguments): void {
		if (!$this->isAvailable()) throw new \DomainException($this->text('denied'));
		$operation = $this->operations()[$name] ?? null;
		if ($operation === null || !(new JsonSchemaValidator())->validate(
			$arguments,
			$operation[1]
		)['valid']) throw new \InvalidArgumentException($this->text('invalid_arguments'));
	}

	private function prepare(string $name, array $arguments): array {
		$this->requireArguments($name, $arguments);
		$operation = substr($name, 4);
		if (!in_array(
			$operation,
			IEntityStructureAdministrationService::MUTATIONS,
			true
		)) throw new \InvalidArgumentException($this->text('invalid_arguments'));
		return $this->structure->prepareStructureMutation($operation, $arguments);
	}

	private function requireUnblocked(array $plan): void {
		if ($plan['blockers']) throw new \DomainException($this->text('blocked'));
	}

	private function publicPlan(array $plan): array {
		unset($plan['actor'], $plan['fingerprint']);
		$plan['operation'] = 'xrm_' . $plan['operation'];
		return ['ok' => true] + $plan;
	}

	public function captureMutationCommitSnapshot(
		AgentAction $action,
		string $actionFingerprint,
		IAgentContext $context
	): AgentMutationCommitSnapshot {
		try {
			$plan = $this->prepare($action->getName(), $action->getInput());
		} catch (\DomainException $e) {
			throw new \DomainException($this->text('denied'), 0, $e);
		}
		$this->requireUnblocked($plan);
		return new AgentMutationCommitSnapshot(
			$action->getId(),
			$actionFingerprint,
			['actor' => $plan['actor']],
			['state' => $plan['fingerprint']],
			'',
			['review' => $this->publicPlan($plan)]
		);
	}

	public function getActionReview(
		AgentAction $action,
		AgentMutationCommitSnapshot $snapshot,
		IAgentContext $context
	): AgentActionReview {
		if (!$this->isAvailable()) throw new \DomainException($this->text('denied'));
		$review = $snapshot->getMetadata()['review'] ?? null;
		if ($snapshot->getActionId() !== $action->getId() || !is_array($review) || ($review['operation'] ?? null) !== $action->getName()) throw new \InvalidArgumentException($this->text('conflict'));
		$impact = [];
		foreach ($review['impact'] as $key => $value) {
			if ($key === 'warnings') $value = array_map(
				fn(string $code): string => $this->text('warning_' . $code),
				$value
			);
			$impact[$this->text($key)] = $value;
		}
		return new AgentActionReview(
			$this->text($action->getName()),
			$this->text('review_message'),
			[
				$this->text('identifier') => $review['identifier'],
				$this->text('before') => $review['before'],
				$this->text('after') => $review['after'],
				$this->text('impact') => $impact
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
			if ($plan['blockers'] || ($snapshot->getResourceVersions()['state'] ?? null) !== $plan['fingerprint']) return AgentMutationCommitDecision::deny(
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
		if (!in_array(substr($name, 4), IEntityStructureAdministrationService::MUTATIONS, true)) {
			try {
				return match ($name) {
					'xrm_structure_help' => $this->help($arguments),
					'xrm_structure_check' => ['ok' => true] + $this->structure->checkStructure($arguments),
					'xrm_structure_impact' => $this->publicPlan(
						$this->prepare(
							$arguments['operation'],
							$arguments['arguments']
						)
					)
				};
			} catch (\DomainException $e) {
				throw new \DomainException($this->text('denied'), 0, $e);
			}
		}
		$validated = $this->validated;
		$this->validated = null;
		if ($validated === null || $validated['context'] !== $context || $validated['action']->getName() !== $name || $validated['action']->getInput() !== $arguments || (AgentToolAuditContext::read($context)['call_id'] ?? null) !== $validated['action']->getId()) throw new \DomainException($this->text('denied'));
		try {
			$result = $this->structure->commitStructureMutation(
				substr(
					$name,
					4
				),
				$arguments,
				$validated['snapshot']->getResourceVersions()['state']
			);
			return $this->publicPlan($result);
		} catch (\DomainException $e) {
			throw new \DomainException($this->text('conflict'), 0, $e);
		} catch (\Throwable $e) {
			error_log('XRM native structure mutation failed: ' . $e::class);
			throw new \RuntimeException($this->text('failed'), 0, $e);
		}
	}

	private function help(array $arguments): array {
		$options = $this->structure->getStructureOptions();
		$functions = [];
		foreach ($this->operations() as $name => [$description, $parameters]) {
			if (isset($arguments['function']) && $arguments['function'] !== $name) continue;
			$row = compact('name', 'description');
			if (isset($arguments['function'])) $row += [
				'input_schema' => $parameters,
				'output_schema' => $this->getOutputSchemas()[$name]
			];
			$functions[] = $row;
		}
		return ['ok' => true, 'functions' => $functions] + $options + [
			'guidance' => [
				'Use xrm_catalog to discover existing native structure definitions and xrm_structure_check for administrative diagnostics.',
				'Module membership is native type and ALL required system tags. Additional workflow tags are permitted; a system tag definition or scope assignment alone does not make it required by a module. Usage-only tag diagnostics return a global count; use xrm_catalog to discover readable tag names.',
				'Use xrm_structure_impact before changing definitions. Counts are global administrative counts, not content-read permission. Prepare dependent operations after their predecessor commits.',
				'All mutations require native administration rights and existing MissionBay approval. Structure changes do not create or edit entry contents. No automatic rename, schema creation, raw SQL or physical table deletion.',
				'Prepared types are registered schema candidates; physical existence and emptiness are verified when preparing registration. External application dependencies cannot be fully enumerated.'
			]
		];
	}
}
