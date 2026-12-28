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

namespace Base3\MissionBayXrm;

use Base3\CoreFoundation\Api\ICheck;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\ResourceFoundation\Api\IEntityReaderIdentity;
use Base3\MissionBayXrm\Provider\XrmEntryContentProvider;
use Base3\ResourceFoundation\Api\IEntityInventoryReader;
use Base3\ResourceFoundation\Api\IEntityInventoryGrantReader;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\MissionBay\Retrieval\DefaultRetrievalCollectionDefinition;
use Base3\MissionBayXrm\EmbeddingFilter\XrmEntryTypeEmbeddingFilterCriterion;
use Base3\MissionBayXrm\EmbeddingFilter\XrmIncludeTagsEmbeddingFilterCriterion;
use Base3\MissionBayXrm\EmbeddingFilter\XrmExcludeTagsEmbeddingFilterCriterion;
use Base3\MissionBayXrm\Retrieval\XrmRetrievalCollectionDefinition;
use Base3\ResourceFoundation\Api\IEntityRelationService;
use Base3\ResourceFoundation\Api\IEntityTagService;

class MissionBayXrmPlugin implements IPlugin, ICheck {

	public function __construct(private readonly IContainer $container) {}

	// Implementation of IBase

	public static function getName(): string {
		return "missionbayxrmplugin";
	}

	// Implementation of IPlugin

	public function init() {
		$this->container
			->set(self::getName(), $this, IContainer::SHARED)
			->set(
				XrmEntryContentProvider::class,
				fn($c) => new XrmEntryContentProvider(
					$c->has(IEntityInventoryReader::class) ? $c->get(IEntityInventoryReader::class) : null,
					$c->has(IEntityInventoryGrantReader::class) ? $c->get(IEntityInventoryGrantReader::class) : null,
					$c->has(IEntityTagService::class) ? $c->get(IEntityTagService::class) : null,
					$c->has(IEntityRelationService::class) ? $c->get(IEntityRelationService::class) : null
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				XrmEntryTypeEmbeddingFilterCriterion::class,
				fn($c) => new XrmEntryTypeEmbeddingFilterCriterion(
					$c->has(IEntityStructureService::class) ? $c->get(IEntityStructureService::class) : null,
					$c->get(XrmEntryContentProvider::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				XrmIncludeTagsEmbeddingFilterCriterion::class,
				fn($c) => new XrmIncludeTagsEmbeddingFilterCriterion(
					$c->has(IEntityTagService::class) ? $c->get(IEntityTagService::class) : null,
					$c->get(XrmEntryContentProvider::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				XrmExcludeTagsEmbeddingFilterCriterion::class,
				fn($c) => new XrmExcludeTagsEmbeddingFilterCriterion(
					$c->has(IEntityTagService::class) ? $c->get(IEntityTagService::class) : null,
					$c->get(XrmEntryContentProvider::class)
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			)
			->set(
				XrmRetrievalCollectionDefinition::class,
				fn($c) => new XrmRetrievalCollectionDefinition(
					$c->get(DefaultRetrievalCollectionDefinition::class),
					$c->has(IEntityReaderIdentity::class) ? $c->get(IEntityReaderIdentity::class) : null,
					$c->has(IAuthorizationService::class) ? $c->get(IAuthorizationService::class) : null
				),
				IContainer::SHARED | IContainer::NOOVERWRITE
			);
	}

	// Implementation of ICheck

	public function checkDependencies() {
		return array(
			'missionbayplugin_installed' => $this->container->get('missionbayplugin') ? 'Ok' : 'missionbayplugin not installed'
		);
	}
}
