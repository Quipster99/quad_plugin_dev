<?php
/**
 * Lightweight cache shim for future use.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Services;

class CacheService {
    public function get(string $key, $default = null) {
        $value = get_transient($key);
        return $value === false ? $default : $value;
    }

    public function set(string $key, $value, int $expiration = 300): void {
        set_transient($key, $value, $expiration);
    }

    public function delete(string $key): void {
        delete_transient($key);
    }
}
