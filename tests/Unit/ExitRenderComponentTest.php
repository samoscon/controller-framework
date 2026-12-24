<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExitRenderComponentTest extends TestCase
{
    private array $temporaryFiles = [];
    private $serverProcess = null;
    private int $serverPort = 0;
    private string $serverLog = '';

    protected function tearDown(): void
    {
        if (is_resource($this->serverProcess)) {
            proc_terminate($this->serverProcess);
            proc_close($this->serverProcess);
        }
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testDownloadProducesCsvAndHttpDownloadHeaders(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $router = $this->writeScript(<<<PHP
            require $autoload;
            \$request = new \\controllerframework\\registry\\CliRequest();
            \$request->set('filename', 'members.csv');
            \$request->set('columnNames', 'name;email');
            \$request->set('results', [['Ada', 'ada@example.test'], ['Lin', 'lin@example.test']]);
            (new \\controllerframework\\controllers\\DownloadRenderComponent())->render(\$request);
            echo 'after-download';
            PHP);

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $router]);
        self::assertSame(0, $exitCode, $stderr);
        self::assertSame("name;email\nAda;ada@example.test\nLin;lin@example.test\n", $stdout);

        $this->startHttpServer($this->writeScript(<<<PHP
            require $autoload;
            \$path = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
            if (\$path === '/download') {
                \$request = new \\controllerframework\\registry\\CliRequest();
                \$request->set('filename', 'members.csv');
                \$request->set('columnNames', 'name;email');
                \$request->set('results', [['Ada', 'ada@example.test']]);
                (new \\controllerframework\\controllers\\DownloadRenderComponent())->render(\$request);
            }
            PHP));

        [$status, $headers, $body] = $this->httpGet('/download');
        self::assertSame(200, $status);
        self::assertStringContainsString('content-type: text/csv', strtolower(implode("\n", $headers)));
        self::assertStringContainsString('filename="members.csv"', implode("\n", $headers));
        self::assertSame("name;email\nAda;ada@example.test\n", $body);
    }

    public function testDownloadSetsSafeFilenameForSpecialCharacters(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $filename = var_export("résumé\"\r\nX-Injection: yes.csv", true);
        $router = $this->writeScript(<<<PHP
            require $autoload;
            \$request = new \\controllerframework\\registry\\CliRequest();
            \$request->set('filename', $filename);
            \$request->set('columnNames', 'name');
            \$request->set('results', [['Ada']]);
            (new \\controllerframework\\controllers\\DownloadRenderComponent())->render(\$request);
            PHP);
        $this->startHttpServer($router);

        [$status, $headers, $body] = $this->httpGet('/download');
        $headerText = implode("\n", $headers);

        self::assertSame(200, $status, $headerText . "\n" . $body . "\n" . $this->serverDiagnostics());
        self::assertStringContainsString('content-type: text/csv', strtolower($headerText));
        self::assertStringContainsString('filename="r__sum___X-Injection__yes.csv"', $headerText);
        self::assertStringContainsString("filename*=UTF-8''", $headerText);
        self::assertStringNotContainsString('X-Injection: yes.csv', $headerText);
        self::assertSame("name\nAda\n", $body);
    }

    public function testForwardBuildsLocationAndHonorsOriginalPathCookie(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $router = $this->writeScript(<<<PHP
            require $autoload;
            \\controllerframework\\registry\\Registry::instance()->setAppConfig(
                new \\controllerframework\\controllers\\Conf(['forwardpath' => '/base/'])
            );
            \$request = new \\controllerframework\\registry\\HttpRequest();
            \$request->set('forwardqueryparams', \$_GET);
            (new \\controllerframework\\controllers\\ForwardRenderComponent('next'))->render(\$request);
            echo 'after-forward';
            PHP);
        $this->startHttpServer($router);

        [$status, $headers, $body] = $this->httpGet('/forward?x=one&y=two');
        self::assertSame(302, $status, implode("\n", $headers) . "\n" . $body . "\n" . $this->serverDiagnostics());
        self::assertContains('Location: /base/next?x=one&y=two', $headers);

        [$status, $headers] = $this->httpGet('/forward?x=ignored', ['Cookie: originalPath=/return?token=abc']);
        self::assertSame(302, $status);
        self::assertContains('Location: /base//return?token=abc', $headers);
    }

    public function testNoRenderExitsBeforeFollowingCodeRuns(): void
    {
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $script = $this->writeScript(<<<PHP
            require $autoload;
            echo 'before-render';
            (new \\controllerframework\\controllers\\NoRenderRenderComponent())->render(
                new \\controllerframework\\registry\\CliRequest()
            );
            echo 'after-render';
            PHP);

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script]);
        self::assertSame(0, $exitCode, $stderr);
        self::assertSame('before-render', $stdout);
    }

    private function writeScript(string $body): string
    {
        $file = tempnam(sys_get_temp_dir(), 'controller-render-subprocess-');
        if ($file === false) {
            throw new RuntimeException('Could not create render subprocess script.');
        }
        $this->temporaryFiles[] = $file;
        file_put_contents($file, "<?php\n" . $body . "\n");
        return $file;
    }

    private function startHttpServer(string $router): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("Could not reserve local HTTP test port: $error");
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->serverPort = (int) substr(strrchr((string) $address, ':'), 1);
        $this->serverLog = tempnam(sys_get_temp_dir(), 'controller-render-server-log-') ?: '';
        if ($this->serverLog !== '') {
            $this->temporaryFiles[] = $this->serverLog;
        }
        $this->serverProcess = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->serverPort, $router],
            [0 => ['pipe', 'r'], 1 => ['file', $this->serverLog, 'a'], 2 => ['file', $this->serverLog, 'a']],
            $pipes
        );
        if (!is_resource($this->serverProcess)) {
            throw new RuntimeException('Could not start local HTTP test server.');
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
        throw new RuntimeException('Local HTTP test server did not start.');
    }

    private function httpGet(string $path, array $headers = []): array
    {
        $context = stream_context_create(['http' => [
            'ignore_errors' => true,
            'timeout' => 3,
            'follow_location' => 0,
            'header' => implode("\r\n", $headers),
        ]]);
        $body = file_get_contents('http://127.0.0.1:' . $this->serverPort . $path, false, $context);
        $responseHeaders = $http_response_header ?? [];
        preg_match('/HTTP\/\S+\s+(\d+)/', $responseHeaders[0] ?? '', $match);
        return [(int) ($match[1] ?? 0), $responseHeaders, $body === false ? '' : $body];
    }

    private function runProcess(array $command): array
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start render subprocess.');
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
