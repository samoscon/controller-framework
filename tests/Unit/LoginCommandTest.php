<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\commands\login\ChangePasswordCommand;
use controllerframework\commands\login\ConfirmPasswordCommand;
use controllerframework\commands\login\InitiatePasswordCommand;
use controllerframework\commands\login\LogoutCommand;
use controllerframework\controllers\Command;
use controllerframework\controllers\Conf;
use controllerframework\registry\CliRequest;
use controllerframework\registry\Registry;
use controllerframework\security\Csrf;
use controllerframework\sessions\User;
use model\Member;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class LoginCommandTest extends TestCase
{
    private bool $sessionWasActive;
    private ?array $originalSession;
    private string $originalSessionSavePath;
    private ?string $temporarySessionDirectory = null;
    private string $originalRoot;
    private array $originalServer;
    private array $originalRequest;
    private array $originalCookie;
    private string $temporaryRoot;
    private PDO $db;

    protected function setUp(): void
    {
        Registry::reset();
        $this->resetUser();
        Member::$attributes = [
            'name' => 'Test',
            'lastname' => 'User',
            'email' => 'member@example.test',
            'active' => 1,
            'role' => 'U',
            'ownpwd' => 0,
        ];

        $this->originalServer = $_SERVER;
        $this->originalRequest = $_REQUEST;
        $this->originalCookie = $_COOKIE;
        $this->sessionWasActive = session_status() === PHP_SESSION_ACTIVE;
        $this->originalSession = isset($_SESSION) ? $_SESSION : null;
        $this->originalSessionSavePath = session_save_path();

        if (!$this->sessionWasActive) {
            $directory = tempnam(sys_get_temp_dir(), 'controller-framework-command-session-');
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

        $_SESSION = [
            APP . '_memberID' => 7,
            'lastActive' => time(),
            'rememberMe' => false,
        ];
        $_COOKIE = [];

        $root = tempnam(sys_get_temp_dir(), 'controller-framework-command-');
        if ($root === false) {
            throw new RuntimeException('Could not create temporary command directory.');
        }
        unlink($root);
        if (!mkdir($root . DIRECTORY_SEPARATOR . 'logs', 0777, true)) {
            throw new RuntimeException('Could not create temporary command log directory.');
        }
        $this->temporaryRoot = $root;
        $this->originalRoot = $root;

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->db->exec(
            'CREATE TABLE member (' .
            'id INTEGER PRIMARY KEY, ' .
            'description TEXT NOT NULL DEFAULT "", ' .
            'classification TEXT NULL, ' .
            'parent_id INTEGER NULL, ' .
            'name TEXT NOT NULL, ' .
            'lastname TEXT NOT NULL DEFAULT "User", ' .
            'firstname TEXT NULL, ' .
            'email TEXT NOT NULL, ' .
            'password TEXT NULL, ' .
            'ownpwd INTEGER NOT NULL DEFAULT 0, ' .
            'active TEXT NOT NULL, ' .
            'role TEXT NOT NULL, ' .
            'subscriptionuntil TEXT NULL' .
            ')'
        );
        $this->db->exec(
            'CREATE TABLE remember_tokens (' .
            'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
            'member_id INTEGER NOT NULL' .
            ')'
        );
        $insert = $this->db->prepare(
            'INSERT INTO member (id, name, lastname, email, password, ownpwd, active, role) ' .
            'VALUES (7, :name, :lastname, :email, :password, 0, "1", "U")'
        );
        $insert->execute([
            ':name' => 'Test',
            ':lastname' => 'User',
            ':email' => 'member@example.test',
            ':password' => password_hash('old-password', PASSWORD_DEFAULT),
        ]);

        $config = new Conf([
            'applicationRoot' => $this->temporaryRoot,
            'loggingpath' => 'logs',
            'mailenabled' => 'N',
        ]);
        Registry::instance()->setDb($this->db);
        Registry::instance()->setAppConfig($config);
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->originalServer;
        $_REQUEST = $this->originalRequest;
        $_COOKIE = $this->originalCookie;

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

        $logFile = $this->originalRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'logfile.txt';
        if (is_file($logFile)) {
            unlink($logFile);
        }
        $logDirectory = dirname($logFile);
        if (is_dir($logDirectory)) {
            rmdir($logDirectory);
        }
        if (is_dir($this->originalRoot)) {
            rmdir($this->originalRoot);
        }

        $this->resetUser();
        Registry::reset();
    }

    public function testConfirmPasswordReturnsDefaultForGetAndOkForPost(): void
    {
        $command = new ConfirmPasswordCommand();

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $getRequest = $this->request();
        self::assertSame(Command::CMD_DEFAULT, $command->execute($getRequest));
        self::assertSame(Command::CMD_DEFAULT, $getRequest->getCmdStatus());

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $postRequest = $this->request();
        self::assertSame(Command::CMD_OK, $command->execute($postRequest));
        self::assertSame(Command::CMD_OK, $postRequest->getCmdStatus());
    }

    public function testLogoutCommandClearsSessionAndReturnsOk(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request();

        self::assertSame(Command::CMD_OK, (new LogoutCommand())->execute($request));
        self::assertSame(Command::CMD_OK, $request->getCmdStatus());
        self::assertSame([], $_SESSION);
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testChangePasswordRejectsInvalidCsrfTokenWithoutUpdatingPassword(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request([
            'csrf_token' => 'invalid-token',
            'password' => 'new-password',
            'password2' => 'new-password',
        ]);

        self::assertSame(Command::CMD_ERROR, (new ChangePasswordCommand())->execute($request));
        self::assertSame('InvalidCsrfToken', $request->get('errorcode'));
        self::assertTrue(password_verify('old-password', $this->readPassword()));
    }

    public function testChangePasswordReportsMismatchedValuesWithoutUpdatingPassword(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request([
            'csrf_token' => Csrf::getToken(),
            'password' => 'new-password',
            'password2' => 'different-password',
        ]);

        self::assertSame(Command::CMD_DEFAULT, (new ChangePasswordCommand())->execute($request));
        self::assertFalse($request->get('passwordIsValid'));
        self::assertFalse($request->get('passwordIsEmpty'));
        self::assertTrue(password_verify('old-password', $this->readPassword()));
    }

    public function testChangePasswordReportsEmptyFieldsWithoutUpdatingPassword(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request([
            'csrf_token' => Csrf::getToken(),
            'password' => '',
            'password2' => '',
        ]);

        self::assertSame(Command::CMD_DEFAULT, (new ChangePasswordCommand())->execute($request));
        self::assertTrue($request->get('passwordIsEmpty'));
        self::assertTrue($request->get('password2IsEmpty'));
        self::assertTrue(password_verify('old-password', $this->readPassword()));
    }

    public function testChangePasswordUpdatesHashAndOwnPasswordFlag(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request([
            'csrf_token' => Csrf::getToken(),
            'password' => 'new-password',
            'password2' => 'new-password',
        ]);

        self::assertSame(Command::CMD_OK, (new ChangePasswordCommand())->execute($request));
        self::assertSame(Command::CMD_OK, $request->getCmdStatus());
        self::assertTrue(password_verify('new-password', $this->readPassword()));
        self::assertSame(1, (int) $this->readMemberColumn('ownpwd'));
        self::assertFileExists($this->originalRoot . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'logfile.txt');
    }

    public function testInitiatePasswordRejectsInvalidCsrfToken(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request([
            'csrf_token' => 'invalid-token',
            'username' => 'member@example.test',
        ]);

        self::assertSame(Command::CMD_ERROR, (new InitiatePasswordCommand())->execute($request));
        self::assertSame('InvalidCsrfToken', $request->get('errorcode'));
        self::assertTrue(password_verify('old-password', $this->readPassword()));
    }

    public function testInitiatePasswordReportsEmptyUsername(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request([
            'csrf_token' => Csrf::getToken(),
            'username' => '',
        ]);

        self::assertSame(Command::CMD_DEFAULT, (new InitiatePasswordCommand())->execute($request));
        self::assertTrue($request->get('userIsEmpty'));
        self::assertFalse($request->get('usernameIsFound'));
        self::assertTrue(password_verify('old-password', $this->readPassword()));
    }

    public function testInitiatePasswordReportsUnknownUsername(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request([
            'csrf_token' => Csrf::getToken(),
            'username' => 'unknown@example.test',
        ]);

        self::assertSame(Command::CMD_DEFAULT, (new InitiatePasswordCommand())->execute($request));
        self::assertFalse($request->get('userIsEmpty'));
        self::assertFalse($request->get('usernameIsFound'));
        self::assertTrue(password_verify('old-password', $this->readPassword()));
    }

    public function testInitiatePasswordUpdatesHashWithMailDisabled(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = $this->request([
            'csrf_token' => Csrf::getToken(),
            'username' => 'member@example.test',
        ]);

        self::assertSame(Command::CMD_OK, (new InitiatePasswordCommand())->execute($request));
        $storedHash = $this->readPassword();
        self::assertNotSame('old-password', $storedHash);
        self::assertNotSame('unknown', password_get_info($storedHash)['algoName']);
        self::assertSame(0, (int) $this->readMemberColumn('ownpwd'));
        self::assertSame('N', Registry::instance()->getAppConfig()->get('mailenabled'));
    }

    private function request(array $values = []): CliRequest
    {
        $_SERVER['argv'] = ['phpunit'];
        $request = new CliRequest();
        foreach ($values as $key => $value) {
            $request->set($key, $value);
        }

        return $request;
    }

    private function readPassword(): string
    {
        return $this->readMemberColumn('password');
    }

    private function readMemberColumn(string $column): string
    {
        $statement = $this->db->query('SELECT ' . $column . ' FROM member WHERE id = 7');

        return (string) $statement->fetchColumn();
    }

    private function resetUser(): void
    {
        $instance = new ReflectionProperty(User::class, 'instance');
        $instance->setValue(null, null);
    }
}
