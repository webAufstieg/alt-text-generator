<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Integration\Security;

use AutoAltAi\AltTextGenerator\Controller\HistoryController;
use AutoAltAi\AltTextGenerator\Controller\BulkGenerationAjaxController;
use AutoAltAi\AltTextGenerator\Service\KeywordValidationService;
use AutoAltAi\AltTextGenerator\Service\PluginDataSyncService;
use AutoAltAi\AltTextGenerator\Service\PluginDataSyncPayloadBuilder;
use AutoAltAi\AltTextGenerator\Controller\SingleGenerateAjaxController;
use AutoAltAi\AltTextGenerator\Dto\SiteLanguageSelection;
use AutoAltAi\AltTextGenerator\Dto\SiteLanguageTarget;
use AutoAltAi\AltTextGenerator\EventListener\AutoGenerateOnUploadEventListener;
use AutoAltAi\AltTextGenerator\Service\{AiFilenameService, AltTextTranslationService, AutoAltApiService, BulkCompletionNotifierService, BulkGenerationService, ConfigurationService, ErrorLogService, FileAccessService, FileGenerateRequestFactory, FileRenameService, FilenameNormalizationService, FolderRestrictionService, HistoryService, ImageScannerService, MetadataPermissionService, MetadataWriterService, PermissionsService, RenameHistoryRepository, SiteLanguageResolver};
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\{ApplicationContext, Environment, SystemEnvironmentBuilder};
use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use TYPO3\CMS\Core\Http\{JsonResponse, RequestFactory, ServerRequest, Uri};
use TYPO3\CMS\Core\Localization\{LanguageService, LanguageServiceFactory};
use TYPO3\CMS\Core\Locking\{LockFactory, LockingStrategyInterface};
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Resource\{File, FileType, Folder, MetaDataAspect, ResourceFactory, ResourceStorage};
use TYPO3\CMS\Core\Resource\Event\AfterFileAddedEvent;
use TYPO3\CMS\Core\Resource\Index\MetaDataRepository;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/** Real application entry points/SQLite queries; only external HTTP and FAL adapters are mocked. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FolderRestrictionWorkflowTest extends TestCase
{
    use \AutoAltAi\AltTextGenerator\Tests\Support\NativeFileMountFixture;

    private Connection $db;

    protected function setUp(): void
    {
        $GLOBALS['TCA'] = ['sys_file_metadata' => ['ctrl' => [], 'columns' => ['alternative' => ['config' => ['type' => 'text']]]]];
        $GLOBALS['TYPO3_CONF_VARS']['DB']['additionalQueryRestrictions'] = [];
        if (class_exists(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class)) {
            $schemas = $this->createStub(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class);
            $schemas->method('has')->willReturn(false);
            $container = new Container();
            $container->set(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class, $schemas);
            GeneralUtility::setContainer($container);
        }
        $root = dirname(__DIR__, 3);
        Environment::initialize(new ApplicationContext('Testing'), true, true, $root, $root, sys_get_temp_dir(), $root . '/config', $root . '/index.php', PHP_OS);
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest('https://example.test/typo3/', 'POST'))->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => Connection::class]);
        $this->db->getNativeConnection()->sqliteCreateFunction('CHAR_LENGTH', static fn(?string $text): int => mb_strlen((string)$text));
        $this->db->executeStatement('CREATE TABLE sys_file (uid INTEGER PRIMARY KEY, storage INTEGER, identifier TEXT, name TEXT, mime_type TEXT, size INTEGER, type INTEGER, extension TEXT, missing INTEGER)');
        $this->db->executeStatement("CREATE TABLE sys_file_metadata (uid INTEGER PRIMARY KEY, file INTEGER, sys_language_uid INTEGER, l10n_parent INTEGER, alternative TEXT, t3ver_wsid INTEGER, t3ver_oid INTEGER, title TEXT DEFAULT '', description TEXT DEFAULT '', width INTEGER DEFAULT 100, height INTEGER DEFAULT 100)");
        $this->db->executeStatement('CREATE TABLE sys_file_reference (uid INTEGER, uid_local INTEGER, uid_foreign INTEGER, tablenames TEXT, deleted INTEGER)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_configuration (uid INTEGER PRIMARY KEY, pid INTEGER, configuration TEXT, tstamp INTEGER, crdate INTEGER)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_history (uid INTEGER PRIMARY KEY, pid INTEGER, crdate INTEGER, tstamp INTEGER, file_uid INTEGER, metadata_uid INTEGER, file_identifier TEXT, file_name TEXT, source TEXT, language TEXT, status TEXT, generated_alt_text TEXT, generated_title TEXT, generated_description TEXT, error_message TEXT, website_domain TEXT)');
        $this->db->executeStatement('CREATE TABLE tx_alttextgenerator_rename_history (uid INTEGER PRIMARY KEY, pid INTEGER, crdate INTEGER, tstamp INTEGER, file_uid INTEGER, storage_uid INTEGER, old_identifier TEXT, new_identifier TEXT, old_filename TEXT, new_filename TEXT, rename_method TEXT, status TEXT, error_message TEXT, api_request_id TEXT, backend_user_uid INTEGER, created_at INTEGER, undone_at INTEGER, metadata TEXT)');
        $this->db->executeStatement("INSERT INTO sys_file_metadata (uid, file, sys_language_uid, l10n_parent, alternative, t3ver_wsid, t3ver_oid) VALUES (10, 5, 0, 0, '', 0, 0)");
    }

    protected function tearDown(): void
    {
        $this->db->close();
        GeneralUtility::purgeInstances();
    }

    #[DataProvider('workflowScopes')]
    public function testEveryImageGenerationEntryPointHonorsScope(string $entry, array $settings, string $path, bool $allowed): void
    {
        $f = $this->fixture($settings, $path);
        self::assertSame($allowed ? 1 : 0, $f->bulk->previewEligibleCount('jpg', backendUser: $f->user));
        $this->expectProcessing($f, $allowed);
        $this->runEntry($entry, $f, $allowed);
        self::assertSame($allowed && $entry !== 'filename' ? 'Generated ALT' : '', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
        self::assertSame($allowed && in_array($entry, ['upload', 'filename'], true) ? 'generated-image.jpg' : 'image.jpg', $f->state->name);
        self::assertSame($allowed && in_array($entry, ['upload', 'filename'], true) ? 1 : 0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM tx_alttextgenerator_rename_history'));
    }

    public static function workflowScopes(): iterable
    {
        $policies = [
            'existing installation' => [[], '/customers/a/image.jpg', true],
            'selected recursive' => [['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/']], '/customers/a/nested/image.jpg', true],
            'selected direct child' => [['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/'], 'generationFoldersRecursive' => '0'], '/customers/a/image.jpg', true],
            'similar prefix excluded' => [['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/']], '/customers/ab/image.jpg', false],
            'empty selection excluded' => [['generationFolderScope' => 'selected', 'generationFolders' => []], '/customers/a/image.jpg', false],
            'missing folder excluded' => [['generationFolderScope' => 'selected', 'generationFolders' => ['1:/missing/']], '/customers/a/image.jpg', false],
            'nested file excluded' => [['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/'], 'generationFoldersRecursive' => '0'], '/customers/a/nested/image.jpg', false],
            'corrupt scope excluded' => [['generationFolderScope' => null], '/customers/a/image.jpg', false],
            'foreign storage excluded' => [['generationFolderScope' => 'selected', 'generationFolders' => ['2:/customers/a/']], '/customers/a/image.jpg', false],
        ];
        foreach (['single', 'bulk-batch', 'filelist-uids', 'filelist-folder', 'upload', 'history', 'filename'] as $entry) {
            foreach ($policies as $name => $case) {
                yield $entry . ': ' . $name => [$entry, ...$case];
            }
        }
    }

    public function testTranslationsCannotBypassFolderPolicy(): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => []]);
        $this->expectProcessing($f, false);
        $source = new SiteLanguageTarget(0, 'en-US', 'en');
        $target = new SiteLanguageTarget(1, 'de-DE', 'de');
        $f->translations->translate($f->file, 10, 'Existing ALT', 'Title', 'Description', new SiteLanguageSelection($source, [$target]), 'manual', 'example.test', true);
        self::assertSame('', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM tx_alttextgenerator_history'));
    }

    public function testSharedRequestFactoryRejectsBeforeReadingImageBytes(): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => []]);
        $this->expectProcessing($f, false);
        $this->expectExceptionMessage(FolderRestrictionService::EXCLUDED_MESSAGE);
        $f->factory->buildFromFile($f->file, $f->configuration->get(), 'example.test');
    }

    public function testFolderEligibilityUsesCurrentFileLocationWhenRetryingOldHistory(): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/']], '/customers/b/image.jpg');
        $this->expectProcessing($f, false);
        $this->runEntry('history', $f, false);
        self::assertSame(1, (int)$this->db->fetchOne('SELECT COUNT(*) FROM tx_alttextgenerator_history'));
    }

    public function testSavedRestrictionTakesEffectOnNextBatchRequest(): void
    {
        $f = $this->fixture();
        $f->http->expects(self::once())->method('request')->willReturn(new JsonResponse(['alt_text' => 'Generated ALT']));
        $f->file->expects(self::exactly(2))->method('getContents')->willReturn('fixture-bytes');
        $f->bulk->processBatch($f->configuration->get(), 'example.test', 'jpg', 'en', overwriteExisting: true, backendUser: $f->user);
        $f->configuration->set(array_replace($f->configuration->get(), ['generationFolderScope' => 'selected', 'generationFolders' => []]));
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest())->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $second = $f->bulk->processBatch($f->configuration->get(), 'example.test', 'jpg', 'en', overwriteExisting: true, backendUser: $f->user);
        self::assertSame(0, $second->completed);
        self::assertSame(0, $second->remaining);
        self::assertSame('Generated ALT', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
    }

    #[DataProvider('deniedPermissions')]
    public function testAllowedFolderDoesNotGrantMissingTypo3Permissions(string $entry, string $denied): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/']], admin: false, denied: $denied);
        $this->expectProcessing($f, false);
        $this->runEntry($entry, $f, false);
        self::assertSame('', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
    }

    public static function deniedPermissions(): iterable
    {
        foreach (['single', 'bulk-batch', 'filelist-uids', 'filelist-folder', 'upload', 'history', 'filename'] as $entry) {
            yield $entry . ': read denied' => [$entry, 'read'];
        }
        yield 'filename: rename denied' => ['filename', 'rename'];
        yield 'single: metadata denied' => ['single', 'editMeta'];
    }


    #[DataProvider('entryNames')]
    public function testAuthorizedEditorsCanStillProcessAnAllowedFile(string $entry): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/']], admin: false);
        $this->expectProcessing($f, true);
        $this->runEntry($entry, $f, true);
        self::assertSame($entry === 'filename' ? '' : 'Generated ALT', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
    }

    public static function entryNames(): iterable
    {
        foreach (['single', 'bulk-batch', 'filelist-uids', 'filelist-folder', 'upload', 'history', 'filename'] as $entry) {
            yield $entry => [$entry];
        }
    }

    public function testCraftedFileListAjaxCannotBypassEmptyScope(): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => []]);
        $this->expectProcessing($f, false);
        $sync = new PluginDataSyncService($f->api, $f->configuration, $f->scanner, $f->history, $f->errors, new PluginDataSyncPayloadBuilder(), $f->logger);
        $controller = new BulkGenerationAjaxController($f->bulk, $f->configuration, new KeywordValidationService(), new PermissionsService(), $f->languages, $sync);
        $request = $GLOBALS['TYPO3_REQUEST']->withParsedBody(['fileUids' => [5], 'folderIdentifiers' => ['1:/customers/a/']]);
        $resolution = json_decode((string)$controller->resolveSelectionAction($request)->getBody(), true);
        self::assertTrue($resolution['success']);
        self::assertSame([], $resolution['fileUids']);
        self::assertSame(0, $resolution['total']);
        self::assertTrue($resolution['folderRestrictionsActive']);
        $result = json_decode((string)$controller->processSelectionAction($request)->getBody(), true);
        self::assertTrue($result['success']);
        self::assertSame(0, $result['result']['completed']);
        self::assertSame([], $result['result']['items']);
        self::assertSame('', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
    }

    public function testMovingAFileAfterDiscoveryCannotUseItsPreselectedBulkItem(): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/']]);
        // SQL discovery still has the allowed identifier; the resolved FAL file is now outside it.
        $f->state->identifier = '/customers/b/image.jpg';
        $this->expectProcessing($f, false);
        $result = $f->bulk->processFileUids([5], $f->configuration->get(), 'example.test', 'en', backendUser: $f->user);
        self::assertSame(0, $result->completed);
        self::assertSame(1, $result->failed);
        self::assertSame(FolderRestrictionService::EXCLUDED_MESSAGE, $result->items[0]->message);
        self::assertSame('', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
    }

    #[DataProvider('renameOnlyUploadScopes')]
    public function testUploadRenameOnlyAlsoHonorsScope(bool $allowed): void
    {
        $f = $this->fixture(['autoGenerateOnUpload' => '0', 'autoRenameOnUpload' => '1', 'generationFolderScope' => 'selected', 'generationFolders' => $allowed ? ['1:/customers/a/'] : []]);
        $this->expectProcessing($f, $allowed);
        if ($allowed) { $f->repository->expects(self::never())->method('update'); }
        $this->runEntry('upload', $f, $allowed);
        self::assertSame($allowed ? 'generated-image.jpg' : 'image.jpg', $f->state->name);
        self::assertSame('', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
    }

    public static function renameOnlyUploadScopes(): iterable
    {
        yield 'allowed' => [true];
        yield 'excluded' => [false];
    }

    public function testFrontendUploadIsStillBlockedEvenInsideAnAllowedFolder(): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customers/a/']]);
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest())->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE);
        $this->expectProcessing($f, false);
        $this->runEntry('upload', $f, false);
        self::assertSame('image.jpg', $f->state->name);
        self::assertSame(0, (int)$this->db->fetchOne('SELECT COUNT(*) FROM tx_alttextgenerator_history'));
    }

    public function testMixedBulkSelectionOnlyProcessesFilesInsideBothMountAndPolicy(): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customer-a/']], '/customer-a/products/image-02.jpg', admin: false, nativeMounts: true);
        $paths = [6 => '/customer-a/products/subfolder/image-03.jpg', 7 => '/customer-a/image-01.jpg', 8 => '/customer-a/banners/image-04.jpg', 9 => '/customer-ab/image-05.jpg', 10 => '/customer-b/image-06.jpg'];
        foreach ($paths as $uid => $path) {
            $this->db->executeStatement('INSERT INTO sys_file VALUES (?, 1, ?, ?, ?, 100, ?, ?, 0)', [$uid, $path, basename($path), 'image/jpeg', FileType::IMAGE->value, 'jpg']);
            $this->db->executeStatement('INSERT INTO sys_file_metadata (uid, file, sys_language_uid, l10n_parent, alternative, t3ver_wsid, t3ver_oid) VALUES (?, ?, 0, 0, ?, 0, 0)', [$uid + 10, $uid, '']);
            $file = $this->createMock(File::class);
            $file->method('getUid')->willReturn($uid);
            $file->method('getStorage')->willReturn($f->storage);
            $file->method('getIdentifier')->willReturn($path);
            $file->method('getName')->willReturn(basename($path));
            $file->method('getExtension')->willReturn('jpg');
            $file->method('getType')->willReturn(FileType::IMAGE->value);
            $file->method('getMimeType')->willReturn('image/jpeg');
            $file->method('getPublicUrl')->willReturn('https://example.test/' . basename($path));
            $file->method('isMissing')->willReturn(false);
            $aspect = $this->createStub(MetaDataAspect::class);
            $aspect->method('offsetGet')->willReturn('');
            $file->method('getMetaData')->willReturn($aspect);
            $file->expects($uid === 6 ? self::atLeastOnce() : self::never())->method('getContents')->willReturn('fixture-bytes');
            $file->expects(self::never())->method('rename');
            $f->state->files[$uid] = $file;
        }
        $f->file->method('getContents')->willReturn('fixture-bytes');
        $requests = 0;
        $f->http->expects(self::exactly(2))->method('request')->willReturnCallback(static function () use (&$requests): JsonResponse {
            ++$requests;
            return new JsonResponse(['alt_text' => 'Generated ALT']);
        });
        self::assertSame(2, $f->bulk->previewEligibleCount('jpg', backendUser: $f->user));
        $result = $f->bulk->processFileUids([5, 6, 7, 8, 9, 10], $f->configuration->get(), 'example.test', 'en', backendUser: $f->user);
        self::assertSame(2, $result->completed);
        self::assertSame(2, $requests);
        foreach ([5, 6, 7, 8, 9, 10] as $uid) {
            self::assertSame($uid <= 6 ? 'Generated ALT' : '', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE file = ?', [$uid]));
        }
        if ($output = getenv('AUTOALT_REGRESSION_RESULTS')) {
            file_put_contents($output, json_encode(['id' => 'TC10', 'role' => 'editor', 'entry' => 'mixed-six-file-bulk', 'expected' => 'only images 02 and 03 processed', 'actual' => 'only images 02 and 03 processed', 'requests' => $requests, 'excluded_requests' => 0, 'status' => 'PASS']) . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    #[DataProvider('nativePermissionDenials')]
    public function testNativeEditorPermissionsRemainRequired(string $entry, bool $readOnly, bool $renameAllowed): void
    {
        $f = $this->fixture(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customer-a/']], '/customer-a/products/image-02.jpg', admin: false, nativeMounts: true);
        if ($readOnly) {
            (new \ReflectionProperty(ResourceStorage::class, 'fileMounts'))->setValue($f->storage, [
                ['folder' => new Folder($f->storage, '/customer-a/products/', 'products'), 'read_only' => true],
            ]);
        }
        $f->storage->setUserPermissions(['readFile' => true, 'readFolder' => true, 'renameFile' => $renameAllowed]);
        $this->expectProcessing($f, false);
        $this->runEntry($entry, $f, false);
        self::assertSame('', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
        self::assertTrue($f->storage->getEvaluatePermissions());
    }

    public static function nativePermissionDenials(): iterable
    {
        yield 'read-only mount cannot edit metadata' => ['single', true, true];
        yield 'native rename permission denied before paid request' => ['filename', false, false];
    }

    #[DataProvider('editorMountCases')]
    public function testEditorMountRegressionMatrix(string $id, string $entry, string $path, array $settings, bool $allowed, bool $admin): void
    {
        $f = $this->fixture($settings, $path, admin: $admin, nativeMounts: true);
        // Core itself must reject the selected parent for the subfolder editor.
        if (!$admin) {
            try {
                $f->resources->getFolderObjectFromCombinedIdentifier('1:/customer-a/');
                self::fail('Parent folder must remain outside the editor file mounts.');
            } catch (\TYPO3\CMS\Core\Resource\Exception\InsufficientFolderAccessPermissionsException) {
            }
        }
        $nativeAllowed = $admin || str_starts_with($path, '/customer-a/products/') || str_starts_with($path, '/customer-b/');
        $policyAllowed = $id === 'TC09' || (!in_array($id, ['TC07', 'TC08'], true) && str_starts_with($path, '/customer-a/'));
        self::assertSame($nativeAllowed, $f->access->canGenerateForFile($f->user, $f->file));
        self::assertSame($policyAllowed, $f->policy->isAllowed($f->file));
        $ledger = (object)['requests' => 0, 'credits' => 100];
        $f->http->expects($allowed ? self::once() : self::never())->method('request')
            ->willReturnCallback(static function () use ($ledger): JsonResponse {
                ++$ledger->requests;
                --$ledger->credits;
                return new JsonResponse(['alt_text' => 'Generated ALT', 'filename' => 'generated-image.jpg']);
            });
        $f->file->expects($allowed ? self::atLeastOnce() : self::never())->method('getContents')->willReturn('fixture-bytes');
        $before = $this->db->fetchAllAssociative('SELECT * FROM sys_file_metadata');
        if (!$allowed) {
            $f->repository->expects(self::never())->method('update');
            $f->file->expects(self::never())->method('rename');
        }
        $this->runEntry($entry, $f, $allowed);
        self::assertSame($allowed ? 1 : 0, $ledger->requests);
        self::assertSame($allowed ? 99 : 100, $ledger->credits);
        if (!$allowed) {
            self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM sys_file_metadata'));
            self::assertSame('image.jpg', $f->state->name);
        } elseif ($entry !== 'filename') {
            self::assertSame('Generated ALT', $this->db->fetchOne('SELECT alternative FROM sys_file_metadata WHERE uid = 10'));
        }
        self::assertSame(!$admin, $f->storage->getEvaluatePermissions());
        if ($output = getenv('AUTOALT_REGRESSION_RESULTS')) {
            file_put_contents($output, json_encode(['id' => $id, 'role' => $admin ? 'administrator' : 'editor', 'entry' => $entry, 'path' => $path, 'native_access' => $nativeAllowed, 'policy_access' => $policyAllowed, 'expected' => $allowed ? 'allowed' : 'blocked', 'actual' => $allowed ? 'allowed' : 'blocked', 'requests' => $ledger->requests, 'mock_credits_used' => 100 - $ledger->credits, 'status' => 'PASS']) . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    public static function editorMountCases(): iterable
    {
        $selected = ['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customer-a/'], 'generationFoldersRecursive' => '1'];
        $paths = ['/customer-a/products/image-02.jpg', '/customer-a/products/subfolder/image-03.jpg', '/customer-a/image-01.jpg', '/customer-a/banners/image-04.jpg', '/customer-b/image-06.jpg', '/customer-ab/image-05.jpg'];
        foreach ([false, true] as $admin) {
            $role = $admin ? 'admin' : 'editor';
            foreach ($paths as $i => $path) {
                $allowed = $i < 2 || ($admin && $i < 4);
                yield $role . ' TC0' . ($i + 1) => ['TC0' . ($i + 1), 'single', $path, $selected, $allowed, $admin];
            }
            yield $role . ' TC07 nonrecursive' => ['TC07', 'single', $paths[0], array_replace($selected, ['generationFoldersRecursive' => '0']), false, $admin];
            foreach (['single', 'bulk-batch', 'filelist-uids', 'filelist-folder', 'upload', 'filename', 'history'] as $entry) {
                yield $role . ' TC08 empty ' . $entry => ['TC08', $entry, $paths[0], array_replace($selected, ['generationFolders' => []]), false, $admin];
            }
            foreach ($paths as $i => $path) {
                $accessible = $admin || in_array($i, [0, 1, 4], true);
                yield $role . ' TC09 all ' . $i => ['TC09', 'single', $path, ['generationFolderScope' => 'all'], $accessible, $admin];
                yield $role . ' TC10 bulk ' . $i => ['TC10', 'bulk-batch', $path, $selected, $i < 2 || ($admin && $i < 4), $admin];
                yield $role . ' TC13 filename ' . $i => ['TC13', 'filename', $path, $selected, $i < 2 || ($admin && $i < 4), $admin];
            }
            yield $role . ' TC11 upload allowed' => ['TC11', 'upload', $paths[0], $selected, true, $admin];
            yield $role . ' TC12 upload excluded' => ['TC12', 'upload', $paths[4], $selected, false, $admin];
            yield $role . ' TC14 history excluded' => ['TC14', 'history', $paths[4], $selected, false, $admin];
        }
    }

    private function expectProcessing(object $f, bool $allowed): void
    {
        $f->http->expects($allowed ? self::once() : self::never())->method('request')->willReturn(new JsonResponse(['alt_text' => 'Generated ALT', 'filename' => 'generated-image.jpg']));
        $f->file->expects($allowed ? self::atLeastOnce() : self::never())->method('getContents')->willReturn('fixture-bytes');
        if (!$allowed) {
            $f->file->expects(self::never())->method('rename');
            $f->repository->expects(self::never())->method('update');
        }
    }

    private function runEntry(string $entry, object $f, bool $allowed): void
    {
        $request = $GLOBALS['TYPO3_REQUEST'];
        if ($entry === 'single') {
            $controller = new SingleGenerateAjaxController($f->resources, $f->repository, $f->configuration, $f->api, $f->access, $f->factory, $f->writer, $f->resolver, $f->translations, $f->history, $f->errors, new PermissionsService(), $f->languages, $f->logger, $f->policy);
            $response = $controller->generateAction($request->withParsedBody(['fileUid' => 5]));
            self::assertSame($allowed ? 200 : 403, $response->getStatusCode());
            self::assertSame($allowed, json_decode((string)$response->getBody(), true)['success']);
        } elseif (in_array($entry, ['bulk-batch', 'filelist-uids', 'filelist-folder'], true)) {
            $config = $f->configuration->get();
            $result = match ($entry) {
                'bulk-batch' => $f->bulk->processBatch($config, 'example.test', 'jpg', 'en', backendUser: $f->user),
                'filelist-uids' => $f->bulk->processFileUids([5], $config, 'example.test', 'en', backendUser: $f->user),
                'filelist-folder' => $f->bulk->processSelection([], [$f->folder->getCombinedIdentifier()], $config, 'example.test', 'en', backendUser: $f->user),
            };
            self::assertSame($allowed ? 1 : 0, $result->completed, json_encode($result->items));
        } elseif ($entry === 'upload') {
            (new AutoGenerateOnUploadEventListener($f->configuration, $f->api, $f->repository, $f->history, $f->factory, $f->rename, $f->writer, $f->resolver, $f->translations, $f->errors, $f->logger, new PermissionsService(), $f->access, $f->policy))(new AfterFileAddedEvent($f->file, $f->folder));
        } elseif ($entry === 'history') {
            // Intentionally an allowed historical identifier even when the actual file has moved outside scope.
            $f->history->recordSuccess(5, 10, '/customers/a/image.jpg', 'image.jpg', 'manual', 'en', 'Previous ALT', 'example.test');
            $urls = $this->createStub(UriBuilder::class);
            $urls->method('buildUriFromRoute')->willReturnCallback(static fn(string $route, array $parameters = []): Uri => new Uri('/history?' . http_build_query($parameters)));
            $templates = (new \ReflectionClass(ModuleTemplateFactory::class))->newInstanceWithoutConstructor();
            $controller = new HistoryController($templates, $this->createStub(PageRenderer::class), $urls, $f->history, $f->resources, $f->configuration, $f->api, $f->access, $f->factory, $f->writer, $f->resolver, $f->translations, $f->errors, new PermissionsService(), $f->languages, $f->logger, $f->policy);
            $response = $controller->retryEntry($request->withParsedBody(['uid' => 1]));
            self::assertSame(303, $response->getStatusCode());
            if ($allowed) {
                self::assertStringContainsString('retried=1', $response->getHeaderLine('Location'));
            } elseif (!$f->policy->isAllowed($f->file)) {
                self::assertStringContainsString('folderExcluded=1', $response->getHeaderLine('Location'));
            }
        } elseif ($entry === 'filename') {
            $result = (new AiFilenameService($f->resources, $f->factory, $f->api, $f->rename, $f->configuration, $f->resolver, $f->access, $f->policy))->rename(5, 'example.test', $f->user);
            self::assertSame($allowed, $result->success, $result->message);
        }
    }

    private function fixture(array $settings = [], string $path = '/customers/a/image.jpg', bool $admin = true, string $denied = '', bool $nativeMounts = false): object
    {
        $state = (object)['name' => 'image.jpg', 'identifier' => $path];
        $this->db->executeStatement('INSERT INTO sys_file VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [5, 1, $path, 'image.jpg', 'image/jpeg', 100, FileType::IMAGE->value, 'jpg', 0]);
        // Keep storage/query behavior real while bypassing Core schema type inference for fixture writes.
        $adapter = $this->createMock(Connection::class);
        $adapter->method('createQueryBuilder')->willReturnCallback(fn() => $this->db->createQueryBuilder());
        $adapter->method('lastInsertId')->willReturnCallback(fn(): string => (string)$this->db->lastInsertId());
        $adapter->method('insert')->willReturnCallback(function (string $table, array $values): int {
            return $this->db->executeStatement('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')', array_values($values));
        });
        $adapter->method('update')->willReturnCallback(function (string $table, array $values, array $where): int {
            return $this->db->executeStatement('UPDATE ' . $table . ' SET ' . implode(', ', array_map(static fn(string $column): string => $column . ' = ?', array_keys($values))) . ' WHERE uid = ?', [...array_values($values), $where['uid']]);
        });
        $pool = $this->createStub(ConnectionPool::class);
        $pool->method('getConnectionForTable')->willReturn($adapter);
        $pool->method('getQueryBuilderForTable')->willReturnCallback(fn() => $this->db->createQueryBuilder());
        $legacy = $this->createStub(ExtensionConfiguration::class);
        $legacy->method('get')->willReturn([]);
        $configuration = new ConfigurationService($legacy, $pool);
        $this->db->executeStatement('INSERT INTO tx_alttextgenerator_configuration VALUES (1, 0, ?, 0, 0)', [json_encode($settings + ['apiKey' => 'fixture-key', 'generateTitle' => '0', 'generateDescription' => '0', 'autoRenameOnUpload' => '1'])]);
        $user = $this->createMock(BackendUserAuthentication::class);
        $user->user = ['uid' => 7];
        $user->workspace = 0;
        $user->method('isAdmin')->willReturn($admin);
        $user->method('check')->willReturn(true);
        $user->method('checkLanguageAccess')->willReturn(true);
        $GLOBALS['BE_USER'] = $user;
        if ($nativeMounts) {
            $storage = $this->mountedStorage($admin);
        } else {
            $storage = $this->createMock(ResourceStorage::class);
            $storage->method('getUid')->willReturn(1);
            $storage->method('isOnline')->willReturn(true);
            $storage->method('isWritable')->willReturn(true);
            $storage->method('hasFolder')->willReturn(true);
            $storage->method('usesCaseSensitiveIdentifiers')->willReturn(true);
            $storage->method('checkFileActionPermission')->willReturnCallback(static fn(string $action): bool => $action !== $denied);
            $storage->method('checkFolderActionPermission')->willReturn($denied !== 'read');
        }
        $file = $this->createMock(File::class);
        $file->method('getUid')->willReturn(5);
        $file->method('getStorage')->willReturn($storage);
        $file->method('getName')->willReturnCallback(static fn(): string => $state->name);
        $file->method('getIdentifier')->willReturnCallback(static fn(): string => $state->identifier);
        $file->method('getType')->willReturn(FileType::IMAGE->value);
        $file->method('getExtension')->willReturn('jpg');
        $file->method('getMimeType')->willReturn('image/jpeg');
        $file->method('isMissing')->willReturn(false);
        $file->method('getPublicUrl')->willReturn('https://example.test/image.jpg');
        $aspect = $this->createStub(MetaDataAspect::class);
        $aspect->method('offsetGet')->willReturn('');
        $file->method('getMetaData')->willReturn($aspect);
        $file->method('rename')->willReturnCallback(static function (string $name) use ($state, $file): File { $state->name = $name; $state->identifier = dirname($state->identifier) . '/' . $name; return $file; });
        $resources = $this->createMock(ResourceFactory::class);
        $folderCache = [];
        $nativeLookupReady = false;
        $storageRepository = $this->createStub(\TYPO3\CMS\Core\Resource\StorageRepository::class);
        $storageRepository->method('getStorageObject')->willReturnCallback(function (int $uid) use ($storage): ResourceStorage {
            if ($uid === 1) { return $storage; }
            $other = $this->createStub(ResourceStorage::class);
            $other->method('getUid')->willReturn($uid);
            $other->method('isOnline')->willReturn(true);
            return $other;
        });
        $resources->method('getFolderObjectFromCombinedIdentifier')->willReturnCallback(function (string $identifier) use ($storage, $file, &$folderCache, $nativeMounts, &$nativeLookupReady): Folder {
            if ($nativeMounts && $nativeLookupReady) {
                $storage->getFolder(explode(':', $identifier, 2)[1]);
            }
            if ($identifier === '1:/missing/') { throw new \RuntimeException('Missing folder'); }
            if (!isset($folderCache[$identifier])) {
                [$uid, $path] = explode(':', $identifier, 2);
                $folderStorage = $storage;
                if ((int)$uid !== 1) { $folderStorage = $this->createStub(ResourceStorage::class); $folderStorage->method('getUid')->willReturn((int)$uid); $folderStorage->method('isOnline')->willReturn(true); $folderStorage->method('hasFolder')->willReturn(true); }
                $folder = $this->createMock(Folder::class);
                $folder->method('getCombinedIdentifier')->willReturn($identifier);
                $folder->method('getIdentifier')->willReturn($path);
                $folder->method('getStorage')->willReturn($folderStorage);
                $folder->method('getFiles')->willReturn([$file]);
                $folder->method('getSubfolders')->willReturn([]);
                $folderCache[$identifier] = $folder;
            }
            return $folderCache[$identifier];
        });
        $folder = $resources->getFolderObjectFromCombinedIdentifier('1:' . dirname($path) . '/');
        $nativeLookupReady = true;
        $file->method('getParentFolder')->willReturn($folder);
        $state->files = [5 => $file];
        $resources->method('getFileObject')->willReturnCallback(static fn(int $uid): File => $state->files[$uid] ?? throw new \RuntimeException('Missing file'));
        $access = new FileAccessService($resources);
        $policy = new FolderRestrictionService($configuration, $resources, $storageRepository);
        $factory = new FileGenerateRequestFactory($policy);
        $logger = new NullLogger();
        $errors = new ErrorLogService($pool);
        $history = new HistoryService($pool, $access, $policy);
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturnCallback(fn(int $fileUid): array => $this->db->fetchAssociative('SELECT * FROM sys_file_metadata WHERE file = ?', [$fileUid]) ?: []);
        $repository->method('update')->willReturnCallback(function (int $fileUid, array $values, array $metadata): array {
            foreach ($values as $column => $value) { $this->db->executeStatement('UPDATE sys_file_metadata SET ' . $column . ' = ? WHERE file = ?', [$value, $fileUid]); }
            return array_replace($metadata, $values);
        });
        $writer = new MetadataWriterService($pool, $repository, new MetadataPermissionService($access));
        $http = $this->createMock(RequestFactory::class);
        $api = new AutoAltApiService($http, $configuration, $errors, $logger);
        $finder = $this->createStub(SiteFinder::class);
        $finder->method('getAllSites')->willReturn([]);
        $resolver = new SiteLanguageResolver($finder, $pool, $logger);
        $translations = new AltTextTranslationService($api, $writer, $history, $errors, $logger, $policy);
        $lock = $this->createStub(LockingStrategyInterface::class);
        $lock->method('acquire')->willReturn(true);
        $locks = $this->createStub(LockFactory::class);
        $locks->method('createLocker')->willReturn($lock);
        $rename = new FileRenameService($resources, new FilenameNormalizationService(), new RenameHistoryRepository($pool), $factory, $locks, $logger);
        $scanner = new ImageScannerService($pool, $resources, $factory, $access, $policy);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        $bulk = new BulkGenerationService($scanner, $api, $factory, $writer, $resolver, $translations, $access, $resources, $history, new BulkCompletionNotifierService($mailer, $errors, $logger), $errors, $logger, $policy);
        $language = $this->createStub(LanguageService::class);
        $language->method('sL')->willReturnCallback(static fn(string $key): string => $key);
        $languages = $this->createStub(LanguageServiceFactory::class);
        $languages->method('createFromUserPreferences')->willReturn($language);
        return (object)compact('state', 'configuration', 'user', 'storage', 'file', 'folder', 'resources', 'access', 'policy', 'factory', 'logger', 'errors', 'history', 'repository', 'writer', 'http', 'api', 'resolver', 'translations', 'rename', 'scanner', 'bulk', 'languages');
    }
}
