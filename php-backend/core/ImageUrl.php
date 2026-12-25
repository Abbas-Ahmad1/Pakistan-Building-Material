<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Single rule for stored image URLs (MEDIUM batch: image_url
 * bypass). Only https (http for localhost dev), no embedded
 * credentials, a real host, bounded length; same-site relative
 * upload/image paths are also accepted. The URL is only ever
 * rendered by browsers, never fetched server-side, but a
 * credential-bearing or javascript:/data: URL must never be stored
 * and later rendered on the storefront. UploadController and
 * ProductsController must both enforce this.
 */
class ImageUrl
{
    public static function isValid(string $url): bool
    {
        if ($url === '' || strlen($url) > 2048
            || preg_match('/[\s\x00-\x1F\x7F]/', $url)) {
            return false;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            // Any same-site relative path (covers subfolder
            // installs like /pos/php-backend/uploads/...).
            return (bool)preg_match('#^/[A-Za-z0-9._\-/]+$#', $url)
                && !str_contains($url, '..');
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)$parts['host']);
        if ($scheme === 'https') {
            return filter_var($url, FILTER_VALIDATE_URL) !== false;
        }
        if ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return filter_var($url, FILTER_VALIDATE_URL) !== false;
        }
        return false;
    }
}
