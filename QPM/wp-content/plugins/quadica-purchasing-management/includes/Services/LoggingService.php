<?php
/**
 * Minimal logging helper.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Services;

class LoggingService {
    public function info(string $message): void {
        $this->log($message);
    }

    public function warn(string $message): void {
        $this->log('WARNING: ' . $message);
    }

    public function error(string $message): void {
        $this->log('ERROR: ' . $message);
    }

    public function debug(string $message): void {
        $this->log('DEBUG: ' . $message);
    }

    private function log(string $message): void {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log('[QPM] ' . $message);
        }
    }
}
