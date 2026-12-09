<?php

declare(strict_types=1);

namespace AutoAltAi\AltTextGenerator\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Filelist\Controller\FileListController;

final class AjaxModuleAccessTest extends TestCase
{
    public function testFilelistAjaxRoutesInheritAnExistingCoreModule(): void
    {
        $filelistRoot = dirname((new \ReflectionClass(FileListController::class))->getFileName(), 3);
        $modules = require $filelistRoot . '/Configuration/Backend/Modules.php';
        $routes = require dirname(__DIR__, 3) . '/Configuration/Backend/AjaxRoutes.php';
        foreach (['alt_text_generator_single_generate', 'alt_text_generator_selection_resolve', 'alt_text_generator_selection_process'] as $name) {
            self::assertSame('media_management', $routes[$name]['inheritAccessFromModule']);
            self::assertArrayHasKey($routes[$name]['inheritAccessFromModule'], $modules);
        }
    }
}
