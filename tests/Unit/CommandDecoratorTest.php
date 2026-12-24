<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Command;
use controllerframework\controllers\CommandDecorator;
use controllerframework\registry\CliRequest;
use controllerframework\registry\Registry;
use controllerframework\sessions\NoLoginRequired;
use PHPUnit\Framework\TestCase;

final class DecoratedCounterCommand extends Command
{
    public static int $executeCount = 0;

    public function doExecute(\controllerframework\registry\Request $request): int
    {
        self::$executeCount++;
        $request->set('wrapped', true);
        return self::CMD_OK;
    }

    protected function getLevelOfLoginRequired(): void
    {
        $this->setLoginLevel(new NoLoginRequired());
    }
}

final class ShortCircuitFixtureDecorator extends CommandDecorator
{
    public static int $initCount = 0;
    public static int $decoratorCount = 0;

    public function initCommand(): void
    {
        self::$initCount++;
        $this->setCommand(new DecoratedCounterCommand());
    }

    public function doExecuteDecorator(\controllerframework\registry\Request $request): ?int
    {
        self::$decoratorCount++;
        $request->set('decorator', 'short-circuit');
        return self::CMD_ERROR;
    }

    protected function getLevelOfLoginRequired(): void
    {
        $this->setLoginLevel(new NoLoginRequired());
    }
}

final class DelegatingFixtureDecorator extends CommandDecorator
{
    public static int $initCount = 0;
    public static int $decoratorCount = 0;

    public function initCommand(): void
    {
        self::$initCount++;
        $this->setCommand(new DecoratedCounterCommand());
    }

    public function doExecuteDecorator(\controllerframework\registry\Request $request): ?int
    {
        self::$decoratorCount++;
        $request->set('decorator', 'delegated');
        return null;
    }

    protected function getLevelOfLoginRequired(): void
    {
        $this->setLoginLevel(new NoLoginRequired());
    }
}

final class CommandDecoratorTest extends TestCase
{
    protected function setUp(): void
    {
        Registry::reset();
        DecoratedCounterCommand::$executeCount = 0;
        ShortCircuitFixtureDecorator::$initCount = 0;
        ShortCircuitFixtureDecorator::$decoratorCount = 0;
        DelegatingFixtureDecorator::$initCount = 0;
        DelegatingFixtureDecorator::$decoratorCount = 0;
    }

    protected function tearDown(): void
    {
        Registry::reset();
    }

    public function testDecoratorStatusShortCircuitsWrappedCommand(): void
    {
        $request = new CliRequest();

        $status = (new ShortCircuitFixtureDecorator())->execute($request);

        self::assertSame(Command::CMD_ERROR, $status);
        self::assertSame(Command::CMD_ERROR, $request->getCmdStatus());
        self::assertSame('short-circuit', $request->get('decorator'));
        self::assertNull($request->get('wrapped'));
        self::assertSame(1, ShortCircuitFixtureDecorator::$initCount);
        self::assertSame(1, ShortCircuitFixtureDecorator::$decoratorCount);
        self::assertSame(0, DecoratedCounterCommand::$executeCount);
    }

    public function testEmptyDecoratorStatusDelegatesAndReturnsWrappedStatus(): void
    {
        $request = new CliRequest();

        $status = (new DelegatingFixtureDecorator())->execute($request);

        self::assertSame(Command::CMD_OK, $status);
        self::assertSame(Command::CMD_OK, $request->getCmdStatus());
        self::assertSame('delegated', $request->get('decorator'));
        self::assertTrue($request->get('wrapped'));
        self::assertSame(1, DelegatingFixtureDecorator::$initCount);
        self::assertSame(1, DelegatingFixtureDecorator::$decoratorCount);
        self::assertSame(1, DecoratedCounterCommand::$executeCount);
    }
}
