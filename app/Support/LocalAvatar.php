<?php

declare(strict_types=1);

namespace App\Support;

use const ENT_QUOTES;
use const ENT_XML1;
use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOL;
use const PREG_SPLIT_NO_EMPTY;

use function array_key_last;
use function base64_encode;
use function count;
use function explode;
use function filter_var;
use function htmlspecialchars;
use function is_string;
use function max;
use function mb_strtolower;
use function mb_strtoupper;
use function mb_substr;
use function mb_substr_count;
use function mb_trim;
use function md5;
use function min;
use function preg_replace;
use function preg_split;
use function rawurlencode;
use function sprintf;

final class LocalAvatar
{
    public static function gravatarEnabled(): bool
    {
        return filter_var(config('services.gravatar.enabled', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false;
    }

    public static function gravatarUrl(?string $email, int $size = 200, string $default = 'initials', string $rating = 'g'): ?string
    {
        if (! self::gravatarEnabled()) {
            return null;
        }

        $normalized = mb_strtolower(mb_trim((string) $email));
        if ($normalized === '') {
            return null;
        }

        $boundedSize = max(1, min(2048, $size));

        return sprintf(
            'https://www.gravatar.com/avatar/%s?d=%s&r=%s&s=%d',
            md5($normalized),
            rawurlencode($default),
            rawurlencode($rating),
            $boundedSize,
        );
    }

    public static function initials(?string $name): string
    {
        $trimmed = mb_trim((string) $name);
        if ($trimmed === '' || mb_strtoupper($trimmed) === 'N/A') {
            return '?';
        }

        // Convert "Last, First Middle" (e.g. Faculty/Student fullName) to natural order.
        if (mb_substr_count($trimmed, ',') === 1) {
            [$last, $rest] = explode(',', $trimmed, 2);
            $trimmed = mb_trim(mb_trim($rest).' '.mb_trim($last));
        }

        $segments = preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY);
        if ($segments === false) {
            return '?';
        }

        $parts = [];
        foreach ($segments as $segment) {
            $letters = preg_replace('/^[^\p{L}\p{N}]+/u', '', $segment);
            if (is_string($letters) && $letters !== '') {
                $parts[] = mb_strtoupper(mb_substr($letters, 0, 1));
            }
        }

        if ($parts === []) {
            return '?';
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        return $parts[0].$parts[array_key_last($parts)];
    }

    public static function dataUri(?string $name): string
    {
        $initials = htmlspecialchars(self::initials($name), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="64" height="64" role="img" aria-label="%s">'
            .'<rect width="64" height="64" fill="#334155"/>'
            .'<text x="50%%" y="50%%" dominant-baseline="central" text-anchor="middle" fill="#f8fafc" '
            .'font-family="ui-sans-serif, system-ui, -apple-system, sans-serif" font-size="24" font-weight="600">%s</text>'
            .'</svg>',
            $initials,
            $initials,
        );

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
