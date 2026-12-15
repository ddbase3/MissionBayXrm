<?php declare(strict_types=1);

namespace Base3\MissionBayXrm\Test\Integration;

use Base3\CoreFoundation\Settings\Base\AbstractFixedSettingsDefinition;
use Base3\MissionBay\Api\IAgentComponentPresetDefinition;
use Base3\MissionBay\Resource\AgentTool\Log\LogAgentTool;

/** Test-only fixed editable preset; not scanned as a production component. */
final class EditablePresetFixture extends AbstractFixedSettingsDefinition implements IAgentComponentPresetDefinition {

	public static function getName(): string { return 'editablepresetfixture'; }
	public function getId(): string { return 'fixture_log'; }
	public function getLabel(): string { return 'Fixture Log'; }
	public function getType(): string { return LogAgentTool::getName(); }
	public function isEditable(): bool { return true; }
	public function getDefaultSettings(): array {
		return ['enabled' => true, 'capabilities' => ['tool'], 'config' => ['scope' => 'fixture', 'defaultlevel' => 'info'], 'docks' => [], 'meta' => []];
	}
}
