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

namespace Base3\MissionBayXrm\Provider;


use Base3\AssistantFoundation\Api\IEmbeddingContentLookup;
use Base3\AssistantFoundation\Api\IEmbeddingSelectionAwareContentProvider;
use Base3\AssistantFoundation\Base\AbstractEmbeddingContentProvider;
use Base3\AssistantFoundation\Dto\ContentBatchDto;
use Base3\AssistantFoundation\Dto\ContentCursorDto;
use Base3\AssistantFoundation\Dto\ContentUnitDto;
use Base3\ResourceFoundation\Api\IEntityInventoryReader;
use Base3\ResourceFoundation\Api\IEntityInventoryGrantReader;
use Base3\ResourceFoundation\Api\IEntityRelationService;
use Base3\ResourceFoundation\Api\IEntityTagService;
use Base3\MissionBayXrm\Resource\XrmAccountMetaParserAgentResource;
use Base3\MissionBayXrm\EmbeddingFilter\XrmEntryTypeEmbeddingFilterCriterion;

/**
 * Complete native Memora inventory, enumerated by stable numeric ID.
 */
final class XrmEntryContentProvider extends AbstractEmbeddingContentProvider implements IEmbeddingContentLookup, IEmbeddingSelectionAwareContentProvider {

	private const CURSOR_DATE = '1970-01-01 00:00:00';

	public function __construct(
		private readonly ?IEntityInventoryReader $entries,
		private readonly ?IEntityInventoryGrantReader $grants,
		private readonly ?IEntityTagService $tags,
		private readonly ?IEntityRelationService $relations
	) {}

	public static function getName(): string {
		return 'xrmentrycontentprovider';
	}

	public function isActive() {
		return $this->entries !== null && $this->grants !== null
			&& $this->tags !== null && $this->relations !== null;
	}

	private function requireInventory(): void {
		if (!$this->isActive()) throw new \RuntimeException('XRM inventory is not available on this installation.');
	}

	public function getSourceSystem(): string {
		return 'xrm';
	}

	public function getSourceKind(): string {
		return 'entry';
	}

	/**
	 * {@inheritDoc}
	 */
	public function fetchChanged(ContentCursorDto $cursor, int $limit, array $filters = []): ContentBatchDto {
		$this->requireInventory();
		if ($cursor->changedAt !== self::CURSOR_DATE || $cursor->changedId < 0 || $limit <= 0) {
			throw new \InvalidArgumentException('Invalid XRM inventory cursor or limit.');
		}
		// Several configured type criteria are ANDed; values within one criterion
		// are ORed. Keep the exact same entry kind and identity as unfiltered scans.
		$types = null;
		foreach ($filters as $filter) {
			if (!$filter['criterion'] instanceof XrmEntryTypeEmbeddingFilterCriterion) continue;
			$values = $filter['config']['values'];
			$types = $types === null ? $values : array_values(array_intersect($types, $values));
		}
		$rows = $this->entries->getInventoryEntries($cursor->changedId, $limit, $types);
		if (count($rows) > $limit) throw new \RuntimeException('XRM inventory page exceeded its limit.');
		$units = [];
		$lastId = $cursor->changedId;
		foreach ($rows as $row) {
			$id = $this->entryId($row);
			if ($id <= $lastId) throw new \RuntimeException('XRM inventory IDs are not strictly ordered.');
			$units[] = $this->unitFromRow($row);
			$lastId = $id;
		}
		return new ContentBatchDto($units, new ContentCursorDto(self::CURSOR_DATE, $lastId));
	}

	/**
	 * {@inheritDoc}
	 */
	public function fetchUnitBySourceIntId(int $sourceIntId): ?ContentUnitDto {
		$this->requireInventory();
		if ($sourceIntId <= 0) throw new \InvalidArgumentException('Invalid XRM entry ID.');
		$row = $this->entries->getInventoryEntry($sourceIntId);
		if ($row === null) return null;
		if ($this->entryId($row) !== $sourceIntId) throw new \RuntimeException('Unexpected XRM entry ID.');
		return $this->unitFromRow($row);
	}

	private function unitFromRow(array $row): ContentUnitDto {
		$this->entryType($row);
		return new ContentUnitDto(
			$this->getSourceSystem(),
			$this->getSourceKind(),
			$this->entryUuid($row),
			null,
			$this->entryId($row),
			null,
			null,
			$this->versionDate(
				$row,
				'changed'
			),
			$this->entryEtag($row)
		);
	}

	/**
	 * Read current native entry metadata from the same complete inventory.
	 * @param string $sourceLocator Native UUID (32 uppercase hexadecimal characters).
	 * @param int $sourceIntId Native numeric lookup ID, verified against the UUID.
	 * @return array<string,mixed>|null Current metadata or definite absence.
	 * @throws \Throwable On invalid identity or failed source lookup.
	 */
	public function getEntryMetadata(string $sourceLocator, int $sourceIntId): ?array {
		return $this->readEntry($sourceLocator, $sourceIntId, false);
	}

	public function fetchContent(string $sourceLocator, ?int $containerObjId, ?int $sourceIntId): array {
		if ($containerObjId !== null || $sourceIntId === null) throw new \InvalidArgumentException('Invalid XRM entry scope.');
		$row = $this->readEntry($sourceLocator, $sourceIntId, true);
		if ($row === null) return [];
		$type = $this->entryType($row);
		// Native creation permits entries without a typed data row, even for a
		// type with a data table. LoadDataExtension then omits the data field.
		// A successful absence is not a read failure or a missing entry.
		$payload = array_key_exists('data', $row) ? $row['data'] : [];
		if (!is_array($payload)) {
			throw new \RuntimeException('Invalid native XRM typed data for entry ID ' . $sourceIntId . '.');
		}
		if ($type === 'account') $payload = XrmAccountMetaParserAgentResource::stripSensitivePayloadFields($payload);
		if ($type === 'file') unset($payload['tmpname'], $payload['preview']);
		// A stable payload order prevents spurious inventory changes.
		ksort($payload, SORT_STRING);
		$name = trim((string)($payload['name'] ?? $payload['tag'] ?? $row['name'] ?? ''));
		if ($name === '') $name = $type . ' #' . $sourceIntId;
		$tags = $this->tags->getEntryTags($sourceIntId);
		$tags = array_values(array_unique($tags));
		sort($tags, SORT_STRING);
		$allocs = $this->allocationIds($sourceIntId);
		$readers = ['user' => [], 'group' => []];
		foreach ($this->grants->getInventoryGrants($sourceIntId) as $grant) {
			$kind = $grant->subject->kind;
			if ($grant->subject->authority !== 'xrm' || $grant->resource->authority !== 'xrm'
				|| $grant->resource->type !== 'entry' || (string)$grant->resource->id !== (string)$sourceIntId
				|| !isset($readers[$kind]) || !ctype_digit((string)$grant->subject->id)
				|| (int)$grant->subject->id <= 0 || $grant->permission->scope !== 'entry'
				|| !in_array($grant->permission->permission, ['visitor', 'moderator', 'owner'], true)) {
				throw new \RuntimeException('Invalid native XRM entry grant.');
			}
			$id = (int)$grant->subject->id;
			// Memora's public user is not a reader through an owner-only grant.
			if ($kind === 'user' && $id === 1 && $grant->permission->permission === 'owner') continue;
			$readers[$kind][] = $id;
		}
		foreach ($readers as &$values) {
			$values = array_values(array_unique($values));
			sort($values, SORT_NUMERIC);
		}
		unset($values);
		$content = [
			'sysentry' => [
				'id' => $sourceIntId,
				'uuid' => $sourceLocator,
				'changed' => $this->versionDate($row, 'changed'),
				'created' => $this->versionDate($row, 'created'),
				'etag' => $this->entryEtag($row)
			],
			'type' => ['alias' => $type],
			'name' => $name,
			'tags' => $tags,
			'payload' => $payload
		];
		$result = [
			'title' => $name,
			'content' => $content,
			'metadata' => [
				'entry_uuid' => $sourceLocator,
				'entry_id' => $sourceIntId,
				'type_alias' => $type,
				// Public visitor and moderator grants both allow reading in Memora.
				'public' => in_array(1, $readers['user'], true) ? 1 : 0,
				'archive' => $this->archive($row),
				'users' => $readers['user'],
				'groups' => $readers['group'],
				'name' => $name,
				'created' => $content['sysentry']['created'],
				'changed' => $content['sysentry']['changed'],
				'tags' => $tags,
				'allocs' => $allocs
			]
		];
		// Do not silently discard an unreadable body or complete an invalid inventory.
		json_encode($result, JSON_THROW_ON_ERROR);
		return $result;
	}

	private function readEntry(string $uuid, int $id, bool $withPayload): ?array {
		$this->requireInventory();
		if ($id <= 0 || !preg_match(
			'/^[0-9A-F]{32}$/D',
			$uuid
		)) throw new \InvalidArgumentException('Invalid XRM entry identity.');
		$row = $this->entries->getInventoryEntry($id, $withPayload);
		if ($row === null) return null;
		if ($this->entryId($row) !== $id) throw new \RuntimeException('Unexpected XRM entry ID.');
		if ($this->entryUuid($row) !== $uuid) return null;
		$this->entryType($row);
		return $row;
	}

	/**
	 * Returns the complete local graph adjacency using Memora's native peer IDs.
	 * A peer need not be a local content entry or have an indexable UUID.
	 * @param int $id Positive native entry ID.
	 * @return int[] Sorted, unique positive peer IDs, including reference placeholders.
	 * @throws \Throwable On a failed relation read or an invalid peer ID.
	 */
	private function allocationIds(int $id): array {
		$ids = $this->relations->getRelationIds($id);
		foreach ($ids as $peerId) {
			if (!is_int($peerId) || $peerId <= 0) {
				throw new \RuntimeException('Invalid native XRM allocation for entry ID ' . $id . '.');
			}
		}
		$ids = array_values(array_unique($ids));
		sort($ids, SORT_NUMERIC);
		return $ids;
	}

	private function entryId(array $row): int {
		$id = filter_var($row['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if ($id === false) throw new \RuntimeException('Invalid native XRM entry ID.');
		$this->archive($row);
		return $id;
	}

	private function archive(array $row): int {
		$value = $row['archive'] ?? null;
		if (!in_array(
			$value,
			[
				0,
				'0',
				false,
				1,
				'1',
				true
			],
			true
		)) throw new \RuntimeException('Invalid native XRM archive state.');
		return (int)$value;
	}

	private function entryUuid(array $row): string {
		$uuid = strtoupper((string)($row['uuid'] ?? ''));
		if (!preg_match('/^[0-9A-F]{32}$/D', $uuid)) {
			throw new \RuntimeException('Invalid native XRM entry UUID for entry ID ' . $this->entryId($row) . ' (hex length ' . strlen($uuid) . ').');
		}
		return $uuid;
	}

	private function entryEtag(array $row): string {
		$etag = strtoupper((string)($row['etag'] ?? ''));
		if (!preg_match(
			'/^[0-9A-F]{32}$/D',
			$etag
		)) throw new \RuntimeException('Invalid native XRM version token.');
		return $etag;
	}

	private function entryType(array $row): string {
		$type = trim((string)($row['type'] ?? ''));
		if ($type === '') throw new \RuntimeException('Native XRM entry type unavailable for entry ID ' . $this->entryId($row) . '.');
		return $type;
	}

	private function versionDate(array $row, string $field): string {
		$date = (string)($row[$field] ?? '');
		if (!preg_match(
			'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',
			$date
		)) throw new \RuntimeException('Invalid native XRM entry timestamp.');
		return $date;
	}
}
