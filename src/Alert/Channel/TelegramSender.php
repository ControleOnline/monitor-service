<?php

namespace App\Alert\Channel;

use App\ClientConfig\SecretBox;
use GuzzleHttp\Client;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Telegram Bot API (sendMessage) through Guzzle. The bot token is part of the URL: never log the URL. */
final class TelegramSender implements ChannelSender
{
    private readonly Client $http;

    public function __construct(
        private readonly SecretBox $box,
        #[Autowire(service: 'monitor.http_handler')]
        ?callable $handler = null,
    ) {
        $this->http = new Client(array_filter(['handler' => $handler, 'http_errors' => true]));
    }

    public static function type(): string
    {
        return 'telegram';
    }

    public function send(array $channel, string $subject, string $text, float $timeout): void
    {
        $url = 'https://api.telegram.org/bot' . $this->box->reveal($channel['bot_token']) . '/sendMessage';
        foreach ($channel['recipients'] as $chatId) {
            $this->http->post($url, [
                'json' => ['chat_id' => $chatId, 'text' => $subject . "\n\n" . $text, 'disable_web_page_preview' => true],
                'timeout' => $timeout,
                'connect_timeout' => min(3, $timeout),
            ]);
        }
    }
}
