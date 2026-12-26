<?php

declare(strict_types=1);

namespace Photobooth\Configuration\Section;

use Photobooth\Ai\ThemeSorter;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class AiConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('ai'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultValue(false)->end()
                ->booleanNode('enable_picture')->defaultValue(true)->end()
                ->booleanNode('enable_collage')->defaultValue(false)->end()
                ->booleanNode('gallery_button')->defaultValue(false)->end()
                ->booleanNode('apply_frame_to_result')->defaultValue(false)->end()
                ->booleanNode('auto_apply')->defaultValue(false)->end()
                ->scalarNode('auto_apply_notice')->defaultValue('')->end()
                ->enumNode('provider')
                    ->values(['gemini', 'openai', 'openai_compatible', 'openrouter', 'replicate', 'comfyui', 'dry_run'])
                    ->defaultValue('gemini')
                    ->end()
                ->scalarNode('api_key')->defaultValue('')->end()
                ->scalarNode('model')->defaultValue('')->end()
                ->scalarNode('text_model')->defaultValue('')->end()
                ->scalarNode('base_url')->defaultValue('')->end()
                ->integerNode('timeout_seconds')
                    ->defaultValue(40)
                    ->min(1)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $v): int => trim($v) === '' ? 40 : (int) $v)
                        ->end()
                    ->end()
                ->integerNode('max_jobs_per_event')
                    ->defaultValue(0)
                    ->min(0)
                    ->beforeNormalization()
                        ->ifString()
                        ->then(static fn (string $v): int => (int) $v)
                        ->end()
                    ->end()
                ->arrayNode('active_themes')
                    ->defaultValue([])
                    ->scalarPrototype()->end()
                ->end()
                ->enumNode('sort_mode')
                    ->values(ThemeSorter::MODES)
                    ->defaultValue(ThemeSorter::MODE_MANUAL)
                    ->end()
                ->arrayNode('cached_models')
                    ->defaultValue([])
                    ->scalarPrototype()->end()
                ->end()
                ->arrayNode('cached_model_details')
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->ignoreExtraKeys()
                        ->children()
                            ->scalarNode('name')->end()
                            ->enumNode('kind')->values(['image', 'text', 'other'])->end()
                            ->arrayNode('resolutions')->scalarPrototype()->end()->end()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('cached_models_provider')->defaultValue('')->end()
                ->scalarNode('cached_models_base_url')->defaultValue('')->end()
            ->end();
    }

    /**
     * @param array<string, mixed> $aiConfig
     */
    public static function isAutoApplySelectionValid(array $aiConfig): bool
    {
        if (empty($aiConfig['enabled']) || empty($aiConfig['auto_apply'])) {
            return true;
        }
        $activeThemes = array_values(array_filter(
            is_array($aiConfig['active_themes'] ?? null) ? $aiConfig['active_themes'] : [],
            static fn (mixed $v): bool => is_string($v) && trim($v) !== ''
        ));

        return count($activeThemes) === 1;
    }
}
