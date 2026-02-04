<?php
/**
 * Email notification service for incomplete Order BOM detection.
 *
 * Sends notifications when BOMs are marked incomplete and require manual review.
 * Handles both creation-time detection (placeholder and template-based incomplete BOMs)
 * and post-creation transitions (manual edits that reopen a BOM).
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use QuadicaPurchasingManagement\Services\LoggingService;
use WC_Order;
use WP_Post;

class EmailNotificationService {
    /**
     * Per-BOM meta key to track when notification was sent.
     * Cleared when BOM transitions from incomplete to complete.
     */
    private const BOM_NOTIFICATION_META_KEY = '_qpm_bom_review_notification_sent';

    /**
     * Legacy order-level meta key (deprecated but kept for backward compatibility).
     * @deprecated No longer used for deduplication logic.
     */
    private const NOTIFICATION_META_KEY = '_qpm_bom_notification_sent';

    private ?LoggingService $logger;

    private ?BOMCompletionHelper $completion_helper = null;

    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger;
    }

    /**
     * Get or create BOMCompletionHelper instance.
     *
     * @return BOMCompletionHelper
     */
    private function get_completion_helper(): BOMCompletionHelper {
        if (!$this->completion_helper instanceof BOMCompletionHelper) {
            $this->completion_helper = new BOMCompletionHelper($this->logger);
        }

        return $this->completion_helper;
    }

    /**
     * Register hooks for email notifications.
     *
     * Manual transitions use acf/save_post (not save_post_quad_order_bom) because:
     * 1. save_post_{post_type} fires BEFORE save_post where ACF saves fields
     * 2. We need _qpm_bom_incomplete meta to be synced before detecting transitions
     * 3. BOMModule::sync_completion_status runs at acf/save_post priority 15
     */
    public function register_hooks(): void {
        add_action('quadica_boms_created', [$this, 'handle_boms_created'], 10, 2);
        // Priority 17: after sync (15), before DiffTracker (20)
        add_action('acf/save_post', [$this, 'handle_manual_incomplete_transition'], 17);
    }

    /**
     * Handle BOM creation event and send email if incomplete BOMs were created.
     *
     * Recomputes completion status for each BOM before filtering to ensure
     * template-copied BOMs with complete data don't generate false notifications.
     *
     * @param array<int, array<string, mixed>> $created_records Event payload from OrderAutomation.
     * @param WC_Order $order Order context.
     */
    public function handle_boms_created(array $created_records, WC_Order $order): void {
        $helper = $this->get_completion_helper();

        // Recompute and sync completion status, then filter for incomplete BOMs
        $incomplete_records = array_filter($created_records, function ($record) use ($helper) {
            $bom_id = (int) ($record['bom_id'] ?? 0);
            if (!$bom_id) {
                return false;
            }

            // Recompute _qpm_bom_incomplete from source fields and update meta
            // This ensures template-copied BOMs with complete data are marked complete
            $helper->sync_completion_meta($bom_id);

            // Check if BOM is marked incomplete (using recomputed value)
            $is_incomplete = (bool) get_post_meta($bom_id, '_qpm_bom_incomplete', true);

            // Skip if already notified for this specific BOM
            if ($is_incomplete && get_post_meta($bom_id, self::BOM_NOTIFICATION_META_KEY, true)) {
                $this->log(sprintf('Notification already sent for BOM %d, skipping', $bom_id));
                return false;
            }

            return $is_incomplete;
        });

        if (empty($incomplete_records)) {
            $this->log('No incomplete BOMs in order ' . $order->get_id() . ', skipping notification');
            return;
        }

        // Get email recipients from settings
        $recipients = $this->get_email_recipients();
        if (empty($recipients)) {
            $this->log('No email recipients configured, skipping notification', 'warn');
            return;
        }

        // Send email
        $sent = $this->send_notification_email($order, $incomplete_records, $recipients);

        if ($sent) {
            // Mark each BOM as notified (per-BOM deduplication)
            foreach ($incomplete_records as $record) {
                $bom_id = (int) ($record['bom_id'] ?? 0);
                if ($bom_id) {
                    update_post_meta($bom_id, self::BOM_NOTIFICATION_META_KEY, time());
                }
            }
            $this->log(sprintf('Notification sent successfully for %d incomplete BOM(s) in order %d', count($incomplete_records), $order->get_id()));
        } else {
            $this->log('Failed to send notification for order ' . $order->get_id(), 'error');
        }
    }

    /**
     * Handle manual incomplete status transitions via admin edits.
     *
     * Fires on acf/save_post at priority 17 (after sync at 15, before DiffTracker at 20).
     * Detects complete → incomplete transitions and sends notifications.
     * Clears notification meta on incomplete → complete transitions to allow future alerts.
     *
     * @see https://www.advancedcustomfields.com/resources/acf-save_post/
     *
     * @param int|string $post_id Post ID from ACF hook.
     */
    public function handle_manual_incomplete_transition($post_id): void {
        // ACF passes post_id as string or int, and may include prefixes like 'options'
        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }

        // Only process order BOMs
        if (get_post_type($post_id) !== 'quad_order_bom') {
            return;
        }

        // Ignore autosaves and revisions
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id)) {
            return;
        }

        $previous = (int) get_post_meta($post_id, '_qpm_bom_incomplete_prev', true);
        $current = (int) get_post_meta($post_id, '_qpm_bom_incomplete', true);

        // Transition from complete to incomplete - send notification
        if ($previous === 0 && $current === 1) {
            $this->log(sprintf('BOM %d transitioned from complete to incomplete, sending notification', $post_id));
            $this->maybe_send_for_bom($post_id);
        }

        // Transition from incomplete to complete - clear notification meta
        if ($previous === 1 && $current === 0) {
            delete_post_meta($post_id, self::BOM_NOTIFICATION_META_KEY);
            $this->log(sprintf('BOM %d transitioned from incomplete to complete, cleared notification meta', $post_id));
        }
    }

    /**
     * Send notification email for a single BOM that was manually marked incomplete.
     *
     * @param int $bom_id BOM post ID.
     */
    private function maybe_send_for_bom(int $bom_id): void {
        // Check if already notified
        if (get_post_meta($bom_id, self::BOM_NOTIFICATION_META_KEY, true)) {
            $this->log(sprintf('Notification already sent for BOM %d, skipping', $bom_id));
            return;
        }

        // Get associated order
        $order_id = (int) get_post_meta($bom_id, '_order_id', true);
        if (!$order_id) {
            $this->log(sprintf('No order ID found for BOM %d, cannot send notification', $bom_id), 'warn');
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            $this->log(sprintf('Order %d not found for BOM %d, cannot send notification', $order_id, $bom_id), 'warn');
            return;
        }

        // Get order item ID to build complete record
        $order_item_id = (int) get_post_meta($bom_id, '_order_item_id', true);
        if (!$order_item_id) {
            $this->log(sprintf('No order item ID found for BOM %d, cannot send notification', $bom_id), 'warn');
            return;
        }

        // Get line item for SKU and quantity
        $item = $order->get_item($order_item_id);
        if (!$item) {
            $this->log(sprintf('Order item %d not found for BOM %d, cannot send notification', $order_item_id, $bom_id), 'warn');
            return;
        }

        $product = $item->get_product();
        $sku = $product ? (string) $product->get_sku() : '';
        $quantity = (int) $item->get_quantity();

        // Build record array matching quadica_boms_created format
        $record = [
            'bom_id'        => $bom_id,
            'order_id'      => $order_id,
            'order_number'  => $order->get_order_number(),
            'order_item_id' => $order_item_id,
            'sku'           => $sku,
            'quantity'      => $quantity,
            'placeholder'   => false, // Manual edits are not placeholders
        ];

        // Get email recipients
        $recipients = $this->get_email_recipients();
        if (empty($recipients)) {
            $this->log('No email recipients configured, skipping notification', 'warn');
            return;
        }

        // Send notification for single BOM
        $sent = $this->send_notification_email($order, [$record], $recipients);

        if ($sent) {
            update_post_meta($bom_id, self::BOM_NOTIFICATION_META_KEY, time());
            $this->log(sprintf('Notification sent for manually reopened BOM %d', $bom_id));
        } else {
            $this->log(sprintf('Failed to send notification for BOM %d', $bom_id), 'error');
        }
    }

    /**
     * Get configured email recipients from WordPress options.
     *
     * @return array<int, string> Array of valid email addresses
     */
    private function get_email_recipients(): array {
        $recipients_option = get_option('qpm_bom_notification_recipients', '');

        if (empty($recipients_option)) {
            return [];
        }

        // Parse email addresses (comma or newline separated)
        $raw_emails = preg_split('/[,\n\r]+/', $recipients_option, -1, PREG_SPLIT_NO_EMPTY);

        if (!is_array($raw_emails)) {
            return [];
        }

        // Trim and validate each email
        $valid_emails = [];
        foreach ($raw_emails as $email) {
            $email = trim($email);
            if (is_email($email)) {
                $valid_emails[] = sanitize_email($email);
            }
        }

        return $valid_emails;
    }

    /**
     * Send notification email about incomplete BOMs waiting for review.
     *
     * @param WC_Order $order Order context.
     * @param array<int, array<string, mixed>> $incomplete_records BOM records marked incomplete.
     * @param array<int, string> $recipients Email addresses.
     *
     * @return bool True if email sent successfully.
     */
    private function send_notification_email(WC_Order $order, array $incomplete_records, array $recipients): bool {
        $subject = $this->build_email_subject($order, count($incomplete_records));
        $message = $this->build_email_content($order, $incomplete_records);
        $headers = $this->build_email_headers();

        /**
         * Send email using WordPress wp_mail() function.
         * @see https://developer.wordpress.org/reference/functions/wp_mail/
         */
        $result = wp_mail($recipients, $subject, $message, $headers);

        return (bool) $result;
    }

    /**
     * Build email subject line.
     *
     * @param WC_Order $order Order context.
     * @param int $count Number of incomplete BOMs.
     *
     * @return string Email subject line.
     */
    private function build_email_subject(WC_Order $order, int $count): string {
        /* translators: 1: Number of BOMs, 2: Plural suffix, 3: Order number */
        return sprintf(
            __('[Action Required] %1$d Order BOM%2$s Waiting Review for Order #%3$s', 'quadica-purchasing'),
            $count,
            $count > 1 ? 's' : '',
            $order->get_order_number()
        );
    }

    /**
     * Build HTML email content.
     *
     * @param WC_Order $order Order context.
     * @param array<int, array<string, mixed>> $incomplete_records BOM records marked incomplete.
     *
     * @return string HTML email content.
     */
    private function build_email_content(WC_Order $order, array $incomplete_records): string {
        ob_start();

        // Load email template from plugin root
        // Current file: includes/Modules/BOM/Services/EmailNotificationService.php
        // Plugin root: Go up 4 levels to reach wp-content/plugins/quadica-purchasing-management/
        $plugin_root = dirname(__DIR__, 4);
        $template_path = $plugin_root . '/templates/emails/bom-placeholder-created.php';

        if (file_exists($template_path)) {
            include $template_path;
        } else {
            // Fallback if template not found
            $this->log('Email template not found at: ' . $template_path, 'warn');
            $this->render_fallback_template($order, $placeholder_records);
        }

        return ob_get_clean();
    }

    /**
     * Render fallback email template if main template not found.
     *
     * @param WC_Order $order Order context.
     * @param array<int, array<string, mixed>> $incomplete_records BOM records marked incomplete.
     */
    private function render_fallback_template(WC_Order $order, array $incomplete_records): void {
        ?>
        <h2><?php esc_html_e('Order BOMs Waiting Review', 'quadica-purchasing'); ?></h2>

        <p>
            <?php
            echo esc_html(
                sprintf(
                    _n(
                        '%d Order BOM has been marked incomplete and requires manual review.',
                        '%d Order BOMs have been marked incomplete and require manual review.',
                        count($incomplete_records),
                        'quadica-purchasing'
                    ),
                    count($incomplete_records)
                )
            );
            ?>
        </p>

        <p>
            <strong><?php esc_html_e('Order:', 'quadica-purchasing'); ?></strong>
            #<?php echo esc_html($order->get_order_number()); ?><br>
            <strong><?php esc_html_e('Customer:', 'quadica-purchasing'); ?></strong>
            <?php echo esc_html($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()); ?>
        </p>

        <h3><?php esc_html_e('Incomplete BOMs:', 'quadica-purchasing'); ?></h3>
        <ul>
            <?php foreach ($incomplete_records as $record) : ?>
                <li>
                    <strong><?php echo esc_html($record['sku']); ?></strong>
                    (<?php echo esc_html(sprintf(__('Quantity: %d', 'quadica-purchasing'), $record['quantity'])); ?>)
                    - <a href="<?php echo esc_url(get_edit_post_link($record['bom_id'])); ?>">
                        <?php esc_html_e('Edit BOM', 'quadica-purchasing'); ?>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>

        <p>
            <a href="<?php echo esc_url(admin_url('post.php?post=' . $order->get_id() . '&action=edit')); ?>">
                <?php esc_html_e('View Order', 'quadica-purchasing'); ?>
            </a>
        </p>
        <?php
    }

    /**
     * Build email headers for HTML email.
     *
     * @return array<int, string>
     */
    private function build_email_headers(): array {
        return [
            'Content-Type: text/html; charset=UTF-8',
        ];
    }

    /**
     * Log a message using the logging service.
     *
     * @param string $message
     * @param string $level Level: 'info', 'warn', 'error', or 'debug'
     */
    private function log(string $message, string $level = 'info'): void {
        if (!$this->logger instanceof LoggingService) {
            return;
        }

        $prefixed_message = '[EmailNotificationService] ' . $message;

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
