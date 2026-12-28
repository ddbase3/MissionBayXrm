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
use Base3\ResourceFoundation\Api\IEntityTagService;
use Base3\MissionBayXrm\Provider\XrmEntryContentProvider;

/**
 * Shared native tag catalogue and matching for the two XRM tag criteria.
 */
abstract class AbstractXrmTagEmbeddingFilterCriterion extends AbstractEmbeddingFilterCriterion {

	public function __construct(
		private readonly ?IEntityTagService $tags,
		private readonly XrmEntryContentProvider $provider
	) {}

	public function getSourceSystem(): string {
		return 'xrm';
	}

	/**
	 * Lists selectable native tag names using the same nonempty string semantics as assigned tags.
	 * @return array JSON schema for nonempty, unique tag names.
	 * @throws \RuntimeException On malformed catalogue rows or failed native reads.
	 */
	public function getSchema(): array {
		if (!($this->provider->isActive() && $this->tags !== null)) return ['type' => 'object', 'not' => ['type' => 'object']];
		$tags = [];
		foreach ($this->tags->getTags() as $row) {
			if (!is_array($row) || !array_key_exists(
				'tag',
				$row
			) || ($row['tag'] !== null && !is_string($row['tag']))) {
				throw new \RuntimeException('Invalid Memora tag catalogue.');
			}
			$tag = trim($row['tag'] ?? '');
			if ($tag === '') continue;
			$tags[$tag] = $tag;
		}
		ksort($tags, SORT_STRING);
		$options = [];
		foreach ($tags as $tag) $options[] = ['const' => $tag, 'title' => $tag];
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
		if (!($this->provider->isActive() && $this->tags !== null)) throw new \RuntimeException('XRM inventory criterion is unavailable.');
		return ['values' => $this->normalizeValues($config, true)];
	}

	public function matches(EmbeddingSourceReference $source, array $config): bool {
		if (!($this->provider->isActive() && $this->tags !== null)) throw new \RuntimeException('XRM inventory criterion is unavailable.');
		$this->assertSource($source);
		if ($source->sourceKind !== $this->provider->getSourceKind() || $source->containerId !== null
			|| $source->itemId === null || !ctype_digit($source->itemId)) throw new \InvalidArgumentException('Invalid XRM filter source.');
		if ($this->provider->getEntryMetadata(
			$source->sourceLocator,
			(int)$source->itemId
		) === null) return false;
		$tags = $this->tags->getEntryTags((int)$source->itemId);
		return $this->acceptsTags($tags, $config['values']);
	}

	/**
	 * Evaluate the criterion against the current native tag set.
	 * @param string[] $tags Current entry tags.
	 * @param string[] $values Normalized configured tags.
	 * @return bool Whether the entry is admitted by this criterion.
	 */
	abstract protected function acceptsTags(array $tags, array $values): bool;
}
