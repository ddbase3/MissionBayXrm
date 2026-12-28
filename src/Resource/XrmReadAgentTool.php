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
use Base3\CoreFoundation\Api\IOutputSchemaProvider;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Authorization\Dto\ResourceReference;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\ResourceFoundation\Api\IEntityReadService;
use Base3\ResourceFoundation\Api\IEntitySystemTagCatalog;
use Base3\ResourceFoundation\Api\IEntityTypeCatalog;
use Base3\MissionBay\Api\IAgentTool;
use Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator;
use Base3\MissionBay\Resource\AbstractAgentResource;
use Base3\ResourceFoundation\Api\IEntityActivityService;
use Base3\ResourceFoundation\Api\IEntityFileService;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\ResourceFoundation\Api\IEntityTagService;
use Base3\ResourceFoundation\Api\IEntityUserDataService;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\ResourceFoundation\Model\EntityFieldPolicy;

/**
 * Live native XRM read operations. Query execution and selection belong to Memora.
 */
final class XrmReadAgentTool extends AbstractAgentResource implements IAgentTool, IOutputSchemaProvider {

	private const MAX_FILE_BYTES = 65536;
	private const CATALOG_AREAS = [
		'types',
		'modules',
		'scopes',
		'system_tags',
		'fields',
		'metadata',
		'relations',
		'tag_entries'
	];
	private const DEFAULT_INCLUDE = ['data', 'system_tags', 'metadata'];

	public function __construct(
		private readonly ?IEntityReadService $entries,
		private readonly ?IEntityStructureService $structure,
		private readonly ?IEntityTypeCatalog $typeCatalog,
		private readonly ?IEntityTagService $tags,
		private readonly ?IEntitySystemTagCatalog $tagCatalog,
		private readonly ?IEntityActivityService $activity,
		private readonly ?IEntityFileService $files,
		private readonly ?IAuthorizationService $authorization,
		private readonly ITranslation $translation,
		private readonly ?IEntityUserDataService $userData,
		private readonly ?IUsermanager $users,
		?string $id = null
	) {
		parent::__construct($id);
	}

	public static function getName(): string { return 'xrmreadagenttool'; }

	public function getDescription(): string {
		return $this->translation->translate('AgentResourceTypes', self::getName(), 'description');
	}

	private function isAvailable(): bool {
		return $this->entries !== null &&
			$this->structure !== null &&
			$this->typeCatalog !== null &&
			$this->tags !== null &&
			$this->tagCatalog !== null &&
			$this->activity !== null &&
			$this->files !== null &&
			$this->authorization !== null &&
			$this->userData !== null &&
			$this->users !== null;
	}

	public function getToolDefinitions(): array {
		if (!$this->isAvailable()) return [];
		$string = ['type' => 'string', 'minLength' => 1, 'maxLength' => 512];
		$id = ['type' => 'integer', 'minimum' => 1];
		$uuid = ['type' => 'string', 'pattern' => '^[0-9A-Fa-f]{32}$'];
		$ids = self::listSchema($id, 100);
		$uuids = self::listSchema($uuid, 100);
		$query = $this->querySchema();
		$page = [
			'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20],
			'offset' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000000, 'default' => 0]
		];
		$selection = $page + [
			'include' => self::listSchema(
				[
					'type' => 'string',
					'enum' => [
						'data',
						'system_tags',
						'metadata',
						'access'
					]
				],
				4
			) + ['description' => 'Legacy full record shape with these loaded sections. Do not combine with fields.'],
			'fields' => self::listSchema(
				$string,
				50
			) + ['description' => 'Exact compact projection. entry_id, entry_uuid and type always present. Select name, archive, dellock, created, changed, etag, system_tags, access, data.FIELD, metadata.KEY or a whole section. Unselected top-level fields omitted. Do not combine fields and include. Use catalog to discover typed fields.'],
			'order' => self::listSchema(
				self::objectSchema(
					[
						'field' => $string,
						'direction' => [
							'enum' => [
								'asc',
								'desc'
							]
						]
					],
					['field']
				),
				3
			),
			'include_count' => ['type' => 'boolean', 'default' => false]
		];
		$operations = [
			'xrm_help' => [
				'Explains the actual read functions, query grammar, output contracts and program-loop interoperability. Call xrm_catalog to discover native modules, fields and tag meanings.',
				self::objectSchema(
					['function' => $string],
					[]
				)
			],
			'xrm_catalog' => [
				'Discover installed XRM types, modules, scopes, structural system tags and their meanings, fields, readable metadata keys, relation types and separate tag entries. Never invent module or tag names. For fields specify type; for relations specify a source entry ID or UUID.',
				self::objectSchema(
					$page + [
						'area' => ['enum' => self::CATALOG_AREAS],
						'text' => $string,
						'type' => $string,
						'scope' => $string,
						'module' => $string,
						'query' => $query,
						'source_ids' => $ids,
						'source_uuids' => $uuids
					],
					['area']
				)
			],
			'xrm_search' => [
				'Search and collect live native entries with exact module, type, structural tag, content, metadata, date and relationship filters. No vector index. Discover field and module semantics via xrm_catalog. Use native modules and structural system tags to classify entries, not keyword guesses. Prefer fields:["name"] or fields:[] for compact results. Results contain native entry_id and entry_uuid; use these in retrieval filters entry_id or entry_uuid with operator in. Do not send an empty retrieval filter when no entries match.',
				self::objectSchema(
					$selection + ['query' => $query],
					[]
				)
			],
			'xrm_get' => [
				'Read live entries by native entry_ids or entry_uuids, including those copied from retrieval hit context. Never use retrieval_ref as an entry ID. Both provided lists intersect. Defaults to all archive states and includes data, metadata and system tags. Prefer fields to read only needed values.',
				self::objectSchema(
					$selection + [
						'entry_ids' => $ids,
						'entry_uuids' => $uuids
					],
					[]
				)
			],
			'xrm_relations' => [
				'Find readable entries connected to the specified source_ids or source_uuids. These are native XRM IDs from search, get or retrieval context, not chunk references. query constrains returned entries; use modules for known domain objects and fields for compact results. via is an ordered list of intermediate entry queries starting at the source, up to two intermediate hops. No implicit parent/child relation or hidden entries. For a path, follow each hop using its returned IDs.',
				self::objectSchema(
					$selection + [
						'source_ids' => $ids,
						'source_uuids' => $uuids,
						'query' => $query,
						'via' => self::listSchema(
							$query,
							2
						)
					],
					[]
				)
			],
			'xrm_count' => [
				'Count distinct readable XRM entries before pagination using the exact same query as xrm_search.',
				self::objectSchema(
					['query' => $query],
					[]
				)
			],
			'xrm_aggregate' => [
				'Aggregate readable XRM entries using the same query. group_by supports up to two scalar fields, created_month, changed_month, or one system_tag or metadata_key (count only). Typed measures require exactly one type in query.types. No model-side counting of truncated lists.',
				self::objectSchema(
					$page + [
						'query' => $query,
						'group_by' => self::listSchema(
							$string,
							2
						),
						'operation' => [
							'enum' => [
								'count',
								'sum',
								'min',
								'max',
								'avg'
							]
						],
						'field' => $string
					],
					[
						'group_by',
						'operation'
					]
				)
			],
			'xrm_activity' => [
				'Read recent native comments or activity logs of one readable entry. No write operation. has_more indicates additional records beyond the requested recent limit.',
				self::objectSchema(
					[
						'entry_id' => $id,
						'kind' => [
							'enum' => [
								'comments',
								'logs'
							]
						],
						'limit' => $page['limit']
					],
					[
						'entry_id',
						'kind'
					]
				)
			],
			'xrm_user_data_get' => [
				'Read personal entry data for the current authenticated native user only; requires readable entry. Optional keys select specific names. Personal data is not shared entry metadata.',
				self::objectSchema(
					[
						'entry_id' => $id,
						'keys' => self::listSchema(
							$string,
							100
						)
					],
					['entry_id']
				)
			],
			'xrm_file' => [
				'Read native file entry metadata, or explicitly request bounded UTF-8 text or base64 content (maximum 65536 bytes). File storage paths are never returned.',
				self::objectSchema(
					[
						'entry_id' => $id,
						'encoding' => [
							'enum' => [
								'metadata',
								'text',
								'base64'
							]
						]
					],
					['entry_id']
				)
			]
		];
		$out = [];
		foreach ($operations as $name => [$description, $parameters]) $out[] = [
			'type' => 'function',
			'category' => 'xrm',
			'tags' => ['xrm', 'memora', 'read'],
			'readOnlyHint' => true,
			'mutation' => false,
			'requiresApproval' => false,
			'function' => ['name' => $name, 'description' => $description, 'parameters' => $parameters]
		];
		return $out;
	}

	private function querySchema(): array {
		$string = ['type' => 'string', 'minLength' => 1, 'maxLength' => 512];
		$strings = self::listSchema($string, 100);
		$condition = self::objectSchema(
			[
				'and' => self::listSchema(
					['type' => 'object'],
					12
				),
				'or' => self::listSchema(
					['type' => 'object'],
					12
				),
				'not' => ['type' => 'object'],
				'field' => $string,
				'type' => $string,
				'operator' => [
					'enum' => [
						'eq',
						'ne',
						'gt',
						'gte',
						'lt',
						'lte',
						'in',
						'contains',
						'prefix',
						'keyword',
						'phrase',
						'exists'
					]
				],
				'value' => [
					'type' => [
						'string',
						'integer',
						'number',
						'boolean',
						'array',
						'null'
					]
				],
				'path' => self::listSchema(
					$string,
					8
				)
			],
			[]
		);
		return self::objectSchema(
			[
				'entry_ids' => self::listSchema(['type' => 'integer', 'minimum' => 1], 100),
				'entry_uuids' => self::listSchema(
					[
						'type' => 'string',
						'pattern' => '^[0-9A-Fa-f]{32}$'
					],
					100
				),
				'types' => $strings,
				'modules' => $strings,
				'system_tags_all' => $strings,
				'system_tags_any' => $strings,
				'system_tags_none' => $strings,
				'archive' => ['enum' => ['all', 'none', 'archived'], 'default' => 'all'],
				'search' => self::objectSchema(
					[
						'query' => $string,
						'mode' => [
							'enum' => [
								'auto',
								'phonetic',
								'keyword',
								'contains',
								'exact',
								'phrase',
								'prefix'
							]
						],
						'required_terms' => self::listSchema(
							$string,
							16
						),
						'any_terms' => self::listSchema(
							$string,
							16
						),
						'excluded_terms' => self::listSchema(
							$string,
							16
						)
					],
					[]
				),
				'where' => $condition + ['description' => 'One field/operator/value condition, or one and/or/not expression containing conditions. Native fields entry_id, entry_uuid, name, type, archive, dellock, created, changed; data.FIELD with type or a single query.types; metadata.KEY with optional path. Max depth 4.'],
				'related' => self::listSchema(
					self::objectSchema(
						[
							'operator' => [
								'enum' => [
									'exists',
									'not_exists'
								]
							],
							'query' => [
								'type' => 'object',
								'description' => 'Same native criteria recursively; at most three relationship hops.'
							]
						],
						['query']
					),
					8
				)
			],
			[]
		);
	}

	public function getOutputSchemas(): array {
		$string = ['type' => 'string'];
		$integer = ['type' => 'integer'];
		$boolean = ['type' => 'boolean'];
		$nullable = ['type' => ['string', 'null']];
		$map = ['type' => ['object', 'null']];
		$strings = self::listSchema($string);
		$recordFields = [
			'entry_id' => [
				'type' => 'integer',
				'minimum' => 1
			],
			'entry_uuid' => [
				'type' => 'string',
				'pattern' => '^[0-9A-F]{32}$'
			],
			'type' => $string,
			'name' => $nullable,
			'archive' => $boolean,
			'dellock' => $boolean,
			'created' => $nullable,
			'changed' => $nullable,
			'etag' => $nullable,
			'data' => $map,
			'metadata' => $map,
			'system_tags' => [
				'anyOf' => [
					$strings,
					['type' => 'null']
				]
			],
			'access' => [
				'enum' => [
					'view',
					'edit',
					'none',
					null
				]
			]
		];
		$record = self::objectSchema($recordFields);
		$projectedRecord = self::objectSchema($recordFields, ['entry_id', 'entry_uuid', 'type']);
		$page = [
			'limit' => $integer,
			'offset' => $integer,
			'has_more' => $boolean,
			'next_offset' => [
				'type' => [
					'integer',
					'null'
				]
			]
		];
		$entryPage = $page + [
			'items' => self::listSchema($projectedRecord),
			'total' => [
				'type' => [
					'integer',
					'null'
				]
			]
		];
		$aggregate = self::objectSchema(
			[
				'group' => ['type' => 'object'],
				'entry_count' => $integer,
				'value' => [
					'type' => [
						'integer',
						'number',
						'null'
					]
				]
			]
		);
		$field = self::objectSchema(
			[
				'field' => $string,
				'type' => $string,
				'description' => $string,
				'nullable' => $boolean,
				'operators' => $strings
			]
		);
		$typeDescription = self::objectSchema(
			[
				'lang_id' => $integer,
				'name' => $string,
				'description' => $string
			]
		);
		$catalog = [
			'types' => self::objectSchema(
				[
					'type' => $string,
					'descriptions' => self::listSchema($typeDescription)
				]
			),
			'modules' => self::objectSchema(
				[
					'module' => $string,
					'type' => $string,
					'description' => $string,
					'single' => $boolean,
					'system_tags_all' => $strings,
					'scopes' => $strings
				]
			),
			'scopes' => self::objectSchema(
				[
					'scope' => $string,
					'description' => $string,
					'modules' => $strings
				]
			),
			'system_tags' => self::objectSchema(
				[
					'tag' => $string,
					'description' => $nullable,
					'modules' => $strings,
					'scopes' => $strings,
					'entry_count' => $integer
				]
			),
			'fields' => $field,
			'metadata' => self::objectSchema(['key' => $string, 'entry_count' => $integer]),
			'relations' => self::objectSchema(['type' => $string, 'entry_count' => $integer]),
			'tag_entries' => $record
		];
		$catalogVariants = [];
		foreach ($catalog as $area => $item) $catalogVariants[] = self::objectSchema(
			[
				'ok' => ['const' => true],
				'area' => ['const' => $area]
			] + $page + [
				'items' => self::listSchema($item),
				'total' => [
					'type' => [
						'integer',
						'null'
					]
				]
			]
		);
		$error = self::objectSchema(['ok' => ['const' => false], 'error_code' => $string, 'error' => $string]);
		$wrap = static fn(array $props): array => [
			'anyOf' => [
				self::objectSchema(['ok' => ['const' => true]] + $props),
				$error
			]
		];
		$contract = self::objectSchema(
			[
				'name' => $string,
				'description' => $string,
				'input_schema' => ['type' => 'object'],
				'output_schema' => ['type' => 'object']
			]
		);
		$activity = self::objectSchema(
			[
				'id' => $integer,
				'entry_id' => $integer,
				'user_id' => $integer,
				'datetime' => $nullable,
				'text' => $string,
				'parent_id' => [
					'type' => [
						'integer',
						'null'
					]
				]
			]
		);
		return [
			'xrm_help' => $wrap(['functions' => self::listSchema($contract), 'guidance' => $strings]),
			'xrm_catalog' => ['anyOf' => [...$catalogVariants, $error]],
			'xrm_search' => $wrap($entryPage),
			'xrm_get' => $wrap($entryPage),
			'xrm_relations' => $wrap($entryPage),
			'xrm_count' => $wrap(['total' => $integer]),
			'xrm_aggregate' => $wrap(
				$page + [
					'items' => self::listSchema($aggregate),
					'operation' => $string,
					'group_by' => $strings
				]
			),
			'xrm_activity' => $wrap(
				[
					'entry_id' => $integer,
					'kind' => [
						'enum' => [
							'logs',
							'comments'
						]
					],
					'items' => self::listSchema($activity),
					'limit' => $integer,
					'has_more' => $boolean
				]
			),
			'xrm_user_data_get' => $wrap(['entry_id' => $integer, 'user_data' => ['type' => 'object']]),
			'xrm_file' => $wrap(
				[
					'entry' => $record,
					'encoding' => [
						'enum' => [
							'metadata',
							'text',
							'base64'
						]
					],
					'content' => $nullable,
					'bytes' => [
						'type' => [
							'integer',
							'null'
						]
					]
				]
			)
		];
	}

	public function callTool(string $name, array $arguments, IAgentContext $context): array {
		if (!$this->isAvailable()) return $this->error('read_failed', 'Native XRM read failed. No successful result is available.');
		foreach ($this->getToolDefinitions() as $definition) {
			if ($definition['function']['name'] === $name) {
				if (!(new JsonSchemaValidator())->validate(
					$arguments,
					$definition['function']['parameters']
				)['valid']) return $this->error(
					'invalid_arguments',
					'Arguments do not match the input contract. Call xrm_help for details.'
				);
				try {
					$out = match ($name) {
						'xrm_help' => $this->help($arguments),
						'xrm_catalog' => $this->catalog($arguments),
						'xrm_search' => $this->search($arguments['query'] ?? [], $arguments),
						'xrm_get' => $this->search(
							$this->identities(
								$arguments,
								'entry'
							),
							$arguments,
							self::DEFAULT_INCLUDE
						),
						'xrm_relations' => $this->search(
							$this->relatedQuery($arguments),
							$arguments
						),
						'xrm_count' => ['total' => $this->entries->countReadEntries($arguments['query'] ?? [])],
						'xrm_aggregate' => $this->aggregate($arguments),
						'xrm_activity' => $this->readActivity($arguments),
						'xrm_file' => $this->readFile($arguments),
						'xrm_user_data_get' => $this->readUserData($arguments)
					};
					return ['ok' => true] + $out;
				} catch (\InvalidArgumentException $e) {
					return $this->error('invalid_query', $e->getMessage());
				} catch (\LengthException $e) {
					return $this->error(
						'read_limit',
						'Requested data exceeds the bounded read limit. Narrow the request.'
					);
				} catch (\DomainException $e) {
					return $this->error(
						'not_readable',
						'The requested entry or content is not available to the current actor.'
					);
				} catch (\Throwable $e) {
					return $this->error(
						'read_failed',
						'Native XRM read failed. No successful result is available.'
					);
				}
			}
		}
		throw new \InvalidArgumentException('Unsupported XRM read function.');
	}

	private function search(array $criteria, array $args, array $defaultInclude = ['system_tags']): array {
		if (array_key_exists(
			'fields',
			$args
		) && array_key_exists(
			'include',
			$args
		)) throw new \InvalidArgumentException('Use fields or include, not both.');
		$fields = $args['fields'] ?? null;
		return $this->entries->searchReadEntries(
			$criteria,
			$fields === null ? ($args['include'] ?? $defaultInclude) : [],
			$args['order'] ?? [],
			$args['limit'] ?? 20,
			$args['offset'] ?? 0,
			$args['include_count'] ?? false,
			$fields
		);
	}

	private function identities(array $args, string $prefix): array {
		$out = [];
		foreach ([
			'ids',
			'uuids'
		] as $kind) if (array_key_exists(
			$prefix . '_' . $kind,
			$args
		)) $out['entry_' . $kind] = $args[$prefix . '_' . $kind];
		if (!$out) throw new \InvalidArgumentException('Specify at least one native entry ID or UUID list.');
		return $out;
	}

	private function relatedQuery(array $args): array {
		$peer = $this->identities($args, 'source');
		foreach ($args['via'] ?? [] as $via) {
			$via['related'][] = ['operator' => 'exists', 'query' => $peer];
			$peer = $via;
		}
		$query = $args['query'] ?? [];
		$query['related'][] = ['operator' => 'exists', 'query' => $peer];
		return $query;
	}

	private function aggregate(array $args): array {
		return [
			'operation' => $args['operation'],
			'group_by' => $args['group_by']
		] + $this->entries->aggregateReadEntries(
			$args['query'] ?? [],
			$args['group_by'],
			$args['operation'],
			$args['field'] ?? null,
			$args['limit'] ?? 20,
			$args['offset'] ?? 0
		);
	}

	private function requireRead(int $id): void {
		if (!$this->authorization->decide(
			new AuthorizationRequest(
				'xrm',
				Permission::for('entry', 'view'),
				new ResourceReference(
					'xrm',
					'entry',
					$id
				)
			)
		)->isAllowed()) throw new \DomainException('Not readable.');
	}

	private function readActivity(array $args): array {
		$id = $args['entry_id'];
		$this->requireRead($id);
		$limit = $args['limit'] ?? 20;
		$kind = $args['kind'];
		$options = ['limit' => $limit + 1, 'reverse' => true];
		$rows = $kind === 'comments' ? $this->activity->getComments(
			$id,
			$options
		) : $this->activity->getLogs(
			$id,
			$options
		);
		$this->requireRead($id);
		$items = [];
		foreach (array_slice($rows, 0, $limit) as $row) $items[] = [
			'id' => (int)$row['id'],
			'entry_id' => $id,
			'user_id' => (int)$row['user_id'],
			'datetime' => isset($row['datetime']) ? (string)$row['datetime'] : null,
			'text' => (string)($row[$kind === 'comments' ? 'comment' : 'action'] ?? ''),
			'parent_id' => isset($row['parent_id']) ? (int)$row['parent_id'] : null
		];
		return [
			'entry_id' => $id,
			'kind' => $kind,
			'items' => $items,
			'limit' => $limit,
			'has_more' => count($rows) > $limit
		];
	}

	private function readUserData(array $args): array {
		$id = $args['entry_id'];
		$user = $this->users->getUser();
		if (!$user || !ctype_digit((string)$user->id) || (int)$user->id <= 1) throw new \DomainException('Not readable.');
		$actor = (int)$user->id;
		$this->requireRead($id);
		$data = $this->userData->getUserData($id, $actor);
		if (isset($args['keys'])) $data = array_intersect_key($data, array_flip($args['keys']));
		$this->requireRead($id);
		if ((int)($this->users->getUser()?->id ?? 0) !== $actor) throw new \DomainException('Not readable.');
		return ['entry_id' => $id, 'user_data' => EntityFieldPolicy::redactJson((object)$data)];
	}

	private function readFile(array $args): array {
		$id = $args['entry_id'];
		$this->requireRead($id);
		$page = $this->entries->searchReadEntries(
			[
				'entry_ids' => [$id],
				'types' => ['file']
			],
			self::DEFAULT_INCLUDE,
			[],
			1,
			0
		);
		$entry = $page['items'][0] ?? null;
		if (!$entry) throw new \DomainException('Not readable.');
		$encoding = $args['encoding'] ?? 'metadata';
		$content = null;
		$bytes = null;
		if ($encoding !== 'metadata') {
			$raw = $this->files->getFileContent(
				$id,
				[
					'encoding' => 'raw',
					'archive' => 'all',
					'max_bytes' => self::MAX_FILE_BYTES
				]
			);
			if ($raw === null) throw new \DomainException('Not readable.');
			$bytes = strlen($raw);
			if ($bytes > self::MAX_FILE_BYTES) throw new \LengthException('File too large.');
			if ($encoding === 'text' && !preg_match(
				'//u',
				$raw
			)) throw new \InvalidArgumentException('File is not UTF-8 text. Request base64 explicitly.');
			$content = $encoding === 'base64' ? base64_encode($raw) : $raw;
		}
		$this->requireRead($id);
		return ['entry' => $entry, 'encoding' => $encoding, 'content' => $content, 'bytes' => $bytes];
	}

	private function help(array $args): array {
		$schemas = $this->getOutputSchemas();
		$functions = [];
		foreach ($this->getToolDefinitions() as $definition) {
			$function = $definition['function'];
			$name = $function['name'];
			if (isset($args['function']) && $args['function'] !== $name) continue;
			$functions[] = [
				'name' => $name,
				'description' => $function['description'],
				'input_schema' => (object)$function['parameters'],
				'output_schema' => (object)$schemas[$name]
			];
		}
		if (!$functions) throw new \InvalidArgumentException('Unknown XRM function.');
		return [
			'functions' => $functions,
			'guidance' => [
				'Catalog filters: types/fields accept type and text; modules accept type, module, scope and text; scopes accept scope and text; system_tags accept type, module, scope, text and query; metadata accepts type, module and query; relations accepts type, module, query and source IDs/UUIDs; tag_entries accepts type, module, text and query. System tag counts honor query; structural definitions can have zero matches.',
				'Use xrm_catalog to discover the installed types, modules, fields, system tags and meanings. Module matching is native type plus all assigned system tags. System tags are not connected entries of type tag.',
				'All criteria combine with AND; types, modules and ID lists match any listed value; system_tags_all/any/none have their explicit meanings. An explicitly empty list never broadens a query. Archive all includes active and archived entries; none means active only; archived means archived only. Current native read rights always apply, independently of UI profiles.',
				'Search auto uses native phonetics plus tag/type meaning branches; phonetic uses Cologne index only. Keyword requires all words, phrase requires contiguous words in one readable source field, exact matches a field, contains matches a literal substring, prefix matches field start. Required, any and excluded terms use keyword semantics.',
				'Where: {field:"created",operator:"gte",value:"2026-01-01 00:00:00"}; combine {and:[...]} / {or:[...]} / {not:{...}}. For data.FIELD specify its type in the condition or a single query.types. Metadata KEY scalar comparisons use valid JSON; path is an optional list of object keys. No SQL or raw DataHawk input. Native times are not timezone-converted.',
				'Related: [{operator:"exists",query:{modules:["actual_module"]}}]. Repeat with another constraint for AND; not_exists checks the absence of readable matching neighbors. Nest query.related for up to three hops. No relation direction or label is invented.',
				'Page items always have entry_id, entry_uuid and type. Without fields, the legacy full record shape remains, including null for unrequested sections. With fields, only identities and requested fields are returned. fields:["name","data.country"] returns name plus data:{country:...}; missing or unavailable requested payload and metadata keys are null. fields:[] returns identities only. Discover fields via xrm_catalog. Do not combine fields with include. Empty items with ok:true are valid; ok:false is an error, not no matches. Offset pagination is not a snapshot of concurrent writes.',
				'For program calls check result.status === "success" and result.output.ok before reading items/results. Use xrm_count or include_count for exact counts; prefer native modules, tags and relation filters over loading/filtering entire data sets. For paging, request only needed fields, use has_more and next_offset, and return a compact summary. Retrieval to live: take hit.context.entry_id or entry_uuid and call xrm_get or xrm_relations. Live to retrieval: use items.map(x => x.entry_id) as the value of {field:"entry_id",operator:"in",value:ids}, only if ids.length > 0. Keep native collection and installation identity consistent. Retrieval_ref is a chunk reference only.',
				'Retrieval may be older than live Memora. Recheck current entry status and access where relevant. Catalog and entry queries are live, not vector search. No writes or credential fields are exposed.'
			]
		];
	}

	private function catalog(array $args): array {
		$area = $args['area'];
		$allowed = match ($area) {
			'types' => ['type', 'text'], 'fields' => ['type', 'text'],
			'modules' => ['type', 'module', 'scope', 'text'], 'scopes' => ['scope', 'text'],
			'system_tags' => ['type', 'module', 'scope', 'text', 'query'],
			'metadata' => [
				'type',
				'module',
				'query'
			], 'relations' => [
				'type',
				'module',
				'query',
				'source_ids',
				'source_uuids'
			],
			'tag_entries' => ['type', 'module', 'text', 'query']
		};
		if (array_diff(
			array_keys($args),
			[
				'area',
				'limit',
				'offset',
				...$allowed
			]
		)) throw new \InvalidArgumentException('Catalog filter not supported for this area. Call xrm_help.');
		$criteria = $args['query'] ?? [];
		if (isset($args['type'])) $criteria = $this->narrow($criteria, 'types', [$args['type']]);
		if (isset($args['module'])) $criteria = $this->narrow($criteria, 'modules', [$args['module']]);
		if ($area === 'tag_entries') {
			$criteria = $this->narrow($criteria, 'types', ['tag']);
			if (isset($args['text'])) {
				if (isset($criteria['search'])) throw new \InvalidArgumentException('Use text or query.search for tag entries, not both.');
				$criteria['search'] = ['query' => $args['text'], 'mode' => 'contains'];
			}
			return ['area' => $area] + $this->search(
				$criteria,
				$args + ['include_count' => true],
				[
					'data',
					'system_tags'
				]
			);
		}
		if ($area === 'metadata' || $area === 'relations') {
			if ($area === 'relations') $criteria = $this->relatedQuery(
				array_replace(
					$args,
					['query' => $criteria]
				)
			);
			$group = $area === 'metadata' ? 'metadata_key' : 'type';
			$page = $this->entries->aggregateReadEntries(
				$criteria,
				[$group],
				'count',
				null,
				$args['limit'] ?? 20,
				$args['offset'] ?? 0
			);
			$page['items'] = array_map(
				static fn(array $row): array => [
					($group === 'type' ? 'type' : 'key') => (string)$row['group']->{$group},
					'entry_count' => $row['entry_count']
				],
				$page['items']
			);
			return ['area' => $area, 'total' => null] + $page;
		}
		if ($area === 'fields') {
			if (!isset($args['type'])) throw new \InvalidArgumentException('Specify a type for the field catalog.');
			return $this->catalogPage($area, $this->entries->getReadFields($args['type']), $args);
		}
		$types = [];
		foreach ($this->structure->getTypes() as $row) if ((int)$row['id'] > 1 && (string)$row['alias'] !== '') $types[(int)$row['id']] = [
			'type' => (string)$row['alias'],
			'descriptions' => []
		];
		if ($area === 'types') {
			foreach ($this->typeCatalog->getTypeDescriptions() as $row) if (isset($types[(int)$row['type_id']])) $types[(int)$row['type_id']]['descriptions'][] = [
				'lang_id' => (int)$row['lang_id'],
				'name' => (string)$row['name'],
				'description' => (string)($row['description'] ?? '')
			];
			return $this->catalogPage(
				$area,
				array_values(
					array_filter(
						$types,
						static fn(array $item): bool => !isset($args['type']) || $item['type'] === $args['type']
					)
				),
				$args
			);
		}
		$moduleTags = [];
		foreach ($this->tags->getModuleTags() as $row) $moduleTags[$row['module']][] = (string)$row['tag'];
		$moduleScopes = [];
		$scopeModules = [];
		foreach ($this->structure->getScopeModules() as $row) {
			$moduleScopes[$row['module']][] = (string)$row['scope'];
			$scopeModules[$row['scope']][] = (string)$row['module'];
		}
		if ($area === 'modules') {
			$items = [];
			foreach ($this->structure->getModules() as $row) {
				$type = $types[(int)$row['type_id']]['type'] ?? null;
				$module = (string)$row['module'];
				if ($type === null || (isset($args['module']) && $args['module'] !== $module) || (isset($args['type']) && $args['type'] !== $type) || (isset($args['scope']) && !in_array(
					$args['scope'],
					$moduleScopes[$module] ?? [],
					true
				))) continue;
				$items[] = [
					'module' => $module,
					'type' => $type,
					'description' => (string)($row['description'] ?? ''),
					'single' => (bool)$row['single'],
					'system_tags_all' => $moduleTags[$module] ?? [],
					'scopes' => $moduleScopes[$module] ?? []
				];
			}
			return $this->catalogPage($area, $items, $args);
		}
		if ($area === 'scopes') {
			$items = [];
			foreach ($this->structure->getScopes() as $row) if (!isset($args['scope']) || $args['scope'] === $row['scope']) $items[] = [
				'scope' => (string)$row['scope'],
				'description' => (string)($row['description'] ?? ''),
				'modules' => $scopeModules[$row['scope']] ?? []
			];
			return $this->catalogPage($area, $items, $args);
		}
		// Definitions and explicit assignments are structural data. Undescribed tags
		// are discovered from authorized live usage, never from hidden entries.
		$definitions = $this->tagCatalog->getSystemTagDefinitions();
		foreach ($definitions as &$definition) $definition['entry_count'] = 0;
		unset($definition);
		$tag = static fn(string $name): array => [
			'tag' => $name,
			'description' => null,
			'modules' => [],
			'scopes' => [],
			'entry_count' => 0
		];
		$offset = 0;
		do {
			$page = $this->entries->aggregateReadEntries(
				$criteria,
				['system_tag'],
				'count',
				null,
				100,
				$offset
			);
			foreach ($page['items'] as $row) {
				$name = (string)$row['group']->system_tag;
				$definitions[$name] ??= $tag($name);
				$definitions[$name]['entry_count'] = $row['entry_count'];
			}
			if ($page['has_more'] && (!is_int($page['next_offset']) || $page['next_offset'] <= $offset || $page['next_offset'] > 10000)) throw new \LengthException('Too many distinct system tags. Narrow query.');
			$offset = $page['next_offset'];
		} while ($page['has_more']);
		$items = array_values(
			array_filter(
				$definitions,
				static fn(array $item): bool => (!isset($args['scope']) || in_array(
					$args['scope'],
					$item['scopes'],
					true
				)) && (!isset($args['module']) || in_array(
					$args['module'],
					$item['modules'],
					true
				) || $item['entry_count'] > 0)
			)
		);
		return $this->catalogPage($area, $items, $args);
	}

	private function narrow(array $criteria, string $key, array $values): array {
		$criteria[$key] = isset($criteria[$key]) ? array_values(
			array_intersect(
				$criteria[$key],
				$values
			)
		) : $values;
		return $criteria;
	}

	private function catalogPage(string $area, array $items, array $args): array {
		if (isset($args['text'])) $items = array_values(
			array_filter(
				$items,
				static fn(array $item): bool => preg_match(
					'/' . preg_quote(
						$args['text'],
						'/'
					) . '/iu',
					json_encode(
						$item,
						JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
					)
				) === 1
			)
		);
		$key = [
			'types' => 'type',
			'modules' => 'module',
			'scopes' => 'scope',
			'system_tags' => 'tag',
			'fields' => 'field'
		][$area];
		usort($items, static fn(array $a, array $b): int => strcmp($a[$key], $b[$key]));
		$limit = $args['limit'] ?? 20;
		$offset = $args['offset'] ?? 0;
		$total = count($items);
		$items = array_slice($items, $offset, $limit);
		$more = $offset + count($items) < $total;
		return [
			'area' => $area,
			'items' => $items,
			'total' => $total,
			'limit' => $limit,
			'offset' => $offset,
			'has_more' => $more,
			'next_offset' => $more ? $offset + count($items) : null
		];
	}

	private function error(
		string $code,
		string $message
	): array { return [
		'ok' => false,
		'error_code' => $code,
		'error' => $message
	]; }

	private static function objectSchema(array $properties, ?array $required = null): array {
		return [
			'type' => 'object',
			'properties' => $properties,
			'required' => $required ?? array_keys($properties),
			'additionalProperties' => false
		];
	}

	private static function listSchema(array $item, ?int $max = null): array {
		return ['type' => 'array', 'items' => $item] + ($max === null ? [] : ['maxItems' => $max]);
	}
}
