<?php declare(strict_types=1);

namespace Base3\MissionBayXrm\Test\Integration;

use Base3\MissionBay\Api\IEmbeddingFlowDefinitionFactory;
use Base3\MissionBay\Api\IEmbeddingSourceDefinition;
use Base3\MissionBayXrm\Embedding\XrmEmbeddingSourceDefinition;

final class EmbeddingRefreshTestFactory implements IEmbeddingFlowDefinitionFactory {
	public function resolveSourceForCollection(string $collectionKey): IEmbeddingSourceDefinition {
		if (!in_array($collectionKey, ['a', 'b', 'c'], true)) throw new \InvalidArgumentException('Unknown fixture collection.');
		return new XrmEmbeddingSourceDefinition();
	}
	public function create(string $orchestratorId, string $sourceSystem, array $config): array { throw new \LogicException('No embedding flow may run here.'); }
}
