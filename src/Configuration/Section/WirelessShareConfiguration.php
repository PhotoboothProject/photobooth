<?php

namespace Photobooth\Configuration\Section;

use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

final class WirelessShareConfiguration
{
    public static function getNode(): NodeDefinition
    {
        return (new TreeBuilder('wireless_share'))->getRootNode()->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->booleanNode('enabled')->defaultFalse()->end()
                ->booleanNode('from_result')->defaultTrue()->end()
                ->booleanNode('from_gallery')->defaultTrue()->end()
                ->booleanNode('quickshare_enabled')->defaultTrue()->end()
                ->booleanNode('airdrop_enabled')->defaultTrue()->end()
                ->booleanNode('show_guide_video')->defaultTrue()->end()
                ->booleanNode('prefer_ble')->defaultTrue()->end()
                ->enumNode('ble_compress')
                    ->values(['off', 'on_demand', 'always'])
                    ->defaultValue('off')
                    ->beforeNormalization()
                        ->ifTrue()->then(static fn (): string => 'always')
                        ->ifFalse()->then(static fn (): string => 'off')
                        ->end()
                    ->end()
                ->scalarNode('device_name')->defaultValue('Photobooth')->end()
                ->scalarNode('button_label')->defaultValue('')->end()
                ->scalarNode('daemon_url')->defaultValue('http://127.0.0.1:8788')->end()
                ->scalarNode('quickshare_video')->defaultValue('private/videos/wireless-share/quickshare.mp4')->end()
                ->scalarNode('airdrop_video')->defaultValue('private/videos/wireless-share/airdrop.mp4')->end()
                ->scalarNode('modal_title')->defaultValue('')->end()
                ->scalarNode('select_prompt')->defaultValue('')->end()
                ->scalarNode('android_hint')->defaultValue('')->end()
                ->scalarNode('iphone_hint')->defaultValue('')->end()
                ->scalarNode('guide_caption')->defaultValue('')->end()
                ->scalarNode('android_title')->defaultValue('')->end()
                ->scalarNode('android_sub')->defaultValue('')->end()
                ->scalarNode('iphone_title')->defaultValue('')->end()
                ->scalarNode('iphone_sub')->defaultValue('')->end()
                ->scalarNode('no_android_text')->defaultValue('')->end()
                ->scalarNode('no_iphone_text')->defaultValue('')->end()
                ->scalarNode('waiting_accept_text')->defaultValue('')->end()
                ->scalarNode('finished_text')->defaultValue('')->end()
            ->end();
    }
}
