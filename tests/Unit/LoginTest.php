<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\registry\Registry;
use controllerframework\sessions\AdminLogin;
use controllerframework\sessions\NoLoginRequired;
use controllerframework\sessions\User;
use controllerframework\sessions\UserLogin;
use model\Member;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class LoginTest extends TestCase
{
    private bool $sessionWasActive;
    private ?array $originalSession;
    private string $originalSessionSavePath;
    private ?string $temporarySessionDirectory = null;
    private PDO $db;

    protected function setUp(): void
    {
        Registry::reset();
        $this->resetUser();
        Member::$attributes = [
            'name' => 'Test',
            'lastname' => 'User',
            'active' => 1,
            'role' => 'A',
        ];

        $this->sessionWasActive = session_status() === PHP_SESSION_ACTIVE;
        $this->originalSession = isset($_SESSION) ? $_SESSION : null;
        $this->originalSessionSavePath = session_save_path();

        if (!$this->sessionWasActive) {
            $directory = tempnam(sys_get_temp_dir(), 'controller-framework-session-');
            if ($directory === false) {
                throw new RuntimeException('Could not create temporary session path.');
            }
            unlink($directory);
            if (!mkdir($directory, 0700)) {
                throw new RuntimeException('Could not create temporary session directory.');
            }

            $this->temporarySessionDirectory = $directory;
            session_save_path($directory);
            if (!session_start()) {
                throw new RuntimeException('Could not start temporary PHP session.');
            }
        }

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec(
            'CREATE TABLE remember_tokens (' .
            'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
            'member_id INTEGER NOT NULL' .
            ')'
        );
        Registry::instance()->setDb($this->db);

        $_SESSION = [
            APP . '_memberID' => 7,
            'lastActive' => time(),
            'rememberMe' => false,
        ];
    }

    protected function tearDown(): void
    {
        if ($this->sessionWasActive) {
            $_SESSION = $this->originalSession ?? [];
        } else {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            unset($_SESSION);
            session_save_path($this->originalSessionSavePath);
        }

        if ($this->temporarySessionDirectory !== null && is_dir($this->temporarySessionDirectory)) {
            rmdir($this->temporarySessionDirectory);
        }

        $this->resetUser();
        Registry::reset();
    }

    public function testNoLoginRequiredAlwaysValidates(): void
    {
        self::assertTrue((new NoLoginRequired())->validate());
    }

    public function testUserLoginAllowsActiveMemberAndRefreshesActivity(): void
    {
        $_SESSION['lastActive'] = time() - (59 * 60);

        self::assertTrue((new UserLogin())->validate());
        self::assertGreaterThan(time() - 2, $_SESSION['lastActive']);
    }

    public function testUserLoginRejectsInactiveMemberAndLogsOut(): void
    {
        Member::$attributes['active'] = 0;

        self::assertFalse((new UserLogin())->validate());
        self::assertSame([], $_SESSION);
        self::assertNull(Registry::instance()->getLoginManager()->getUser());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testUserLoginRejectsActivityOlderThanOneHour(): void
    {
        $_SESSION['lastActive'] = time() - (61 * 60);

        self::assertFalse((new UserLogin())->validate());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testAdminLoginAllowsActiveAdministrator(): void
    {
        self::assertTrue((new AdminLogin())->validate());
    }

    public function testAdminLoginRejectsMemberWithoutAdministratorRole(): void
    {
        Member::$attributes['role'] = 'U';

        self::assertFalse((new AdminLogin())->validate());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testAdminLoginRejectsActivityOlderThanFifteenMinutes(): void
    {
        $_SESSION['lastActive'] = time() - (16 * 60);

        self::assertFalse((new AdminLogin())->validate());
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testRememberMeAllowsExpiredActivityForActiveAdministrator(): void
    {
        $_SESSION['lastActive'] = time() - (2 * 60 * 60);
        $_SESSION['rememberMe'] = true;

        self::assertTrue((new AdminLogin())->validate());
        self::assertSame(time() - (2 * 60 * 60), $_SESSION['lastActive']);
    }

    private function resetUser(): void
    {
        $instance = new ReflectionProperty(User::class, 'instance');
        $instance->setValue(null, null);
    }
}
