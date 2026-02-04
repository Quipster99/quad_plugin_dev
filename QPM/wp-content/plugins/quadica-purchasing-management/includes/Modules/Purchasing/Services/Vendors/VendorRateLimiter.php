<?php
/**
 * Simple transient-backed rate limiter for vendor requests.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors;

class VendorRateLimiter {
    private const TRANSIENT_PREFIX = 'qpm_vendor_rate_';
    private const DEFAULT_INTERVAL = 5;

    private int $request_interval;

    public function __construct(?int $request_interval = null) {
        // If no interval provided, read from WordPress options
        if ($request_interval === null) {
            $request_interval = (int) get_option('qpm_rate_limit_interval', self::DEFAULT_INTERVAL);
        }

        $this->request_interval = max(1, min(60, $request_interval));
    }

    public function can_request(string $vendor_id): bool {
        $key = self::TRANSIENT_PREFIX . $vendor_id;
        $timestamp = (int) get_transient($key);
        $now = time();

        if ($timestamp === 0 || ($now - $timestamp) >= $this->request_interval) {
            set_transient($key, $now, $this->request_interval);
            return true;
        }

        return false;
    }

    public function throttle_until(string $vendor_id): int {
        $key = self::TRANSIENT_PREFIX . $vendor_id;
        $timestamp = (int) get_transient($key);
        if ($timestamp === 0) {
            return 0;
        }

        $remaining = ($timestamp + $this->request_interval) - time();
        return max(0, $remaining);
    }
}
