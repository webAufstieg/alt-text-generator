<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Unit\Security;

use AutoAltAi\AltTextGenerator\Service\FileAccessService;
use AutoAltAi\AltTextGenerator\Service\FileGenerateRequestFactory;
use AutoAltAi\AltTextGenerator\Service\ImageScannerService;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;

final class FolderResolutionTest extends TestCase
{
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
        return new ImageScannerService($this->createMock(ConnectionPool::class), $factory, new FileGenerateRequestFactory(), new FileAccessService($factory));
    }
}
