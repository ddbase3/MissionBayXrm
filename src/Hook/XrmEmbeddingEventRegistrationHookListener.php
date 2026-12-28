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

namespace Base3\MissionBayXrm\Hook;

use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Event\Api\IEventManager;
use Base3\CoreFoundation\Hook\Api\IHookListener;
use Base3\ResourceFoundation\Event\EntryChangedEvent;
use Base3\MissionBay\Api\IEmbeddingOrchestratorScheduler;
use Base3\MissionBayXrm\MissionBayXrmPlugin;
use Base3\ResourceFoundation\Api\IEntityInventoryReader;
use Base3\ResourceFoundation\Api\IEntityInventoryGrantReader;

/**
 * Registers only native change notifications, after the shared schema is ready.
 */
final class XrmEmbeddingEventRegistrationHookListener implements IHookListener {

	private bool $registered = false;

	public function __construct(private readonly IContainer $container) {}

	public static function getSubscribedHooks(): array {
		return ['bootstrap.migrated' => 0];
	}

	public function isActive(): bool {
		return true;
	}

	public function handle(string $hookName, ...$args) {
		if ($hookName !== 'bootstrap.migrated' || $this->registered || !$this->container->has(MissionBayXrmPlugin::getName())
			|| !$this->container->has(IEntityInventoryReader::class)
			|| !$this->container->has(IEntityInventoryGrantReader::class)) return null;
		$this->container->get(IEventManager::class)->on(
			'*EntryChangedEvent',
			function(object|string $event): void {
				if (!$event instanceof EntryChangedEvent || $event->sourceSystem !== 'xrm') return;
				$this->container->get(IEmbeddingOrchestratorScheduler::class)->requestRefreshForSource(
					'xrm',
					'entry',
					$event->entryIds
				);
			}
		);
		$this->registered = true;
		return null;
	}
}
