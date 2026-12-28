<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Command;
use controllerframework\registry\Request;
use controllerframework\sessions\NoLoginRequired;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LifecycleCoverageProbeCommand extends Command
{
    protected function getLevelOfLoginRequired(): void
    {
        $this->setLoginLevel(new NoLoginRequired());
    }

    public function doExecute(Request $request): int
    {
        $request->set('results', ['lifecycle' => 'in-process']);
        return self::CMD_OK;
    }
}

final class ControllerLifecycleTest extends TestCase
{
    private string $temporaryRoot;
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $root = tempnam(sys_get_temp_dir(), 'controller-lifecycle-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary application root.');
        }
        unlink($root);
        if (!mkdir($root . '/config', 0777, true)) {
            throw new RuntimeException('Could not create temporary application config directory.');
        }
        $this->temporaryRoot = $root;
        $this->writeFile('config/app_options.ini', <<<'INI'
            [config]
            environment = "production"
            controlsfile = "/controls.xml"
            forwardpath = "/base/"

            [globals]
            _MAILFROM = "support@example.test"
            _MAILFROMNAME = "Framework Test"
            INI);
        $this->writeFile('controls.xml', <<<'XML'
            <?xml version="1.0"?>
            <controls>
                <command path="/probe" class="LifecycleProbeCommand">
                    <datarequest type="Ajax" />
                </command>
            </controls>
            XML);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->temporaryRoot . '/config')) {
            rmdir($this->temporaryRoot . '/config');
        }
        if (is_dir($this->temporaryRoot)) {
            rmdir($this->temporaryRoot);
        }
    }

    public function testControllerRunInitializesConfigRequestCommandAndRenderer(): void
    {
        $root = var_export($this->temporaryRoot, true);
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $script = $this->writeScript(<<<PHP
            require $autoload;
            class LifecycleProbeCommand extends \\controllerframework\\controllers\\Command {
                protected function getLevelOfLoginRequired(): void {
                    \$this->setLoginLevel(new \\controllerframework\\sessions\\NoLoginRequired());
                }
                public function doExecute(\\controllerframework\\registry\\Request \$request): int {
                    \$request->set('results', ['lifecycle' => 'ok']);
                    return self::CMD_OK;
                }
            }
            \$_SERVER['argv'] = ['test', 'path:/probe'];
            \controllerframework\\registry\\Registry::instance()->setInitController(
                new \\controllerframework\\controllers\\InitApplicationController($root)
            );
            \\controllerframework\\controllers\\Controller::run();
            echo '|after-run';
            PHP);

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('{"lifecycle":"ok"}|after-run', $stdout);
        self::assertSame('', $stderr);
    }

    public function testControllerRunCompletesSuccessfulHttpRequestLifecycle(): void
    {
        $root = var_export($this->temporaryRoot, true);
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $script = $this->writeScript(<<<PHP
            require $autoload;
            class LifecycleProbeCommand extends \\controllerframework\\controllers\\Command {
                protected function getLevelOfLoginRequired(): void {
                    \$this->setLoginLevel(new \\controllerframework\\sessions\\NoLoginRequired());
                }
                public function doExecute(\\controllerframework\\registry\\Request \$request): int {
                    \$request->set('results', ['lifecycle' => 'http-ok']);
                    return self::CMD_OK;
                }
            }
            \$_SERVER['REQUEST_METHOD'] = 'GET';
            \$_SERVER['PATH_INFO'] = '/probe';
            \$_REQUEST = [];
            \\controllerframework\\registry\\Registry::instance()->setInitController(
                new \\controllerframework\\controllers\\InitApplicationController($root)
            );
            \\controllerframework\\controllers\\Controller::run();
            echo '|after-run';
            PHP);

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script]);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('{"lifecycle":"http-ok"}|after-run', $stdout);
        self::assertSame('', $stderr);
    }

    public function testControllerRunCompletesSuccessfulLifecycleInProcess(): void
    {
        $this->writeFile('config/app_options.ini', <<<'INI'
            [config]
            environment = "production"
            controlsfile = "/controls.xml"

            [globals]
            INI);
        $this->writeFile('controls.xml', <<<'XML'
            <?xml version="1.0"?>
            <controls>
                <command path="/probe" class="controllerframework\tests\Unit\LifecycleCoverageProbeCommand">
                    <datarequest type="Ajax" />
                </command>
            </controls>
            XML);

        $originalServer = $_SERVER;
        $originalRequest = $_REQUEST;
        $originalCookie = $_COOKIE;
        $originalHttpStatus = http_response_code();
        $outputLevel = ob_get_level();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['PATH_INFO'] = '/probe';
        $_REQUEST = [];
        $_COOKIE = [];
        \controllerframework\registry\Registry::reset();
        \controllerframework\registry\Registry::instance()->setInitController(
            new \controllerframework\controllers\InitApplicationController($this->temporaryRoot)
        );

        ob_start();
        try {
            \controllerframework\controllers\Controller::run();
            $output = ob_get_contents();
            self::assertSame('{"lifecycle":"in-process"}', $output);
        } finally {
            while (ob_get_level() > $outputLevel) {
                ob_end_clean();
            }
            restore_error_handler();
            restore_exception_handler();
            \controllerframework\error\ErrorHandler::setEnvironment('production');
            if (is_int($originalHttpStatus)) {
                http_response_code($originalHttpStatus);
            }
            $_SERVER = $originalServer;
            $_REQUEST = $originalRequest;
            $_COOKIE = $originalCookie;
            \controllerframework\registry\Registry::reset();
        }
    }

    public function testControllerInitFailureUsesCliErrorHandler(): void
    {
        unlink($this->temporaryRoot . '/config/app_options.ini');
        $root = var_export($this->temporaryRoot, true);
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $script = $this->writeScript(<<<PHP
            require $autoload;
            \\controllerframework\\registry\\Registry::instance()->setInitController(
                new \\controllerframework\\controllers\\InitApplicationController($root)
            );
            \\controllerframework\\controllers\\Controller::run();
            PHP);

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script]);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Could not find options file', $stderr);
    }

    private function writeFile(string $relativePath, string $contents): void
    {
        $file = $this->temporaryRoot . '/' . $relativePath;
        file_put_contents($file, $contents);
        $this->temporaryFiles[] = $file;
    }

    private function writeScript(string $body): string
    {
        $file = tempnam(sys_get_temp_dir(), 'controller-lifecycle-script-');
        if ($file === false) {
            throw new RuntimeException('Could not create lifecycle subprocess script.');
        }
        $this->temporaryFiles[] = $file;
        file_put_contents($file, "<?php\n" . $body . "\n");
        return $file;
    }

    private function runProcess(array $command): array
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start lifecycle subprocess.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }
}
