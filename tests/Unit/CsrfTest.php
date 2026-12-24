<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\security\Csrf;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CsrfTest extends TestCase
{
    private bool $sessionWasActive;
    private ?array $originalSession;
    private string $originalSessionSavePath;

    protected function setUp(): void
    {
        $this->sessionWasActive = session_status() === PHP_SESSION_ACTIVE;
        $this->originalSession = isset($_SESSION) ? $_SESSION : null;
        $this->originalSessionSavePath = session_save_path();

        if (!$this->sessionWasActive) {
            session_save_path(sys_get_temp_dir());
            session_start();
        }
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        if ($this->sessionWasActive) {
            $_SESSION = $this->originalSession ?? [];
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        unset($_SESSION);
        session_save_path($this->originalSessionSavePath);
    }

    public function testGeneratesAndValidatesSessionToken(): void
    {
        $token = Csrf::getToken();

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        self::assertSame($token, Csrf::getToken());
        self::assertTrue(Csrf::validate($token));
        self::assertFalse(Csrf::validate(null));
        self::assertFalse(Csrf::validate(''));
        self::assertFalse(Csrf::validate('invalid-token'));
    }

    public function testRegeneratesToken(): void
    {
        $oldToken = Csrf::getToken();
        $newToken = Csrf::regenerateToken();

        self::assertNotSame($oldToken, $newToken);
        self::assertFalse(Csrf::validate($oldToken));
        self::assertTrue(Csrf::validate($newToken));
    }

    public function testReplacesMalformedStoredSessionToken(): void
    {
        $_SESSION['controllerframework_csrf_token'] = ['not-a-token'];

        $token = Csrf::getToken();

        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        self::assertSame($token, $_SESSION['controllerframework_csrf_token']);
        self::assertTrue(Csrf::validate($token));

        $_SESSION['controllerframework_csrf_token'] = '';
        $replacement = Csrf::getToken();
        self::assertNotSame('', $replacement);
        self::assertTrue(Csrf::validate($replacement));
    }

    public function testTokenCreationRequiresAnActiveSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        try {
            $this->expectException(RuntimeException::class);
            Csrf::getToken();
        } finally {
            session_start();
            $_SESSION = [];
        }
    }

    public function testTokenRegenerationRequiresAnActiveSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        try {
            $this->expectException(RuntimeException::class);
            Csrf::regenerateToken();
        } finally {
            session_start();
            $_SESSION = [];
        }
    }
}
