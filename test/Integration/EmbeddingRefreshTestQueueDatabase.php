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

use Base3\CoreFoundation\Database\Base\AbstractDatabase;

/**
 * Exercises the emitted SQL and transaction boundaries using in-memory fixture rows.
 */
final class EmbeddingRefreshTestQueueDatabase extends AbstractDatabase {
	public array $requests = [];
	public array $seen = [];
	public array $vectorJobs = [];
	public ?\Closure $afterVectorSelect = null;
	public array $writes = [];
	public array $reads = [];
	public int $commits = 0;
	public int $rollbacks = 0;
	public bool $failUpsert = false;
	private int $nextId = 1;
	private ?array $snapshot = null;
	private array $result = [];
	public function connect(): void {}
	public function connected(): bool { return true; }
	public function escape(string $value): string { return addslashes($value); }
	public function isError(): bool { return false; }
	public function beginTransaction(): void { if ($this->snapshot !== null) throw new \LogicException('Nested fixture transaction.'); $this->snapshot = $this->seen; }
	public function commit(): void { if ($this->snapshot === null) throw new \LogicException('Missing fixture transaction.'); $this->snapshot = null; $this->commits++; }
	public function rollback(): void { if ($this->snapshot === null) throw new \LogicException('Missing fixture transaction.'); $this->seen = $this->snapshot; $this->snapshot = null; $this->rollbacks++; }
	public function nonQuery(string $query): void {
		$this->writes[] = $query;
		$sql = preg_replace('/\s+/', ' ', $query);
		if (str_starts_with(
			$sql,
			'INSERT INTO base3_embedding_job'
		) && str_contains(
			$sql,
			"'refresh', 'pending'"
		)) {
			preg_match_all(
				"/\\('([^']+)', UNHEX\\('([A-F0-9]{32})'\\), '([^']+)', (\\d+), '[^']+', '([a-f0-9]{32})', 'refresh'/",
				$sql,
				$matches,
				PREG_SET_ORDER
			);
			if ($matches === []) throw new \LogicException('Invalid refresh insert SQL.');
			foreach ($matches as $m) {
				$jobId = $this->nextId++;
				$this->requests[$jobId] = [
					'job_id' => $jobId,
					'scope' => $m[1],
					'cid' => $m[2],
					'kind' => $m[3],
					'source_int_id' => (int)$m[4],
					'token' => $m[5],
					'attempts' => 0
				];
			}
			return;
		}
		if (str_starts_with($sql, 'UPDATE base3_embedding_job j LEFT JOIN base3_embedding_job r')) {
			preg_match('/j.job_id IN \(([^)]+)\)/', $sql, $ids);
			preg_match("/j.claim_token = '([^']+)'/", $sql, $token);
			foreach ($this->eligibleVectorJobs($sql) as $row) {
				$id = $row['job_id'];
				if (!in_array($id, array_map('intval', explode(',', $ids[1])), true)) continue;
				$this->vectorJobs[$id]['state'] = 'running';
				$this->vectorJobs[$id]['claim_token'] = $token[1];
				$this->vectorJobs[$id]['attempts']++;
			}
			return;
		}
		if (str_starts_with($sql, "UPDATE base3_embedding_job SET state = 'done'")) {
			preg_match('/job_id = (\d+)/', $sql, $id);
			$jobId = (int)$id[1];
			if (isset($this->vectorJobs[$jobId])) {
				if ($this->vectorJobs[$jobId]['scope'] !== $this->scope($sql) || !str_contains(
					$sql,
					"claim_token = '" . $this->vectorJobs[$jobId]['claim_token'] . "'"
				)) throw new \LogicException('Incorrect fixture acknowledgement.');
				$this->vectorJobs[$jobId]['state'] = 'done';
			}
			return;
		}
		if (str_contains($sql, "job_type = 'refresh'") && preg_match('/job_id IN \(([^)]+)\)/', $sql, $m)) {
			foreach (explode(',', $m[1]) as $jobId) {
				$id = (int)$jobId;
				if (!isset($this->requests[$id]) || $this->requests[$id]['scope'] !== $this->scope($sql)) throw new \LogicException('Refresh acknowledgement crossed scope.');
				if (str_starts_with($sql, 'DELETE FROM')) unset($this->requests[$id]);
				else $this->requests[$id]['attempts']++;
			}
			return;
		}
		if (str_starts_with(
			$sql,
			'INSERT INTO base3_embedding_job'
		) && $this->failUpsert && str_contains(
			$sql,
			"'upsert','pending'"
		)) throw new \RuntimeException('Queue write failed.');
		if (str_starts_with($sql, 'INSERT INTO base3_embedding_seen')) {
			if (!preg_match(
				"/VALUES \\('([^']+)', UNHEX\\('([A-F0-9]{32})'\\), '([^']+)', '([^']+)', '([^']+)', NULL, (\\d+), '([^']+)', '([^']+)', NOW\\(\\), '([^']*)'/",
				$sql,
				$m
			)) throw new \LogicException('Invalid fixture seen insert: ' . $sql);
			$this->seen[$m[1]][$m[2]] = [
				'cid' => $m[2],
				'source_system' => $m[3],
				'source_kind' => $m[4],
				'source_locator' => $m[5],
				'source_int_id' => (int)$m[6],
				'last_seen_version' => $m[7],
				'last_seen_version_token' => $m[8],
				'inventory_scan_token' => $m[9],
				'missing_since' => null,
				'deleted_at' => null
			];
			return;
		}
		if (str_starts_with($sql, 'UPDATE base3_embedding_seen')) {
			preg_match("/content_id = UNHEX\\('([^']+)'\\)/", $sql, $m);
			$cid = $m[1]; $scope = $this->scope($sql);
			if (str_contains(
				$sql,
				'SET missing_since = NOW()'
			)) $this->seen[$scope][$cid]['missing_since'] = 'now';
			elseif (preg_match(
				"/inventory_scan_token = '([^']*)'/",
				$sql,
				$m
			)) $this->seen[$scope][$cid]['inventory_scan_token'] = $m[1];
			else throw new \LogicException('Unexpected inventory fixture update.');
			return;
		}
		if (str_starts_with(
			$sql,
			'INSERT INTO base3_embedding_job'
		) || str_starts_with(
			$sql,
			'UPDATE base3_embedding_job'
		)) return;
		throw new \LogicException('Unexpected fixture SQL: ' . $sql);
	}
	public function &multiQuery(string $query): array {
		$this->reads[] = $query;
		$sql = preg_replace('/\s+/', ' ', $query);
		if (str_starts_with(trim($sql), 'WITH latest_job AS (')) {
			if ($this->seen !== [] || $this->requests !== []) throw new \LogicException('Only empty inventory monitoring is supported by this fixture.');
			$this->result = [];
			return $this->result;
		}
		$scope = $this->scope($sql);
		$limit = preg_match('/ LIMIT (\d+)$/', trim($sql), $m) ? (int)$m[1] : PHP_INT_MAX;
		if (str_contains(
			$sql,
			'FROM base3_embedding_job WHERE'
		) && str_contains(
			$sql,
			"job_type = 'refresh'"
		)) {
			$rows = array_values(
				array_filter(
					$this->requests,
					static fn(array $r): bool => $r['scope'] === $scope
				)
			);
			usort(
				$rows,
				static fn(
					array $a,
					array $b
				): int => [
					$a['attempts'],
					$a['job_id']
				] <=> [
					$b['attempts'],
					$b['job_id']
				]
			);
		} elseif (str_contains($sql, 'FROM base3_embedding_seen')) {
			$rows = array_values($this->seen[$scope] ?? []);
			if (preg_match('/source_int_id IN \(([^)]+)\)/', $sql, $m)) {
				$ids = array_map('intval', explode(',', $m[1]));
				$rows = array_values(
					array_filter(
						$rows,
						static fn(array $r): bool => in_array(
							$r['source_int_id'],
							$ids,
							true
						) && $r['missing_since'] === null
					)
				);
			} elseif (preg_match("/inventory_scan_token <> '([^']*)'/", $sql, $m)) {
				$token = $m[1];
				$rows = array_values(
					array_filter(
						$rows,
						static fn(array $r): bool => $r['inventory_scan_token'] !== $token && $r['missing_since'] === null
					)
				);
			} elseif (str_contains($sql, 'content_id IN (')) {
				preg_match_all("/UNHEX\\('([^']+)'\\)/", $sql, $m);
				$rows = array_values(
					array_filter(
						$rows,
						static fn(array $r): bool => in_array(
							$r['cid'],
							$m[1],
							true
						)
					)
				);
			} else throw new \LogicException('Unexpected fixture inventory read.');
		} elseif (str_starts_with($sql, 'SELECT j.job_id')) {
			$rows = array_map(
				static fn(array $r): array => ['job_id' => $r['job_id']],
				$this->eligibleVectorJobs($sql)
			);
			if ($this->afterVectorSelect !== null) {
				$callback = $this->afterVectorSelect;
				$this->afterVectorSelect = null;
				$callback();
			}
		} elseif (str_starts_with($sql, 'SELECT job_id, job_type, attempts,')) {
			preg_match('/job_id IN \(([^)]+)\)/', $sql, $ids);
			preg_match("/claim_token = '([^']+)'/", $sql, $token);
			$ids = array_map('intval', explode(',', $ids[1]));
			$rows = array_values(
				array_filter(
					$this->vectorJobs,
					static fn(array $r): bool =>
				$r['scope'] === $scope && $r['state'] === 'running' && $r['claim_token'] === $token[1] && in_array(
					$r['job_id'],
					$ids,
					true
				)
				)
			);
		} else throw new \LogicException('Unexpected fixture read: ' . $sql);
		$this->result = array_slice($rows, 0, $limit);
		return $this->result;
	}
	private function eligibleVectorJobs(string $sql): array {
		if (!str_contains(
			$sql,
			"j.job_type IN ('upsert','delete')"
		) || !str_contains(
			$sql,
			"r.job_type = 'refresh' AND r.state = 'pending'"
		)
			|| !str_contains(
				$sql,
				'r.job_id IS NULL'
			)) throw new \LogicException('Missing refresh exclusion in vector claim.');
		$scope = $this->scope($sql);
		$scanToken = preg_match("/s.inventory_scan_token = '([^']+)'/", $sql, $m) ? $m[1] : null;
		if ($scanToken !== null && (!str_contains(
			$sql,
			"j.job_type = 'upsert'"
		) || !str_contains(
			$sql,
			's.missing_since IS NULL AND s.deleted_at IS NULL'
		)
			|| !str_contains(
				$sql,
				's.last_seen_version = j.source_version'
			) || !str_contains(
				$sql,
				"COALESCE(s.last_seen_version_token, '') = j.source_version_token"
			))) throw new \LogicException('Missing current inventory eligibility.');
		$rows = array_values(
			array_filter(
				$this->vectorJobs,
				function(array $r) use ($scope, $scanToken): bool {
			if ($r['scope'] !== $scope || $r['state'] !== 'pending' || !in_array(
				$r['job_type'],
				[
					'upsert',
					'delete'
				],
				true
			)) return false;
			foreach ($this->requests as $request) {
				if ($request['scope'] === $scope && $request['kind'] === $r['source_kind'] && $request['source_int_id'] === $r['source_int_id']) return false;
			}
			if ($scanToken === null) return true;
			$seen = $this->seen[$scope][$r['content_id_hex']] ?? null;
			return $r['job_type'] === 'upsert' && $seen !== null && $seen['source_kind'] === $r['source_kind'] && $seen['inventory_scan_token'] === $scanToken
				&& $seen['missing_since'] === null && $seen['deleted_at'] === null
				&& $seen['last_seen_version'] === $r['source_version'] && $seen['last_seen_version_token'] === $r['source_version_token'];
		}
			)
		);
		usort(
			$rows,
			static fn(
				array $a,
				array $b
			): int => [
				-$a['priority'],
				$a['job_id']
			] <=> [
				-$b['priority'],
				$b['job_id']
			]
		);
		return $rows;
	}

	private function scope(string $sql): string {
		if (!preg_match(
			"/orchestrator_id = '([^']+)'/",
			$sql,
			$m
		)) throw new \LogicException('Missing fixture scope: ' . $sql);
		return $m[1];
	}
}
