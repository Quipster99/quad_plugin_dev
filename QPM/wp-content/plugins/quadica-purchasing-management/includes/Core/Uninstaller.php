<?php
/**
 * Plugin uninstall handler.
 *
 * @package QuadicaPurchasingManagement
 * @since 1.0.0
 */

namespace QuadicaPurchasingManagement\Core;

/**
 * Clean up simple options on uninstall.
 */
class Uninstaller {
    public static function uninstall(): void {
        delete_option('qpm_version');
        delete_option('qpm_activated_at');
        delete_option('qpm_deactivated_at');
    }
}
