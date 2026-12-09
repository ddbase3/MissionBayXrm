<?php declare(strict_types=1);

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
