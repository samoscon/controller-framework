<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ApplicationDispatchTest extends TestCase
{
    private string $temporaryRoot;
    private string $routerFile;
    private string $serverLog;
    private $serverProcess = null;
    private int $serverPort = 0;

    protected function setUp(): void
    {
        $root = tempnam(sys_get_temp_dir(), 'controller-dispatch-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary dispatch root.');
        }
        unlink($root);
        if (!mkdir($root . '/templates', 0777, true)) {
            throw new RuntimeException('Could not create temporary dispatch templates.');
        }
        $this->temporaryRoot = $root;
        file_put_contents($root . '/templates/success.php', "<?php echo 'success:' . \$request->get('marker');");
        file_put_contents($root . '/templates/default.php', "<?php echo 'fallback:' . \$request->get('marker');");
        file_put_contents(
            $root . '/templates/errorView.php',
            "<?php echo 'error-view:' . \$request->get('errorcode') . ':' . (\$request->get('marker') ?? 'not-executed');"
        );

        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $rootLiteral = var_export($root . DIRECTORY_SEPARATOR, true);
        $router = str_replace(
            ['__AUTOLOAD__', '__ROOT__'],
            [$autoload, $rootLiteral],
            <<<'PHP'
                <?php
                require __AUTOLOAD__;

                class DispatchSuccessCommand extends \controllerframework\controllers\Command {
                    public function doExecute(\controllerframework\registry\Request $request): int {
                        $request->set('marker', 'ran');
                        return self::CMD_OK;
                    }
                    protected function getLevelOfLoginRequired(): void {
                        $this->setLoginLevel(new \controllerframework\sessions\NoLoginRequired());
                    }
                }

                class DispatchErrorCommand extends \controllerframework\controllers\Command {
                    public function doExecute(\controllerframework\registry\Request $request): int {
                        $request->set('marker', 'ran');
                        return self::CMD_ERROR;
                    }
                    protected function getLevelOfLoginRequired(): void {
                        $this->setLoginLevel(new \controllerframework\sessions\NoLoginRequired());
                    }
                }

                class DispatchDeniedLogin extends \controllerframework\sessions\Login {
                    public function validate(): bool { return false; }
                }

                class DispatchDeniedCommand extends \controllerframework\controllers\Command {
                    public function doExecute(\controllerframework\registry\Request $request): int {
                        $request->set('marker', 'must-not-run');
                        return self::CMD_OK;
                    }
                    protected function getLevelOfLoginRequired(): void {
                        $this->setLoginLevel(new DispatchDeniedLogin());
                    }
                }

                $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
                $_SERVER['PATH_INFO'] = $path;
                \controllerframework\registry\Registry::reset();
                $registry = \controllerframework\registry\Registry::instance();
                $registry->setAppConfig(new \controllerframework\controllers\Conf([
                    'applicationRoot' => __ROOT__,
                    'templatepath' => 'templates/',
                ]));

                $commands = new \controllerframework\controllers\Conf();
                $success = new \controllerframework\controllers\RenderComponentDescriptor('/success', DispatchSuccessCommand::class);
                $success->setRenderer(\controllerframework\controllers\Command::CMD_OK, new \controllerframework\controllers\ViewRenderComponent('success'));
                $commands->set('/success', $success);

                $fallback = new \controllerframework\controllers\RenderComponentDescriptor('/fallback', DispatchErrorCommand::class);
                $fallback->setRenderer(\controllerframework\controllers\Command::CMD_DEFAULT, new \controllerframework\controllers\ViewRenderComponent('default'));
                $commands->set('/fallback', $fallback);

                $denied = new \controllerframework\controllers\RenderComponentDescriptor('/secure', DispatchDeniedCommand::class);
                $commands->set('/secure', $denied);
                $registry->setCommands($commands);

                $request = new \controllerframework\registry\HttpRequest();
                (new \controllerframework\controllers\HandleRequestApplicationController())->handleRequest($request);
                PHP
        );

        $this->routerFile = tempnam(sys_get_temp_dir(), 'controller-dispatch-router-') ?: '';
        $this->serverLog = tempnam(sys_get_temp_dir(), 'controller-dispatch-log-') ?: '';
        if ($this->routerFile === '' || $this->serverLog === '') {
            throw new RuntimeException('Could not create dispatch server files.');
        }
        file_put_contents($this->routerFile, $router);
        $this->startServer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->serverProcess)) {
            proc_terminate($this->serverProcess);
            proc_close($this->serverProcess);
        }
        foreach ([$this->routerFile, $this->serverLog] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }
        foreach (['success.php', 'default.php', 'errorView.php'] as $name) {
            $file = $this->temporaryRoot . '/templates/' . $name;
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->temporaryRoot . '/templates')) {
            rmdir($this->temporaryRoot . '/templates');
        }
        if (is_dir($this->temporaryRoot)) {
            rmdir($this->temporaryRoot);
        }
    }

    public function testHandlerExecutesCommandBeforeMatchingRenderer(): void
    {
        [$status, , $body] = $this->httpGet('/success');

        self::assertSame(200, $status, $body . "\n" . file_get_contents($this->serverLog));
        self::assertSame('success:ran', $body);
    }

    public function testHandlerUsesStatusZeroRendererAsFallback(): void
    {
        [$status, , $body] = $this->httpGet('/fallback');

        self::assertSame(200, $status, $body . "\n" . file_get_contents($this->serverLog));
        self::assertSame('fallback:ran', $body);
    }

    public function testDeniedCommandSetsOriginalPathCookieAndUsesErrorViewFallback(): void
    {
        [$status, $headers, $body] = $this->httpGet('/secure?id=42&token=token-abc');

        self::assertSame(200, $status, $body . "\n" . file_get_contents($this->serverLog));
        self::assertSame('error-view:NoValidLogin:not-executed', $body);
        $cookieHeaders = array_values(array_filter($headers, static fn (string $header): bool => str_starts_with(strtolower($header), 'set-cookie: originalpath=')));
        self::assertCount(1, $cookieHeaders, implode("\n", $headers) . "\n" . file_get_contents($this->serverLog));
        self::assertStringContainsString('originalPath=%2Fsecure%3Fid%3D42%26token%3Dtoken-abc', $cookieHeaders[0]);
    }

    private function startServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("Could not reserve local dispatch port: $error");
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->serverPort = (int) substr(strrchr((string) $address, ':'), 1);
        $this->serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->serverPort, $this->routerFile],
            [0 => ['pipe', 'r'], 1 => ['file', $this->serverLog, 'a'], 2 => ['file', $this->serverLog, 'a']],
            $pipes
        );
        if (!is_resource($this->serverProcess)) {
            throw new RuntimeException('Could not start local dispatch server.');
        }
        fclose($pipes[0]);
        $deadline = microtime(true) + 3;
        do {
            $connection = @stream_socket_client('tcp://127.0.0.1:' . $this->serverPort, $errno, $error, 0.05);
            if (is_resource($connection)) {
                fclose($connection);
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('Local dispatch server did not start.');
    }

    private function httpGet(string $path): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 3]]);
        $body = file_get_contents('http://127.0.0.1:' . $this->serverPort . $path, false, $context);
        $headers = $http_response_header ?? [];
        preg_match('/HTTP\/\S+\s+(\d+)/', $headers[0] ?? '', $match);
        return [(int) ($match[1] ?? 0), $headers, $body === false ? '' : $body];
    }
}
