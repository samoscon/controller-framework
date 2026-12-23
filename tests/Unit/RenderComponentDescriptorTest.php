<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Command;
use controllerframework\controllers\RenderComponent;
use controllerframework\controllers\RenderComponentDescriptor;
use controllerframework\registry\CliRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DescriptorFixtureCommand extends Command
{
    public function doExecute(\controllerframework\registry\Request $request): int
    {
        return self::CMD_OK;
    }

    protected function getLevelOfLoginRequired(): void
    {
    }
}

final class DescriptorFixtureRenderer implements RenderComponent
{
    public function render(\controllerframework\registry\Request $request): void
    {
    }
}

final class RenderComponentDescriptorTest extends TestCase
{
    public function testResolvesConfiguredCommand(): void
    {
        $descriptor = new RenderComponentDescriptor('/example', DescriptorFixtureCommand::class);

        self::assertInstanceOf(DescriptorFixtureCommand::class, $descriptor->getCommand());
    }

    public function testRejectsMissingAndNonCommandClasses(): void
    {
        $missing = new RenderComponentDescriptor('/missing', 'MissingDescriptorCommand');
        $wrongType = new RenderComponentDescriptor('/wrong', \stdClass::class);

        try {
            $missing->getCommand();
            self::fail('Expected missing command class to be rejected.');
        } catch (\Exception $exception) {
            self::assertStringContainsString('class MissingDescriptorCommand not found', $exception->getMessage());
        }

        try {
            $wrongType->getCommand();
            self::fail('Expected a non-command class to be rejected.');
        } catch (\Exception $exception) {
            self::assertStringContainsString('is not a Command', $exception->getMessage());
        }
    }

    public function testSelectsMatchingStatusAndFallsBackToDefaultRenderer(): void
    {
        $defaultRenderer = new DescriptorFixtureRenderer();
        $successRenderer = new DescriptorFixtureRenderer();
        $descriptor = new RenderComponentDescriptor('/example', DescriptorFixtureCommand::class);
        $descriptor->setRenderer(Command::CMD_DEFAULT, $defaultRenderer);
        $descriptor->setRenderer(Command::CMD_OK, $successRenderer);
        $request = new CliRequest();

        $request->setCmdStatus(Command::CMD_OK);
        self::assertSame($successRenderer, $descriptor->getRenderer($request));

        $request->setCmdStatus(Command::CMD_ERROR);
        self::assertSame($defaultRenderer, $descriptor->getRenderer($request));
    }

    public function testThrowsWhenNoRendererIsConfigured(): void
    {
        $descriptor = new RenderComponentDescriptor('/example', DescriptorFixtureCommand::class);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('no renderer found');
        $descriptor->getRenderer(new CliRequest());
    }
}
