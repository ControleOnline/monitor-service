<?php

namespace App\ClientConfig;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

/**
 * Schema of config/clients/<client>.yaml. Errors from the Processor are shown to the admin and in the
 * run summary; an invalid file never stops the other clients.
 */
final class ClientConfiguration implements ConfigurationInterface
{
    public const CHANNEL_TYPES = ['whatsapp', 'email', 'telegram'];
    public const MONITOR_SOURCES = ['manual', 'sdk', 'database'];

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('client_config');
        $root = $tree->getRootNode();

        $root
            ->children()
                ->scalarNode('client')->isRequired()->cannotBeEmpty()
                    ->validate()->ifTrue(static fn ($v) => !preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', (string) $v))->thenInvalid('Invalid client slug %s.')->end()
                ->end()
                ->scalarNode('name')->defaultValue('')->end()
                ->arrayNode('registration')->addDefaultsIfNotSet()
                    ->info('SDK self-registration. Only the sha256 hash of the token is stored.')
                    ->children()
                        ->scalarNode('token_hash')->defaultNull()
                            ->validate()->ifTrue(static fn ($v) => null !== $v && !preg_match('/^sha256:[0-9a-f]{64}$/', (string) $v))->thenInvalid('token_hash must be "sha256:<64 hex>".')->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('alerts')->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('confirm_failures')->defaultValue(2)->min(1)->max(10)->end()
                        ->booleanNode('notify_recovery')->defaultTrue()->end()
                        ->integerNode('min_seconds_between_alerts')->defaultValue(900)->min(0)->end()
                    ->end()
                ->end()
                ->append($this->monitors())
                ->append($this->ais())
                ->append($this->channels())
            ->end();

        return $tree;
    }

    private function monitors(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('monitors'))->getRootNode();
        $node->defaultValue([])
            ->arrayPrototype()
                ->children()
                    ->scalarNode('id')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('name')->defaultValue('')->end()
                    ->scalarNode('url')->isRequired()
                        ->validate()->ifTrue(static fn ($v) => !self::isHttpUrl($v))->thenInvalid('Invalid monitor URL %s.')->end()
                    ->end()
                    ->enumNode('method')->values(['GET', 'HEAD', 'POST'])->defaultValue('GET')->end()
                    ->integerNode('timeout')->defaultValue(10)->min(1)->max(30)->end()
                    ->arrayNode('expected_status')
                        ->beforeNormalization()->ifTrue(static fn ($v) => is_int($v))->then(static fn ($v) => [$v])->end()
                        ->defaultValue([200])
                        ->integerPrototype()->min(100)->max(599)->end()
                    ->end()
                    ->integerNode('min_interval')->defaultValue(60)->min(30)->info('Minimum seconds between two checks.')->end()
                    ->enumNode('source')->values(self::MONITOR_SOURCES)->defaultValue('manual')->end()
                    ->booleanNode('contract')->defaultFalse()->info('Validate the healthcheck JSON contract.')->end()
                    ->booleanNode('enabled')->defaultTrue()->end()
                ->end()
            ->end()
            ->validate()->ifTrue(static fn ($v) => self::hasDuplicateIds($v))->thenInvalid('Duplicate monitor id.')->end();

        return $node;
    }

    private function ais(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('ais'))->getRootNode();
        $node->defaultValue([])
            ->info('AI webhooks called when a service goes down.')
            ->arrayPrototype()
                ->children()
                    ->scalarNode('id')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('name')->defaultValue('')->end()
                    ->scalarNode('webhook_url')->isRequired()
                        ->validate()->ifTrue(static fn ($v) => !self::isHttpUrl($v, true))->thenInvalid('AI webhook must be an https URL.')->end()
                    ->end()
                    ->append(self::secretNode('secret', true))
                    ->booleanNode('enabled')->defaultTrue()->end()
                ->end()
            ->end()
            ->validate()->ifTrue(static fn ($v) => self::hasDuplicateIds($v))->thenInvalid('Duplicate AI id.')->end();

        return $node;
    }

    private function channels(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('channels'))->getRootNode();
        $node->defaultValue([])
            ->arrayPrototype()
                ->children()
                    ->scalarNode('id')->isRequired()->cannotBeEmpty()->end()
                    ->enumNode('type')->values(self::CHANNEL_TYPES)->isRequired()->end()
                    ->scalarNode('name')->defaultValue('')->end()
                    ->booleanNode('enabled')->defaultTrue()->end()
                    ->arrayNode('recipients')->isRequired()->requiresAtLeastOneElement()->scalarPrototype()->cannotBeEmpty()->end()->end()
                    // telegram
                    ->append(self::secretNode('bot_token', false))
                    // whatsapp (ControleOnline/whatsapp-sdk-php)
                    ->enumNode('provider')->values(['unofficial', 'official'])->defaultValue('unofficial')->end()
                    ->scalarNode('server_url')->defaultNull()->end()
                    ->append(self::secretNode('api_key', false))
                    ->scalarNode('origin_number')->defaultNull()->end()
                    ->scalarNode('phone_number_id')->defaultNull()->end()
                ->end()
                ->validate()->always(static fn (array $c) => self::validateChannel($c))->end()
            ->end()
            ->validate()->ifTrue(static fn ($v) => self::hasDuplicateIds($v))->thenInvalid('Duplicate channel id.')->end();

        return $node;
    }

    private static function secretNode(string $name, bool $required): ArrayNodeDefinition|\Symfony\Component\Config\Definition\Builder\NodeDefinition
    {
        $node = (new TreeBuilder($name, 'scalar'))->getRootNode();
        $required ? $node->isRequired() : $node->defaultNull();
        $node->validate()
            ->ifTrue(static fn ($v) => null !== $v && !SecretBox::isReference($v))
            ->thenInvalid(sprintf('"%s" must be "env(NAME)" or an "enc:v1:" value; plain-text secrets are not accepted.', $name))
        ->end();

        return $node;
    }

    /** @param array<string, mixed> $c */
    private static function validateChannel(array $c): array
    {
        foreach ($c['recipients'] as $recipient) {
            $ok = match ($c['type']) {
                'email' => false !== filter_var($recipient, FILTER_VALIDATE_EMAIL),
                'whatsapp' => 1 === preg_match('/^\d{10,15}$/', (string) $recipient),
                'telegram' => 1 === preg_match('/^-?\d{3,20}$|^@[A-Za-z0-9_]{4,}$/', (string) $recipient),
            };
            if (!$ok) {
                throw new \InvalidArgumentException(sprintf('Invalid %s recipient "%s".', $c['type'], $recipient));
            }
        }
        if ('telegram' === $c['type'] && null === $c['bot_token']) {
            throw new \InvalidArgumentException('Telegram channel requires bot_token.');
        }
        if ('whatsapp' === $c['type']) {
            if (null === $c['api_key']) {
                throw new \InvalidArgumentException('WhatsApp channel requires api_key.');
            }
            if ('unofficial' === $c['provider'] && (!self::isHttpUrl($c['server_url']) || !preg_match('/^\d{10,15}$/', (string) $c['origin_number']))) {
                throw new \InvalidArgumentException('Unofficial WhatsApp channel requires server_url and origin_number.');
            }
            if ('official' === $c['provider'] && empty($c['phone_number_id'])) {
                throw new \InvalidArgumentException('Official WhatsApp channel requires phone_number_id.');
            }
        }

        return $c;
    }

    public static function isHttpUrl(mixed $v, bool $httpsOnly = false): bool
    {
        if (!is_string($v) || false === filter_var($v, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = parse_url($v, PHP_URL_SCHEME);

        return $httpsOnly ? 'https' === $scheme : in_array($scheme, ['http', 'https'], true);
    }

    /** @param list<array{id: string}> $items */
    private static function hasDuplicateIds(array $items): bool
    {
        $ids = array_column($items, 'id');

        return count($ids) !== count(array_unique($ids));
    }
}
