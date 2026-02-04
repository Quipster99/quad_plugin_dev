<?php
/**
 * Slack notification service for incomplete Order BOM detection.
 *
 * Sends Slack notifications when BOMs are marked incomplete and require manual review.
 * Works alongside EmailNotificationService, sharing the same deduplication logic.
 *
 * Requires the global Slack helper snippet (quadica_send_slack_notification) to be active.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use QuadicaPurchasingManagement\Services\LoggingService;
use WC_Order;

class SlackNotificationService {
    /**
     * Per-BOM meta key to track when Slack notification was sent.
     * Separate from email to allow independent channel management.
     */
    private const BOM_SLACK_NOTIFICATION_META_KEY = '_qpm_bom_slack_notification_sent';

    private ?LoggingService $logger;

    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger;
    }

    /**
     * Check if Slack notifications are available and enabled.
     *
     * @return bool True if Slack is configured and enabled.
     */
    public function is_available(): bool {
        // Check if helper function exists
        if (!function_exists('quadica_send_slack_notification')) {
            $this->log('Slack helper snippet not active', 'debug');
            return false;
        }

        // Check if webhook is configured
        if (!function_exists('quadica_get_slack_webhook_url') || empty(quadica_get_slack_webhook_url())) {
            $this->log('Slack webhook not configured', 'debug');
            return false;
        }

        // Check if Slack channel is enabled in settings
        $channels = get_option('qpm_bom_notification_channels', ['email']);
        if (!is_array($channels) || !in_array('slack', $channels, true)) {
            $this->log('Slack channel not enabled in settings', 'debug');
            return false;
        }

        return true;
    }

    /**
     * Send Slack alert for incomplete BOMs.
     *
     * Called by BOMModule after email notification (or independently).
     *
     * @param WC_Order $order Order context.
     * @param array<int, array<string, mixed>> $incomplete_records BOM records marked incomplete.
     *
     * @return bool True if notification sent successfully.
     */
    public function send_alert(WC_Order $order, array $incomplete_records): bool {
        if (!$this->is_available()) {
            return false;
        }

        // Filter out already-notified BOMs (Slack-specific deduplication)
        $records_to_notify = array_filter($incomplete_records, function ($record) {
            $bom_id = (int) ($record['bom_id'] ?? 0);
            if (!$bom_id) {
                return false;
            }

            // Skip if already notified via Slack for this BOM
            if (get_post_meta($bom_id, self::BOM_SLACK_NOTIFICATION_META_KEY, true)) {
                $this->log(sprintf('Slack notification already sent for BOM %d, skipping', $bom_id));
                return false;
            }

            return true;
        });

        if (empty($records_to_notify)) {
            $this->log('No BOMs to notify via Slack (all already notified)');
            return true; // Not an error, just nothing to do
        }

        // Build and send Slack message
        $payload = $this->build_slack_payload($order, $records_to_notify);
        $fallback_text = $this->build_fallback_text($order, count($records_to_notify));

        $result = quadica_send_slack_notification($fallback_text, $payload);

        if ($result) {
            // Mark each BOM as notified (Slack-specific)
            foreach ($records_to_notify as $record) {
                $bom_id = (int) ($record['bom_id'] ?? 0);
                if ($bom_id) {
                    update_post_meta($bom_id, self::BOM_SLACK_NOTIFICATION_META_KEY, time());
                }
            }
            $this->log(sprintf(
                'Slack notification sent for %d incomplete BOM(s) in order %d',
                count($records_to_notify),
                $order->get_id()
            ));
            return true;
        }

        $this->log(sprintf('Failed to send Slack notification for order %d', $order->get_id()), 'error');
        return false;
    }

    /**
     * Send Slack notification for a single BOM (manual transition).
     *
     * @param int $bom_id BOM post ID.
     * @param WC_Order $order Associated order.
     * @param array<string, mixed> $record BOM record data.
     *
     * @return bool True if notification sent successfully.
     */
    public function send_single_alert(int $bom_id, WC_Order $order, array $record): bool {
        if (!$this->is_available()) {
            return false;
        }

        // Check if already notified
        if (get_post_meta($bom_id, self::BOM_SLACK_NOTIFICATION_META_KEY, true)) {
            $this->log(sprintf('Slack notification already sent for BOM %d, skipping', $bom_id));
            return true;
        }

        $payload = $this->build_slack_payload($order, [$record]);
        $fallback_text = $this->build_fallback_text($order, 1);

        $result = quadica_send_slack_notification($fallback_text, $payload);

        if ($result) {
            update_post_meta($bom_id, self::BOM_SLACK_NOTIFICATION_META_KEY, time());
            $this->log(sprintf('Slack notification sent for manually reopened BOM %d', $bom_id));
            return true;
        }

        $this->log(sprintf('Failed to send Slack notification for BOM %d', $bom_id), 'error');
        return false;
    }

    /**
     * Clear Slack notification meta when BOM becomes complete.
     *
     * Allows future notifications if BOM is reopened.
     *
     * @param int $bom_id BOM post ID.
     */
    public function clear_notification_meta(int $bom_id): void {
        delete_post_meta($bom_id, self::BOM_SLACK_NOTIFICATION_META_KEY);
        $this->log(sprintf('Cleared Slack notification meta for BOM %d', $bom_id), 'debug');
    }

    /**
     * Build fallback text for Slack message.
     *
     * Required by Slack API when using blocks.
     *
     * @param WC_Order $order Order context.
     * @param int $count Number of incomplete BOMs.
     *
     * @return string Fallback text.
     */
    private function build_fallback_text(WC_Order $order, int $count): string {
        return sprintf(
            /* translators: 1: Number of BOMs, 2: Plural suffix, 3: Order number */
            __('[Action Required] %1$d BOM%2$s waiting review for Order #%3$s', 'quadica-purchasing'),
            $count,
            $count > 1 ? 's' : '',
            $order->get_order_number()
        );
    }

    /**
     * Build Slack Block Kit payload for rich message formatting.
     *
     * @param WC_Order $order Order context.
     * @param array<int, array<string, mixed>> $records BOM records.
     *
     * @return array<string, mixed> Slack payload with blocks.
     */
    private function build_slack_payload(WC_Order $order, array $records): array {
        $count = count($records);
        $order_number = $order->get_order_number();
        $customer_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
        $order_edit_url = admin_url('post.php?post=' . $order->get_id() . '&action=edit');

        $blocks = [];

        // Header block
        $blocks[] = [
            'type' => 'header',
            'text' => [
                'type' => 'plain_text',
                'text' => sprintf(
                    /* translators: 1: Number of BOMs, 2: Plural suffix */
                    __('%1$d BOM%2$s Waiting Review', 'quadica-purchasing'),
                    $count,
                    $count > 1 ? 's' : ''
                ),
                'emoji' => true,
            ],
        ];

        // Order info section
        $blocks[] = [
            'type' => 'section',
            'fields' => [
                [
                    'type' => 'mrkdwn',
                    'text' => sprintf('*Order:* <%s|#%s>', $order_edit_url, $order_number),
                ],
                [
                    'type' => 'mrkdwn',
                    'text' => sprintf('*Customer:* %s', esc_html($customer_name ?: __('N/A', 'quadica-purchasing'))),
                ],
            ],
        ];

        // Divider
        $blocks[] = ['type' => 'divider'];

        // BOM details - list each incomplete BOM
        foreach ($records as $record) {
            $bom_id = (int) ($record['bom_id'] ?? 0);
            $sku = $record['sku'] ?? __('Unknown SKU', 'quadica-purchasing');
            $quantity = (int) ($record['quantity'] ?? 0);
            $is_placeholder = !empty($record['placeholder']);

            $bom_edit_url = $bom_id ? admin_url('post.php?post=' . $bom_id . '&action=edit') : '';

            $status_emoji = $is_placeholder ? ':warning:' : ':memo:';
            $status_text = $is_placeholder
                ? __('Placeholder (no template)', 'quadica-purchasing')
                : __('Incomplete template', 'quadica-purchasing');

            $bom_text = sprintf(
                "%s *%s* (Qty: %d)\n%s",
                $status_emoji,
                esc_html($sku),
                $quantity,
                esc_html($status_text)
            );

            $block = [
                'type' => 'section',
                'text' => [
                    'type' => 'mrkdwn',
                    'text' => $bom_text,
                ],
            ];

            // Add edit button if BOM ID available
            if ($bom_edit_url) {
                $block['accessory'] = [
                    'type' => 'button',
                    'text' => [
                        'type' => 'plain_text',
                        'text' => __('Edit BOM', 'quadica-purchasing'),
                        'emoji' => true,
                    ],
                    'url' => $bom_edit_url,
                    'action_id' => 'edit_bom_' . $bom_id,
                ];
            }

            $blocks[] = $block;
        }

        // Context footer
        $blocks[] = [
            'type' => 'context',
            'elements' => [
                [
                    'type' => 'mrkdwn',
                    'text' => sprintf(
                        /* translators: %s: Site name */
                        __('Sent from %s QPM', 'quadica-purchasing'),
                        get_bloginfo('name')
                    ),
                ],
            ],
        ];

        return [
            'blocks' => $blocks,
        ];
    }

    /**
     * Log a message using the logging service.
     *
     * @param string $message Log message.
     * @param string $level Level: 'info', 'warn', 'error', or 'debug'.
     */
    private function log(string $message, string $level = 'info'): void {
        if (!$this->logger instanceof LoggingService) {
            return;
        }

        $prefixed_message = '[SlackNotificationService] ' . $message;

        if ($level === 'error') {
            $this->logger->error($prefixed_message);
        } elseif ($level === 'warn') {
            $this->logger->warn($prefixed_message);
        } elseif ($level === 'debug') {
            $this->logger->debug($prefixed_message);
        } else {
            $this->logger->info($prefixed_message);
        }
    }
}
