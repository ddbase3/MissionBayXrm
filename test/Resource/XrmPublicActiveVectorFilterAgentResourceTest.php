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

namespace Base3\MissionBayXrm\Test\Resource;

use PHPUnit\Framework\TestCase;
use Base3\MissionBayXrm\Resource\XrmPublicActiveVectorFilterAgentResource;

/**
 * @covers \Base3\MissionBayXrm\Resource\XrmPublicActiveVectorFilterAgentResource
 */
class XrmPublicActiveVectorFilterAgentResourceTest extends TestCase {

	public function testGetName(): void {
		$this->assertSame(
			'xrmpublicactivevectorfilteragentresource',
			XrmPublicActiveVectorFilterAgentResource::getName()
		);
	}

	public function testGetDescription(): void {
		$r = new XrmPublicActiveVectorFilterAgentResource('x1');

		$this->assertSame(
			'Restricts vector retrieval to public, non-archived XRM entries.',
			$r->getDescription()
		);
	}

	public function testGetRetrievalFilterReturnsMustPublicAndArchiveConstraints(): void {
		$r = new XrmPublicActiveVectorFilterAgentResource('x2');

		$spec = $r->getRetrievalFilter();

		$this->assertSame(
			[
				'must' => [
					['field' => 'public', 'operator' => 'eq', 'value' => 1],
					['field' => 'archive', 'operator' => 'eq', 'value' => 0]
				]
			],
			$spec
		);
	}
}
