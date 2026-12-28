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

namespace Base3\MissionBayXrm\EmbeddingFilter;


use Base3\AssistantFoundation\Base\AbstractEmbeddingFilterCriterion;
use Base3\AssistantFoundation\Dto\EmbeddingSourceReference;
use Base3\ResourceFoundation\Api\IEntityStructureService;
use Base3\MissionBayXrm\Provider\XrmEntryContentProvider;

final class XrmEntryTypeEmbeddingFilterCriterion extends AbstractEmbeddingFilterCriterion {

	public function __construct(
		private readonly ?IEntityStructureService $structure,
		private readonly XrmEntryContentProvider $provider
	) {}

	public static function getName(): string {
		return 'xrmentrytypeembeddingfiltercriterion';
	}

	public function getSourceSystem(): string {
		return 'xrm';
	}

	/**
	 * Lists selectable native type aliases, not all raw catalogue records.
	 * @return array JSON schema for nonempty, unique type aliases.
	 * @throws \RuntimeException On malformed catalogue rows or failed native reads.
	 */
	public function getSchema(): array {
		if (!($this->provider->isActive() && $this->structure !== null)) return ['type' => 'object', 'not' => ['type' => 'object']];
		$aliases = [];
		foreach ($this->structure->getTypes() as $row) {
			if (!is_array($row) || !array_key_exists(
				'alias',
				$row
			) || ($row['alias'] !== null && !is_string($row['alias']))) {
				throw new \RuntimeException('Invalid Memora type catalogue.');
			}
			$alias = trim($row['alias'] ?? '');
			// Unnamed catalogue records cannot be selected by a type alias.
			if ($alias === '') continue;
			$aliases[$alias] = $alias;
		}
		ksort($aliases, SORT_STRING);
		$options = [];
		foreach ($aliases as $alias) $options[] = ['const' => $alias, 'title' => $alias];
		return [
			'type' => 'object',
			'properties' => [
				'values' => [
					'type' => 'array',
					'items' => [
						'type' => 'string',
						'oneOf' => $options
					],
					'uniqueItems' => true
				]
			],
			'required' => ['values']
		];
	}

	public function normalizeConfig(array $config): array {
		if (!($this->provider->isActive() && $this->structure !== null)) throw new \RuntimeException('XRM inventory criterion is unavailable.');
		return ['values' => $this->normalizeValues($config, true)];
	}

	public function matches(EmbeddingSourceReference $source, array $config): bool {
		if (!($this->provider->isActive() && $this->structure !== null)) throw new \RuntimeException('XRM inventory criterion is unavailable.');
		$this->assertSource($source);
		if ($source->sourceKind !== $this->provider->getSourceKind() || $source->containerId !== null
			|| $source->itemId === null || !ctype_digit($source->itemId)) throw new \InvalidArgumentException('Invalid XRM filter source.');
		$row = $this->provider->getEntryMetadata($source->sourceLocator, (int)$source->itemId);
		return $row !== null && in_array($row['type'], $config['values'], true);
	}
}
