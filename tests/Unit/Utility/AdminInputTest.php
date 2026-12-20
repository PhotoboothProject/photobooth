<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\AdminInput;
use PHPUnit\Framework\TestCase;

final class AdminInputTest extends TestCase
{
    public function testRenderInputDoesNotDoubleEncodeExistingEntities(): void
    {
        $html = AdminInput::renderInput([
            'type' => 'input',
            'name' => 'textonpicture[line1]',
            'value' => htmlentities("Lina\u{2019}s 18th"),
            'placeholder' => htmlentities("Lina\u{2019}s Party"),
        ], 'textonpicture:line1');

        self::assertStringContainsString('value="Lina&rsquo;s 18th"', $html);
        self::assertStringNotContainsString('&amp;rsquo;', $html);
        self::assertStringContainsString('placeholder="Lina&rsquo;s Party"', $html);
    }

    public function testRenderInputStillEscapesRawQuotesAndTags(): void
    {
        $html = AdminInput::renderInput([
            'type' => 'input',
            'name' => 'test[field]',
            'value' => 'a"b<script>',
            'placeholder' => '',
        ], 'test:field');

        self::assertStringContainsString('value="a&quot;b&lt;script&gt;"', $html);
        self::assertStringNotContainsString('<script>', $html);
    }
}
