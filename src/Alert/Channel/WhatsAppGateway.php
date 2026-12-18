<?php

namespace App\Alert\Channel;

use App\Alert\DeliveryFailed;
use ControleOnline\WhatsApp\Messages\WhatsAppContent;
use ControleOnline\WhatsApp\Messages\WhatsAppMessage;
use ControleOnline\WhatsApp\WhatsAppClient;

/**
 * Thin wrapper over controleonline/whatsapp-sdk (the org integration used by api-whatsapp), so tests can replace it.
 * Note: the SDK builds its own Guzzle client without a timeout; the dispatcher only calls it when there is time left.
 */
class WhatsAppGateway
{
    /** @param array<string, mixed> $channel channel config with the api_key already revealed */
    public function send(array $channel, string $apiKey, string $destination, string $text): void
    {
        $client = new WhatsAppClient((string) ($channel['server_url'] ?? ''), $apiKey, $channel['provider'], (string) ($channel['phone_number_id'] ?? ''));
        $message = (new WhatsAppMessage())
            ->setOriginNumber((string) ($channel['origin_number'] ?? ''))
            ->setDestinationNumber($destination)
            ->setMessageContent((new WhatsAppContent())->setBody($text));

        $response = $client->send($message);
        if (false === ($response['success'] ?? true) || isset($response['error'])) {
            throw new DeliveryFailed('whatsapp provider error' . (isset($response['http_status']) ? ' (HTTP ' . (int) $response['http_status'] . ')' : ''));
        }
    }
}
