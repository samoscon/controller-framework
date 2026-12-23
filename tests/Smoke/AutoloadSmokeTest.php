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
}
