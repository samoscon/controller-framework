<?php

declare(strict_types=1);

namespace controllerframework\tests\Integration;

use controllerframework\controllers\Conf;
use controllerframework\mail\Mailer;
use controllerframework\mail\MailerQueue;
use controllerframework\mail\MailQueue;
use controllerframework\registry\Registry;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

final class DisabledMailSentinelTransport extends AbstractTransport
{
    public int $sendAttempts = 0;

    protected function doSend(SentMessage $message): void
    {
        $this->sendAttempts++;
    }

    public function __toString(): string
    {
        return 'sentinel://disabled-mail-test';
    }
}

final class MailpitMailerIntegrationTest extends TestCase
{
    private string $smtpHost;
    private int $smtpPort;
    private string $apiUrl;
    private PDO $db;

    protected function setUp(): void
    {
        $this->smtpHost = (string) (getenv('MAILPIT_SMTP_HOST') ?: '127.0.0.1');
        $this->smtpPort = (int) (getenv('MAILPIT_SMTP_PORT') ?: 1025);
        $this->apiUrl = rtrim((string) (getenv('MAILPIT_API_URL') ?: 'http://127.0.0.1:8025'), '/');

        if (!$this->mailpitIsAvailable()) {
            self::markTestSkipped(
                'Mailpit is unavailable. Start a local Mailpit instance or configure MAILPIT_SMTP_HOST/PORT and MAILPIT_API_URL.'
            );
        }

        Registry::reset();
        $config = new Conf();
        $config->set('mailenabled', 'Y');
        Registry::instance()->setAppConfig($config);

        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Registry::instance()->setDb($this->db);
        $this->db->exec(
            'CREATE TABLE mail_queue (' .
            'id INTEGER PRIMARY KEY AUTOINCREMENT, ' .
            'subject TEXT NOT NULL, ' .
            'body TEXT NOT NULL, ' .
            'recipient TEXT NOT NULL, ' .
            'bcc TEXT NULL)'
        );

        $this->defineTestConstant('_MAILFROM', 'framework@example.test');
        $this->defineTestConstant('_MAILFROMNAME', 'Framework Integration Test');
        $this->defineTestConstant('_MAILREPLYTO', 'reply@example.test');
        $this->defineTestConstant('_MAILTO', 'default@example.test');
        $this->defineTestConstant('_MAILTONAME', 'Default Recipient');
        $this->defineTestConstant('_MAILUSERNAME', '');
        $this->defineTestConstant('_MAILPASSWORD', '');
        $this->defineTestConstant('_MAILHOST', $this->smtpHost);
        $this->defineTestConstant('_MAILHOSTPORT', (string) $this->smtpPort);
        $this->defineTestConstant('_LOGO', 'logo.png');

        Mailer::setTransport(null);
        MailerQueue::setTransport(null);
    }

    protected function tearDown(): void
    {
        Mailer::setTransport(null);
        MailerQueue::setTransport(null);
        Registry::reset();
    }

    public function testDirectMailIsReceivedByMailpitWithHeadersAndHtmlBody(): void
    {
        $subject = 'Integration direct mail ' . bin2hex(random_bytes(6));
        Mailer::sendMail(
            $subject,
            '<strong>Delivered through SMTP</strong>',
            'copy-one@example.test, copy-two@example.test',
            'recipient@example.test'
        );

        $message = $this->waitForMessage($subject);

        self::assertSame($subject, $message['Subject'] ?? null);
        self::assertStringContainsString('recipient@example.test', json_encode($message['To'] ?? []));
        self::assertStringContainsString('copy-one@example.test', json_encode($message['Bcc'] ?? []));
        self::assertStringContainsString('copy-two@example.test', json_encode($message['Bcc'] ?? []));
        self::assertSame('reply@example.test', $this->firstAddress($message['ReplyTo'] ?? []));
        self::assertStringContainsString('<strong>Delivered through SMTP</strong>', (string) ($message['HTML'] ?? ''));
    }

    public function testQueuedMailIsDeliveredThroughSmtpAndRemainsInQueue(): void
    {
        $subject = 'Integration queued mail ' . bin2hex(random_bytes(6));
        $id = MailQueue::add(
            $subject,
            '<p>Queued delivery</p>',
            'queued-recipient@example.test',
            'queued-copy@example.test'
        );

        $statement = $this->db->prepare('SELECT * FROM mail_queue WHERE id = :id');
        $statement->execute([':id' => $id]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        MailerQueue::sendMail($row['subject'], $row['body'], (string) $row['bcc'], $row['recipient']);

        $message = $this->waitForMessage($subject);
        self::assertSame($subject, $message['Subject'] ?? null);
        self::assertStringContainsString('queued-recipient@example.test', json_encode($message['To'] ?? []));
        self::assertStringContainsString('queued-copy@example.test', json_encode($message['Bcc'] ?? []));
        self::assertStringContainsString('<p>Queued delivery</p>', (string) ($message['HTML'] ?? ''));

        $statement = $this->db->prepare('SELECT COUNT(*) FROM mail_queue WHERE id = :id');
        $statement->execute([':id' => $id]);
        self::assertSame(1, (int) $statement->fetchColumn());
    }

    public function testDisabledMailDoesNotDeliverMessage(): void
    {
        $config = Registry::instance()->getAppConfig();
        $config->set('mailenabled', 'N');

        $subject = 'Disabled mail ' . bin2hex(random_bytes(6));
        $transport = new DisabledMailSentinelTransport();
        Mailer::setTransport($transport);
        Mailer::sendMail($subject, 'Must not deliver', '', 'nobody@example.test');

        self::assertSame(0, $transport->sendAttempts);
    }

    private function waitForMessage(string $subject): array
    {
        $deadline = microtime(true) + 3.0;
        do {
            foreach ($this->messages() as $summary) {
                if (($summary['Subject'] ?? null) === $subject && isset($summary['ID'])) {
                    return $this->apiRequest('/api/v1/message/' . rawurlencode((string) $summary['ID']));
                }
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        self::fail('Mailpit did not receive message: ' . $subject);
    }

    private function messages(): array
    {
        $response = $this->apiRequest('/api/v1/messages?limit=100');
        return is_array($response['messages'] ?? null) ? $response['messages'] : [];
    }

    private function apiRequest(string $path): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 2,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);
        $body = @file_get_contents($this->apiUrl . $path, false, $context);
        self::assertNotFalse($body, 'Could not read Mailpit API response.');
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded, 'Mailpit API did not return a JSON object.');
        return $decoded;
    }

    private function mailpitIsAvailable(): bool
    {
        $socket = @fsockopen($this->smtpHost, $this->smtpPort, $errorCode, $errorMessage, 0.5);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        $context = stream_context_create(['http' => ['timeout' => 1]]);
        return @file_get_contents($this->apiUrl . '/livez', false, $context) !== false;
    }

    private function firstAddress(array $addresses): ?string
    {
        $first = $addresses[0] ?? null;
        if (is_string($first)) {
            return $first;
        }
        return is_array($first) ? ($first['Address'] ?? $first['address'] ?? null) : null;
    }

    private function defineTestConstant(string $name, string $value): void
    {
        if (!defined($name)) {
            define($name, $value);
        }
    }
}
