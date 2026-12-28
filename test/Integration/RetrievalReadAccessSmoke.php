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

use Base3\AssistantFoundation\Api\IRetrievalFilterProvider;
use Base3\AssistantFoundation\Api\IPhoneticEncoder;
use Base3\AssistantFoundation\Dto\RetrievalIndexItem;
use Base3\AssistantFoundation\Dto\RetrievalSearchRequest;
use Base3\Core\Authorization\AuthorizationMultiplexer;
use Base3\Core\Authorization\Base3System\Base3SystemAuthorizationService;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\ResourceFoundation\Api\IEntityReaderIdentity;
use Base3\Memora\Service\MemoraResourceAuthorizationService;
use Base3\Memora\Service\MemoraRoleResolver;
use Base3\MissionBay\Api\IRetrievalCollectionSchema;
use Base3\MissionBay\Context\AgentContext;
use Base3\MissionBay\Resource\AgentTool\Retrieval\RetrievalAgentTool;
use Base3\MissionBay\Retrieval\DefaultRetrievalCollectionDefinition;
use Base3\MissionBay\Retrieval\PhoneticTextMaterializer;
use Base3\MissionBay\Retrieval\Phonetic\ColognePhoneticEncoder;
use Base3\MissionBay\Retrieval\Phonetic\SoundexPhoneticEncoder;
use Base3\MissionBay\Resource\EmbeddingModel\Dummy\DummyEmbeddingModelAgentResource;
use Base3\MissionBay\Retrieval\RetrievalCollectionDefinition;
use Base3\MissionBay\Service\ConfiguredServiceRuntimeResolver;
use Base3\MissionBay\Service\RetrievalCollectionConfigRepository;
use Base3\MissionBay\Test\Service\ConversationConfigValueResolverDouble;
use Base3\MissionBay\Test\Service\ConversationSettingsStoreDouble;
use Base3\MissionBay\Test\VectorStore\QdrantVectorStoreServiceTestDouble1;
use Base3\MissionBayXrm\MissionBayXrmPlugin;
use Base3\MissionBayXrm\Resource\XrmPublicActiveVectorFilterAgentResource;
use Base3\MissionBayXrm\Retrieval\XrmRetrievalCollectionDefinition;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestClassMap;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestNativeQuery;
use Base3\MissionBayXrm\Test\Integration\RetrievalReadAccessTestEntries;
use Base3\MissionBayXrm\Test\Integration\RetrievalReadAccessTestUsermanager;

$root = dirname(__DIR__, 4);
if (!defined('DIR_PLUGIN')) define('DIR_PLUGIN', $root . '/plugin/');
if (!defined('DIR_TMP')) define('DIR_TMP', sys_get_temp_dir() . '/');
require_once $root . '/bootstrap/Autoloader.php';
Base3\Bootstrap\Autoloader::register();

$checks = 0;
function check(bool $condition, string $message): void {
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}
function point(int $pointId, int|string $entryId, int $position = 0, array $metadata = []): array {
	return [
		'id' => $pointId,
		'score' => 0.7,
		'payload' => $metadata + [
			'entry_id' => $entryId,
			'entry_uuid' => str_repeat('A', 32),
			'collection_key' => 'xrm',
			'content_uuid' => str_repeat('B', 32),
			'text' => 'Entry ' . $entryId . ' part ' . $position,
			'chunk_index' => $position,
			'num_chunks' => 2,
			'users' => [42],
			'groups' => [5],
			'tags' => ['keep'],
			'allocs' => [
				23,
				24
			]
		]
	];
}
function response(array $points, int|string|null $offset = null): array {
	return [
		'http' => 200,
		'raw' => json_encode(
			[
				'result' => [
					'points' => $points,
					'next_page_offset' => $offset
				]
			],
			JSON_THROW_ON_ERROR
		)
	];
}
function store(
	RetrievalCollectionDefinition $definition,
	array $responses,
	array &$calls
): QdrantVectorStoreServiceTestDouble1 {
	$store = new QdrantVectorStoreServiceTestDouble1($definition, $responses, $calls);
	$store->setOptions(['base_url' => 'https://qdrant.example', 'auth_type' => 'none']);
	return $store;
}
function searchRequest(string $key = 'xrm', ?array $filter = null, string $mode = 'lexical'): RetrievalSearchRequest {
	return new RetrievalSearchRequest(
		collectionKey: $key,
		query: 'example',
		mode: $mode,
		denseVector: [
			0.1,
			0.2
		],
		filterSpec: $filter,
		phoneticText: $mode === 'hybrid' ? 'phcolognev1x08615 phsoundexv1xe251' : '',
		limit: 10
	);
}
function tool(
	RetrievalCollectionDefinition $definition,
	EmbeddingRefreshTestClassMap $map,
	QdrantVectorStoreServiceTestDouble1 $store,
	array $filters = []
): RetrievalAgentTool {
	$tool = new RetrievalAgentTool(
		new ConversationConfigValueResolverDouble(),
		$definition,
		new PhoneticTextMaterializer(
			$map,
			$definition
		)
	);
	$tool->setConfig(['collectionkey' => 'xrm']);
	$embedding = new DummyEmbeddingModelAgentResource(new ConversationConfigValueResolverDouble());
	$embedding->setConfig(['dimension' => 2]);
	$tool->init(
		[
			'embedding' => [$embedding],
			'vectorstore' => [$store],
			'filters' => $filters
		],
		new AgentContext()
	);
	return $tool;
}

$container = new ServiceLocator();
$map = new EmbeddingRefreshTestClassMap($container);
$settings = new ConversationSettingsStoreDouble(
	[
		'retrieval-collection' => [
			'xrm' => [
				'backend_collection' => 'xrm_content',
				'embedding_service' => 'embed',
				'vector_store_service' => 'vector',
				'definition' => XrmRetrievalCollectionDefinition::getName()
			],
			'generic' => [
				'backend_collection' => 'generic_content',
				'embedding_service' => 'embed',
				'vector_store_service' => 'vector',
				'definition' => DefaultRetrievalCollectionDefinition::getName()
			]
		],
		'service-embedding' => [
			'embed' => [
				'serviceType' => 'embedding',
				'connection' => 'conn',
				'driver' => 'test',
				'enabled' => true,
				'options' => ['dimensions' => 2]
			]
		]
	]
);
$repository = new RetrievalCollectionConfigRepository(
	$settings,
	new ConfiguredServiceRuntimeResolver(
		\Base3\MissionBay\Test\Display\Fixture\ServiceConfigurationFixture::create(
			$settings,
			new \Base3\MissionBay\Service\ConnectionConfigurationService(
				$settings,
				$map,
				new \Base3\CoreFoundation\Settings\FixedSettingsDefinitionAvailability()
			)
		),
		$map,
		new ConversationConfigValueResolverDouble(),
		new \Base3\MissionBay\Service\ConnectionConfigurationService(
			$settings,
			$map,
			new \Base3\CoreFoundation\Settings\FixedSettingsDefinitionAvailability()
		)
	),
	$map
);
$base = new DefaultRetrievalCollectionDefinition($repository);
$users = new RetrievalReadAccessTestUsermanager();
$roles = new MemoraRoleResolver(new EmbeddingRefreshTestNativeQuery(), $users);
$entries = new RetrievalReadAccessTestEntries();
$entries->rows = [
	22 => ['id' => 22, 'access' => 'edit'],
	23 => ['id' => 23, 'access' => 'view', 'archive' => 1],
	24 => ['id' => 24, 'access' => 'none'],
	26 => ['id' => 26, 'access' => 'view']
];
$authorization = new AuthorizationMultiplexer(
	'base3',
	[
		'base3' => new Base3SystemAuthorizationService($users),
		'xrm' => new MemoraResourceAuthorizationService($entries,$users)
	]
);
$container->set(DefaultRetrievalCollectionDefinition::class, $base, IContainer::SHARED);
$container->set(IEntityReaderIdentity::class, $roles, IContainer::SHARED);
$container->set(IAuthorizationService::class, $authorization, IContainer::SHARED);
(new MissionBayXrmPlugin($container))->init();
$xrm = $container->get(XrmRetrievalCollectionDefinition::class);
$map->named[IRetrievalCollectionSchema::class] = [
	XrmRetrievalCollectionDefinition::getName() => $xrm,
	DefaultRetrievalCollectionDefinition::getName() => $base
];
$definition = new RetrievalCollectionDefinition($repository, $map);
$cologne = new ColognePhoneticEncoder();
$soundex = new SoundexPhoneticEncoder();
$map->named[IPhoneticEncoder::class] = [
	ColognePhoneticEncoder::getName() => $cologne,
	SoundexPhoneticEncoder::getName() => $soundex
];
$schema = $definition->getIndexSchema('xrm');
check($schema['dense']['size'] === 2, 'Dense dimensions must remain configured by the shared resolver.');
check(
	$schema['lexical']['options']['tokenizer'] === 'multilingual' && $schema['lexical']['options']['ascii_folding'] === true && $schema['lexical']['options']['stemmer'] === ['type' => 'none'],
	'Lexical normalization differs from ILIAS.'
);
check(json_encode($schema['lexical']['options']['stopwords']) === '{}', 'Stopwords must be an empty JSON object.');
check(
	$schema['phonetic']['name'] === 'phonetic_bm25_v1' && $schema['phonetic']['source'] === 'phonetic' && $schema['phonetic']['modifier'] === 'idf' && $schema['phonetic']['model'] === 'qdrant/bm25',
	'Missing phonetic sparse representation.'
);
check(
	json_encode($schema['lexical']['options']) === json_encode($schema['phonetic']['options']),
	'Sparse normalization diverged.'
);
check(
	$schema['phonetic_phrase'] === [
		'field' => 'phonetic_phrase_v1',
		'source' => 'phonetic_phrase'
	],
	'Missing phonetic phrase representation.'
);
check(
	$definition->getPhoneticEncoderNames('xrm') === [
		ColognePhoneticEncoder::getName(),
		SoundexPhoneticEncoder::getName()
	],
	'XRM must use both existing phonetic encoders.'
);
check(
	$definition->getPhoneticEncoderNames(
		'xrm',
		['lang' => 'de']
	) === $definition->getPhoneticEncoderNames('xrm'),
	'Index and query encoders must agree without an authoritative XRM content language.'
);
check(
	$definition->getPhoneticEncoderNames('generic') === [] && !isset($definition->getIndexSchema('generic')['phonetic']),
	'Generic collection changed.'
);
check(
	$cologne->encode('Meier') === $cologne->encode('Meyer') && $soundex->encode('Meier') === $soundex->encode('Meyer'),
	'Existing encoders do not match test names.'
);
$phrase = 'phcolognev1x' . $cologne->encode('Stefan') . ' phsoundexv1x' . strtolower($soundex->encode('Stefan'))
	. ' phcolognev1x' . $cologne->encode('Meier') . ' phsoundexv1x' . strtolower($soundex->encode('Meier'));


$expectedFields = [
	'text',
	'hash',
	'collection_key',
	'content_uuid',
	'chunktoken',
	'chunk_index',
	'num_chunks',
	'entry_uuid',
	'entry_id',
	'type_alias',
	'public',
	'archive',
	'name',
	'created',
	'changed',
	'tags',
	'allocs',
	'users',
	'groups',
	'phonetic_phrase_v1'
];
check(
	array_keys($definition->getPayloadSchema('xrm')) === $expectedFields,
	'Collection schema must not depend on business fields.'
);
$payloadSchema = $definition->getPayloadSchema('xrm');
$phraseIndex = [
	'type' => 'text',
	'index' => true,
	'params' => [
		'tokenizer' => 'multilingual',
		'lowercase' => true,
		'ascii_folding' => true,
		'phrase_matching' => true
	]
];
check(
	array_diff_key(
		$payloadSchema['text'],
		['output_schema' => true]
	) === $phraseIndex && array_diff_key(
		$payloadSchema['name'],
		['output_schema' => true]
	) === $phraseIndex,
	'Text and name indexes must use ILIAS normalization.'
);
check(
	$payloadSchema['phonetic_phrase_v1'] === [
		'type' => 'text',
		'index' => true,
		'params' => [
			'tokenizer' => 'whitespace',
			'lowercase' => false,
			'phrase_matching' => true
		]
	],
	'Phonetic phrase index not configured.'
);
check(
	array_diff_key(
		$payloadSchema['created'],
		['output_schema' => true]
	) === [
		'type' => 'datetime',
		'index' => true
	] && $payloadSchema['changed'] === $payloadSchema['created'],
	'Native timestamp indexes missing.'
);
$filterSchema = $definition->getAgentFilterSchema('xrm');
check(
	$filterSchema['name']['operators'] === [
		'text',
		'phrase'
	] && $filterSchema['created']['operators'] === ['range'] && $filterSchema['changed']['operators'] === ['range'],
	'New agent filter operators missing.'
);
$metadata = [
	'content_uuid' => str_repeat('B', 32),
	'entry_uuid' => str_repeat('A', 32),
	'entry_id' => 22,
	'type_alias' => 'new_custom_type',
	'public' => 0,
	'archive' => 0,
	'name' => 'Flexible entry',
	'created' => '2026-12-01 10:00:00',
	'changed' => '2026-12-08 10:00:00',
	'tags' => ['keep'],
	'allocs' => [23, 24],
	'users' => [42],
	'groups' => [5],
	'new_custom_type' => ['custom_field' => 'New value'],
	'account' => ['accounttype' => 'test'],
	'text' => ['mime' => 'text/plain']
];
$source = new \Base3\MissionBay\Dto\AgentContentItem(
	action: 'upsert',
	collectionKey: 'xrm',
	id: '22',
	hash: 'hash',
	contentType: 'application/x-xrm-sysentry-json',
	content: [
		'type' => ['alias' => 'new_custom_type'],
		'payload' => [
			'name' => 'Flexible entry',
			'custom_field' => 'New value'
		]
	],
	isBinary: false,
	size: 1,
	metadata: $metadata
);
$parsed = (new \Base3\MissionBay\Resource\Parser\StructuredObject\StructuredObjectParserAgentResource())->parse($source);
check($parsed->structured['payload']['custom_field'] === 'New value', 'Structured parser lost new field.');
$payload = $definition->buildPayload(
	new \Base3\AssistantFoundation\Dto\RetrievalIndexItem(
		'xrm',
		0,
		'Custom_field: New value',
		'hash',
		$parsed->metadata,
		[],
		['phonetic_phrase' => $phrase]
	)
);
check(
	!isset($payload['new_custom_type']) && !isset($payload['account']) && !isset($payload['mime']) && is_string($payload['text']),
	'Domain metadata must not add keys or replace scalar text.'
);
check(
	$payload['users'] === [42] && $payload['groups'] === [5] && $payload['tags'] === ['keep'],
	'Stable ACL or tags lost during payload projection.'
);
check(
	$payload['phonetic_phrase_v1'] === $phrase && !isset($definition->projectPayload(
		'xrm',
		$payload
	)['phonetic_phrase_v1']),
	'Phonetic phrase must be indexed but not returned as agent context.'
);
check(
	$payload['created'] === $metadata['created'] && $definition->projectPayload(
		'xrm',
		$payload
	)['changed'] === $metadata['changed'],
	'Native timestamps lost.'
);
check(
	$payload['allocs'] === [
		23,
		24
	] && !array_key_exists(
		'ref_uuids',
		$payload
	),
	'Allocation IDs lost during payload projection.'
);
check(
	array_diff_key(
		$definition->getPayloadSchema('xrm')['allocs'],
		['output_schema' => true]
	) === [
		'type' => 'integer',
		'index' => true
	],
	'Allocation index must be integer.'
);
check(
	$definition->getAgentFilterSchema('xrm')['entry_id']['type'] === 'integer' && $definition->getAgentFilterSchema('xrm')['allocs']['operators'] === [
		'eq',
		'in'
	],
	'Graph traversal filters missing.'
);
check(
	$definition->projectPayload(
		'xrm',
		$payload
	)['allocs'] === [
		23,
		24
	],
	'Graph adjacency not projected to retrieval context.'
);
$metadata['type_alias'] = 'task';
$metadata['task'] = ['done' => 1];
$payload = $definition->buildPayload(
	new \Base3\AssistantFoundation\Dto\RetrievalIndexItem(
		'xrm',
		0,
		'Done: 1',
		'hash',
		$metadata
	)
);
check(
	!isset($payload['task']) && $payload['text'] === 'Done: 1',
	'Known type must use the same schema as a newly defined type.'
);

check(
	$definition->getReadFilter('xrm') === [
		'should' => [
			['field' => 'users', 'operator' => 'in', 'value' => [42, 1]],
			['field' => 'groups', 'operator' => 'in', 'value' => [5, 1]]
		]
	],
	'Native users, public user and groups must be used.'
);
check($definition->getReadFilter('generic') === null, 'Generic collection semantics changed.');
check($definition->getReadablePayloadKeys('generic', ['a' => []]) === ['a'], 'Generic projection changed.');
check(
	!isset($definition->getAgentFilterSchema('xrm')['users']) && !isset($definition->getAgentFilterSchema('xrm')['groups']),
	'Agent may control ACL fields.'
);
$acl = [
	'should' => [
		[
			'key' => 'users',
			'match' => [
				'any' => [
					42,
					1
				]
			]
		],
		[
			'key' => 'groups',
			'match' => [
				'any' => [
					5,
					1
				]
			]
		]
	]
];
$points = [
	point(
		101,
		22
	),
	point(
		102,
		22,
		1
	),
	point(
		103,
		23,
		0,
		['archive' => 1]
	),
	point(
		104,
		24
	),
	point(
		105,
		25
	),
	point(
		106,
		26,
		0,
		['users' => [1]]
	),
	point(
		107,
		'22'
	),
	point(
		108,
		22,
		0,
		['collection_key' => 'other']
	),
	point(
		109,
		0
	),
	point(
		110,
		22,
		0,
		['entry_uuid' => 'invalid']
	)
];
$calls = [];
$store = store($definition, [response($points)], $calls);
$filter = [
	'must' => [
		[
			'field' => 'tags',
			'operator' => 'eq',
			'value' => 'keep'
		]
	],
	'should' => [
		[
			'field' => 'type_alias',
			'operator' => 'eq',
			'value' => 'text'
		]
	]
];
$result = $store->search(searchRequest('xrm', $filter, 'hybrid'));
check(count($result->getHits()) === 4, 'Stale/invalid hits were returned or readable hits were lost.');
check(
	array_map(
		static fn($hit) => $hit->id,
		$result->getHits()
	) === [
		'101',
		'102',
		'103',
		'106'
	],
	'Search result order changed.'
);
check(
	$entries->calls === [
		[
			'entry' => [
				22,
				23,
				24,
				25,
				26
			],
			'loadaccess' => true
		]
	],
	'Expected one native decision per entry, in one batch.'
);
check($result->getHits()[0]->payload['tags'] === ['keep'], 'Tags not projected.');
check(
	!isset($result->getHits()[0]->payload['users']) && !isset($result->getHits()[0]->payload['groups']),
	'Raw ACL returned to agent.'
);
foreach ($calls[0]['body']['prefetch'] as $prefetch) {
	check(
		$prefetch['filter']['must'] === [
			[
				'key' => 'tags',
				'match' => ['value' => 'keep']
			],
			$acl
		],
		'ACL not independently ANDed with tags.'
	);
	check(
		$prefetch['filter']['should'] === [
			[
				'key' => 'type_alias',
				'match' => ['value' => 'text']
			]
		],
		'Caller OR could bypass reader ACL.'
	);
}
check(
	array_column(
		$calls[0]['body']['prefetch'],
		'using'
	) === [
		'dense_text_v1',
		'bm25_text_v1',
		'phonetic_bm25_v1'
	] && $calls[0]['body']['query'] === ['fusion' => 'rrf'],
	'Hybrid search must fuse three channels.'
);
// All explicit strategies retain the mandatory read filter and current native decisions.
foreach ([
	'semantic' => 'dense_text_v1',
	'lexical' => 'bm25_text_v1',
	'exact' => 'bm25_text_v1',
	'phonetic' => 'phonetic_bm25_v1'
] as $mode => $vector) {
	$calls = [];
	$modeStore = store($definition, [response([point(101, 22), point(104, 24)])], $calls);
	$request = new RetrievalSearchRequest(
		collectionKey: 'xrm',
		query: 'Stefan Meier',
		mode: $mode,
		denseVector: [
			0.1,
			0.2
		],
		phrases: $mode === 'lexical' ? ['Stefan Meier'] : [],
		phoneticPhrases: $mode === 'phonetic' ? [$phrase] : [],
		requiredTerms: ['Kontakt'],
		excludedTerms: ['Archiv'],
		phoneticText: $mode === 'phonetic' ? $phrase : ''
	);
	$hits = $modeStore->search($request)->getHits();
	$body = $calls[0]['body'];
	check(
		count($hits) === 1 && $hits[0]->id === '101' && $body['using'] === $vector,
		'Explicit search mode leaked or selected a wrong channel: ' . $mode
	);
	check(
		in_array(
			$acl,
			$body['filter']['must'],
			true
		) && in_array(
			[
				'key' => 'text',
				'match' => ['text' => 'Kontakt']
			],
			$body['filter']['must'],
			true
		),
		'Required term or ACL missing in ' . $mode
	);
	check(
		$body['filter']['must_not'] === [
			[
				'key' => 'text',
				'match' => ['text' => 'Archiv']
			]
		],
		'Excluded term missing in ' . $mode
	);
	if (in_array(
		$mode,
		[
			'lexical',
			'exact'
		],
		true
	)) check(
		in_array(
			[
				'key' => 'text',
				'match' => ['phrase' => 'Stefan Meier']
			],
			$body['filter']['must'],
			true
		),
		'Normal phrase missing.'
	);
	if ($mode === 'phonetic') check(
		in_array(
			[
				'key' => 'phonetic_phrase_v1',
				'match' => ['phrase' => $phrase]
			],
			$body['filter']['must'],
			true
		) && $body['query']['text'] === $phrase,
		'Phonetic phrase or inference input missing.'
	);
}
$calls = [];
$filterStore = store($definition, [response([point(101, 22), point(104, 24)])], $calls);
$filtered = tool($definition, $map, $filterStore)->callTool(
	'retrieval_search',
	[
		'query' => 'Muster GmbH',
		'mode' => 'lexical',
		'phonetic' => 'off',
		'filters' => [
			['field' => 'name', 'operator' => 'phrase', 'value' => 'Muster GmbH'],
			['field' => 'created', 'operator' => 'range', 'value' => ['gte' => '2026-12-01 00:00:00']],
			['field' => 'changed', 'operator' => 'range', 'value' => ['lt' => '2026-12-09 00:00:00']]
		]
	],
	new AgentContext()
);
check(
	count($filtered['results']) === 1 && $filtered['channels'] === ['lexical'],
	'New filter schema rejected by retrieval tool.'
);
foreach ([
	['key' => 'name', 'match' => ['phrase' => 'Muster GmbH']],
	['key' => 'created', 'range' => ['gte' => '2026-12-01 00:00:00']],
	['key' => 'changed', 'range' => ['lt' => '2026-12-09 00:00:00']],
	$acl
] as $condition) check(
	in_array(
		$condition,
		$calls[0]['body']['filter']['must'],
		true
	),
	'New filter or native ACL not sent to Qdrant.'
);
// Real materializer and automatic tool selection require the production mbstring extension.
// Direct schema, encoder, query and access tests above also run in a minimal PHP CLI.
if (extension_loaded('mbstring')) {
	$materializer = new PhoneticTextMaterializer($map, $definition);
	check(
		$materializer->materialize(
			'xrm',
			'Stefan Meier'
		) === $phrase,
		'Materializer did not use both existing encoders.'
	);
	check($materializer->materialize('xrm', 'Stephan Meyer') === $phrase, 'Phonetic phrase variant did not match.');
	foreach ([
		'phonetic' => ['phonetic'],
		'auto' => [
			'semantic',
			'lexical',
			'phonetic'
		],
		'hybrid' => [
			'semantic',
			'lexical',
			'phonetic'
		]
	] as $mode => $channels) {
		$calls = [];
		$modeStore = store($definition, [response([point(101, 22), point(104, 24)])], $calls);
		$output = tool(
			$definition,
			$map,
			$modeStore
		)->callTool(
			'retrieval_search',
			[
				'query' => 'Stefan Meier',
				'mode' => $mode,
				'phrases' => ['Stephan Meyer']
			],
			new AgentContext()
		);
		check(
			($output['channels'] ?? null) === $channels && count($output['results']) === 1,
			'Real tool materialization or ACL failed in ' . $mode
		);
		if ($mode === 'phonetic') check(
			in_array(
				[
					'key' => 'phonetic_phrase_v1',
					'match' => ['phrase' => $phrase]
				],
				$calls[0]['body']['filter']['must'],
				true
			),
			'Tool did not materialize phonetic phrases.'
		);
		else foreach ($calls[0]['body']['prefetch'] as $prefetch) check(
			in_array(
				$acl,
				$prefetch['filter']['must'],
				true
			),
			'Automatic channel omitted ACL.'
		);
	}
} else {
	echo "SKIP: materializer and automatic tool selection require mbstring.\n";
}
$graphCalls = [];
$graphStore = store($definition, [response([point(103, 23), point(104, 24)])], $graphCalls);
$graphResult = tool(
	$definition,
	$map,
	$graphStore
)->callTool(
	'retrieval_browse',
	[
		'filters' => [
			[
				'field' => 'entry_id',
				'operator' => 'in',
				'value' => [
					23,
					24
				]
			]
		]
	],
	new AgentContext()
);
check(
	$graphResult['returned'] === 1 && $graphResult['results'][0]['context']['entry_id'] === 23,
	'Graph lookup exposed an unauthorized connected entry.'
);
check(
	in_array(
		[
			'key' => 'entry_id',
			'match' => [
				'any' => [
					23,
					24
				]
			]
		],
		$graphCalls[0]['body']['filter']['must'],
		true
	) && in_array(
		$acl,
		$graphCalls[0]['body']['filter']['must'],
		true
	),
	'Graph traversal must retain native ACL.'
);
$graphCalls = [];
$graphStore = store($definition, [response([point(101, 22)])], $graphCalls);
$graphResult = tool(
	$definition,
	$map,
	$graphStore
)->callTool(
	'retrieval_browse',
	[
		'filters' => [
			[
				'field' => 'allocs',
				'operator' => 'eq',
				'value' => 23
			]
		]
	],
	new AgentContext()
);
check(
	$graphResult['returned'] === 1 && $graphResult['results'][0]['context']['allocs'] === [
		23,
		24
	],
	'Reverse graph lookup lost peer IDs.'
);
check(
	in_array(
		[
			'key' => 'allocs',
			'match' => ['value' => 23]
		],
		$graphCalls[0]['body']['filter']['must'],
		true
	) && in_array(
		$acl,
		$graphCalls[0]['body']['filter']['must'],
		true
	),
	'Allocation filter must retain native ACL.'
);

// Optional filter is valid again, but its absence must never remove native ACL.
$publicActive = new XrmPublicActiveVectorFilterAgentResource();
check($publicActive instanceof IRetrievalFilterProvider, 'Optional public/active filter uses obsolete contract.');
$calls = [];
$store = store($definition, [response($points, 109), response($points, 109), response([point(104, 24)])], $calls);
$agent = tool($definition, $map, $store, [$publicActive]);
$output = $agent->callTool(
	'retrieval_browse',
	[
		'filters' => [
			[
				'field' => 'tags',
				'operator' => 'in',
				'value' => ['keep']
			]
		]
	],
	new AgentContext()
);
check(
	(new \Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator())->validate(
		$output,
		$agent->getOutputSchemas()['retrieval_browse']
	)['valid'],
	'Browse output contract.'
);
check(
	$output['returned'] === 4 && $output['has_more'] && $output['next_offset'] === 109,
	'Browse did not preserve filtered results and page cursor.'
);
check(!isset($output['results'][0]['context']['users']), 'Browse leaked ACL payload.');
check(
	$calls[0]['body']['filter']['must'] === [
		['key' => 'public', 'match' => ['value' => 1]],
		['key' => 'archive', 'match' => ['value' => 0]],
		['key' => 'tags', 'match' => ['any' => ['keep']]],
		$acl
	],
	'Browse did not conjoin optional and mandatory filters.'
);
$raw = $store->inspectPoints('xrm', 10, null, null, true);
check(array_column($raw['points'], 'id') === [101, 102, 103, 106], 'Technical inspector can bypass native ACL.');
check(isset($raw['points'][0]['payload']['users']), 'Existing authorized diagnostic payload was lost.');
$output = $agent->callTool('retrieval_context', ['retrieval_ref' => '104'], new AgentContext());
check($output['chunks'] === [] && count($calls) === 3, 'Denied anchor triggered neighbor lookup or returned content.');
check(
	in_array(
		$acl,
		$calls[2]['body']['filter']['must'],
		true
	) && in_array(
		['has_id' => [104]],
		$calls[2]['body']['filter']['must'],
		true
	),
	'Anchor lookup missing native filter or exact ID.'
);

$calls = [];
$store = store(
	$definition,
	[
		response(
			[
				point(
					101,
					22
				)
			]
		),
		response(
			[
				point(
					101,
					22
				),
				point(
					102,
					22,
					1
				),
				point(
					104,
					24
				)
			]
		)
	],
	$calls
);
$contextTool = tool($definition, $map, $store);
$output = $contextTool->callTool('retrieval_context', ['retrieval_ref' => '101'], new AgentContext());
check(
	(new \Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator())->validate(
		$output,
		$contextTool->getOutputSchemas()['retrieval_context']
	)['valid'],
	'Context output contract.'
);
check(count($output['chunks']) === 2, 'Context did not return exactly authorized neighbors.');
check(in_array($acl, $calls[1]['body']['filter']['must'], true), 'Neighbor lookup omitted ACL.');

// Change the native result without modifying stale vector payloads.
$entries->afterRead = static function() use ($entries): void { $entries->rows[22]['access'] = 'none'; };
$calls = [];
$store = store($definition, [response([point(101, 22)]), response([point(101, 22), point(102, 22, 1)])], $calls);
check(
	$store->context(
		'xrm',
		'101'
	)->getHits() === [] && count($calls) === 2,
	'Anchor withdrawal during context lookup leaked content.'
);
$calls = [];
$store = store($definition, [response([point(101, 22)]), response([point(101, 22)])], $calls);
check(
	tool(
		$definition,
		$map,
		$store
	)->callTool(
		'retrieval_search',
		[
			'query' => 'example',
			'mode' => 'lexical',
			'phonetic' => 'off'
		],
		new AgentContext()
	)['results'] === [],
	'Search returned a revoked entry.'
);
check(
	tool(
		$definition,
		$map,
		$store
	)->callTool(
		'retrieval_browse',
		[],
		new AgentContext()
	)['results'] === [],
	'Browse returned a revoked entry.'
);

// Group membership revocation and native group ACL withdrawal use current state.
$users->groupIds = [];
$entries->rows[23]['access'] = 'none';
$calls = [];
$store = store($definition, [response([point(103, 23, 0, ['users' => [], 'groups' => [5]])])], $calls);
check($store->search(searchRequest())->getHits() === [], 'Withdrawn group membership exposed a stale hit.');
check(
	$calls[0]['body']['filter']['must'][0]['should'][1]['match']['any'] === [1],
	'Stale native group membership used.'
);
$users->userId = null;
check(
	$definition->getReadFilter('xrm') === [
		'should' => [
			['field' => 'users', 'operator' => 'in', 'value' => [1]],
			['field' => 'groups', 'operator' => 'in', 'value' => [1]]
		]
	],
	'Anonymous filter differs from the native resolver.'
);
$calls = [];
$store = store($definition, [response([point(106, 26, 0, ['users' => [1]]), point(104, 24)])], $calls);
check(count($store->search(searchRequest())->getHits()) === 1, 'Anonymous native read access not enforced.');

// Native entry administrators keep their established access, but the source must still allow.
$users->userId = 42;
$users->entryAdmin = true;
check($definition->getReadFilter('xrm') === null, 'Native entry admin prefilter narrowed established access.');
$calls = [];
$store = store($definition, [response([point(105, 25), point(106, 26, 0, ['users' => [], 'groups' => []])])], $calls);
check(
	count($store->search(searchRequest())->getHits()) === 1,
	'Admin skipped native decision or lost authorized entry.'
);
check(!isset($calls[0]['body']['filter']), 'Unexpected new admin prefilter.');
$entries->unavailable = true;
$calls = [];
$store = store(
	$definition,
	[
		response(
			[
				point(
					106,
					26
				)
			]
		),
		response(
			[
				point(
					106,
					26
				)
			]
		),
		response(
			[
				point(
					106,
					26
				)
			]
		)
	],
	$calls
);
check($store->search(searchRequest())->getHits() === [], 'Native source outage exposed search content.');
check($store->inspectPoints('xrm')['points'] === [], 'Native source outage exposed browse/inspector content.');
check($store->context('xrm', '106')->getHits() === [], 'Native source outage exposed context content.');
$entries->unavailable = false;
$users->entryAdmin = false;
$users->unavailable = true;
$calls = [];
$store = store($definition, [response([point(106, 26)])], $calls);
$failed = false;
try { $store->search(searchRequest()); } catch (RuntimeException) { $failed = true; }
check($failed && $calls === [], 'Identity lookup failure issued an unfiltered query.');
$users->unavailable = false;

// Neither ordinary retrieval nor unscoped indexing lifecycle operations acquire an XRM policy.
$calls = [];
$store = store(
	$definition,
	[
		response(
			[
				point(
					200,
					0,
					0,
					['collection_key' => 'generic']
				)
			]
		),
		response(
			[
				point(
					200,
					0,
					0,
					['collection_key' => 'generic']
				)
			]
		)
	],
	$calls
);
$before = count($entries->calls);
check(count($store->search(searchRequest('generic'))->getHits()) === 1, 'Generic collection lost result.');
check(count($store->inspectPoints('generic')['points']) === 1, 'Generic inspection changed.');
check(
	count($entries->calls) === $before && !isset($calls[0]['body']['filter']),
	'Generic collection performed XRM authorization.'
);

// Source lifecycle operations must still work when native retrieval is unavailable.
$entries->unavailable = true;
$users->unavailable = true;
$ok = ['http' => 200, 'raw' => '{"result":{}}'];
$calls = [];
$store = store(
	$definition,
	[
		$ok,
		response([['id' => 101]]),
		$ok,
		[
			'http' => 200,
			'raw' => '{"result":{"count":2}}'
		],
		$ok
	],
	$calls
);
$before = count($entries->calls);
check(
	$store->existsByFilter(
		'xrm',
		['entry_id' => 22]
	),
	'Lifecycle existence check was narrowed by user authorization.'
);
check($store->deleteByFilter('xrm', ['entry_id' => 22]) === 2, 'Lifecycle delete was narrowed by user authorization.');
check(
	count($entries->calls) === $before && count($calls) === 5,
	'Lifecycle operations performed native authorization.'
);
check(
	$calls[1]['body']['filter'] === $calls[3]['body']['filter'] && $calls[3]['body']['filter'] === $calls[4]['body']['filter'],
	'Lifecycle filters changed.'
);
$entries->unavailable = false;
$users->unavailable = false;

// Recreate the collection from the new definition. Subsequent upserts retain
// point identity and ACL-independent lifecycle behavior.
$schema = $definition->getIndexSchema('xrm');
$actual = [
	'result' => [
		'config' => [
			'params' => [
				'vectors' => [
					$schema['dense']['name'] => [
						'size' => $schema['dense']['size'],
						'distance' => $schema['dense']['distance']
					]
				],
				'sparse_vectors' => [
					$schema['lexical']['name'] => ['modifier' => 'idf'],
					$schema['phonetic']['name'] => ['modifier' => 'idf']
				]
			]
		]
	]
];
$indexedFields = array_filter(
	$definition->getPayloadSchema('xrm'),
	static fn(array $field): bool => $field['index'] === true
);
$calls = [];
$createdStore = store($definition, array_fill(0, count($indexedFields) + 1, $ok), $calls);
$createdStore->createCollection('xrm');
check(
	$calls[0]['body']['sparse_vectors'] === $actual['result']['config']['params']['sparse_vectors'] && $calls[0]['body']['vectors'] === $actual['result']['config']['params']['vectors'],
	'Fresh collection is missing a required vector.'
);
$indexes = array_values(array_filter($calls, static fn(array $call): bool => str_contains($call['url'], '/index?')));
foreach (['text', 'name', 'phonetic_phrase_v1'] as $field) {
	check(
		in_array(
			[
				'field_name' => $field,
				'field_schema' => ['type' => 'text'] + $payloadSchema[$field]['params']
			],
			array_column(
				$indexes,
				'body'
			),
			true
		),
		'Fresh collection missing exact text index: ' . $field
	);
}
foreach ([
	'created',
	'changed'
] as $field) check(
	in_array(
		[
			'field_name' => $field,
			'field_schema' => 'datetime'
		],
		array_column(
			$indexes,
			'body'
		),
		true
	),
	'Fresh collection missing timestamp index.'
);
$legacy = $actual;
unset($legacy['result']['config']['params']['sparse_vectors']['phonetic_bm25_v1']);
$calls = [];
$legacyStore = store($definition, [['http' => 200, 'raw' => json_encode($legacy, JSON_THROW_ON_ERROR)]], $calls);
$failed = false;
try { $legacyStore->upsert(
	new RetrievalIndexItem(
		'xrm',
		0,
		'Stefan Meier',
		'hash',
		$metadata,
		[
			0.1,
			0.2
		],
		[
			'phonetic' => $phrase,
			'phonetic_phrase' => $phrase
		]
	)
); }
catch (RuntimeException $e) { $failed = str_contains($e->getMessage(), 'phonetic_bm25_v1'); }
check($failed && count($calls) === 1, 'Old schema must fail before point writes.');
$calls = [];
$store = store(
	$definition,
	array_merge(
		[
			[
				'http' => 200,
				'raw' => json_encode(
					$actual,
					JSON_THROW_ON_ERROR
				)
			]
		],
		array_fill(
			0,
			count($indexedFields) + 3,
			$ok
		)
	),
	$calls
);
foreach ([0 => [23, 24], 1 => [23, 24], 2 => []] as $position => $allocs) {
	$store->upsert(
		new \Base3\AssistantFoundation\Dto\RetrievalIndexItem(
			'xrm',
			$position === 2 ? 0 : $position,
			'Entry text',
			'hash',
			array_replace(
				$metadata,
				['allocs' => $allocs]
			),
			array_fill(
				0,
				$schema['dense']['size'],
				0.1
			),
			[
				'phonetic' => $phrase,
				'phonetic_phrase' => $phrase
			]
		)
	);
}
$indexes = array_values(array_filter($calls, static fn(array $call): bool => str_contains($call['url'], '/index?')));
check(
	in_array(
		[
			'field_name' => 'allocs',
			'field_schema' => 'integer'
		],
		array_column(
			$indexes,
			'body'
		),
		true
	),
	'Existing collection did not receive its allocation index.'
);
$pointWrites = array_values(
	array_filter(
		$calls,
		static fn(array $call): bool => $call['method'] === 'PUT' && str_contains(
			$call['url'],
			'/points?'
		)
	)
);
check(count($pointWrites) === 3, 'Expected every chunk to be written.');
foreach ($pointWrites as $i => $call) {
	check(
		$call['body']['points'][0]['payload']['allocs'] === ($i === 2 ? [] : [
			23,
			24
		]),
		'Current adjacency not sent to Qdrant.'
	);
	check(
		!isset($call['body']['points'][0]['payload']['ref_uuids']),
		'Old relation representation written alongside allocations.'
	);
	$point = $call['body']['points'][0];
	check(
		array_keys($point['vector']) === [
			'dense_text_v1',
			'bm25_text_v1',
			'phonetic_bm25_v1'
		],
		'Not all vectors written.'
	);
	check(
		$point['vector']['phonetic_bm25_v1']['text'] === $phrase && $point['payload']['phonetic_phrase_v1'] === $phrase,
		'Phonetic representations not written.'
	);
	check(
		json_encode($point['vector']['bm25_text_v1']['options']) === json_encode($schema['lexical']['options']) && json_encode($point['vector']['phonetic_bm25_v1']['options']) === json_encode($schema['phonetic']['options']),
		'Sparse inference options lost.'
	);
}
check(
	$pointWrites[0]['body']['points'][0]['id'] === $pointWrites[2]['body']['points'][0]['id'],
	'Allocation removal must replace the existing point identity.'
);

// Known collection schema must not fall back to generic access when unavailable.
$map->named[IRetrievalCollectionSchema::class][XrmRetrievalCollectionDefinition::getName()] = null;
$calls = [];
$store = store($definition, [response([point(106, 26)])], $calls);
$failed = false;
try { $store->search(searchRequest()); } catch (RuntimeException) { $failed = true; }
check($failed && $calls === [], 'Missing collection definition did not fail closed.');

echo 'Retrieval read access smoke: ' . $checks . " checks passed.\n";
