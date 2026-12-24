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

namespace Base3\MissionBayXrm\Resource;

use Base3\AssistantFoundation\Api\IRetrievalFilterProvider;
use Base3\MissionBay\Resource\AbstractAgentResource;

/**
 * XrmPublicActiveVectorFilterAgentResource
 *
 * Optional public/active content selection, not native read authorization:
 * - public = 1
 * - archive = 0
 *
 * This filter is intended to be docked into RetrievalAgentTool
 * and merged with other filter sources upstream. Collection-owned native
 * authorization always applies independently.
 */
final class XrmPublicActiveVectorFilterAgentResource extends AbstractAgentResource implements IRetrievalFilterProvider {

	public static function getName(): string {
		return 'xrmpublicactivevectorfilteragentresource';
	}

	public function getDescription(): string {
		return 'Restricts vector retrieval to public, non-archived XRM entries.';
	}

	public function getRetrievalFilter(): ?array {
		return [
			'must' => [
				['field' => 'public', 'operator' => 'eq', 'value' => 1],
				['field' => 'archive', 'operator' => 'eq', 'value' => 0]
			]
		];
	}
}
