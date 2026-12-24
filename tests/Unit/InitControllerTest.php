<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use controllerframework\controllers\InitApplicationController;

final class InitControllerTest extends TestCase
{
    private string $temporaryRoot;
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $root = tempnam(sys_get_temp_dir(), 'controller-init-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary init root.');
        }
        unlink($root);
        if (!mkdir($root . '/config', 0777, true)) {
            throw new RuntimeException('Could not create temporary init config directory.');
        }
        $this->temporaryRoot = $root;
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        foreach (['/config/app_options.ini', '/controls.xml'] as $relativePath) {
            $file = $this->temporaryRoot . $relativePath;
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

    public function testRejectsMalformedIniAndMissingRequiredSections(): void
    {
        $this->writeConfig("[config\nenvironment = \"production\"\n[globals]\n");
        self::assertStringContainsString('RuntimeException|Could not parse options file:', $this->runInit('InitFrontController'));

        $this->writeConfig("[globals]\n_INIT_CASE = \"missing-config\"\n");
        self::assertStringContainsString('RuntimeException|Missing [config] section', $this->runInit('InitFrontController'));

        $this->writeConfig("[config]\nenvironment = \"production\"\ncontrolsfile = \"/controls.xml\"\n");
        self::assertStringContainsString('RuntimeException|Missing [globals] section', $this->runInit('InitFrontController'));
    }

    public function testRejectsInvalidApplicationRoot(): void
    {
        $root = $this->temporaryRoot . '/does-not-exist';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to determine application root.');
        new InitApplicationController($root);
    }

    public function testApplicationInitializerReportsMissingControlsFile(): void
    {
        $this->writeConfig($this->validConfig());

        self::assertSame(
            'RuntimeException|Check your controls XML file. Could not parse controls file: ' . $this->temporaryRoot . '/controls.xml',
            $this->runInit('InitApplicationController')
        );
    }

    public function testApplicationInitializerRejectsInvalidControlsXmlAndUnknownStatus(): void
    {
        $this->writeConfig($this->validConfig());
        $this->writeControls('<controls><command');
        self::assertStringContainsString('RuntimeException|Check your controls XML file. Could not parse controls file:', $this->runInit('InitApplicationController'));

        $this->writeControls(
            '<controls><command path="/bad"><status value="NOT_A_STATUS" /></command></controls>'
        );
        self::assertSame('Exception|unknown status: NOT_A_STATUS', $this->runInit('InitApplicationController'));
    }

    public function testInitializesCliRequestConfigRootAndCommands(): void
    {
        $this->writeConfig($this->validConfig("[commands]\n/probe = \"ProbeCommand\"\n"));

        $output = $this->runInit('InitFrontController', "\$_SERVER['argv'] = ['init-test', 'path:/probe'];");

        self::assertSame(
            'controllerframework\\registry\\CliRequest|/probe|' . $this->temporaryRoot . '|ProbeCommand|init-marker',
            $output
        );
    }

    public function testInitializesHttpRequestWhenRequestMethodExists(): void
    {
        $this->writeConfig($this->validConfig("[commands]\n/probe = \"ProbeCommand\"\n"));

        $output = $this->runInit(
            'InitFrontController',
            "\$_SERVER['REQUEST_METHOD'] = 'GET';\n\$_SERVER['PATH_INFO'] = '/incoming';\n\$_REQUEST = ['q' => 'value'];"
        );

        self::assertSame(
            'controllerframework\\registry\\HttpRequest|/incoming|' . $this->temporaryRoot . '|ProbeCommand|init-marker|value',
            $output
        );
    }

    private function validConfig(string $extra = ''): string
    {
        return "[config]\nenvironment = \"production\"\ncontrolsfile = \"/controls.xml\"\n\n" .
            "[globals]\n_INIT_TEST_CONSTANT = \"init-marker\"\n\n" . $extra;
    }

    private function writeConfig(string $contents): void
    {
        file_put_contents($this->temporaryRoot . '/config/app_options.ini', $contents);
    }

    private function writeControls(string $contents): void
    {
        file_put_contents($this->temporaryRoot . '/controls.xml', $contents);
    }

    private function runInit(string $initializer, string $serverSetup = ''): string
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $root = var_export($this->temporaryRoot, true);
        $script = $this->writeScript(<<<PHP
            require $autoload;
            set_error_handler(static fn (): bool => true);
            $serverSetup
            try {
                (new \\controllerframework\\controllers\\$initializer($root))->init();
                \$registry = \\controllerframework\\registry\\Registry::instance();
                \$request = \$registry->getRequest();
                \$commands = \$registry->getCommands();
                \$command = \$commands->get('/probe');
                echo get_class(\$request) . '|' . \$request->getPath() . '|'
                    . \$registry->getAppConfig()->get('applicationRoot') . '|'
                    . (\$command ?? '') . '|' . (defined('_INIT_TEST_CONSTANT') ? _INIT_TEST_CONSTANT : '')
                    . (\$request->get('q') !== null ? '|' . \$request->get('q') : '');
            } catch (\\Throwable \$exception) {
                echo get_class(\$exception) . '|' . \$exception->getMessage();
            }
            PHP);

        $process = proc_open([PHP_BINARY, $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start InitController subprocess.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('', $stderr);
        return $stdout;
    }

    private function writeScript(string $body): string
    {
        $file = tempnam(sys_get_temp_dir(), 'controller-init-script-');
        if ($file === false) {
            throw new RuntimeException('Could not create InitController subprocess script.');
        }
        $this->temporaryFiles[] = $file;
        file_put_contents($file, "<?php\n" . $body . "\n");
        return $file;
    }
}
