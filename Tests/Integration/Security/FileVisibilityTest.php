<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Integration\Security;

use AutoAltAi\AltTextGenerator\Tests\Support\FolderPolicyFixture;
use AutoAltAi\AltTextGenerator\Controller\HistoryAjaxController;
use AutoAltAi\AltTextGenerator\Service\FileAccessService;
use AutoAltAi\AltTextGenerator\Service\FileGenerateRequestFactory;
use AutoAltAi\AltTextGenerator\Service\FilenameQualityService;
use AutoAltAi\AltTextGenerator\Service\HistoryService;
use AutoAltAi\AltTextGenerator\Service\ImageScannerService;
use AutoAltAi\AltTextGenerator\Service\MetadataPermissionService;
use AutoAltAi\AltTextGenerator\Service\MetadataWriterService;
use AutoAltAi\AltTextGenerator\Service\PermissionsService;
use AutoAltAi\AltTextGenerator\Service\RenameFileQueryService;
use AutoAltAi\AltTextGenerator\Service\RenameHistoryRepository;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Container;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Resource\Index\MetaDataRepository;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Real TYPO3/DBAL queries against SQLite; only FAL access adapters are mocked. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FileVisibilityTest extends TestCase
{
    use FolderPolicyFixture;

    private Connection $db;
    private ConnectionPool $pool;
    private ResourceFactory $resources;
    private FileAccessService $access;
    private BackendUserAuthentication $user;
    private array $globals = [];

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
        if (class_exists(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class)) {
            // These fixture tables have no enable/deleted columns. TYPO3 14's
            // restriction adapters obtain that schema from the compiled container.
            $schemas = $this->createMock(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class);
            $schemas->method('has')->willReturn(false);
            $container = new Container();
            $container->set(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class, $schemas);
            GeneralUtility::setContainer($container);
        }
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => Connection::class]);
        $this->db->getNativeConnection()->sqliteCreateFunction('CHAR_LENGTH', static fn(?string $s): int => mb_strlen((string)$s));
        $this->db->executeStatement('CREATE TABLE sys_file (uid INTEGER PRIMARY KEY, storage INTEGER, identifier TEXT, name TEXT, extension TEXT, type INTEGER, missing INTEGER, mime_type TEXT, size INTEGER)');
        $this->db->executeStatement('CREATE TABLE sys_file_metadata (uid INTEGER PRIMARY KEY, file INTEGER, sys_language_uid INTEGER, alternative TEXT, title TEXT, description TEXT, width INTEGER, height INTEGER, l10n_parent INTEGER, t3ver_wsid INTEGER DEFAULT 0, t3ver_oid INTEGER DEFAULT 0)');
        $this->db->executeStatement('CREATE TABLE sys_file_reference (uid INTEGER, uid_local INTEGER, deleted INTEGER)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_history (uid INTEGER PRIMARY KEY, file_uid INTEGER, status TEXT, source TEXT, language TEXT, file_name TEXT, crdate INTEGER)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_rename_history (uid INTEGER PRIMARY KEY, file_uid INTEGER, status TEXT, rename_method TEXT, undone_at INTEGER, old_filename TEXT, new_filename TEXT, old_identifier TEXT, new_identifier TEXT)');
        foreach ([1, 2, 3] as $uid) {
            $this->seed('sys_file', ['uid' => $uid, 'storage' => 1, 'identifier' => '/' . $uid . '.jpg', 'name' => 'image-' . $uid . '.jpg', 'extension' => 'jpg', 'type' => 2, 'missing' => 0, 'mime_type' => 'image/jpeg', 'size' => 100]);
            $this->seed('sys_file_metadata', ['uid' => $uid, 'file' => $uid, 'sys_language_uid' => 0, 'alternative' => '', 'width' => 100, 'height' => 100]);
        }
        foreach ([1 => 1, 2 => 2, 3 => 3, 4 => 2, 5 => 99] as $uid => $fileUid) {
            $this->seed('tx_alttextgenerator_history', ['uid' => $uid, 'file_uid' => $fileUid, 'status' => $fileUid === 3 ? 'failed' : 'success', 'source' => 'upload', 'language' => $fileUid === 2 ? 'secret-language' : 'en', 'file_name' => 'image-' . $fileUid . '.jpg', 'crdate' => $uid]);
            $this->seed('tx_alttextgenerator_rename_history', ['uid' => $uid, 'file_uid' => $fileUid, 'status' => 'success', 'rename_method' => 'ai', 'undone_at' => 0, 'old_filename' => 'old.jpg', 'new_filename' => 'new.jpg']);
        }
        $this->pool = $this->createMock(ConnectionPool::class);
        $this->pool->method('getConnectionForTable')->willReturn($this->db);
        $this->pool->method('getQueryBuilderForTable')->willReturnCallback(fn() => $this->db->createQueryBuilder());
        $this->user = $this->createMock(BackendUserAuthentication::class);
        $this->user->user = ['uid' => 7];
        $this->user->method('isAdmin')->willReturn(false);
        $GLOBALS['BE_USER'] = $this->user;
        $storage = $this->createMock(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);
        $storage->method('isOnline')->willReturn(true);
        $storage->method('hasFolder')->willReturn(true);
        $storage->method('usesCaseSensitiveIdentifiers')->willReturn(true);
        $storage->method('checkFileActionPermission')->willReturnCallback(static fn(string $action, File $file): bool => $file->getUid() !== 2);
        $files = [];
        foreach ([1, 2, 3] as $uid) {
            $file = $this->createMock(File::class);
            $file->method('getUid')->willReturn($uid);
            $file->method('getName')->willReturn('image-' . $uid . '.jpg');
            $file->method('getStorage')->willReturn($storage);
            $file->method('getIdentifier')->willReturnCallback(fn(): string => (string)$this->db->fetchOne('SELECT identifier FROM sys_file WHERE uid = ?', [$uid]));
            $files[$uid] = $file;
        }
        $this->resources = $this->createMock(ResourceFactory::class);
        $this->resources->method('getFileObject')->willReturnCallback(static fn(int $uid): File => $files[$uid] ?? throw new \RuntimeException('Missing file'));
        $this->resources->method('getFolderObjectFromCombinedIdentifier')->willReturnCallback(function (string $combined) use ($storage): Folder {
            $folder = $this->createStub(Folder::class);
            $folder->method('getIdentifier')->willReturn(explode(':', $combined, 2)[1]);
            $folder->method('getCombinedIdentifier')->willReturn($combined);
            $folder->method('getStorage')->willReturn($storage);
            return $folder;
        });
        $this->access = new FileAccessService($this->resources);
    }


    #[\PHPUnit\Framework\Attributes\DataProvider('folderScopeVisibility')]
    public function testFolderScopeKeepsStatisticsExplicitSelectionsAndPaginationConsistent(bool $admin, bool $recursive, int $expected): void
    {
        $user = $this->createStub(BackendUserAuthentication::class);
        $user->user = ['uid' => 9];
        $user->method('isAdmin')->willReturn($admin);
        $GLOBALS['BE_USER'] = $user;
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest())->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        foreach ([1 => '/a/one.jpg', 2 => '/a/nested/two.jpg', 3 => '/ab/three.jpg'] as $uid => $path) {
            $this->db->executeStatement('UPDATE sys_file SET identifier = ? WHERE uid = ?', [$path, $uid]);
        }
        $policy = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/a/'], 'generationFoldersRecursive' => $recursive], $this->resources);
        $scanner = new ImageScannerService($this->pool, $this->resources, new FileGenerateRequestFactory($policy), $this->access, $policy);
        self::assertSame($expected, $scanner->scan('jpg')->totalImages);
        self::assertSame($expected, $scanner->countEligible('jpg', ImageScannerService::MODE_MISSING));
        self::assertCount($expected, $scanner->findEligibleImages('jpg', ImageScannerService::MODE_MISSING));
        self::assertCount($expected, $scanner->findByFileUids([1, 2, 3], $user));
        $history = new HistoryService($this->pool, $this->access, $policy);
        self::assertSame($expected, $history->countSuccessfullyProcessedFileUids());
        // Restrict processing, not the historical audit trail.
        self::assertSame($admin ? 5 : 2, $history->findEntries()->total);
        $rename = new RenameFileQueryService($this->pool, $this->resources, new FilenameQualityService(), new RenameHistoryRepository($this->pool), $this->access, $policy, 1);
        $filter = ['tab' => 'all', 'search' => '', 'referencedOnly' => false, 'skipProcessed' => false, 'page' => 1, 'limit' => 1];
        $page = $rename->find($filter, 'jpg', $user);
        self::assertSame($expected, $page['total']);
        self::assertCount(1, $page['items']);
        $ids = [$page['items'][0]['uid']];
        $filter['page'] = 2;
        $second = $rename->find($filter, 'jpg', $user);
        self::assertSame($expected, $second['total']);
        self::assertCount(max(0, $expected - 1), $second['items']);
        foreach ($second['items'] as $item) { $ids[] = $item['uid']; }
        sort($ids);
        self::assertSame($expected === 2 ? [1, 2] : [1], $ids);
        $stats = $rename->getStatistics('jpg', $user);
        self::assertSame($expected, $stats['total']);
        self::assertSame($expected, $stats['renamed']);
        self::assertSame($admin ? 5 : 2, $stats['history']);
    }

    public static function folderScopeVisibility(): iterable
    {
        yield 'admin recursive' => [true, true, 2];
        yield 'admin direct only' => [true, false, 1];
        yield 'restricted editor recursive' => [false, true, 1];
        yield 'restricted editor direct only' => [false, false, 1];
    }

    public function testEmptyScopeHasNoCandidatesOrProcessedTotalsButPreservesHistory(): void
    {
        $policy = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => []], $this->resources);
        $scanner = new ImageScannerService($this->pool, $this->resources, new FileGenerateRequestFactory($policy), $this->access, $policy);
        self::assertSame(0, $scanner->scan('jpg')->totalImages);
        self::assertSame([], $scanner->findByFileUids([1, 2, 3], $this->user));
        $history = new HistoryService($this->pool, $this->access, $policy);
        self::assertSame(0, $history->countSuccessfullyProcessedFileUids());
        self::assertSame(2, $history->findEntries()->total);
    }

    private function seed(string $table, array $row): void
    {
        $this->db->executeStatement('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    }

    protected function tearDown(): void
    {
        foreach ($this->globals as $name => [$existed, $value]) {
            unset($GLOBALS[$name]);
            if ($existed) { $GLOBALS[$name] = $value; }
        }
    }

    public function testGenerationHistoryCountsFiltersAndPaginationExcludeForeignAndMissingFiles(): void
    {
        $history = new HistoryService($this->pool, $this->access, $this->folderPolicy());
        $page = $history->findEntries(page: 1, perPage: 1);
        self::assertSame(2, $page->total);
        self::assertSame(1, $page->successCount);
        self::assertSame(1, $page->failedCount);
        self::assertSame(2, $page->totalPages);
        self::assertSame(3, $page->items[0]->fileUid);
        self::assertSame(1, $history->findEntries(page: 2, perPage: 1)->items[0]->fileUid);
        self::assertSame(['en'], $history->getDistinctLanguages());
        self::assertSame(0, $history->findEntries(search: 'image-2')->total);
        self::assertSame(0, $history->findEntries(languageFilter: 'secret-language')->total);
        self::assertSame(1, $history->countSuccessfullyProcessedFileUids());
        self::assertNull($history->findByUid(2));
        self::assertNull($history->findByUid(5));
    }

    public function testRenameHistoryAndStatisticsUseTheSameReadableFiles(): void
    {
        $query = new RenameFileQueryService($this->pool, $this->resources, new FilenameQualityService(), new RenameHistoryRepository($this->pool), $this->access, $this->folderPolicy());
        $filter = ['tab' => 'history', 'page' => 1, 'limit' => 1, 'search' => '', 'skipProcessed' => false, 'referencedOnly' => false];
        $page = $query->find($filter, 'jpg', $this->user);
        self::assertSame(2, $page['total']);
        self::assertSame(2, $page['pages']);
        self::assertSame(3, (int)$page['items'][0]['file_uid']);
        self::assertSame(1, (int)$query->find(array_replace($filter, ['page' => 2]), 'jpg', $this->user)['items'][0]['file_uid']);
        $statistics = $query->getStatistics('jpg', $this->user);
        self::assertSame(2, $statistics['total']);
        self::assertSame(2, $statistics['history']);
        self::assertSame(2, $statistics['renamed']);
        self::assertSame(0, $query->find(array_replace($filter, ['search' => '2']), 'jpg', $this->user)['total']);
    }

    public function testDashboardCountsAndItemsExcludeForeignFiles(): void
    {
        // SQLite does not define this MySQL-compatible helper used by the scanner.
        $this->db->getNativeConnection()->sqliteCreateFunction('CHAR_LENGTH', static fn(string $s): int => mb_strlen($s));
        $scanner = new ImageScannerService($this->pool, $this->resources, new FileGenerateRequestFactory($this->folderPolicy()), $this->access, $this->folderPolicy());
        $result = $scanner->scan('jpg');
        self::assertSame(2, $result->totalImages);
        self::assertSame(2, $result->missingAltText);
        self::assertSame([3, 1], array_map(static fn($item): int => $item->fileUid, $result->items));
    }

    public function testNoBackendUserSeesNoHistoryOrCounts(): void
    {
        unset($GLOBALS['BE_USER']);
        $history = new HistoryService($this->pool, $this->access, $this->folderPolicy());
        self::assertSame(0, $history->findEntries()->total);
        self::assertSame([], $history->getDistinctLanguages());
        self::assertSame(0, $history->countSuccessfullyProcessedFileUids());
    }

    public function testLocalizedWriterUpdatesOnlyTheAuthorizedTranslation(): void
    {
        $this->user->workspace = 0;
        $this->user->method('check')->willReturn(true);
        $this->user->method('checkLanguageAccess')->willReturnCallback(static fn(int $languageId): bool => $languageId === 1);
        $GLOBALS['TCA']['sys_file_metadata']['columns'] = ['alternative' => [], 'title' => ['exclude' => true], 'description' => []];
        $this->seed('sys_file_metadata', ['uid' => 10, 'file' => 1, 'sys_language_uid' => 1, 'alternative' => 'Original German', 'l10n_parent' => 1]);
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->expects(self::once())->method('update')->willReturnCallback(function (int $fileUid, array $data, array $metadata): array {
            self::assertSame(1, $fileUid);
            self::assertSame(10, (int)$metadata['uid']);
            $this->db->executeStatement('UPDATE sys_file_metadata SET alternative = ? WHERE uid = ?', [$data['alternative'], $metadata['uid']]);
            return array_replace($metadata, $data);
        });
        $writer = new MetadataWriterService($this->pool, $repository, new MetadataPermissionService($this->access));
        $result = $writer->saveLocalizedFields(1, 1, 1, 'New German');
        self::assertSame('New German', $result['alternative']);
        self::assertSame('', $this->db->executeQuery('SELECT alternative FROM sys_file_metadata WHERE uid = 1')->fetchOne());
        self::assertSame('New German', $this->db->executeQuery('SELECT alternative FROM sys_file_metadata WHERE uid = 10')->fetchOne());
        $this->expectException(\RuntimeException::class);
        $writer->saveLocalizedFields(1, 1, 2, 'Unauthorized language');
    }

    public function testWorkspaceEditorEditingHistoryGetsTheLiveWorkspaceMessage(): void
    {
        $this->user->workspace = 2;
        $this->user->method('check')->willReturn(true);
        $this->user->method('checkLanguageAccess')->willReturn(true);
        $this->user->method('getTSConfig')->willReturn([]);
        $GLOBALS['TCA']['sys_file_metadata']['columns'] = ['alternative' => [], 'title' => [], 'description' => []];
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturn(['uid' => 1, 'file' => 1, 'sys_language_uid' => 0, 'alternative' => '']);
        $repository->expects(self::never())->method('update');
        $language = $this->createMock(\TYPO3\CMS\Core\Localization\LanguageService::class);
        $language->method('sL')->willReturnArgument(0);
        $languages = $this->createMock(\TYPO3\CMS\Core\Localization\LanguageServiceFactory::class);
        $languages->method('createFromUserPreferences')->willReturn($language);
        $controller = new HistoryAjaxController(
            new HistoryService($this->pool, $this->access, $this->folderPolicy()),
            $this->access,
            new MetadataWriterService($this->pool, $repository, new MetadataPermissionService($this->access)),
            new PermissionsService(),
            $languages,
        );

        $request = (new \TYPO3\CMS\Core\Http\ServerRequest('https://example.test/typo3/ajax', 'POST'))
            ->withParsedBody(['uid' => 1, 'altText' => 'Workspace edit']);
        $response = $controller->updateAltTextAction($request);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            ['success' => false, 'message' => 'LLL:EXT:alt_text_generator/Resources/Private/Language/locallang.xlf:error.workspace.liveOnly'],
            json_decode((string)$response->getBody(), true),
        );
        self::assertSame('', $this->db->executeQuery('SELECT alternative FROM sys_file_metadata WHERE uid = 1')->fetchOne());
    }
}
