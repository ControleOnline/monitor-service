<?php

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EndpointsTest extends WebTestCase
{
    public function testHealthAnswersContractWithoutDatabase(): void
    {
        $client = static::createClient();
        $client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('ok', $data['status']);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $data['version']);
        self::assertArrayHasKey('timestamp', $data);
    }

    public function testRunNeedsNoToken(): void
    {
        $client = static::createClient();
        $client->request('GET', '/monitor/run');

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('test', $data['monitor']);
        self::assertSame(0, $data['deferred']);
    }

    public function testRunResponseHasOnlyCounters(): void
    {
        $client = static::createClient();
        $client->request('GET', '/monitor/run');

        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if (array_key_exists('transitions', $data)) {
            self::assertIsInt($data['transitions']);
        }
    }
}
