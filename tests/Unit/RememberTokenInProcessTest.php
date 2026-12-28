<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Conf;
use controllerframework\registry\Registry;
use controllerframework\sessions\LoginManager;
use controllerframework\sessions\User;
use model\Member;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class RememberTokenInProcessTest extends TestCase
{
    private bool $sessionWasActive;
    private ?array $originalSession;
    private string $originalSessionSavePath;
    private ?string $temporarySessionDirectory = null;
    private array $originalCookie;
    private PDO $db;
    private string $temporaryAuditRoot;

    protected function setUp(): void
    {
        Registry::reset();
        $this->resetUser();
        $this->sessionWasActive = session_status() === PHP_SESSION_ACTIVE;
        $this->originalSession = isset($_SESSION) ? $_SESSION : null;
        $this->originalSessionSavePath = session_save_path();
        $this->originalCookie = $_COOKIE;

        if (!$this->sessionWasActive) {
            $directory = tempnam(sys_get_temp_dir(), 'controller-framework-remember-');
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

        $_SESSION = [];
        $_COOKIE = [];
        Member::$attributes = [
            'name' => 'Remember',
            'lastname' => 'Test',
            'email' => 'remember@example.test',
            'active' => 1,
            'role' => 'U',
        ];

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec('CREATE TABLE member (id INTEGER PRIMARY KEY, active TEXT NOT NULL)');
        $this->db->exec("INSERT INTO member (id, active) VALUES (7, '1')");
        $this->db->exec(
            'CREATE TABLE remember_tokens (' .
            'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
            'member_id INTEGER NOT NULL, ' .
            'selector TEXT NOT NULL, ' .
            'token_hash TEXT NOT NULL, ' .
            'expires_at TEXT NOT NULL)'
        );
        Registry::instance()->setDb($this->db);

        $root = tempnam(sys_get_temp_dir(), 'controller-framework-remember-audit-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary audit root.');
        }
        unlink($root);
        if (!mkdir($root . '/logs', 0700, true)) {
            throw new RuntimeException('Could not create temporary audit log directory.');
        }
        $this->temporaryAuditRoot = $root;
        Registry::instance()->setAppConfig(new Conf([
            'applicationRoot' => $root,
            'loggingpath' => 'logs',
        ]));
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

        $_COOKIE = $this->originalCookie;
        $auditLog = $this->temporaryAuditRoot . '/logs/logfile.txt';
        if (is_file($auditLog)) {
            unlink($auditLog);
        }
        if (is_dir($this->temporaryAuditRoot . '/logs')) {
            rmdir($this->temporaryAuditRoot . '/logs');
        }
        if (is_dir($this->temporaryAuditRoot)) {
            rmdir($this->temporaryAuditRoot);
        }
        if ($this->temporarySessionDirectory !== null && is_dir($this->temporarySessionDirectory)) {
            rmdir($this->temporarySessionDirectory);
        }

        $this->resetUser();
        Registry::reset();
    }

    public function testRememberedLoginStoresOnlyValidatorHashAndRotatesOldToken(): void
    {
        $this->insertToken(7, str_repeat('a', 24), hash('sha256', str_repeat('b', 64)));
        $_SESSION[APP . '_memberID'] = 7;
        $manager = new LoginManager();

        $manager->login(7, true);

        $tokens = $this->db->query('SELECT selector, token_hash, expires_at FROM remember_tokens')->fetchAll();
        self::assertCount(1, $tokens);
        self::assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $tokens[0]['selector']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $tokens[0]['token_hash']);
        self::assertNotSame(str_repeat('a', 24), $tokens[0]['selector']);
        self::assertGreaterThan(time(), strtotime($tokens[0]['expires_at']));
        self::assertTrue($_SESSION['rememberMe']);
        self::assertSame(7, $manager->getUser()?->getId());
    }

    public function testValidRememberTokenCreatesSessionAndRotatesStoredToken(): void
    {
        $selector = str_repeat('a', 24);
        $validator = str_repeat('b', 64);
        $this->insertToken(7, $selector, hash('sha256', $validator));
        $_COOKIE['controllerframework_remember'] = $selector . '.' . $validator;

        $manager = new LoginManager();

        self::assertSame(7, $manager->getUser()?->getId());
        self::assertSame(7, $_SESSION[APP . '_memberID']);
        self::assertSame('remember', $_SESSION['origin']);
        self::assertTrue($_SESSION['rememberMe']);
        $rotated = $this->db->query('SELECT selector, token_hash FROM remember_tokens')->fetch();
        self::assertNotSame($selector, $rotated['selector']);
        self::assertNotSame(hash('sha256', $validator), $rotated['token_hash']);
    }

    public function testMalformedRememberCookieIsRejectedAndCleared(): void
    {
        $_COOKIE['controllerframework_remember'] = 'malformed';

        $manager = new LoginManager();

        self::assertNull($manager->getUser());
        self::assertArrayNotHasKey('controllerframework_remember', $_COOKIE);
        self::assertSame([], $_SESSION);
    }

    public function testExpiredRememberTokenIsDeletedAndRejected(): void
    {
        $selector = str_repeat('a', 24);
        $validator = str_repeat('b', 64);
        $this->insertToken(7, $selector, hash('sha256', $validator), '2000-01-01 00:00:00');
        $_COOKIE['controllerframework_remember'] = $selector . '.' . $validator;

        $manager = new LoginManager();

        self::assertNull($manager->getUser());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM remember_tokens')->fetchColumn());
        self::assertArrayNotHasKey('controllerframework_remember', $_COOKIE);
    }

    public function testInactiveMemberRememberTokenIsDeletedAndRejected(): void
    {
        $this->db->exec("UPDATE member SET active = '0' WHERE id = 7");
        $selector = str_repeat('a', 24);
        $validator = str_repeat('b', 64);
        $this->insertToken(7, $selector, hash('sha256', $validator));
        $_COOKIE['controllerframework_remember'] = $selector . '.' . $validator;

        $manager = new LoginManager();

        self::assertNull($manager->getUser());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM remember_tokens')->fetchColumn());
        self::assertArrayNotHasKey('controllerframework_remember', $_COOKIE);
        self::assertSame([], $_SESSION);
    }

    private function insertToken(int $memberId, string $selector, string $hash, string $expiresAt = '2099-01-01 00:00:00'): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO remember_tokens (member_id, selector, token_hash, expires_at) VALUES (?, ?, ?, ?)'
        );
        $statement->execute([$memberId, $selector, $hash, $expiresAt]);
    }

    private function resetUser(): void
    {
        (new ReflectionProperty(User::class, 'instance'))->setValue(null, null);
    }
}
