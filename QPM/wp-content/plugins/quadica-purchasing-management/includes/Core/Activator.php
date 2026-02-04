<?php
/**
 * Plugin activation handler.
 *
 * @package QuadicaPurchasingManagement
 * @since 1.0.0
 */

namespace QuadicaPurchasingManagement\Core;

use QuadicaPurchasingManagement\Modules\ModuleManager;
use QuadicaPurchasingManagement\Services\DatabaseService;

/**
 * Handles plugin activation with proper CPT and ACF synchronization.
 */
class Activator {
    /**
     * Main activation handler.
     *
     * Ensures proper initialization of CPTs, ACF field groups, and WordPress settings.
     */
    public static function activate(): void {
        // Verify we're in admin context for safety
        if (!is_admin()) {
            return;
        }

        // Set activation flag to prevent conflicts
        ActivationHelper::set_activation_flag();

        try {
            // Check required dependencies
            if (!self::check_dependencies()) {
                return;
            }

            ActivationHelper::log_activation_step('dependency_check', true);

            // Set plugin version and activation timestamp
            self::set_activation_options();
            ActivationHelper::log_activation_step('set_options', true);

            // Ensure ACF JSON directory is ready
            if (!ActivationHelper::ensure_acf_json_directory()) {
                ActivationHelper::log_activation_step('acf_directory', false, 'Could not create or access ACF JSON directory');
            } else {
                ActivationHelper::log_activation_step('acf_directory', true);
            }

            // Initialize and register all CPTs
            self::register_custom_post_types();
            ActivationHelper::migrate_post_types(ActivationHelper::get_legacy_post_type_migrations());
            self::verify_custom_tables();

            // Sync ACF field groups from JSON files
            self::sync_acf_field_groups();

            // Flush rewrite rules to ensure CPTs work properly
            self::flush_rewrite_rules();

            // Set initial plugin options
            self::set_initial_options();
            ActivationHelper::log_activation_step('initial_options', true);

            // Log successful activation
            self::log_activation();

            // Perform post-activation cleanup
            ActivationHelper::post_activation_cleanup();

        } catch (\Throwable $e) {
            // Log critical activation error
            ActivationHelper::log_activation_step('critical_error', false, $e->getMessage());
            add_option('qpm_critical_activation_error', $e->getMessage());
        }
    }

    /**
     * Check that required dependencies are available.
     */
    private static function check_dependencies(): bool {
        // Check if WooCommerce is active
        if (!class_exists('WooCommerce')) {
            add_option('qpm_activation_error', __('WooCommerce is required for this plugin to function properly. The plugin uses the manage_woocommerce capability for access control.', 'quadica-purchasing'));
            return false;
        }

        // Check if ACF Pro is active
        if (!function_exists('acf_add_local_field_group')) {
            add_option('qpm_activation_error', __('Advanced Custom Fields Pro is required for this plugin to function properly.', 'quadica-purchasing'));
            return false;
        }

        return true;
    }

    /**
     * Set basic activation options.
     */
    private static function set_activation_options(): void {
        update_option('qpm_version', QPM_VERSION);
        update_option('qpm_activated_at', current_time('timestamp'));
        delete_option('qpm_deactivated_at');
        delete_option('qpm_activation_error');
    }

    /**
     * Register all custom post types during activation.
     *
     * This ensures CPTs are available immediately after activation.
     */
    private static function register_custom_post_types(): void {
        try {
            // Initialize module manager to register all CPTs
            $module_manager = new ModuleManager();
            $modules = $module_manager->get_modules();

            $cpt_count = 0;

            // Register post types for each module
            foreach ($modules as $module) {
                if (method_exists($module, 'register_post_types')) {
                    $module->register_post_types();
                    $cpt_count++;
                    ActivationHelper::log_activation_step(
                        'cpt_module_' . $module->get_id(),
                        true,
                        'Registered CPTs for ' . $module->get_name()
                    );
                }
            }

            // Store CPT registration results
            update_option('qpm_cpt_registration_count', $cpt_count);
            ActivationHelper::log_activation_step('cpt_registration', true, "Registered {$cpt_count} module CPTs");

        } catch (\Throwable $e) {
            // Log error but don't prevent activation
            ActivationHelper::log_activation_step('cpt_registration', false, $e->getMessage());
            add_option('qpm_cpt_registration_error', $e->getMessage());
        }
    }

    /**
     * Verify custom database tables required by the plugin.
     */
    private static function verify_custom_tables(): void {
        try {
            $database = new DatabaseService();
            $status = $database->verify_purchasing_log_table();

            if (!$status['exists']) {
                ActivationHelper::log_activation_step(
                    'db_quad_purchasing_log',
                    false,
                    sprintf('Missing table: %s', $status['table'])
                );
                return;
            }

            $message = $status['has_primary_key']
                ? sprintf('Table %s available with primary key.', $status['table'])
                : sprintf('Table %s available but missing primary key.', $status['table']);

            ActivationHelper::log_activation_step(
                'db_quad_purchasing_log',
                $status['has_primary_key'],
                $message
            );
        } catch (\Throwable $exception) {
            ActivationHelper::log_activation_step(
                'db_quad_purchasing_log',
                false,
                $exception->getMessage()
            );
        }
    }


    /**
     * Migrate legacy post type slugs to the unified naming convention.
     */
    /**
     * Synchronize ACF field groups from JSON files.
     *
     * Forces ACF to load and sync all field groups from the acf-json directory.
     */
    private static function sync_acf_field_groups(): void {
        if (!function_exists('acf_get_local_field_groups')) {
            ActivationHelper::log_activation_step('acf_sync', false, 'ACF functions not available');
            return;
        }

        try {
            // Get ACF JSON files using helper
            $json_files = ActivationHelper::get_acf_json_files();

            if (empty($json_files)) {
                ActivationHelper::log_activation_step('acf_sync', true, 'No ACF JSON files found');
                return;
            }

            $synced_count = 0;
            $skipped_count = 0;
            $error_count = 0;

            foreach ($json_files as $file) {
                $field_group_data = ActivationHelper::get_field_group_from_json($file);

                if (!$field_group_data) {
                    $error_count++;
                    ActivationHelper::log_activation_step(
                        'acf_file_' . basename($file),
                        false,
                        'Invalid JSON format'
                    );
                    continue;
                }

                $field_group_key = $field_group_data['key'];
                $filename = basename($file);

                // Check if sync is needed using helper
                if (ActivationHelper::field_group_needs_sync($field_group_data)) {
                    // Import/update the field group
                    acf_import_field_group($field_group_data);
                    $synced_count++;
                    ActivationHelper::log_activation_step(
                        'acf_sync_' . $field_group_key,
                        true,
                        "Synced {$filename}"
                    );
                } else {
                    $skipped_count++;
                    ActivationHelper::log_activation_step(
                        'acf_skip_' . $field_group_key,
                        true,
                        "Skipped {$filename} (up to date)"
                    );
                }
            }

            // Store sync results
            $sync_results = [
                'synced' => $synced_count,
                'skipped' => $skipped_count,
                'errors' => $error_count,
                'total_files' => count($json_files),
            ];

            update_option('qpm_acf_sync_results', $sync_results);
            update_option('qpm_acf_sync_count', $synced_count);
            update_option('qpm_acf_sync_timestamp', current_time('timestamp'));

            ActivationHelper::log_activation_step(
                'acf_sync',
                true,
                "Processed {$sync_results['total_files']} files: {$synced_count} synced, {$skipped_count} skipped, {$error_count} errors"
            );

        } catch (\Throwable $e) {
            ActivationHelper::log_activation_step('acf_sync', false, $e->getMessage());
            add_option('qpm_acf_sync_error', $e->getMessage());
        }
    }

    /**
     * Flush WordPress rewrite rules.
     *
     * Ensures custom post types have proper permalinks immediately after activation.
     */
    private static function flush_rewrite_rules(): void {
        try {
            // Flush rewrite rules to ensure CPT permalinks work
            flush_rewrite_rules();

            ActivationHelper::log_activation_step('flush_rewrite_rules', true);

        } catch (\Throwable $e) {
            ActivationHelper::log_activation_step('flush_rewrite_rules', false, $e->getMessage());
        }
    }

    /**
     * Set initial plugin options and defaults.
     */
    private static function set_initial_options(): void {
        // Set default options if they don't exist
        $default_options = [
            'qpm_debug_mode' => false,
            'qpm_auto_sync_acf' => true,
            'qpm_log_level' => 'error',
        ];

        foreach ($default_options as $option_name => $default_value) {
            if (get_option($option_name) === false) {
                add_option($option_name, $default_value);
            }
        }
    }

    /**
     * Log successful activation for debugging purposes.
     */
    private static function log_activation(): void {
        $activation_data = [
            'version' => QPM_VERSION,
            'timestamp' => current_time('Y-m-d H:i:s'),
            'wp_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'acf_version' => defined('ACF_VERSION') ? ACF_VERSION : 'unknown',
        ];

        update_option('qpm_last_activation', $activation_data);

        if (function_exists('error_log')) {
            error_log('QPM: Plugin activated successfully - Version ' . QPM_VERSION);
        }
    }

    /**
     * Get activation errors if any occurred.
     *
     * @return array Array of error messages
     */
    public static function get_activation_errors(): array {
        $errors = [];

        if ($error = get_option('qpm_activation_error')) {
            $errors[] = $error;
        }

        if ($error = get_option('qpm_cpt_registration_error')) {
            $errors[] = 'CPT Registration: ' . $error;
        }

        if ($error = get_option('qpm_acf_sync_error')) {
            $errors[] = 'ACF Sync: ' . $error;
        }

        if ($error = get_option('qpm_critical_activation_error')) {
            $errors[] = 'Critical Error: ' . $error;
        }

        return $errors;
    }

    /**
     * Clear activation error flags.
     */
    public static function clear_activation_errors(): void {
        delete_option('qpm_activation_error');
        delete_option('qpm_cpt_registration_error');
        delete_option('qpm_acf_sync_error');
        delete_option('qpm_critical_activation_error');
    }
}
