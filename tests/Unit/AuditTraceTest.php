<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\audit\AuditableItem;
use controllerframework\audit\AuditTrace;
use controllerframework\controllers\Conf;
use controllerframework\registry\Registry;
use controllerframework\sessions\User;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class AuditTraceFixture implements AuditableItem
{
    public function notifyAuditTrace(string $functionname, array $arglist = []): void
    {
    }
}

final class AuditTraceTest extends TestCase
{
    private string $temporaryRoot;

    protected function setUp(): void
    {
        Registry::reset();
        $this->resetUser();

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

        $this->resetUser();
        Registry::reset();
    }

    public function testWritesAuditEntryToConfiguredLogFile(): void
    {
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

    private function resetUser(): void
    {
        $instance = new ReflectionProperty(User::class, 'instance');
        $instance->setValue(null, null);
    }
}
