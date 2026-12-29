<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Support;

use TYPO3\CMS\Core\Resource\Driver\DriverInterface;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceStorage;

/** Native Core mount/read/editMeta/rename checks; only driver I/O and capabilities are fixtures. */
trait NativeFileMountFixture
{
    private function mountedStorage(bool $admin = false): ResourceStorage
    {
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('isWithin')->willReturnCallback(static fn(string $parent, string $path): bool => str_starts_with($path, rtrim($parent, '/') . '/') || $path === $parent);
        $driver->method('getFolderInfoByIdentifier')->willReturnCallback(static fn(string $path): array => ['identifier' => $path, 'name' => basename(rtrim($path, '/'))]);
        $driver->method('getPermissions')->willReturn(['r' => true, 'w' => true]);
        $driver->method('fileExists')->willReturn(true);
        $storage = $this->getMockBuilder(ResourceStorage::class)->disableOriginalConstructor()
            ->onlyMethods(['getUid', 'isOnline', 'isWritable', 'isBrowsable', 'usesCaseSensitiveIdentifiers', 'isWithinProcessingFolder', 'checkValidFileExtension'])
            ->getMock();
        $storage->method('getUid')->willReturn(1);
        $storage->method('isOnline')->willReturn(true);
        $storage->method('isWritable')->willReturn(true);
        $storage->method('isBrowsable')->willReturn(true);
        $storage->method('usesCaseSensitiveIdentifiers')->willReturn(true);
        $storage->method('isWithinProcessingFolder')->willReturn(false);
        $storage->method('checkValidFileExtension')->willReturn(true);
        (new \ReflectionProperty(ResourceStorage::class, 'driver'))->setValue($storage, $driver);
        (new \ReflectionProperty(ResourceStorage::class, 'fileMounts'))->setValue($storage, array_map(
            static fn(string $path): array => ['folder' => new Folder($storage, $path, basename(rtrim($path, '/'))), 'read_only' => false],
            ['/customer-a/products/', '/customer-b/'],
        ));
        $storage->setEvaluatePermissions(!$admin);
        $storage->setUserPermissions(['readFile' => true, 'renameFile' => true, 'readFolder' => true]);
        return $storage;
    }
}
