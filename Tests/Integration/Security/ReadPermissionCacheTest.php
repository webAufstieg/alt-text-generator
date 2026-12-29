<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Integration\Security;

use AutoAltAi\AltTextGenerator\Tests\Support\FolderPolicyFixture;
use AutoAltAi\AltTextGenerator\Service\FileAccessService;
use AutoAltAi\AltTextGenerator\Service\FileGenerateRequestFactory;
use AutoAltAi\AltTextGenerator\Service\FilenameQualityService;
use AutoAltAi\AltTextGenerator\Service\HistoryService;
use AutoAltAi\AltTextGenerator\Service\ImageScannerService;
use AutoAltAi\AltTextGenerator\Service\RenameFileQueryService;
use AutoAltAi\AltTextGenerator\Service\RenameHistoryRepository;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Regression guard for the restricted-editor performance review of PR #3.
 *
 * One simulated backend module request as a non-admin editor (rename statistics,
 * the chunked "poor filenames" tab, the file and history tabs, generation history
 * and the dashboard scan) must check every file's read permission at most once.
 * Real TYPO3/DBAL queries run against SQLite; only FAL storage and file objects
 * are mocked, so the storage's read callback is the permission-check counter.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReadPermissionCacheTest extends TestCase
{
    use FolderPolicyFixture;

    private const FILES = 50;
    /** Small on purpose: 47 readable files need several scan chunks. */
    private const CHUNK_SIZE = 7;
    private const EDITOR_UID = 7;

    private Connection $db;
    private ConnectionPool $pool;
    private ResourceFactory $resources;
    private BackendUserAuthentication $editor;
    private array $globals = [];
    /** @var array<int, true> */
    private array $denied = [2 => true, 17 => true, 33 => true];
    /** @var array<int, int> Read checks per file UID since the last reset. */
    private array $readChecks = [];
    /** @var list<string> */
    public array $queries = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Run the SecurityIntegration suite with pdo_sqlite enabled.');
        }
        foreach (['BE_USER', 'TCA', 'TYPO3_CONF_VARS', 'TYPO3_REQUEST'] as $name) {
            $this->globals[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
        }
        $GLOBALS['TCA'] = [];
        $GLOBALS['TYPO3_CONF_VARS']['DB']['additionalQueryRestrictions'] = [];
        $GLOBALS['TYPO3_REQUEST'] = $this->newBackendRequest();
        if (class_exists(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class)) {
            // The fixture tables have no enable/deleted columns. TYPO3 14's
            // restriction adapters obtain that schema from the compiled container.
            $schemas = $this->createMock(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class);
            $schemas->method('has')->willReturn(false);
            $container = new Container();
            $container->set(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class, $schemas);
            GeneralUtility::setContainer($container);
        }

        $logger = new class ($this) extends \Psr\Log\AbstractLogger {
            public function __construct(private ReadPermissionCacheTest $test) {}
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->test->queries[] = (string)$context['sql'];
                }
            }
        };
        $configuration = new \Doctrine\DBAL\Configuration();
        $configuration->setMiddlewares([new \Doctrine\DBAL\Logging\Middleware($logger)]);
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => Connection::class], $configuration);
        $this->db->getNativeConnection()->sqliteCreateFunction('CHAR_LENGTH', static fn(?string $value): int => mb_strlen((string)$value));
        $this->db->executeStatement('CREATE TABLE sys_file (uid INTEGER PRIMARY KEY, storage INTEGER, identifier TEXT, name TEXT, extension TEXT, type INTEGER, missing INTEGER, mime_type TEXT, size INTEGER)');
        $this->db->executeStatement('CREATE TABLE sys_file_metadata (uid INTEGER PRIMARY KEY, file INTEGER, sys_language_uid INTEGER, alternative TEXT, title TEXT, description TEXT, width INTEGER, height INTEGER, l10n_parent INTEGER, t3ver_wsid INTEGER DEFAULT 0, t3ver_oid INTEGER DEFAULT 0)');
        $this->db->executeStatement('CREATE TABLE sys_file_reference (uid INTEGER, uid_local INTEGER, deleted INTEGER)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_history (uid INTEGER PRIMARY KEY, file_uid INTEGER, status TEXT, source TEXT, language TEXT, file_name TEXT, crdate INTEGER)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_rename_history (uid INTEGER PRIMARY KEY, file_uid INTEGER, status TEXT, rename_method TEXT, undone_at INTEGER, old_filename TEXT, new_filename TEXT, old_identifier TEXT, new_identifier TEXT)');
        for ($uid = 1; $uid <= self::FILES; ++$uid) {
            $name = $this->fileName($uid);
            $this->seed('sys_file', ['uid' => $uid, 'storage' => 1, 'identifier' => '/test/' . $name, 'name' => $name, 'extension' => 'png', 'type' => 2, 'missing' => 0, 'mime_type' => 'image/png', 'size' => 100]);
            $this->seed('sys_file_metadata', ['uid' => $uid, 'file' => $uid, 'sys_language_uid' => 0, 'alternative' => '', 'width' => 40, 'height' => 40]);
            $this->seed('tx_alttextgenerator_history', ['uid' => $uid, 'file_uid' => $uid, 'status' => 'success', 'source' => 'upload', 'language' => 'en', 'file_name' => $name, 'crdate' => $uid]);
            $this->seed('tx_alttextgenerator_rename_history', ['uid' => $uid, 'file_uid' => $uid, 'status' => 'success', 'rename_method' => 'ai', 'undone_at' => 0, 'old_filename' => 'old-' . $uid . '.png', 'new_filename' => $name, 'old_identifier' => '/test/old-' . $uid . '.png', 'new_identifier' => '/test/' . $name]);
        }

        $this->pool = $this->createMock(ConnectionPool::class);
        $this->pool->method('getConnectionForTable')->willReturn($this->db);
        $this->pool->method('getQueryBuilderForTable')->willReturnCallback(fn() => $this->db->createQueryBuilder());
        $this->editor = $this->backendUser(self::EDITOR_UID);
        $GLOBALS['BE_USER'] = $this->editor;

        $storage = $this->createMock(ResourceStorage::class);
        $storage->method('checkFileActionPermission')->willReturnCallback(function (string $action, File $file): bool {
            if ($action === 'read') {
                $this->readChecks[$file->getUid()] = ($this->readChecks[$file->getUid()] ?? 0) + 1;
            }
            return !isset($this->denied[$file->getUid()]);
        });
        $files = [];
        for ($uid = 1; $uid <= self::FILES; ++$uid) {
            $file = $this->createMock(File::class);
            $file->method('getUid')->willReturn($uid);
            $file->method('getName')->willReturn($this->fileName($uid));
            $file->method('getIdentifier')->willReturn('/test/' . $this->fileName($uid));
            $file->method('getExtension')->willReturn('png');
            $file->method('getStorage')->willReturn($storage);
            $files[$uid] = $file;
        }
        $this->resources = $this->createMock(ResourceFactory::class);
        $this->resources->method('getFileObject')->willReturnCallback(static fn(int $uid): File => $files[$uid] ?? throw new \RuntimeException('Missing file'));
    }

    protected function tearDown(): void
    {
        foreach ($this->globals as $name => [$existed, $value]) {
            unset($GLOBALS[$name]);
            if ($existed) {
                $GLOBALS[$name] = $value;
            }
        }
    }

    public function testOneEditorPageLoadChecksEachFileAtMostOnceAndHidesDeniedFiles(): void
    {
        $access = new FileAccessService($this->resources);
        $result = $this->simulateModulePageLoad($access, $this->editor);

        // Several chunks per poor-filename scan: statistics plus two list pages.
        $chunkQueries = array_filter($this->queries, static fn(string $sql): bool => (bool)preg_match('/\bLIMIT ' . self::CHUNK_SIZE . '\b/', $sql));
        $readable = self::FILES - count($this->denied);
        $chunksPerScan = intdiv($readable, self::CHUNK_SIZE) + 1;
        self::assertGreaterThanOrEqual(3, $chunksPerScan);
        self::assertCount(3 * $chunksPerScan, $chunkQueries);

        // At most one visibility/read check per file and request, allowed or denied.
        self::assertSame(range(1, self::FILES), $this->checkedUids());
        self::assertSame(1, max($this->readChecks), 'A file was checked more than once in one request.');
        foreach (array_keys($this->denied) as $uid) {
            self::assertSame(1, $this->readChecks[$uid], 'Denied file ' . $uid . ' must be cached too.');
        }

        // Denied files stay hidden and totals, pagination and filters still match.
        $expectedPoor = $this->expectedPoorUids();
        self::assertSame($readable, $result['statistics']['total']);
        self::assertSame(count($expectedPoor), $result['statistics']['poor']);
        self::assertSame($readable, $result['statistics']['history']);
        self::assertSame($readable, $result['statistics']['renamed']);
        self::assertSame(count($expectedPoor), $result['poorPage1']['total']);
        self::assertSame(array_slice($expectedPoor, 0, 10), $this->itemUids($result['poorPage1']));
        self::assertSame(array_slice($expectedPoor, 10, 10), $this->itemUids($result['poorPage2']));
        self::assertSame($readable, $result['allFiles']['total']);
        self::assertSame($readable, $result['renameHistory']['total']);
        self::assertSame(1, $result['search']['total']);
        self::assertSame([12], $this->itemUids($result['search']));
        self::assertSame(0, $result['deniedSearch']['total']);
        self::assertSame($readable, $result['generationHistory']->total);
        self::assertSame($readable, $result['scan']->totalImages);
        self::assertNull($result['deniedEntry']);
        self::assertNotNull($result['allowedEntry']);

        $visible = array_merge(
            $this->itemUids($result['poorPage1']),
            $this->itemUids($result['poorPage2']),
            $this->itemUids($result['allFiles']),
            $this->itemUids($result['renameHistory']),
            array_map(static fn($entry): int => $entry->fileUid, $result['generationHistory']->items),
        );
        self::assertSame([], array_values(array_intersect($visible, array_keys($this->denied))));
    }

    public function testAnotherUserInTheSameRequestDoesNotReuseTheEditorsResults(): void
    {
        $access = new FileAccessService($this->resources);
        $this->simulateModulePageLoad($access, $this->editor);

        // The second editor has different mounts: file 2 readable, file 5 not.
        $this->denied = [5 => true];
        $this->readChecks = [];
        $otherEditor = $this->backendUser(8);
        $GLOBALS['BE_USER'] = $otherEditor;
        $result = $this->simulateModulePageLoad($access, $otherEditor);

        self::assertSame(range(1, self::FILES), $this->checkedUids());
        self::assertSame(1, max($this->readChecks));
        self::assertSame(self::FILES - 1, $result['statistics']['total']);
        self::assertContains(2, $this->itemUids($result['allFiles']));
        self::assertNotContains(5, $this->itemUids($result['allFiles']));

        // The first editor keeps its own snapshot and needs no further checks.
        $this->readChecks = [];
        $GLOBALS['BE_USER'] = $this->editor;
        $repeat = $this->simulateModulePageLoad($access, $this->editor);
        self::assertSame([], $this->readChecks);
        self::assertSame(self::FILES - 3, $repeat['statistics']['total']);
    }

    public function testANewRequestChecksPermissionsAgain(): void
    {
        $access = new FileAccessService($this->resources);
        $this->simulateModulePageLoad($access, $this->editor);

        $this->denied = [];
        $this->readChecks = [];
        $GLOBALS['TYPO3_REQUEST'] = $this->newBackendRequest();
        $result = $this->simulateModulePageLoad($access, $this->editor);

        self::assertSame(range(1, self::FILES), $this->checkedUids());
        self::assertSame(1, max($this->readChecks));
        self::assertSame(self::FILES, $result['statistics']['total']);
        self::assertNotNull($result['deniedEntry'], 'File 2 became readable; the new request must see that.');
    }

    public function testNoCachingWithoutBackendRequestAndMutationChecksStayFresh(): void
    {
        $access = new FileAccessService($this->resources);
        $query = $this->renameQuery($access);

        // CLI and scheduler runs have no backend HTTP request: nothing is cached.
        unset($GLOBALS['TYPO3_REQUEST']);
        $query->getStatistics('png', $this->editor);
        $firstCall = $this->readChecks;
        $query->getStatistics('png', $this->editor);
        self::assertCount(self::FILES, $firstCall);
        self::assertSame(array_map(static fn(int $checks): int => 2 * $checks, $firstCall), $this->readChecks);

        // Inside a backend request, generation and rename authorization still
        // ask the storage every time, even after the file's visibility is cached.
        $GLOBALS['TYPO3_REQUEST'] = $this->newBackendRequest();
        $file = $this->resources->getFileObject(1);
        self::assertTrue($access->canReadFile($this->editor, $file));
        $this->readChecks = [];
        $this->denied = [1 => true];
        self::assertTrue($access->canReadFile($this->editor, $file), 'Visibility snapshot of this request.');
        self::assertFalse($access->canGenerateForFile($this->editor, $file));
        self::assertFalse($access->canRenameForFile($this->editor, $file));
        self::assertSame([1 => 2], $this->readChecks);
    }

    /** @return array<string, mixed> */
    private function simulateModulePageLoad(FileAccessService $access, BackendUserAuthentication $user): array
    {
        $query = $this->renameQuery($access);
        $history = new HistoryService($this->pool, $access, $this->folderPolicy());
        $scanner = new ImageScannerService($this->pool, $this->resources, new FileGenerateRequestFactory($this->folderPolicy()), $access, $this->folderPolicy());
        $filter = ['tab' => 'poor', 'search' => '', 'referencedOnly' => false, 'skipProcessed' => false, 'page' => 1, 'limit' => 10];

        return [
            'statistics' => $query->getStatistics('png', $user),
            'poorPage1' => $query->find($filter, 'png', $user),
            'poorPage2' => $query->find(array_replace($filter, ['page' => 2]), 'png', $user),
            'allFiles' => $query->find(array_replace($filter, ['tab' => 'all', 'limit' => 100]), 'png', $user),
            'renameHistory' => $query->find(array_replace($filter, ['tab' => 'history', 'limit' => 100]), 'png', $user),
            'search' => $query->find(array_replace($filter, ['tab' => 'all', 'search' => 'image-12.png']), 'png', $user),
            'deniedSearch' => $query->find(array_replace($filter, ['tab' => 'all', 'search' => 'image-17.png']), 'png', $user),
            'generationHistory' => $history->findEntries(page: 1, perPage: 100),
            'languages' => $history->getDistinctLanguages(),
            'processed' => $history->countSuccessfullyProcessedFileUids(),
            'scan' => $scanner->scan('png'),
            'deniedEntry' => $history->findByUid(2),
            'allowedEntry' => $history->findByUid(1),
        ];
    }

    private function renameQuery(FileAccessService $access): RenameFileQueryService
    {
        return new RenameFileQueryService($this->pool, $this->resources, new FilenameQualityService(), new RenameHistoryRepository($this->pool), $access, $this->folderPolicy(), self::CHUNK_SIZE);
    }

    private function backendUser(int $uid): BackendUserAuthentication
    {
        $user = $this->createMock(BackendUserAuthentication::class);
        $user->user = ['uid' => $uid];
        $user->workspace = 0;
        $user->method('isAdmin')->willReturn(false);
        return $user;
    }

    private function newBackendRequest(): ServerRequest
    {
        return (new ServerRequest('https://example.test/typo3/module/file/autoalt'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
    }

    /** Every fifth file has a descriptive name, so the poor tab must filter. */
    private function fileName(int $uid): string
    {
        return $uid % 5 === 0 ? 'red-bicycle-leaning-on-garden-fence-' . $uid . '.png' : 'image-' . $uid . '.png';
    }

    /** @return list<int> In list order: newest (highest UID) first. */
    private function expectedPoorUids(): array
    {
        $quality = new FilenameQualityService();
        $uids = array_filter(range(self::FILES, 1), fn(int $uid): bool => !isset($this->denied[$uid]) && $quality->isPoor($this->fileName($uid)));
        return array_values($uids);
    }

    /** @return list<int> */
    private function checkedUids(): array
    {
        $uids = array_keys($this->readChecks);
        sort($uids);
        return $uids;
    }

    /** @return list<int> */
    private function itemUids(array $page): array
    {
        return array_map(static fn(array $item): int => (int)($item['file_uid'] ?? $item['uid']), $page['items']);
    }

    private function seed(string $table, array $row): void
    {
        $this->db->executeStatement('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    }
}
