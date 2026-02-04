<?php
/**
 * Handles PO receiving log operations.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\DatabaseService;
use QuadicaPurchasingManagement\Services\LoggingService;

class ReceivingLogService {
    private const TABLE_NAME = 'received_sku_log';

    private DatabaseService $database;
    private LoggingService $logger;
    private array $old_values_cache = [];

    public function __construct(DatabaseService $database, LoggingService $logger) {
        $this->database = $database;
        $this->logger = $logger;
    }

    public function register_hooks(): void {
        add_action('wp_ajax_qpm_log_sku_received', [$this, 'handle_log_sku_received']);
        add_action('wp_ajax_qpm_fetch_sku_logs', [$this, 'handle_fetch_recent_logs']);
        add_action('acf/save_post', [$this, 'cache_old_values'], 5);  // Before ACF saves (priority 10)
        add_action('acf/save_post', [$this, 'detect_and_log_receiving_changes'], 20);  // After ACF saves
    }

    /**
     * Cache old values before ACF saves them.
     * This runs at priority 5, before ACF's save at priority 10.
     *
     * @param int|string $post_id The post ID being saved (can be string for users/options).
     */
    public function cache_old_values($post_id): void {
        // ACF passes non-numeric IDs for users (user_123), options, etc. - bail early.
        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;

        // Only process purchase orders
        if (get_post_type($post_id) !== 'quad_purchase_order') {
            return;
        }

        error_log('[QPM Receiving] Caching old values for PO: ' . $post_id);

        // Get current values before ACF saves the new ones
        $old_rows = get_field('skus', $post_id);
        if (!is_array($old_rows)) {
            $old_rows = [];
        }

        // Build old values lookup by SKU
        $this->old_values_cache[$post_id] = [];
        foreach ($old_rows as $row) {
            if (!empty($row['sku'])) {
                $this->old_values_cache[$post_id][$row['sku']] = [
                    'qty_received' => isset($row['qty_received']) ? (int) $row['qty_received'] : 0,
                    'notes' => isset($row['notes']) ? $row['notes'] : '',
                ];
            }
        }

        error_log('[QPM Receiving] Cached values for ' . count($this->old_values_cache[$post_id]) . ' SKUs');
    }

    /**
     * Detect qty_received changes on PO save and log them.
     * This runs at priority 20, after ACF saves at priority 10.
     *
     * @param int|string $post_id The post ID being saved (can be string for users/options).
     */
    public function detect_and_log_receiving_changes($post_id): void {
        // ACF passes non-numeric IDs for users (user_123), options, etc. - bail early.
        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;

        error_log('[QPM Receiving] detect_and_log_receiving_changes called for post_id: ' . $post_id);

        // Only process purchase orders
        if (get_post_type($post_id) !== 'quad_purchase_order') {
            error_log('[QPM Receiving] Not a purchase order, skipping');
            return;
        }

        error_log('[QPM Receiving] Is purchase order, checking ACF data');

        // Get the submitted ACF data with proper sanitization
        if (!isset($_POST['acf']) || !is_array($_POST['acf'])) {
            error_log('[QPM Receiving] No ACF data in POST');
            return;
        }

        // Sanitize POST data - ACF will handle field-specific sanitization,
        // but we need to ensure no malicious data structure
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ACF handles field sanitization
        $acf_data = map_deep(wp_unslash($_POST['acf']), function($value) {
            // Only sanitize scalar values; preserve arrays for ACF processing
            return is_scalar($value) ? sanitize_text_field($value) : $value;
        });
        error_log('[QPM Receiving] ACF data found: ' . print_r(array_keys($acf_data), true));

        // Find the SKUs repeater field
        $skus_field_key = null;
        foreach ($acf_data as $key => $value) {
            if (strpos($key, 'field_po_details_skus') !== false && is_array($value)) {
                $skus_field_key = $key;
                break;
            }
        }

        if (!$skus_field_key || !isset($acf_data[$skus_field_key])) {
            error_log('[QPM Receiving] SKUs field not found in ACF data');
            return;
        }

        error_log('[QPM Receiving] Found SKUs field: ' . $skus_field_key);

        // Use cached old values from before ACF saved
        $old_values = $this->old_values_cache[$post_id] ?? [];
        error_log('[QPM Receiving] Using cached values for ' . count($old_values) . ' SKUs');

        // Check new values for changes
        $new_rows = $acf_data[$skus_field_key];
        foreach ($new_rows as $row_data) {
            if (empty($row_data['field_po_details_sku'])) {
                continue;
            }

            $sku = sanitize_text_field($row_data['field_po_details_sku']);
            $new_qty = isset($row_data['field_po_details_qty_received']) ? (int) $row_data['field_po_details_qty_received'] : 0;
            $notes = isset($row_data['field_po_details_notes']) ? sanitize_textarea_field($row_data['field_po_details_notes']) : '';

            $old_qty = isset($old_values[$sku]) ? $old_values[$sku]['qty_received'] : 0;
            $qty_change = $new_qty - $old_qty;

            error_log(sprintf('[QPM Receiving] Checking SKU: %s, Old: %d, New: %d, Change: %d', $sku, $old_qty, $new_qty, $qty_change));

            // Log if quantity changed
            if ($qty_change !== 0) {
                error_log(sprintf('[QPM Receiving] Change detected! Inserting log entry for change amount: %d', $qty_change));

                $log_id = $this->insert_log_entry([
                    'po_id' => $post_id,
                    'sku' => $sku,
                    'qty_received' => $qty_change,  // Changed to log the change amount, not the total
                    'qty_change' => $qty_change,
                    'notes' => $notes
                ]);

                error_log(sprintf('[QPM Receiving] SKU received - PO: %d, SKU: %s, Old: %d, New: %d, Change: %d',
                    $post_id, $sku, $old_qty, $new_qty, $qty_change));

                // Fire action hook for inventory update
                if ($log_id) {
                    do_action('quadica_purchasing_sku_received', [
                        'po_id' => $post_id,
                        'sku' => $sku,
                        'qty_received' => $new_qty,
                        'qty_change' => $qty_change,
                        'notes' => $notes
                    ], $log_id);
                }
            } else {
                error_log('[QPM Receiving] No change detected, skipping log entry');
            }
        }
    }

    /**
     * AJAX handler for logging SKU received quantities.
     */
    public function handle_log_sku_received(): void {
        if (!check_ajax_referer('qpm_log_sku_received', 'nonce', false)) {
            wp_send_json_error([
                'message' => __('Security check failed.', 'quadica-purchasing')
            ], 403);
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([
                'message' => __('Unauthorized access.', 'quadica-purchasing')
            ], 403);
        }

        $po_id = filter_input(INPUT_POST, 'po_id', FILTER_VALIDATE_INT);
        $sku = isset($_POST['sku']) ? sanitize_text_field(wp_unslash($_POST['sku'])) : '';
        $qty_received = filter_input(INPUT_POST, 'qty_received', FILTER_VALIDATE_INT);
        $qty_change = isset($_POST['qty_change']) ? intval($_POST['qty_change']) : 0;
        $notes = isset($_POST['notes']) ? sanitize_textarea_field(wp_unslash($_POST['notes'])) : '';

        error_log(sprintf('[QPM Receiving] AJAX received - PO: %d, SKU: %s, Qty: %d, Change: %d',
            $po_id, $sku, $qty_received, $qty_change));

        if (!$po_id || !$sku || $qty_received === false) {
            wp_send_json_error([
                'message' => __('Invalid data provided.', 'quadica-purchasing')
            ], 400);
        }

        $log_id = $this->insert_log_entry([
            'po_id' => $po_id,
            'sku' => $sku,
            'qty_received' => $qty_received,
            'qty_change' => $qty_change,
            'notes' => $notes
        ]);

        if ($log_id === false) {
            wp_send_json_error([
                'message' => __('Database error occurred.', 'quadica-purchasing')
            ], 500);
        }

        error_log(sprintf('[QPM Receiving] Log entry created - ID: %d, PO: %d, SKU: %s, Change: %d',
            $log_id, $po_id, $sku, $qty_change));

        // Fire action hook for stock adjustment
        do_action('quadica_purchasing_sku_received', [
            'po_id' => $po_id,
            'sku' => $sku,
            'qty_received' => $qty_received,
            'qty_change' => $qty_change,
            'notes' => $notes
        ], $log_id);

        wp_send_json_success([
            'message' => __('Log entry created successfully.', 'quadica-purchasing'),
            'log_id' => $log_id
        ]);
    }

    /**
     * AJAX handler for fetching recent SKU logs.
     */
    public function handle_fetch_recent_logs(): void {
        try {
            error_log('[QPM Receiving] Fetch logs request received');

            $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
            error_log('[QPM Receiving] Nonce check: ' . ($nonce ? 'present' : 'missing'));

            if (!wp_verify_nonce($nonce, 'qpm_fetch_sku_logs')) {
                error_log('[QPM Receiving] Nonce verification failed');
                wp_send_json_error([
                    'message' => __('Security verification failed', 'quadica-purchasing'),
                    'code' => 'invalid_nonce'
                ]);
                return;
            }

            if (!current_user_can('manage_woocommerce')) {
                error_log('[QPM Receiving] Permission check failed');
                wp_send_json_error([
                    'message' => __('Insufficient permissions', 'quadica-purchasing'),
                    'code' => 'insufficient_permissions'
                ]);
                return;
            }

            $sku = isset($_POST['sku']) ? wc_clean(wp_unslash($_POST['sku'])) : '';
            error_log('[QPM Receiving] SKU: ' . $sku);

            if (empty($sku)) {
                error_log('[QPM Receiving] SKU is empty');
                wp_send_json_error([
                    'message' => __('SKU parameter is required', 'quadica-purchasing'),
                    'code' => 'missing_sku'
                ]);
                return;
            }

            $product_id = wc_get_product_id_by_sku($sku);
            error_log('[QPM Receiving] Product ID: ' . ($product_id ?: 'not found'));

            if (!$product_id) {
                wp_send_json_error([
                    'message' => __('Invalid SKU', 'quadica-purchasing'),
                    'code' => 'invalid_sku'
                ]);
                return;
            }

            $entries = $this->get_recent_logs($sku, 6);
            error_log('[QPM Receiving] Entries found: ' . count($entries));

            $formatted_entries = array_map(function($entry) {
                return [
                    'receive_date' => wc_format_datetime(wc_string_to_datetime($entry->receive_date)),
                    'qty_received' => wc_stock_amount($entry->qty_received)
                ];
            }, $entries);

            error_log('[QPM Receiving] Sending success response');
            wp_send_json_success([
                'data' => $formatted_entries,
                'count' => count($entries),
                'product_id' => $product_id
            ]);
        } catch (\Exception $e) {
            error_log('[QPM Receiving] Exception: ' . $e->getMessage());
            error_log('[QPM Receiving] Trace: ' . $e->getTraceAsString());
            wp_send_json_error([
                'message' => __('Server error occurred', 'quadica-purchasing'),
                'code' => 'exception',
                'debug' => $e->getMessage()
            ]);
        }
    }

    /**
     * Insert a log entry into the receiving log table.
     *
     * @param array $data Log data.
     * @return int|false Insert ID or false on failure.
     */
    private function insert_log_entry(array $data) {
        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;

        $inserted = $wpdb->insert(
            $table_name,
            [
                'po_id' => $data['po_id'],
                'sku' => $data['sku'],
                'receive_date' => current_time('mysql'),
                'qty_received' => $data['qty_received'],
                'user_id' => get_current_user_id(),
                'notes' => $data['notes'] ?? ''
            ],
            ['%d', '%s', '%s', '%d', '%d', '%s']
        );

        if (false === $inserted) {
            error_log('[QPM Receiving] Database insert failed: ' . $wpdb->last_error);
            error_log('[QPM Receiving] Failed query: ' . $wpdb->last_query);
            return false;
        }

        return $wpdb->insert_id;
    }

    /**
     * Get recent log entries for a SKU.
     *
     * @param string $sku SKU to fetch logs for.
     * @param int $limit Number of entries to fetch.
     * @return array Log entries.
     */
    private function get_recent_logs(string $sku, int $limit = 6): array {
        global $wpdb;
        $table_name = $wpdb->prefix . self::TABLE_NAME;

        $entries = $wpdb->get_results($wpdb->prepare(
            "SELECT receive_date, qty_received
            FROM {$table_name}
            WHERE sku = %s
            ORDER BY receive_date DESC
            LIMIT %d",
            $sku,
            $limit
        ));

        if ($wpdb->last_error) {
            error_log('[QPM Receiving] Database query failed: ' . $wpdb->last_error . ' for SKU: ' . $sku);
            return [];
        }

        return $entries ?? [];
    }

}
