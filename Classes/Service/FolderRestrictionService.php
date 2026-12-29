<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Service;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Resource\File;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;

/** Installation policy in addition to (never instead of) TYPO3 file permissions. */
final class FolderRestrictionService
{
    public const EXCLUDED_MESSAGE = 'This image is excluded by the AutoAlt folder restrictions.';
    public const MAX_FOLDERS = 100;

    /** @var \WeakMap<ServerRequestInterface, array> */
    private \WeakMap $policies;

    /** @var \WeakMap<object, bool> Native SQLite handles; reconnects need registration again. */
    private \WeakMap $sqliteCasefoldRegistered;

    public function __construct(
        private readonly ConfigurationService $configurationService,
        private readonly ResourceFactory $resourceFactory,
        private readonly StorageRepository $storageRepository,
    ) {
        $this->policies = new \WeakMap();
        $this->sqliteCasefoldRegistered = new \WeakMap();
    }

    /** Normalize structure only. Never turn corrupt configuration into unrestricted access. */
    public static function normalize(array $configuration): array
    {
        $mode = array_key_exists('generationFolderScope', $configuration) ? $configuration['generationFolderScope'] : 'all';
        $configuration['generationFolderScope'] = $mode === 'all' ? 'all' : 'selected';
        $folders = $configuration['generationFolders'] ?? [];
        $normalized = [];
        if (is_array($folders)) {
            foreach (array_slice($folders, 0, self::MAX_FOLDERS) as $folder) {
                if (is_string($folder) && preg_match('~^[1-9][0-9]*:/[^\x00-\x1f\\\\]*$~D', $folder)
                    && !preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)~', $folder)
                ) {
                    $normalized[rtrim($folder, '/') . '/'] = true;
                }
            }
        }
        $configuration['generationFolders'] = array_keys($normalized);
        $configuration['generationFoldersRecursive'] = in_array($configuration['generationFoldersRecursive'] ?? '1', [true, 1, '1'], true) ? '1' : '0';
        return $configuration;
    }

    /** Admin settings input: reject invalid selections instead of silently widening policy. */
    public function validateSelection(mixed $folders): array
    {
        if (!is_array($folders) || count($folders) > self::MAX_FOLDERS) {
            throw new \InvalidArgumentException('Select up to 100 valid, readable folders.');
        }
        foreach ($folders as $folder) {
            if (!is_string($folder)) {
                throw new \InvalidArgumentException('Select up to 100 valid, readable folders.');
            }
        }
        $normalized = self::normalize(['generationFolders' => $folders])['generationFolders'];
        if (count($normalized) !== count(array_unique(array_filter($folders, 'is_string')))) {
            throw new \InvalidArgumentException('Select up to 100 valid, readable folders.');
        }
        $result = [];
        foreach ($normalized as $identifier) {
            try {
                $folder = $this->resourceFactory->getFolderObjectFromCombinedIdentifier($identifier);
                $storage = $folder->getStorage();
                if (!$storage->isOnline() || !$storage->hasFolder($folder->getIdentifier())
                    || !$storage->checkFolderActionPermission('read', $folder)
                ) {
                    throw new \RuntimeException();
                }
                $result[] = $folder->getCombinedIdentifier();
            } catch (\Throwable) {
                throw new \InvalidArgumentException('Select up to 100 valid, readable folders.');
            }
        }
        return array_values(array_unique($result));
    }

    public function reset(): void
    {
        $this->policies = new \WeakMap();
    }

    public function isRestricted(): bool
    {
        return $this->policy()['restricted'];
    }

    public function isAllowed(File $file): bool
    {
        $policy = $this->policy();
        if (!$policy['restricted']) {
            return true;
        }
        try {
            $storage = $file->getStorage()->getUid();
            $identifier = $file->getIdentifier();
            foreach ($policy['folders'] as $folder) {
                if ($folder['storage'] !== $storage) {
                    continue;
                }
                $path = $folder['caseSensitive'] ? $identifier : mb_strtolower($identifier, 'UTF-8');
                $prefix = $folder['caseSensitive'] ? $folder['identifier'] : mb_strtolower($folder['identifier'], 'UTF-8');
                if (str_starts_with($path, $prefix)) {
                    $remaining = substr($path, strlen($prefix));
                    if ($remaining !== '' && ($policy['recursive'] || !str_contains($remaining, '/'))) {
                        return true;
                    }
                }
            }
        } catch (\Throwable) {
            return false;
        }
        return false;
    }

    public function assertAllowed(File $file): void
    {
        if (!$this->isAllowed($file)) {
            throw new \RuntimeException(self::EXCLUDED_MESSAGE);
        }
    }

    /** Keep ancestors traversable when they lead to a selected descendant. */
    public function mayTraverse(Folder $folder): bool
    {
        $policy = $this->policy();
        if (!$policy['restricted']) {
            return true;
        }
        foreach ($policy['folders'] as $allowed) {
            if ($allowed['storage'] !== $folder->getStorage()->getUid()) {
                continue;
            }
            $path = rtrim($folder->getIdentifier(), '/') . '/';
            $prefix = $allowed['identifier'];
            if (!$allowed['caseSensitive']) {
                $path = mb_strtolower($path, 'UTF-8');
                $prefix = mb_strtolower($prefix, 'UTF-8');
            }
            if (str_starts_with($prefix, $path) || ($policy['recursive'] && str_starts_with($path, $prefix))) {
                return true;
            }
        }
        return false;
    }

    /** Apply before visibility checks, count, limit and pagination; columns are internal identifiers. */
    public function restrictQuery(QueryBuilder $query, string $storageColumn, string $identifierColumn): void
    {
        if (!$this->isRestricted()) {
            return;
        }
        $query->andWhere($this->constraint($query, $storageColumn, $identifierColumn));
    }

    /** Scope an aggregate using a current file lookup; historical lists remain available. */
    public function restrictFileUidQuery(QueryBuilder $query, string $fileUidColumn): void
    {
        if (!$this->isRestricted()) {
            return;
        }
        $predicate = $this->constraint($query, 'autoalt_scope.storage', 'autoalt_scope.identifier');
        $query->andWhere('EXISTS (SELECT 1 FROM ' . $query->quoteIdentifier('sys_file') . ' autoalt_scope WHERE autoalt_scope.uid = '
            . $query->quoteIdentifier($fileUidColumn) . ' AND ' . $predicate . ')');
    }

    private function constraint(QueryBuilder $query, string $storageColumn, string $identifierColumn): string
    {
        $policy = $this->policy();
        $conditions = [];
        foreach ($policy['folders'] as $folder) {
            $identifier = $query->quoteIdentifier($identifierColumn);
            $path = $folder['identifier'];
            if (!$folder['caseSensitive']) {
                $identifier = $this->caseFoldExpression($query, $identifier);
                $path = mb_strtolower($path, 'UTF-8');
            }
            $length = mb_strlen($path, 'UTF-8');
            $prefix = 'SUBSTR(' . $identifier . ', 1, ' . $length . ')';
            $parameter = $query->createNamedParameter($path, Connection::PARAM_STR);
            // Do not inherit MySQL's default case/accent-insensitive collation.
            $platform = $query->getConnection()->getDatabasePlatform();
            if ($platform instanceof AbstractMySQLPlatform) {
                $prefix = 'BINARY ' . $prefix;
                $parameter = 'BINARY ' . $parameter;
            } elseif ($platform instanceof SQLitePlatform) {
                $prefix .= ' COLLATE BINARY';
            }
            $condition = $query->quoteIdentifier($storageColumn) . ' = ' . $query->createNamedParameter($folder['storage'], Connection::PARAM_INT)
                . ' AND ' . $prefix . ' = ' . $parameter
                . ' AND LENGTH(SUBSTR(' . $identifier . ', ' . ($length + 1) . ')) > 0';
            if (!$policy['recursive']) {
                $condition .= " AND SUBSTR(" . $identifier . ', ' . ($length + 1) . ") NOT LIKE '%/%'";
            }
            $conditions[] = '(' . $condition . ')';
        }
        return $conditions === [] ? '1 = 0' : '(' . implode(' OR ', $conditions) . ')';
    }

    private function caseFoldExpression(QueryBuilder $query, string $identifier): string
    {
        $connection = $query->getConnection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return 'LOWER(' . $identifier . ')';
        }
        // SQLite's built-in LOWER only folds ASCII. Use the same Unicode folding
        // as the file matcher so a count never disagrees with the actual policy.
        $native = $connection->getNativeConnection();
        if (!isset($this->sqliteCasefoldRegistered[$native])) {
            $fold = static fn(?string $value): string => mb_strtolower((string)$value, 'UTF-8');
            $registered = match (true) {
                $native instanceof \PDO => $native->sqliteCreateFunction('autoalt_folder_casefold', $fold, 1, \PDO::SQLITE_DETERMINISTIC),
                $native instanceof \SQLite3 => $native->createFunction('autoalt_folder_casefold', $fold, 1, SQLITE3_DETERMINISTIC),
                default => false,
            };
            if (!$registered) {
                throw new \RuntimeException('SQLite folder matching could not be initialized.');
            }
            $this->sqliteCasefoldRegistered[$native] = true;
        }
        return 'autoalt_folder_casefold(' . $identifier . ')';
    }

    private function policy(): array
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if ($request instanceof ServerRequestInterface && isset($this->policies[$request])) {
            return $this->policies[$request];
        }
        $configuration = self::normalize($this->configurationService->get());
        $policy = ['restricted' => $configuration['generationFolderScope'] !== 'all', 'recursive' => $configuration['generationFoldersRecursive'] === '1', 'folders' => []];
        if ($policy['restricted']) {
            foreach ($configuration['generationFolders'] as $combinedIdentifier) {
                try {
                    [$storageUid, $identifier] = explode(':', $combinedIdentifier, 2);
                    // Runtime policy is installation-wide. Resolving the folder (or
                    // calling hasFolder()) would apply this editor's parent-folder
                    // permissions. Actual file access is checked by FileAccessService.
                    $storage = $this->storageRepository->getStorageObject((int)$storageUid);
                    if (!$storage->isOnline()) {
                        continue;
                    }
                    $policy['folders'][] = ['storage' => $storage->getUid(), 'identifier' => $identifier, 'caseSensitive' => $storage->usesCaseSensitiveIdentifiers()];
                } catch (\Throwable) {
                    // Removed or unavailable storages grant no access.
                }
            }
        }
        if ($request instanceof ServerRequestInterface) {
            $this->policies[$request] = $policy;
        }
        return $policy;
    }
}
