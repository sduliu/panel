<?php

namespace App\Support\ServiceWebsites;

use DOMDocument;

final class WebsiteIconImage
{
    public static function encode(string $bytes): ?string
    {
        if (str_contains(substr($bytes, 0, 1024), '<svg')) {
            return self::svg($bytes);
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > 1024) {
            return null;
        }
        if ($info[2] === IMAGETYPE_ICO) {
            return strlen($bytes) <= 32768 ? 'data:image/x-icon;base64,'.base64_encode($bytes) : null;
        }
        if (! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || ! function_exists('imagecreatefromstring')) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            return null;
        }
        $scale = min(1, 48 / max($info[0], $info[1]));
        $width = max(1, (int) round($info[0] * $scale));
        $height = max(1, (int) round($info[1] * $scale));
        $thumb = imagecreatetruecolor($width, $height);
        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
        ob_start();
        imagepng($thumb);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    // Only static shapes and text, with references limited to local gradients and masks.
    private static function svg(string $bytes): ?string
    {
        if (strlen($bytes) > 32768 || preg_match('/<!DOCTYPE|<!ENTITY|\x00/i', $bytes)) {
            return null;
        }
        $doc = new DOMDocument;
        if (! @$doc->loadXML($bytes, LIBXML_NONET) || $doc->documentElement?->tagName !== 'svg') {
            return null;
        }
        // Keep the base artwork of animated favicons. Validate the remaining tree as usual.
        foreach (['animate', 'animateTransform'] as $tag) {
            foreach (iterator_to_array($doc->getElementsByTagName($tag)) as $animation) {
                $animation->remove();
            }
        }
        $allowed = ['svg', 'g', 'title', 'desc', 'defs', 'text', 'path', 'rect', 'line', 'circle', 'ellipse', 'polygon', 'polyline',
            'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'filter', 'feDropShadow', 'use', 'symbol'];
        foreach ($doc->getElementsByTagName('*') as $node) {
            if (! in_array($node->tagName, $allowed, true)) {
                return null;
            }
            foreach ($node->attributes as $attr) {
                $name = strtolower($attr->localName);
                if (str_starts_with($name, 'on') || in_array($name, ['style', 'base'], true)
                    || ($name === 'href' && ! str_starts_with($attr->value, '#'))
                    || preg_match('/url\(\s*[^#]|javascript:|@import/i', $attr->value)) {
                    return null;
                }
            }
        }

        return 'data:image/svg+xml;base64,'.base64_encode((string) $doc->saveXML($doc->documentElement));
    }
}
