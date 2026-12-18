<?php

namespace App\Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle handler for tests: answers by URL from a static map. Unknown URLs fail like a refused connection.
 */
final class FakeHttpHandler
{
    /** @var array<string, Response|\Closure|string> url => response, closure or "down" */
    public static array $routes = [];
    /** @var list<array{method: string, url: string, body: string, headers: array<string, list<string>>}> */
    public static array $requests = [];

    public static function reset(): void
    {
        self::$routes = [];
        self::$requests = [];
    }

    public static function json(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data));
    }

    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $url = (string) $request->getUri();
        self::$requests[] = ['method' => $request->getMethod(), 'url' => $url, 'body' => (string) $request->getBody(), 'headers' => $request->getHeaders()];
        $route = self::$routes[$url] ?? 'down';
        if ($route instanceof \Closure) {
            $route = $route($request);
        }
        if ('down' === $route) {
            return Create::rejectionFor(new ConnectException('Failed to connect to ' . $url, $request));
        }

        return Create::promiseFor($route);
    }
}
