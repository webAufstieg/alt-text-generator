<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Service;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;

final readonly class FileAccessService
{
    public function __construct(
        private ResourceFactory $resourceFactory,
    ) {}

    public function canReadFolder(BackendUserAuthentication $backendUser, Folder $folder): bool
    {
        if ($backendUser->isAdmin()) {
            return true;
        }

        return $folder->getStorage()->checkFolderActionPermission('read', $folder);
    }

    public function canReadFile(BackendUserAuthentication $backendUser, File $file): bool
    {
        if ($backendUser->isAdmin()) {
            return true;
        }

        return $file->getStorage()->checkFileActionPermission('read', $file);
    }

    public function canGenerateForFile(BackendUserAuthentication $backendUser, File $file): bool
    {
        if ($backendUser->isAdmin()) {
            return true;
        }

        $storage = $file->getStorage();

        return $storage->checkFileActionPermission('read', $file)
            && $storage->checkFileActionPermission('editMeta', $file);
    }

    public function canRenameForFile(BackendUserAuthentication $backendUser, File $file): bool
    {
        if ((int)($backendUser->user['uid'] ?? 0) <= 0) {
            return false;
        }
        if ($backendUser->isAdmin()) {
            return true;
        }

        $storage = $file->getStorage();

        return $storage->checkFileActionPermission('read', $file)
            && $storage->checkFileActionPermission('rename', $file);
    }

    public function canGenerateForFileUid(BackendUserAuthentication $backendUser, int $fileUid): bool
    {
        if ($fileUid <= 0) {
            return false;
        }

        try {
            $file = $this->resourceFactory->getFileObject($fileUid);
        } catch (\Throwable) {
            return false;
        }

        return $this->canGenerateForFile($backendUser, $file);
    }

    public function canReadFileUid(BackendUserAuthentication $backendUser, int $fileUid): bool
    {
        if ($fileUid <= 0 || (int)($backendUser->user['uid'] ?? 0) <= 0) {
            return false;
        }
        try {
            return $this->canReadFile($backendUser, $this->resourceFactory->getFileObject($fileUid));
        } catch (\Throwable) {
            return false;
        }
    }

    /** Apply before selecting/counting/paging; the column is an internal SQL identifier. */
    public function restrictQueryToReadableFiles(QueryBuilder $queryBuilder, string $fileUidColumn, ?BackendUserAuthentication $backendUser = null): void
    {
        $backendUser ??= ($GLOBALS['BE_USER'] ?? null) instanceof BackendUserAuthentication ? $GLOBALS['BE_USER'] : null;
        if ($backendUser === null || (int)($backendUser->user['uid'] ?? 0) <= 0) {
            $queryBuilder->andWhere('1 = 0');
            return;
        }
        if ($backendUser->isAdmin()) {
            return;
        }

        $readable = [];
        $candidates = (clone $queryBuilder)->select($fileUidColumn)->distinct()->executeQuery();
        while (($fileUid = $candidates->fetchOne()) !== false) {
            if ($this->canReadFileUid($backendUser, (int)$fileUid)) {
                $readable[] = (int)$fileUid;
            }
        }
        $queryBuilder->andWhere($readable === [] ? '1 = 0' : $queryBuilder->expr()->in(
            $fileUidColumn,
            $queryBuilder->createNamedParameter($readable, Connection::PARAM_INT_ARRAY),
        ));
    }
}
