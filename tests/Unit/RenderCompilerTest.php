<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\AjaxRenderComponent;
use controllerframework\controllers\Command;
use controllerframework\controllers\DefaultCommand;
use controllerframework\controllers\ForwardRenderComponent;
use controllerframework\controllers\RenderCompiler;
use controllerframework\controllers\RenderComponentDescriptor;
use controllerframework\controllers\ViewRenderComponent;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RenderCompilerTest extends TestCase
{
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testParsesDefaultPathCommandAndStatusRenderers(): void
    {
        $file = $this->writeXml(
            '<controls>' .
            '<command><view name="home"/></command>' .
            '<command path="/jobs" class="' . ResolverFixtureCommand::class . '">' .
            '<forward path="/jobs/list"/>' .
            '<status value="CMD_OK"><datarequest type="Ajax"/></status>' .
            '</command>' .
            '</controls>'
        );

        $commands = (new RenderCompiler())->parseFile($file);
        $defaultDescriptor = $commands->get('/');
        $jobsDescriptor = $commands->get('/jobs');

        self::assertInstanceOf(RenderComponentDescriptor::class, $defaultDescriptor);
        self::assertInstanceOf(DefaultCommand::class, $defaultDescriptor->getCommand());
        self::assertInstanceOf(ViewRenderComponent::class, $defaultDescriptor->getRenderer(new \controllerframework\registry\CliRequest()));
        self::assertInstanceOf(ResolverFixtureCommand::class, $jobsDescriptor->getCommand());

        $request = new \controllerframework\registry\CliRequest();
        self::assertInstanceOf(ForwardRenderComponent::class, $jobsDescriptor->getRenderer($request));
        $request->setCmdStatus(Command::CMD_OK);
        self::assertInstanceOf(AjaxRenderComponent::class, $jobsDescriptor->getRenderer($request));
    }

    public function testInvalidXmlThrowsRuntimeException(): void
    {
        $file = $this->writeXml('<controls><command></controls>');

        set_error_handler(static fn (): bool => true);
        try {
            $this->expectException(RuntimeException::class);
            (new RenderCompiler())->parseFile($file);
        } finally {
            restore_error_handler();
        }
    }

    public function testUnknownCommandStatusThrowsException(): void
    {
        $file = $this->writeXml('<controls><command><status value="CMD_NOT_DEFINED"><view name="x"/></status></command></controls>');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('unknown status: CMD_NOT_DEFINED');
        (new RenderCompiler())->parseFile($file);
    }

    public function testRenderCompilerRejectsCommandWithoutRenderer(): void
    {
        $file = $this->writeXml(
            '<controls><command path="/none" class="' . DefaultCommand::class . '" /></controls>'
        );
        $descriptor = (new RenderCompiler())->parseFile($file)->get('/none');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('no renderer found');
        $descriptor->getRenderer(new \controllerframework\registry\CliRequest());
    }

    private function writeXml(string $xml): string
    {
        $file = tempnam(sys_get_temp_dir(), 'controller-framework-xml-');
        if ($file === false) {
            throw new RuntimeException('Could not create temporary XML file.');
        }

        $this->temporaryFiles[] = $file;
        file_put_contents($file, $xml);

        return $file;
    }
}
