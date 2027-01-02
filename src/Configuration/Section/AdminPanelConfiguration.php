<?php

namespace Photobooth\Configuration\Section;

use Photobooth\Utility\AdminPanelViewHelper;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class AdminPanelConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('adminpanel'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->enumNode('view')
                    ->values(['basic', 'advanced', 'expert', 'custom'])
                    ->defaultValue('basic')
                    ->end()
                ->booleanNode('experimental_settings')->defaultValue(false)->end()
                ->arrayNode('custom_fields')
                    ->defaultValue([])
                    ->beforeNormalization()
                        ->always(static fn (mixed $value): array => AdminPanelViewHelper::normalizeCustomFields($value))
                    ->end()
                    ->scalarPrototype()->end()
                    ->end()
            ->end();
    }
}
