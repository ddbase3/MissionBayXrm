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

namespace Base3\MissionBayXrm\Preset;

use Base3\CoreFoundation\Settings\Base\AbstractFixedSettingsDefinition;
use Base3\CoreFoundation\Translation\Api\ITranslation;
use Base3\MissionBay\Api\IAgentComponentPresetDefinition;
use Base3\MissionBayXrm\Resource\XrmStructureAgentTool;

/**
 * Permanent, configuration-free XRM structure tool preset.
 */
final class XrmStructureComponentPresetDefinition extends AbstractFixedSettingsDefinition implements IAgentComponentPresetDefinition {

	public function __construct(private readonly ITranslation $translation) {}

	public static function getName(): string { return 'xrmstructurecomponentpresetdefinition'; }
	public function getId(): string { return 'xrm_structure'; }
	public function getType(): string { return XrmStructureAgentTool::getName(); }
	public function getLabel(): string { return $this->translation->translate(
		'AgentResourceTypes',
		$this->getType(),
		'label'
	); }
	public function isEditable(): bool { return false; }

	public function getDefaultSettings(): array {
		return [
			'enabled' => true,
			'capabilities' => ['tool'],
			'config' => [],
			'docks' => [],
			'meta' => [
				'description' => $this->translation->translate(
					'AgentResourceTypes',
					$this->getType(),
					'description'
				)
			]
		];
	}
}
