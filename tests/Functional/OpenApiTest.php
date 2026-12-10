<?php

namespace App\Tests\Functional;

use App\OpenApi\SpecBuilder;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

final class OpenApiTest extends WebTestCase
{
    /** Routes deliberately left out of the public docs (browser/session plumbing or the docs themselves). */
    private const UNDOCUMENTED = ['home', 'docs_json', 'logout'];

    public function testRootRendersApiReference(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/html; charset=UTF-8');
        $html = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('id="api-reference" data-url="/docs.json"', $html);
        self::assertMatchesRegularExpression('#@scalar/api-reference@\d+\.\d+\.\d+/.+integrity="sha384-#s', $html);
    }

    public function testSpecIsPublicJsonOpenApi(): void
    {
        $client = static::createClient();
        $client->request('GET', '/docs.json');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $spec = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('3.1.0', $spec['openapi']);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $spec['info']['version']);
        self::assertSame('http://localhost', $spec['servers'][0]['url']);
    }

    public function testPublicEndpointsAreDocumentedWithAuthExamplesAndErrors(): void
    {
        static::createClient();
        $spec = static::getContainer()->get(SpecBuilder::class)->build();
        $paths = $spec['paths'];

        self::assertSame([], $paths['/health']['get']['security']);
        self::assertSame('ok', $paths['/health']['get']['responses']['200']['content']['application/json']['example']['status']);

        $run = $paths['/monitor/run']['get'];
        self::assertSame([], $run['security']);
        self::assertIsInt($run['responses']['200']['content']['application/json']['example']['transitions']);

        $register = $paths['/monitor/register']['post'];
        self::assertSame([[SpecBuilder::COMPANY_TOKEN => []]], $register['security']);
        self::assertSame('acme', $register['requestBody']['content']['application/json']['example']['client']);
        foreach (['200', '201', '401', '403', '422'] as $status) {
            self::assertArrayHasKey($status, $register['responses'], $status);
        }
        self::assertSame('bearer', $spec['components']['securitySchemes'][SpecBuilder::COMPANY_TOKEN]['scheme']);

        self::assertArrayHasKey('post', $paths['/login']);
        self::assertArrayHasKey('post', $paths['/setup']);
        self::assertArrayNotHasKey('/admin', $paths);
    }

    /** Keeps the docs from drifting: a new public route without #[ApiDoc] fails here. */
    public function testEveryPublicRouteIsDocumented(): void
    {
        static::createClient();
        $container = static::getContainer();
        $builder = $container->get(SpecBuilder::class);

        $missing = [];
        foreach ($container->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $path = $route->getPath();
            if (str_starts_with($path, '/admin') || str_starts_with($name, '_') || in_array($name, self::UNDOCUMENTED, true)) {
                continue;
            }
            if (null === $builder->docFor($route)) {
                $missing[] = $name . ' ' . $path;
            }
        }

        self::assertSame([], $missing, 'Public routes without #[ApiDoc]');
    }

    public function testDocumentedRegisterErrorsMatchTheController(): void
    {
        $client = static::createClient();
        $client->request('POST', '/monitor/register', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        self::assertSame(['error' => 'unauthorized'], json_decode((string) $client->getResponse()->getContent(), true));
    }
}
