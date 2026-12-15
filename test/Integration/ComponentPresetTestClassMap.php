<?php declare(strict_types=1);

namespace Base3\MissionBayXrm\Test\Integration;

use Base3\Core\PluginClassMap;
use Base3\MissionBay\Api\IAgentComponentPresetDefinition;
use Base3\MissionBay\Api\IAgentResource;

/** Uses real definition discovery; isolates unrelated resource dependencies in the integration fixture. */
final class ComponentPresetTestClassMap extends PluginClassMap {

	public array $resources = [];
	public bool $duplicate = false;

	public function &getInstancesByInterface($interface) {
		if ($interface === IAgentResource::class) {
			$result = array_values($this->resources);
			return $result;
		}
		if ($interface === IAgentComponentPresetDefinition::class) {
			$result = parent::getInstancesByInterface($interface);
			$result[] = new EditablePresetFixture();
			if ($this->duplicate) $result[] = new EditablePresetFixture();
			return $result;
		}
		return parent::getInstancesByInterface($interface);
	}

	public function instantiate(string $class) {
		if (isset($this->resources[$class])) return clone $this->resources[$class];
		return parent::instantiate($class);
	}
}
