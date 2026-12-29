<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Integration\Security;

use AutoAltAi\AltTextGenerator\Tests\Support\FolderPolicyFixture;
use AutoAltAi\AltTextGenerator\Controller\HistoryController;
use AutoAltAi\AltTextGenerator\Controller\SingleGenerateAjaxController;
use AutoAltAi\AltTextGenerator\EventListener\AutoGenerateOnUploadEventListener;
use AutoAltAi\AltTextGenerator\Dto\SiteLanguageSelection;
use AutoAltAi\AltTextGenerator\Service\AltTextTranslationService;
use AutoAltAi\AltTextGenerator\Service\AutoAltApiService;
use AutoAltAi\AltTextGenerator\Service\AiFilenameService;
use AutoAltAi\AltTextGenerator\Service\BulkCompletionNotifierService;
use AutoAltAi\AltTextGenerator\Service\BulkGenerationService;
use AutoAltAi\AltTextGenerator\Service\ConfigurationService;
use AutoAltAi\AltTextGenerator\Service\ErrorLogService;
use AutoAltAi\AltTextGenerator\Service\FileAccessService;
use AutoAltAi\AltTextGenerator\Service\FileGenerateRequestFactory;
use AutoAltAi\AltTextGenerator\Service\HistoryService;
use AutoAltAi\AltTextGenerator\Service\FileRenameService;
use AutoAltAi\AltTextGenerator\Service\FilenameNormalizationService;
use AutoAltAi\AltTextGenerator\Service\ImageScannerService;
use AutoAltAi\AltTextGenerator\Service\MetadataPermissionService;
use AutoAltAi\AltTextGenerator\Service\MetadataWriterService;
use AutoAltAi\AltTextGenerator\Service\PermissionsService;
use AutoAltAi\AltTextGenerator\Service\RenameHistoryRepository;
use AutoAltAi\AltTextGenerator\Service\SiteLanguageResolver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Container;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\Uri;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileType;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\Event\AfterFileAddedEvent;
use TYPO3\CMS\Core\Resource\Index\MetaDataRepository;
use TYPO3\CMS\Core\Resource\MetaDataAspect;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Real reference queries; SiteFinder is mocked so no site files or API calls are needed. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SiteLanguageResolutionTest extends TestCase
{
    use FolderPolicyFixture;

    private Connection $db;
    /** Optional schema-only adapter; record queries still use the real database. */
    private ?Connection $schemaConnection = null;
    private ConnectionPool $pool;
    private LoggerInterface $logger;
    /** @var list<string> */
    private array $warnings = [];
    private array $globals = [];
    /** @var array<string, int> */
    private array $schemaChecks = [];
    /** @var array<string, int> */
    private array $recordLookups = [];
    private ?\Closure $beforeRecordLookup = null;
    /** @var list<int> */
    private array $sitePageLookups = [];

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Run the SecurityIntegration suite with pdo_sqlite enabled.');
        }
        foreach (['TCA', 'TYPO3_CONF_VARS', 'BE_USER', 'TYPO3_REQUEST'] as $name) {
            $this->globals[$name] = [array_key_exists($name, $GLOBALS), $GLOBALS[$name] ?? null];
        }
        unset($GLOBALS['TYPO3_REQUEST']);
        // uid and pid exist in the database, as system fields. Neither needs
        // to be declared in the editor-facing TCA columns configuration.
        $GLOBALS['TCA'] = [
            'sys_file_reference' => ['ctrl' => [], 'columns' => []],
            'tt_content' => [
                'ctrl' => ['title' => 'Content'],
                'columns' => ['header' => ['config' => ['type' => 'input']]],
            ],
        ];
        $GLOBALS['TYPO3_CONF_VARS']['DB']['additionalQueryRestrictions'] = [];
        if (class_exists(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class)) {
            // As in the existing SQL fixtures, no additional TCA enable-field
            // restrictions apply. The resolver still filters deleted references.
            $schemas = $this->createMock(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class);
            $schemas->method('has')->willReturn(false);
            $container = new Container();
            $container->set(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class, $schemas);
            GeneralUtility::setContainer($container);
        }
        $this->db = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
            'wrapperClass' => Connection::class,
        ]);
        $this->db->executeStatement('CREATE TABLE sys_file_reference (uid INTEGER PRIMARY KEY, uid_local INTEGER, tablenames TEXT, uid_foreign INTEGER, deleted INTEGER)');
        $this->db->executeStatement('CREATE TABLE tt_content (uid INTEGER PRIMARY KEY, pid INTEGER, header TEXT)');
        $this->db->executeStatement('INSERT INTO tt_content (uid, pid, header) VALUES (?, ?, ?)', [42, 101, 'Referenced image']);
        $this->db->executeStatement('INSERT INTO sys_file_reference (uid, uid_local, tablenames, uid_foreign, deleted) VALUES (?, ?, ?, ?, ?)', [1, 5, 'tt_content', 42, 0]);

        $this->pool = $this->createMock(ConnectionPool::class);
        $this->pool->method('getConnectionForTable')->willReturnCallback(function (string $table): Connection {
            $this->schemaChecks[$table] = ($this->schemaChecks[$table] ?? 0) + 1;
            return $this->schemaConnection ?? $this->db;
        });
        $this->pool->method('getQueryBuilderForTable')->willReturnCallback(function (string $table) {
            $this->recordLookups[$table] = ($this->recordLookups[$table] ?? 0) + 1;
            $this->beforeRecordLookup?->__invoke($table);
            return $this->db->createQueryBuilder();
        });
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->logger->method('warning')->willReturnCallback(function (string|\Stringable $message, array $context = []): void {
            $this->warnings[] = (string)$message;
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->close();
        }
        foreach ($this->globals as $name => [$existed, $value]) {
            unset($GLOBALS[$name]);
            if ($existed) {
                $GLOBALS[$name] = $value;
            }
        }
    }

    public function testReferencedContentResolvesGermanSiteWithoutPidInTcaColumns(): void
    {
        self::assertArrayNotHasKey('pid', $GLOBALS['TCA']['tt_content']['columns']);
        $columns = $this->db->createSchemaManager()->listTableColumns('tt_content');
        self::assertArrayHasKey('uid', $columns);
        self::assertArrayHasKey('pid', $columns);

        $selection = $this->resolver()->resolveForFile(5);

        // Distinguish the reported no-site result from an unrelated SQL error.
        self::assertNotContains('AutoAlt.ai skipped multilingual metadata because site resolution failed.', $this->warnings);
        self::assertNotNull($selection, 'A valid tt_content reference must resolve its site even when the system pid field is absent from TCA columns.');
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([], $this->warnings);
    }

    public function testSameReferenceResolvesWhenPidIsExplicitlyDeclaredInTca(): void
    {
        // Diagnostic control: only the TCA declaration differs from the
        // regression case. The reference, database record and sites are identical.
        $GLOBALS['TCA']['tt_content']['columns']['pid'] = ['config' => ['type' => 'passthrough']];

        $selection = $this->resolver()->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([], $this->warnings);
    }

    public function testSingleSiteDoesNotNeedReferenceQueries(): void
    {
        $this->pool->expects(self::never())->method('getQueryBuilderForTable');

        $selection = $this->resolver(singleSite: true)->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([], $this->warnings);
    }

    public function testUnreferencedFileInMultipleSitesKeepsNoSiteResult(): void
    {
        $selection = $this->resolver()->resolveForFile(6);
        self::assertNull($selection);
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.',
        ], $this->warnings);
        $file = $this->createMock(File::class);
        $file->method('getPublicUrl')->willReturn('https://example.test/unreferenced.jpg');
        $file->method('getName')->willReturn('unreferenced.jpg');
        $file->expects(self::never())->method('getContents');
        $request = (new FileGenerateRequestFactory($this->folderPolicy()))->buildFromFile(
            $file,
            ['usePublicImageUrls' => '1'],
            'example.test',
            languageOverride: $selection?->source->languageCode,
        );
        self::assertSame('en', $request->language);
    }

    #[DataProvider('unknownReferenceTables')]
    public function testUnknownTcaTableIsNotQueried(string $table): void
    {
        unset($GLOBALS['TCA']['tt_content']);
        $this->db->executeStatement('UPDATE sys_file_reference SET tablenames = ? WHERE uid = ?', [$table, 1]);
        $this->pool->expects(self::never())->method('getConnectionForTable');
        $this->pool->expects(self::once())->method('getQueryBuilderForTable')->with('sys_file_reference');

        self::assertNull($this->resolver()->resolveForFile(5));
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.',
        ], $this->warnings);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM tt_content'));
    }

    public static function unknownReferenceTables(): iterable
    {
        yield 'existing but unregistered table' => ['tt_content'];
        yield 'SQL-looking unregistered identifier' => ['tt_content; DROP TABLE tt_content'];
    }

    public function testRegisteredButMissingDatabaseTableIsSkipped(): void
    {
        $GLOBALS['TCA']['missing_content'] = ['ctrl' => [], 'columns' => []];
        $this->db->executeStatement('UPDATE sys_file_reference SET tablenames = ? WHERE uid = ?', ['missing_content', 1]);
        $this->pool->expects(self::once())->method('getQueryBuilderForTable')->with('sys_file_reference');

        self::assertNull($this->resolver()->resolveForFile(5));
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.',
        ], $this->warnings);
    }

    #[DataProvider('incompleteReferenceTableSchemas')]
    public function testRegisteredTableWithoutRequiredDatabaseColumnIsSkipped(string $schema): void
    {
        $this->db->executeStatement($schema);
        $GLOBALS['TCA']['incomplete_content'] = ['ctrl' => [], 'columns' => []];
        $this->db->executeStatement('UPDATE sys_file_reference SET tablenames = ? WHERE uid = ?', ['incomplete_content', 1]);
        $this->pool->expects(self::once())->method('getQueryBuilderForTable')->with('sys_file_reference');

        self::assertNull($this->resolver()->resolveForFile(5));
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.',
        ], $this->warnings);
    }

    public static function incompleteReferenceTableSchemas(): iterable
    {
        yield 'missing uid' => ['CREATE TABLE incomplete_content (pid INTEGER)'];
        yield 'missing pid' => ['CREATE TABLE incomplete_content (uid INTEGER PRIMARY KEY)'];
    }

    #[DataProvider('referenceOrders')]
    public function testInvalidReferencesDoNotHideAValidSite(bool $validFirst): void
    {
        $GLOBALS['TCA']['missing_content'] = ['ctrl' => [], 'columns' => []];
        $GLOBALS['TCA']['incomplete_content'] = ['ctrl' => [], 'columns' => []];
        $this->db->executeStatement('CREATE TABLE incomplete_content (uid INTEGER PRIMARY KEY)');
        $references = [
            ['missing_content', 1],
            ['incomplete_content', 1],
            ['unregistered_content', 1],
            ['tt_content', 999], // A stale reference to a deleted record.
            ['tt_content', 42],
        ];
        $this->db->executeStatement('DELETE FROM sys_file_reference');
        foreach ($validFirst ? array_reverse($references) : $references as [$table, $uid]) {
            $this->addReference($table, $uid);
        }

        $selection = $this->resolver()->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([], $this->warnings);
        self::assertArrayNotHasKey('unregistered_content', $this->schemaChecks);
        self::assertArrayNotHasKey('missing_content', $this->recordLookups);
        self::assertArrayNotHasKey('incomplete_content', $this->recordLookups);
    }

    public static function referenceOrders(): iterable
    {
        yield 'invalid references first' => [false];
        yield 'valid reference first' => [true];
    }

    public function testValidAndInvalidTableSchemasAreCheckedOncePerResolution(): void
    {
        $GLOBALS['TCA']['missing_content'] = ['ctrl' => [], 'columns' => []];
        $GLOBALS['TCA']['incomplete_content'] = ['ctrl' => [], 'columns' => []];
        $this->db->executeStatement('CREATE TABLE incomplete_content (uid INTEGER PRIMARY KEY)');
        for ($i = 0; $i < 3; ++$i) {
            $this->addReference('tt_content', 42);
            $this->addReference('missing_content', $i + 1);
            $this->addReference('incomplete_content', $i + 1);
        }

        $selection = $this->resolver()->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([
            'tt_content' => 1,
            'missing_content' => 1,
            'incomplete_content' => 1,
        ], $this->schemaChecks);
        self::assertSame([], $this->warnings);
    }

    public function testSchemaValidationWithoutHttpRequestIsFreshOnEachCall(): void
    {
        $resolver = $this->resolver();
        self::assertNotNull($resolver->resolveForFile(5));

        $this->db->executeStatement('DROP TABLE tt_content');
        self::assertNull($resolver->resolveForFile(5));

        $this->db->executeStatement('CREATE TABLE tt_content (uid INTEGER PRIMARY KEY, pid INTEGER, header TEXT)');
        $this->db->executeStatement('INSERT INTO tt_content (uid, pid, header) VALUES (?, ?, ?)', [42, 101, 'Restored image']);
        $selection = $resolver->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame(['tt_content' => 3], $this->schemaChecks);
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.',
        ], $this->warnings);
    }

    public function testSchemaValidationIsReusedAcrossFilesButNotAcrossRequests(): void
    {
        foreach ([6, 7] as $fileUid) {
            $this->db->executeStatement(
                'INSERT INTO sys_file_reference (uid_local, tablenames, uid_foreign, deleted) VALUES (?, ?, ?, ?)',
                [$fileUid, 'tt_content', 42, 0],
            );
        }
        $this->schemaConnection = $this->schemaConnectionExpectingValidations(2);
        $resolver = $this->resolver();
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest('https://example.test/typo3/');

        foreach ([5, 6, 7] as $fileUid) {
            $selection = $resolver->resolveForFile($fileUid);
            self::assertNotNull($selection);
            $this->assertGermanSourceAndEnglishTarget($selection);
        }
        // Only schemas are cached: changing the referencing record's page
        // must affect the next file in the very same request.
        $this->db->executeStatement('UPDATE tt_content SET pid = ? WHERE uid = ?', [201, 42]);
        self::assertNotNull($resolver->resolveForFile(5));
        self::assertSame([101, 101, 101, 201], $this->sitePageLookups);

        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest('https://example.test/typo3/');
        self::assertNotNull($resolver->resolveForFile(6));
        self::assertSame([], $this->warnings);
    }

    #[DataProvider('invalidCachedSchemas')]
    public function testNegativeSchemaValidationIsCachedUntilTheNextRequest(?string $schema): void
    {
        $this->db->executeStatement('DROP TABLE tt_content');
        if ($schema !== null) {
            $this->db->executeStatement($schema);
        }
        $this->schemaConnection = $this->schemaConnectionExpectingValidations(2);
        $resolver = $this->resolver();
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest('https://example.test/typo3/');
        self::assertNull($resolver->resolveForFile(5));

        if ($schema !== null) {
            $this->db->executeStatement('DROP TABLE tt_content');
        }
        $this->db->executeStatement('CREATE TABLE tt_content (uid INTEGER PRIMARY KEY, pid INTEGER)');
        $this->db->executeStatement('INSERT INTO tt_content VALUES (?, ?)', [42, 101]);
        // A schema change during one request intentionally does not refresh
        // the snapshot, including a cached false result.
        self::assertNull($resolver->resolveForFile(5));
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest('https://example.test/typo3/');
        $selection = $resolver->resolveForFile(5);
        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([101], $this->sitePageLookups);
    }

    public static function invalidCachedSchemas(): iterable
    {
        yield 'missing table' => [null];
        yield 'missing uid' => ['CREATE TABLE tt_content (pid INTEGER)'];
        yield 'missing pid' => ['CREATE TABLE tt_content (uid INTEGER PRIMARY KEY)'];
    }

    public function testSchemaCacheKeepsTablesOnTheSameConnectionSeparate(): void
    {
        $GLOBALS['TCA']['missing_content'] = ['ctrl' => [], 'columns' => []];
        $this->db->executeStatement(
            'INSERT INTO sys_file_reference (uid_local, tablenames, uid_foreign, deleted) VALUES (?, ?, ?, ?)',
            [6, 'missing_content', 42, 0],
        );
        $this->schemaConnection = $this->schemaConnectionExpectingValidations(2);
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest('https://example.test/typo3/');
        $resolver = $this->resolver();

        self::assertNotNull($resolver->resolveForFile(5));
        self::assertNull($resolver->resolveForFile(6));
        self::assertNull($resolver->resolveForFile(6));
        self::assertNotNull($resolver->resolveForFile(5));
        self::assertSame([101, 101], $this->sitePageLookups);
        self::assertArrayNotHasKey('missing_content', $this->recordLookups);
    }

    public function testSchemaCacheKeepsMappedConnectionsSeparate(): void
    {
        $other = DriverManager::getConnection([
            'driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => Connection::class,
        ]);
        try {
            // Same table name, different mapped schema: a positive result from
            // the first connection must not authorize querying the second.
            $other->executeStatement('CREATE TABLE tt_content (uid INTEGER PRIMARY KEY)');
            $first = $this->schemaConnectionExpectingValidations(1);
            $second = $this->createMock(Connection::class);
            $second->expects(self::once())->method('createSchemaManager')->willReturn($other->createSchemaManager());
            $GLOBALS['TYPO3_REQUEST'] = new ServerRequest('https://example.test/typo3/');
            $resolver = $this->resolver();

            $this->schemaConnection = $first;
            self::assertNotNull($resolver->resolveForFile(5));
            $this->schemaConnection = $second;
            self::assertNull($resolver->resolveForFile(5));
            self::assertNull($resolver->resolveForFile(5));
            $this->schemaConnection = $first;
            self::assertNotNull($resolver->resolveForFile(5));
            self::assertSame([101, 101], $this->sitePageLookups);
        } finally {
            $other->close();
        }
    }

    #[DataProvider('nonHttpRequestContexts')]
    public function testSchemaChecksWithoutHttpRequestAreNotSharedBetweenFiles(mixed $request): void
    {
        if ($request !== null) {
            $GLOBALS['TYPO3_REQUEST'] = $request;
        }
        $this->schemaConnection = $this->schemaConnectionExpectingValidations(2);
        $resolver = $this->resolver();

        self::assertNotNull($resolver->resolveForFile(5));
        self::assertNotNull($resolver->resolveForFile(5));
        self::assertSame([101, 101], $this->sitePageLookups);
    }

    public static function nonHttpRequestContexts(): iterable
    {
        yield 'no request (CLI)' => [null];
        yield 'invalid object' => [new \stdClass()];
        yield 'invalid scalar' => ['not a request'];
    }

    public function testSchemaCacheDoesNotRetainAnExpiredRequest(): void
    {
        $request = new ServerRequest('https://example.test/typo3/');
        $weak = \WeakReference::create($request);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $resolver = $this->resolver();
        self::assertNotNull($resolver->resolveForFile(5));

        unset($GLOBALS['TYPO3_REQUEST'], $request);

        self::assertNull($weak->get(), 'Keeping the resolver alive must not retain a completed request.');
    }

    public function testCachedSchemaDoesNotBypassTcaRegistrationChecks(): void
    {
        $this->schemaConnection = $this->schemaConnectionExpectingValidations(1);
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest('https://example.test/typo3/');
        $resolver = $this->resolver();
        self::assertNotNull($resolver->resolveForFile(5));

        unset($GLOBALS['TCA']['tt_content']);

        self::assertNull($resolver->resolveForFile(5));
        self::assertSame([101], $this->sitePageLookups);
        self::assertSame(1, $this->recordLookups['tt_content']);
    }

    private function schemaConnectionExpectingValidations(int $count): Connection
    {
        // Counting schema-manager creation measures actual cache misses,
        // rather than ConnectionPool lookups that still occur on cache hits.
        // All schema inspection is delegated to the real SQLite manager.
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly($count))->method('createSchemaManager')
            ->willReturn($this->db->createSchemaManager());

        return $connection;
    }

    #[DataProvider('lookupSchemaChanges')]
    public function testUnavailableTableAtLookupDoesNotAbortOtherReferences(array $changes, bool $missingColumn = false): void
    {
        $GLOBALS['TCA']['unstable_content'] = ['ctrl' => [], 'columns' => []];
        $this->db->executeStatement('CREATE TABLE unstable_content (uid INTEGER PRIMARY KEY, pid INTEGER)');
        $this->db->executeStatement('DELETE FROM sys_file_reference');
        $this->addReference('unstable_content', 1);
        $this->addReference('unstable_content', 2);
        $this->addReference('tt_content', 42);
        $this->beforeRecordLookup = function (string $table) use ($changes, $missingColumn): void {
            if ($table !== 'unstable_content') {
                return;
            }
            foreach ($changes as $sql) {
                $this->db->executeStatement($sql);
            }
            if ($missingColumn) {
                // SQLite does not normalize SELECT's "no such column" error
                // to InvalidFieldNameException. Inject the normalized DBAL
                // error other drivers raise when a column disappears at lookup.
                throw new InvalidFieldNameException(
                    \Doctrine\DBAL\Driver\PDO\Exception::new(new \PDOException('Reference column is unavailable.')),
                    null,
                );
            }
        };

        $selection = $this->resolver()->resolveForFile(5);

        self::assertNotNull($selection, 'An unavailable reference table must not hide another valid reference.');
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame(1, $this->schemaChecks['unstable_content']);
        self::assertSame(1, $this->recordLookups['unstable_content']);
        self::assertSame([
            'AutoAlt.ai skipped a file reference because its table or system fields are unavailable.',
        ], $this->warnings);
    }

    public static function lookupSchemaChanges(): iterable
    {
        yield 'table removed after validation' => [['DROP TABLE unstable_content']];
        yield 'normalized missing-column driver error' => [[], true];
    }

    #[DataProvider('standardContentTypes')]
    public function testStandardContentTypesResolveTheirStoragePage(string $contentType): void
    {
        $this->db->executeStatement('ALTER TABLE tt_content ADD COLUMN CType TEXT');
        $this->db->executeStatement('UPDATE tt_content SET CType = ? WHERE uid = ?', [$contentType, 42]);
        $GLOBALS['TCA']['tt_content']['ctrl']['type'] = 'CType';
        $GLOBALS['TCA']['tt_content']['columns']['CType'] = ['config' => ['type' => 'select']];
        $GLOBALS['TCA']['tt_content']['types'][$contentType] = ['showitem' => 'header'];

        $selection = $this->resolver()->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([101], $this->sitePageLookups);
        self::assertSame([], $this->warnings);
    }

    public static function standardContentTypes(): iterable
    {
        yield 'Text and Media' => ['textmedia'];
        yield 'image content element' => ['image'];
    }

    #[DataProvider('tcaBackedRecordTypes')]
    public function testReferencedRecordTypesResolveTheirOwnStoragePage(string $table, int $pageId, ?string $parentField): void
    {
        // These are representative generated/custom tables, not an installed
        // Extbase application or Content Blocks extension. Only the actual
        // uid/pid/reference layout matters to the generic resolver.
        $this->createReferencedRecordTable($table, $pageId, $parentField);

        $selection = $this->resolver()->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([$pageId], $this->sitePageLookups);
        self::assertSame(1, $this->recordLookups[$table]);
        self::assertSame(1, $this->schemaChecks[$table]);
        self::assertArrayNotHasKey('pid', $GLOBALS['TCA'][$table]['columns']);
        self::assertSame([], $this->warnings);
    }

    public static function tcaBackedRecordTypes(): iterable
    {
        yield 'Extbase domain record on alpha page' => ['tx_autoalttest_domain_model_room', 101, null];
        yield 'Extbase domain record in beta storage folder' => ['tx_autoalttest_domain_model_article', 201, null];
        yield 'Content Blocks collection with default parent field' => ['tx_autoalttest_gallery_item', 101, 'foreign_table_parent_uid'];
        yield 'Content Blocks collection with custom parent field' => ['tx_autoalttest_slider_item', 201, 'parent_record_uid'];
    }

    public function testCollectionWithoutStoragePageDoesNotInferSiteFromParentRecord(): void
    {
        // Its parent tt_content record is on page 101, but the collection row
        // itself has pid 0. Parent-chain traversal is outside the current fix.
        $table = 'tx_autoalttest_global_item';
        $this->createReferencedRecordTable($table, 0, 'foreign_table_parent_uid');

        self::assertNull($this->resolver()->resolveForFile(5));
        self::assertSame([], $this->sitePageLookups);
        self::assertArrayNotHasKey('tt_content', $this->recordLookups);
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.',
        ], $this->warnings);
    }

    #[DataProvider('siteReferenceOrders')]
    public function testSharedFileWithMatchingSiteLanguagesResolvesInEitherOrder(bool $betaFirst): void
    {
        $this->addBetaSiteReference($betaFirst);
        $sites = [
            'alpha' => $this->site('alpha', 100),
            // TYPO3 normalizes these spellings to the same locales as alpha.
            'beta' => $this->site('beta', 200, [
                ['languageId' => 0, 'locale' => 'de-DE', 'title' => 'Deutsch'],
                ['languageId' => 1, 'locale' => 'en-US', 'title' => 'English'],
            ]),
        ];

        $selection = $this->resolver(sites: $sites)->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame($betaFirst ? [201, 101] : [101, 201], $this->sitePageLookups);
        self::assertSame([], $this->warnings);
    }

    public static function siteReferenceOrders(): iterable
    {
        yield 'alpha site first' => [false];
        yield 'beta site first' => [true];
    }

    #[DataProvider('conflictingSiteLanguages')]
    public function testSharedFileWithConflictingLanguagesDoesNotChooseASite(array $betaLanguages, bool $betaFirst): void
    {
        $this->addBetaSiteReference($betaFirst);
        $sites = [
            'alpha' => $this->site('alpha', 100),
            'beta' => $this->site('beta', 200, $betaLanguages),
        ];

        self::assertNull($this->resolver(sites: $sites)->resolveForFile(5));
        self::assertSame($betaFirst ? [201, 101] : [101, 201], $this->sitePageLookups);
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because the file is shared by sites with conflicting languages.',
        ], $this->warnings);
    }

    public static function conflictingSiteLanguages(): iterable
    {
        $german = ['languageId' => 0, 'locale' => 'de-DE', 'title' => 'Deutsch'];
        $english = ['languageId' => 1, 'locale' => 'en-US', 'title' => 'English'];
        $variants = [
            'different source locale' => [
                ['languageId' => 0, 'locale' => 'en-US', 'title' => 'English'],
                ['languageId' => 1, 'locale' => 'de-DE', 'title' => 'Deutsch'],
            ],
            'different target locale' => [$german, ['languageId' => 1, 'locale' => 'fr-FR', 'title' => 'French']],
            'different target language ID' => [$german, ['languageId' => 7, 'locale' => 'en-US', 'title' => 'English']],
            'additional active target' => [$german, $english, ['languageId' => 2, 'locale' => 'fr-FR', 'title' => 'French']],
        ];
        foreach ($variants as $name => $languages) {
            yield $name . ', alpha first' => [$languages, false];
            yield $name . ', beta first' => [$languages, true];
        }
    }

    public function testRepeatedReferencesResolveEachDistinctPageOnlyOnce(): void
    {
        $this->addReference('tt_content', 42);
        $this->addReference('pages', 101);
        $this->db->executeStatement('INSERT INTO tt_content (uid, pid, header) VALUES (?, ?, ?)', [43, 102, 'Another alpha page']);
        $this->addReference('tt_content', 43);
        $this->db->executeStatement('INSERT INTO tt_content (uid, pid, header) VALUES (?, ?, ?)', [44, 201, 'Beta page']);
        $this->addReference('tt_content', 44);

        $selection = $this->resolver()->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        sort($this->sitePageLookups);
        self::assertSame([101, 102, 201], $this->sitePageLookups);
        self::assertSame(['tt_content' => 1], $this->schemaChecks);
        self::assertSame([], $this->warnings);
    }

    #[DataProvider('outsideSiteReferences')]
    public function testPageOutsideConfiguredSitesDoesNotSelectAnArbitrarySite(bool $includeValidReference): void
    {
        $this->db->executeStatement('INSERT INTO tt_content (uid, pid, header) VALUES (?, ?, ?)', [43, 999, 'Outside configured sites']);
        if (!$includeValidReference) {
            $this->db->executeStatement('DELETE FROM sys_file_reference');
        }
        $this->addReference('tt_content', 43);

        $selection = $this->resolver()->resolveForFile(5);

        if ($includeValidReference) {
            self::assertNotNull($selection);
            $this->assertGermanSourceAndEnglishTarget($selection);
            self::assertSame([101, 999], $this->sitePageLookups);
            self::assertSame([], $this->warnings);
        } else {
            self::assertNull($selection);
            self::assertSame([999], $this->sitePageLookups);
            self::assertSame([
                'AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.',
            ], $this->warnings);
        }
    }

    public static function outsideSiteReferences(): iterable
    {
        yield 'outside reference plus valid site' => [true];
        yield 'outside reference only' => [false];
    }

    public function testDeletedReferenceDoesNotIntroduceALanguageConflict(): void
    {
        $this->addBetaSiteReference();
        $this->db->executeStatement('UPDATE sys_file_reference SET deleted = ? WHERE uid_foreign = ?', [1, 43]);
        $sites = [
            'alpha' => $this->site('alpha', 100),
            'beta' => $this->site('beta', 200, [
                ['languageId' => 0, 'locale' => 'fr-FR', 'title' => 'French'],
            ]),
        ];

        $selection = $this->resolver(sites: $sites)->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([101], $this->sitePageLookups);
        self::assertSame([], $this->warnings);
    }

    public function testInactiveTargetDoesNotConflictWithMatchingActiveLanguages(): void
    {
        $this->addBetaSiteReference();
        $sites = [
            'alpha' => $this->site('alpha', 100),
            'beta' => $this->site('beta', 200, [
                ['languageId' => 0, 'locale' => 'de-DE', 'title' => 'Deutsch'],
                ['languageId' => 1, 'locale' => 'en-US', 'title' => 'English'],
                ['languageId' => 9, 'locale' => 'it-IT', 'title' => 'Italian', 'enabled' => false],
            ]),
        ];

        $selection = $this->resolver(sites: $sites)->resolveForFile(5);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([], $this->warnings);
    }

    public function testSharedSiteWithoutLanguageZeroDoesNotUseTheOtherSitesLanguages(): void
    {
        $this->addBetaSiteReference();
        $sites = [
            'alpha' => $this->site('alpha', 100),
            'beta' => $this->site('beta', 200, [
                ['languageId' => 1, 'locale' => 'en-US', 'title' => 'English'],
            ]),
        ];

        self::assertNull($this->resolver(sites: $sites)->resolveForFile(5));
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because the resolved site has no language-0 source.',
        ], $this->warnings);
    }

    public function testUnreferencedFileInOneSiteKeepsTheSingleSiteShortcut(): void
    {
        $this->pool->expects(self::never())->method('getQueryBuilderForTable');

        $selection = $this->resolver(singleSite: true)->resolveForFile(6);

        self::assertNotNull($selection);
        $this->assertGermanSourceAndEnglishTarget($selection);
        self::assertSame([], $this->sitePageLookups);
        self::assertSame([], $this->warnings);
    }

    public function testNoConfiguredSiteKeepsNoSiteResult(): void
    {
        self::assertNull($this->resolver(sites: [])->resolveForFile(5));
        self::assertSame([
            'AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.',
        ], $this->warnings);
    }

    #[DataProvider('configuredLanguageResults')]
    public function testConfiguredLanguagesReachGenerationTranslationsMetadataAndHistory(
        array $languages,
        string $sourceCode,
        string $sourceHistory,
        string $sourceText,
        array $expectedTargets,
    ): void {
        $sites = [
            'alpha' => $this->site('alpha', 100, $languages),
            'beta' => $this->site('beta', 200, $languages),
        ];
        $selection = $this->resolver(sites: $sites)->resolveForFile(5);
        self::assertNotNull($selection);
        self::assertSame($sourceCode, $selection->source->languageCode);
        self::assertSame($sourceHistory, $selection->source->historyLanguage());
        self::assertSame(array_keys($expectedTargets), array_keys($selection->targets));

        $fixture = $this->languageResultFixture();
        $translationResponses = [];
        foreach ($expectedTargets as $languageId => $expected) {
            self::assertSame($expected['code'], $selection->targets[$languageId]->languageCode);
            self::assertSame($expected['history'], $selection->targets[$languageId]->historyLanguage());
            if ($expected['code'] !== $sourceCode) {
                $translationResponses[$expected['code']] = $expected['text'];
            }
            // Exercise the writer's real localize-command path, but replace
            // DataHandler execution with a deterministic in-memory DB adapter.
            $handler = $this->createMock(DataHandler::class);
            $handler->expects(self::once())->method('start')->with(
                [],
                ['sys_file_metadata' => [10 => ['localize' => $languageId]]],
                $fixture->user,
            );
            $handler->expects(self::once())->method('process_cmdmap')->willReturnCallback(function () use ($languageId): void {
                $this->db->executeStatement(
                    'INSERT INTO sys_file_metadata (file, sys_language_uid, l10n_parent, alternative, t3ver_wsid, t3ver_oid) VALUES (?, ?, ?, ?, ?, ?)',
                    [5, $languageId, 10, '', 0, 0],
                );
            });
            GeneralUtility::addInstance(DataHandler::class, $handler);
        }
        $fixture->http->expects(self::exactly(1 + count($translationResponses)))->method('request')->willReturnCallback(
            static function (string $url, string $method, array $options) use ($sourceCode, $sourceText, $translationResponses): JsonResponse {
                self::assertSame('POST', $method);
                if (str_ends_with($url, '/autoalt-generate-alt')) {
                    self::assertSame($sourceCode, $options['json']['language']);
                    return new JsonResponse(['alt_text' => $sourceText]);
                }
                self::assertStringEndsWith('/autoalt-translate', $url);
                self::assertSame($sourceCode, $options['json']['baseLang']);
                self::assertSame($sourceText, $options['json']['word_org']);
                $target = $options['json']['targetLang'];
                self::assertArrayHasKey($target, $translationResponses);
                return new JsonResponse(['return_string' => $translationResponses[$target]]);
            },
        );

        // This harness connects the services directly. Actual controller and
        // upload entry points are verified separately; provider text is mocked.
        $request = (new FileGenerateRequestFactory($this->folderPolicy()))->buildFromFile(
            $fixture->file,
            ['usePublicImageUrls' => '1', 'generateTitle' => '0', 'generateDescription' => '0'],
            'example.test',
            languageOverride: $selection->source->languageCode,
        );
        $generated = $fixture->api->generateAltText($request);
        self::assertSame($sourceText, $generated->altText);
        $fixture->writer->updateGeneratedFields(5, 10, $generated->altText);
        $fixture->history->recordSuccess(5, 10, '/image.jpg', 'image.jpg', 'manual', $selection->source->historyLanguage(), $generated->altText, 'example.test');
        $fixture->translations->translate(
            $fixture->file, 10, $generated->altText, '', '', $selection, 'manual', 'example.test', true,
        );

        $metadata = $this->db->fetchAllAssociative('SELECT * FROM sys_file_metadata ORDER BY uid');
        self::assertCount(1 + count($expectedTargets), $metadata);
        self::assertSame($sourceText, $metadata[0]['alternative']);
        self::assertSame(0, (int)$metadata[0]['sys_language_uid']);
        foreach (array_slice($metadata, 1) as $row) {
            $target = $expectedTargets[(int)$row['sys_language_uid']];
            self::assertSame(10, (int)$row['l10n_parent']);
            self::assertSame(5, (int)$row['file']);
            self::assertSame($target['text'], $row['alternative']);
        }
        $history = $this->db->fetchAllAssociative('SELECT * FROM tx_alttextgenerator_history ORDER BY uid');
        self::assertSame([$sourceHistory, ...array_column($expectedTargets, 'history')], array_column($history, 'language'));
        self::assertSame([$sourceText, ...array_column($expectedTargets, 'text')], array_column($history, 'generated_alt_text'));
        foreach ($history as $row) {
            self::assertSame('success', $row['status']);
        }
        self::assertSame([], $this->warnings);
    }

    public static function configuredLanguageResults(): iterable
    {
        $german = ['languageId' => 0, 'locale' => 'de_DE', 'title' => 'Deutsch'];
        $germanText = 'Ein Hirsch im Wald.';
        $englishText = 'A deer in the forest.';
        $frenchText = 'Un cerf dans la forêt.';
        yield 'reported German zero and English one' => [
            [$german, ['languageId' => 1, 'locale' => 'en_US.UTF-8', 'title' => 'English']],
            'de', '0:de-DE', $germanText,
            [1 => ['code' => 'en', 'history' => '1:en-US', 'text' => $englishText]],
        ];
        yield 'non-sequential configured targets seven and twelve' => [
            [$german, ['languageId' => 7, 'locale' => 'en_US.UTF-8', 'title' => 'English'], ['languageId' => 12, 'locale' => 'fr_FR', 'title' => 'French']],
            'de', '0:de-DE', $germanText,
            [7 => ['code' => 'en', 'history' => '7:en-US', 'text' => $englishText], 12 => ['code' => 'fr', 'history' => '12:fr-FR', 'text' => $frenchText]],
        ];
        yield 'French source and German target five' => [
            [['languageId' => 0, 'locale' => 'fr_FR', 'title' => 'French'], ['languageId' => 5, 'locale' => 'de_DE', 'title' => 'Deutsch']],
            'fr', '0:fr-FR', $frenchText,
            [5 => ['code' => 'de', 'history' => '5:de-DE', 'text' => $germanText]],
        ];
        yield 'same-language locale variant avoids translation request' => [
            [$german, ['languageId' => 9, 'locale' => 'de_AT', 'title' => 'Austrian German']],
            'de', '0:de-DE', $germanText,
            [9 => ['code' => 'de', 'history' => '9:de-AT', 'text' => $germanText]],
        ];
    }

    #[DataProvider('generationEntryPoints')]
    public function testGenerationEntryPointsUseSiteLanguageAndPreserveFallbacks(string $entry, bool $referenced): void
    {
        if (!$referenced) {
            $this->db->executeStatement('DELETE FROM sys_file_reference');
        }
        $fixture = $this->entryPointFixture();
        $languages = [
            ['languageId' => 0, 'locale' => 'de_DE', 'title' => 'Deutsch'],
            ['languageId' => 7, 'locale' => 'en_US.UTF-8', 'title' => 'English'],
        ];
        $resolver = $this->resolver(sites: [
            'alpha' => $this->site('alpha', 100, $languages),
            'beta' => $this->site('beta', 200, $languages),
        ]);
        $sourceCode = $referenced ? 'de' : ($entry === 'history' ? 'fr' : 'en');
        $sourceHistory = $referenced ? '0:de-DE' : $sourceCode;
        $sourceText = match ($sourceCode) {
            'de' => 'Ein Hirsch im Wald.',
            'fr' => 'Un cerf dans la forêt.',
            default => 'A deer in the forest.',
        };
        $translates = $referenced && $entry !== 'filename';
        if ($translates) {
            $handler = $this->createMock(DataHandler::class);
            $handler->expects(self::once())->method('start')->with([], ['sys_file_metadata' => [10 => ['localize' => 7]]], $fixture->user);
            $handler->expects(self::once())->method('process_cmdmap')->willReturnCallback(function (): void {
                $this->db->executeStatement('INSERT INTO sys_file_metadata (file, sys_language_uid, l10n_parent, alternative, t3ver_wsid, t3ver_oid) VALUES (?, ?, ?, ?, ?, ?)', [5, 7, 10, '', 0, 0]);
            });
            GeneralUtility::addInstance(DataHandler::class, $handler);
        }
        $fixture->http->expects(self::exactly($translates ? 2 : 1))->method('request')->willReturnCallback(
            static function (string $url, string $method, array $options) use ($entry, $sourceCode, $sourceText): JsonResponse {
                self::assertSame('POST', $method);
                if (str_ends_with($url, '/autoalt-generate-alt')) {
                    self::assertSame($sourceCode, $options['json']['language']);
                    self::assertSame($entry === 'filename' ? 'off' : 'on', $options['json']['autoaltai_alt_text'] ?? 'on');
                    return new JsonResponse(['alt_text' => $sourceText, 'filename' => 'generated-image.jpg']);
                }
                self::assertStringEndsWith('/autoalt-translate', $url);
                self::assertSame('de', $options['json']['baseLang']);
                self::assertSame('en', $options['json']['targetLang']);
                self::assertSame($sourceText, $options['json']['word_org']);
                return new JsonResponse(['return_string' => 'A deer in the forest.']);
            },
        );

        $request = (new ServerRequest('https://example.test/typo3/', 'POST'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withParsedBody(['fileUid' => 5]);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $configuration = $fixture->configuration->get();
        $factory = new FileGenerateRequestFactory($this->folderPolicy());
        $permissions = new PermissionsService();
        $languageService = $this->createMock(LanguageService::class);
        $languageService->method('sL')->willReturnCallback(static fn(string $key): string => $key);
        $languageFactory = $this->createMock(LanguageServiceFactory::class);
        $languageFactory->method('createFromUserPreferences')->willReturn($languageService);
        $previousHistoryUid = 0;
        switch ($entry) {
            case 'single':
                $controller = new SingleGenerateAjaxController($fixture->resources, $fixture->repository, $fixture->configuration, $fixture->api, $fixture->access, $factory, $fixture->writer, $resolver, $fixture->translations, $fixture->history, $fixture->errors, $permissions, $languageFactory, $this->logger, $this->folderPolicy());
                $response = $controller->generateAction($request);
                self::assertSame(200, $response->getStatusCode());
                self::assertTrue(json_decode((string)$response->getBody(), true)['success']);
                break;
            case 'bulk-selection':
            case 'bulk-batch':
                $scanner = new ImageScannerService($this->pool, $fixture->resources, $factory, $fixture->access, $this->folderPolicy());
                $mailer = $this->createMock(MailerInterface::class);
                $mailer->expects(self::never())->method('send');
                $notifier = new BulkCompletionNotifierService($mailer, $fixture->errors, $this->logger);
                $bulk = new BulkGenerationService($scanner, $fixture->api, $factory, $fixture->writer, $resolver, $fixture->translations, $fixture->access, $fixture->resources, $fixture->history, $notifier, $fixture->errors, $this->logger, $this->folderPolicy());
                $result = $entry === 'bulk-selection'
                    ? $bulk->processFileUids([5], $configuration, 'example.test', 'en', backendUser: $fixture->user)
                    : $bulk->processBatch($configuration, 'example.test', 'jpg', 'en', backendUser: $fixture->user);
                self::assertSame(1, $result->completed);
                self::assertSame(0, $result->failed);
                break;
            case 'upload':
                $listener = new AutoGenerateOnUploadEventListener($fixture->configuration, $fixture->api, $fixture->repository, $fixture->history, $factory, $fixture->rename, $fixture->writer, $resolver, $fixture->translations, $fixture->errors, $this->logger, $permissions, $fixture->access, $this->folderPolicy());
                $listener(new AfterFileAddedEvent($fixture->file, $fixture->folder));
                break;
            case 'history':
                // Existing history language is deliberately different from
                // the resolved site and must only survive when unresolved.
                $fixture->history->recordSuccess(5, 10, '/image.jpg', 'image.jpg', 'manual', 'fr', 'Previous text', 'example.test');
                $previousHistoryUid = 1;
                $uriBuilder = $this->createMock(UriBuilder::class);
                $uriBuilder->method('buildUriFromRoute')->willReturnCallback(static fn(string $route, array $parameters = []): Uri => new Uri('/typo3/history?' . http_build_query($parameters)));
                $templateFactory = (new \ReflectionClass(ModuleTemplateFactory::class))->newInstanceWithoutConstructor();
                $controller = new HistoryController($templateFactory, $this->createMock(PageRenderer::class), $uriBuilder, $fixture->history, $fixture->resources, $fixture->configuration, $fixture->api, $fixture->access, $factory, $fixture->writer, $resolver, $fixture->translations, $fixture->errors, $permissions, $languageFactory, $this->logger, $this->folderPolicy());
                $response = $controller->retryEntry($request->withParsedBody(['uid' => 1]));
                self::assertSame(303, $response->getStatusCode());
                self::assertStringContainsString('retried=1', $response->getHeaderLine('Location'));
                break;
            case 'filename':
                $service = new AiFilenameService($fixture->resources, $factory, $fixture->api, $fixture->rename, $fixture->configuration, $resolver, $fixture->access, $this->folderPolicy());
                $result = $service->rename(5, 'example.test', $fixture->user);
                self::assertTrue($result->success, $result->message);
                self::assertSame('generated-image.jpg', $fixture->file->getName());
                break;
        }
        $metadata = $this->db->fetchAllAssociative('SELECT * FROM sys_file_metadata ORDER BY uid');
        if ($entry === 'filename') {
            self::assertCount(1, $metadata);
            self::assertSame('', $metadata[0]['alternative']);
            self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM tx_alttextgenerator_rename_history'));
        } else {
            self::assertSame($sourceText, $metadata[0]['alternative']);
            self::assertCount($translates ? 2 : 1, $metadata);
            if ($translates) {
                self::assertSame(7, (int)$metadata[1]['sys_language_uid']);
                self::assertSame('A deer in the forest.', $metadata[1]['alternative']);
            }
        }
        $history = $this->db->fetchAllAssociative('SELECT * FROM tx_alttextgenerator_history WHERE uid > ? ORDER BY uid', [$previousHistoryUid]);
        $expectedLanguages = $entry === 'filename' ? [] : [$sourceHistory, ...($translates ? ['7:en-US'] : [])];
        $actualLanguages = array_column($history, 'language');
        sort($expectedLanguages);
        sort($actualLanguages);
        self::assertSame($expectedLanguages, $actualLanguages);
        foreach ($history as $row) {
            self::assertSame('success', $row['status']);
        }
        self::assertSame($referenced ? [] : ['AutoAlt.ai skipped multilingual metadata because no site could be resolved for the file.'], $this->warnings);
    }

    public static function generationEntryPoints(): iterable
    {
        foreach (['single', 'bulk-selection', 'bulk-batch', 'upload', 'history', 'filename'] as $entry) {
            yield $entry . ', resolved German site' => [$entry, true];
            yield $entry . ', unresolved existing fallback' => [$entry, false];
        }
    }

    private function entryPointFixture(): object
    {
        $root = dirname(__DIR__, 3);
        Environment::initialize(new ApplicationContext('Testing'), true, true, $root, $root, sys_get_temp_dir(), $root . '/config', $root . '/index.php', PHP_OS);
        $fixture = $this->languageResultFixture(readImageContent: true);
        $this->db->getNativeConnection()->sqliteCreateFunction('CHAR_LENGTH', static fn(?string $text): int => mb_strlen((string)$text));
        $this->db->executeStatement('CREATE TABLE sys_file (uid INTEGER PRIMARY KEY, storage INTEGER, identifier TEXT, name TEXT, mime_type TEXT, size INTEGER, type INTEGER, extension TEXT, missing INTEGER)');
        $this->db->executeStatement('INSERT INTO sys_file VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [5, 1, '/image.jpg', 'image.jpg', 'image/jpeg', 100, FileType::IMAGE->value, 'jpg', 0]);
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_rename_history (uid INTEGER PRIMARY KEY, pid INTEGER, crdate INTEGER, tstamp INTEGER, file_uid INTEGER, storage_uid INTEGER, old_identifier TEXT, new_identifier TEXT, old_filename TEXT, new_filename TEXT, rename_method TEXT, status TEXT, error_message TEXT, api_request_id TEXT, backend_user_uid INTEGER, created_at INTEGER, undone_at INTEGER, metadata TEXT)');
        $lock = $this->createMock(LockingStrategyInterface::class);
        $lock->method('acquire')->willReturn(true);
        $locks = $this->createMock(LockFactory::class);
        $locks->method('createLocker')->willReturn($lock);
        $fixture->rename = new FileRenameService($fixture->resources, new FilenameNormalizationService(), new RenameHistoryRepository($fixture->historyPool), new FileGenerateRequestFactory($this->folderPolicy()), $locks, $this->logger);

        return $fixture;
    }

    private function languageResultFixture(bool $readImageContent = false): object
    {
        $this->db->executeStatement("CREATE TABLE sys_file_metadata (uid INTEGER PRIMARY KEY, file INTEGER, sys_language_uid INTEGER, l10n_parent INTEGER, alternative TEXT, t3ver_wsid INTEGER, t3ver_oid INTEGER, title TEXT DEFAULT '', description TEXT DEFAULT '', width INTEGER DEFAULT 100, height INTEGER DEFAULT 100)");
        $this->db->executeStatement('INSERT INTO sys_file_metadata (uid, file, sys_language_uid, l10n_parent, alternative, t3ver_wsid, t3ver_oid) VALUES (?, ?, ?, ?, ?, ?, ?)', [10, 5, 0, 0, '', 0, 0]);
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_history (uid INTEGER PRIMARY KEY, pid INTEGER, crdate INTEGER, tstamp INTEGER, file_uid INTEGER, metadata_uid INTEGER, file_identifier TEXT, file_name TEXT, source TEXT, language TEXT, status TEXT, generated_alt_text TEXT, generated_title TEXT, generated_description TEXT, error_message TEXT, website_domain TEXT)');
        $GLOBALS['TCA']['sys_file_metadata'] = ['ctrl' => [], 'columns' => ['alternative' => ['config' => ['type' => 'text']]]];
        $user = $this->createMock(BackendUserAuthentication::class);
        $user->user = ['uid' => 7];
        $user->workspace = 0;
        $user->method('isAdmin')->willReturn(true);
        $GLOBALS['BE_USER'] = $user;
        $file = $this->createMock(File::class);
        $file->method('getUid')->willReturn(5);
        $filename = 'image.jpg';
        $file->method('getName')->willReturnCallback(static function () use (&$filename): string { return $filename; });
        $file->method('getIdentifier')->willReturnCallback(static function () use (&$filename): string { return '/' . $filename; });
        $file->method('getPublicUrl')->willReturn('https://example.test/image.jpg');
        $file->method('getType')->willReturn(FileType::IMAGE->value);
        $file->method('getExtension')->willReturn('jpg');
        $file->method('getMimeType')->willReturn('image/jpeg');
        $file->method('isMissing')->willReturn(false);
        if ($readImageContent) {
            $file->method('getContents')->willReturn('fixture-image-bytes');
        } else {
            $file->expects(self::never())->method('getContents');
        }
        $storage = $this->createMock(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);
        $storage->method('isOnline')->willReturn(true);
        $storage->method('isWritable')->willReturn(true);
        $storage->method('hasFileInFolder')->willReturn(false);
        $file->method('getStorage')->willReturn($storage);
        $folder = $this->createMock(Folder::class);
        $file->method('getParentFolder')->willReturn($folder);
        $file->method('rename')->willReturnCallback(static function (string $name) use (&$filename, $file): File {
            $filename = $name;
            return $file;
        });
        $aspect = $this->createMock(MetaDataAspect::class);
        $aspect->method('offsetGet')->willReturn('');
        $file->method('getMetaData')->willReturn($aspect);
        $resources = $this->createMock(ResourceFactory::class);
        $resources->method('getFileObject')->willReturn($file);
        $access = new FileAccessService($resources);
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturnCallback(fn(int $fileUid): array => $this->db->fetchAssociative('SELECT * FROM sys_file_metadata WHERE file = ? AND sys_language_uid = 0', [$fileUid]) ?: []);
        $repository->expects(self::never())->method('createMetaDataRecord');
        $repository->method('update')->willReturnCallback(function (int $fileUid, array $data, array $metadata): array {
            self::assertSame(5, $fileUid);
            $assignments = array_map(fn(string $column): string => $this->db->quoteIdentifier($column) . ' = ?', array_keys($data));
            $this->db->executeStatement('UPDATE sys_file_metadata SET ' . implode(', ', $assignments) . ' WHERE uid = ?', [...array_values($data), $metadata['uid']]);
            return array_replace($metadata, $data);
        });
        $writer = new MetadataWriterService($this->pool, $repository, new MetadataPermissionService($access));

        // Adapt history inserts to SQLite directly: Core's automatic value-type
        // discovery needs a fully booted cache container, outside this fixture.
        $historyConnection = $this->createMock(Connection::class);
        $historyConnection->method('insert')->willReturnCallback(function (string $table, array $data): int {
            self::assertContains($table, ['tx_alttextgenerator_history', 'tx_alttextgenerator_rename_history']);
            $columns = array_map(fn(string $column): string => $this->db->quoteIdentifier($column), array_keys($data));
            return $this->db->executeStatement(
                'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($data), '?')) . ')',
                array_values($data),
            );
        });
        $historyConnection->method('lastInsertId')->willReturnCallback(fn(): string => (string)$this->db->lastInsertId());
        $historyConnection->method('createQueryBuilder')->willReturnCallback(fn() => $this->db->createQueryBuilder());
        $historyPool = $this->createMock(ConnectionPool::class);
        $historyPool->method('getConnectionForTable')->willReturn($historyConnection);
        $history = new HistoryService($historyPool, $access, $this->folderPolicy());
        $errors = new ErrorLogService($historyPool);
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn(['apiKey' => 'fixture-key', 'generateTitle' => '0', 'generateDescription' => '0']);
        $configurationPool = $this->createMock(ConnectionPool::class);
        $configurationPool->method('getConnectionForTable')->willThrowException(new \RuntimeException('Use fixture configuration'));
        $configuration = new ConfigurationService($extensionConfiguration, $configurationPool);
        $http = $this->createMock(RequestFactory::class);
        $api = new AutoAltApiService($http, $configuration, $errors, $this->logger);
        $translations = new AltTextTranslationService($api, $writer, $history, $errors, $this->logger, $this->folderPolicy());

        return (object)compact('user', 'file', 'folder', 'writer', 'history', 'http', 'api', 'translations', 'configuration', 'resources', 'repository', 'access', 'errors', 'historyPool');
    }

    private function addBetaSiteReference(bool $betaFirst = false): void
    {
        $this->db->executeStatement('INSERT INTO tt_content (uid, pid, header) VALUES (?, ?, ?)', [43, 201, 'Beta site image']);
        if ($betaFirst) {
            $this->db->executeStatement('UPDATE sys_file_reference SET uid_foreign = ? WHERE uid = ?', [43, 1]);
            $this->addReference('tt_content', 42);
        } else {
            $this->addReference('tt_content', 43);
        }
    }

    private function createReferencedRecordTable(string $table, int $pageId, ?string $parentField): void
    {
        $parentColumn = $parentField === null ? '' : ', ' . $parentField . ' INTEGER';
        // Identifiers here are fixed provider/fixture values, never request data.
        $this->db->executeStatement('CREATE TABLE ' . $table . ' (uid INTEGER PRIMARY KEY, pid INTEGER, image INTEGER' . $parentColumn . ')');
        $GLOBALS['TCA'][$table] = [
            'ctrl' => ['title' => 'Reference fixture'],
            'columns' => ['image' => ['config' => ['type' => 'file']]],
        ];
        $columns = 'uid, pid, image';
        $placeholders = '?, ?, ?';
        $values = [77, $pageId, 1];
        if ($parentField !== null) {
            $columns .= ', ' . $parentField;
            $placeholders .= ', ?';
            $values[] = 42; // Parent tt_content record; deliberately not the page ID.
            $GLOBALS['TCA'][$table]['columns'][$parentField] = ['config' => ['type' => 'passthrough']];
            $GLOBALS['TCA']['tt_content']['columns']['gallery'] = [
                'config' => ['type' => 'inline', 'foreign_table' => $table, 'foreign_field' => $parentField],
            ];
        }
        $this->db->executeStatement('INSERT INTO ' . $table . ' (' . $columns . ') VALUES (' . $placeholders . ')', $values);
        $this->db->executeStatement('DELETE FROM sys_file_reference');
        $this->addReference($table, 77);
    }

    private function addReference(string $table, int $recordUid): void
    {
        $this->db->executeStatement(
            'INSERT INTO sys_file_reference (uid_local, tablenames, uid_foreign, deleted) VALUES (?, ?, ?, ?)',
            [5, $table, $recordUid, 0],
        );
    }

    private function resolver(bool $singleSite = false, ?array $sites = null): SiteLanguageResolver
    {
        $sites ??= [
            'alpha' => $this->site('alpha', 100),
            'beta' => $this->site('beta', 200),
        ];
        $finder = $this->createMock(SiteFinder::class);
        $finder->method('getAllSites')->willReturn($singleSite ? ['alpha' => $sites['alpha']] : $sites);
        $finder->method('getSiteByPageId')->willReturnCallback(function (int $pageId) use ($sites): Site {
            $this->sitePageLookups[] = $pageId;
            return match (true) {
                isset($sites['alpha']) && in_array($pageId, [101, 102], true) => $sites['alpha'],
                isset($sites['beta']) && in_array($pageId, [201, 202], true) => $sites['beta'],
                default => throw new SiteNotFoundException('No configured site for this fixture page.', 1765368001),
            };
        });

        return new SiteLanguageResolver($finder, $this->pool, $this->logger);
    }

    private function site(string $identifier, int $rootPageId, ?array $languages = null): Site
    {
        return new Site($identifier, $rootPageId, [
            'base' => 'https://' . $identifier . '.example.test/',
            'languages' => $languages ?? [
                ['languageId' => 0, 'locale' => 'de_DE', 'hreflang' => 'de', 'title' => 'Deutsch'],
                ['languageId' => 1, 'locale' => 'en_US.UTF-8', 'hreflang' => 'en', 'title' => 'English'],
            ],
        ]);
    }

    private function assertGermanSourceAndEnglishTarget(SiteLanguageSelection $selection): void
    {
        self::assertSame(0, $selection->source->languageId);
        self::assertSame('de', $selection->source->languageCode);
        self::assertSame('0:de-DE', $selection->source->historyLanguage());
        self::assertSame([1], array_keys($selection->targets));
        self::assertSame('en', $selection->targets[1]->languageCode);
        self::assertSame('1:en-US', $selection->targets[1]->historyLanguage());
    }
}
