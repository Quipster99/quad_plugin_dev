<?php
/**
 * Minimal admin manager for the scaffold.
 *
 * @package QuadicaPurchasingManagement
 * @since 1.0.0
 */

namespace QuadicaPurchasingManagement\Admin;

use QuadicaPurchasingManagement\Modules\ModuleManager;
use QuadicaPurchasingManagement\Interfaces\ModuleInterface;
use QuadicaPurchasingManagement\Admin\ActivationNotices;
use QuadicaPurchasingManagement\Admin\MenuBadgeService;
use QuadicaPurchasingManagement\Admin\BadgeCountCache;
use QuadicaPurchasingManagement\Services\LoggingService;
use QuadicaPurchasingManagement\Core\Plugin;

/**
 * Handles basic admin page registration.
 */
class AdminManager {
    private ActivationNotices $activation_notices;
    private ?MenuBadgeService $menu_badge_service = null;

    public function __construct(private ModuleManager $module_manager) {
        $this->activation_notices = new ActivationNotices();
        $this->initialize_menu_badges();
    }

    /**
     * Initialize menu badge service.
     */
    private function initialize_menu_badges(): void {
        $plugin = Plugin::get_instance();
        $logger = $plugin->get_service('logging');

        if (!$logger instanceof LoggingService) {
            $logger = null;
        }

        $cache = new BadgeCountCache();
        $this->menu_badge_service = new MenuBadgeService($cache, $logger);
        $this->menu_badge_service->register_hooks();
    }

    /**
     * Get menu badge service instance.
     *
     * @return MenuBadgeService|null
     */
    public function get_menu_badge_service(): ?MenuBadgeService {
        return $this->menu_badge_service;
    }

    /**
     * Hook admin actions.
     */
    public function init(): void {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('acf/init', [$this, 'register_acf_options_pages']);

        // AJAX handlers
        add_action('wp_ajax_qpm_test_vendor_connection', [$this, 'ajax_test_vendor_connection']);
        add_action('wp_ajax_qpm_test_slack_notification', [$this, 'ajax_test_slack_notification']);
        add_action('wp_ajax_qpm_test_sevalla_pdf_connection', [$this, 'ajax_test_sevalla_pdf_connection']);
    }

    /**
     * Register organized menu structure with specific hierarchy.
     */
    public function register_menu(): void {
        add_menu_page(
            __('Purchasing Management', 'quadica-purchasing'),
            __('Purchasing Mgmt', 'quadica-purchasing'),
            'manage_woocommerce',
            'edit.php?post_type=quad_bom_template',
            '',
            'dashicons-clipboard',
            30
        );

        add_submenu_page(
            'edit.php?post_type=quad_bom_template',
            __('BOMs', 'quadica-purchasing'),
            __('BOMs', 'quadica-purchasing'),
            'manage_woocommerce',
            'edit.php?post_type=quad_bom_template',
            ''
        );

        add_submenu_page(
            'edit.php?post_type=quad_bom_template',
            __('Order BOMs', 'quadica-purchasing'),
            __('Order BOMs', 'quadica-purchasing'),
            'manage_woocommerce',
            'edit.php?post_type=quad_order_bom',
            ''
        );

        // 3. Purchase Orders with multiple subcategories
        add_submenu_page(
            'edit.php?post_type=quad_bom_template',
            __('Purchase Orders', 'quadica-purchasing'),
            __('Purchase Orders', 'quadica-purchasing'),
            'manage_woocommerce',
            'edit.php?post_type=quad_purchase_order',
            ''
        );

        // Only show Required SKUs menu if enabled in settings (default: hidden)
        if (get_option('qpm_show_required_skus_menu', false)) {
            add_submenu_page(
                'edit.php?post_type=quad_bom_template',
                __('Required SKUs', 'quadica-purchasing'),
                __('Required SKUs', 'quadica-purchasing'),
                'manage_woocommerce',
                'edit.php?post_type=quad_required_sku',
                ''
            );
        }

        add_submenu_page(
            'edit.php?post_type=quad_bom_template',
            __('PO Candidates', 'quadica-purchasing'),
            __('PO Candidates', 'quadica-purchasing'),
            'manage_woocommerce',
            'edit.php?post_type=quad_po_candidate',
            ''
        );

        add_submenu_page(
            'edit.php?post_type=quad_bom_template',
            __('Vendors List', 'quadica-purchasing'),
            __('Vendors List', 'quadica-purchasing'),
            'manage_woocommerce',
            'edit.php?post_type=quad_vendor',
            ''
        );

        add_submenu_page(
            'edit.php?post_type=quad_bom_template',
            __('Vendor SKU Mappings', 'quadica-purchasing'),
            __('Vendor SKU Mappings', 'quadica-purchasing'),
            'manage_woocommerce',
            'edit.php?post_type=quad_vendor_sku',
            ''
        );

        // 4. Organizations
        add_submenu_page(
            'edit.php?post_type=quad_bom_template',
            __('Organizations', 'quadica-purchasing'),
            __('Organizations', 'quadica-purchasing'),
            'manage_woocommerce',
            'edit.php?post_type=quad_organization',
            ''
        );

        // 5. Settings (at bottom)
        add_submenu_page(
            'edit.php?post_type=quad_bom_template',
            __('Settings', 'quadica-purchasing'),
            __('Settings', 'quadica-purchasing'),
            'manage_woocommerce',
            'qpm-settings',
            [$this, 'render_settings']
        );
    }

    /**
     * Render the scaffold settings page template.
     */
    public function render_settings(): void {
        $template = QPM_PLUGIN_DIR . 'admin/pages/settings.php';
        $modules = $this->module_manager->get_modules();

        if (file_exists($template)) {
            include $template;
            return;
        }

        echo '<div class="wrap"><h1>' . esc_html__('Purchasing Management Settings', 'quadica-purchasing') . '</h1>';
        echo '<p>' . esc_html__('Configuration scaffolding is not yet available.', 'quadica-purchasing') . '</p></div>';
    }

    /**
     * Enqueue admin assets when viewing plugin screens.
     */
    public function enqueue_assets(string $hook_suffix): void {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $post_type = isset($_GET['post_type']) ? sanitize_key(wp_unslash($_GET['post_type'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        $allowed_pages = ['qpm-settings'];
        $allowed_post_types = ['quad_purchase_order', 'quad_po_candidate', 'quad_bom_template', 'quad_order_bom', 'quad_vendor_sku'];

        // Check if we're on an allowed page or an allowed post type screen
        $is_allowed_page = in_array($page, $allowed_pages, true);
        $is_allowed_post_type = in_array($post_type, $allowed_post_types, true);
        $is_post_edit_screen = in_array($hook_suffix, ['post.php', 'post-new.php'], true);

        if (!$is_allowed_page && !$is_allowed_post_type && !$is_post_edit_screen) {
            return;
        }

        // If on post edit screen, check if it's one of our post types
        if ($is_post_edit_screen) {
            global $post;
            if (!$post || !in_array($post->post_type, $allowed_post_types, true)) {
                return;
            }
        }

        wp_enqueue_style(
            'qpm-admin',
            QPM_PLUGIN_URL . 'assets/css/admin/qpm-admin.css',
            [],
            QPM_VERSION
        );

        if ($page === 'qpm-settings') {
            wp_enqueue_style(
                'qpm-credential-settings',
                QPM_PLUGIN_URL . 'assets/css/admin/credential-settings.css',
                ['qpm-admin'],
                QPM_VERSION
            );
        }

        wp_enqueue_script(
            'qpm-admin',
            QPM_PLUGIN_URL . 'assets/js/admin/qpm-admin.js',
            ['jquery'],
            QPM_VERSION,
            true
        );

        wp_enqueue_script(
            'qpm-admin-ajax',
            QPM_PLUGIN_URL . 'assets/js/admin/qpm-ajax.js',
            ['qpm-admin'],
            QPM_VERSION,
            true
        );

        if ($page === 'qpm-settings') {
            wp_enqueue_script(
                'qpm-credential-settings',
                QPM_PLUGIN_URL . 'assets/js/admin/credential-settings.js',
                ['jquery', 'qpm-admin-ajax'],
                QPM_VERSION,
                true
            );
        }

        wp_localize_script(
            'qpm-admin-ajax',
            'qpmAjax',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('qpm_admin_action'),
                'retryLimit' => 3,
            ]
        );
    }

    /**
     * Register ACF options pages for module pages.
     */
    public function register_acf_options_pages(): void {
        if (!function_exists('acf_add_options_sub_page')) {
            return;
        }

        // No ACF options pages currently registered
        // Components module removed - see PRD v3.3
    }

    /**
     * AJAX handler to test vendor API connection.
     *
     * Expected POST parameters:
     * - vendor_id: The vendor to test (digikey, mouser, future)
     * - nonce: Security nonce
     *
     * Returns JSON response with success boolean and message string.
     */
    public function ajax_test_vendor_connection(): void {
        // Verify nonce
        check_ajax_referer('qpm_admin_action', 'nonce');

        // Capability check
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([
                'message' => __('You do not have permission to perform this action.', 'quadica-purchasing'),
            ]);
            return;
        }

        // Get and validate vendor ID
        $vendor_id = isset($_POST['vendor_id']) ? sanitize_text_field(wp_unslash($_POST['vendor_id'])) : '';

        $allowed_vendors = ['digikey', 'mouser', 'future'];
        if (!in_array($vendor_id, $allowed_vendors, true)) {
            wp_send_json_error([
                'message' => __('Invalid vendor ID.', 'quadica-purchasing'),
            ]);
            return;
        }

        // Get vendor client instance
        $vendor_client = $this->get_vendor_client($vendor_id);

        if (is_wp_error($vendor_client)) {
            wp_send_json_error([
                'message' => $vendor_client->get_error_message(),
            ]);
            return;
        }

        // Test the connection
        $result = $vendor_client->test_connection();

        if ($result['success']) {
            wp_send_json_success([
                'message' => $result['message'],
            ]);
        } else {
            wp_send_json_error([
                'message' => $result['message'],
            ]);
        }
    }

    /**
     * Get a vendor client instance for testing.
     *
     * @param string $vendor_id
     * @return \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorClientInterface|\WP_Error
     */
    private function get_vendor_client(string $vendor_id) {
        $credential_manager = new \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorCredentialManager();
        $rate_limiter = new \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorRateLimiter();

        switch ($vendor_id) {
            case 'digikey':
                return new \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\DigikeyVendorClient(
                    $credential_manager,
                    $rate_limiter
                );

            case 'mouser':
                return new \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\MouserVendorClient(
                    $credential_manager,
                    $rate_limiter
                );

            case 'future':
                return new \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\FutureVendorClient(
                    $credential_manager,
                    $rate_limiter
                );

            default:
                return new \WP_Error(
                    'invalid_vendor',
                    sprintf(__('Invalid vendor ID: %s', 'quadica-purchasing'), $vendor_id)
                );
        }
    }

    /**
     * AJAX handler to test Slack notification.
     *
     * Sends a test message to verify webhook configuration.
     *
     * Returns JSON response with success boolean and message string.
     */
    public function ajax_test_slack_notification(): void {
        // Verify nonce
        check_ajax_referer('qpm_admin_action', 'nonce');

        // Capability check
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([
                'message' => __('You do not have permission to perform this action.', 'quadica-purchasing'),
            ]);
            return;
        }

        // Check if helper function exists
        if (!function_exists('quadica_send_slack_notification')) {
            wp_send_json_error([
                'message' => __('Slack helper snippet is not active. Please activate the "Slack Incoming Webhook Helper" code snippet.', 'quadica-purchasing'),
            ]);
            return;
        }

        // Check if webhook is configured
        if (!function_exists('quadica_get_slack_webhook_url') || empty(quadica_get_slack_webhook_url())) {
            wp_send_json_error([
                'message' => __('No Slack webhook URL configured.', 'quadica-purchasing'),
            ]);
            return;
        }

        // Send test notification
        $site_name = get_bloginfo('name');
        $current_user = wp_get_current_user();
        $test_message = sprintf(
            /* translators: 1: Site name, 2: Username */
            __('[Test] BOM notification test from %1$s by %2$s', 'quadica-purchasing'),
            $site_name,
            $current_user->display_name
        );

        $result = quadica_send_slack_notification(
            $test_message,
            [
                'blocks' => [
                    [
                        'type' => 'header',
                        'text' => [
                            'type' => 'plain_text',
                            'text' => __('QPM Test Notification', 'quadica-purchasing'),
                            'emoji' => true,
                        ],
                    ],
                    [
                        'type' => 'section',
                        'text' => [
                            'type' => 'mrkdwn',
                            'text' => sprintf(
                                /* translators: 1: Site name, 2: Username, 3: Date/time */
                                __("This is a test notification from *%1\$s*.\n\nTriggered by: %2\$s\nTime: %3\$s", 'quadica-purchasing'),
                                $site_name,
                                $current_user->display_name,
                                wp_date('Y-m-d H:i:s')
                            ),
                        ],
                    ],
                    [
                        'type' => 'context',
                        'elements' => [
                            [
                                'type' => 'mrkdwn',
                                'text' => __('If you received this message, your Slack integration is working correctly.', 'quadica-purchasing'),
                            ],
                        ],
                    ],
                ],
            ]
        );

        if ($result) {
            wp_send_json_success([
                'message' => __('Test notification sent successfully! Check your Slack channel.', 'quadica-purchasing'),
            ]);
        } else {
            wp_send_json_error([
                'message' => __('Failed to send test notification. Please check your webhook URL and try again.', 'quadica-purchasing'),
            ]);
        }
    }

    /**
     * AJAX handler to test Sevalla PDF service connection.
     *
     * Returns JSON response with success boolean and message string.
     */
    public function ajax_test_sevalla_pdf_connection(): void {
        // Verify nonce
        check_ajax_referer('qpm_admin_action', 'nonce');

        // Capability check
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([
                'message' => __('You do not have permission to perform this action.', 'quadica-purchasing'),
            ]);
            return;
        }

        // Get service instances
        $credential_manager = new \QuadicaPurchasingManagement\Services\Pdf\SevallaPdfCredentialManager();
        $pdf_service = new \QuadicaPurchasingManagement\Services\Pdf\SevallaPdfService($credential_manager);

        // Test the connection
        $result = $pdf_service->test_connection();

        if ($result['success']) {
            wp_send_json_success([
                'message' => $result['message'],
            ]);
        } else {
            wp_send_json_error([
                'message' => $result['message'],
            ]);
        }
    }

}
