<?php

namespace App\Support;

/**
 * Every address the Topside routes send (docs/app-api/TOPSIDE.md).
 *
 * Topside stores what it is sent and shows it to an operator's customers,
 * so an address must be the one the public uses: https://divers-hub.com,
 * whichever host answered the request. asset() and route() are no good
 * here, they use the host of the request, so a call to the test slot would
 * hand out test slot addresses for good.
 *
 * The base comes from config('services.topside.public_url')
 * (TOPSIDE_PUBLIC_URL), default https://divers-hub.com.
 */
final class TopsideUrls
{
    public const DEFAULT_BASE = 'https://divers-hub.com';

    /** The public address, no trailing slash. */
    public static function base(): string
    {
        $base = rtrim(trim((string) config('services.topside.public_url')), '/');
        return preg_match('#^https?://[^/\s]+#i', $base) ? $base : self::DEFAULT_BASE;
    }

    public static function operatorPage(object $operator): string
    {
        return self::base() . '/OperatorDetails/' . rawurlencode((string) (($operator->slug ?? null) ?: $operator->id));
    }

    public static function sitePage(object $site): string
    {
        return self::base() . '/SiteDetails/' . rawurlencode((string) (($site->slug ?? null) ?: $site->id));
    }

    /**
     * A file kept as a path under /assets: an operator's logo
     * (operators.logoUrl) or a boat's photo (boats.pic). A value stored
     * with a host keeps only its path, so it still comes out on the public
     * address. Null when there is nothing, or when it points outside /assets.
     */
    public static function asset(?string $path): ?string
    {
        $path = AssetPath::relative($path);
        if ($path === null || $path === '/' || str_contains($path, '..')) {
            return null;
        }
        [$path, $query] = array_pad(explode('?', $path, 2), 2, null);
        $path = (string) preg_replace('#^/assets(?=/)#', '', $path);
        return self::base() . '/assets' . self::encodePath($path) . ($query !== null && $query !== '' ? '?' . $query : '');
    }

    /**
     * Gallery size (max 1600 px wide) of a curated site photo. Null when
     * that copy is not on disk. An answer with many photos passes one
     * TopsidePhotoFolders to every call, so the disk is not asked about
     * each file separately.
     */
    public static function sitePhotoWeb(?string $file, ?TopsidePhotoFolders $folders = null): ?string
    {
        return self::sitePhoto($file, 'web', $folders);
    }

    /** Card size (max 480 px wide) of a curated site photo. Null when that copy is not on disk. */
    public static function sitePhotoThumb(?string $file, ?TopsidePhotoFolders $folders = null): ?string
    {
        return self::sitePhoto($file, 'web/thumb', $folders);
    }

    /**
     * The same folders and file names as SitePhoto::web() and ::thumb(),
     * with two differences: the address is on the public base, and there is
     * no falling back to the camera original (many are over 10 MB, and
     * Topside would put it on a booking page). No copy, no address.
     */
    private static function sitePhoto(?string $file, string $variant, ?TopsidePhotoFolders $folders): ?string
    {
        $file = trim((string) $file);
        if ($file === '' || !isset(SitePhoto::SIZES[$variant])) {
            return null;
        }
        $name = SitePhoto::stem($file) . '.webp';
        if (!($folders ?? new TopsidePhotoFolders())->has($variant, $name)) {
            return null;
        }
        return self::base() . '/assets' . self::encodePath('/' . SitePhoto::DIR . '/' . $variant . '/' . $name);
    }

    /** Spaces and the like in a file name must not break the address. Slashes stay. */
    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
