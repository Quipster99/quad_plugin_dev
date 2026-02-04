<?php
/**
 * Admin settings page scaffold.
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH')) {
    exit;
}

use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorCredentialManager;
use QuadicaPurchasingManagement\Services\Pdf\SevallaPdfCredentialManager;
use QuadicaPurchasingManagement\Services\Pdf\SevallaPdfService;

// Get credential manager instances
$credential_manager = new VendorCredentialManager();
$sevalla_pdf_credential_manager = new SevallaPdfCredentialManager();
$sevalla_pdf_service = new SevallaPdfService($sevalla_pdf_credential_manager);

// Handle form submission
if (isset($_POST['qpm_save_credentials']) && check_admin_referer('qpm_save_credentials', 'qpm_credentials_nonce')) {
    if (!current_user_can(VendorCredentialManager::REQUIRED_CAPABILITY)) {
        wp_die(esc_html__('You do not have permission to access this page.', 'quadica-purchasing'));
    }

    // Process Digikey credentials
    $digikey_credentials = [
        'client_id' => sanitize_text_field(wp_unslash($_POST['digikey_client_id'] ?? '')),
        'client_secret' => sanitize_text_field(wp_unslash($_POST['digikey_client_secret'] ?? '')),
    ];
    $credential_manager->store_credentials('digikey', $digikey_credentials);

    // Process Mouser credentials
    $mouser_credentials = [
        'api_key' => sanitize_text_field(wp_unslash($_POST['mouser_api_key'] ?? '')),
    ];
    $credential_manager->store_credentials('mouser', $mouser_credentials);

    // Process Future Electronics credentials
    $future_credentials = [
        'api_key' => sanitize_text_field(wp_unslash($_POST['future_api_key'] ?? '')),
    ];
    $credential_manager->store_credentials('future', $future_credentials);

    // Process rate limiting settings
    // wp_unslash() removes slashes added by WordPress before sanitization
    $rate_limit_interval = absint(wp_unslash($_POST['qpm_rate_limit_interval'] ?? 5));
    $api_timeout = absint(wp_unslash($_POST['qpm_api_timeout'] ?? 15));

    // Validate ranges
    $rate_limit_interval = max(1, min(60, $rate_limit_interval)); // 1-60 seconds
    $api_timeout = max(5, min(60, $api_timeout)); // 5-60 seconds

    update_option('qpm_rate_limit_interval', $rate_limit_interval);
    update_option('qpm_api_timeout', $api_timeout);

    // Process Sevalla PDF service settings
    $sevalla_pdf_api_key = sanitize_text_field(wp_unslash($_POST['sevalla_pdf_api_key'] ?? ''));
    if (!empty($sevalla_pdf_api_key) && $sevalla_pdf_api_key !== '**********') {
        $sevalla_pdf_credential_manager->store_credentials(['api_key' => $sevalla_pdf_api_key]);
    }

    $sevalla_pdf_endpoint = esc_url_raw(wp_unslash($_POST['sevalla_pdf_endpoint'] ?? ''));
    $sevalla_pdf_timeout = absint(wp_unslash($_POST['sevalla_pdf_timeout'] ?? 30));
    $sevalla_pdf_enabled = isset($_POST['sevalla_pdf_enabled']) ? 1 : 0;

    // Validate timeout range
    $sevalla_pdf_timeout = max(5, min(60, $sevalla_pdf_timeout));

    $sevalla_pdf_service->update_settings([
        'endpoint' => $sevalla_pdf_endpoint,
        'timeout' => $sevalla_pdf_timeout,
        'enabled' => $sevalla_pdf_enabled,
    ]);

    // Process BOM notification email recipients
    // wp_unslash() removes slashes added by WordPress before sanitization
    $notification_recipients = sanitize_textarea_field(wp_unslash($_POST['qpm_bom_notification_recipients'] ?? ''));

    // Validate email addresses
    $validation_errors = [];
    if (!empty($notification_recipients)) {
        $raw_emails = preg_split('/[,\n\r]+/', $notification_recipients, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($raw_emails as $email) {
            $email = trim($email);
            if (!empty($email) && !is_email($email)) {
                $validation_errors[] = sprintf(__('Invalid email address: %s', 'quadica-purchasing'), esc_html($email));
            }
        }
    }

    // Process auto-template creation setting
    $auto_template_enabled = isset($_POST['qpm_auto_template_creation']) ? 1 : 0;

    // Process Slack webhook URL
    $slack_webhook_url = sanitize_text_field(wp_unslash($_POST['qpm_slack_webhook_url'] ?? ''));
    if (!empty($slack_webhook_url) && $slack_webhook_url !== '**********') {
        // Validate it's a Slack webhook URL
        if (strpos($slack_webhook_url, 'https://hooks.slack.com/services/') === 0) {
            if (function_exists('quadica_store_slack_webhook_url')) {
                quadica_store_slack_webhook_url($slack_webhook_url);
            }
        } else {
            $validation_errors[] = __('Invalid Slack webhook URL. Must start with https://hooks.slack.com/services/', 'quadica-purchasing');
        }
    }

    // Process notification channel settings
    $new_notification_channels = [];
    if (isset($_POST['qpm_notification_channel_email'])) {
        $new_notification_channels[] = 'email';
    }
    if (isset($_POST['qpm_notification_channel_slack'])) {
        $new_notification_channels[] = 'slack';
    }
    // Default to email if nothing selected
    if (empty($new_notification_channels)) {
        $new_notification_channels = ['email'];
    }

    // Process menu visibility settings
    $show_required_skus_menu = isset($_POST['qpm_show_required_skus_menu']) ? 1 : 0;

    // Process lead time calculation settings
    $lead_time_analysis_period = absint(wp_unslash($_POST['qpm_lead_time_analysis_period'] ?? 12));
    $lead_time_outlier_threshold = absint(wp_unslash($_POST['qpm_lead_time_outlier_threshold'] ?? 30));
    $lead_time_min_data_points = absint(wp_unslash($_POST['qpm_lead_time_min_data_points'] ?? 3));

    // Validate lead time settings ranges
    $lead_time_analysis_period = max(1, min(24, $lead_time_analysis_period)); // 1-24 months
    $lead_time_outlier_threshold = max(7, min(90, $lead_time_outlier_threshold)); // 7-90 days
    $lead_time_min_data_points = max(1, min(10, $lead_time_min_data_points)); // 1-10 receipts

    if (empty($validation_errors)) {
        update_option('qpm_bom_notification_recipients', $notification_recipients);
        update_option('qpm_auto_template_creation', $auto_template_enabled);
        update_option('qpm_bom_notification_channels', $new_notification_channels);
        update_option('qpm_lead_time_analysis_period', $lead_time_analysis_period);
        update_option('qpm_lead_time_outlier_threshold', $lead_time_outlier_threshold);
        update_option('qpm_lead_time_min_data_points', $lead_time_min_data_points);
        update_option('qpm_show_required_skus_menu', $show_required_skus_menu);

        // Invalidate lead time caches when settings change
        if (class_exists('QuadicaPurchasingManagement\Modules\Purchasing\Services\HistoricalLeadTimeService')) {
            $logger = new \QuadicaPurchasingManagement\Services\LoggingService();
            $lead_time_service = new \QuadicaPurchasingManagement\Modules\Purchasing\Services\HistoricalLeadTimeService($logger);
            $lead_time_service->invalidate_all_caches();
        }

        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Settings saved successfully.', 'quadica-purchasing') . '</p></div>';
    } else {
        echo '<div class="notice notice-error"><p>' . esc_html__('Settings save failed:', 'quadica-purchasing') . '</p><ul>';
        foreach ($validation_errors as $error) {
            echo '<li>' . esc_html($error) . '</li>';
        }
        echo '</ul></div>';
    }
}

// Get existing credentials
$digikey_creds = $credential_manager->get_credentials('digikey');
$mouser_creds = $credential_manager->get_credentials('mouser');
$future_creds = $credential_manager->get_credentials('future');

// Get rate limiting settings
$rate_limit_interval = get_option('qpm_rate_limit_interval', 5);
$api_timeout = get_option('qpm_api_timeout', 15);

// Get Sevalla PDF service settings
$sevalla_pdf_creds = $sevalla_pdf_credential_manager->get_credentials();
$sevalla_pdf_settings = $sevalla_pdf_service->get_settings();

// Get BOM notification settings
$notification_recipients = get_option('qpm_bom_notification_recipients', '');

// Get BOM auto-template setting
$auto_template_enabled = get_option('qpm_auto_template_creation', true);

// Get Slack integration settings
$slack_webhook_configured = function_exists('quadica_get_slack_webhook_url') && !empty(quadica_get_slack_webhook_url());
$notification_channels = get_option('qpm_bom_notification_channels', ['email']); // Default to email only
if (!is_array($notification_channels)) {
    $notification_channels = ['email'];
}

// Get lead time calculation settings
$lead_time_analysis_period = get_option('qpm_lead_time_analysis_period', 12);
$lead_time_outlier_threshold = get_option('qpm_lead_time_outlier_threshold', 30);
$lead_time_min_data_points = get_option('qpm_lead_time_min_data_points', 3);

// Get menu visibility settings (default to hidden)
$show_required_skus_menu = get_option('qpm_show_required_skus_menu', false);

// Helper function to display masked password field
function qpm_render_password_field($name, $label, $value, $description = '') {
    $display_value = !empty($value) ? '**********' : '';
    $placeholder = !empty($value) ? esc_attr__('Enter new value to update', 'quadica-purchasing') : esc_attr__('Enter value', 'quadica-purchasing');
    ?>
    <tr>
        <th scope="row">
            <label for="<?php echo esc_attr($name); ?>"><?php echo esc_html($label); ?></label>
        </th>
        <td>
            <input type="password"
                   name="<?php echo esc_attr($name); ?>"
                   id="<?php echo esc_attr($name); ?>"
                   value="<?php echo esc_attr($display_value); ?>"
                   placeholder="<?php echo esc_attr($placeholder); ?>"
                   class="regular-text qpm-credential-field"
                   autocomplete="off" />
            <?php if (!empty($description)) : ?>
                <p class="description"><?php echo esc_html($description); ?></p>
            <?php endif; ?>
        </td>
    </tr>
    <?php
}

// Helper function to render test connection button
function qpm_render_test_button($vendor_id, $vendor_name) {
    ?>
    <tr>
        <th scope="row"></th>
        <td>
            <button type="button"
                    class="button button-secondary qpm-test-connection"
                    data-vendor="<?php echo esc_attr($vendor_id); ?>">
                <?php echo esc_html(sprintf(__('Test %s Connection', 'quadica-purchasing'), $vendor_name)); ?>
            </button>
            <span class="qpm-test-result" data-vendor="<?php echo esc_attr($vendor_id); ?>" style="display:none;"></span>
            <span class="qpm-test-spinner spinner" data-vendor="<?php echo esc_attr($vendor_id); ?>"></span>
        </td>
    </tr>
    <?php
}
?>
<div class="wrap qpm-settings">
    <h1><?php esc_html_e('Purchasing Management Settings', 'quadica-purchasing'); ?></h1>
    <p class="description"><?php esc_html_e('Configure system settings and module options.', 'quadica-purchasing'); ?></p>

    <h2 class="nav-tab-wrapper">
        <a href="#vendor-credentials" class="nav-tab nav-tab-active"><?php esc_html_e('Vendor API Credentials', 'quadica-purchasing'); ?></a>
        <a href="#modules" class="nav-tab"><?php esc_html_e('Modules', 'quadica-purchasing'); ?></a>
    </h2>

    <!-- Vendor API Credentials Section -->
    <div id="vendor-credentials" class="qpm-settings-tab active">
        <form method="post" action="">
            <?php wp_nonce_field('qpm_save_credentials', 'qpm_credentials_nonce'); ?>

            <h2><?php esc_html_e('Vendor API Credentials', 'quadica-purchasing'); ?></h2>
            <p class="description">
                <?php esc_html_e('Configure API credentials for vendor integrations. All credentials are encrypted before storage.', 'quadica-purchasing'); ?>
            </p>

            <!-- Digikey -->
            <h3><?php esc_html_e('Digikey', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <?php
                    qpm_render_password_field(
                        'digikey_client_id',
                        __('Client ID', 'quadica-purchasing'),
                        $digikey_creds['client_id'] ?? '',
                        __('Your Digikey OAuth2 Client ID', 'quadica-purchasing')
                    );
                    qpm_render_password_field(
                        'digikey_client_secret',
                        __('Client Secret', 'quadica-purchasing'),
                        $digikey_creds['client_secret'] ?? '',
                        __('Your Digikey OAuth2 Client Secret', 'quadica-purchasing')
                    );
                    qpm_render_test_button('digikey', 'Digikey');
                    ?>
                </tbody>
            </table>

            <!-- Mouser -->
            <h3><?php esc_html_e('Mouser', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <?php
                    qpm_render_password_field(
                        'mouser_api_key',
                        __('API Key', 'quadica-purchasing'),
                        $mouser_creds['api_key'] ?? '',
                        __('Your Mouser API Key', 'quadica-purchasing')
                    );
                    qpm_render_test_button('mouser', 'Mouser');
                    ?>
                </tbody>
            </table>

            <!-- Future Electronics -->
            <h3><?php esc_html_e('Future Electronics', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <?php
                    qpm_render_password_field(
                        'future_api_key',
                        __('API Key', 'quadica-purchasing'),
                        $future_creds['api_key'] ?? '',
                        __('Your Future Electronics API Key', 'quadica-purchasing')
                    );
                    qpm_render_test_button('future', 'Future Electronics');
                    ?>
                </tbody>
            </table>

            <!-- Rate Limiting & Timeout Configuration -->
            <h3><?php esc_html_e('API Rate Limiting & Timeout', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row">
                            <label for="qpm_rate_limit_interval"><?php esc_html_e('Rate Limit Interval (seconds)', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <input type="number"
                                   name="qpm_rate_limit_interval"
                                   id="qpm_rate_limit_interval"
                                   value="<?php echo esc_attr($rate_limit_interval); ?>"
                                   min="1"
                                   max="60"
                                   step="1"
                                   class="small-text" />
                            <p class="description">
                                <?php esc_html_e('Minimum seconds between API requests to each vendor. Default: 5 seconds. Range: 1-60 seconds.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="qpm_api_timeout"><?php esc_html_e('API Request Timeout (seconds)', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <input type="number"
                                   name="qpm_api_timeout"
                                   id="qpm_api_timeout"
                                   value="<?php echo esc_attr($api_timeout); ?>"
                                   min="5"
                                   max="60"
                                   step="1"
                                   class="small-text" />
                            <p class="description">
                                <?php esc_html_e('Maximum seconds to wait for vendor API responses. Default: 15 seconds. Range: 5-60 seconds.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- Sevalla PDF Service Settings -->
            <h3><?php esc_html_e('PDF Generation Service (Sevalla)', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row">
                            <?php esc_html_e('Enable Service', 'quadica-purchasing'); ?>
                        </th>
                        <td>
                            <label for="sevalla_pdf_enabled">
                                <input type="checkbox"
                                       name="sevalla_pdf_enabled"
                                       id="sevalla_pdf_enabled"
                                       value="1"
                                       <?php checked($sevalla_pdf_settings['enabled'], true); ?> />
                                <?php esc_html_e('Enable Sevalla PDF generation service', 'quadica-purchasing'); ?>
                            </label>
                            <p class="description">
                                <?php esc_html_e('When enabled, purchase orders can be downloaded as PDFs using the Sevalla PDF service.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="sevalla_pdf_endpoint"><?php esc_html_e('Service URL', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <input type="url"
                                   name="sevalla_pdf_endpoint"
                                   id="sevalla_pdf_endpoint"
                                   value="<?php echo esc_attr($sevalla_pdf_settings['endpoint']); ?>"
                                   placeholder="<?php esc_attr_e('https://your-service.sevalla.app', 'quadica-purchasing'); ?>"
                                   class="regular-text" />
                            <p class="description">
                                <?php esc_html_e('The base URL of your Sevalla PDF service (e.g., https://pdf-service-xxxxx.sevalla.app).', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <?php
                    qpm_render_password_field(
                        'sevalla_pdf_api_key',
                        __('API Key', 'quadica-purchasing'),
                        $sevalla_pdf_creds['api_key'] ?? '',
                        __('The API key for authenticating with the PDF service', 'quadica-purchasing')
                    );
                    ?>
                    <tr>
                        <th scope="row">
                            <label for="sevalla_pdf_timeout"><?php esc_html_e('Timeout (seconds)', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <input type="number"
                                   name="sevalla_pdf_timeout"
                                   id="sevalla_pdf_timeout"
                                   value="<?php echo esc_attr($sevalla_pdf_settings['timeout']); ?>"
                                   min="5"
                                   max="60"
                                   step="1"
                                   class="small-text" />
                            <p class="description">
                                <?php esc_html_e('Maximum seconds to wait for PDF generation. Default: 30 seconds. Range: 5-60 seconds.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"></th>
                        <td>
                            <button type="button"
                                    class="button button-secondary qpm-test-connection"
                                    data-vendor="sevalla_pdf">
                                <?php esc_html_e('Test Connection', 'quadica-purchasing'); ?>
                            </button>
                            <span class="qpm-test-result" data-vendor="sevalla_pdf" style="display:none;"></span>
                            <span class="qpm-test-spinner spinner" data-vendor="sevalla_pdf"></span>
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- BOM Notification Settings -->
            <h3><?php esc_html_e('BOM Notifications', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row">
                            <label for="qpm_bom_notification_recipients"><?php esc_html_e('Email Recipients', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <textarea name="qpm_bom_notification_recipients"
                                      id="qpm_bom_notification_recipients"
                                      rows="4"
                                      class="large-text code"
                                      placeholder="<?php esc_attr_e('email1@example.com, email2@example.com', 'quadica-purchasing'); ?>"><?php echo esc_textarea($notification_recipients); ?></textarea>
                            <p class="description">
                                <?php esc_html_e('Email addresses to notify when placeholder BOMs are created. Enter one email per line or separate with commas. These emails will receive notifications when an order is placed for a product without a BOM template.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <?php esc_html_e('Auto-Create Templates', 'quadica-purchasing'); ?>
                        </th>
                        <td>
                            <label for="qpm_auto_template_creation">
                                <input type="checkbox"
                                       name="qpm_auto_template_creation"
                                       id="qpm_auto_template_creation"
                                       value="1"
                                       <?php checked($auto_template_enabled, true); ?> />
                                <?php esc_html_e('Automatically create BOM templates when order BOMs are marked complete', 'quadica-purchasing'); ?>
                            </label>
                            <p class="description">
                                <?php esc_html_e('When enabled, completing an order BOM will automatically create a reusable template if one does not already exist for that SKU. This helps build your template library over time.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- Slack Integration Settings -->
            <h3><?php esc_html_e('Slack Integration', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row">
                            <label for="qpm_slack_webhook_url"><?php esc_html_e('Webhook URL', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <?php
                            $webhook_display = $slack_webhook_configured ? '**********' : '';
                            $webhook_placeholder = $slack_webhook_configured
                                ? esc_attr__('Enter new URL to update', 'quadica-purchasing')
                                : esc_attr__('https://hooks.slack.com/services/...', 'quadica-purchasing');
                            ?>
                            <input type="password"
                                   name="qpm_slack_webhook_url"
                                   id="qpm_slack_webhook_url"
                                   value="<?php echo esc_attr($webhook_display); ?>"
                                   placeholder="<?php echo esc_attr($webhook_placeholder); ?>"
                                   class="regular-text qpm-credential-field"
                                   autocomplete="off" />
                            <?php if ($slack_webhook_configured) : ?>
                                <span class="qpm-status-badge qpm-status-configured" style="margin-left: 10px; padding: 3px 8px; background: #d4edda; color: #155724; border-radius: 3px; font-size: 12px;">
                                    <?php esc_html_e('Configured', 'quadica-purchasing'); ?>
                                </span>
                            <?php else : ?>
                                <span class="qpm-status-badge qpm-status-not-configured" style="margin-left: 10px; padding: 3px 8px; background: #fff3cd; color: #856404; border-radius: 3px; font-size: 12px;">
                                    <?php esc_html_e('Not configured', 'quadica-purchasing'); ?>
                                </span>
                            <?php endif; ?>
                            <p class="description">
                                <?php
                                printf(
                                    /* translators: %s: Link to Slack webhook documentation */
                                    esc_html__('Enter your Slack Incoming Webhook URL. %s', 'quadica-purchasing'),
                                    '<a href="https://api.slack.com/messaging/webhooks" target="_blank" rel="noopener">' . esc_html__('Learn how to create a webhook', 'quadica-purchasing') . '</a>'
                                );
                                ?>
                            </p>
                            <?php if (!function_exists('quadica_get_slack_webhook_url')) : ?>
                                <p class="description" style="color: #dc3545;">
                                    <?php esc_html_e('Warning: Slack helper snippet is not active. Please activate the "Slack Incoming Webhook Helper" code snippet.', 'quadica-purchasing'); ?>
                                </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <?php esc_html_e('Notification Channels', 'quadica-purchasing'); ?>
                        </th>
                        <td>
                            <fieldset>
                                <legend class="screen-reader-text"><?php esc_html_e('Notification Channels', 'quadica-purchasing'); ?></legend>
                                <label for="qpm_notification_channel_email" style="display: block; margin-bottom: 8px;">
                                    <input type="checkbox"
                                           name="qpm_notification_channel_email"
                                           id="qpm_notification_channel_email"
                                           value="1"
                                           <?php checked(in_array('email', $notification_channels, true)); ?> />
                                    <?php esc_html_e('Email notifications', 'quadica-purchasing'); ?>
                                </label>
                                <label for="qpm_notification_channel_slack" style="display: block; margin-bottom: 8px;">
                                    <input type="checkbox"
                                           name="qpm_notification_channel_slack"
                                           id="qpm_notification_channel_slack"
                                           value="1"
                                           <?php checked(in_array('slack', $notification_channels, true)); ?> />
                                    <?php esc_html_e('Slack notifications', 'quadica-purchasing'); ?>
                                </label>
                            </fieldset>
                            <?php if (in_array('slack', $notification_channels, true) && !$slack_webhook_configured) : ?>
                                <p class="description" style="color: #dc3545; margin-top: 8px;">
                                    <?php esc_html_e('Warning: Slack notifications are enabled but no webhook URL is configured.', 'quadica-purchasing'); ?>
                                </p>
                            <?php endif; ?>
                            <p class="description" style="margin-top: 8px;">
                                <?php esc_html_e('Select which channels should receive BOM review notifications. At least one channel must be enabled.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"></th>
                        <td>
                            <button type="button"
                                    class="button button-secondary"
                                    id="qpm-test-slack-notification"
                                    <?php disabled(!$slack_webhook_configured); ?>>
                                <?php esc_html_e('Send Test Notification', 'quadica-purchasing'); ?>
                            </button>
                            <span id="qpm-slack-test-result" style="margin-left: 10px;"></span>
                            <span id="qpm-slack-test-spinner" class="spinner" style="float: none;"></span>
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- Lead Time Calculation Settings -->
            <h3><?php esc_html_e('Historical Lead Time Calculation', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row">
                            <label for="qpm_lead_time_analysis_period"><?php esc_html_e('Analysis Period (months)', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <input type="number"
                                   name="qpm_lead_time_analysis_period"
                                   id="qpm_lead_time_analysis_period"
                                   value="<?php echo esc_attr($lead_time_analysis_period); ?>"
                                   min="1"
                                   max="24"
                                   step="1"
                                   class="small-text" />
                            <p class="description">
                                <?php esc_html_e('How many months of receiving history to analyze when calculating lead times. Default: 12 months. Range: 1-24 months.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="qpm_lead_time_outlier_threshold"><?php esc_html_e('Outlier Threshold (days)', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <input type="number"
                                   name="qpm_lead_time_outlier_threshold"
                                   id="qpm_lead_time_outlier_threshold"
                                   value="<?php echo esc_attr($lead_time_outlier_threshold); ?>"
                                   min="7"
                                   max="90"
                                   step="1"
                                   class="small-text" />
                            <p class="description">
                                <?php esc_html_e('Exclude lead times longer than this from averages (helps remove exceptional delays). Default: 30 days. Range: 7-90 days.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="qpm_lead_time_min_data_points"><?php esc_html_e('Minimum Data Points', 'quadica-purchasing'); ?></label>
                        </th>
                        <td>
                            <input type="number"
                                   name="qpm_lead_time_min_data_points"
                                   id="qpm_lead_time_min_data_points"
                                   value="<?php echo esc_attr($lead_time_min_data_points); ?>"
                                   min="1"
                                   max="10"
                                   step="1"
                                   class="small-text" />
                            <p class="description">
                                <?php esc_html_e('Minimum number of receipts required before displaying a calculated lead time (prevents inaccurate estimates from limited data). Default: 3 receipts. Range: 1-10 receipts.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"></th>
                        <td>
                            <p class="description">
                                <strong><?php esc_html_e('Note:', 'quadica-purchasing'); ?></strong>
                                <?php esc_html_e('Lead times are cached for 8 hours per SKU/vendor combination. Changing these settings will clear all cached lead times and trigger recalculation on next PO candidate view.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>

            <!-- Menu Visibility Settings -->
            <h3><?php esc_html_e('Menu Visibility', 'quadica-purchasing'); ?></h3>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row">
                            <?php esc_html_e('Show Required SKUs', 'quadica-purchasing'); ?>
                        </th>
                        <td>
                            <label for="qpm_show_required_skus_menu">
                                <input type="checkbox"
                                       name="qpm_show_required_skus_menu"
                                       id="qpm_show_required_skus_menu"
                                       value="1"
                                       <?php checked($show_required_skus_menu, true); ?> />
                                <?php esc_html_e('Show Required SKUs in the admin menu', 'quadica-purchasing'); ?>
                            </label>
                            <p class="description">
                                <?php esc_html_e('When enabled, the Required SKUs link will appear in the Purchasing Mgmt menu. This is an advanced feature typically used for debugging and is hidden by default.', 'quadica-purchasing'); ?>
                            </p>
                        </td>
                    </tr>
                </tbody>
            </table>

            <?php submit_button(__('Save Settings', 'quadica-purchasing'), 'primary', 'qpm_save_credentials'); ?>
        </form>
    </div>

    <!-- Modules Section -->
    <div id="modules" class="qpm-settings-tab" style="display: none;">
        <div class="qpm-settings__grid">
            <section class="qpm-settings__card" aria-labelledby="qpm-settings-modules">
                <h2 id="qpm-settings-modules"><?php esc_html_e('Module Availability', 'quadica-purchasing'); ?></h2>
                <p><?php esc_html_e('All scaffolded modules are enabled by default. Future releases will add toggles and additional configuration options.', 'quadica-purchasing'); ?></p>
                <?php if (!empty($modules)) : ?>
                    <ul class="qpm-settings__module-list">
                        <?php foreach ($modules as $module) : ?>
                            <li>
                                <span class="qpm-settings__module-name"><?php echo esc_html($module->get_name()); ?></span>
                                <span class="qpm-settings__module-status">
                                    <?php esc_html_e('Enabled', 'quadica-purchasing'); ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else : ?>
                    <p><?php esc_html_e('No modules registered yet.', 'quadica-purchasing'); ?></p>
                <?php endif; ?>
            </section>

            <section class="qpm-settings__card" aria-labelledby="qpm-settings-upcoming">
                <h2 id="qpm-settings-upcoming"><?php esc_html_e('Upcoming Configuration Areas', 'quadica-purchasing'); ?></h2>
                <ul class="qpm-settings__todo">
                    <li><?php esc_html_e('Module-specific debug output settings', 'quadica-purchasing'); ?></li>
                    <li><?php esc_html_e('Module-specific feature toggles and defaults.', 'quadica-purchasing'); ?></li>
                    <li><?php esc_html_e('Integration endpoints for procurement data sources.', 'quadica-purchasing'); ?></li>
                </ul>
            </section>
        </div>
    </div>
</div>
