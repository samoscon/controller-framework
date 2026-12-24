<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\audit\AuditableItem;
use controllerframework\audit\AuditableItemTrait;
use controllerframework\audit\AuditTrace;
use controllerframework\controllers\Conf;
use controllerframework\registry\Registry;
use controllerframework\sessions\User;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class AuditTraceFixture implements AuditableItem
{
    use AuditableItemTrait;
}

final class AuditTraceTest extends TestCase
{
    private string $temporaryRoot;
    private ?array $originalSession;

    protected function setUp(): void
    {
        Registry::reset();
        $this->resetUser();
        $this->originalSession = isset($_SESSION) ? $_SESSION : null;
        $_SESSION = [];

        $root = tempnam(sys_get_temp_dir(), 'controller-framework-audit-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary audit directory.');
        }
        unlink($root);
        if (!mkdir($root . DIRECTORY_SEPARATOR . 'logs', 0777, true)) {
            throw new RuntimeException('Could not create temporary audit log directory.');
        }

        $this->temporaryRoot = $root;
        Registry::instance()->setAppConfig(new Conf([
            'applicationRoot' => $this->temporaryRoot,
            'loggingpath' => 'logs',
        ]));
    }

    protected function tearDown(): void
    {
        $logFile = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'logfile.txt';
        if (is_file($logFile)) {
            unlink($logFile);
        }
        $logDirectory = dirname($logFile);
        if (is_dir($logDirectory)) {
            rmdir($logDirectory);
        }
        if (is_dir($this->temporaryRoot)) {
            rmdir($this->temporaryRoot);
        }

        if ($this->originalSession === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $this->originalSession;
        }

        $this->resetUser();
        Registry::reset();
    }

    public function testWritesAuditEntryToConfiguredLogFile(): void
    {
        $_SESSION[APP . '_memberID'] = 7;
        $item = new AuditTraceFixture();

        (new AuditTrace())->notify($item, 'changed |description; ');

        $logFile = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'logfile.txt';
        self::assertFileExists($logFile);
        $contents = file_get_contents($logFile);
        self::assertIsString($contents);
        self::assertStringContainsString('Test User |', $contents);
        self::assertStringContainsString(AuditTraceFixture::class . ' |', $contents);
        self::assertStringContainsString('changed |description;', $contents);
    }

    public function testAuditTraceSkipsWriteWhenLoggingPathMissing(): void
    {
        $errorLog = tempnam(sys_get_temp_dir(), 'controller-audit-error-');
        self::assertIsString($errorLog);
        $originalErrorLog = ini_get('error_log');
        ini_set('error_log', $errorLog);
        Registry::instance()->setAppConfig(new Conf([
            'applicationRoot' => $this->temporaryRoot,
            'loggingpath' => '',
        ]));

        try {
            (new AuditTrace())->notify(new AuditTraceFixture(), 'no-path');
        } finally {
            if ($originalErrorLog !== false) {
                ini_set('error_log', $originalErrorLog);
            }
        }

        self::assertFileDoesNotExist($this->temporaryRoot . DIRECTORY_SEPARATOR . 'logfile.txt');
        self::assertStringContainsString('loggingpath is not configured', (string) file_get_contents($errorLog));
        unlink($errorLog);
    }

    public function testAuditTraceUsesUnknownUserWhenNoSessionUser(): void
    {
        $_SESSION = [];
        $this->resetUser();
        (new AuditTrace())->notify(new AuditTraceFixture(), 'anonymous');

        $logFile = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'logfile.txt';
        self::assertStringContainsString('Onbekend |', (string) file_get_contents($logFile));
    }

    public function testAuditableTraitFormatsFunctionArguments(): void
    {
        $_SESSION[APP . '_memberID'] = 7;
        (new AuditTraceFixture())->notifyAuditTrace('changeRole', ['member-7', 'admin']);

        $logFile = $this->temporaryRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'logfile.txt';
        self::assertStringContainsString('changeRole |member-7; admin;', (string) file_get_contents($logFile));
    }

    private function resetUser(): void
    {
        $instance = new ReflectionProperty(User::class, 'instance');
        $instance->setValue(null, null);
    }
}
