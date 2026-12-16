<?php

namespace Photobooth\Configuration\Section;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class TextOnPictureConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('textonpicture'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultValue(false)->end()
                ->scalarNode('line1')->defaultValue('line 1')->end()
                ->scalarNode('line2')->defaultValue('line 2')->end()
                ->scalarNode('line3')->defaultValue('line 3')->end()
                ->integerNode('locationx')
                    ->defaultValue(80)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('locationy')
                    ->defaultValue(80)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->arrayNode('relative_position')
                    ->children()
                        ->integerNode('x')->end()
                        ->integerNode('y')->end()
                        ->floatNode('offset_x')->end()
                        ->floatNode('offset_y')->end()
                        ->integerNode('span_x')->min(0)->end()
                        ->integerNode('span_y')->min(0)->end()
                        ->booleanNode('scale_with_image')->end()
                        ->integerNode('width')->min(1)->isRequired()->end()
                        ->integerNode('height')->min(1)->isRequired()->end()
                    ->end()
                ->end()
                ->integerNode('rotation')
                    ->defaultValue(0)
                    ->min(-359)
                    ->max(359)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->scalarNode('font')->defaultValue('')->end()
                ->scalarNode('font_color')->defaultValue('#ffffff')->end()
                ->integerNode('font_size')
                    ->defaultValue(80)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
                ->integerNode('linespace')
                    ->defaultValue(90)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(function (string $value): int {
                            return intval($value);
                        })
                        ->end()
                    ->end()
            ->end();
    }
}
