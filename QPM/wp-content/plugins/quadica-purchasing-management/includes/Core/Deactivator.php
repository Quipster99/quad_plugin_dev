<?php
/**
 * Plugin deactivation handler.
 *
 * @package QuadicaPurchasingManagement
 * @since 1.0.0
 */

namespace QuadicaPurchasingManagement\Core;

/**
 * Runs cleanup during plugin deactivation.
 */
class Deactivator {
    public static function deactivate(): void {
        // Record deactivation timestamp
        update_option('qpm_deactivated_at', current_time('timestamp'));

        // Clear activation-related transients
        delete_transient('qpm_activation_in_progress');
        delete_transient('qpm_show_activation_success');

        // Clear activation error flags
        Activator::clear_activation_errors();

        // Flush rewrite rules to clean up CPT permalinks
        flush_rewrite_rules();

        // Log deactivation
        if (function_exists('error_log')) {
            error_log('QPM: Plugin deactivated - Version ' . (defined('QPM_VERSION') ? QPM_VERSION : 'unknown'));
        }
    }
}
