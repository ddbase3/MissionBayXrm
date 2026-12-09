<?php declare(strict_types=1);

namespace Base3\MissionBayXrm\Test\Integration;

use Base3\Core\PluginClassMap;

final class EmbeddingRefreshTestClassMap extends PluginClassMap {
	public array $instances = [];
	public array $named = [];
	public function &getInstanceByInterfaceName($interface, $name, $retry = false) {
		$result = $this->named[$interface][$name] ?? null;
		return $result;
	}
	public function &getInstancesByInterface($interface) {
		$result = $this->instances[$interface] ?? [];
		return $result;
	}
}
