<?php

namespace Photobooth\Utility;

final class EventSymbolUtility
{
    /** @var string[] */
    public const NON_SINGLE_ICON_KEYS = ['password_toggle', 'slideshow_toggle'];

    /** @var string[] */
    public const SPIN_ICON_KEYS = ['admin_save', 'mail_submit', 'spinner'];

    /**
     * Keep the historical Font Awesome options so existing setups stay selectable.
     *
     * @var array<string, string>
     */
    private const LEGACY_FONT_AWESOME_ICONS = [
        'fa-solid fa-camera' => 'Camera',
        'fa-solid fa-camera-retro' => 'Camera Retro',
        'fa-solid fa-cake-candles' => 'Birthday Cake',
        'fa-solid fa-gift' => 'Gift',
        'fa-solid fa-tree' => 'Tree',
        'fa-solid fa-snowflake' => 'Snowflake',
        'fa-regular fa-heart' => 'Heart',
        'fa-solid fa-heart' => 'Heart (Filled)',
        'fa-solid fa-heart-pulse' => 'Heartbeat',
        'fa-brands fa-apple' => 'Apple',
        'fa-solid fa-anchor' => 'Anchor',
        'fa-solid fa-champagne-glasses' => 'Champagne Glasses',
        'fa-solid fa-gears' => 'Gears',
        'fa-solid fa-users' => 'People',
        'fa-solid fa-sun' => 'Sun',
    ];

    /**
     * Lucide fallbacks used only for dual rendering contexts.
     *
     * @var array<string, string>
     */
    private const LEGACY_TO_LUCIDE_MAP = [
        'fa-camera' => 'camera',
        'fa-camera-retro' => 'camera',
        'fa-birthday-cake' => 'cake',
        'fa-gift' => 'gift',
        'fa-tree' => 'tree-pine',
        'fa-snowflake' => 'snowflake',
        'fa-heart-o' => 'heart',
        'fa-regular fa-heart' => 'heart',
        'fa-solid fa-heart' => 'heart',
        'fa-solid fa-heart-pulse' => 'heart-pulse',
        'fa-brands fa-apple' => 'apple',
        'fa-anchor' => 'anchor',
        'fa-light fa-champagne-glasses' => 'party-popper',
        'fa-champagne-glasses' => 'party-popper',
        'fa-gears' => 'cog',
        'fa-cogs' => 'cog',
        'fa-users' => 'users',
    ];

    private const CUSTOM_IMAGE_PREFIX = 'image:';
    private const CUSTOM_IMAGE_DIRECTORY = 'private/images/event-symbols/';

    /**
     * @var string[]
     */
    private const CUSTOM_IMAGE_EXTENSIONS = ['svg', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'avif'];

    public static function normalize(?string $value): string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return 'camera';
        }

        $lower = strtolower($value);

        if (str_starts_with($lower, self::CUSTOM_IMAGE_PREFIX) || self::looksLikeCustomImagePath($value)) {
            $customImage = self::normalizeCustomImageValue($value);
            return $customImage !== '' ? $customImage : 'camera';
        }

        if (str_starts_with($lower, 'lucide:')) {
            $lucide = self::normalizeLucideName(substr($value, 7));
            return $lucide !== '' ? $lucide : 'camera';
        }
        if (str_starts_with($lower, 'fa:')) {
            $faClasses = self::sanitizeFontAwesomeClasses(substr($value, 3));
            return $faClasses !== '' ? $faClasses : 'fa fa-camera';
        }
        if (str_starts_with($lower, 'iconify:')) {
            $iconify = self::normalizeIconifyName(substr($value, 8));
            return $iconify !== '' ? 'iconify:' . $iconify : 'iconify:mdi:camera';
        }

        if (self::isFontAwesomeSymbol($lower)) {
            $faClasses = self::sanitizeFontAwesomeClasses($lower);
            return $faClasses !== '' ? $faClasses : 'fa fa-camera';
        }

        if (self::isIconifySymbol($lower)) {
            $iconify = self::normalizeIconifyName($lower);
            return $iconify !== '' ? 'iconify:' . $iconify : 'iconify:mdi:camera';
        }

        $lucide = self::normalizeLucideName($value);
        return $lucide !== '' ? $lucide : 'camera';
    }

    public static function isFontAwesomeSymbol(?string $value): bool
    {
        $value = strtolower(trim((string)$value));
        if ($value === '') {
            return false;
        }

        if (isset(self::LEGACY_FONT_AWESOME_ICONS[$value])) {
            return true;
        }

        return preg_match('/(^|\\s)fa($|\\s)|fa-[a-z0-9-]+/', $value) === 1;
    }

    public static function sanitizeFontAwesomeClasses(?string $value): string
    {
        $value = strtolower(trim((string)$value));
        if ($value === '') {
            return '';
        }

        $tokens = preg_split('/\\s+/', $value) ?: [];
        $classes = [];
        foreach ($tokens as $token) {
            $token = trim($token);
            if ($token === '' || preg_match('/^fa(?:-[a-z0-9-]+)?$/', $token) !== 1) {
                continue;
            }
            $classes[$token] = true;
        }

        if (!isset($classes['fa']) && count($classes) > 0) {
            $classes = ['fa' => true] + $classes;
        }

        // Must contain at least one icon class, not only style wrappers.
        $hasIconClass = false;
        foreach (array_keys($classes) as $className) {
            if (str_starts_with($className, 'fa-') && !in_array($className, ['fa-solid', 'fa-regular', 'fa-brands', 'fa-light', 'fa-thin', 'fa-sharp', 'fa-classic'], true)) {
                $hasIconClass = true;
                break;
            }
        }

        if (!$hasIconClass) {
            return '';
        }

        return implode(' ', array_keys($classes));
    }

    public static function sanitizeSvg(string $content): ?string
    {
        if (trim($content) === '' || preg_match('/<!(?:DOCTYPE|ENTITY)/i', $content) === 1) {
            return null;
        }

        if (!class_exists(\DOMDocument::class)) {
            return null;
        }

        $previousUseInternalErrors = libxml_use_internal_errors(true);
        $dom = new \DOMDocument('1.0', 'UTF-8');
        try {
            $loaded = $dom->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseInternalErrors);
        }

        if (!$loaded || !$dom->documentElement || strtolower($dom->documentElement->localName ?? '') !== 'svg') {
            return null;
        }
        $rootNamespace = (string) ($dom->documentElement->namespaceURI ?? '');
        if ($rootNamespace !== '' && $rootNamespace !== 'http://www.w3.org/2000/svg') {
            return null;
        }

        $allowedTags = [
            'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon',
            'defs', 'clippath', 'mask', 'title', 'desc', 'lineargradient', 'radialgradient', 'stop',
        ];
        $allowedAttrs = [
            'viewbox', 'width', 'height', 'fill', 'fill-opacity', 'fill-rule', 'clip-rule',
            'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit',
            'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'transform',
            'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'points',
            'id', 'class', 'clip-path', 'mask', 'offset', 'stop-color', 'stop-opacity',
            'gradientunits', 'gradienttransform', 'preserveaspectratio', 'href', 'xlink:href',
        ];

        $sanitizeNode = static function (\DOMNode $node) use (&$sanitizeNode, $allowedTags, $allowedAttrs): void {
            $children = [];
            foreach ($node->childNodes as $child) {
                $children[] = $child;
            }
            foreach ($children as $child) {
                if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction || $child instanceof \DOMDocumentType) {
                    $node->removeChild($child);
                    continue;
                }
                if (!$child instanceof \DOMElement) {
                    continue;
                }
                $tag = strtolower($child->localName ?? $child->nodeName);
                if (!in_array($tag, $allowedTags, true)) {
                    $node->removeChild($child);
                    continue;
                }
                if ($child->hasAttributes()) {
                    $toRemove = [];
                    foreach ($child->attributes as $attr) {
                        $attrName = strtolower($attr->nodeName);
                        $attrVal = trim($attr->value);
                        if (str_starts_with($attrName, 'on') || !in_array($attrName, $allowedAttrs, true)) {
                            $toRemove[] = $attr->nodeName;
                            continue;
                        }
                        if (($attrName === 'href' || $attrName === 'xlink:href') && !str_starts_with($attrVal, '#')) {
                            $toRemove[] = $attr->nodeName;
                            continue;
                        }
                        if (preg_match('/javascript\s*:|data\s*:|vbscript\s*:|url\s*\(\s*[\'"]?\s*(?!#)/i', $attrVal) === 1) {
                            $toRemove[] = $attr->nodeName;
                        }
                    }
                    foreach ($toRemove as $name) {
                        $child->removeAttribute($name);
                    }
                }
                $sanitizeNode($child);
            }
        };

        $root = $dom->documentElement;
        $sanitizeNode($root);
        if ($root->hasAttributes()) {
            $toRemove = [];
            foreach ($root->attributes as $attr) {
                $attrName = strtolower($attr->nodeName);
                $attrVal = trim($attr->value);
                if (
                    str_starts_with($attrName, 'on')
                    || !in_array($attrName, $allowedAttrs, true)
                    || (($attrName === 'href' || $attrName === 'xlink:href') && !str_starts_with($attrVal, '#'))
                    || preg_match('/javascript\s*:|data\s*:|vbscript\s*:|url\s*\(\s*[\'"]?\s*(?!#)/i', $attrVal) === 1
                ) {
                    $toRemove[] = $attr->nodeName;
                }
            }
            foreach ($toRemove as $name) {
                $root->removeAttribute($name);
            }
        }

        $sanitized = $dom->saveXML($root);
        return is_string($sanitized) && trim($sanitized) !== '' ? $sanitized : null;
    }

    public static function normalizeLucideName(?string $value): string
    {
        $value = strtolower(trim((string)$value));
        $value = preg_replace('/[^a-z0-9-]+/', '-', $value);
        $value = preg_replace('/-+/', '-', (string)$value);
        return trim((string)$value, '-');
    }

    public static function isIconifySymbol(?string $value): bool
    {
        $value = strtolower(trim((string)$value));
        if ($value === '') {
            return false;
        }

        if (str_starts_with($value, 'iconify:')) {
            $value = substr($value, 8);
        }

        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*:[a-z0-9][a-z0-9._-]*$/', $value) === 1;
    }

    public static function normalizeIconifyName(?string $value): string
    {
        $value = strtolower(trim((string)$value));
        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, 'iconify:')) {
            $value = substr($value, 8);
        }

        if (strpos($value, ':') === false) {
            return '';
        }

        [$prefix, $icon] = explode(':', $value, 2);
        $prefix = preg_replace('/[^a-z0-9-]+/', '', $prefix);
        $prefix = preg_replace('/-+/', '-', (string)$prefix);
        $prefix = trim((string)$prefix, '-');

        $icon = preg_replace('/[^a-z0-9._-]+/', '-', $icon);
        $icon = preg_replace('/-+/', '-', (string)$icon);
        $icon = trim((string)$icon, '-._');

        if ($prefix === '' || $icon === '') {
            return '';
        }

        return $prefix . ':' . $icon;
    }

    public static function normalizeCustomImageValue(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $lower = strtolower($value);
        if (str_starts_with($lower, self::CUSTOM_IMAGE_PREFIX)) {
            $value = substr($value, strlen(self::CUSTOM_IMAGE_PREFIX));
        }

        $value = str_replace('\\', '/', $value);
        $value = ltrim($value, '/');
        $value = preg_replace('#/+#', '/', $value);
        $value = (string) $value;

        if ($value === '' || str_contains($value, "\0") || str_contains($value, '..')) {
            return '';
        }

        if (preg_match('/^[A-Za-z0-9._\/-]+$/', $value) !== 1) {
            return '';
        }

        if (!str_starts_with(strtolower($value), self::CUSTOM_IMAGE_DIRECTORY)) {
            return '';
        }

        $extension = strtolower(pathinfo($value, PATHINFO_EXTENSION));
        if ($extension === '' || !in_array($extension, self::CUSTOM_IMAGE_EXTENSIONS, true)) {
            return '';
        }

        return self::CUSTOM_IMAGE_PREFIX . $value;
    }

    public static function isCustomImageSymbol(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return false;
        }

        if (self::normalizeCustomImageValue($value) !== '') {
            return true;
        }

        $normalized = self::normalize($value);
        return str_starts_with(strtolower($normalized), self::CUSTOM_IMAGE_PREFIX);
    }

    public static function getCustomImagePath(?string $value): string
    {
        $normalizedCustom = self::normalizeCustomImageValue($value);
        if ($normalizedCustom === '') {
            $normalizedCustom = self::normalize($value);
        }

        if (!str_starts_with(strtolower($normalizedCustom), self::CUSTOM_IMAGE_PREFIX)) {
            return '';
        }

        return substr($normalizedCustom, strlen(self::CUSTOM_IMAGE_PREFIX));
    }

    public static function getCustomImagePublicPath(?string $value): string
    {
        $path = self::getCustomImagePath($value);
        if ($path === '') {
            return '';
        }

        return PathUtility::getPublicPath($path);
    }

    public static function getCustomImageDirectory(): string
    {
        return rtrim(self::CUSTOM_IMAGE_DIRECTORY, '/');
    }

    /**
     * @return string[]
     */
    public static function getAllowedCustomImageExtensions(): array
    {
        return self::CUSTOM_IMAGE_EXTENSIONS;
    }

    public static function getSymbolType(?string $value): string
    {
        $normalized = self::normalize($value);

        if (self::isCustomImageSymbol($normalized)) {
            return 'image';
        }

        if (self::isFontAwesomeSymbol($normalized)) {
            return 'fa';
        }

        $normalized = strtolower(trim($normalized));
        if (str_starts_with($normalized, 'iconify:') || self::isIconifySymbol($normalized)) {
            return 'iconify';
        }

        return 'lucide';
    }

    public static function normalizeIcon(?string $value, string $fallback = ''): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return $fallback;
        }

        return self::normalize($value);
    }

    /**
     * @param array<string, mixed> $icons
     * @param array<string, mixed> $defaultIcons
     *
     * @return array<string, mixed>
     */
    public static function normalizeIconsConfig(array $icons, array $defaultIcons = []): array
    {
        foreach ($icons as $key => $value) {
            if (in_array($key, self::NON_SINGLE_ICON_KEYS, true)) {
                continue;
            }
            if (!is_string($value)) {
                continue;
            }
            $fallback = is_string($defaultIcons[$key] ?? null) ? $defaultIcons[$key] : '';
            $icons[$key] = self::normalizeIcon($value, $fallback);
        }

        return $icons;
    }

    public static function renderHtml(?string $value, string $extraClasses = '', bool $spin = false): string
    {
        $normalized = self::normalizeIcon($value, '');
        if ($normalized === '') {
            return '';
        }

        $esc = static fn (string $raw): string => htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $extra = trim($extraClasses);
        $extraSuffix = $extra !== '' ? ' ' . $extra : '';
        $spinClass = $spin ? ' ui-symbol-spin' : '';
        $type = self::getSymbolType($normalized);

        if ($type === 'fa') {
            $faClasses = self::getFontAwesomeClasses($normalized);
            if ($faClasses === '') {
                return '';
            }
            if ($spin && !preg_match('/(^|\s)fa-spin(\s|$)/', $faClasses)) {
                $faClasses .= ' fa-spin';
            }
            return '<i class="' . $esc(trim($faClasses . $extraSuffix)) . '" aria-hidden="true"></i>';
        }

        if ($type === 'iconify') {
            $iconifyName = self::getIconifyName($normalized);
            $classes = trim('ui-symbol-icon ui-symbol-iconify' . $extraSuffix . $spinClass);
            $inlineSvg = self::getCachedIconifySvg($iconifyName, $classes);
            if ($inlineSvg !== null) {
                return $inlineSvg;
            }
            return '<iconify-icon class="' . $esc($classes) . '" icon="' . $esc($iconifyName) . '" aria-hidden="true"></iconify-icon>';
        }

        if ($type === 'image') {
            $publicPath = self::getCustomImagePublicPath($normalized);
            if ($publicPath === '') {
                return '';
            }
            return '<img class="' . $esc(trim('ui-symbol-icon ui-symbol-image' . $extraSuffix . $spinClass)) . '" src="' . $esc($publicPath) . '" alt="" aria-hidden="true">';
        }

        $lucideName = self::getLucideFallback($normalized);
        return '<i class="' . $esc(trim('ui-symbol-icon ui-symbol-lucide' . $extraSuffix . $spinClass)) . '" data-lucide="' . $esc($lucideName) . '" aria-hidden="true"></i>';
    }

    public static function getCachedIconifySvg(?string $value, string $classes = 'ui-symbol-icon ui-symbol-iconify'): ?string
    {
        $iconifyName = self::normalizeIconifyName($value);
        if ($iconifyName === '') {
            return null;
        }

        /** @var array<string, string|null> $requestCache */
        static $requestCache = [];
        /** @var int $svgInstanceCounter */
        static $svgInstanceCounter = 0;

        $safeFile = str_replace(':', '--', $iconifyName) . '.svg';
        $cachePath = PathUtility::getAbsolutePath('private/cache/event-icons/iconify/' . $safeFile);
        $cacheKey = $cachePath . '|' . (is_file($cachePath) ? (int) filemtime($cachePath) : 0);

        if (!array_key_exists($cacheKey, $requestCache)) {
            $candidates = [
                $cachePath,
                PathUtility::getAbsolutePath('resources/icons/' . $safeFile),
            ];

            $svg = null;
            foreach ($candidates as $path) {
                if (!is_file($path)) {
                    continue;
                }
                $raw = @file_get_contents($path);
                if (is_string($raw) && trim($raw) !== '') {
                    $svg = self::sanitizeSvg($raw);
                    if ($svg !== null) {
                        break;
                    }
                }
            }
            $requestCache[$cacheKey] = $svg;
        }

        $svg = $requestCache[$cacheKey];
        if ($svg === null) {
            return null;
        }

        if (preg_match_all('/\bid="([^"]+)"/', $svg, $idMatches) > 0) {
            $svgInstanceCounter++;
            $idPrefix = 'uisvg-' . $svgInstanceCounter . '-';
            $ids = array_unique($idMatches[1]);
            foreach ($ids as $id) {
                $quoted = preg_quote($id, '/');
                $svg = (string) preg_replace('/\bid="' . $quoted . '"/', 'id="' . $idPrefix . $id . '"', $svg);
                $svg = (string) preg_replace('/url\(\s*#' . $quoted . '\s*\)/', 'url(#' . $idPrefix . $id . ')', $svg);
                $svg = (string) preg_replace('/\b((?:xlink:)?href)="#' . $quoted . '"/', '$1="#' . $idPrefix . $id . '"', $svg);
            }
        }

        $escClasses = htmlspecialchars(trim($classes), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $injected = preg_replace_callback(
            '/^<svg\b([^>]*)>/i',
            static function (array $matches) use ($escClasses): string {
                $attrs = (string) preg_replace('/\s(?:class|width|height|aria-hidden)="[^"]*"/i', '', $matches[1]);
                return '<svg class="' . $escClasses . '" width="1em" height="1em" aria-hidden="true"' . $attrs . '>';
            },
            $svg,
            1
        );

        return is_string($injected) ? $injected : $svg;
    }

    public static function cacheIconifySvg(?string $value): ?string
    {
        $iconifyName = self::normalizeIconifyName($value);
        if ($iconifyName === '') {
            return null;
        }

        $existing = self::getCachedIconifySvg($iconifyName);
        if ($existing !== null) {
            return $existing;
        }

        [$prefix, $name] = explode(':', $iconifyName, 2);
        $url = 'https://api.iconify.design/' . rawurlencode($prefix) . '/' . rawurlencode($name) . '.svg';
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => "User-Agent: Photobooth/icon-cache\r\nAccept: image/svg+xml\r\n",
                'timeout' => 4,
                'follow_location' => 0,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $maxBytes = 65536;
        $raw = @file_get_contents($url, false, $context, 0, $maxBytes + 1);
        if ($raw === false || strlen($raw) > $maxBytes) {
            return null;
        }
        $headers = http_get_last_response_headers() ?? [];
        if (preg_match('/\s200(?:\s|$)/', $headers[0] ?? '') !== 1) {
            return null;
        }

        $sanitized = self::sanitizeSvg($raw);
        if ($sanitized === null) {
            return null;
        }

        $safeFile = str_replace(':', '--', $iconifyName) . '.svg';
        $cachePath = PathUtility::getAbsolutePath('private/cache/event-icons/iconify/' . $safeFile);
        $cacheDir = dirname($cachePath);
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $tmpPath = $cachePath . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmpPath, $sanitized, LOCK_EX) === false) {
            @unlink($tmpPath);
        } elseif (!@rename($tmpPath, $cachePath)) {
            @unlink($tmpPath);
        }

        return self::getCachedIconifySvg($iconifyName);
    }

    /**
     * Collects locally cached inline SVGs for all Iconify icons currently used in config.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, string>
     */
    public static function collectCachedIconifySvgs(array $config): array
    {
        $candidates = [];
        $eventSymbol = $config['event']['symbol'] ?? null;
        if (is_string($eventSymbol) && $eventSymbol !== '') {
            $candidates[] = $eventSymbol;
        }
        if (isset($config['icons']) && is_array($config['icons'])) {
            foreach ($config['icons'] as $key => $value) {
                if (in_array($key, self::NON_SINGLE_ICON_KEYS, true) || !is_string($value) || $value === '') {
                    continue;
                }
                $candidates[] = $value;
            }
        }

        $svgs = [];
        foreach ($candidates as $candidate) {
            if (self::getSymbolType($candidate) !== 'iconify') {
                continue;
            }
            $iconifyName = self::getIconifyName($candidate);
            $key = 'iconify:' . $iconifyName;
            if (isset($svgs[$key])) {
                continue;
            }
            $svg = self::getCachedIconifySvg($iconifyName, '');
            if ($svg !== null) {
                $svgs[$key] = $svg;
            }
        }

        return $svgs;
    }

    public static function getLucideFallback(?string $value): string
    {
        $normalized = self::normalize($value);
        $lower = strtolower($normalized);

        if (self::isCustomImageSymbol($lower)) {
            return 'camera';
        }

        if (!self::isFontAwesomeSymbol($lower)) {
            return $lower;
        }

        if (isset(self::LEGACY_TO_LUCIDE_MAP[$lower])) {
            return self::LEGACY_TO_LUCIDE_MAP[$lower];
        }

        $tokens = preg_split('/\\s+/', $lower);
        if (!is_array($tokens)) {
            return 'camera';
        }

        foreach ($tokens as $token) {
            if (isset(self::LEGACY_TO_LUCIDE_MAP[$token])) {
                return self::LEGACY_TO_LUCIDE_MAP[$token];
            }
        }

        return 'camera';
    }

    public static function getFontAwesomeClasses(?string $value): string
    {
        $normalized = self::normalize($value);
        return self::sanitizeFontAwesomeClasses($normalized);
    }

    public static function getIconifyName(?string $value): string
    {
        $normalized = self::normalize($value);
        $lower = strtolower(trim($normalized));

        if (str_starts_with($lower, 'iconify:')) {
            $name = self::normalizeIconifyName(substr($lower, 8));
            return $name !== '' ? $name : 'mdi:camera';
        }

        if (self::isIconifySymbol($lower)) {
            $name = self::normalizeIconifyName($lower);
            return $name !== '' ? $name : 'mdi:camera';
        }

        return 'mdi:camera';
    }

    /**
     * Returns legacy event FA icons plus all free classic Font Awesome icons
     * from the locally bundled metadata (cached for fast admin rendering).
     *
     * @return array<int, array{value:string,label:string,categories:string[]}>
     */
    public static function getLegacyIconList(): array
    {
        $metadataPath = PathUtility::getAbsolutePath('node_modules/@fortawesome/fontawesome-free/metadata/icon-families.json');
        $categoriesPath = PathUtility::getAbsolutePath('node_modules/@fortawesome/fontawesome-free/metadata/categories.yml');
        $cachePath = PathUtility::getAbsolutePath('private/cache/event-icons/fa-icons.json');
        $metadataMtime = is_file($metadataPath) ? (int) filemtime($metadataPath) : 0;
        $categoriesMtime = is_file($categoriesPath) ? (int) filemtime($categoriesPath) : 0;
        $cacheVersion = 3;

        if ($metadataMtime > 0 && is_file($cachePath)) {
            $cachedRaw = @file_get_contents($cachePath);
            $cached = is_string($cachedRaw) ? json_decode($cachedRaw, true) : null;
            if (
                is_array($cached)
                && ($cached['version'] ?? 0) === $cacheVersion
                && ($cached['mtime'] ?? 0) === $metadataMtime
                && ($cached['categoriesMtime'] ?? 0) === $categoriesMtime
                && is_array($cached['icons'] ?? null)
            ) {
                /** @var array<int, array{value:string,label:string,categories:string[]}> $icons */
                $icons = $cached['icons'];
                return $icons;
            }
        }

        $faCategoryMap = [
            'photos-images' => ['photo'],
            'film-video' => ['photo'],
            'media-playback' => ['photo', 'music'],
            'food-beverage' => ['food'],
            'fruits-vegetables' => ['food'],
            'music-audio' => ['music'],
            'animals' => ['nature'],
            'nature' => ['nature'],
            'weather' => ['nature'],
            'camping' => ['nature'],
            'astronomy' => ['nature'],
            'disaster' => ['nature'],
            'energy' => ['nature', 'tools'],
            'science' => ['tools'],
            'science-fiction' => ['event'],
            'users-people' => ['people'],
            'hands' => ['people'],
            'communication' => ['people'],
            'social' => ['people'],
            'humanitarian' => ['people'],
            'medical-health' => ['people'],
            'charity' => ['people', 'love'],
            'gender' => ['people'],
            'time' => ['time'],
            'maps' => ['time'],
            'buildings' => ['time'],
            'transportation' => ['time'],
            'travel-hotel' => ['time'],
            'automotive' => ['time'],
            'maritime' => ['time'],
            'logistics' => ['time'],
            'moving' => ['time'],
            'household' => ['time'],
            'holidays' => ['event'],
            'halloween' => ['event'],
            'emoji' => ['event'],
            'sports-fitness' => ['event'],
            'gaming' => ['event'],
            'childhood' => ['event'],
            'shopping' => ['event'],
            'clothing-fashion' => ['event'],
            'marketing' => ['event'],
            'religion' => ['event'],
            'political' => ['event'],
            'arrows' => ['tools'],
            'design' => ['tools'],
            'editing' => ['tools'],
            'devices-hardware' => ['tools'],
            'files' => ['tools'],
            'security' => ['tools'],
            'shapes' => ['tools'],
            'spinners' => ['tools'],
            'toggle' => ['tools'],
            'connectivity' => ['tools'],
            'coding' => ['tools'],
            'construction' => ['tools'],
            'text-formatting' => ['tools'],
            'writing' => ['tools'],
            'alert' => ['tools'],
            'accessibility' => ['tools'],
            'business' => ['tools'],
            'money' => ['tools'],
            'charts-diagrams' => ['tools'],
            'education' => ['tools'],
            'mathematics' => ['tools'],
            'numbers' => ['tools'],
            'alphabet' => ['tools'],
            'punctuation-symbols' => ['tools'],
        ];

        $iconGroupsByName = [];
        if ($categoriesMtime > 0) {
            $lines = @file($categoriesPath, FILE_IGNORE_NEW_LINES);
            if (is_array($lines)) {
                $currentCategory = '';
                $inIcons = false;
                foreach ($lines as $line) {
                    if (preg_match('/^([a-z0-9-]+):\s*$/', $line, $m) === 1) {
                        $currentCategory = $m[1];
                        $inIcons = false;
                        continue;
                    }
                    if ($currentCategory === '') {
                        continue;
                    }
                    if (preg_match('/^\s{2}icons:\s*$/', $line) === 1) {
                        $inIcons = true;
                        continue;
                    }
                    if ($inIcons) {
                        if (preg_match('/^\s{4}-\s+([a-z0-9-]+)\s*$/', $line, $m) === 1) {
                            foreach ($faCategoryMap[$currentCategory] ?? [] as $group) {
                                $iconGroupsByName[$m[1]][$group] = true;
                            }
                        } elseif (preg_match('/^\s{2}[a-z]/', $line) === 1) {
                            $inIcons = false;
                        }
                    }
                }
            }
        }

        $resolveCategories = static function (string $name, string $label) use ($iconGroupsByName): array {
            $cats = ['legacy' => true, 'all' => true];
            foreach (array_keys($iconGroupsByName[$name] ?? []) as $group) {
                $cats[$group] = true;
            }
            $haystack = strtolower($name . ' ' . $label);
            if (preg_match('/heart|love|wedding|ring|kiss|romance|rose/', $haystack) === 1) {
                $cats['love'] = true;
            }
            if (preg_match('/camera|photo|video|selfie|image|gallery|film/', $haystack) === 1) {
                $cats['photo'] = true;
            }
            if (preg_match('/party|balloon|cake|gift|champagne|confetti|sparkle|crown|star/', $haystack) === 1) {
                $cats['event'] = true;
            }
            return array_keys($cats);
        };

        $result = [];
        $seen = [];
        $addEntry = static function (string $value, string $label, string $baseName = '') use (&$result, &$seen, $resolveCategories): void {
            $normalized = self::sanitizeFontAwesomeClasses($value);
            if ($normalized === '' || isset($seen[$normalized])) {
                return;
            }
            if ($baseName === '' && preg_match('/fa-([a-z0-9-]+)$/', $normalized, $m) === 1) {
                $baseName = $m[1];
            }
            $seen[$normalized] = true;
            $result[] = [
                'value' => $normalized,
                'label' => $label,
                'categories' => $resolveCategories($baseName, $label),
            ];
        };

        foreach (self::LEGACY_FONT_AWESOME_ICONS as $value => $label) {
            $addEntry($value, $label);
        }

        if ($metadataMtime > 0) {
            $raw = @file_get_contents($metadataPath);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                foreach ($decoded as $name => $info) {
                    if (!is_string($name) || !is_array($info)) {
                        continue;
                    }
                    $label = trim((string) ($info['label'] ?? $name));
                    $freeStyles = $info['familyStylesByLicense']['free'] ?? [];
                    if (!is_array($freeStyles)) {
                        continue;
                    }
                    foreach ($freeStyles as $entry) {
                        if (!is_array($entry) || ($entry['family'] ?? '') !== 'classic') {
                            continue;
                        }
                        $style = (string) ($entry['style'] ?? '');
                        if (!in_array($style, ['solid', 'regular', 'brands'], true)) {
                            continue;
                        }
                        $styleLabel = $style === 'solid' ? $label : $label . ' (' . ucfirst($style) . ')';
                        $addEntry('fa-' . $style . ' fa-' . $name, $styleLabel, $name);
                    }
                }
            }

            $cacheDir = dirname($cachePath);
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            $encoded = json_encode(
                ['version' => $cacheVersion, 'mtime' => $metadataMtime, 'categoriesMtime' => $categoriesMtime, 'icons' => $result],
                JSON_UNESCAPED_SLASHES
            );
            if (is_string($encoded)) {
                $tmpPath = $cachePath . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
                if (@file_put_contents($tmpPath, $encoded, LOCK_EX) !== false && !@rename($tmpPath, $cachePath)) {
                    @unlink($tmpPath);
                }
            }
        }

        return $result;
    }

    private static function looksLikeCustomImagePath(string $value): bool
    {
        $normalized = strtolower(str_replace('\\', '/', ltrim(trim($value), '/')));
        return str_starts_with($normalized, self::CUSTOM_IMAGE_DIRECTORY);
    }
}
