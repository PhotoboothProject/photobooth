<?php

namespace Photobooth\Configuration\Section;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class PaymentsConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('payments'))->getRootNode()
            ->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultValue(false)->end()
                ->enumNode('provider')
                    ->values(['none', 'sumup'])
                    ->defaultValue('none')
                ->end()
                ->enumNode('display_mode')
                    ->values(['solo', 'qr', 'both'])
                    ->defaultValue('solo')
                ->end()
                ->scalarNode('webhook_url')->defaultValue('')->end()
                ->integerNode('price_cents')
                    ->defaultValue(100)
                    ->min(1)
                    ->max(100000)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                    ->end()
                ->end()
                ->scalarNode('message')->defaultValue('Please pay %price% EUR')->end()
                ->scalarNode('background')->defaultValue('')->end()
                ->integerNode('timeout')
                    ->defaultValue(60)
                    ->min(10)
                    ->max(300)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                    ->end()
                ->end()
                ->arrayNode('sumup')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('merchant_code')->defaultValue('')->end()
                        ->scalarNode('reader_id')->defaultValue('')->end()
                        ->scalarNode('affiliate_key')->defaultValue('')->end()
                        ->scalarNode('token_file')->defaultValue('config/sumup_token.txt')->end()
                    ->end()
                ->end()
            ->end();
    }
}
