<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\registry\Registry;
use controllerframework\sessions\LoginManager;
use controllerframework\sessions\User;
use model\Member;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class LoginManagerPasswordTest extends TestCase
{
    private bool $sessionWasActive;
    private ?array $originalSession;
    private string $originalSessionSavePath;
    private ?string $temporarySessionDirectory = null;
    private PDO $db;
    private LoginManager $loginManager;

    protected function setUp(): void
    {
        Registry::reset();
        $this->resetUser();

        $this->sessionWasActive = session_status() === PHP_SESSION_ACTIVE;
        $this->originalSession = isset($_SESSION) ? $_SESSION : null;
        $this->originalSessionSavePath = session_save_path();

        if (!$this->sessionWasActive) {
            $directory = tempnam(sys_get_temp_dir(), 'controller-framework-password-');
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
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec(
            'CREATE TABLE member (' .
            'id INTEGER PRIMARY KEY, ' .
            'email TEXT NOT NULL, ' .
            'active TEXT NOT NULL, ' .
            'password TEXT NULL' .
            ')'
        );
        $this->db->exec(
            'CREATE TABLE remember_tokens (' .
            'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
            'member_id INTEGER NOT NULL' .
            ')'
        );
        Registry::instance()->setDb($this->db);

        $_SESSION = [APP . '_memberID' => 7];
        $this->loginManager = new LoginManager();

        $insert = $this->db->prepare(
            'INSERT INTO member (id, email, active, password) VALUES (:id, :email, :active, :password)'
        );
        $insert->execute([
            ':id' => 1,
            ':email' => 'active@example.test',
            ':active' => '1',
            ':password' => password_hash('correct-password', PASSWORD_DEFAULT),
        ]);
        $insert->execute([
            ':id' => 2,
            ':email' => 'inactive@example.test',
            ':active' => '0',
            ':password' => password_hash('inactive-password', PASSWORD_DEFAULT),
        ]);
        $insert->execute([
            ':id' => 3,
            ':email' => 'empty-password@example.test',
            ':active' => '1',
            ':password' => '',
        ]);
        $insert->execute([
            ':id' => 4,
            ':email' => 'legacy@example.test',
            ':active' => '1',
            ':password' => $this->legacyHash('legacy-password'),
        ]);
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

    public function testValidateUsernameReturnsOnlyActiveMemberId(): void
    {
        self::assertSame(1, (int) $this->loginManager->validateUsername('active@example.test'));
        self::assertFalse($this->loginManager->validateUsername('inactive@example.test'));
        self::assertFalse($this->loginManager->validateUsername('missing@example.test'));
    }

    public function testValidatesModernPasswordHash(): void
    {
        self::assertTrue($this->loginManager->validatePassword(1, 'correct-password'));
        self::assertFalse($this->loginManager->validatePassword(1, 'wrong-password'));
    }

    public function testModernPasswordHashIsRehashedWhenPolicyChanges(): void
    {
        $oldHash = password_hash('correct-password', PASSWORD_BCRYPT, ['cost' => 4]);
        $statement = $this->db->prepare('UPDATE member SET password = :password WHERE id = 1');
        $statement->execute([':password' => $oldHash]);

        self::assertTrue($this->loginManager->validatePassword(1, 'correct-password'));

        $newHash = $this->readPasswordHash(1);
        self::assertNotSame($oldHash, $newHash);
        self::assertTrue(password_verify('correct-password', $newHash));
    }

    public function testInvalidMemberAndEmptyPasswordReturnFalse(): void
    {
        self::assertFalse($this->loginManager->validatePassword(999, 'any-password'));
        self::assertFalse($this->loginManager->validatePassword(3, 'any-password'));
    }

    public function testSuccessfulLegacyPasswordValidationMigratesHash(): void
    {
        $legacyHash = $this->readPasswordHash(4);

        self::assertTrue($this->loginManager->validatePassword(4, 'legacy-password'));

        $migratedHash = $this->readPasswordHash(4);
        self::assertNotSame($legacyHash, $migratedHash);
        self::assertTrue(password_verify('legacy-password', $migratedHash));
    }

    public function testIncorrectLegacyPasswordDoesNotChangeStoredHash(): void
    {
        $legacyHash = $this->readPasswordHash(4);

        self::assertFalse($this->loginManager->validatePassword(4, 'incorrect-password'));
        self::assertSame($legacyHash, $this->readPasswordHash(4));
    }

    private function legacyHash(string $password): string
    {
        $salt = str_repeat('a', 64);
        $hash = $salt . $password;
        for ($iteration = 0; $iteration < _RAND; $iteration++) {
            $hash = hash('sha256', $hash);
        }

        return $salt . $hash;
    }

    private function readPasswordHash(int $memberId): string
    {
        $statement = $this->db->prepare('SELECT password FROM member WHERE id = :id');
        $statement->execute([':id' => $memberId]);

        return (string) $statement->fetchColumn();
    }

    private function resetUser(): void
    {
        $instance = new ReflectionProperty(User::class, 'instance');
        $instance->setValue(null, null);
    }
}
