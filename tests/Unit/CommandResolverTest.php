<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Command;
use controllerframework\controllers\CommandResolver;
use controllerframework\controllers\Conf;
use controllerframework\controllers\DefaultCommand;
use controllerframework\registry\CliRequest;
use controllerframework\registry\Registry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ResolverFixtureCommand extends Command
{
    public function doExecute(\controllerframework\registry\Request $request): int
    {
        return self::CMD_OK;
    }

    protected function getLevelOfLoginRequired(): void
    {
    }
}

final class CommandResolverTest extends TestCase
{
    protected function setUp(): void
    {
        Registry::reset();
        Registry::instance()->setCommands(new Conf([
            'known' => ResolverFixtureCommand::class,
            'missing-class' => 'controllerframework\\tests\\Unit\\MissingFixtureCommand',
            'wrong-type' => \stdClass::class,
        ]));
    }

    protected function tearDown(): void
    {
        Registry::reset();
    }

    public function testResolvesConfiguredCommand(): void
    {
        $request = new CliRequest();
        $request->set('search', 'known');

        $command = (new CommandResolver())->getCommand($request);

        self::assertInstanceOf(ResolverFixtureCommand::class, $command);
        self::assertSame([ResolverFixtureCommand::class], $request->getFeedback());
    }

    public function testUnknownPathReturnsDefaultCommandAndFeedback(): void
    {
        $request = new CliRequest();
        $request->set('search', 'unknown');

        $command = (new CommandResolver())->getCommand($request);

        self::assertInstanceOf(DefaultCommand::class, $command);
        self::assertSame(['path unknown not matched'], $request->getFeedback());
    }

    public function testMissingCommandClassThrowsRuntimeException(): void
    {
        $request = new CliRequest();
        $request->set('search', 'missing-class');

        $this->expectException(RuntimeException::class);
        (new CommandResolver())->getCommand($request);
    }

    public function testNonCommandClassThrowsRuntimeException(): void
    {
        $request = new CliRequest();
        $request->set('search', 'wrong-type');

        $this->expectException(RuntimeException::class);
        (new CommandResolver())->getCommand($request);
    }
}
