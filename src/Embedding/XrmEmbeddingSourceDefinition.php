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

namespace Base3\MissionBayXrm\Embedding;


use Base3\AssistantFoundation\Api\IEmbeddingContentProvider;
use Base3\AssistantFoundation\Dto\ContentUnitDto;
use Base3\MissionBay\Api\IEmbeddingSourceDefinition;
use Base3\MissionBayXrm\Provider\XrmEntryContentProvider;
use Base3\MissionBayXrm\Retrieval\XrmRetrievalCollectionDefinition;
use Base3\MissionBay\Resource\Parser\StructuredObject\StructuredObjectParserAgentResource;
use Base3\MissionBay\Resource\Chunker\Xrm\XrmChunkerAgentResource;
use Base3\MissionBayXrm\Resource\XrmAccountMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmAddressMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmContactMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmDateMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmFileMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmProductMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmProjectMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmResourceMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmTagMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmTaskMetaParserAgentResource;
use Base3\MissionBayXrm\Resource\XrmTextMetaParserAgentResource;

final class XrmEmbeddingSourceDefinition implements IEmbeddingSourceDefinition {

	public static function getName(): string {
		return 'xrmembeddingsourcedefinition';
	}

	public function getSourceSystem(): string {
		return 'xrm';
	}

	public function getCollectionDefinitionName(): string {
		return XrmRetrievalCollectionDefinition::getName();
	}

	public function getInventoryBatchSize(): int {
		return 1000;
	}

	public function getIndexingResources(string $orchestratorId, string $collectionKey): array {
		$parsers = [];
		foreach ([
			XrmAccountMetaParserAgentResource::class,
			XrmAddressMetaParserAgentResource::class,
			XrmContactMetaParserAgentResource::class,
			XrmDateMetaParserAgentResource::class,
			XrmFileMetaParserAgentResource::class,
			XrmProductMetaParserAgentResource::class,
			XrmProjectMetaParserAgentResource::class,
			XrmResourceMetaParserAgentResource::class,
			XrmTagMetaParserAgentResource::class,
			XrmTaskMetaParserAgentResource::class,
			XrmTextMetaParserAgentResource::class,
			StructuredObjectParserAgentResource::class
		] as $parser) {
			$parsers[] = ['id' => $parser::getName(), 'type' => $parser::getName()];
		}
		return [
			'claim_limit' => 5,
			'parsers' => $parsers,
			'chunker' => [
				'id' => 'documentchunker',
				'type' => XrmChunkerAgentResource::getName()
			]
		];
	}

	public function getIndexingPayload(
		IEmbeddingContentProvider $provider,
		ContentUnitDto $unit,
		string $contentUuid,
		array $contentPayload
	): array {
		$this->assertProvider($provider, $unit);
		$metadata = $contentPayload['metadata'] ?? null;
		$content = $contentPayload['content'] ?? null;
		if (!is_array($metadata) || !is_array($content) || ($metadata['entry_uuid'] ?? null) !== $unit->sourceLocator
			|| ($metadata['entry_id'] ?? null) !== $unit->sourceIntId || !in_array(
				$metadata['public'] ?? null,
				[
					0,
					1
				],
				true
			) || !in_array(
				$metadata['archive'] ?? null,
				[
					0,
					1
				],
				true
			)
			|| !is_array($metadata['users'] ?? null) || !is_array($metadata['groups'] ?? null)
			|| !is_array($metadata['tags'] ?? null) || !is_array($metadata['allocs'] ?? null)) {
			throw new \RuntimeException('Invalid XRM inventory payload.');
		}
		return [
			'content_type' => 'application/x-xrm-sysentry-json',
			'content' => $content,
			'metadata' => $metadata
		];
	}

	public function isInventoryUnitIndexable(IEmbeddingContentProvider $provider, ContentUnitDto $unit): bool {
		$this->assertProvider($provider, $unit);
		// All native content entries are eligible. Reference placeholders are excluded by Memora.
		return true;
	}

	public function getInventoryFingerprintValues(
		IEmbeddingContentProvider $provider,
		ContentUnitDto $unit
	): array {
		$this->assertProvider($provider, $unit);
		// Native metadata is already part of the content payload hashed by MissionBay.
		return [];
	}

	private function assertProvider(IEmbeddingContentProvider $provider, ContentUnitDto $unit): void {
		if (!$provider instanceof XrmEntryContentProvider || $unit->sourceSystem !== $this->getSourceSystem()
			|| $unit->sourceKind !== $provider->getSourceKind() || $unit->containerObjId !== null
			|| $unit->sourceIntId === null || $unit->sourceIntId <= 0) {
			throw new \InvalidArgumentException('Invalid XRM inventory provider or unit.');
		}
	}
}
