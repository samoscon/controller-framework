<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\commands\publicpage\JustShowViewCommand;
use controllerframework\controllers\Command;
use controllerframework\controllers\DefaultCommand;
use controllerframework\controllers\HandleRequestFrontController;
use controllerframework\registry\Registry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FrontControllerTest extends TestCase
{
    private string $temporaryRoot;
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        Registry::reset();
        $root = tempnam(sys_get_temp_dir(), 'controller-front-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary front controller root.');
        }
        unlink($root);
        if (!mkdir($root . '/config', 0777, true)) {
            throw new RuntimeException('Could not create temporary front controller config directory.');
        }
        $this->temporaryRoot = $root;
        $this->writeFile('config/app_options.ini', <<<'INI'
            [config]
            environment = "production"
            controlsfile = "/unused-controls.xml"

            [globals]
            _MAILFROM = "front-test@example.test"
            _MAILFROMNAME = "Front Test"

            [commands]
            /known = "FrontControllerSubprocessCommand"
            INI);
    }

    protected function tearDown(): void
    {
        Registry::reset();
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

    public function testFrontControllerLoadsIniCommandsAndDispatchesKnownPath(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runFrontController('/known');

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('status=1;result=known-command-ran;feedback=FrontControllerSubprocessCommand', $stdout);
        self::assertSame('', $stderr);
    }

    public function testFrontControllerFallsBackToDefaultCommandForUnknownPath(): void
    {
        [$exitCode, $stdout, $stderr] = $this->runFrontController('/missing');

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame(
            'status=2;result=;feedback=path /missing not matched|No command defined for your path. Check your controls.xml file',
            $stdout
        );
        self::assertSame('', $stderr);
    }

    public function testDefaultCommandAndJustShowViewCommandArePublic(): void
    {
        $defaultRequest = new \controllerframework\registry\CliRequest();
        self::assertSame(Command::CMD_ERROR, (new DefaultCommand())->execute($defaultRequest));
        self::assertSame(
            ['No command defined for your path. Check your controls.xml file'],
            $defaultRequest->getFeedback()
        );

        $publicRequest = new \controllerframework\registry\CliRequest();
        self::assertSame(Command::CMD_OK, (new JustShowViewCommand())->execute($publicRequest));
        self::assertSame(Command::CMD_OK, $publicRequest->getCmdStatus());
    }

    private function runFrontController(string $path): array
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $root = var_export($this->temporaryRoot, true);
        $pathLiteral = var_export($path, true);
        $script = $this->writeScript(<<<PHP
            require $autoload;
            class FrontControllerSubprocessCommand extends \\controllerframework\\controllers\\Command {
                public function doExecute(\\controllerframework\\registry\\Request \$request): int {
                    \$request->set('front-result', 'known-command-ran');
                    return self::CMD_OK;
                }
                protected function getLevelOfLoginRequired(): void {
                    \$this->setLoginLevel(new \\controllerframework\\sessions\\NoLoginRequired());
                }
            }
            \$_SERVER['argv'] = ['test', 'path:' . $pathLiteral, 'search=' . $pathLiteral];
            \$registry = \\controllerframework\\registry\\Registry::instance();
            \$registry->setInitController(new \\controllerframework\\controllers\\InitFrontController($root));
            \$registry->setHandleRequestController(new \\controllerframework\\controllers\\HandleRequestFrontController());
            \\controllerframework\\controllers\\Controller::run();
            \$request = \$registry->getRequest();
            echo 'status=' . \$request->getCmdStatus()
                . ';result=' . (\$request->get('front-result') ?? '')
                . ';feedback=' . implode('|', \$request->getFeedback());
            PHP);

        $process = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start Front Controller subprocess.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }

    private function writeFile(string $relativePath, string $contents): void
    {
        $file = $this->temporaryRoot . '/' . $relativePath;
        file_put_contents($file, $contents);
        $this->temporaryFiles[] = $file;
    }

    private function writeScript(string $body): string
    {
        $file = tempnam(sys_get_temp_dir(), 'controller-front-script-');
        if ($file === false) {
            throw new RuntimeException('Could not create Front Controller subprocess script.');
        }
        $this->temporaryFiles[] = $file;
        file_put_contents($file, "<?php\n" . $body . "\n");
        return $file;
    }
}
