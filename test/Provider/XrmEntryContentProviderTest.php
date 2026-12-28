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

namespace Base3\MissionBayXrm\Test\Provider;

use Base3\AssistantFoundation\Dto\ContentCursorDto;
use Base3\AssistantFoundation\Dto\EmbeddingSourceReference;
use Base3\AssistantFoundation\Dto\RetrievalIndexItem;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationGrant;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\ResourceFoundation\Api\IEntityReaderIdentity;
use Base3\CoreFoundation\Authorization\Dto\ResourceReference;
use Base3\CoreFoundation\Authorization\Dto\SubjectReference;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\ResourceFoundation\Api\IEntityInventoryReader;
use Base3\ResourceFoundation\Api\IEntityInventoryGrantReader;
use Base3\MissionBay\Api\IRetrievalCollectionConfigRepository;
use Base3\MissionBay\Retrieval\DefaultRetrievalCollectionDefinition;
use Base3\MissionBayXrm\Embedding\XrmEmbeddingSourceDefinition;
use Base3\MissionBayXrm\EmbeddingFilter\XrmEntryTypeEmbeddingFilterCriterion;
use Base3\MissionBayXrm\EmbeddingFilter\XrmIncludeTagsEmbeddingFilterCriterion;
use Base3\MissionBayXrm\EmbeddingFilter\XrmExcludeTagsEmbeddingFilterCriterion;
use Base3\MissionBayXrm\Resource\XrmTextMetaParserAgentResource;
use Base3\MissionBay\Api\IAgentConfigValueResolver;
use Base3\MissionBay\Dto\AgentContentItem;
use Base3\MissionBay\Resource\Chunker\Xrm\XrmChunkerAgentResource;
use Base3\MissionBayXrm\Provider\XrmEntryContentProvider;
use Base3\MissionBayXrm\Retrieval\XrmRetrievalCollectionDefinition;
use Base3\ResourceFoundation\Api\IEntityRelationService;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\ResourceFoundation\Api\IEntityTagService;
use PHPUnit\Framework\TestCase;

final class XrmEntryContentProviderTest extends TestCase {

	private const UUID = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

	public function testAllEntriesAreEligibleAndNativeReaderIdsArePreserved(): void {
		$entries = $this->createStub(IEntityInventoryReader::class);
		$entries->method('getInventoryEntries')->willReturn([$this->row()]);
		$entries->method('getInventoryEntry')->willReturn(
			$this->row() + [
				'data' => [
					'name' => 'Private',
					'text' => 'Body'
				]
			]
		);
		$grants = $this->createStub(IEntityInventoryGrantReader::class);
		$resource = new ResourceReference('xrm', 'entry', 22);
		$grants->method('getInventoryGrants')->willReturn(
			[
				new AuthorizationGrant(
					new SubjectReference(
						'xrm',
						'user',
						9
					),
					Permission::for('entry', 'owner'),
					$resource,
					false
				),
				new AuthorizationGrant(
					new SubjectReference(
						'xrm',
						'group',
						4
					),
					Permission::for('entry', 'moderator'),
					$resource,
					false
				)
			]
		);
		$provider = $this->provider($entries, $grants);
		$batch = $provider->fetchChanged(new ContentCursorDto('1970-01-01 00:00:00', 20), 200);
		self::assertCount(1, $batch->units);
		self::assertSame(22, $batch->nextCursor->changedId);
		$source = new XrmEmbeddingSourceDefinition();
		self::assertTrue($source->isInventoryUnitIndexable($provider, $batch->units[0]));
		$payload = $provider->fetchContent(self::UUID, null, 22);
		self::assertSame('Body', $payload['content']['payload']['text']);
		self::assertSame('2026-12-01 00:00:00', $payload['metadata']['created']);
		self::assertSame('2026-12-07 00:00:00', $payload['metadata']['changed']);
		self::assertSame(1, $payload['metadata']['archive']);
		self::assertSame(0, $payload['metadata']['public']);
		self::assertSame([9], $payload['metadata']['users']);
		self::assertSame([4], $payload['metadata']['groups']);
		$repo = $this->createStub(IRetrievalCollectionConfigRepository::class);
		$repo->method('hasCollection')->willReturn(true);
		$definition = new XrmRetrievalCollectionDefinition(
			new DefaultRetrievalCollectionDefinition($repo),
			$this->createStub(IEntityReaderIdentity::class),
			$this->createStub(IAuthorizationService::class)
		);
		$item = new RetrievalIndexItem(
			'xrm',
			0,
			'Body',
			'hash',
			['content_uuid' => self::UUID] + $payload['metadata']
		);
		$vectorPayload = $definition->buildPayload($item);
		self::assertSame($payload['metadata']['created'], $vectorPayload['created']);
		self::assertSame($payload['metadata']['changed'], $vectorPayload['changed']);
		self::assertSame([9], $vectorPayload['users']);
		self::assertArrayNotHasKey('users', $definition->projectPayload('xrm', $vectorPayload));
		self::assertArrayNotHasKey('groups', $definition->getAgentFilterSchema('xrm'));
	}

	public function testTypeCriterionUsesCurrentNativeTypeAndEmptySelectionIncludesNone(): void {
		$entries = $this->createStub(IEntityInventoryReader::class);
		$entries->method('getInventoryEntry')->willReturn($this->row());
		$structure = $this->createStub(IEntityStructureService::class);
		$structure->method('getTypes')->willReturn([['alias' => 'text'], ['alias' => 'project']]);
		$criterion = new XrmEntryTypeEmbeddingFilterCriterion(
			$structure,
			$this->provider(
				$entries,
				$this->createStub(IEntityInventoryGrantReader::class)
			)
		);
		self::assertSame(
			[
				'project',
				'text'
			],
			array_column(
				$criterion->getSchema()['properties']['values']['items']['oneOf'],
				'const'
			)
		);
		$reference = new EmbeddingSourceReference('xrm', 'entry', self::UUID, null, '22');
		self::assertTrue($criterion->matches($reference, $criterion->normalizeConfig(['values' => ['text']])));
		self::assertFalse($criterion->matches($reference, $criterion->normalizeConfig(['values' => []])));
	}

	public function testReaderListsAreNumericUniqueAndRespectNativePublicModes(): void {
		$entries = $this->createStub(IEntityInventoryReader::class);
		$entries->method('getInventoryEntry')->willReturn($this->row() + ['data' => ['name' => 'Private']]);
		$resource = new ResourceReference('xrm', 'entry', 22);
		foreach (['owner' => 0, 'moderator' => 1, 'visitor' => 1] as $mode => $public) {
			$grants = $this->createStub(IEntityInventoryGrantReader::class);
			$grants->method('getInventoryGrants')->willReturn(
				[
					new AuthorizationGrant(
						new SubjectReference(
							'xrm',
							'user',
							1
						),
						Permission::for('entry', $mode),
						$resource,
						false
					),
					new AuthorizationGrant(
						new SubjectReference(
							'xrm',
							'user',
							81
						),
						Permission::for('entry', 'visitor'),
						$resource,
						false
					),
					new AuthorizationGrant(
						new SubjectReference(
							'xrm',
							'user',
							42
						),
						Permission::for('entry', 'owner'),
						$resource,
						false
					),
					new AuthorizationGrant(
						new SubjectReference(
							'xrm',
							'user',
							42
						),
						Permission::for('entry', 'moderator'),
						$resource,
						false
					),
					new AuthorizationGrant(
						new SubjectReference(
							'xrm',
							'group',
							10
						),
						Permission::for('entry', 'visitor'),
						$resource,
						false
					),
					new AuthorizationGrant(
						new SubjectReference(
							'xrm',
							'group',
							2
						),
						Permission::for('entry', 'moderator'),
						$resource,
						false
					)
				]
			);
			$metadata = $this->provider($entries, $grants)->fetchContent(self::UUID, null, 22)['metadata'];
			self::assertSame($public, $metadata['public']);
			self::assertSame($public === 1 ? [1, 42, 81] : [42, 81], $metadata['users']);
			self::assertSame([2, 10], $metadata['groups']);
			self::assertArrayNotHasKey('user_grants', $metadata);
			self::assertArrayNotHasKey('group_grants', $metadata);
		}
	}

	public function testTagCriteriaAndEveryChunkUseCurrentNativeTags(): void {
		$entries = $this->createStub(IEntityInventoryReader::class);
		$entries->method('getInventoryEntries')->willReturn([$this->row()]);
		$entries->method('getInventoryEntry')->willReturn(
			$this->row() + [
				'data' => [
					'name' => 'Entry',
					'text' => str_repeat(
						'Long content. ',
						200
					)
				]
			]
		);
		$current = ['z', 'base3', 'base3'];
		$allocs = [101, 77, 101];
		$relations = $this->createStub(IEntityRelationService::class);
		$relations->method('getRelationIds')->willReturnCallback(static function() use (&$allocs): array { return $allocs; });
		$tags = $this->createStub(IEntityTagService::class);
		$tags->method('getTags')->willReturn([['tag' => 'z'], ['tag' => 'base3']]);
		$tags->method('getEntryTags')->willReturnCallback(static function() use (&$current): array { return $current; });
		$provider = new XrmEntryContentProvider(
			$entries,
			$this->createStub(IEntityInventoryGrantReader::class),
			$tags,
			$relations
		);
		$include = new XrmIncludeTagsEmbeddingFilterCriterion($tags, $provider);
		$exclude = new XrmExcludeTagsEmbeddingFilterCriterion($tags, $provider);
		$reference = new EmbeddingSourceReference('xrm', 'entry', self::UUID, null, '22');
		$config = $include->normalizeConfig(['values' => ['base3', 'base3']]);
		self::assertSame(
			[
				'base3',
				'z'
			],
			array_column(
				$include->getSchema()['properties']['values']['items']['oneOf'],
				'const'
			)
		);
		self::assertTrue($include->matches($reference, $config));
		self::assertFalse($exclude->matches($reference, $config));
		self::assertFalse($include->matches($reference, ['values' => []]));
		self::assertTrue($exclude->matches($reference, ['values' => []]));
		$repo = $this->createStub(IRetrievalCollectionConfigRepository::class);
		$repo->method('hasCollection')->willReturn(true);
		$definition = new XrmRetrievalCollectionDefinition(
			new DefaultRetrievalCollectionDefinition($repo),
			$this->createStub(IEntityReaderIdentity::class),
			$this->createStub(IAuthorizationService::class)
		);
		self::assertSame('integer', $definition->getPayloadSchema('xrm')['users']['type']);
		self::assertSame('integer', $definition->getPayloadSchema('xrm')['groups']['type']);
		self::assertSame('keyword', $definition->getPayloadSchema('xrm')['tags']['type']);
		self::assertSame(['eq', 'in'], $definition->getAgentFilterSchema('xrm')['tags']['operators']);
		$unit = $provider->fetchChanged(new ContentCursorDto('1970-01-01 00:00:00', 0), 200)->units[0];
		$resolver = $this->createStub(IAgentConfigValueResolver::class);
		$resolver->method('resolveValue')->willReturnArgument(0);
		$chunker = new XrmChunkerAgentResource($resolver);
		$parser = new XrmTextMetaParserAgentResource();
		foreach ([['base3', 'z'], []] as $expected) {
			$sourcePayload = (new XrmEmbeddingSourceDefinition())->getIndexingPayload(
				$provider,
				$unit,
				self::UUID,
				$provider->fetchContent(
					self::UUID,
					null,
					22
				)
			);
			$item = new AgentContentItem(
				action: 'upsert',
				collectionKey: 'xrm',
				id: '22',
				hash: 'hash',
				contentType: $sourcePayload['content_type'],
				content: $sourcePayload['content'],
				isBinary: false,
				size: 1,
				metadata: ['content_uuid' => self::UUID] + $sourcePayload['metadata']
			);
			$parsed = $parser->parse($item);
			$chunks = $chunker->chunk($parsed);
			self::assertGreaterThan(1, count($chunks));
			foreach ($chunks as $i => $chunk) {
				$payload = $definition->buildPayload(
					new RetrievalIndexItem(
						'xrm',
						$i,
						$chunk['text'],
						'hash',
						$chunk['meta']
					)
				);
				self::assertSame($expected, $payload['tags']);
				self::assertSame($expected === [] ? [] : [77, 101], $payload['allocs']);
				self::assertArrayNotHasKey('ref_uuids', $payload);
				self::assertSame([], $payload['users']);
				self::assertSame([], $payload['groups']);
			}
			$current = [];
			$allocs = [];
		}
		self::assertFalse($include->matches($reference, $config));
		self::assertTrue($exclude->matches($reference, $config));
	}

	public function testNewEntryTypesAndFieldsNeedNoCollectionSchemaChange(): void {
		$repo = $this->createStub(IRetrievalCollectionConfigRepository::class);
		$repo->method('hasCollection')->willReturn(true);
		$definition = new XrmRetrievalCollectionDefinition(
			new DefaultRetrievalCollectionDefinition($repo),
			$this->createStub(IEntityReaderIdentity::class),
			$this->createStub(IAuthorizationService::class)
		);
		$schema = $definition->getPayloadSchema('xrm');
		$resolver = $this->createStub(IAgentConfigValueResolver::class);
		$resolver->method('resolveValue')->willReturnArgument(0);
		$chunker = new XrmChunkerAgentResource($resolver);
		$parser = new \Base3\MissionBay\Resource\Parser\StructuredObject\StructuredObjectParserAgentResource();
		foreach (['task', 'new_custom_type'] as $type) {
			$metadata = [
				'content_uuid' => self::UUID,
				'entry_uuid' => self::UUID,
				'entry_id' => 22,
				'type_alias' => $type,
				'public' => 0,
				'archive' => 0,
				'name' => 'Entry',
				'tags' => ['base3'],
				'users' => [42],
				'groups' => [5],
				'allocs' => [],
				$type => ['new_field' => 'New business value'],
				'task' => ['done' => 1]
			];
			$item = new AgentContentItem(
				action: 'upsert',
				collectionKey: 'xrm',
				id: '22',
				hash: 'hash',
				contentType: 'application/x-xrm-sysentry-json',
				content: [
					'type' => ['alias' => $type],
					'payload' => [
						'name' => 'Entry',
						'new_field' => 'New business value'
					]
				],
				isBinary: false,
				size: 1,
				metadata: $metadata
			);
			$chunks = $chunker->chunk($parser->parse($item));
			self::assertStringContainsString(
				'New business value',
				implode(
					' ',
					array_column(
						$chunks,
						'text'
					)
				)
			);
			foreach ($chunks as $i => $chunk) {
				$payload = $definition->buildPayload(
					new RetrievalIndexItem(
						'xrm',
						$i,
						$chunk['text'],
						'hash',
						$chunk['meta']
					)
				);
				self::assertSame([], array_diff_key($payload, $schema));
				self::assertSame(['base3'], $payload['tags']);
				self::assertSame([42], $payload['users']);
				self::assertSame([5], $payload['groups']);
			}
			self::assertSame($schema, $definition->getPayloadSchema('xrm'));
		}
	}

	public function testAbsentTypedDataPreservesNativeEntry(): void {
		$entries = $this->createStub(IEntityInventoryReader::class);
		$entries->method('getInventoryEntry')->willReturn($this->row() + ['name' => 'Name only']);
		$content = $this->provider(
			$entries,
			$this->createStub(IEntityInventoryGrantReader::class)
		)->fetchContent(
			self::UUID,
			null,
			22
		);
		self::assertSame([], $content['content']['payload']);
		self::assertSame('Name only', $content['content']['name']);
		self::assertSame(22, $content['metadata']['entry_id']);
		$item = new AgentContentItem(
			action: 'upsert',
			collectionKey: 'xrm',
			id: '22',
			hash: 'hash',
			contentType: 'application/x-xrm-sysentry-json',
			content: $content['content'],
			isBinary: false,
			size: 1,
			metadata: $content['metadata']
		);
		$parser = new XrmTextMetaParserAgentResource();
		$resolver = $this->createStub(IAgentConfigValueResolver::class);
		$resolver->method('resolveValue')->willReturnArgument(0);
		$chunker = new XrmChunkerAgentResource($resolver);
		$chunks = $chunker->chunk($parser->parse($item));
		self::assertNotEmpty($chunks);
		self::assertStringContainsString('Name only', $chunks[0]['text']);
		self::assertSame(22, $chunks[0]['meta']['entry_id']);
	}

	public function testMalformedTypedDataIsNotTreatedAsAbsence(): void {
		$entries = $this->createStub(IEntityInventoryReader::class);
		$entries->method('getInventoryEntry')->willReturn($this->row() + ['data' => null]);
		$this->expectExceptionMessage('Invalid native XRM typed data for entry ID 22.');
		$this->provider(
			$entries,
			$this->createStub(IEntityInventoryGrantReader::class)
		)->fetchContent(
			self::UUID,
			null,
			22
		);
	}

	public function testReadFailureIsNotReportedAsMissingContent(): void {
		$entries = $this->createStub(IEntityInventoryReader::class);
		$entries->method('getInventoryEntry')->willThrowException(new \RuntimeException('Native read failed.'));
		$this->expectExceptionMessage('Native read failed.');
		$this->provider(
			$entries,
			$this->createStub(IEntityInventoryGrantReader::class)
		)->fetchContent(
			self::UUID,
			null,
			22
		);
	}

	private function provider(
		IEntityInventoryReader $entries,
		IEntityInventoryGrantReader $grants
	): XrmEntryContentProvider {
		return new XrmEntryContentProvider(
			$entries,
			$grants,
			$this->createStub(IEntityTagService::class),
			$this->createStub(IEntityRelationService::class)
		);
	}

	private function row(): array {
		return [
			'id' => 22,
			'uuid' => self::UUID,
			'archive' => 1,
			'etag' => str_repeat('B', 32),
			'created' => '2026-12-01 00:00:00',
			'changed' => '2026-12-07 00:00:00',
			'type' => 'text'
		];
	}
}
