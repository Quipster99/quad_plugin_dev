<?php
/**
 * Badge count caching service using WordPress transients.
 *
 * Provides transient-based caching for expensive count queries used in admin menu badges.
 * Uses 5-minute TTL for balance between freshness and performance.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Admin;

class BadgeCountCache {
    /**
     * Cache TTL in seconds (5 minutes).
     */
    private const CACHE_TTL = 300;

    /**
     * Transient key prefix.
     */
    private const TRANSIENT_PREFIX = 'qpm_badge_count_';

    /**
     * Get cached count or execute callback to generate it.
     *
     * @param string $cache_key Unique cache key (e.g., 'incomplete_boms', 'po_candidates')
     * @param callable $callback Function to execute if cache is empty or expired
     *
     * @return int Cached count or newly generated count
     */
    public function get_or_set(string $cache_key, callable $callback): int {
        $transient_key = self::TRANSIENT_PREFIX . $cache_key;

        // Attempt to get cached value
        $cached_value = get_transient($transient_key);

        if ($cached_value !== false) {
            // Cache hit - return cached integer
            return (int) $cached_value;
        }

        // Cache miss - execute callback to generate count
        $count = (int) $callback();

        // Store in cache
        set_transient($transient_key, $count, self::CACHE_TTL);

        return $count;
    }

    /**
     * Invalidate (delete) a specific cache key.
     *
     * @param string $cache_key Cache key to invalidate
     *
     * @return bool True if transient was deleted, false otherwise
     */
    public function invalidate(string $cache_key): bool {
        $transient_key = self::TRANSIENT_PREFIX . $cache_key;
        return delete_transient($transient_key);
    }

    /**
     * Invalidate all badge count caches.
     *
     * @return void
     */
    public function invalidate_all(): void {
        // Known cache keys
        $cache_keys = [
            'incomplete_boms',
            'po_candidates',
        ];

        foreach ($cache_keys as $key) {
            $this->invalidate($key);
        }
    }

    /**
     * Get cache TTL in seconds.
     *
     * @return int Cache TTL (300 seconds = 5 minutes)
     */
    public static function get_cache_ttl(): int {
        return self::CACHE_TTL;
    }

    /**
     * Check if a cache key exists and is not expired.
     *
     * @param string $cache_key Cache key to check
     *
     * @return bool True if cache exists and is valid
     */
    public function has_cache(string $cache_key): bool {
        $transient_key = self::TRANSIENT_PREFIX . $cache_key;
        return get_transient($transient_key) !== false;
    }
}
