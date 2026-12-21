<?php

namespace App\Features\Customers\Application\Services;

use Illuminate\Support\Facades\Cache;

/**
 * One version counter for all customer reference data (parcel types,
 * branches, shipping prices, cities/districts incl. delivery prices).
 *
 * Why: the reference lists were cached for 10 minutes with NO
 * invalidation, so an admin-approved parcel type (or a new branch /
 * price) could stay invisible in the customer app for up to 10
 * minutes. Now every mutation of those models bumps this counter
 * (ReferenceDataObserver), the cached lists are keyed by version —
 * a bump makes the next read rebuild immediately — and clients can
 * poll the tiny version endpoint / send If-None-Match instead of
 * re-downloading lists. One cache read per request; no DB query.
 */
final class ReferenceDataVersion
{
    private const VERSION_KEY = 'reference:version';

    public static function current(): int
    {
        $version = Cache::get(self::VERSION_KEY);

        if ($version === null) {
            // Seed from the clock, not 1: if the cache is ever
            // flushed, the version restarts ABOVE any value a client
            // already holds, so nobody mistakes new data for old.
            $version = time();
            Cache::add(self::VERSION_KEY, $version);
            $version = (int) Cache::get(self::VERSION_KEY, $version);
        }

        return (int) $version;
    }

    public static function bump(): int
    {
        self::current();

        $version = Cache::increment(self::VERSION_KEY);

        if ($version === false) {
            // Store without atomic increment support for a missing
            // key: fall back to a clock-based value above the old one.
            $version = max(time(), self::current() + 1);
            Cache::forever(self::VERSION_KEY, $version);
        }

        return (int) $version;
    }

    public static function etag(string $resource, ?int $version = null): string
    {
        return '"ref-'.$resource.'-v'.($version ?? self::current()).'"';
    }
}
