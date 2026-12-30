<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Expands simple non-nested spintax groups ({option A|option B|option C})
 * so repeated AI generations and collage frames produce varied results.
 */
final class PromptExpander
{
    private const PATTERN = '/\{([^{}|]+\|[^{}]+)\}/';

    /**
     * Resolve all `{a|b|c}` groups in `$template`.
     *
     * When `$variantIndex` is provided (e.g. collage frame index 0..N), each
     * group rotates deterministically from a per-job `$seed` offset so frames
     * inside the same collage do not repeat options until exhausted.
     */
    public static function expand(string $template, ?int $variantIndex = null, ?int $seed = null): string
    {
        if (!str_contains($template, '{') || !str_contains($template, '|')) {
            return $template;
        }

        $effectiveSeed = $variantIndex !== null ? ($seed ?? random_int(0, PHP_INT_MAX)) : 0;
        $groupIndex = 0;

        $expanded = preg_replace_callback(
            self::PATTERN,
            static function (array $matches) use ($variantIndex, $effectiveSeed, &$groupIndex): string {
                $options = array_values(array_filter(
                    array_map('trim', explode('|', $matches[1])),
                    static fn (string $option): bool => $option !== '',
                ));
                $count = count($options);
                if ($count < 1) {
                    return $matches[0];
                }

                if ($variantIndex === null) {
                    return $options[random_int(0, $count - 1)];
                }

                $offset = abs(crc32($effectiveSeed . ':' . $groupIndex));
                $groupIndex++;

                return $options[($offset + max(0, $variantIndex)) % $count];
            },
            $template,
        );

        return is_string($expanded) ? $expanded : $template;
    }
}
