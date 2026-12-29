<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Unit\Security;

use AutoAltAi\AltTextGenerator\Tests\Support\FolderPolicyFixture;
use AutoAltAi\AltTextGenerator\Service\FileAccessService;
use AutoAltAi\AltTextGenerator\Service\FileGenerateRequestFactory;
use AutoAltAi\AltTextGenerator\Service\ImageScannerService;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\ResourceStorage;

final class FolderResolutionTest extends TestCase
{
    use FolderPolicyFixture;

    public function testLargeFolderIsReadInNonRecursivePagesAndStopsAtTheBudget(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getType')->willReturn(2);
        $uid = 0;
        $file->method('getUid')->willReturnCallback(static function () use (&$uid): int { return ++$uid; });
        $folder = $this->folder('1:/large');
        $folder->expects(self::exactly(20))->method('getFiles')->with(self::anything(), 250, Folder::FILTER_MODE_USE_OWN_AND_STORAGE_FILTERS, false)->willReturn(array_fill(0, 250, $file));
        $folder->expects(self::never())->method('getSubfolders');
        $result = $this->scanner($folder)->resolveImageUidsInFolders(['1:/large']);
        self::assertCount(5000, $result['fileUids']);
        self::assertTrue($result['truncated']);
    }

    public function testNonImagesAlsoConsumeTheTraversalBudget(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getType')->willReturn(1);
        $folder = $this->folder('1:/non-images');
        $folder->expects(self::exactly(20))->method('getFiles')->willReturn(array_fill(0, 250, $file));
        $result = $this->scanner($folder)->resolveImageUidsInFolders(['1:/non-images']);
        self::assertSame([], $result['fileUids']);
        self::assertTrue($result['truncated']);
    }

    public function testSelectedFilesAndFoldersShareOneBudget(): void
    {
        $file = $this->createMock(File::class);
        $file->method('getType')->willReturn(2);
        $file->method('getUid')->willReturn(6000);
        $folder = $this->folder('1:/small');
        $folder->expects(self::once())->method('getFiles')->with(0, 1, self::anything(), false)->willReturn([$file]);
        $result = $this->scanner($folder)->resolveImageUidsInFolders(['1:/small'], initialFileUids: range(1, 4999));
        self::assertCount(5000, $result['fileUids']);
        self::assertTrue($result['truncated']);
    }

    public function testDuplicateAndCyclicFoldersAreVisitedOnlyOnce(): void
    {
        $root = $this->folder('1:/root');
        $child = $this->folder('1:/root/child');
        $root->expects(self::once())->method('getFiles')->willReturn([]);
        $child->expects(self::once())->method('getFiles')->willReturn([]);
        $root->method('getSubfolders')->willReturn([$child]);
        $child->method('getSubfolders')->willReturn([$root]);
        self::assertSame(['fileUids' => [], 'truncated' => false], $this->scanner($root)->resolveImageUidsInFolders(['1:/root', '1:/root']));
    }


    #[\PHPUnit\Framework\Attributes\DataProvider('recursionModes')]
    public function testRestrictedTraversalReachesAllowedDescendantsAndPrunesOtherBranches(bool $recursive): void
    {
        $storage = $this->createStub(ResourceStorage::class);
        $storage->method('getUid')->willReturn(1);
        $storage->method('isOnline')->willReturn(true);
        $storage->method('hasFolder')->willReturn(true);
        $storage->method('usesCaseSensitiveIdentifiers')->willReturn(true);
        $folders = [];
        foreach (['/root/', '/root/a/', '/root/a/nested/', '/root/b/', '/root/ab/'] as $path) {
            $folder = $this->createMock(Folder::class);
            $folder->method('getStorage')->willReturn($storage);
            $folder->method('getIdentifier')->willReturn($path);
            $folder->method('getCombinedIdentifier')->willReturn('1:' . $path);
            $folders[$path] = $folder;
        }
        $files = [];
        foreach ([10 => '/root/a/one.jpg', 11 => '/root/a/nested/two.jpg', 12 => '/root/b/three.jpg'] as $uid => $path) {
            $file = $this->createStub(File::class);
            $file->method('getUid')->willReturn($uid);
            $file->method('getStorage')->willReturn($storage);
            $file->method('getIdentifier')->willReturn($path);
            $file->method('getType')->willReturn(2);
            $files[$uid] = $file;
        }
        $folders['/root/']->expects(self::once())->method('getFiles')->willReturn([]);
        $folders['/root/']->method('getSubfolders')->willReturn([$folders['/root/a/'], $folders['/root/b/'], $folders['/root/ab/']]);
        $folders['/root/a/']->expects(self::once())->method('getFiles')->willReturn([$files[10]]);
        $folders['/root/a/']->method('getSubfolders')->willReturn([$folders['/root/a/nested/']]);
        $folders['/root/a/nested/']->expects($recursive ? self::once() : self::never())->method('getFiles')->willReturn([$files[11]]);
        $folders['/root/a/nested/']->method('getSubfolders')->willReturn([]);
        foreach (['/root/b/', '/root/ab/'] as $path) {
            $folders[$path]->expects(self::never())->method('getFiles');
            $folders[$path]->expects(self::never())->method('getSubfolders');
        }
        $resources = $this->createMock(ResourceFactory::class);
        $resources->method('getFolderObjectFromCombinedIdentifier')->willReturnCallback(static fn(string $identifier): Folder => $folders[substr($identifier, 2)]);
        $resources->method('getFileObject')->willReturnCallback(static fn(int $uid): File => $files[$uid]);
        $policy = $this->folderPolicy(['generationFolderScope' => 'selected', 'generationFolders' => ['1:/root/a/'], 'generationFoldersRecursive' => $recursive], $resources);
        $scanner = new ImageScannerService($this->createStub(ConnectionPool::class), $resources, new FileGenerateRequestFactory($policy), new FileAccessService($resources), $policy);
        $result = $scanner->resolveImageUidsInFolders(['1:/root/', '1:/root/a/'], initialFileUids: [10, 12]);
        self::assertSame($recursive ? [10, 11] : [10], $result['fileUids']);
        self::assertFalse($result['truncated']);
    }

    public static function recursionModes(): iterable
    {
        yield 'recursive' => [true];
        yield 'immediate parent only' => [false];
    }

    private function folder(string $id): Folder
    {
        $folder = $this->createMock(Folder::class);
        $folder->method('getCombinedIdentifier')->willReturn($id);
        return $folder;
    }

    private function scanner(Folder $folder): ImageScannerService
    {
        $factory = $this->createMock(ResourceFactory::class);
        $factory->method('getFolderObjectFromCombinedIdentifier')->willReturn($folder);
        return new ImageScannerService($this->createMock(ConnectionPool::class), $factory, new FileGenerateRequestFactory($this->folderPolicy()), new FileAccessService($factory), $this->folderPolicy());
    }
}
