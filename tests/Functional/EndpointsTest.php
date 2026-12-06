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

    public function testRunWithoutTokenIs401(): void
    {
        $client = static::createClient();
        $client->request('GET', '/monitor/run');
        self::assertResponseStatusCodeSame(401);

        $client->request('GET', '/monitor/run', server: ['HTTP_AUTHORIZATION' => 'Bearer wrong']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testRunWithBearerToken(): void
    {
        $client = static::createClient();
        $client->request('GET', '/monitor/run', server: ['HTTP_AUTHORIZATION' => 'Bearer test-token']);

        self::assertResponseIsSuccessful();
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('test', $data['monitor']);
        self::assertSame(0, $data['deferred']);
    }

    public function testRunWithQueryToken(): void
    {
        $client = static::createClient();
        $client->request('GET', '/monitor/run?token=test-token');

        self::assertResponseIsSuccessful();
    }
}
