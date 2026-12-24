<?php
/**
 * MailerQueue.php
 *
 * @package controllerframework\mail
 * @version 1.0
 * @copyright (c) 2026, Dirk Van Meirvenne
 * @author Dirk Van Meirvenne <van.meirvenne.dirk at gmail.com>
 */

namespace controllerframework\mail;

/**
 * Helper class to send bulk mails from the mail-queue in the database to the SMTP server
 */
class MailerQueue
{
    /**
     * @var Mailer  Holds reference to the transport mechanism of the Mailer as a singleton
     */
    private static ?\Symfony\Component\Mailer\Mailer $mailer = null;

    /**
     * Configure a transport directly. Passing null restores SMTP DSN lookup.
     * This also provides a safe seam for transports supplied by an application
     * and in-memory transports used by tests.
     */
    public static function setTransport(?\Symfony\Component\Mailer\Transport\TransportInterface $transport): void
    {
        self::$mailer = $transport === null
            ? null
            : new \Symfony\Component\Mailer\Mailer($transport);
    }


    /**
     * Get the Symfony Mailer instance.
     */
    private static function getMailer(): \Symfony\Component\Mailer\Mailer
    {
        if (self::$mailer === null) {
            $dsn =
                'smtp://' .
                rawurlencode(_MAILUSERNAME) . ':' .
                rawurlencode(_MAILPASSWORD) . '@' .
                _MAILHOST . ':' .
                _MAILHOSTPORT;

            $transport =
                \Symfony\Component\Mailer\Transport::fromDsn($dsn);

            self::$mailer =
                new \Symfony\Component\Mailer\Mailer($transport);
        }

        return self::$mailer;
    }


    /**
     * Send an application specific mail.
     *
     * @param string $subject
     * @param string $body
     * @param string $toBcc
     * @param string|null $to
     */
    public static function sendMail(
        $subject,
        $body,
        $toBcc,
        $to = null
    ): void {

        // Check whether email sending is enabled.
        if (!MailConfig::isEnabled()) {
            return;
        }

        $mailer = self::getMailer();

        $email = new \Symfony\Component\Mime\Email();

        $email->from(
            new \Symfony\Component\Mime\Address(
                _MAILFROM,
                _MAILFROMNAME
            )
        );

        $toAddress = $to
            ? new \Symfony\Component\Mime\Address(
                $to,
                _MAILFROMNAME
            )
            : new \Symfony\Component\Mime\Address(
                _MAILTO,
                _MAILFROMNAME
            );

        $email->to($toAddress);

        $email->replyTo(_MAILREPLYTO);


        /*
         * BCC
         */
        if ($toBcc) {

            $toBccArray = array_filter(
                array_map(
                    'trim',
                    explode(',', $toBcc)
                )
            );

            foreach ($toBccArray as $bcc) {

                if (filter_var($bcc, FILTER_VALIDATE_EMAIL)) {
                    $email->addBcc($bcc);
                }
            }
        }


        $email->subject($subject);


        $htmlbody =
            '<html>' .
            '<body>' .
            '<img src="' . _APPDIR . _LOGO.'" alt="Logo" width="35%" /><br/>' .
            $body .
            '</body>' .
            '</html>';

        $email->html($htmlbody);


        /*
         * Send
         */
        $mailer->send($email);
    }
}
