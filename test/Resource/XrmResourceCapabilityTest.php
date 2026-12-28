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

namespace Base3\MissionBayXrm\Test\Resource;

use Base3\AssistantFoundation\Api\IAgentContext;
use Base3\AssistantFoundation\Dto\ContentCursorDto;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\MissionBay\Retrieval\DefaultRetrievalCollectionDefinition;
use Base3\MissionBay\Api\IRetrievalCollectionConfigRepository;
use Base3\MissionBayXrm\EmbeddingFilter\XrmEntryTypeEmbeddingFilterCriterion;
use Base3\MissionBayXrm\Provider\XrmEntryContentProvider;
use Base3\MissionBayXrm\Resource\XrmReadAgentTool;
use Base3\MissionBayXrm\Resource\XrmWriteAgentTool;
use Base3\MissionBayXrm\Resource\XrmStructureAgentTool;
use Base3\MissionBayXrm\Retrieval\XrmRetrievalCollectionDefinition;
use Base3\ResourceFoundation\Api\IEntityReadService;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\ResourceFoundation\Api\IEntityTypeCatalog;
use Base3\ResourceFoundation\Api\IEntityTagService;
use Base3\ResourceFoundation\Api\IEntitySystemTagCatalog;
use Base3\ResourceFoundation\Api\IEntityActivityService;
use Base3\ResourceFoundation\Api\IEntityFileService;
use Base3\ResourceFoundation\Api\IEntityUserDataService;
use PHPUnit\Framework\TestCase;

final class XrmResourceCapabilityTest extends TestCase {

	public function testToolsDoNotExposeOperationsWithoutActualServices(): void {
		$translation = $this->createStub(ITranslation::class);
		$reader = new XrmReadAgentTool(null, null, null, null, null, null, null, null, $translation, null, null);
		$writer = new XrmWriteAgentTool(null, null, null, null, null, null, null, null, null, null, null, null, $translation);
		$structure = new XrmStructureAgentTool(null, $translation);
		self::assertSame([], $reader->getToolDefinitions());
		self::assertSame([], $writer->getToolDefinitions());
		self::assertSame([], $structure->getToolDefinitions());
		$result = $reader->callTool('xrm_count', [], $this->createStub(IAgentContext::class));
		self::assertFalse($result['ok']);
		$this->expectException(\DomainException::class);
		$writer->callTool('xrm_create', [], $this->createStub(IAgentContext::class));
	}

	public function testFoundationOnlyReadDelegatesToActorScopedService(): void {
		$entries = $this->createMock(IEntityReadService::class);
		$entries->expects(self::once())->method('countReadEntries')->with([])->willReturn(3);
		$reader = new XrmReadAgentTool(
			$entries,
			$this->createStub(IEntityStructureService::class),
			$this->createStub(IEntityTypeCatalog::class),
			$this->createStub(IEntityTagService::class),
			$this->createStub(IEntitySystemTagCatalog::class),
			$this->createStub(IEntityActivityService::class),
			$this->createStub(IEntityFileService::class),
			$this->createStub(IAuthorizationService::class),
			$this->createStub(ITranslation::class),
			$this->createStub(IEntityUserDataService::class),
			$this->createStub(IUsermanager::class)
		);
		self::assertNotEmpty($reader->getToolDefinitions());
		self::assertSame(['ok' => true, 'total' => 3], $reader->callTool(
			'xrm_count',
			[],
			$this->createStub(IAgentContext::class)
		));
	}

	public function testMissingInventoryNeverAppearsAsAnEmptyInventory(): void {
		$provider = new XrmEntryContentProvider(null, null, null, null);
		self::assertFalse($provider->isActive());
		$criterion = new XrmEntryTypeEmbeddingFilterCriterion(null, $provider);
		self::assertArrayNotHasKey('properties', $criterion->getSchema());
		$this->expectException(\RuntimeException::class);
		$provider->fetchChanged(new ContentCursorDto('1970-01-01 00:00:00', 0), 10);
	}

	public function testMissingReaderIdentityCannotExposeRetrieval(): void {
		$authorization = $this->createMock(IAuthorizationService::class);
		$authorization->expects(self::never())->method('decide');
		$authorization->expects(self::never())->method('decideMany');
		$collection = new XrmRetrievalCollectionDefinition(
			new DefaultRetrievalCollectionDefinition($this->createStub(IRetrievalCollectionConfigRepository::class)),
			null,
			$authorization
		);
		$this->expectException(\RuntimeException::class);
		$collection->getReadFilter('xrm');
	}
}
