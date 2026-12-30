<?php

namespace Photobooth\Configuration\Section;

use Photobooth\Enum\RemoteStorageTypeEnum;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class FtpConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('ftp'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultValue(false)->end()
                ->enumNode('type')
                    ->values(RemoteStorageTypeEnum::cases())
                    ->defaultValue(RemoteStorageTypeEnum::FTP)
                    ->beforeNormalization()
                        ->always(function ($value) {
                            if (is_string($value)) {
                                $value = RemoteStorageTypeEnum::from($value);
                            }
                            return $value;
                        })
                        ->end()
                    ->end()
                ->scalarNode('host')->defaultValue('')->end()
                ->integerNode('port')
                    ->defaultValue(21)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->scalarNode('username')->defaultValue('')->end()
                ->scalarNode('password')->defaultValue('')->end()
                ->scalarNode('private_key')->defaultValue('')->end()
                ->scalarNode('passphrase')->defaultValue('')->end()
                ->scalarNode('title')->defaultValue('')->end()
                ->scalarNode('path')->defaultValue('photobooth/%title%')->end()
                ->scalarNode('url')->defaultValue('')->end()
                ->scalarNode('qr_link')->defaultValue('/images/%file%')->end()
                ->booleanNode('retry_automatic')->defaultValue(true)->end()
                ->integerNode('retry_max_delay_minutes')
                    ->defaultValue(15)
                    ->min(1)
                    ->max(60)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $value): int|false => filter_var($value, FILTER_VALIDATE_INT))
                    ->end()
                ->end()
                ->integerNode('timeout')
                    ->defaultValue(30)
                    ->min(5)
                    ->max(60)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $value): int|false => filter_var($value, FILTER_VALIDATE_INT))
                    ->end()
                ->end()
                ->booleanNode('create_webpage')->defaultValue(false)->end()
                ->scalarNode('template_location')->defaultValue('resources/template/index.php')->end()
                ->scalarNode('template_config_location')->defaultValue('private/template/config.inc.php')->end()
                ->booleanNode('delete')->defaultValue(false)->end()
            ->end();
    }
}
