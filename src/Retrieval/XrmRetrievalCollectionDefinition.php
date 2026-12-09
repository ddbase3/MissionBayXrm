<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of MissionBayXrm for BASE3 Framework.
 *
 * MissionBayXrm integrates XRM content with MissionBay agent workflows.
 * Its pipeline indexes XRM sysentries into a vector database.
 * Incremental updates, deduplication and deletions are coordinated.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 **********************************************************************/

namespace Base3\MissionBayXrm\Retrieval;


use Base3\AssistantFoundation\Dto\RetrievalIndexItem;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Authorization\Dto\ResourceReference;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\Memora\Api\IMemoraRoleResolver;
use Base3\MissionBay\Api\IRetrievalCollectionReadAccess;
use Base3\MissionBay\Api\IRetrievalCollectionSchema;
use Base3\MissionBay\Retrieval\DefaultRetrievalCollectionDefinition;

/** XRM metadata layered on the existing generic collection representation. */
final class XrmRetrievalCollectionDefinition implements IRetrievalCollectionSchema, IRetrievalCollectionReadAccess {

	private const META_TYPES = [
		'entry_uuid' => 'keyword', 'entry_id' => 'integer', 'type_alias' => 'keyword',
		'public' => 'integer', 'archive' => 'integer', 'name' => 'keyword',
		'tags' => 'keyword', 'allocs' => 'integer',
		'users' => 'integer', 'groups' => 'integer'
	];

	public function __construct(
		private readonly DefaultRetrievalCollectionDefinition $base,
		private readonly IMemoraRoleResolver $roles,
		private readonly IAuthorizationService $authorization
	) {}

	public static function getName(): string {
		return 'xrmretrievalcollectiondefinition';
	}

	public function getCollectionKeys(): array {
		return $this->base->getCollectionKeys();
	}

	public function getBackendCollectionName(string $collectionKey): string {
		return $this->base->getBackendCollectionName($collectionKey);
	}

	public function getIndexSchema(string $collectionKey): array {
		return $this->base->getIndexSchema($collectionKey);
	}

	public function getPayloadSchema(string $collectionKey): array {
		$schema = $this->base->getPayloadSchema($collectionKey);
		foreach (self::META_TYPES as $field => $type) $schema[$field] = ['type' => $type, 'index' => true];

		return $schema;
	}

	public function getAgentFilterSchema(string $collectionKey): array {
		$schema = $this->base->getAgentFilterSchema($collectionKey);
		foreach (['entry_uuid', 'type_alias', 'tags'] as $field) {
			$schema[$field] = ['type' => 'keyword', 'operators' => ['eq', 'in'], 'description' => 'Exact indexed XRM ' . $field . ' value.'];
		}
		$schema['entry_id'] = ['type' => 'integer', 'operators' => ['eq', 'in'], 'description' => 'Native XRM entry ID in this collection. Use allocs from a result to look up connected entries.'];
		$schema['allocs'] = ['type' => 'integer', 'operators' => ['eq', 'in'], 'description' => 'Native XRM peer entry IDs. Matches entries directly connected to any supplied ID.'];
		return $schema;
	}

	public function getAgentContextFields(string $collectionKey): array {
		return array_merge($this->base->getAgentContextFields($collectionKey), ['entry_uuid', 'entry_id', 'type_alias', 'name', 'tags', 'allocs']);
	}

	public function getContextSchema(string $collectionKey): array {
		return $this->base->getContextSchema($collectionKey);
	}

	public function getPhoneticEncoderNames(string $collectionKey, array $context = []): array {
		return $this->base->getPhoneticEncoderNames($collectionKey, $context);
	}

	public function validate(RetrievalIndexItem $item): void {
		$this->base->validate($item);
		$meta = $item->metadata;
		if (!in_array($meta['public'] ?? null, [0, 1], true) || !in_array($meta['archive'] ?? null, [0, 1], true)
			|| !is_string($meta['entry_uuid'] ?? null) || !preg_match('/^[0-9A-F]{32}$/D', $meta['entry_uuid'])
			|| !is_int($meta['entry_id'] ?? null) || $meta['entry_id'] <= 0
			|| !is_string($meta['type_alias'] ?? null) || trim($meta['type_alias']) === '') {
			throw new \RuntimeException('XRM index items require a valid native entry identity and archive state.');
		}
		foreach (['tags', 'allocs', 'users', 'groups'] as $field) {
			if (!is_array($meta[$field] ?? null) || !array_is_list($meta[$field])) throw new \RuntimeException('Invalid XRM index metadata list.');
			foreach ($meta[$field] as $value) {
				$valid = match ($field) {
					'users', 'groups', 'allocs' => is_int($value) && $value > 0,
					'tags' => is_string($value) && trim($value) !== ''
				};
				if (!$valid) throw new \RuntimeException('Invalid XRM index metadata value.');
			}
		}
		if ($meta['public'] !== (in_array(1, $meta['users'], true) ? 1 : 0)) {
			throw new \RuntimeException('Inconsistent XRM public reader metadata.');
		}
	}

	public function buildPayload(RetrievalIndexItem $item): array {
		$this->validate($item);
		$payload = $this->base->buildPayload($item);
		$meta = $item->metadata;
		foreach (self::META_TYPES as $field => $type) {
			if (array_key_exists($field, $meta)) $payload[$field] = $meta[$field];
		}
		// Business fields belong to the structured content consumed by the chunker.
		// The collection must not depend on a fixed catalogue of Memora entry types.
		return $payload;
	}

	public function projectPayload(string $collectionKey, array $payload): array {
		return array_intersect_key($payload, array_flip($this->getAgentContextFields($collectionKey)));
	}

	public function getReadFilter(string $collectionKey): ?array {
		$this->base->getBackendCollectionName($collectionKey);
		// Memora's own query extensions recognize this exact native permission.
		// Even for entry administrators, every candidate still needs entry/view.
		if ($this->authorization->decide(new AuthorizationRequest('base3', Permission::for('entry', 'admin')))->isAllowed()) {
			return null;
		}
		$users = $this->roles->getCurrentUserIds();
		$groups = $this->roles->getCurrentGroupIds();
		$should = [];
		if ($users !== []) $should[] = ['field' => 'users', 'operator' => 'in', 'value' => $users];
		if ($groups !== []) $should[] = ['field' => 'groups', 'operator' => 'in', 'value' => $groups];
		if ($should === []) throw new \RuntimeException('xrm_reader_identity_unavailable');
		return ['should' => $should];
	}

	public function getReadablePayloadKeys(string $collectionKey, array $payloads): array {
		$this->base->getBackendCollectionName($collectionKey);
		$requests = [];
		$entries = [];
		foreach ($payloads as $key => $payload) {
			$id = $payload['entry_id'] ?? null;
			$uuid = $payload['entry_uuid'] ?? null;
			if (!is_int($id) || $id <= 0 || ($payload['collection_key'] ?? null) !== $collectionKey
				|| !is_string($uuid) || preg_match('/^[0-9A-F]{32}$/D', $uuid) !== 1) continue;
			$entries[$key] = $id;
			$requests[$id] ??= new AuthorizationRequest('xrm', Permission::for('entry', 'view'), new ResourceReference('xrm', 'entry', $id));
		}
		if ($requests === []) return [];
		$decisions = $this->authorization->decideMany($requests);
		$allowed = [];
		foreach ($entries as $key => $id) {
			$decision = $decisions[$id] ?? null;
			if ($decision instanceof AuthorizationDecision && $decision->isAllowed()) $allowed[] = $key;
		}
		return $allowed;
	}
}
