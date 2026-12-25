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

use Base3\Core\Authorization\No\NoAuthorizationService;
use Base3\Core\Event\EventManager;
use Base3\Core\ServiceLocator;
use Base3\DataHawk\Compiler\MysqlReportQueryCompiler;
use Base3\Memora\Api\{IMemoraQueryService, IMemoraQueryExtension};
use Base3\Memora\Extension\{AccessExtension, BaseFieldsExtension, DefaultGroupingExtension, FilterByAllocExtension, FilterByArchiveExtension, FilterByCustomSqlExtension, FilterByEntryExtension, FilterByModuleExtension, FilterBySpecialSearchExtension, FilterByTagExtension, FilterByTypeExtension, LimitExtension, LoadAccessExtension, LoadDataExtension, LoadMetadataExtension, LoadNameExtension, LoadTagsExtension, LoadTypeExtension, OrderExtension};
use Base3\Memora\Query\MemoraQuerySchemaProvider;
use Base3\Memora\Service\{MemoraActivityService, MemoraEntityDataService, MemoraEntityFileService, MemoraProfileService, MemoraResourceAuthorizationService, MemoraStructureService, MemoraTagService};
use Base3\MissionBay\Context\AgentContext;
use Base3\MissionBay\Orchestrator\Validation\JsonSchemaValidator;
use Base3\MissionBayXrm\Resource\XrmReadAgentTool;
use Base3\MissionBayXrm\Test\Integration\EmbeddingRefreshTestClassMap;
use Base3\ResourceFoundation\Api\IFileStorage;
use Base3\ResourceFoundation\Dto\{QueryResult, TableMetadata};

$root = dirname(__DIR__, 4);
if (!defined('DIR_PLUGIN')) define('DIR_PLUGIN', $root . '/plugin/');
if (!defined('DIR_TMP')) define('DIR_TMP', sys_get_temp_dir() . '/');
require_once $root . '/bootstrap/Autoloader.php';
Base3\Bootstrap\Autoloader::register();

/**
 * Real DataHawk executor over a synthetic SQL database bridge.
 */
final class XrmReadSqlDatabase implements \Base3\CoreFoundation\Database\Api\IDatabase {
	private $process;
	private array $pipes = [];
	private array $last = [];
	public array $compiledSql = [];
	public ?string $failSql = null;
	public function __construct() {
		$this->process = proc_open(
			[
				'python3',
				__DIR__ . '/XrmReadSqlFixture.py'
			],
			[
				0 => [
					'pipe',
					'r'
				],
				1 => [
					'pipe',
					'w'
				],
				2 => STDERR
			],
			$this->pipes
		);
	}
	public function __destruct() { $this->disconnect(); }
	public function withConnectionScope(callable $work): mixed { return $work(); }

	public function connect(): void {}
	public function connected(): bool { return is_resource($this->process); }
	public function disconnect(): void { if ($this->connected()) { fclose($this->pipes[0]); fclose($this->pipes[1]); proc_close($this->process); } }
	public function request(array $request): array {
		if (isset($request['sql'])) {
			$this->compiledSql[] = $request['sql'];
			if ($this->failSql !== null && str_contains(
				$request['sql'],
				$this->failSql
			)) throw new RuntimeException('Injected database failure');
		}
		fwrite($this->pipes[0], json_encode($request, JSON_THROW_ON_ERROR) . "\n");
		$this->last = json_decode(fgets($this->pipes[1]), true, 512, JSON_THROW_ON_ERROR);
		if (isset($this->last['error'])) throw new RuntimeException($this->last['error'] . "\n" . ($request['sql'] ?? ''));
		return array_map(
			static fn(array $row): array => array_map(
				static fn($v) => is_array($v) && isset($v['blob']) ? hex2bin($v['blob']) : $v,
				$row
			),
			$this->last['rows']
		);
	}
	public function beginTransaction(): void { $this->request(['sql'=>'BEGIN']); }
	public function commit(): void { $this->request(['sql'=>'COMMIT']); }
	public function rollback(): void { $this->request(['sql'=>'ROLLBACK']); }
	public function nonQuery(string $query): void { $this->request(['sql'=>$query]); }
	public function scalarQuery(string $query): mixed { $row=$this->singleQuery($query); return $row ? reset($row) : null; }
	public function singleQuery(string $query): ?array { return $this->request(['sql'=>$query])[0] ?? null; }
	public function &listQuery(string $query): array { $rows=array_map(
		static fn($row)=>reset($row),
		$this->request(['sql'=>$query])
	); return $rows; }
	public function &multiQuery(string $query): array { $rows=$this->request(['sql'=>$query]); return $rows; }
	public function affectedRows(): int { return (int)($this->last['affected'] ?? 0); }
	public function insertId(): int|string { return $this->last['insert_id'] ?? 0; }
	public function escape(string $str): string { return addslashes($str); }
	public function isError(): bool { return isset($this->last['error']); }
	public function errorNumber(): int { return $this->isError() ? 1 : 0; }
	public function errorMessage(): string { return $this->last['error'] ?? ''; }
}
final class XrmReadSqlFixture implements IMemoraQueryService {
	public readonly XrmReadSqlDatabase $database;
	public array $compiledSql;
	private \Base3\Memora\Service\MemoraQueryServiceAdapter $inner;
	public function __construct() {
		$this->database = new XrmReadSqlDatabase();
		$this->compiledSql =& $this->database->compiledSql;
		$schema = new MemoraQuerySchemaProvider();
		$container = new ServiceLocator();
		$container->set('database', $this->database, true);
		$this->inner = new \Base3\Memora\Service\MemoraQueryServiceAdapter(
			new \Base3\DataHawk\Service\DefaultReportQueryService(
				$schema,
				new MysqlReportQueryCompiler($schema),
				$container
			)
		);
	}
	public function request(array $request): array { return $this->database->request($request); }
	public function executeQuery(array $queryJson): QueryResult { return $this->inner->executeQuery($queryJson); }
	public function runInTransaction(callable $operation): mixed { return $this->inner->runInTransaction($operation); }
	public function afterCommit(callable $operation): void { $this->inner->afterCommit($operation); }
	public function afterRollback(callable $operation): void { $this->inner->afterRollback($operation); }
	public function listTables(): array { return $this->inner->listTables(); }
	public function getTable(string $tableName): ?TableMetadata { return $this->inner->getTable($tableName); }
	public function listDomains(): array { return $this->inner->listDomains(); }
	public function listCategories(): array { return $this->inner->listCategories(); }
	public function listTags(): array { return $this->inner->listTags(); }
}
final class XrmReadFileFixture implements IFileStorage {
	public array $files = ['private/location' => 'hello'];
	public bool $failWrite = false;
	public bool $failDelete = false;
	public function list(string $path = ''): array { return array_keys($this->files); }
	public function read(string $path): string { return $this->files[$path] ?? throw new RuntimeException('Missing file'); }
	public function write(
		string $path,
		string $content
	): bool { $this->files[$path] = $content; if ($this->failWrite) { $this->failWrite = false; return false; } return true; }
	public function copy(
		string $source,
		string $target
	): bool { return $this->write(
		$target,
		$this->read($source)
	); }
	public function move(
		string $source,
		string $target
	): bool { return $this->copy(
		$source,
		$target
	) && $this->delete($source); }
	public function delete(string $path): bool { unset($this->files[$path]); if ($this->failDelete) { $this->failDelete = false; return false; } return true; }
	public function mkdir(string $path): bool { return true; }
	public function rmdir(string $path): bool { return true; }
	public function exists(string $path): bool { return isset($this->files[$path]); }
	public function stat(string $path): ?array { return $this->exists($path) ? ['size' => strlen($this->files[$path])] : null; }
}
$q = new XrmReadSqlFixture();
$users = new \Base3\MissionBayXrm\Test\Integration\RetrievalReadAccessTestUsermanager();
$users->groupIds = [3];
$roles = new \Base3\Memora\Service\MemoraRoleResolver($q,$users);
$no = new NoAuthorizationService();
$access = new AccessExtension($users, $roles, $no);
$map = new EmbeddingRefreshTestClassMap(new ServiceLocator());
$map->instances[IMemoraQueryExtension::class] = [
	new BaseFieldsExtension(),
	new FilterByEntryExtension(),
	new FilterByTypeExtension(),
	new FilterByModuleExtension($q),
	new FilterByTagExtension(),
	new FilterByAllocExtension(),
	new FilterByArchiveExtension(),
	new FilterBySpecialSearchExtension(
		$users,
		$access
	),
	new FilterByCustomSqlExtension(),
	$access,
	new LoadNameExtension(
		$users,
		$q
	),
	new LoadTypeExtension(),
	new LoadAccessExtension(
		$users,
		$roles,
		$no
	),
	new LoadDataExtension($q),
	new \Base3\Memora\Extension\LoadAllocsExtension(),
	new LoadMetadataExtension($q),
	new LoadTagsExtension($q),
	new DefaultGroupingExtension(),
	new OrderExtension(),
	new LimitExtension()
];
$structureAuthority = new class implements \Base3\CoreFoundation\Authorization\Api\IAuthorizationService {
	public bool $allow = false;
	public function getDefaultAuthority(): string { return 'base3'; }
	public function decide(\Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest $request): \Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision {
		return $this->allow && $request->authority === 'base3' && $request->permission->scope === 'system' && $request->permission->permission === 'admin'
			? \Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision::allow('fixture') : \Base3\CoreFoundation\Authorization\Dto\AuthorizationDecision::deny('fixture');
	}
	public function decideMany(array $requests): array { return array_map(
		fn($request) => $this->decide($request),
		$requests
	); }
};
$structure = new MemoraStructureService($q);
$structureAdmin = new \Base3\Memora\Service\MemoraStructureAdministrationService(
	$q,
	$structure,
	$structureAuthority,
	$users
);
$entries = new MemoraEntityDataService(
	$q,
	$map,
	new MemoraProfileService(
		$q,
		$users
	),
	$events = new EventManager(),
	$structure
);
$tags = new MemoraTagService($q,$entries,$structure);
$auth = new MemoraResourceAuthorizationService($entries,$users);
$tool = new XrmReadAgentTool(
	$entries,
	$structure,
	$structure,
	$tags,
	$tags,
	new MemoraActivityService(
		$q,
		$users,
		$entries,
		$auth
	),
	new MemoraEntityFileService(
		$entries,
		$storage = new XrmReadFileFixture(),
		$q
	),
	$auth,
	new \Base3\Core\Translation\NoTranslation\NoTranslation(),
	new \Base3\Memora\Service\MemoraUserDataService(
		$q,
		$users,
		$entries
	),
	$users
);
