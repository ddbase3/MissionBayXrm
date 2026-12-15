<?php declare(strict_types=1);

namespace Base3\MissionBayXrm\Preset;

use Base3\CoreFoundation\Settings\Base\AbstractFixedSettingsDefinition;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\MissionBay\Api\IAgentComponentPresetDefinition;
use Base3\MissionBayXrm\Resource\XrmReadAgentTool;

/** Permanent, configuration-free XRM read tool preset. */
final class XrmReadComponentPresetDefinition extends AbstractFixedSettingsDefinition implements IAgentComponentPresetDefinition {

	public function __construct(private readonly ITranslation $translation) {}

	public static function getName(): string { return 'xrmreadcomponentpresetdefinition'; }
	public function getId(): string { return 'xrm_read'; }
	public function getType(): string { return XrmReadAgentTool::getName(); }
	public function getLabel(): string { return $this->translation->translate('AgentResourceTypes', $this->getType(), 'label'); }
	public function isEditable(): bool { return false; }

	public function getDefaultSettings(): array {
		return [
			'enabled' => true,
			'capabilities' => ['tool'],
			'config' => [],
			'docks' => [],
			'meta' => ['description' => $this->translation->translate('AgentResourceTypes', $this->getType(), 'description')]
		];
	}
}
