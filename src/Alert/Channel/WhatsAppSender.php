<?php

namespace App\Alert\Channel;

use App\ClientConfig\SecretBox;

final class WhatsAppSender implements ChannelSender
{
    public function __construct(
        private readonly SecretBox $box,
        private readonly WhatsAppGateway $gateway,
    ) {
    }

    public static function type(): string
    {
        return 'whatsapp';
    }

    public function send(array $channel, string $subject, string $text, float $timeout): void
    {
        $apiKey = $this->box->reveal($channel['api_key']);
        foreach ($channel['recipients'] as $number) {
            $this->gateway->send($channel, $apiKey, (string) $number, '*' . $subject . "*\n\n" . $text);
        }
    }
}
