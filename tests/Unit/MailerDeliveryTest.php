<?php

declare(strict_types=1);

namespace controllerframework\tests\Unit;

use controllerframework\controllers\Conf;
use controllerframework\mail\Mailer;
use controllerframework\mail\MailerQueue;
use controllerframework\mail\MailQueue;
use controllerframework\registry\Registry;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

final class CapturingMailTransport extends AbstractTransport
{
    /** @var list<Email> */
    public array $messages = [];

    protected function doSend(SentMessage $message): void
    {
        $original = $message->getOriginalMessage();
        if ($original instanceof Email) {
            $this->messages[] = $original;
        }
    }

    public function __toString(): string
    {
        return 'capture://test';
    }
}

final class FailingMailTransport extends AbstractTransport
{
    protected function doSend(SentMessage $message): void
    {
        throw new \RuntimeException('transport unavailable');
    }

    public function __toString(): string
    {
        return 'failure://test';
    }
}

final class MailerDeliveryTest extends TestCase
{
    private PDO $db;
    private CapturingMailTransport $transport;

    protected function setUp(): void
    {
        Registry::reset();
        $this->defineTestConstant('_MAILFROM', 'sender@example.test');
        $this->defineTestConstant('_MAILFROMNAME', 'Framework Sender');
        $this->defineTestConstant('_MAILREPLYTO', 'reply@example.test');
        $this->defineTestConstant('_MAILTONAME', 'Default Recipient');
        $this->defineTestConstant('_LOGO', 'logo.png');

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

        $this->transport = new CapturingMailTransport();
        Mailer::setTransport($this->transport);
        MailerQueue::setTransport($this->transport);
    }

    protected function tearDown(): void
    {
        Mailer::setTransport(null);
        MailerQueue::setTransport(null);
        Registry::reset();
    }

    public function testMailerBuildsHtmlMessageWithExplicitRecipientAndMultipleBcc(): void
    {
        Mailer::sendMail(
            'Welcome',
            '<strong>Hello</strong>',
            'copy1@example.test, copy2@example.test, ',
            'recipient@example.test'
        );

        self::assertCount(1, $this->transport->messages);
        $email = $this->transport->messages[0];
        self::assertSame('Welcome', $email->getSubject());
        self::assertSame('sender@example.test', $email->getFrom()[0]->getAddress());
        self::assertSame('recipient@example.test', $email->getTo()[0]->getAddress());
        self::assertSame('reply@example.test', $email->getReplyTo()[0]->getAddress());
        self::assertSame(
            ['copy1@example.test', 'copy2@example.test'],
            array_map(static fn ($address) => $address->getAddress(), $email->getBcc())
        );
        self::assertStringContainsString('<img src="/test/logo.png"', $email->getHtmlBody());
        self::assertStringContainsString('<strong>Hello</strong>', $email->getHtmlBody());
    }

    public function testMailerUsesConfiguredDefaultRecipientAndAllowsNoBcc(): void
    {
        Mailer::sendMail('Default recipient', 'Body', '');

        self::assertCount(1, $this->transport->messages);
        $email = $this->transport->messages[0];
        self::assertSame('noreply@example.test', $email->getTo()[0]->getAddress());
        self::assertSame([], $email->getBcc());
    }

    public function testMailerQueueSendsStoredQueueMessageAndFiltersInvalidBcc(): void
    {
        $id = MailQueue::add(
            'Queued subject',
            '<p>Queued body</p>',
            'queue-recipient@example.test',
            'valid@example.test, invalid address, another@example.test'
        );
        $statement = $this->db->prepare('SELECT * FROM mail_queue WHERE id = :id');
        $statement->execute([':id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        MailerQueue::sendMail($row['subject'], $row['body'], $row['bcc'], $row['recipient']);

        self::assertCount(1, $this->transport->messages);
        $email = $this->transport->messages[0];
        self::assertSame('Queued subject', $email->getSubject());
        self::assertSame('queue-recipient@example.test', $email->getTo()[0]->getAddress());
        self::assertSame(
            ['valid@example.test', 'another@example.test'],
            array_map(static fn ($address) => $address->getAddress(), $email->getBcc())
        );
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM mail_queue')->fetchColumn());
    }

    public function testMailerQueuePropagatesTransportFailureAndKeepsStoredMessage(): void
    {
        $id = MailQueue::add('Retry me', 'Body', 'retry@example.test');
        MailerQueue::setTransport(new FailingMailTransport());

        try {
            MailerQueue::sendMail('Retry me', 'Body', '', 'retry@example.test');
            self::fail('Expected the transport failure to propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('transport unavailable', $exception->getMessage());
        }

        $statement = $this->db->prepare('SELECT COUNT(*) FROM mail_queue WHERE id = :id');
        $statement->execute([':id' => $id]);
        self::assertSame(1, (int) $statement->fetchColumn());
    }

    public function testDirectMailerRejectsInvalidBccAddress(): void
    {
        try {
            Mailer::sendMail('Invalid BCC', 'Body', 'not-an-email', 'recipient@example.test');
            self::fail('Expected an invalid direct BCC address to be rejected.');
        } catch (\Throwable $exception) {
            self::assertNotSame('', $exception->getMessage());
        }

        self::assertSame([], $this->transport->messages);
    }

    public function testDirectMailerAndQueueHandleBccWhitespaceConsistently(): void
    {
        $bcc = "first@example.test,\t  second@example.test";
        Mailer::sendMail('Direct BCC', 'Body', $bcc, 'direct@example.test');

        $id = MailQueue::add('Queued BCC', 'Body', 'queued@example.test', $bcc);
        $statement = $this->db->prepare('SELECT * FROM mail_queue WHERE id = :id');
        $statement->execute([':id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        MailerQueue::sendMail($row['subject'], $row['body'], $row['bcc'], $row['recipient']);

        self::assertCount(2, $this->transport->messages);
        $addresses = static fn (Email $email): array => array_map(
            static fn ($address): string => $address->getAddress(),
            $email->getBcc()
        );
        self::assertSame(['first@example.test', 'second@example.test'], $addresses($this->transport->messages[0]));
        self::assertSame($addresses($this->transport->messages[0]), $addresses($this->transport->messages[1]));
    }

    public function testMailerTransportCanBeResetBetweenTests(): void
    {
        $replacement = new CapturingMailTransport();
        Mailer::setTransport(null);
        MailerQueue::setTransport(null);
        Mailer::setTransport($replacement);
        MailerQueue::setTransport($replacement);

        Mailer::sendMail('Reconfigured direct', 'Body', '', 'direct@example.test');
        MailerQueue::sendMail('Reconfigured queued', 'Body', '', 'queued@example.test');

        self::assertSame([], $this->transport->messages);
        self::assertCount(2, $replacement->messages);
    }

    private function defineTestConstant(string $name, string $value): void
    {
        if (!defined($name)) {
            define($name, $value);
        }
    }
}
