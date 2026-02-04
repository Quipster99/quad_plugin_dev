<?php
/**
 * Activation notices for admin interface.
 *
 * @package QuadicaPurchasingManagement
 * @since 1.0.0
 */

namespace QuadicaPurchasingManagement\Admin;

use QuadicaPurchasingManagement\Core\Activator;
use QuadicaPurchasingManagement\Core\ActivationHelper;

/**
 * Handles admin notices for plugin activation status.
 */
class ActivationNotices {
    /**
     * Initialize admin notices.
     */
    public function __construct() {
        add_action('admin_notices', [$this, 'display_activation_notices']);
        add_action('wp_ajax_qpm_dismiss_activation_notice', [$this, 'dismiss_activation_notice']);
    }

    /**
     * Display activation notices in WordPress admin.
     */
    public function display_activation_notices(): void {
        // Only show on plugin-related pages
        if (!$this->should_show_notices()) {
            return;
        }

        // Check for activation errors
        $this->display_activation_errors();

        // Show activation success notice (dismissible)
        $this->display_activation_success();

        // Show ACF sync results
        $this->display_acf_sync_results();
    }

    /**
     * Check if notices should be displayed on current screen.
     */
    private function should_show_notices(): bool {
        $screen = get_current_screen();

        if (!$screen) {
            return false;
        }

        // Show on plugins page, dashboard, and plugin-specific pages
        $allowed_screens = [
            'plugins',
            'dashboard',
            'quad_organization',
            'edit-quad_organization',
            'quad_bom_template',
            'edit-quad_bom_template',
            'quad_order_bom',
            'edit-quad_order_bom',
            'quad_purchase_order',
            'edit-quad_purchase_order',
            'quad_required_sku',
            'edit-quad_required_sku',
            'quad_po_candidate',
            'edit-quad_po_candidate',
            'quad_po_generation',
            'edit-quad_po_generation',
            'quad_vendor',
            'edit-quad_vendor',
        ];

        return in_array($screen->id, $allowed_screens) ||
               strpos($screen->id, 'quad_') === 0 ||
               strpos($screen->id, 'qpm_') === 0;
    }

    /**
     * Display activation error notices.
     */
    private function display_activation_errors(): void {
        $errors = Activator::get_activation_errors();

        if (empty($errors)) {
            return;
        }

        echo '<div class="notice notice-error">';
        echo '<h3>' . esc_html__('Quadica Purchasing Management - Activation Issues', 'quadica-purchasing') . '</h3>';
        echo '<p>' . esc_html__('The following issues occurred during plugin activation:', 'quadica-purchasing') . '</p>';
        echo '<ul>';

        foreach ($errors as $error) {
            echo '<li>' . esc_html($error) . '</li>';
        }

        echo '</ul>';
        echo '<p>';
        echo '<a href="' . esc_url(admin_url('plugins.php')) . '" class="button">';
        echo esc_html__('Check Plugin Status', 'quadica-purchasing');
        echo '</a> ';
        echo '<a href="#" class="button button-secondary" onclick="qpmClearActivationErrors()">';
        echo esc_html__('Dismiss Errors', 'quadica-purchasing');
        echo '</a>';
        echo '</p>';
        echo '</div>';

        // Add JavaScript for error dismissal
        $this->add_error_dismissal_script();
    }

    /**
     * Display activation success notice.
     */
    private function display_activation_success(): void {
        // Check if we should show success notice
        $show_success = get_transient('qpm_show_activation_success');

        if (!$show_success) {
            return;
        }

        $activation_data = get_option('qpm_last_activation', []);
        $version = $activation_data['version'] ?? QPM_VERSION;

        echo '<div class="notice notice-success is-dismissible" data-notice="qpm-activation-success">';
        echo '<h3>' . esc_html__('Quadica Purchasing Management Activated', 'quadica-purchasing') . '</h3>';
        echo '<p>' . sprintf(
            esc_html__('Plugin version %s has been successfully activated with all required features.', 'quadica-purchasing'),
            esc_html($version)
        ) . '</p>';

        // Show sync results if available
        $sync_results = get_option('qpm_acf_sync_results');
        if ($sync_results && $sync_results['synced'] > 0) {
            echo '<p>' . sprintf(
                esc_html__('✓ Synchronized %d ACF field groups from JSON files', 'quadica-purchasing'),
                absint($sync_results['synced'])
            ) . '</p>';
        }

        $cpt_count = get_option('qpm_cpt_registration_count', 0);
        if ($cpt_count > 0) {
            echo '<p>' . sprintf(
                esc_html__('✓ Registered custom post types for %d modules', 'quadica-purchasing'),
                absint($cpt_count)
            ) . '</p>';
        }

        echo '</div>';

        // Clear the transient after showing
        delete_transient('qpm_show_activation_success');
    }

    /**
     * Display ACF sync results.
     */
    private function display_acf_sync_results(): void {
        $sync_results = get_option('qpm_acf_sync_results');

        if (!$sync_results || $sync_results['errors'] === 0) {
            return;
        }

        echo '<div class="notice notice-warning">';
        echo '<h3>' . esc_html__('ACF Field Group Sync Issues', 'quadica-purchasing') . '</h3>';
        echo '<p>' . sprintf(
            esc_html__('Some issues occurred while syncing ACF field groups: %d errors out of %d files processed.', 'quadica-purchasing'),
            absint($sync_results['errors']),
            absint($sync_results['total_files'])
        ) . '</p>';
        echo '<p><em>' . esc_html__('Check error logs for detailed information.', 'quadica-purchasing') . '</em></p>';
        echo '</div>';
    }

    /**
     * AJAX handler for dismissing activation notices.
     */
    public function dismiss_activation_notice(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $nonce = isset($_POST['nonce']) ? wp_unslash($_POST['nonce']) : '';

        if (!is_string($nonce) || !wp_verify_nonce($nonce, 'qpm_dismiss_notice')) {
            wp_send_json_error([
                'message' => __('Invalid request nonce.', 'quadica-purchasing'),
            ], 403);
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([
                'message' => __('You do not have permission to perform this action.', 'quadica-purchasing'),
            ], 403);
        }

        // Clear activation errors
        Activator::clear_activation_errors();

        wp_send_json_success([
            'message' => __('Activation notices dismissed.', 'quadica-purchasing'),
        ]);
    }

    /**
     * Add JavaScript for error dismissal functionality.
     */
    private function add_error_dismissal_script(): void {
        static $script_added = false;

        if ($script_added) {
            return;
        }

        $script_added = true;

        ?>
        <script type="text/javascript">
        function qpmClearActivationErrors() {
            if (!confirm('<?php echo esc_js(__('Are you sure you want to dismiss these activation errors?', 'quadica-purchasing')); ?>')) {
                return;
            }

            var data = {
                action: 'qpm_dismiss_activation_notice',
                nonce: '<?php echo wp_create_nonce('qpm_dismiss_notice'); ?>'
            };

            jQuery.post(ajaxurl, data, function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('<?php echo esc_js(__('Error dismissing notices. Please try again.', 'quadica-purchasing')); ?>');
                }
            });
        }

        // Handle dismissible notices
        jQuery(document).ready(function($) {
            $(document).on('click', '.notice-dismiss', function() {
                var notice = $(this).closest('.notice');
                var noticeType = notice.data('notice');

                if (noticeType === 'qpm-activation-success') {
                    // Clear success notice transient
                    $.post(ajaxurl, {
                        action: 'qpm_dismiss_activation_notice',
                        nonce: '<?php echo wp_create_nonce('qpm_dismiss_notice'); ?>'
                    });
                }
            });
        });
        </script>
        <?php
    }

    /**
     * Set activation success notice to be shown.
     */
    public static function set_activation_success_notice(): void {
        set_transient('qpm_show_activation_success', true, 3600); // Show for 1 hour
    }

    /**
     * Get activation status for display.
     */
    public static function get_activation_status_summary(): array {
        $status = ActivationHelper::get_activation_status();

        // Add formatted timestamps
        if ($status['activated_at']) {
            $status['activated_at_formatted'] = date_i18n(
                get_option('date_format') . ' ' . get_option('time_format'),
                $status['activated_at']
            );
        }

        if ($status['acf_sync_timestamp']) {
            $status['acf_sync_formatted'] = date_i18n(
                get_option('date_format') . ' ' . get_option('time_format'),
                $status['acf_sync_timestamp']
            );
        }

        return $status;
    }
}
