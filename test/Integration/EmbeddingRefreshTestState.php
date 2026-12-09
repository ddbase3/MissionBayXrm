<?php declare(strict_types=1);

namespace Base3\MissionBayXrm\Test\Integration;

use Base3\CoreFoundation\State\Base\AbstractStateStore;

final class EmbeddingRefreshTestState extends AbstractStateStore {
	public array $values = [];
	public function get(string $key, mixed $default = null): mixed { return $this->values[$key] ?? $default; }
	public function set(string $key, mixed $value, ?int $ttlSeconds = null): void { $this->values[$key] = $value; }
	public function delete(string $key): bool { $found = isset($this->values[$key]); unset($this->values[$key]); return $found; }
	public function has(string $key): bool { return isset($this->values[$key]); }
}
