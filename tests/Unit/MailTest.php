<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Conf;
use controllerframework\mail\MailConfig;
use controllerframework\mail\Mailer;
use controllerframework\mail\MailerQueue;
use controllerframework\mail\MailQueue;
use controllerframework\registry\Registry;
use PDO;
use PHPUnit\Framework\TestCase;

final class MailTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        Registry::reset();
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Registry::instance()->setDb($this->db);
        Registry::instance()->setAppConfig(new Conf());

        $this->db->exec(
            'CREATE TABLE mail_queue (' .
            'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
            'subject TEXT NOT NULL, ' .
            'body TEXT NOT NULL, ' .
            'recipient TEXT NOT NULL, ' .
            'bcc TEXT NULL' .
            ')'
        );
    }

    protected function tearDown(): void
    {
        Registry::reset();
    }

    public function testMailConfigDefaultsToEnabled(): void
    {
        self::assertTrue(MailConfig::isEnabled());
    }

    public function testMailConfigTreatsOnlyNAsDisabled(): void
    {
        $config = Registry::instance()->getAppConfig();

        foreach (['Y', ' y ', 'yes', ''] as $enabled) {
            $config->set('mailenabled', $enabled);
            self::assertTrue(MailConfig::isEnabled(), "Expected '{$enabled}' to enable mail.");
        }

        foreach (['N', ' n '] as $disabled) {
            $config->set('mailenabled', $disabled);
            self::assertFalse(MailConfig::isEnabled(), "Expected '{$disabled}' to disable mail.");
        }
    }

    public function testMailQueueStoresMailAndConvertsEmptyBccToNull(): void
    {
        $id = MailQueue::add('Subject', 'Body', 'recipient@example.test');
        $row = $this->readQueuedMail($id);

        self::assertGreaterThan(0, $id);
        self::assertSame('Subject', $row['subject']);
        self::assertSame('Body', $row['body']);
        self::assertSame('recipient@example.test', $row['recipient']);
        self::assertNull($row['bcc']);
    }

    public function testMailQueueStoresBccWhenProvided(): void
    {
        $id = MailQueue::add('Subject', 'Body', 'recipient@example.test', 'copy@example.test');

        self::assertSame('copy@example.test', $this->readQueuedMail($id)['bcc']);
    }

    public function testMailersReturnWithoutSmtpConfigurationWhenMailIsDisabled(): void
    {
        Registry::instance()->getAppConfig()->set('mailenabled', 'N');

        Mailer::sendMail('Subject', 'Body', '');
        MailerQueue::sendMail('Subject', 'Body', '');

        self::assertFalse(MailConfig::isEnabled());
    }

    private function readQueuedMail(int $id): array
    {
        $statement = $this->db->prepare('SELECT * FROM mail_queue WHERE id = :id');
        $statement->execute([':id' => $id]);

        return $statement->fetch(PDO::FETCH_ASSOC);
    }
}
