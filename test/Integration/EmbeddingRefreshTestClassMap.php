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
