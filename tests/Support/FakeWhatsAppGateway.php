<?php

namespace App\Tests\Support;

use App\Alert\Channel\WhatsAppGateway;
use App\Alert\DeliveryFailed;

final class FakeWhatsAppGateway extends WhatsAppGateway
{
    /** @var list<array{destination: string, text: string, api_key: string}> */
    public static array $sent = [];
    public static bool $down = false;

    public static function reset(): void
    {
        self::$sent = [];
        self::$down = false;
    }

    public function send(array $channel, string $apiKey, string $destination, string $text): void
    {
        if (self::$down) {
            throw new DeliveryFailed('whatsapp provider error');
        }
        self::$sent[] = ['destination' => $destination, 'text' => $text, 'api_key' => $apiKey];
    }
}
