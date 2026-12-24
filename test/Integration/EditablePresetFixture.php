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

use Base3\CoreFoundation\Settings\Base\AbstractFixedSettingsDefinition;
use Base3\MissionBay\Api\IAgentComponentPresetDefinition;
use Base3\MissionBay\Resource\AgentTool\Log\LogAgentTool;

/**
 * Test-only fixed editable preset; not scanned as a production component.
 */
final class EditablePresetFixture extends AbstractFixedSettingsDefinition implements IAgentComponentPresetDefinition {

	public static function getName(): string { return 'editablepresetfixture'; }
	public function getId(): string { return 'fixture_log'; }
	public function getLabel(): string { return 'Fixture Log'; }
	public function getType(): string { return LogAgentTool::getName(); }
	public function isEditable(): bool { return true; }
	public function getDefaultSettings(): array {
		return [
			'enabled' => true,
			'capabilities' => ['tool'],
			'config' => [
				'scope' => 'fixture',
				'defaultlevel' => 'info'
			],
			'docks' => [],
			'meta' => []
		];
	}
}
