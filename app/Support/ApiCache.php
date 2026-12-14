<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

class ApiCache
{
    /**
     * Per-request memoized group versions so repeated key builds avoid disk reads.
     *
     * @var array<string, int>
     */
    private static array $versions = [];

    /**
     * Get the current integer version for a cache invalidation group.
     */
    public static function version(string $group): int
    {
        if (!isset(self::$versions[$group])) {
            self::$versions[$group] = (int) Cache::get('api_cache_v:' . $group, 1);
        }

        return self::$versions[$group];
    }

    /**
     * Bump one or more cache invalidation groups immediately.
     */
    public static function bump(string ...$groups): void
    {
        foreach ($groups as $group) {
            $next = ((int) Cache::get('api_cache_v:' . $group, 1)) + 1;
            Cache::forever('api_cache_v:' . $group, $next);
            self::$versions[$group] = $next;
        }
    }

    /**
     * Build a deterministic versioned cache key.
     *
     * @param  array<int, string>  $extraGroups
     */
    public static function key(string $group, string $suffix, array $extraGroups = []): string
    {
        $groups = array_values(array_unique(array_merge([$group], $extraGroups)));
        $versionParts = [];
        foreach ($groups as $g) {
            $versionParts[] = $g . ':' . self::version($g);
        }

        return 'api_v1:' . $group . ':' . md5(implode('|', $versionParts) . '|' . $suffix);
    }

    /**
     * Remember a value in cache using versioned invalidation groups.
     *
     * @param  array<int, string>  $extraGroups
     */
    public static function remember(
        string $group,
        string $suffix,
        int $ttlSeconds,
        callable $callback,
        array $extraGroups = []
    ): mixed {
        $cacheKey = self::key($group, $suffix, $extraGroups);

        return Cache::remember($cacheKey, $ttlSeconds, $callback);
    }

    /**
     * Round coordinates into a spatial grid bucket so nearby users share cached responses.
     * 2 decimals ≈ 1.1 km grid; 3 decimals ≈ 110 m grid.
     */
    public static function coordBucket(mixed $lat, mixed $lng, int $decimals = 2): string
    {
        $cleanLat = is_string($lat) ? trim($lat, " \t\n\r\0\x0B\"'") : $lat;
        $cleanLng = is_string($lng) ? trim($lng, " \t\n\r\0\x0B\"'") : $lng;

        if (!is_numeric($cleanLat) || !is_numeric($cleanLng)) {
            return 'none';
        }

        return number_format(round((float) $cleanLat, $decimals), $decimals, '.', '')
            . ','
            . number_format(round((float) $cleanLng, $decimals), $decimals, '.', '');
    }
}
