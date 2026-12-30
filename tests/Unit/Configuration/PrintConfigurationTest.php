<?php

namespace Photobooth\Tests\Unit\Configuration;

use Photobooth\Configuration\PhotoboothConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class PrintConfigurationTest extends TestCase
{
    public function testUnlockNoticeIsOptionalAndKeepsTheConfiguredText(): void
    {
        $processor = new Processor();
        $definition = new PhotoboothConfiguration();

        $existing = $processor->processConfiguration($definition, [['print' => ['limit' => 10]]]);
        self::assertSame('', $existing['print']['unlock_notice']);

        $blank = $processor->processConfiguration($definition, [['print' => ['unlock_notice' => "  \t  "]]]);
        self::assertSame('', $blank['print']['unlock_notice']);

        $notice = 'Beim Entsperren gelten die Preise aus dem Angebot „Foto & Druck“. ';
        $configured = $processor->processConfiguration($definition, [['print' => ['unlock_notice' => $notice]]]);
        self::assertSame(rtrim($notice), $configured['print']['unlock_notice']);
    }
}
