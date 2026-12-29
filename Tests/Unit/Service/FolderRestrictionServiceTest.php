<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Unit\Service;

use AutoAltAi\AltTextGenerator\Service\FolderRestrictionService;
use AutoAltAi\AltTextGenerator\Tests\Support\FolderPolicyFixture;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;

#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class FolderRestrictionServiceTest extends TestCase
{
    use FolderPolicyFixture;
    use \AutoAltAi\AltTextGenerator\Tests\Support\NativeFileMountFixture;

    private mixed $previousRequest;

    protected function setUp(): void
    {
        $GLOBALS['TCA'] = [];
        $GLOBALS['TYPO3_CONF_VARS']['DB']['additionalQueryRestrictions'] = [];
        if (class_exists(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class)) {
            $schemas = $this->createStub(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class);
            $schemas->method('has')->willReturn(false);
            $container = new \Symfony\Component\DependencyInjection\Container();
            $container->set(\TYPO3\CMS\Core\Schema\TcaSchemaFactory::class, $schemas);
            \TYPO3\CMS\Core\Utility\GeneralUtility::setContainer($container);
        }
        $this->previousRequest = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest();
    }

    protected function tearDown(): void
    {
        if ($this->previousRequest === null) {
            unset($GLOBALS['TYPO3_REQUEST']);
        } else {
            $GLOBALS['TYPO3_REQUEST'] = $this->previousRequest;
        }
    }

    public function testSelectedParentPolicyDoesNotRequireEditorsToReadParent(): void
    {
        $storage = $this->mountedStorage();
        $resources = $this->createMock(ResourceFactory::class);
        $storageRepository = $this->createStub(\TYPO3\CMS\Core\Resource\StorageRepository::class);
        $storageRepository->method('getStorageObject')->willReturn($storage);
        $resources->method('getFolderObjectFromCombinedIdentifier')->willReturnCallback(
            static fn(string $identifier): Folder => $storage->getFolder(explode(':', $identifier, 2)[1]),
        );
        try {
            $resources->getFolderObjectFromCombinedIdentifier('1:/customer-a/');
            self::fail('The editor must not have access to the configured parent folder.');
        } catch (\TYPO3\CMS\Core\Resource\Exception\InsufficientFolderAccessPermissionsException) {
            // Real Core getFolder() reproduces the reported mount restriction.
        }
        $file = $this->createMock(File::class);
        $file->method('getStorage')->willReturn($storage);
        $file->method('getIdentifier')->willReturn('/customer-a/products/image-02.jpg');
        $service = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/customer-a/']], $resources, $storageRepository);
        self::assertTrue($service->isAllowed($file));
        self::assertTrue($storage->getEvaluatePermissions(), 'Policy evaluation must not disable native checks.');
    }

    public function testDefaultDoesNotResolveFoldersAndAllowsFiles(): void
    {
        $resources = $this->createMock(ResourceFactory::class);
        $resources->expects(self::never())->method('getFolderObjectFromCombinedIdentifier');
        $service = $this->folderPolicy([], $resources);
        self::assertFalse($service->isRestricted());
        self::assertTrue($service->isAllowed($this->createMock(File::class)));
    }

    public function testSelectedModeWithNoValidFoldersBlocksFiles(): void
    {
        $resources = $this->createMock(ResourceFactory::class);
        $resources->method('getFolderObjectFromCombinedIdentifier')->willThrowException(new \RuntimeException());
        foreach ([[], ['1:/deleted/'], ['../invalid'], [null]] as $folders) {
            $service = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => $folders], $resources);
            self::assertFalse($service->isAllowed($this->file(1, '/customer/image.jpg')));
        }
        foreach ([null, [], 'bogus', false] as $mode) {
            self::assertSame('selected', FolderRestrictionService::normalize(['generationFolderScope' => $mode])['generationFolderScope']);
        }
    }

    public function testRecursionStorageAndFolderBoundaries(): void
    {
        $service = $this->service(['1:/customer-a/', '2:/photos/']);
        self::assertTrue($service->isAllowed($this->file(1, '/customer-a/a.jpg')));
        self::assertTrue($service->isAllowed($this->file(1, '/customer-a/nested/a.jpg')));
        self::assertTrue($service->isAllowed($this->file(2, '/photos/a.jpg')));
        self::assertFalse($service->isAllowed($this->file(1, '/customer-ab/a.jpg')));
        self::assertFalse($service->isAllowed($this->file(2, '/customer-a/a.jpg')));
        self::assertFalse($service->isAllowed($this->file(1, '/Customer-a/a.jpg')));
    }

    public function testNonRecursiveScopeAndCaseInsensitiveStorage(): void
    {
        $service = $this->service(['1:/customer-a/'], false, false);
        self::assertTrue($service->isAllowed($this->file(1, '/CUSTOMER-A/a.jpg')));
        self::assertFalse($service->isAllowed($this->file(1, '/customer-a/nested/a.jpg')));
    }

    public function testRootSelectionAndAncestorTraversal(): void
    {
        $root = $this->service(['1:/'], false);
        self::assertTrue($root->isAllowed($this->file(1, '/a.jpg')));
        self::assertFalse($root->isAllowed($this->file(1, '/nested/a.jpg')));
        $service = $this->service(['1:/customers/a/'], false);
        self::assertTrue($service->mayTraverse($this->folder(1, '/')));
        self::assertTrue($service->mayTraverse($this->folder(1, '/customers/')));
        self::assertTrue($service->mayTraverse($this->folder(1, '/customers/a/')));
        self::assertFalse($service->mayTraverse($this->folder(1, '/customers/b/')));
        self::assertFalse($service->mayTraverse($this->folder(1, '/customers/a/nested/')));
    }

    public function testFolderResolutionIsReusedOnlyWithinTheRequest(): void
    {
        $resources = $this->createMock(ResourceFactory::class);
        $resources->expects(self::exactly(2))->method('getFolderObjectFromCombinedIdentifier')->willReturn($this->folder(1, '/a/'));
        $service = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/a/']], $resources);
        $index = 0;
        $file = $this->createMock(File::class);
        $file->method('getStorage')->willReturn($this->storage(1));
        $file->method('getIdentifier')->willReturnCallback(static function () use (&$index): string { return '/a/image-' . $index . '.jpg'; });
        for ($index = 0; $index < 20000; ++$index) {
            self::assertTrue($service->isAllowed($file));
        }
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest();
        self::assertTrue($service->isAllowed($this->file(1, '/a/image.jpg')));
    }

    public function testSqlAndFileMatchingAgreeForLiteralWildcardsUnicodeAndCase(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'wrapperClass' => Connection::class]);
        $connection->executeStatement('CREATE TABLE sys_file (uid INTEGER, storage INTEGER, identifier TEXT)');
        $paths = ['/ä_100%/one.jpg', '/ä_100%/nested/two.jpg', '/äX100q/three.jpg', '/Ä_100%/four.jpg', '/customer-ab/five.jpg'];
        foreach ($paths as $index => $path) {
            $connection->executeStatement('INSERT INTO sys_file VALUES (?, ?, ?)', [$index + 1, 1, $path]);
        }
        foreach ([[false, true], [true, true], [false, false], [true, false]] as [$recursive, $caseSensitive]) {
            $service = $this->service(['1:/ä_100%/'], $recursive, $caseSensitive);
            $query = $connection->createQueryBuilder();
            $query->select('f.uid')->from('sys_file', 'f')->orderBy('f.uid');
            $service->restrictQuery($query, 'f.storage', 'f.identifier');
            $expected = [];
            foreach ($paths as $index => $path) {
                if ($service->isAllowed($this->file(1, $path))) {
                    $expected[] = $index + 1;
                }
            }
            self::assertSame($caseSensitive ? ($recursive ? [1, 2] : [1]) : ($recursive ? [1, 2, 4] : [1, 4]), $expected);
            self::assertSame($expected, array_map('intval', $query->executeQuery()->fetchFirstColumn()));
        }
        $connection->close();
    }

    public function testSettingsRejectMalformedFolderValues(): void
    {
        $service = $this->service([]);
        $this->expectException(\InvalidArgumentException::class);
        $service->validateSelection([['unexpected' => 'value']]);
    }


    public function testUnavailableSelectionDoesNotInvalidateOtherAllowedFolders(): void
    {
        $resources = $this->createMock(ResourceFactory::class);
        $resources->method('getFolderObjectFromCombinedIdentifier')->willReturnCallback(function (string $identifier): Folder {
            return match ($identifier) {
                '1:/valid/' => $this->folder(1, '/valid/'),
                default => throw new \RuntimeException('Unavailable selection'),
            };
        });
        $service = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => ['2:/removed/', '1:/valid/']], $resources);
        self::assertTrue($service->isAllowed($this->file(1, '/valid/image.jpg')));
        self::assertFalse($service->isAllowed($this->file(1, '/removed/image.jpg')));
    }

    public function testOfflineStorageFailsClosedOnNextRequest(): void
    {
        $online = true;
        $storage = $this->createMock(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);
        $storage->method('isOnline')->willReturnCallback(static function () use (&$online): bool { return $online; });
        $storage->method('usesCaseSensitiveIdentifiers')->willReturn(true);
        $folder = $this->createStub(Folder::class);
        $folder->method('getStorage')->willReturn($storage);
        $folder->method('getIdentifier')->willReturn('/a/');
        $resources = $this->createMock(ResourceFactory::class);
        $resources->expects(self::exactly(2))->method('getFolderObjectFromCombinedIdentifier')->willReturn($folder);
        $service = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/a/']], $resources);
        self::assertTrue($service->isAllowed($this->file(1, '/a/image.jpg')));
        $online = false;
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest();
        self::assertFalse($service->isAllowed($this->file(1, '/a/image.jpg')));
    }

    public function testCompletedRequestIsNotRetainedByPolicyCache(): void
    {
        $service = $this->service(['1:/a/']);
        $reference = \WeakReference::create($GLOBALS['TYPO3_REQUEST']);
        self::assertTrue($service->isAllowed($this->file(1, '/a/image.jpg')));
        unset($GLOBALS['TYPO3_REQUEST']);
        gc_collect_cycles();
        self::assertNull($reference->get());
    }

    public function testContextsWithoutHttpRequestResolveAgainAndResetInvalidatesRequestPolicy(): void
    {
        $resources = $this->createMock(ResourceFactory::class);
        $resources->expects(self::exactly(4))->method('getFolderObjectFromCombinedIdentifier')->willReturn($this->folder(1, '/a/'));
        $service = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/a/']], $resources);
        unset($GLOBALS['TYPO3_REQUEST']);
        self::assertTrue($service->isAllowed($this->file(1, '/a/image.jpg')));
        self::assertTrue($service->isAllowed($this->file(1, '/a/image.jpg')));
        $GLOBALS['TYPO3_REQUEST'] = new ServerRequest();
        self::assertTrue($service->isAllowed($this->file(1, '/a/image.jpg')));
        $service->reset();
        self::assertTrue($service->isAllowed($this->file(1, '/a/image.jpg')));
    }

    public function testDuplicateAndOverlappingSelectionsDoNotBroadenFolderBoundary(): void
    {
        $configuration = FolderRestrictionService::normalize(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/a/', '1:/a/', '1:/a/nested/']]);
        self::assertSame(['1:/a/', '1:/a/nested/'], $configuration['generationFolders']);
        $service = $this->service($configuration['generationFolders']);
        self::assertTrue($service->isAllowed($this->file(1, '/a/nested/image.jpg')));
        self::assertFalse($service->isAllowed($this->file(1, '/ab/image.jpg')));
    }

    private function service(array $folders, bool $recursive = true, bool $caseSensitive = true): FolderRestrictionService
    {
        $resources = $this->createMock(ResourceFactory::class);
        $resources->method('getFolderObjectFromCombinedIdentifier')->willReturnCallback(function (string $identifier) use ($caseSensitive): Folder {
            [$storage, $path] = explode(':', $identifier, 2);
            return $this->folder((int)$storage, $path, $caseSensitive);
        });
        return $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => $folders, 'generationFoldersRecursive' => $recursive], $resources);
    }

    private function storage(int $uid, bool $caseSensitive = true): ResourceStorage
    {
        $storage = $this->createMock(ResourceStorage::class);
        $storage->method('getUid')->willReturn($uid);
        $storage->method('isOnline')->willReturn(true);
        $storage->method('hasFolder')->willReturn(true);
        $storage->method('usesCaseSensitiveIdentifiers')->willReturn($caseSensitive);
        return $storage;
    }

    private function file(int $storageUid, string $identifier): File
    {
        $file = $this->createMock(File::class);
        $file->method('getStorage')->willReturn($this->storage($storageUid));
        $file->method('getIdentifier')->willReturn($identifier);
        return $file;
    }

    private function folder(int $storageUid, string $identifier, bool $caseSensitive = true): Folder
    {
        $folder = $this->createMock(Folder::class);
        $folder->method('getStorage')->willReturn($this->storage($storageUid, $caseSensitive));
        $folder->method('getIdentifier')->willReturn($identifier);
        return $folder;
    }
}
