<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RememberMeTest extends TestCase
{
    private string $temporaryRoot;
    private string $sessionDirectory;
    private string $routerFile;
    private string $serverLog;
    private $serverProcess = null;
    private int $serverPort = 0;

    protected function setUp(): void
    {
        $root = tempnam(sys_get_temp_dir(), 'controller-remember-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary remember-me root.');
        }
        unlink($root);
        if (!mkdir($root . '/logs', 0700, true)) {
            throw new RuntimeException('Could not create temporary remember-me log directory.');
        }
        $this->temporaryRoot = $root;
        $this->sessionDirectory = $root . '/sessions';
        if (!mkdir($this->sessionDirectory, 0700)) {
            throw new RuntimeException('Could not create temporary remember-me session directory.');
        }

        $autoload = var_export(dirname(__DIR__, 2) . '/tests/bootstrap.php', true);
        $rootLiteral = var_export($root . DIRECTORY_SEPARATOR, true);
        $sessionLiteral = var_export($this->sessionDirectory, true);
        $router = str_replace(
            ['__BOOTSTRAP__', '__ROOT__', '__SESSION_PATH__'],
            [$autoload, $rootLiteral, $sessionLiteral],
            <<<'PHP'
                <?php
                require_once __BOOTSTRAP__;
                session_save_path(__SESSION_PATH__);
                \controllerframework\registry\Registry::reset();
                $userInstance = new ReflectionProperty(\controllerframework\sessions\User::class, 'instance');
                $userInstance->setValue(null, null);

                $action = $_GET['action'] ?? '';
                $active = $action === 'inactive' ? '0' : '1';
                \model\Member::$attributes = [
                    'name' => 'Remember',
                    'lastname' => 'Test',
                    'email' => 'remember@example.test',
                    'active' => $active,
                    'role' => 'U',
                ];

                $db = new PDO('sqlite::memory:');
                $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                $db->exec('CREATE TABLE member (id INTEGER PRIMARY KEY, active TEXT NOT NULL)');
                $member = $db->prepare('INSERT INTO member (id, active) VALUES (7, ?)');
                $member->execute([$active]);
                $db->exec('CREATE TABLE remember_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id INTEGER NOT NULL, selector TEXT NOT NULL, token_hash TEXT NOT NULL, expires_at TEXT NOT NULL)');

                $registry = \controllerframework\registry\Registry::instance();
                $registry->setDb($db);
                $registry->setAppConfig(new \controllerframework\controllers\Conf([
                    'applicationRoot' => __ROOT__,
                    'loggingpath' => 'logs',
                ]));

                $selector = str_repeat('a', 24);
                $validator = str_repeat('b', 64);
                $storedSelector = $selector;
                $storedValidator = $validator;
                $expiry = (new DateTimeImmutable('+30 days'))->format('Y-m-d H:i:s');

                if (in_array($action, ['create', 'create-no-remember'], true)) {
                    $db->exec("INSERT INTO remember_tokens (member_id, selector, token_hash, expires_at) VALUES (7, '" . str_repeat('c', 24) . "', 'old-hash', '2099-01-01 00:00:00')");
                    $_COOKIE = [];
                    $manager = new \controllerframework\sessions\LoginManager();
                    $manager->login(7, $action === 'create');
                } else {
                    if (in_array($action, ['valid', 'wrong', 'expired', 'inactive', 'logout'], true)) {
                        $db->prepare('INSERT INTO remember_tokens (member_id, selector, token_hash, expires_at) VALUES (7, ?, ?, ?)')
                            ->execute([$selector, hash('sha256', $validator), $action === 'expired' ? '2000-01-01 00:00:00' : $expiry]);
                    }
                    if ($action === 'logout') {
                        session_start();
                        $_SESSION[APP . '_memberID'] = 7;
                        $manager = new \controllerframework\sessions\LoginManager();
                        $manager->logout();
                    } else {
                        if ($action === 'malformed') {
                            $_COOKIE['controllerframework_remember'] = 'bad-token';
                        } elseif ($action === 'unknown') {
                            $_COOKIE['controllerframework_remember'] = str_repeat('f', 24) . '.' . $validator;
                        } elseif ($action === 'wrong') {
                            $_COOKIE['controllerframework_remember'] = $selector . '.' . str_repeat('d', 64);
                        } else {
                            $_COOKIE['controllerframework_remember'] = $selector . '.' . $validator;
                        }
                        $manager = new \controllerframework\sessions\LoginManager();
                    }
                }

                $tokens = $db->query('SELECT selector, token_hash, expires_at FROM remember_tokens ORDER BY id')->fetchAll();
                $result = [
                    'authenticated' => $manager->getUser() !== null,
                    'memberId' => $manager->getUser()?->getId(),
                    'session' => $_SESSION ?? [],
                    'tokens' => $tokens,
                    'cookiePresent' => isset($_COOKIE['controllerframework_remember']),
                    'suppliedSelector' => $storedSelector,
                    'suppliedValidator' => $storedValidator,
                ];
                header('Content-Type: application/json');
                echo json_encode($result, JSON_THROW_ON_ERROR);
                PHP
        );

        $this->routerFile = tempnam(sys_get_temp_dir(), 'controller-remember-router-') ?: '';
        $this->serverLog = tempnam(sys_get_temp_dir(), 'controller-remember-log-') ?: '';
        if ($this->routerFile === '' || $this->serverLog === '') {
            throw new RuntimeException('Could not create remember-me server files.');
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
        foreach (glob($this->sessionDirectory . '/*') ?: [] as $sessionFile) {
            if (is_file($sessionFile)) {
                unlink($sessionFile);
            }
        }
        $auditLog = $this->temporaryRoot . '/logs/logfile.txt';
        if (is_file($auditLog)) {
            unlink($auditLog);
        }
        foreach ([$this->sessionDirectory, $this->temporaryRoot . '/logs', $this->temporaryRoot] as $directory) {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testLoginCreatesHashedTokenAndSecureCookieAndReplacesExistingToken(): void
    {
        [$status, $headers, $body] = $this->httpGet('/?action=create');
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $status);
        self::assertTrue($result['authenticated']);
        self::assertSame(7, $result['memberId']);
        self::assertTrue($result['session'][APP . '_memberID'] === 7);
        self::assertTrue($result['session']['rememberMe']);
        self::assertCount(1, $result['tokens']);
        self::assertNotSame(str_repeat('c', 24), $result['tokens'][0]['selector']);
        self::assertSame(64, strlen($result['tokens'][0]['token_hash']));
        self::assertGreaterThan(time() + (29 * 86400), strtotime($result['tokens'][0]['expires_at']));

        $cookie = $this->rememberCookieHeader($headers);
        self::assertMatchesRegularExpression('/controllerframework_remember=[a-f0-9]{24}\.[a-f0-9]{64}/', $cookie);
        self::assertStringContainsString('path=/', strtolower($cookie));
        self::assertStringContainsString('secure', strtolower($cookie));
        self::assertStringContainsString('httponly', strtolower($cookie));
        self::assertStringContainsString('samesite=lax', strtolower($cookie));

        $createdCookie = $this->parseRememberCookie($cookie);
        [$selector, $validator] = explode('.', $createdCookie, 2);
        self::assertSame($selector, $result['tokens'][0]['selector']);
        self::assertSame(hash('sha256', $validator), $result['tokens'][0]['token_hash']);
    }

    public function testValidRememberTokenRestoresSessionAndRotatesToken(): void
    {
        $cookie = str_repeat('a', 24) . '.' . str_repeat('b', 64);
        [$status, $headers, $body] = $this->httpGet('/?action=valid', ['Cookie: controllerframework_remember=' . $cookie]);
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $status);
        self::assertTrue($result['authenticated']);
        self::assertSame(7, $result['memberId']);
        self::assertSame('remember', $result['session']['origin']);
        self::assertTrue($result['session']['rememberMe']);
        self::assertCount(1, $result['tokens']);
        self::assertNotSame(str_repeat('a', 24), $result['tokens'][0]['selector']);
        self::assertNotSame(hash('sha256', str_repeat('b', 64)), $result['tokens'][0]['token_hash']);
        self::assertNotSame('', $this->rememberCookieHeader($headers));
    }

    public function testLoginWithoutRememberMeRemovesOldTokenAndDoesNotSetRememberCookie(): void
    {
        [$status, $headers, $body] = $this->httpGet('/?action=create-no-remember');
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $status);
        self::assertTrue($result['authenticated']);
        self::assertFalse($result['session']['rememberMe']);
        self::assertCount(0, $result['tokens']);
        self::assertFalse($result['cookiePresent']);
        self::assertStringContainsString('controllerframework_remember=deleted;', $this->rememberCookieHeader($headers));
    }

    public function testInvalidExpiredAndInactiveRememberTokensAreRejected(): void
    {
        $scenarios = [
            ['malformed', 'bad-token', 0],
            ['unknown', str_repeat('f', 24) . '.' . str_repeat('b', 64), 0],
            ['wrong', str_repeat('a', 24) . '.' . str_repeat('d', 64), 1],
            ['expired', str_repeat('a', 24) . '.' . str_repeat('b', 64), 0],
            ['inactive', str_repeat('a', 24) . '.' . str_repeat('b', 64), 0],
        ];

        foreach ($scenarios as [$action, $cookie, $remainingTokens]) {
            [$status, $headers, $body] = $this->httpGet(
                '/?action=' . $action,
                ['Cookie: controllerframework_remember=' . $cookie]
            );
            $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

            self::assertSame(200, $status, $action);
            self::assertFalse($result['authenticated'], $action);
            self::assertCount($remainingTokens, $result['tokens'], $action);
            self::assertFalse($result['cookiePresent'], $action);
            self::assertStringContainsString('controllerframework_remember=', strtolower($this->rememberCookieHeader($headers)), $action);
        }
    }

    public function testLogoutRemovesRememberTokensAndSession(): void
    {
        [$status, $headers, $body] = $this->httpGet('/?action=logout');
        $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $status);
        self::assertFalse($result['authenticated']);
        self::assertSame([], $result['session']);
        self::assertCount(0, $result['tokens']);
        self::assertStringContainsString('controllerframework_remember=', strtolower($this->rememberCookieHeader($headers)));
    }

    private function startServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException("Could not reserve remember-me test port: $error");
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
            throw new RuntimeException('Could not start remember-me test server.');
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
        throw new RuntimeException('Local remember-me server did not start.');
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

    private function rememberCookieHeader(array $headers): string
    {
        foreach ($headers as $header) {
            if (stripos($header, 'Set-Cookie: controllerframework_remember=') === 0) {
                return $header;
            }
        }
        return '';
    }

    private function parseRememberCookie(string $header): string
    {
        if (!preg_match('/controllerframework_remember=([^;]+)/', $header, $match)) {
            throw new RuntimeException('Remember-me cookie was not set.');
        }
        return $match[1];
    }
}
