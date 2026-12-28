<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\HandleRequestApplicationController;
use controllerframework\controllers\InitApplicationController;
use controllerframework\controllers\Conf;
use controllerframework\registry\CliRequest;
use controllerframework\registry\Registry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RegistryTest extends TestCase
{
    protected function setUp(): void
    {
        Registry::reset();
    }

    protected function tearDown(): void
    {
        Registry::reset();
    }

    public function testInstanceIsSingletonUntilReset(): void
    {
        $first = Registry::instance();

        self::assertSame($first, Registry::instance());

        Registry::reset();

        self::assertNotSame($first, Registry::instance());
    }

    public function testRequestGetterThrowsUntilRequestIsSet(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('No request set');

        Registry::instance()->getRequest();
    }

    public function testRequestSetterReturnsTheInjectedRequest(): void
    {
        $request = new CliRequest();

        Registry::instance()->setRequest($request);

        self::assertSame($request, Registry::instance()->getRequest());
    }

    public function testAppConfigIsCreatedLazilyAndCanBeReplaced(): void
    {
        $registry = Registry::instance();
        $default = $registry->getAppConfig();

        self::assertInstanceOf(Conf::class, $default);
        self::assertSame($default, $registry->getAppConfig());

        $replacement = new Conf(['environment' => 'test']);
        $registry->setAppConfig($replacement);

        self::assertSame($replacement, $registry->getAppConfig());
    }

    public function testCommandsGetterThrowsUntilCommandsAreSet(): void
    {
        $registry = Registry::instance();

        try {
            $registry->getCommands();
            self::fail('Expected missing command configuration to throw.');
        } catch (RuntimeException $exception) {
            self::assertSame('No commands configured', $exception->getMessage());
        }

        $commands = new Conf(['/health' => 'HealthCommand']);
        $registry->setCommands($commands);

        self::assertSame($commands, $registry->getCommands());
    }

    public function testLifecycleControllersAreCreatedLazilyAndReusedInEitherOrder(): void
    {
        $registry = Registry::instance();
        $handler = $registry->getHandleRequestController();
        $initializer = $registry->getInitController();

        self::assertInstanceOf(HandleRequestApplicationController::class, $handler);
        self::assertInstanceOf(InitApplicationController::class, $initializer);
        self::assertSame($handler, $registry->getHandleRequestController());
        self::assertSame($initializer, $registry->getInitController());

        Registry::reset();
        $registry = Registry::instance();
        $initializer = $registry->getInitController();
        $handler = $registry->getHandleRequestController();

        self::assertSame($initializer, $registry->getInitController());
        self::assertSame($handler, $registry->getHandleRequestController());
    }

    public function testInjectedLifecycleControllersAreReturned(): void
    {
        $registry = Registry::instance();
        $initializer = new InitApplicationController(sys_get_temp_dir());
        $handler = new HandleRequestApplicationController();

        $registry->setInitController($initializer);
        $registry->setHandleRequestController($handler);

        self::assertSame($initializer, $registry->getInitController());
        self::assertSame($handler, $registry->getHandleRequestController());
    }

}
