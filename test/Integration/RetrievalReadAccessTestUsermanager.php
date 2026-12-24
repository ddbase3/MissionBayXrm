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

use Base3\Core\Usermanager\No\NoUsermanager;
use Base3\CoreFoundation\Usermanager\Group;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\CoreFoundation\Usermanager\User;

final class RetrievalReadAccessTestUsermanager extends NoUsermanager {
	public ?int $userId = 42;
	public array $groupIds = [5];
	public bool $entryAdmin = false;
	public bool $unavailable = false;

	public function getUser() {
		if ($this->unavailable) throw new \RuntimeException('Identity unavailable.');
		return $this->userId === null ? null : User::fromArray(['id' => $this->userId, 'userid' => 'reader']);
	}

	public function getGroups() {
		if ($this->unavailable) throw new \RuntimeException('Membership unavailable.');
		return array_map(static fn(int $id): Group => Group::fromArray(['id' => $id]), $this->groupIds);
	}

	public function getPermissions() {
		return $this->entryAdmin ? [Permission::for('entry', 'admin')] : [];
	}
}
