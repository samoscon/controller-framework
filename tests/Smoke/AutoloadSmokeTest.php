<?php

declare(strict_types=1);

namespace controllerframework\tests\Smoke;

use PHPUnit\Framework\TestCase;

final class AutoloadSmokeTest extends TestCase
{
    public function testRepresentativeFrameworkTypesCanBeAutoloaded(): void
    {
        $classes = [
            \controllerframework\controllers\Controller::class,
            \controllerframework\controllers\Conf::class,
            \controllerframework\db\Mapper::class,
            \controllerframework\registry\HttpRequest::class,
            \controllerframework\sessions\LoginManager::class,
            \controllerframework\security\Csrf::class,
            \controllerframework\mail\Mailer::class,
            \controllerframework\audit\AuditTrace::class,
        ];

        foreach ($classes as $class) {
            self::assertTrue(class_exists($class), "Could not autoload {$class}");
        }

        self::assertTrue(interface_exists(\controllerframework\controllers\RenderComponent::class));
        self::assertTrue(trait_exists(\controllerframework\audit\AuditableItemTrait::class));
    }

    public function testEveryPublicFrameworkClassCanBeAutoloaded(): void
    {
        $sourceRoot = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceRoot, \FilesystemIterator::SKIP_DOTS)
        );
        $types = [];

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($sourceRoot) + 1, -4);
            $types[] = 'controllerframework\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
        }

        self::assertNotEmpty($types);
        foreach ($types as $type) {
            self::assertTrue(
                class_exists($type) || interface_exists($type) || trait_exists($type),
                "Could not autoload framework type {$type}"
            );
        }
    }

    public function testComposerAutoloadFailsClearlyForMissingClass(): void
    {
        self::assertFalse(class_exists('controllerframework\\missing\\NoSuchFrameworkType'));
    }
}
