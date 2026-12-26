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

use Base3\ResourceFoundation\Api\IEntityDataService;

/**
 * Models native query results, not an alternative ACL implementation.
 */
final class RetrievalReadAccessTestEntries implements IEntityDataService {
	public array $rows = [];
	public array $calls = [];
	public bool $unavailable = false;
	public ?\Closure $afterRead = null;

	public function getEntries(array $options = []): array {
		$this->calls[] = $options;
		if ($this->unavailable) throw new \RuntimeException('Memora unavailable.');
		if (($options['loadaccess'] ?? null) !== true || !is_array($options['entry'] ?? null)) {
			throw new \LogicException('Expected batched native access lookup.');
		}
		$rows = array_values(array_intersect_key($this->rows, array_flip($options['entry'])));
		if ($this->afterRead !== null) {
			$callback = $this->afterRead;
			$this->afterRead = null;
			$callback();
		}
		return $rows;
	}

	public function getEntriesPage(array $options = []): array { throw new \LogicException('Unexpected paginated entry query.'); }

	public function getEntry(int|string $id, array $options = []): ?array {
		throw new \LogicException('Expected a batched access lookup, not individual source reads.');
	}

	public function createEntry(array $data): int|string { throw new \LogicException('Read-only test.'); }
	public function updateEntry(
		int|string $id,
		array $patch
	): int|string { throw new \LogicException('Read-only test.'); }
	public function deleteEntry(int|string $id): bool { throw new \LogicException('Read-only test.'); }
}
