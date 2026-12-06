<?php

namespace App\Alert\Channel;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/** E-mail through Symfony Mailer (MAILER_DSN in .env.local). */
final class EmailSender implements ChannelSender
{
    public function __construct(
        private readonly MailerInterface $mailer,
        #[Autowire(env: 'MONITOR_MAIL_FROM')]
        private readonly string $from,
    ) {
    }

    public static function type(): string
    {
        return 'email';
    }

    public function send(array $channel, string $subject, string $text, float $timeout): void
    {
        $email = (new Email())->from($this->from)->to(...$channel['recipients'])->subject($subject)->text($text);

        // SMTP sockets follow default_socket_timeout: keep it short so a slow server does not hold the run.
        $previous = ini_set('default_socket_timeout', (string) max(1, (int) $timeout));
        try {
            $this->mailer->send($email);
        } finally {
            if (false !== $previous) {
                ini_set('default_socket_timeout', $previous);
            }
        }
    }
}
