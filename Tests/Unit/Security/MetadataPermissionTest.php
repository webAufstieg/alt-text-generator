<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Unit\Security;

use AutoAltAi\AltTextGenerator\Exception\LiveWorkspaceRequiredException;
use AutoAltAi\AltTextGenerator\Service\FileAccessService;
use AutoAltAi\AltTextGenerator\Service\MetadataPermissionService;
use AutoAltAi\AltTextGenerator\Service\MetadataWriterService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Index\MetaDataRepository;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;

final class MetadataPermissionTest extends TestCase
{
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['BE_USER', 'TCA'] as $key) {
            $this->saved[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
        }
        $GLOBALS['TCA']['sys_file_metadata']['columns'] = ['alternative' => [], 'title' => ['exclude' => true], 'description' => []];
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => [$existed, $value]) {
            unset($GLOBALS[$key]);
            if ($existed) { $GLOBALS[$key] = $value; }
        }
    }

    public static function deniedContexts(): iterable
    {
        foreach (['no-user', 'no-login', 'workspace', 'table', 'language', 'file', 'excluded-title', 'readonly', 'unknown-field', 'missing-tca'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('deniedContexts')]
    public function testDeniedWritesNeverReachRepository(string $case): void
    {
        [$permissions, $user] = $this->fixture($case);
        if ($case === 'no-user') { unset($GLOBALS['BE_USER']); }
        if ($case === 'no-login') { $user->user = []; }
        if ($case === 'workspace') { $user->workspace = 1; }
        if ($case === 'readonly') { $GLOBALS['TCA']['sys_file_metadata']['columns']['title']['config']['readOnly'] = true; }
        if ($case === 'missing-tca') { unset($GLOBALS['TCA']['sys_file_metadata']['columns']['title']); }
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturn(['uid' => 10, 'file' => 42, 'sys_language_uid' => 1]);
        $repository->expects(self::never())->method('update');
        $repository->expects(self::never())->method('createMetaDataRecord');
        $writer = new MetadataWriterService($this->createMock(ConnectionPool::class), $repository, $permissions);
        $this->expectException(\RuntimeException::class);
        if ($case === 'unknown-field') {
            $permissions->assertCanWrite(42, 1, ['caption']);
        } else {
            $writer->updateSingleField(42, 0, 'title', 'New title');
        }
    }

    public function testWorkspaceEditorIsToldToSwitchToLiveAndNothingIsWritten(): void
    {
        [$permissions, $user] = $this->fixture();
        $user->workspace = 3;
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturn(['uid' => 10, 'file' => 42, 'sys_language_uid' => 0]);
        $repository->expects(self::never())->method('update');
        $repository->expects(self::never())->method('createMetaDataRecord');
        $writer = new MetadataWriterService($this->createMock(ConnectionPool::class), $repository, $permissions);
        $this->expectException(LiveWorkspaceRequiredException::class);
        $this->expectExceptionMessage('AutoAlt only works in the live workspace. Please switch to Live.');
        $writer->updateSingleField(42, 0, 'alternative', 'Must not be written');
    }

    public function testMissingLoginInAWorkspaceGetsTheGenericDenial(): void
    {
        [$permissions, $user] = $this->fixture();
        $user->user = [];
        $user->workspace = 3;
        try {
            $permissions->assertCanWrite(42, 0, ['alternative']);
            self::fail('Expected a denial.');
        } catch (\RuntimeException $exception) {
            self::assertNotInstanceOf(LiveWorkspaceRequiredException::class, $exception);
            self::assertSame('You do not have permission to generate alt text for this image.', $exception->getMessage());
        }
    }

    public function testAuthorizedTitleWriteAndClearingAltTextArePreserved(): void
    {
        [$permissions] = $this->fixture();
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturn(['uid' => 10, 'file' => 42, 'sys_language_uid' => 0]);
        $repository->expects(self::once())->method('update')->with(42, ['alternative' => '', 'title' => 'New title'], self::anything())->willReturn(['alternative' => '', 'title' => 'New title']);
        $writer = new MetadataWriterService($this->createMock(ConnectionPool::class), $repository, $permissions);
        self::assertSame(['alternative' => '', 'title' => 'New title'], $writer->applyFieldActions(42, 0, ['title' => 'New title'], ['alternative' => 'clear', 'title' => 'generate', 'description' => 'keep']));
    }

    public static function nonLiveRecords(): iterable
    {
        yield 'workspace record' => [['t3ver_wsid' => 2]];
        yield 'version record' => [['t3ver_oid' => 10]];
        yield 'wrong file' => [['file' => 99]];
    }

    #[DataProvider('nonLiveRecords')]
    public function testCannotUpdateWorkspaceVersionsOrMetadataForAnotherFile(array $overrides): void
    {
        [$permissions] = $this->fixture();
        $repository = $this->createMock(MetaDataRepository::class);
        $repository->method('findByFileUid')->willReturn(array_replace(['uid' => 10, 'file' => 42], $overrides));
        $repository->expects(self::never())->method('update');
        $writer = new MetadataWriterService($this->createMock(ConnectionPool::class), $repository, $permissions);
        $this->expectException(\RuntimeException::class);
        $writer->updateSingleField(42, 0, 'alternative', 'Must not be written');
    }

    private function fixture(string $case = ''): array
    {
        $user = $this->createMock(BackendUserAuthentication::class);
        $user->user = ['uid' => 7];
        $user->workspace = 0;
        $user->method('isAdmin')->willReturn(false);
        $user->method('checkLanguageAccess')->willReturn($case !== 'language');
        $user->method('check')->willReturnCallback(static fn(string $type): bool => !($type === 'tables_modify' && $case === 'table') && !($type === 'non_exclude_fields' && $case === 'excluded-title'));
        $GLOBALS['BE_USER'] = $user;
        $storage = $this->createMock(ResourceStorage::class);
        $storage->method('checkFileActionPermission')->willReturn($case !== 'file');
        $file = $this->createMock(File::class);
        $file->method('getStorage')->willReturn($storage);
        $factory = $this->createMock(ResourceFactory::class);
        $factory->method('getFileObject')->willReturn($file);
        return [new MetadataPermissionService(new FileAccessService($factory)), $user];
    }
}
