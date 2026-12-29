<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Integration\Security;

use AutoAltAi\AltTextGenerator\Tests\Support\FolderPolicyFixture;
use AutoAltAi\AltTextGenerator\Command\UninstallCleanupCommand;
use AutoAltAi\AltTextGenerator\Exception\LiveWorkspaceRequiredException;
use AutoAltAi\AltTextGenerator\Service\FileAccessService;
use AutoAltAi\AltTextGenerator\Service\FilenameQualityService;
use AutoAltAi\AltTextGenerator\Service\HistoryService;
use AutoAltAi\AltTextGenerator\Service\MetadataPermissionService;
use AutoAltAi\AltTextGenerator\Service\MetadataWriterService;
use AutoAltAi\AltTextGenerator\Service\RenameFileQueryService;
use AutoAltAi\AltTextGenerator\Service\RenameHistoryRepository;
use AutoAltAi\AltTextGenerator\Service\UninstallCleanupService;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Container;
use TYPO3\CMS\Core\Attribute\AsNonSchedulableCommand;
use TYPO3\CMS\Core\Authentication\CommandLineUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Index\MetaDataRepository;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * CLI and scheduler runs, as TYPO3 bootstraps them: `$GLOBALS['BE_USER']` is the
 * real CommandLineUserAuthentication, there is no `$GLOBALS['TYPO3_REQUEST']`.
 * After authenticate() the `_cli_` user is an admin in the live workspace
 * (fetchGroupData() runs workspaceInit()); before it, user is null and the
 * workspace is TYPO3's -99 default. Real SQL on SQLite; FAL adapters mocked.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CliContextTest extends TestCase
{
    use FolderPolicyFixture;

    private Connection $db;
    private ConnectionPool $pool;
    private ResourceFactory $resources;
    private FileAccessService $access;
    private array $globals = [];
    /** @var array<string, int> Storage permission checks by action. */
    private array $storageChecks = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Run the SecurityIntegration suite with pdo_sqlite enabled.');
        }
        foreach (['BE_USER', 'TCA', 'TYPO3_CONF_VARS', 'TYPO3_REQUEST'] as $name) {
            $this->globals[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
        }
        $root = dirname(__DIR__, 3);
        Environment::initialize(new ApplicationContext('Testing'), true, true, $root, $root, sys_get_temp_dir(), $root . '/config', $root . '/index.php', PHP_OS);
        unset($GLOBALS['TYPO3_REQUEST']);
        $GLOBALS['TCA'] = ['sys_file_metadata' => ['columns' => ['alternative' => [], 'title' => ['exclude' => true], 'description' => []]]];
        $GLOBALS['TYPO3_CONF_VARS']['DB']['additionalQueryRestrictions'] = [];
        $GLOBALS['TYPO3_CONF_VARS']['BE']['adminOnly'] = 0;
        if (class_exists(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class)) {
            $schemas = $this->createMock(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class);
            $schemas->method('has')->willReturn(false);
            $container = new Container();
            $container->set(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class, $schemas);
            GeneralUtility::setContainer($container);
        }

        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => Connection::class]);
        $this->db->executeStatement('CREATE TABLE sys_file (uid INTEGER PRIMARY KEY, storage INTEGER, identifier TEXT, name TEXT, extension TEXT, type INTEGER, missing INTEGER, mime_type TEXT, size INTEGER)');
        $this->db->executeStatement('CREATE TABLE sys_file_metadata (uid INTEGER PRIMARY KEY, file INTEGER, sys_language_uid INTEGER, alternative TEXT, title TEXT, description TEXT, width INTEGER, height INTEGER, l10n_parent INTEGER, t3ver_wsid INTEGER DEFAULT 0, t3ver_oid INTEGER DEFAULT 0)');
        $this->db->executeStatement('CREATE TABLE sys_file_reference (uid INTEGER, uid_local INTEGER, deleted INTEGER)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_history (uid INTEGER PRIMARY KEY, file_uid INTEGER, status TEXT, source TEXT, language TEXT, file_name TEXT, crdate INTEGER)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_rename_history (uid INTEGER PRIMARY KEY, file_uid INTEGER, status TEXT, rename_method TEXT, undone_at INTEGER, old_filename TEXT, new_filename TEXT, old_identifier TEXT, new_identifier TEXT)');
        foreach ([1, 2, 3] as $uid) {
            $this->seed('sys_file', ['uid' => $uid, 'storage' => 1, 'identifier' => '/' . $uid . '.jpg', 'name' => 'image-' . $uid . '.jpg', 'extension' => 'jpg', 'type' => 2, 'missing' => 0, 'mime_type' => 'image/jpeg', 'size' => 100]);
            $this->seed('sys_file_metadata', ['uid' => $uid, 'file' => $uid, 'sys_language_uid' => 0, 'alternative' => '', 'width' => 100, 'height' => 100]);
            $this->seed('tx_alttextgenerator_history', ['uid' => $uid, 'file_uid' => $uid, 'status' => 'success', 'source' => 'upload', 'language' => 'en', 'file_name' => 'image-' . $uid . '.jpg', 'crdate' => $uid]);
            $this->seed('tx_alttextgenerator_rename_history', ['uid' => $uid, 'file_uid' => $uid, 'status' => 'success', 'rename_method' => 'ai', 'undone_at' => 0, 'old_filename' => 'old.jpg', 'new_filename' => 'new.jpg']);
        }
        // History for a file that no longer exists.
        $this->seed('tx_alttextgenerator_history', ['uid' => 4, 'file_uid' => 99, 'status' => 'success', 'source' => 'upload', 'language' => 'en', 'file_name' => 'gone.jpg', 'crdate' => 4]);

        $this->pool = $this->createMock(ConnectionPool::class);
        $this->pool->method('getConnectionForTable')->willReturn($this->db);
        $this->pool->method('getQueryBuilderForTable')->willReturnCallback(fn() => $this->db->createQueryBuilder());
        $storage = $this->createMock(ResourceStorage::class);
        // File 2 would be hidden from a restricted editor; the CLI admin is not restricted.
        $storage->method('checkFileActionPermission')->willReturnCallback(function (string $action, File $file): bool {
            $this->storageChecks[$action] = ($this->storageChecks[$action] ?? 0) + 1;
            return $file->getUid() !== 2;
        });
        $files = [];
        foreach ([1, 2, 3] as $uid) {
            $file = $this->createMock(File::class);
            $file->method('getUid')->willReturn($uid);
            $file->method('getName')->willReturn('image-' . $uid . '.jpg');
            $file->method('getStorage')->willReturn($storage);
            $files[$uid] = $file;
        }
        $this->resources = $this->createMock(ResourceFactory::class);
        $this->resources->method('getFileObject')->willReturnCallback(static fn(int $uid): File => $files[$uid] ?? throw new \RuntimeException('Missing file'));
        $this->access = new FileAccessService($this->resources);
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

    public function testAuthenticatedCliAdminCanReadHistoryStatisticsAndWriteLiveMetadata(): void
    {
        $GLOBALS['BE_USER'] = $this->cliUser(authenticated: true);
        self::assertTrue($GLOBALS['BE_USER']->isAdmin());

        $history = new HistoryService($this->pool, $this->access, $this->folderPolicy());
        $entry = $history->findByUid(2);
        self::assertNotNull($entry, 'findByUid() must work for the _cli_ admin, including files editors cannot read.');
        self::assertSame(2, $entry->fileUid);
        self::assertNotNull($history->findByUid(1));
        self::assertNull($history->findByUid(4), 'History of a deleted file stays unresolvable.');
        self::assertSame(4, $history->findEntries(perPage: 100)->total);
        self::assertSame(['en'], $history->getDistinctLanguages());

        $query = new RenameFileQueryService($this->pool, $this->resources, new FilenameQualityService(), new RenameHistoryRepository($this->pool), $this->access, $this->folderPolicy());
        $statistics = $query->getStatistics('jpg', $GLOBALS['BE_USER']);
        self::assertSame(3, $statistics['total']);
        self::assertSame(3, $statistics['history']);

        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturn(['uid' => 2, 'file' => 2, 'sys_language_uid' => 0, 'alternative' => '']);
        $repository->expects(self::once())->method('update')->with(2, ['alternative' => 'Written from CLI'])->willReturn(['uid' => 2, 'file' => 2, 'alternative' => 'Written from CLI']);
        $writer = new MetadataWriterService($this->pool, $repository, new MetadataPermissionService($this->access));
        $writer->updateSingleField(2, 0, 'alternative', 'Written from CLI');

        // Admin shortcut: no per-file storage checks, so nothing to cache across CLI jobs.
        self::assertSame([], $this->storageChecks);
    }

    public function testCliAdminWhoseRecordPointsToAWorkspaceIsToldToUseLive(): void
    {
        $GLOBALS['BE_USER'] = $this->cliUser(authenticated: true, workspace: 1);
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturn(['uid' => 1, 'file' => 1, 'sys_language_uid' => 0]);
        $repository->expects(self::never())->method('update');
        $writer = new MetadataWriterService($this->pool, $repository, new MetadataPermissionService($this->access));
        $this->expectException(LiveWorkspaceRequiredException::class);
        $writer->updateSingleField(1, 0, 'alternative', 'Must not be written');
    }

    public function testUnauthenticatedCliUserAndMissingBackendUserSeeAndWriteNothing(): void
    {
        foreach (['not-authenticated' => $this->cliUser(authenticated: false), 'no-backend-user' => null] as $case => $user) {
            if ($user === null) {
                unset($GLOBALS['BE_USER']);
            } else {
                $GLOBALS['BE_USER'] = $user;
            }
            $history = new HistoryService($this->pool, $this->access, $this->folderPolicy());
            self::assertNull($history->findByUid(1), $case);
            self::assertSame(0, $history->findEntries()->total, $case);
            self::assertSame([], $history->getDistinctLanguages(), $case);
            self::assertSame(0, $history->countSuccessfullyProcessedFileUids(), $case);

            $repository = $this->createMock(MetaDataRepository::class);
            $repository->method('findByFileUid')->willReturn(['uid' => 1, 'file' => 1, 'sys_language_uid' => 0]);
            $repository->expects(self::never())->method('update');
            $writer = new MetadataWriterService($this->pool, $repository, new MetadataPermissionService($this->access));
            try {
                $writer->updateSingleField(1, 0, 'alternative', 'Must not be written');
                self::fail($case . ': write was not denied.');
            } catch (\RuntimeException $exception) {
                // The -99 default workspace of an unauthenticated user must not leak the workspace hint.
                self::assertNotInstanceOf(LiveWorkspaceRequiredException::class, $exception, $case);
                self::assertSame('You do not have permission to generate alt text for this image.', $exception->getMessage(), $case);
            }
        }

        $query = new RenameFileQueryService($this->pool, $this->resources, new FilenameQualityService(), new RenameHistoryRepository($this->pool), $this->access, $this->folderPolicy());
        self::assertSame(0, $query->getStatistics('jpg', $this->cliUser(authenticated: false))['total']);
        self::assertSame(0, $query->getStatistics('jpg')['total']);
        self::assertSame([], $this->storageChecks);
    }

    public function testCleanupCommandRunsFromCliAndCannotBeScheduled(): void
    {
        self::assertNotEmpty((new \ReflectionClass(UninstallCleanupCommand::class))->getAttributes(AsNonSchedulableCommand::class));

        $configuration = $this->createMock(ExtensionConfiguration::class);
        $configuration->expects(self::once())->method('set')->with('alt_text_generator');
        $tester = new CommandTester(new UninstallCleanupCommand(new UninstallCleanupService($this->pool, $configuration)));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('tx_alttextgenerator_history, tx_alttextgenerator_rename_history', $tester->getDisplay());
        $tables = $this->db->createSchemaManager()->listTableNames();
        self::assertNotContains('tx_alttextgenerator_history', $tables);
        self::assertContains('sys_file_metadata', $tables, 'Cleanup must never touch TYPO3-owned tables.');
    }

    /** The real CLI user class; authenticate() itself needs be_users, so set its result. */
    private function cliUser(bool $authenticated, int $workspace = 0): CommandLineUserAuthentication
    {
        $user = new CommandLineUserAuthentication();
        if ($authenticated) {
            $user->user = ['uid' => 1, 'username' => '_cli_', 'admin' => 1];
            $user->workspace = $workspace;
        }
        return $user;
    }

    private function seed(string $table, array $row): void
    {
        $this->db->executeStatement('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    }
}
