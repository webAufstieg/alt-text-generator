<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Service;

use AutoAltAi\AltTextGenerator\Dto\FileReadAccessCache;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;

final readonly class FileAccessService
{
    /** @var \WeakMap<ServerRequestInterface, \WeakMap<BackendUserAuthentication, FileReadAccessCache>> */
    private \WeakMap $readAccessByRequest;

    public function __construct(
        private ResourceFactory $resourceFactory,
    ) {
        $this->readAccessByRequest = new \WeakMap();
    }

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

        $cache = $this->readAccessCacheFor($backendUser);
        $uid = $file->getUid();
        if ($uid > 0 && $cache !== null && array_key_exists($uid, $cache->decisions)) {
            return $cache->decisions[$uid];
        }
        $allowed = $file->getStorage()->checkFileActionPermission('read', $file);
        if ($uid > 0 && $cache !== null) {
            $cache->decisions[$uid] = $allowed;
        }
        return $allowed;
    }

    public function canGenerateForFile(BackendUserAuthentication $backendUser, File $file): bool
    {
        if ($backendUser->isAdmin()) {
            return true;
        }

        // Write/generation authorization must stay fresh; do not use the visibility cache.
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

        // Actual rename authorization is independent of the request's visibility snapshot.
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
        $cache = $this->readAccessCacheFor($backendUser);
        if ($cache !== null && array_key_exists($fileUid, $cache->decisions)) {
            return $cache->decisions[$fileUid];
        }
        try {
            return $this->canReadFile($backendUser, $this->resourceFactory->getFileObject($fileUid));
        } catch (\Throwable) {
            if ($cache !== null) {
                $cache->decisions[$fileUid] = false;
            }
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

        $cache = $this->readAccessCacheFor($backendUser);
        $candidateQuery = (clone $queryBuilder)->select($fileUidColumn)->distinct();
        // Include filter parameters and types: a result for one search must never
        // substitute for another search, tab or query against a different table.
        $queryKey = hash('sha256', serialize([
            $candidateQuery->getSQL(), $candidateQuery->getParameters(), $candidateQuery->getParameterTypes(),
        ]));
        if ($cache !== null && array_key_exists($queryKey, $cache->queryUids)) {
            $readable = $cache->queryUids[$queryKey];
        } else {
            $readable = [];
            $candidates = $candidateQuery->executeQuery();
            while (($fileUid = $candidates->fetchOne()) !== false) {
                if ($this->canReadFileUid($backendUser, (int)$fileUid)) {
                    $readable[] = (int)$fileUid;
                }
            }
            $candidates->free();
            if ($cache !== null) {
                $cache->queryUids[$queryKey] = $readable;
            }
        }
        $queryBuilder->andWhere($readable === [] ? '1 = 0' : $queryBuilder->expr()->in(
            $fileUidColumn,
            $queryBuilder->createNamedParameter($readable, Connection::PARAM_INT_ARRAY),
        ));
    }

    private function readAccessCacheFor(BackendUserAuthentication $backendUser): ?FileReadAccessCache
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $uid = (int)($backendUser->user['uid'] ?? 0);
        if (!$request instanceof ServerRequestInterface || $uid <= 0 || $backendUser->isAdmin()) {
            return null;
        }
        try {
            if (!ApplicationType::fromRequest($request)->isBackend()) {
                return null;
            }
        } catch (\RuntimeException | \LogicException) {
            return null;
        }

        // No process-wide/static cache: new request or user objects get their own
        // snapshot, and CLI jobs without a backend HTTP request never cache reads.
        $users = $this->readAccessByRequest[$request] ??= new \WeakMap();
        $cache = $users[$backendUser] ?? null;
        if ($cache === null || $cache->userUid !== $uid || $cache->workspaceId !== $backendUser->workspace) {
            $cache = new FileReadAccessCache($uid, $backendUser->workspace);
            $users[$backendUser] = $cache;
        }
        return $cache;
    }
}
