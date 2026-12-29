<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Unit\Security;

use AutoAltAi\AltTextGenerator\Tests\Support\FolderPolicyFixture;
use AutoAltAi\AltTextGenerator\EventListener\AutoGenerateOnUploadEventListener;
use AutoAltAi\AltTextGenerator\Service\AiFilenameService;
use AutoAltAi\AltTextGenerator\Service\AltTextTranslationService;
use AutoAltAi\AltTextGenerator\Service\AutoAltApiService;
use AutoAltAi\AltTextGenerator\Service\ConfigurationService;
use AutoAltAi\AltTextGenerator\Service\ErrorLogService;
use AutoAltAi\AltTextGenerator\Service\FileAccessService;
use AutoAltAi\AltTextGenerator\Service\FileGenerateRequestFactory;
use AutoAltAi\AltTextGenerator\Service\FilenameNormalizationService;
use AutoAltAi\AltTextGenerator\Service\FileRenameService;
use AutoAltAi\AltTextGenerator\Service\HistoryService;
use AutoAltAi\AltTextGenerator\Service\MetadataWriterService;
use AutoAltAi\AltTextGenerator\Service\PermissionsService;
use AutoAltAi\AltTextGenerator\Service\RenameHistoryRepository;
use AutoAltAi\AltTextGenerator\Service\SiteLanguageResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\Resource\Event\AfterFileAddedEvent;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\FileType;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\Index\MetaDataRepository;
use TYPO3\CMS\Core\Resource\MetaDataAspect;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

/** Real extension services and TYPO3 requests; HTTP, FAL and database adapters are mocked. */
final class UploadAndRenameSecurityTest extends TestCase
{
    use FolderPolicyFixture;

    private array $savedGlobals;

    protected function setUp(): void
    {
        foreach (['BE_USER', 'TYPO3_REQUEST', 'TCA'] as $key) {
            $this->savedGlobals[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
            unset($GLOBALS[$key]);
        }
        $GLOBALS['TCA']['sys_file_metadata'] = ['columns' => ['alternative' => [], 'title' => ['exclude' => true], 'description' => []]];
        $root = dirname(__DIR__, 3);
        Environment::initialize(new ApplicationContext('Testing'), true, true, $root, $root, sys_get_temp_dir(), $root . '/config', $root . '/index.php', PHP_OS);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedGlobals as $key => [$existed, $value]) {
            unset($GLOBALS[$key]);
            if ($existed) {
                $GLOBALS[$key] = $value;
            }
        }
    }

    public static function deniedUploadContexts(): iterable
    {
        foreach ([
            'frontend-anonymous', 'frontend-with-backend-user', 'missing-request', 'invalid-request',
            'missing-application-type', 'invalid-application-type', 'missing-user', 'invalid-user',
            'unauthenticated-user', 'generation-denied', 'metadata-table-denied', 'read-denied', 'metadata-file-denied',
            'cli-admin',
        ] as $scenario) {
            yield $scenario => [$scenario];
        }
    }

    #[DataProvider('deniedUploadContexts')]
    public function testDisallowedUploadHasNoApiCallFileReadRenameOrMetadataWrite(string $scenario): void
    {
        $f = $this->fixture(
            single: $scenario !== 'generation-denied',
            table: $scenario !== 'metadata-table-denied',
            read: $scenario !== 'read-denied',
            edit: $scenario !== 'metadata-file-denied',
        );
        switch ($scenario) {
            case 'frontend-anonymous':
                unset($GLOBALS['BE_USER']);
                // Intentional fall-through: a backend login must not authorize a frontend upload either.
            case 'frontend-with-backend-user':
                $GLOBALS['TYPO3_REQUEST'] = $this->request(SystemEnvironmentBuilder::REQUESTTYPE_FE);
                break;
            case 'missing-request':
                unset($GLOBALS['TYPO3_REQUEST']);
                break;
            case 'invalid-request':
                $GLOBALS['TYPO3_REQUEST'] = new \stdClass();
                break;
            case 'missing-application-type':
                $GLOBALS['TYPO3_REQUEST'] = new ServerRequest('https://example.test/');
                break;
            case 'invalid-application-type':
                $GLOBALS['TYPO3_REQUEST'] = $this->request(0);
                break;
            case 'missing-user':
                unset($GLOBALS['BE_USER']);
                break;
            case 'invalid-user':
                $GLOBALS['BE_USER'] = new \stdClass();
                break;
            case 'unauthenticated-user':
                $f->user->user = [];
                break;
            case 'cli-admin':
                // A CLI import or scheduler job: authenticated _cli_ admin, no HTTP request.
                $cli = $this->createMock(BackendUserAuthentication::class);
                $cli->user = ['uid' => 1, 'username' => '_cli_', 'admin' => 1];
                $cli->workspace = 0;
                $cli->method('isAdmin')->willReturn(true);
                $cli->method('check')->willReturn(true);
                $cli->method('checkLanguageAccess')->willReturn(true);
                $cli->method('getTSConfig')->willReturn([]);
                $GLOBALS['BE_USER'] = $cli;
                unset($GLOBALS['TYPO3_REQUEST']);
                break;
        }

        $f->http->expects(self::never())->method('request');
        $f->file->expects(self::never())->method('getContents');
        $f->file->expects(self::never())->method('rename');
        $f->metadata->expects(self::never())->method('findByFileUid');
        $f->metadata->expects(self::never())->method('update');
        $f->connection->expects(self::never())->method('insert');

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));
    }

    public function testAuthorizedBackendUploadStillGeneratesAndSavesMetadata(): void
    {
        $f = $this->fixture(['autoRenameOnUpload' => '0']);
        $this->expectApi($f, rename: false, metadata: true);
        $f->metadata->expects(self::once())->method('update')->with(42, [
            'alternative' => 'Generated ALT', 'title' => 'Generated title', 'description' => 'Generated description',
        ], self::anything());
        $f->connection->expects(self::once())->method('insert')->with('tx_alttextgenerator_history', self::callback(
            static fn(array $row): bool => $row['status'] === 'success' && $row['generated_alt_text'] === 'Generated ALT'
        ));
        $f->file->expects(self::never())->method('rename');

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));
    }

    public function testAuthorizedBackendUploadCanRequestOnlyAnAiFilename(): void
    {
        $f = $this->fixture(['autoGenerateOnUpload' => '0']);
        $this->expectApi($f, rename: true, metadata: false);
        $f->metadata->expects(self::never())->method('update');
        $f->connection->expects(self::once())->method('insert')->with(RenameHistoryRepository::TABLE, self::callback(
            static fn(array $row): bool => $row['backend_user_uid'] === 7 && $row['rename_method'] === 'auto' && $row['status'] === 'success'
        ));

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));

        self::assertSame('generated-image.jpg', $f->file->getName());
    }

    public function testAuthorizedBackendUploadCanGenerateMetadataAndRenameTogether(): void
    {
        $f = $this->fixture();
        $this->expectApi($f, rename: true, metadata: true);
        $f->metadata->expects(self::once())->method('update');
        $f->connection->expects(self::exactly(2))->method('insert')->with(
            self::callback(static fn(string $table): bool => in_array($table, [RenameHistoryRepository::TABLE, 'tx_alttextgenerator_history'], true)),
            self::callback(static fn(array $row): bool => $row['status'] === 'success'),
        );

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));

        self::assertSame('generated-image.jpg', $f->file->getName());
    }

    public function testRenameDenialDoesNotPreventSeparatelyAuthorizedMetadataGeneration(): void
    {
        $f = $this->fixture(rename: false);
        $this->expectApi($f, rename: false, metadata: true);
        $f->file->expects(self::never())->method('rename');
        $f->metadata->expects(self::once())->method('update');

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));
    }

    public function testRenameOnlyUploadWithNoRenamePermissionDoesNotCallApi(): void
    {
        $f = $this->fixture(['autoGenerateOnUpload' => '0'], rename: false);
        $f->http->expects(self::never())->method('request');
        $f->file->expects(self::never())->method('getContents');
        $f->file->expects(self::never())->method('rename');

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));
    }

    public function testUploadDoesNotSpendCreditsWhenGeneratedTitleIsReadOnly(): void
    {
        $f = $this->fixture();
        $GLOBALS['TCA']['sys_file_metadata']['columns']['title']['config']['readOnly'] = true;
        $f->http->expects(self::never())->method('request');
        $f->file->expects(self::never())->method('getContents');
        $f->file->expects(self::never())->method('rename');
        $f->metadata->expects(self::never())->method('update');

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));
    }

    public function testUploadDoesNotSpendCreditsFromANonLiveWorkspace(): void
    {
        $f = $this->fixture();
        $f->user->workspace = 1;
        $f->http->expects(self::never())->method('request');
        $f->file->expects(self::never())->method('getContents');
        $f->metadata->expects(self::never())->method('update');

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));
    }

    public static function disabledUploadConfigurations(): iterable
    {
        yield 'extension disabled' => [['enabled' => '0']];
        yield 'both upload features disabled' => [['autoGenerateOnUpload' => '0', 'autoRenameOnUpload' => '0']];
        yield 'API key absent' => [['apiKey' => '']];
        yield 'extension excluded' => [['allowedImageExtensions' => 'png']];
    }

    #[DataProvider('disabledUploadConfigurations')]
    public function testExistingConfigurationControlsStillPreventUploadProcessing(array $settings): void
    {
        $f = $this->fixture($settings);
        $f->http->expects(self::never())->method('request');
        $f->file->expects(self::never())->method('getContents');
        $f->file->expects(self::never())->method('rename');
        $f->metadata->expects(self::never())->method('update');

        ($f->listener)(new AfterFileAddedEvent($f->file, $f->folder));
    }

    public static function deniedRenamePermissions(): iterable
    {
        yield 'no read permission' => [false, true];
        yield 'no rename permission' => [true, false];
    }

    #[DataProvider('deniedRenamePermissions')]
    public function testAiRenameChecksPermissionsBeforeReadingImageOrCallingApi(bool $read, bool $rename): void
    {
        $f = $this->fixture(read: $read, rename: $rename);
        $f->http->expects(self::never())->method('request');
        $f->file->expects(self::never())->method('getContents');
        $f->file->expects(self::never())->method('getMetaData');
        $f->file->expects(self::never())->method('rename');

        $result = $f->aiRename->rename(42, 'example.test', $f->user);

        self::assertFalse($result->success);
    }

    public function testAuthorizedAiRenameStillCallsApiAndRenames(): void
    {
        $f = $this->fixture();
        $this->expectApi($f, rename: true, metadata: false);
        $f->connection->expects(self::once())->method('insert')->with(RenameHistoryRepository::TABLE, self::callback(
            static fn(array $row): bool => $row['backend_user_uid'] === 7 && $row['rename_method'] === 'ai' && $row['status'] === 'success'
        ));

        $result = $f->aiRename->rename(42, 'example.test', $f->user);

        self::assertTrue($result->success, $result->message);
        self::assertSame('generated-image.jpg', $f->file->getName());
    }

    public function testUploadRenameRejectsMissingBackendUserEvenWhenCalledDirectly(): void
    {
        $f = $this->fixture();
        $f->file->expects(self::never())->method('rename');
        $f->connection->expects(self::never())->method('insert');

        $result = $f->rename->renameAfterUpload($f->file, 'generated-image.jpg');

        self::assertFalse($result->success);
    }

    public function testAiRenameRejectsUnauthenticatedBackendUser(): void
    {
        $f = $this->fixture();
        $f->user->user = [];
        $f->http->expects(self::never())->method('request');
        $f->file->expects(self::never())->method('rename');

        self::assertFalse($f->aiRename->rename(42, 'example.test', $f->user)->success);
    }

    public function testDirectRenameAlsoRequiresReadPermission(): void
    {
        $f = $this->fixture(read: false);
        $f->file->expects(self::never())->method('rename');
        $f->connection->expects(self::never())->method('insert');

        self::assertFalse($f->rename->rename(42, 'generated-image.jpg', 'manual', $f->user)->success);
    }

    #[DataProvider('deniedRenamePermissions')]
    public function testRenameRechecksPermissionsAfterApiResponse(bool $read, bool $rename): void
    {
        $f = $this->fixture();
        $f->http->expects(self::once())->method('request')->willReturnCallback(static function () use ($f, $read, $rename): JsonResponse {
            // Model permissions changing while the external request is in flight.
            $f->permissions->read = $read;
            $f->permissions->rename = $rename;
            return new JsonResponse(['filename' => 'generated-image.jpg']);
        });
        $f->file->expects(self::never())->method('rename');
        $f->connection->expects(self::never())->method('insert');

        self::assertFalse($f->aiRename->rename(42, 'example.test', $f->user)->success);
    }

    private function request(int $type): ServerRequest
    {
        return (new ServerRequest('https://example.test/typo3/'))->withAttribute('applicationType', $type);
    }

    private function expectApi(object $f, bool $rename, bool $metadata): void
    {
        $f->http->expects(self::once())->method('request')->with(
            self::stringEndsWith('/autoalt-generate-alt'),
            'POST',
            self::callback(static fn(array $options): bool => ($options['json']['autoaltai_rename_file'] ?? 'off') === ($rename ? 'on' : 'off')
                && ($options['json']['autoaltai_alt_text'] ?? 'on') === ($metadata ? 'on' : 'off')),
        )->willReturn(new JsonResponse([
            'alt_text' => 'Generated ALT', 'title' => 'Generated title', 'description' => 'Generated description',
            'filename' => 'generated-image.jpg',
        ]));
    }

    private function fixture(array $settings = [], bool $single = true, bool $table = true, bool $read = true, bool $edit = true, bool $rename = true): object
    {
        $user = $this->createMock(BackendUserAuthentication::class);
        $user->user = ['uid' => 7];
        $user->workspace = 0;
        $user->method('isAdmin')->willReturn(false);
        $user->method('check')->willReturn($table);
        $user->method('checkLanguageAccess')->willReturn(true);
        $user->method('getTSConfig')->willReturn(['tx_alttextgenerator.' => ['permissions.' => ['generateSingle' => $single ? '1' : '0']]]);
        $GLOBALS['BE_USER'] = $user;
        $GLOBALS['TYPO3_REQUEST'] = $this->request(SystemEnvironmentBuilder::REQUESTTYPE_BE);

        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn($settings + ['apiKey' => 'test-key', 'autoRenameOnUpload' => '1']);
        $configurationPool = $this->createMock(ConnectionPool::class);
        $configurationPool->method('getConnectionForTable')->willThrowException(new \RuntimeException('Use test configuration adapter'));
        $configuration = new ConfigurationService($extensionConfiguration, $configurationPool);
        $connection = $this->createMock(Connection::class);
        $connection->method('lastInsertId')->willReturn('1');
        $pool = $this->createMock(ConnectionPool::class);
        $pool->method('getConnectionForTable')->willReturn($connection);
        $logger = new NullLogger();
        $errorLog = new ErrorLogService($pool);
        $http = $this->createMock(RequestFactory::class);
        $api = new AutoAltApiService($http, $configuration, $errorLog, $logger);
        $storage = $this->createMock(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);
        $storage->method('isOnline')->willReturn(true);
        $storage->method('isWritable')->willReturn(true);
        $permissions = (object)['read' => $read, 'edit' => $edit, 'rename' => $rename];
        $storage->method('checkFileActionPermission')->willReturnCallback(static fn(string $action): bool => match ($action) {
            'read' => $permissions->read, 'editMeta' => $permissions->edit, 'rename' => $permissions->rename, default => false,
        });
        $folder = $this->createMock(Folder::class);
        $file = $this->createMock(File::class);
        $file->method('getUid')->willReturn(42);
        $file->method('getType')->willReturn(FileType::IMAGE->value);
        $file->method('getExtension')->willReturn('jpg');
        $file->method('getMimeType')->willReturn('image/jpeg');
        $file->method('getContents')->willReturn('test-image-bytes');
        $file->method('getStorage')->willReturn($storage);
        $file->method('getParentFolder')->willReturn($folder);
        $file->method('isMissing')->willReturn(false);
        $filename = 'original.jpg';
        $file->method('getName')->willReturnCallback(static function () use (&$filename): string { return $filename; });
        $file->method('getIdentifier')->willReturnCallback(static function () use (&$filename): string { return '/' . $filename; });
        $file->method('rename')->willReturnCallback(static function (string $name) use (&$filename, $file): File {
            $filename = $name;
            return $file;
        });
        $aspect = $this->createMock(MetaDataAspect::class);
        $aspect->method('offsetGet')->willReturn('');
        $file->method('getMetaData')->willReturn($aspect);
        $resourceFactory = $this->createMock(ResourceFactory::class);
        $resourceFactory->method('getFileObject')->willReturn($file);
        $metadata = $this->createMock(MetaDataRepository::class);
        $metadata->method('findByFileUid')->willReturn([]);
        $metadata->method('createMetaDataRecord')->willReturn(['uid' => 10, 'file' => 42]);
        $metadata->method('update')->willReturnCallback(static fn(int $uid, array $data): array => ['uid' => 10, 'file' => $uid] + $data);
        $access = new FileAccessService($resourceFactory);
        $writer = new MetadataWriterService($pool, $metadata, new \AutoAltAi\AltTextGenerator\Service\MetadataPermissionService($access));
        $history = new HistoryService($pool, $access, $this->folderPolicy());
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn(['test' => new Site('test', 1, [
            'base' => 'https://example.test/', 'languages' => [['languageId' => 0, 'locale' => 'en-US', 'title' => 'English']],
        ])]);
        $resolver = new SiteLanguageResolver($siteFinder, $pool, $logger);
        $factory = new FileGenerateRequestFactory($this->folderPolicy());
        $lock = $this->createMock(LockingStrategyInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lockFactory = $this->createMock(LockFactory::class);
        $lockFactory->method('createLocker')->willReturn($lock);
        $rename = new FileRenameService($resourceFactory, new FilenameNormalizationService(), new RenameHistoryRepository($pool), $factory, $lockFactory, $logger);
        $translations = new AltTextTranslationService($api, $writer, $history, $errorLog, $logger, $this->folderPolicy());
        $listener = new AutoGenerateOnUploadEventListener($configuration, $api, $metadata, $history, $factory, $rename, $writer, $resolver, $translations, $errorLog, $logger,
            new PermissionsService(), $access, $this->folderPolicy());
        $aiRename = new AiFilenameService($resourceFactory, $factory, $api, $rename, $configuration, $resolver, $access, $this->folderPolicy());

        return (object)compact('user', 'http', 'file', 'folder', 'storage', 'metadata', 'connection', 'listener', 'aiRename', 'rename', 'permissions');
    }
}
