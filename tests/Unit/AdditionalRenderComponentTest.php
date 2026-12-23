<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\AgendaRenderComponent;
use controllerframework\controllers\Conf;
use controllerframework\controllers\MollieRenderComponent;
use controllerframework\controllers\ViewRenderComponent;
use controllerframework\registry\CliRequest;
use controllerframework\registry\Registry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AdditionalRenderComponentTest extends TestCase
{
    private string $temporaryRoot;
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        Registry::reset();
        $root = tempnam(sys_get_temp_dir(), 'controller-framework-render-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary render directory.');
        }
        unlink($root);
        if (!mkdir($root . DIRECTORY_SEPARATOR . 'templates', 0777, true)) {
            throw new RuntimeException('Could not create temporary template directory.');
        }

        $this->temporaryRoot = $root;
        Registry::instance()->setAppConfig(new Conf([
            'applicationRoot' => $root . DIRECTORY_SEPARATOR,
            'templatepath' => 'templates' . DIRECTORY_SEPARATOR,
        ]));
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $templateDirectory = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'templates';
        if (is_dir($templateDirectory)) {
            rmdir($templateDirectory);
        }
        if (is_dir($this->temporaryRoot)) {
            rmdir($this->temporaryRoot);
        }
        Registry::reset();
    }

    public function testViewRendererIncludesConfiguredTemplate(): void
    {
        $template = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'hello.php';
        file_put_contents($template, "<?php echo 'view:' . \$request->get('name');");
        $this->temporaryFiles[] = $template;
        $request = new CliRequest();
        $request->set('name', 'Ada');

        ob_start();
        try {
            (new ViewRenderComponent('hello'))->render($request);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame('view:Ada', $output);
    }

    public function testViewRendererThrowsWhenTemplateDirectoryIsMissing(): void
    {
        Registry::instance()->setAppConfig(new Conf(['applicationRoot' => $this->temporaryRoot]));

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('no template directory');
        (new ViewRenderComponent('missing'))->render(new CliRequest());
    }

    public function testViewRendererThrowsWhenTemplateFileIsMissing(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('no template at');
        (new ViewRenderComponent('missing'))->render(new CliRequest());
    }

    public function testAgendaRendererOutputsCalendarContent(): void
    {
        $request = new CliRequest();
        $request->set('filename', 'event');
        $request->set('results', "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nSUMMARY:Test\r\nEND:VEVENT\r\nEND:VCALENDAR");

        ob_start();
        try {
            (new AgendaRenderComponent())->render($request);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame($request->get('results'), $output);
    }

    public function testMollieRendererRejectsInvalidAndUntrustedCheckoutUrls(): void
    {
        $invalidUrls = [
            [null, 'Invalid Mollie checkout URL.'],
            ['http://www.mollie.com/checkout', 'Invalid Mollie checkout URL.'],
            ['https://user:secret@checkout.mollie.com/pay/123', 'Invalid Mollie checkout URL.'],
            ['https://checkout.mollie.com.evil.example/pay/123', 'Unexpected Mollie checkout host.'],
            ['https://example.test/pay/123', 'Unexpected Mollie checkout host.'],
        ];

        foreach ($invalidUrls as [$checkoutUrl, $expectedMessage]) {
            $request = new CliRequest();
            $request->set('results', $checkoutUrl);

            try {
                (new MollieRenderComponent())->render($request);
                self::fail('Expected Mollie checkout URL to be rejected.');
            } catch (RuntimeException $exception) {
                self::assertSame($expectedMessage, $exception->getMessage());
            }
        }
    }

    public function testMollieRendererOutputsValidRedirectInSubprocess(): void
    {
        foreach ([
            'https://www.mollie.com/checkout/session-1?source=test',
            'https://checkout.mollie.com/pay/session-2?source=test&return=%2Fdone',
        ] as $checkoutUrl) {
            $script = $this->writeSubprocessScript($checkoutUrl);
            $process = proc_open(
                [PHP_BINARY, $script],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2)
            );

            self::assertIsResource($process);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            $errorOutput = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            self::assertSame(0, $exitCode, $errorOutput);
            self::assertStringContainsString('Redirecting to the secure payment page...', $output);
            self::assertStringContainsString('window.top.location.replace(', $output);
            self::assertStringNotContainsString('after-render', $output);
        }
    }

    private function writeSubprocessScript(string $checkoutUrl): string
    {
        $autoload = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
        $script = tempnam(sys_get_temp_dir(), 'controller-framework-mollie-');
        if ($script === false) {
            throw new RuntimeException('Could not create Mollie subprocess script.');
        }

        $this->temporaryFiles[] = $script;
        file_put_contents($script, '<?php' . PHP_EOL .
            'require ' . var_export($autoload, true) . ';' . PHP_EOL .
            '$request = new \\controllerframework\\registry\\CliRequest();' . PHP_EOL .
            '$request->set("results", ' . var_export($checkoutUrl, true) . ');' . PHP_EOL .
            '(new \\controllerframework\\controllers\\MollieRenderComponent())->render($request);' . PHP_EOL .
            'echo "after-render";' . PHP_EOL
        );

        return $script;
    }
}
