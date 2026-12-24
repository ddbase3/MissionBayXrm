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

use Base3\Memora\Api\IMemoraQueryService;
use Base3\ResourceFoundation\Dto\QueryResult;
use Base3\ResourceFoundation\Dto\TableMetadata;

/**
 * Native query fixture; no SQL execution or authorization claim.
 */
final class EmbeddingRefreshTestNativeQuery implements IMemoraQueryService {
	public array $entries = [];
	public array $typedRows = [];
	public ?int $failTypedReadAt = null;
	public array $typeCatalogue = [['id' => 2, 'alias' => 'text', 'dbtable' => '', 'primary' => 'id']];
	public array $tagCatalogue = [['tag' => 'keep'], ['tag' => 'new']];
	public bool $failCatalogue = false;
	public array $tags = [];
	public array $users = [];
	public array $groups = [];
	public array $relations = [];
	public array $queries = [];
	public bool $failTransaction = false;
	public bool $failRead = false;
	public int $commits = 0;
	public ?\Closure $afterRead = null;
	public ?\Closure $applyTransaction = null;
	public function runInTransaction(callable $operation): mixed { return $operation(); }
	public function afterCommit(callable $operation): void { $operation(); }
	public function afterRollback(callable $operation): void { throw new \LogicException('External rollback is not modeled by this inventory fixture.'); }
	public function listTables(): array { return []; }
	public function getTable(string $tableName): ?TableMetadata { return null; }
	public function listDomains(): array { return []; }
	public function listCategories(): array { return []; }
	public function listTags(): array { return []; }
	public function executeQuery(array $query): QueryResult {
		$this->queries[] = $query;
		$type = $query['type'];
		$table = $query['table'] ?? '';
		if ($type === 'transaction') {
			if ($this->failTransaction) throw new \RuntimeException('Native transaction failed.');
			if ($this->applyTransaction !== null) ($this->applyTransaction)($query['queries']);
			$this->commits++;
			return new QueryResult([], [], null, false, 1);
		}
		if ($type === 'insert' && $table === 'base3system_sysentry') return new QueryResult(
			[],
			[],
			null,
			false,
			1,
			22
		);
		if ($type === 'delete' && $table === 'base3system_sysentry') {
			$id = (int)$query['where']['params'][1];
			$exists = isset($this->entries[$id]);
			unset($this->entries[$id]);
			return new QueryResult([], [], null, false, (int)$exists);
		}
		if ($type !== 'select') throw new \LogicException('Unexpected native fixture write.');
		if ($this->failCatalogue && in_array($table, ['base3system_systype', 'base3system_systagdesc'], true)) {
			throw new \RuntimeException('Native catalogue unavailable.');
		}
		$where = $query['where'] ?? [];
		$condition = isset($where['type']) ? $where : ($where[0] ?? []);
		$id = $condition['params'][1] ?? 0;
		if (array_key_exists($table, $this->typedRows)) {
			if ($this->failTypedReadAt !== null && in_array(
				$this->failTypedReadAt,
				$id,
				true
			)) throw new \RuntimeException('Native typed data query failed.');
			return new QueryResult(
				[],
				array_values(
					array_filter(
						$this->typedRows[$table],
						static fn(array $row): bool => in_array(
							$row[$condition['params'][0]['field']],
							$id,
							true
						)
					)
				)
			);
		}
		$rows = match ($table) {
			'base3system_sysentry' => $this->entryRows($where, $query['limit'] ?? 200),
			'base3system_systype' => $this->typeCatalogue,
			'base3system_systag' => array_map(
				static fn(string $tag): array => ['tag' => $tag],
				$this->tags[(int)$id] ?? []
			),
			'base3system_systagdesc' => $this->tagCatalogue,
			'base3system_sysallocview' => array_map(
				static fn(int $peer): array => ['peer_id' => $peer],
				$this->relations[(int)$id] ?? []
			),
			'base3system_sysuseraccess' => $this->users[(int)$id] ?? [],
			'base3system_sysgroupaccess' => $this->groups[(int)$id] ?? [],
			'base3system_sysuser', 'base3system_sysgroup' => [['id' => (int)$id]],
			default => throw new \LogicException('Unexpected native fixture table: ' . $table)
		};
		if ($table === 'base3system_sysentry' && in_array(
			'type_dbtable',
			array_column(
				$query['fields'] ?? [],
				'alias'
			),
			true
		)) {
			// Simulate the native SELECT only. The real LoadDataExtension must query
			// the separate data table and attach its result itself.
			foreach ($rows as &$row) {
				unset($row['data']);
				foreach ($this->typeCatalogue as $definition) {
					if ($definition['id'] !== $row['type_id']) continue;
					$row['type_alias'] = $definition['alias'];
					$row['type_dbtable'] = $definition['dbtable'];
					$row['type_primary'] = $definition['primary'];
					break;
				}
			}
			unset($row);
		}
		return new QueryResult([], $rows);
	}
	private function entryRows(array $where, int $limit): array {
		if ($this->failRead) throw new \RuntimeException('Native source unavailable.');
		$rows = array_values(
			array_filter(
				$this->entries,
				fn(array $row): bool => $this->matchesEntry(
					$where,
					$row
				)
			)
		);
		usort($rows, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
		if ($this->afterRead !== null) { $callback = $this->afterRead; $this->afterRead = null; $callback(); }
		return array_slice($rows, 0, $limit);
	}

	private function matchesEntry(array $where, array $row): bool {
		if (!isset($where['type'])) {
			foreach ($where as $condition) if (!$this->matchesEntry($condition, $row)) return false;
			return true;
		}
		$params = $where['params'];
		if ($where['operator'] === 'AND') return $this->matchesEntry($params, $row);
		$field = $params[0]['field'];
		if (($params[0]['table'] ?? '') === 'base3system_systype' && $field === 'alias') $field = 'type';
		if (!array_key_exists(
			$field,
			$row
		)) throw new \LogicException('Missing native fixture field: ' . $field);
		$value = $row[$field];
		return match ($where['operator']) {
			'=' => $value == $params[1],
			'!=' => $value != $params[1],
			'IN' => in_array($value, is_array($params[1]) ? $params[1] : array_slice($params,1), true),
			'>' => $value > $params[1],
			default => throw new \LogicException('Unexpected native fixture predicate: ' . $where['operator'])
		};
	}
}
