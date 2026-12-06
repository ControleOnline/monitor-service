<?php

namespace App\Alert\Channel;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('monitor.channel_sender')]
interface ChannelSender
{
    /** Channel type in the client file: email, telegram or whatsapp. */
    public static function type(): string;

    /**
     * Sends the alert to every recipient of the channel. Throws on failure.
     *
     * @param array<string, mixed> $channel channel config from the client file (secrets still as references)
     */
    public function send(array $channel, string $subject, string $text, float $timeout): void;
}
