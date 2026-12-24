<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ErrorHandlerTest extends TestCase
{
    private array $temporaryFiles = [];
    private $serverProcess = null;
    private int $serverPort = 0;
    private string $serverLog = '';

    protected function tearDown(): void
    {
        $this->stopServer();
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testCliExceptionHandlerWritesToStderrAndExitsNonzero(): void
    {
        $script = $this->writeScript(
            'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';' . PHP_EOL .
            '\\controllerframework\\error\\ErrorHandler::register();' . PHP_EOL .
            'throw new \\RuntimeException("cli-test-error");'
        );

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script]);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('cli-test-error', $stderr);
    }

    public function testProductionAndDevelopmentHttpResponses(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->startServer($this->writeScript(<<<PHP
            require $autoload;
            if (!defined('_MAILFROM')) {
                define('_MAILFROM', 'support@example.test');
            }
            \\controllerframework\\error\\ErrorHandler::setEnvironment(\$_GET['environment'] ?? 'production');
            \\controllerframework\\error\\ErrorHandler::handleException(
                new RuntimeException(\$_GET['message'] ?? 'secret <script>alert("x")</script>')
            );
            PHP));

        [$status, $headers, $body] = $this->httpGet('/?environment=production&message=private-detail');
        self::assertSame(500, $status);
        self::assertStringContainsString('support@example.test', $body, implode("\n", $headers) . "\n" . $this->serverDiagnostics());
        self::assertStringNotContainsString('private-detail', $body);

        [$status, , $body] = $this->httpGet('/?environment=development&message=' . rawurlencode('<script>unsafe</script>'));
        self::assertSame(500, $status);
        self::assertStringContainsString('&lt;script&gt;unsafe&lt;/script&gt;', $body);
        self::assertStringNotContainsString('<script>unsafe</script>', $body);
        self::assertStringContainsString('Bestand:', $body);
        self::assertStringContainsString('Regel:', $body);
    }

    public function testRegisteredErrorHandlerConvertsPhpWarning(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $script = $this->writeScript(<<<PHP
            require $autoload;
            \\controllerframework\\error\\ErrorHandler::register();
            trigger_error('registered-warning', E_USER_WARNING);
            PHP);

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script]);

        self::assertSame(1, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('ErrorException', $stderr);
        self::assertStringContainsString('registered-warning', $stderr);
    }

    public function testExceptionHandlerHandlesErrorAndRuntimeException(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->startServer($this->writeScript(<<<PHP
            require $autoload;
            if (!defined('_MAILFROM')) {
                define('_MAILFROM', 'support@example.test');
            }
            \\controllerframework\\error\\ErrorHandler::setEnvironment('development');
            \$exception = (\$_GET['type'] ?? 'error') === 'error'
                ? new \\Error('engine-error')
                : new \\RuntimeException('runtime-error');
            \\controllerframework\\error\\ErrorHandler::handleException(\$exception);
            PHP));

        [$status, , $errorBody] = $this->httpGet('/?type=error');
        self::assertSame(500, $status);
        self::assertStringContainsString('engine-error', $errorBody);

        [$status, , $runtimeBody] = $this->httpGet('/?type=runtime');
        self::assertSame(500, $status);
        self::assertStringContainsString('runtime-error', $runtimeBody);
    }

    public function testMissingEnvironmentUsesSafeErrorResponse(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $this->startServer($this->writeScript(<<<PHP
            require $autoload;
            if (!defined('_MAILFROM')) {
                define('_MAILFROM', 'support@example.test');
            }
            \\controllerframework\\error\\ErrorHandler::handleException(
                new RuntimeException('private-detail')
            );
            PHP));

        [$status, , $body] = $this->httpGet('/');

        self::assertSame(500, $status);
        self::assertStringContainsString('support@example.test', $body);
        self::assertStringNotContainsString('private-detail', $body);
    }

    private function writeScript(string $body): string
    {
        $file = tempnam(sys_get_temp_dir(), 'controller-error-');
        if ($file === false) {
            throw new RuntimeException('Could not create ErrorHandler subprocess script.');
        }
        $this->temporaryFiles[] = $file;
        file_put_contents($file, "<?php\n" . $body . "\n");
        return $file;
    }

    private function startServer(string $router): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("Could not reserve local test port: $error");
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->serverPort = (int) substr(strrchr((string) $address, ':'), 1);
        $this->serverLog = tempnam(sys_get_temp_dir(), 'controller-error-server-log-') ?: '';
        if ($this->serverLog !== '') {
            $this->temporaryFiles[] = $this->serverLog;
        }
        $this->serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->serverPort, $router],
            [0 => ['pipe', 'r'], 1 => ['file', $this->serverLog, 'a'], 2 => ['file', $this->serverLog, 'a']],
            $pipes
        );
        if (!is_resource($this->serverProcess)) {
            throw new RuntimeException('Could not start local PHP test server.');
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

        throw new RuntimeException('Local PHP test server did not start.');
    }

    private function stopServer(): void
    {
        if (is_resource($this->serverProcess)) {
            proc_terminate($this->serverProcess);
            proc_close($this->serverProcess);
            $this->serverProcess = null;
        }
    }

    private function httpGet(string $path): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 3]]);
        $body = file_get_contents('http://127.0.0.1:' . $this->serverPort . $path, false, $context);
        $headers = $http_response_header ?? [];
        preg_match('/HTTP\/\S+\s+(\d+)/', $headers[0] ?? '', $match);
        return [(int) ($match[1] ?? 0), $headers, $body === false ? '' : $body];
    }

    private function runProcess(array $command): array
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start subprocess.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stdout, $stderr];
    }

    private function serverDiagnostics(): string
    {
        return $this->serverLog !== '' ? (string) file_get_contents($this->serverLog) : '';
    }
}
