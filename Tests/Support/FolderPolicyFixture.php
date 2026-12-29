<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Support;

use AutoAltAi\AltTextGenerator\Service\ConfigurationService;
use AutoAltAi\AltTextGenerator\Service\FolderRestrictionService;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;

/** Supply the installation policy without altering unrelated test globals. */
trait FolderPolicyFixture
{
    private function folderPolicy(array $configuration = [], ?ResourceFactory $resources = null, ?StorageRepository $storageRepository = null): FolderRestrictionService
    {
        $legacy = $this->createStub(ExtensionConfiguration::class);
        $legacy->method('get')->willReturn($configuration);
        $pool = $this->createStub(ConnectionPool::class);
        $pool->method('getConnectionForTable')->willThrowException(new \RuntimeException('No settings table in this fixture.'));
        $resources ??= $this->createStub(ResourceFactory::class);
        if ($storageRepository === null) {
            $storageRepository = $this->createStub(StorageRepository::class);
            $storageRepository->method('getStorageObject')->willReturnCallback(static function (int $uid) use ($resources, $configuration) {
                foreach ($configuration['generationFolders'] ?? [] as $identifier) {
                    if (is_string($identifier) && str_starts_with($identifier, $uid . ':/')) {
                        return $resources->getFolderObjectFromCombinedIdentifier($identifier)->getStorage();
                    }
                }
                throw new \RuntimeException('No storage fixture for this selection.');
            });
        }
        return new FolderRestrictionService(new ConfigurationService($legacy, $pool), $resources, $storageRepository);
    }
}
