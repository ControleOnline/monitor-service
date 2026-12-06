<?php

namespace App\Alert;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;

/**
 * Keeps secrets out of alert texts, payloads and the history: URLs lose user info and query string,
 * errors become short fixed descriptions (never the exception message, which may carry a token in a URL).
 */
final class SafeText
{
    public static function url(string $url): string
    {
        $p = parse_url($url);
        if (false === $p || !isset($p['scheme'], $p['host'])) {
            return '';
        }

        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '/');
    }

    public static function error(\Throwable $e): string
    {
        return match (true) {
            $e instanceof ConnectException => 'connection failed',
            $e instanceof RequestException && null !== $e->getResponse() => 'HTTP ' . $e->getResponse()->getStatusCode(),
            $e instanceof DeliveryFailed => $e->getMessage(),
            default => 'error: ' . (new \ReflectionClass($e))->getShortName(),
        };
    }
}
