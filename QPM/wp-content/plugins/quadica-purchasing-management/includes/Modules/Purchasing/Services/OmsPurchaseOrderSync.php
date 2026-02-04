<?php
/**
 * Synchronizes QPM Purchase Orders with the legacy OM system tables.
 *
 * When a PO is created or updated in QPM, this service syncs the data to the
 * oms_po and oms_po_items tables so the legacy Order Status Report can display
 * QPM POs in its "On PO" columns.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class OmsPurchaseOrderSync {
    /**
     * Marker prefix stored in internal_note to identify QPM-origin POs.
     */
    private const QPM_MARKER_PREFIX = 'QPM_PO_ID:';

    /**
     * Optional logger for observability.
     */
    private ?LoggingService $logger;

    /**
     * Constructor with optional logging service.
     *
     * @param LoggingService|null $logger Optional logger for debug/info output.
     */
    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger;
    }

    /**
     * Register WordPress hooks to trigger sync on PO events.
     */
    public function register_hooks(): void {
        // Sync when a PO generation is completed
        add_action('qpm_po_generation_completed', [$this, 'handle_po_generation_completed'], 10, 3);

        // Sync when items are received on a PO
        add_action('qpm_po_receiving_completed', [$this, 'handle_po_receiving_completed'], 10, 2);

        // Sync when ACF saves the PO (catches manual edits)
        add_action('acf/save_post', [$this, 'handle_acf_save_post'], 20, 1);

        // Clean up OMS records when a PO is deleted
        add_action('before_delete_post', [$this, 'handle_po_deleted'], 10, 1);
    }

    /**
     * Handle the PO generation completed hook.
     *
     * @param int   $candidate_post_id The candidate post ID.
     * @param int   $po_id             The new purchase order post ID.
     * @param array $context           Optional context data.
     */
    public function handle_po_generation_completed(int $candidate_post_id, int $po_id, array $context = []): void {
        $this->sync_purchase_order($po_id);
    }

    /**
     * Handle the receiving completed hook.
     *
     * @param int   $purchase_order_id The purchase order post ID.
     * @param array $receipts          Array of receipt records.
     */
    public function handle_po_receiving_completed(int $purchase_order_id, array $receipts): void {
        $this->sync_purchase_order($purchase_order_id);
    }

    /**
     * Handle ACF save_post to catch manual edits.
     *
     * @param int|string $post_id The post ID being saved.
     */
    public function handle_acf_save_post($post_id): void {
        // Skip if this is an autosave or revision
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Skip non-numeric or invalid post IDs
        if (!is_numeric($post_id) || (int) $post_id <= 0) {
            return;
        }

        $post_id = (int) $post_id;
        $post = get_post($post_id);

        if (!$post || $post->post_type !== 'quad_purchase_order') {
            return;
        }

        $this->sync_purchase_order($post_id);
    }

    /**
     * Handle PO deletion by removing OMS records.
     *
     * @param int $post_id The post ID being deleted.
     */
    public function handle_po_deleted(int $post_id): void {
        $post = get_post($post_id);

        if (!$post || $post->post_type !== 'quad_purchase_order') {
            return;
        }

        $this->delete_oms_records($post_id);
    }

    /**
     * Sync a QPM Purchase Order to the OMS tables.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     *
     * @return bool True if sync was successful, false otherwise.
     */
    public function sync_purchase_order(int $po_post_id): bool {
        global $wpdb;

        $post = get_post($po_post_id);
        if (!$post || $post->post_type !== 'quad_purchase_order') {
            $this->log('oms_sync_skip_invalid', ['po_post_id' => $po_post_id]);
            return false;
        }

        // Get PO metadata
        $vendor_name = $this->get_po_vendor_name($po_post_id);
        $vendor_id = $this->resolve_oms_vendor_id($vendor_name);
        $po_date = $this->get_po_date($po_post_id);
        $delivery_date = $this->get_po_delivery_date($po_post_id);
        $vendor_note = $this->get_po_vendor_note($po_post_id);
        $internal_note = self::QPM_MARKER_PREFIX . $po_post_id;
        $status = $this->get_po_status_for_oms($po_post_id);

        // Get line items
        $items = $this->get_po_items($po_post_id);

        if (empty($items)) {
            $this->log('oms_sync_skip_no_items', ['po_post_id' => $po_post_id]);
            return false;
        }

        // Check if we already have an OMS record for this QPM PO
        $existing_ponum = $this->find_existing_oms_ponum($po_post_id);

        // Start transaction
        $wpdb->query('START TRANSACTION');

        try {
            if ($existing_ponum !== null) {
                // Update existing OMS PO record
                $updated = $wpdb->update(
                    'oms_po',
                    [
                        'status' => $status,
                        'vendor_id' => $vendor_id,
                        'po_date' => $po_date,
                        'delivery_date' => $delivery_date,
                        'vendor_note' => $vendor_note,
                        'internal_note' => $internal_note,
                    ],
                    ['ponum' => $existing_ponum],
                    ['%s', '%d', '%s', '%s', '%s', '%s'],
                    ['%d']
                );

                if ($updated === false) {
                    throw new \RuntimeException('Failed to update oms_po record');
                }

                // Delete existing items and re-insert
                $wpdb->delete('oms_po_items', ['ponum' => $existing_ponum], ['%d']);
                $ponum = $existing_ponum;

                $this->log('oms_sync_updated', [
                    'po_post_id' => $po_post_id,
                    'oms_ponum' => $ponum,
                ]);
            } else {
                // Insert new OMS PO record
                $inserted = $wpdb->insert(
                    'oms_po',
                    [
                        'status' => $status,
                        'vendor_id' => $vendor_id,
                        'po_date' => $po_date,
                        'delivery_date' => $delivery_date,
                        'vendor_note' => $vendor_note,
                        'internal_note' => $internal_note,
                    ],
                    ['%s', '%d', '%s', '%s', '%s', '%s']
                );

                if ($inserted === false) {
                    throw new \RuntimeException('Failed to insert oms_po record');
                }

                $ponum = (int) $wpdb->insert_id;

                // Store the OMS ponum on the QPM post for reference
                update_post_meta($po_post_id, '_qpm_oms_ponum', $ponum);

                $this->log('oms_sync_created', [
                    'po_post_id' => $po_post_id,
                    'oms_ponum' => $ponum,
                ]);
            }

            // Insert line items
            $now = current_time('mysql');
            foreach ($items as $item) {
                $sku = $this->normalise_sku($item['sku'] ?? '');
                if ($sku === '') {
                    continue;
                }

                $order_qty = (int) ($item['order_qty'] ?? $item['quantity'] ?? $item['required_quantity'] ?? 0);
                $qty_received = (int) ($item['qty_received'] ?? 0);
                $vendor_sku = sanitize_text_field((string) ($item['vendor_sku'] ?? $sku));
                $description = sanitize_text_field((string) ($item['product_description'] ?? ''));
                $item_price = (float) ($item['vendor_price'] ?? 0);
                $projected_date = $this->format_projected_date($item['projected_receive_date'] ?? '');

                $wpdb->insert(
                    'oms_po_items',
                    [
                        'ponum' => $ponum,
                        'sku' => $sku,
                        'vendor_sku' => $vendor_sku,
                        'item_description' => $description,
                        'order_qty' => $order_qty,
                        'item_price' => $item_price,
                        'qty_received' => $qty_received,
                        'order_date' => $now,
                        'receive_date' => $qty_received > 0 ? $now : null,
                        'proj_receive_date' => $projected_date,
                    ],
                    ['%d', '%s', '%s', '%s', '%d', '%f', '%d', '%s', '%s', '%s']
                );
            }

            $wpdb->query('COMMIT');

            $this->log('oms_sync_complete', [
                'po_post_id' => $po_post_id,
                'oms_ponum' => $ponum,
                'item_count' => count($items),
            ]);

            return true;
        } catch (\Throwable $e) {
            $wpdb->query('ROLLBACK');

            $this->log('oms_sync_error', [
                'po_post_id' => $po_post_id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Delete OMS records associated with a QPM PO.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     */
    public function delete_oms_records(int $po_post_id): void {
        global $wpdb;

        $ponum = $this->find_existing_oms_ponum($po_post_id);
        if ($ponum === null) {
            return;
        }

        $wpdb->delete('oms_po_items', ['ponum' => $ponum], ['%d']);
        $wpdb->delete('oms_po', ['ponum' => $ponum], ['%d']);

        delete_post_meta($po_post_id, '_qpm_oms_ponum');

        $this->log('oms_sync_deleted', [
            'po_post_id' => $po_post_id,
            'oms_ponum' => $ponum,
        ]);
    }

    /**
     * Find existing OMS ponum for a QPM PO.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     *
     * @return int|null The OMS ponum if found, null otherwise.
     */
    private function find_existing_oms_ponum(int $po_post_id): ?int {
        global $wpdb;

        // First check if we have a stored reference
        $stored_ponum = get_post_meta($po_post_id, '_qpm_oms_ponum', true);
        if ($stored_ponum !== '' && is_numeric($stored_ponum)) {
            return (int) $stored_ponum;
        }

        // Fall back to searching by marker in internal_note
        $marker = self::QPM_MARKER_PREFIX . $po_post_id;
        $ponum = $wpdb->get_var($wpdb->prepare(
            "SELECT ponum FROM oms_po WHERE internal_note = %s LIMIT 1",
            $marker
        ));

        return $ponum !== null ? (int) $ponum : null;
    }

    /**
     * Get the vendor name from a QPM PO.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     *
     * @return string The vendor name.
     */
    private function get_po_vendor_name(int $po_post_id): string {
        // Try multiple sources for vendor name
        $vendor = '';

        // ACF field
        if (function_exists('get_field')) {
            $vendor = (string) get_field('vendor', $po_post_id);
        }

        // Meta fallbacks
        if ($vendor === '') {
            $vendor = (string) get_post_meta($po_post_id, '_qpm_po_vendor', true);
        }

        if ($vendor === '') {
            $vendor = (string) get_post_meta($po_post_id, 'vendor', true);
        }

        return trim($vendor);
    }

    /**
     * Resolve OMS vendor_id from vendor name.
     *
     * @param string $vendor_name The vendor name.
     *
     * @return int The OMS vendor_id (0 if not found).
     */
    private function resolve_oms_vendor_id(string $vendor_name): int {
        global $wpdb;

        if ($vendor_name === '') {
            return 0;
        }

        // Try exact match first
        $vendor_id = $wpdb->get_var($wpdb->prepare(
            "SELECT vendor_id FROM oms_vendors WHERE vendor_name = %s LIMIT 1",
            $vendor_name
        ));

        if ($vendor_id !== null) {
            return (int) $vendor_id;
        }

        // Try case-insensitive LIKE match
        $vendor_id = $wpdb->get_var($wpdb->prepare(
            "SELECT vendor_id FROM oms_vendors WHERE vendor_name LIKE %s LIMIT 1",
            '%' . $wpdb->esc_like($vendor_name) . '%'
        ));

        return $vendor_id !== null ? (int) $vendor_id : 0;
    }

    /**
     * Get the PO date.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     *
     * @return string Date in Y-m-d format.
     */
    private function get_po_date(int $po_post_id): string {
        // Try ACF field first
        if (function_exists('get_field')) {
            $po_date = get_field('po_date', $po_post_id);
            if ($po_date !== '' && $po_date !== null) {
                // ACF date fields may return Ymd format
                $parsed = date_create($po_date);
                if ($parsed !== false) {
                    return $parsed->format('Y-m-d');
                }
            }
        }

        // Fall back to post date
        $post = get_post($po_post_id);
        if ($post) {
            return date('Y-m-d', strtotime($post->post_date));
        }

        return date('Y-m-d');
    }

    /**
     * Get the PO expected delivery date.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     *
     * @return string Date in Y-m-d format.
     */
    private function get_po_delivery_date(int $po_post_id): string {
        // Try to calculate from lead times in items
        $items = $this->get_po_items($po_post_id);
        $max_lead_time = 0;

        foreach ($items as $item) {
            $lead_time = (int) ($item['lead_time_days'] ?? 0);
            if ($lead_time > $max_lead_time) {
                $max_lead_time = $lead_time;
            }

            // Check projected_receive_date
            $projected = $item['projected_receive_date'] ?? '';
            if ($projected !== '') {
                $parsed = date_create($projected);
                if ($parsed !== false) {
                    return $parsed->format('Y-m-d');
                }
            }
        }

        // If we have lead time, calculate from PO date
        if ($max_lead_time > 0) {
            $po_date = $this->get_po_date($po_post_id);
            $delivery = date_create($po_date);
            if ($delivery !== false) {
                $delivery->modify("+{$max_lead_time} days");
                return $delivery->format('Y-m-d');
            }
        }

        // Default: 7 days from PO date
        $po_date = $this->get_po_date($po_post_id);
        $delivery = date_create($po_date);
        if ($delivery !== false) {
            $delivery->modify('+7 days');
            return $delivery->format('Y-m-d');
        }

        return date('Y-m-d', strtotime('+7 days'));
    }

    /**
     * Get the vendor note from a QPM PO.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     *
     * @return string The vendor note.
     */
    private function get_po_vendor_note(int $po_post_id): string {
        if (function_exists('get_field')) {
            $note = (string) get_field('note_to_vendor', $po_post_id);
            if ($note !== '') {
                return $note;
            }
        }

        return (string) get_post_meta($po_post_id, '_qpm_po_notes', true);
    }

    /**
     * Get the PO status mapped to OMS format.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     *
     * @return string The OMS status (Outstanding, Received, Cancelled).
     */
    private function get_po_status_for_oms(int $po_post_id): string {
        $status = (string) get_post_meta($po_post_id, '_qpm_po_status', true);
        $status = strtolower($status);

        switch ($status) {
            case 'received':
            case 'complete':
            case 'completed':
                return 'Received';

            case 'cancelled':
            case 'canceled':
                return 'Cancelled';

            case 'generated':
            case 'pending':
            case 'ordered':
            case 'partial':
            default:
                return 'Outstanding';
        }
    }

    /**
     * Get the line items from a QPM PO.
     *
     * @param int $po_post_id The QPM purchase order post ID.
     *
     * @return array Array of line item arrays.
     */
    private function get_po_items(int $po_post_id): array {
        // Try _qpm_po_items meta first (canonical source)
        $items = get_post_meta($po_post_id, '_qpm_po_items', true);
        if (is_array($items) && !empty($items)) {
            return $items;
        }

        // Fall back to ACF repeater
        if (function_exists('get_field')) {
            $acf_items = get_field('skus', $po_post_id, false);
            if (is_array($acf_items) && !empty($acf_items)) {
                return $acf_items;
            }
        }

        return [];
    }

    /**
     * Format projected receive date for database.
     *
     * @param string $date The date string (may be Ymd or Y-m-d format).
     *
     * @return string|null Formatted date or null.
     */
    private function format_projected_date(string $date): ?string {
        if ($date === '') {
            return null;
        }

        // Handle Ymd format
        if (preg_match('/^\d{8}$/', $date)) {
            $parsed = date_create_from_format('Ymd', $date);
            if ($parsed !== false) {
                return $parsed->format('Y-m-d');
            }
        }

        // Handle other formats
        $parsed = date_create($date);
        if ($parsed !== false) {
            return $parsed->format('Y-m-d');
        }

        return null;
    }

    /**
     * Normalise and sanitise SKU strings.
     *
     * @param string $sku The SKU to normalise.
     *
     * @return string Normalised SKU.
     */
    private function normalise_sku(string $sku): string {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return sanitize_text_field($sku);
    }

    /**
     * Log a sync event.
     *
     * @param string $event   Event name.
     * @param array  $payload Event data.
     */
    private function log(string $event, array $payload): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info(sprintf('OMS[%s] %s', $event, (string) wp_json_encode($payload)));
        }
    }
}
