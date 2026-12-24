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

namespace Base3\MissionBayXrm\Test\Integration;

use Base3\MissionBay\Api\IEmbeddingFlowDefinitionFactory;
use Base3\MissionBay\Api\IEmbeddingSourceDefinition;
use Base3\MissionBayXrm\Embedding\XrmEmbeddingSourceDefinition;

final class EmbeddingRefreshTestFactory implements IEmbeddingFlowDefinitionFactory {
	public function resolveSourceForCollection(string $collectionKey): IEmbeddingSourceDefinition {
		if (!in_array(
			$collectionKey,
			[
				'a',
				'b',
				'c'
			],
			true
		)) throw new \InvalidArgumentException('Unknown fixture collection.');
		return new XrmEmbeddingSourceDefinition();
	}
	public function create(
		string $orchestratorId,
		string $sourceSystem,
		array $config
	): array { throw new \LogicException('No embedding flow may run here.'); }
}
