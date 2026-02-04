<?php
/**
 * Plugin Name: Quadica Purchasing Management
 * Plugin URI: https://quadica.dev/plugins/quadica-purchasing-management
 * Description: Admin-only purchasing management scaffold for Quadica Star LEDs.
 * Version: 1.0.0
 * Author: Quadica Developments Inc.
 * Author URI: https://quadica.dev
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * WC requires at least: 7.0
 * WC tested up to: 9.9.4
 *
 * @package QuadicaPurchasingManagement
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('QPM_VERSION', '1.0.0');
define('QPM_PLUGIN_FILE', __FILE__);
define('QPM_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('QPM_PLUGIN_URL', plugin_dir_url(__FILE__));
define('QPM_PLUGIN_BASENAME', plugin_basename(__FILE__));

// Minimum required versions
define('QPM_MIN_PHP_VERSION', '8.0');
define('QPM_MIN_WP_VERSION', '6.0');

/**
 * Check minimum requirements
 *
 * @return bool True if requirements are met
 */
function qpm_check_requirements() {
    $errors = [];

    // Check PHP version
    if (version_compare(PHP_VERSION, QPM_MIN_PHP_VERSION, '<')) {
        $errors[] = sprintf(
            __('Quadica Purchasing Management requires PHP %s or higher. You are running PHP %s.', 'quadica-purchasing'),
            QPM_MIN_PHP_VERSION,
            PHP_VERSION
        );
    }

    // Check WordPress version
    global $wp_version;
    if (version_compare($wp_version, QPM_MIN_WP_VERSION, '<')) {
        $errors[] = sprintf(
            __('Quadica Purchasing Management requires WordPress %s or higher. You are running WordPress %s.', 'quadica-purchasing'),
            QPM_MIN_WP_VERSION,
            $wp_version
        );
    }

    // Check WooCommerce dependency
    if (!class_exists('WooCommerce')) {
        $errors[] = __('Quadica Purchasing Management requires WooCommerce to be installed and active. The plugin uses the manage_woocommerce capability for access control.', 'quadica-purchasing');
    }

    // Display errors if any
    if (!empty($errors)) {
        add_action('admin_notices', function() use ($errors) {
            foreach ($errors as $error) {
                echo '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
            }
        });
        return false;
    }

    return true;
}

/**
 * Initialize the plugin
 */
function qpm_init() {
    if (!qpm_check_requirements()) {
        return;
    }

    require_once QPM_PLUGIN_DIR . 'includes/autoloader.php';

    // Register ACF JSON save/load points early
    \QuadicaPurchasingManagement\Core\ActivationHelper::register_acf_json_save_point();

    // Initialize plugin in ALL contexts (admin, frontend, WP-CLI)
    // BOM automation hooks MUST register outside admin context to handle order status changes
    // triggered by WP-CLI, REST API, frontend actions, and background processes
    \QuadicaPurchasingManagement\Core\Plugin::get_instance()->init();
}
add_action('plugins_loaded', 'qpm_init', 5);

/**
 * Plugin activation hook
 */
function qpm_activate() {
    // Check requirements
    if (!qpm_check_requirements()) {
        deactivate_plugins(QPM_PLUGIN_BASENAME);
        wp_die(
            __('Plugin cannot be activated. Please check the requirements.', 'quadica-purchasing'),
            __('Plugin Activation Error', 'quadica-purchasing'),
            ['back_link' => true]
        );
    }

    // Load the autoloader
    require_once QPM_PLUGIN_DIR . 'includes/autoloader.php';

    if (is_admin()) {
        \QuadicaPurchasingManagement\Core\Activator::activate();

        // Set success notice to be shown after activation
        \QuadicaPurchasingManagement\Admin\ActivationNotices::set_activation_success_notice();
    }
}
register_activation_hook(__FILE__, 'qpm_activate');

/**
 * Plugin deactivation hook
 */
function qpm_deactivate() {
    if (is_admin()) {
        require_once QPM_PLUGIN_DIR . 'includes/autoloader.php';
        \QuadicaPurchasingManagement\Core\Deactivator::deactivate();
    }
}
register_deactivation_hook(__FILE__, 'qpm_deactivate');

/**
 * Plugin uninstall hook
 */
function qpm_uninstall() {
    require_once QPM_PLUGIN_DIR . 'includes/autoloader.php';
    \QuadicaPurchasingManagement\Core\Uninstaller::uninstall();
}
register_uninstall_hook(__FILE__, 'qpm_uninstall');
