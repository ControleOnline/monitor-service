<?php

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Secrets stored in the database are never plain text. A secret value is either:
 * - "enc:v1:<base64>": encrypted with libsodium secretbox and MONITOR_SECRET_KEY (base64, 32 bytes);
 *   the admin always writes this form, or
 * - "env(NAME)": read from the environment (.env.local on the server); only kept for values imported
 *   from the old client files whose variable was not available at import time.
 */
final class SecretBox
{
    private const PREFIX = 'enc:v1:';

    public function __construct(
        #[Autowire(env: 'MONITOR_SECRET_KEY')]
        private readonly string $key = '',
    ) {
    }

    public static function isReference(mixed $value): bool
    {
        return is_string($value) && (str_starts_with($value, self::PREFIX) || 1 === preg_match('/^env\([A-Z][A-Z0-9_]*\)$/', $value));
    }

    public static function generateKey(): string
    {
        return base64_encode(sodium_crypto_secretbox_keygen());
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->binaryKey()));
    }

    /** Resolves an env()/enc: reference to the plain secret. Never log the result. */
    public function reveal(string $reference): string
    {
        if (1 === preg_match('/^env\(([A-Z][A-Z0-9_]*)\)$/', $reference, $m)) {
            $value = $_ENV[$m[1]] ?? $_SERVER[$m[1]] ?? getenv($m[1]);
            if (!is_string($value) || '' === $value) {
                throw new \RuntimeException(sprintf('Environment variable "%s" is not set.', $m[1]));
            }

            return $value;
        }
        if (!str_starts_with($reference, self::PREFIX)) {
            throw new \InvalidArgumentException('Not a secret reference.');
        }
        $raw = base64_decode(substr($reference, strlen(self::PREFIX)), true);
        if (false === $raw || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new \RuntimeException('Malformed encrypted secret.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->binaryKey(),
        );
        if (false === $plain) {
            throw new \RuntimeException('Encrypted secret cannot be decrypted with MONITOR_SECRET_KEY.');
        }

        return $plain;
    }

    public function isConfigured(): bool
    {
        $key = base64_decode($this->key, true);

        return false !== $key && SODIUM_CRYPTO_SECRETBOX_KEYBYTES === strlen($key);
    }

    private function binaryKey(): string
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('MONITOR_SECRET_KEY must be a base64 encoded 32-byte key.');
        }

        return base64_decode($this->key, true);
    }
}
