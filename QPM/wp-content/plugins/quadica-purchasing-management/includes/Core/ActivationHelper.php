<?php
/**
 * Activation helper utilities.
 *
 * @package QuadicaPurchasingManagement
 * @since 1.0.0
 */

namespace QuadicaPurchasingManagement\Core;

/**
 * Helper class for plugin activation tasks.
 */
class ActivationHelper {
    /**
     * Ensure ACF JSON directory is properly configured.
     *
     * @return bool True if directory is ready, false otherwise
     */
    public static function ensure_acf_json_directory(): bool {
        $json_dir = QPM_PLUGIN_DIR . 'acf-json/';

        // Check if directory exists
        if (!is_dir($json_dir)) {
            if (!wp_mkdir_p($json_dir)) {
                return false;
            }
        }

        // Check if directory is readable
        if (!is_readable($json_dir)) {
            return false;
        }

        return true;
    }

    /**
     * Get list of available ACF JSON files.
     *
     * @return array Array of JSON file paths
     */
    public static function get_acf_json_files(): array {
        $json_dir = QPM_PLUGIN_DIR . 'acf-json/';

        if (!is_dir($json_dir)) {
            return [];
        }

        $files = glob($json_dir . '*.json');
        return $files ?: [];
    }

    /**
     * Validate ACF JSON file format.
     *
     * @param string $file_path Path to JSON file
     * @return bool True if valid, false otherwise
     */
    public static function validate_acf_json_file(string $file_path): bool {
        if (!file_exists($file_path) || !is_readable($file_path)) {
            return false;
        }

        $content = file_get_contents($file_path);
        if ($content === false) {
            return false;
        }

        $data = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return false;
        }

        // Check required ACF field group structure
        $required_keys = ['key', 'title', 'fields', 'location'];
        foreach ($required_keys as $key) {
            if (!isset($data[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get field group data from JSON file.
     *
     * @param string $file_path Path to JSON file
     * @return array|null Field group data or null if invalid
     */
    public static function get_field_group_from_json(string $file_path): ?array {
        if (!self::validate_acf_json_file($file_path)) {
            return null;
        }

        $content = file_get_contents($file_path);
        return json_decode($content, true);
    }

    /**
     * Check if field group needs sync (JSON is newer than DB).
     *
     * @param array $json_data Field group data from JSON
     * @return bool True if sync needed, false otherwise
     */
    public static function field_group_needs_sync(array $json_data): bool {
        if (!isset($json_data['key'])) {
            return false;
        }

        $existing_group = acf_get_field_group($json_data['key']);

        // If group doesn't exist in DB, it needs sync
        if (!$existing_group) {
            return true;
        }

        // Compare modification timestamps
        $json_modified = isset($json_data['modified']) ? $json_data['modified'] : 0;
        $db_modified = isset($existing_group['modified']) ? $existing_group['modified'] : 0;

        return $json_modified > $db_modified;
    }

    /**
     * Register ACF JSON save/load points for the plugin.
     *
     * This ensures ACF knows where to save and load field groups for this plugin.
     */
    public static function register_acf_json_save_point(): void {
        if (!function_exists('acf_add_options_page')) {
            return;
        }

        // Add save point for field groups
        add_filter('acf/settings/save_json', function($path) {
            return QPM_PLUGIN_DIR . 'acf-json';
        });

        // Add load point for field groups
        add_filter('acf/settings/load_json', function($paths) {
            $paths[] = QPM_PLUGIN_DIR . 'acf-json';
            return $paths;
        });
    }

    /**
     * Get activation status summary.
     *
     * @return array Status information array
     */
    public static function get_activation_status(): array {
        $status = [
            'version' => get_option('qpm_version', 'unknown'),
            'activated_at' => get_option('qpm_activated_at', 0),
            'acf_sync_count' => get_option('qpm_acf_sync_count', 0),
            'acf_sync_timestamp' => get_option('qpm_acf_sync_timestamp', 0),
            'has_errors' => false,
            'errors' => [],
        ];

        // Check for activation errors
        $errors = Activator::get_activation_errors();
        if (!empty($errors)) {
            $status['has_errors'] = true;
            $status['errors'] = $errors;
        }

        return $status;
    }

    /**
     * Verify plugin requirements are met.
     *
     * @return array Array with 'valid' boolean and 'messages' array
     */
    public static function verify_requirements(): array {
        $result = [
            'valid' => true,
            'messages' => [],
        ];

        // Check PHP version
        if (version_compare(PHP_VERSION, QPM_MIN_PHP_VERSION, '<')) {
            $result['valid'] = false;
            $result['messages'][] = sprintf(
                'PHP %s or higher is required. Current version: %s',
                QPM_MIN_PHP_VERSION,
                PHP_VERSION
            );
        }

        // Check WordPress version
        global $wp_version;
        if (version_compare($wp_version, QPM_MIN_WP_VERSION, '<')) {
            $result['valid'] = false;
            $result['messages'][] = sprintf(
                'WordPress %s or higher is required. Current version: %s',
                QPM_MIN_WP_VERSION,
                $wp_version
            );
        }

        // Check ACF Pro
        if (!function_exists('acf_add_local_field_group')) {
            $result['valid'] = false;
            $result['messages'][] = 'Advanced Custom Fields Pro is required';
        }

        // Check file permissions
        if (!is_writable(WP_CONTENT_DIR)) {
            $result['messages'][] = 'Warning: WP Content directory is not writable';
        }

        return $result;
    }

    /**
     * Provide the mapping of legacy CPT slugs to the unified `quad_` naming.
     *
     * @return array<string,string>
     */
    public static function get_legacy_post_type_migrations(): array {
        return [
            'bom_template' => 'quad_bom_template',
            'bom_custom' => 'quad_order_bom',
            'required-sku' => 'quad_required_sku',
            'purchase-order' => 'quad_purchase_order',
            'po-candidate' => 'quad_po_candidate',
            'po-generation-list' => 'quad_po_generation',
            'vendor-list' => 'quad_vendor',
        ];
    }

    /**
     * Migrate stored posts from legacy post type slugs to their replacements.
     *
     * @param array<string,string> $migrations Mapping of legacy slug => current slug
     */
    public static function migrate_post_types(array $migrations): void {
        global $wpdb;

        if (!isset($wpdb->posts) || empty($migrations)) {
            return;
        }

        foreach ($migrations as $legacy_slug => $current_slug) {
            $existing = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s",
                    $legacy_slug
                )
            );

            if ($existing === 0) {
                continue;
            }

            $updated = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$wpdb->posts} SET post_type = %s WHERE post_type = %s",
                    $current_slug,
                    $legacy_slug
                )
            );

            if ($updated === false) {
                self::log_activation_step(
                    'cpt_migration_' . $legacy_slug,
                    false,
                    sprintf('Failed to migrate legacy slug %s to %s', $legacy_slug, $current_slug)
                );
                continue;
            }

            self::log_activation_step(
                'cpt_migration_' . $legacy_slug,
                true,
                sprintf('Migrated %d posts to %s', $updated, $current_slug)
            );
        }
    }

    /**
     * Perform cleanup after successful activation.
     */
    public static function post_activation_cleanup(): void {
        // Clear any temporary options
        delete_transient('qpm_activation_in_progress');

        // Clear opcode cache if available
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }

        // Clear any WordPress object cache
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }

    /**
     * Set activation flag to prevent conflicts.
     */
    public static function set_activation_flag(): void {
        set_transient('qpm_activation_in_progress', true, 300); // 5 minutes
    }

    /**
     * Check if activation is in progress.
     *
     * @return bool True if activation is in progress
     */
    public static function is_activation_in_progress(): bool {
        return (bool) get_transient('qpm_activation_in_progress');
    }

    /**
     * Log activation step for debugging.
     *
     * @param string $step Step name
     * @param bool $success Whether step was successful
     * @param string $message Optional message
     */
    public static function log_activation_step(string $step, bool $success, string $message = ''): void {
        if (!function_exists('error_log')) {
            return;
        }

        $status = $success ? 'SUCCESS' : 'FAILED';
        $log_message = "QPM Activation - {$step}: {$status}";

        if (!empty($message)) {
            $log_message .= " - {$message}";
        }

        error_log($log_message);
    }
}
