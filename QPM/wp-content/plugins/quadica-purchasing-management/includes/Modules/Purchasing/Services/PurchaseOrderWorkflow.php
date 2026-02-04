<?php
/**
 * Handles purchase order generation and receiving workflows.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\DatabaseService;
use QuadicaPurchasingManagement\Services\LoggingService;
use WP_Post;

class PurchaseOrderWorkflow {
    private PurchaseOrderManager $manager;

    private CandidateRepository $candidate_repository;

    private DatabaseService $database;

    private ?LoggingService $logger;

    public function __construct(
        PurchaseOrderManager $manager,
        CandidateRepository $candidate_repository,
        DatabaseService $database,
        ?LoggingService $logger = null
    ) {
        $this->manager = $manager;
        $this->candidate_repository = $candidate_repository;
        $this->database = $database;
        $this->logger = $logger;
    }

    public function process_generation_batches(): array {
        $pending_posts = $this->get_pending_generation_posts();
        if (empty($pending_posts)) {
            return [
                'created' => 0,
                'candidates_removed' => 0,
                'required_removed' => 0,
                'skipped' => 0,
            ];
        }

        $created = 0;
        $skipped = 0;
        $candidates_removed = 0;
        $required_removed = 0;

        foreach ($pending_posts as $post_id) {
            $generation_id = (int) $post_id;

            try {
                $result = $this->convert_generation_post($generation_id);
            } catch (\Throwable $exception) {
                $this->log('po_generation_exception', [
                    'generation_id' => $generation_id,
                    'message' => $exception->getMessage(),
                ]);
                error_log(sprintf('[QPM] Failed to process PO generation %d: %s', $generation_id, $exception->getMessage()));
                $this->abandon_generation_post($generation_id);
                $skipped++;
                continue;
            }

            if ($result === null) {
                $this->log('po_generation_skipped', [
                    'generation_id' => $generation_id,
                ]);
                $skipped++;
                continue;
            }

            $created++;
            $candidates_removed += $result['candidates_removed'];
            $required_removed += $result['required_removed'];
        }

        return [
            'created' => $created,
            'candidates_removed' => $candidates_removed,
            'required_removed' => $required_removed,
            'skipped' => $skipped,
        ];
    }

    /**
     * Convert a candidate grouping into a purchase order post.
     *
     * @param array<string, mixed> $context
     */
    public function generate_from_candidate(int $candidate_post_id, array $context = []): int {
        $candidate_post = get_post($candidate_post_id);
        if (!$candidate_post || $candidate_post->post_type !== 'quad_po_candidate') {
            return 0;
        }

        $vendor = (string) get_post_meta($candidate_post_id, '_qpm_candidate_vendor', true);
        $items = get_post_meta($candidate_post_id, '_qpm_candidate_items', true);
        if (!is_array($items) || empty($items)) {
            return 0;
        }
        $items = array_values($items);

        $sku_rows = $this->prepare_po_sku_rows($items);

        $timestamp = current_time('timestamp', true);
        $title = sprintf('PO %s – %s', strtoupper($vendor ?: 'MANUAL'), gmdate('Y-m-d H:i:s', $timestamp));

        $po_id = wp_insert_post([
            'post_title'  => $title,
            'post_type'   => 'quad_purchase_order',
            'post_status' => 'publish',
        ], true);

        if (!is_int($po_id) || $po_id <= 0) {
            return 0;
        }

        do_action('qpm_po_generation_started', $candidate_post_id, $po_id, $context);

        $this->persist_po_items($po_id, $sku_rows);

        update_post_meta($po_id, '_qpm_po_vendor', $vendor);
        update_post_meta($po_id, '_qpm_po_candidate', $candidate_post_id);
        update_post_meta($po_id, '_qpm_po_status', PurchaseOrderStatusService::STATUS_OUTSTANDING);
        update_post_meta($po_id, '_qpm_po_notes', sanitize_text_field($context['notes'] ?? ''));

        $pdf_stub = $this->render_pdf_stub($po_id, $items);
        if ($pdf_stub !== '') {
            update_post_meta($po_id, '_qpm_po_pdf', $pdf_stub);
        }

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $this->manager->mark_candidate_generated($item, ['po_number' => $title]);
        }

        update_post_meta($candidate_post_id, '_qpm_candidate_status', 'generated');
        wp_update_post([
            'ID' => $candidate_post_id,
            'post_status' => 'draft',
        ]);

        $this->log('po_generated', [
            'candidate_id' => $candidate_post_id,
            'po_id' => $po_id,
            'vendor' => $vendor,
            'item_count' => count($items),
        ]);

        $this->database->log_purchasing_event('po_generated', [
            'po_id' => $po_id,
            'candidate_id' => $candidate_post_id,
            'vendor' => $vendor,
        ]);

        do_action('qpm_po_generation_completed', $candidate_post_id, $po_id, $context);

        return $po_id;
    }

    /**
     * Record receipt of line items against a purchase order.
     *
     * @param array<int, array<string, mixed>> $receipts
     */
    public function receive_items(int $purchase_order_id, array $receipts): void {
        $po_post = get_post($purchase_order_id);
        if (!$po_post || $po_post->post_type !== 'quad_purchase_order') {
            return;
        }

        $receipts = array_values(array_filter($receipts, static function ($item) {
            return is_array($item) && !empty($item['sku']) && isset($item['quantity']);
        }));

        if (empty($receipts)) {
            return;
        }

        $existing = get_post_meta($purchase_order_id, '_qpm_po_receipts', true);
        if (!is_array($existing)) {
            $existing = [];
        }

        $timestamp = current_time('timestamp', true);

        foreach ($receipts as &$receipt) {
            $receipt['sku'] = sanitize_text_field((string) $receipt['sku']);
            $receipt['quantity'] = (float) $receipt['quantity'];
            $receipt['received_at'] = $timestamp;
        }
        unset($receipt);

        $merged = array_merge($existing, $receipts);
        update_post_meta($purchase_order_id, '_qpm_po_receipts', $merged);

        // Update ACF repeater fields to reflect received quantities
        // This ensures the status service can correctly calculate PO status
        $this->update_received_quantities($purchase_order_id, $receipts);

        $this->log('po_received', [
            'po_id' => $purchase_order_id,
            'items' => $receipts,
        ]);

        $this->database->log_purchasing_event('po_received', [
            'po_id' => $purchase_order_id,
            'items' => $receipts,
        ]);

        do_action('qpm_po_receiving_completed', $purchase_order_id, $receipts);

        // Trigger status recalculation after receiving items
        // This will update _qpm_po_status based on the new qty_received values
        do_action('acf/save_post', $purchase_order_id);
    }

    /**
     * Update ACF repeater field qty_received values based on receipt records.
     *
     * This method aggregates all receipts (both historical and new) for each SKU
     * and updates the corresponding line item's qty_received field in the ACF repeater.
     *
     * CRITICAL: Uses raw field access (formatted=false) for CLI compatibility and updates
     * via field key (field_po_details_skus) to prevent data loss when field structure changes.
     * All existing row data must be explicitly preserved to prevent order_qty zeroing.
     *
     * @param int $purchase_order_id PO post ID.
     * @param array<int, array<string, mixed>> $new_receipts New receipts being recorded.
     */
    private function update_received_quantities(int $purchase_order_id, array $new_receipts): void {
        if (!function_exists('get_field') || !function_exists('update_field')) {
            return;
        }

        // Get all receipts (historical + new) to calculate total received per SKU
        $all_receipts = get_post_meta($purchase_order_id, '_qpm_po_receipts', true);
        if (!is_array($all_receipts)) {
            $all_receipts = [];
        }

        // Aggregate total received quantity per SKU
        $received_by_sku = [];
        foreach ($all_receipts as $receipt) {
            if (!is_array($receipt) || empty($receipt['sku'])) {
                continue;
            }

            $sku = (string) $receipt['sku'];
            $qty = (float) ($receipt['quantity'] ?? 0);

            if (!isset($received_by_sku[$sku])) {
                $received_by_sku[$sku] = 0.0;
            }
            $received_by_sku[$sku] += $qty;
        }

        // Get ACF repeater data (raw format for CLI compatibility)
        $skus = get_field('skus', $purchase_order_id, false);
        if (!is_array($skus)) {
            return;
        }

        // Update qty_received for matching SKUs while EXPLICITLY preserving ALL other fields
        // This is critical: ACF repeaters are fragile - if we don't pass back ALL fields,
        // they get zeroed/lost when update_field() runs.
        $updated = false;
        foreach ($skus as $index => &$sku_row) {
            if (!is_array($sku_row)) {
                continue;
            }

            // Get SKU from row (handle both field name and field key)
            $row_sku = '';
            if (isset($sku_row['sku'])) {
                $row_sku = (string) $sku_row['sku'];
            } elseif (isset($sku_row['field_po_details_sku'])) {
                $row_sku = (string) $sku_row['field_po_details_sku'];
            }

            if ($row_sku === '' || !isset($received_by_sku[$row_sku])) {
                continue;
            }

            // Update qty_received - ACF will preserve other fields because we're passing
            // the complete $sku_row array back with all its existing keys/values intact
            if (isset($sku_row['qty_received'])) {
                $sku_row['qty_received'] = $received_by_sku[$row_sku];
                $updated = true;
            } elseif (isset($sku_row['field_po_details_qty_received'])) {
                $sku_row['field_po_details_qty_received'] = $received_by_sku[$row_sku];
                $updated = true;
            }
        }
        unset($sku_row);

        // Save updated repeater data using field KEY (not name) to prevent data loss
        // Per ACF docs: using field key ensures rows are properly matched even if
        // field names change or collide across field groups
        if ($updated) {
            update_field('field_po_details_skus', $skus, $purchase_order_id);
        }
    }

    /**
     * Retrieve normalised purchase order line items for display or print workflows.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_purchase_order_item_rows(int $purchase_order_id): array {
        $po_post = get_post($purchase_order_id);
        if (!$po_post instanceof WP_Post || $po_post->post_type !== 'quad_purchase_order') {
            return [];
        }

        $items = get_post_meta($purchase_order_id, '_qpm_po_items', true);

        if (!is_array($items) || empty($items)) {
            $acf_items = function_exists('get_field') ? get_field('skus', $purchase_order_id, false) : null;
            $items = is_array($acf_items) ? $acf_items : [];
        }

        if (empty($items)) {
            return [];
        }

        $rows = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $sku = sanitize_text_field((string) ($item['sku'] ?? ''));
            if ($sku === '') {
                continue;
            }

            $order_qty = isset($item['order_qty']) ? (float) $item['order_qty'] : null;
            if ($order_qty === null) {
                $order_qty = isset($item['required_quantity']) ? (float) $item['required_quantity'] : (float) ($item['quantity'] ?? 0);
            }

            if ($order_qty <= 0) {
                continue;
            }

            $vendor_price = isset($item['vendor_price']) ? (float) $item['vendor_price'] : 0.0;
            $qty_received = isset($item['qty_received']) ? max(0.0, (float) $item['qty_received']) : 0.0;
            $outstanding_balance = isset($item['outstanding_balance'])
                ? max(0.0, (float) $item['outstanding_balance'])
                : max(0.0, $order_qty - $qty_received);

            $line_total = isset($item['line_total'])
                ? (float) $item['line_total']
                : round($order_qty * $vendor_price, 4);

            $rows[] = [
                'sku' => $this->normalise_sku($sku),
                'product_description' => sanitize_text_field((string) ($item['product_description'] ?? '')),
                'order_qty' => $order_qty,
                'quantity' => $order_qty,
                'required_quantity' => isset($item['required_quantity']) ? (float) $item['required_quantity'] : $order_qty,
                'vendor_price' => $vendor_price,
                'vendor_sku' => sanitize_text_field((string) ($item['vendor_sku'] ?? '')),
                'notes' => isset($item['notes']) ? sanitize_textarea_field((string) $item['notes']) : '',
                'line_total' => round($line_total, 4),
                'qty_received' => $qty_received,
                'outstanding_balance' => $outstanding_balance,
                'lead_time_days' => isset($item['lead_time_days']) ? (int) $item['lead_time_days'] : null,
                'projected_receive_date' => sanitize_text_field((string) ($item['projected_receive_date'] ?? '')),
            ];
        }

        return $rows;
    }

    /**
     * Normalise purchase order items so the ACF repeater reflects generated SKUs.
     *
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function prepare_po_sku_rows(array $items): array {
        $rows = [];
        $now = time();

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $sku = $this->normalise_sku($item['sku'] ?? '');
            if ($sku === '') {
                continue;
            }

            $order_qty = isset($item['required_quantity']) ? (float) $item['required_quantity'] : (float) ($item['order_qty'] ?? ($item['quantity'] ?? 0));
            if ($order_qty < 0) {
                $order_qty = 0.0;
            }

            $vendor_price = isset($item['vendor_price']) ? max(0.0, (float) $item['vendor_price']) : 0.0;
            $qty_received = isset($item['qty_received']) ? max(0.0, (float) $item['qty_received']) : 0.0;
            $lead_time = isset($item['lead_time_days']) ? (int) $item['lead_time_days'] : null;

            $projected_receive_date = '';
            if (!empty($item['projected_receive_date'])) {
                $projected_receive_date = preg_replace('/[^0-9]/', '', (string) $item['projected_receive_date']);
            } elseif ($lead_time !== null && $lead_time > 0) {
                $projected_receive_date = gmdate('Ymd', $now + ($lead_time * DAY_IN_SECONDS));
            }

            $outstanding_balance = isset($item['outstanding_balance'])
                ? max(0.0, (float) $item['outstanding_balance'])
                : max(0.0, $order_qty - $qty_received);

            $line_total = isset($item['line_total'])
                ? (float) $item['line_total']
                : round($order_qty * $vendor_price, 4);

            $rows[] = [
                'sku' => $sku,
                'product_description' => sanitize_text_field((string) ($item['product_description'] ?? '')),
                'order_qty' => $order_qty,
                'required_quantity' => $order_qty,
                'quantity' => $order_qty,
                'qty_received' => $qty_received,
                'outstanding_balance' => $outstanding_balance,
                'projected_receive_date' => $projected_receive_date,
                'vendor_sku' => sanitize_text_field((string) ($item['vendor_sku'] ?? '')),
                'vendor_price' => $vendor_price,
                'notes' => isset($item['notes']) ? sanitize_textarea_field((string) $item['notes']) : '',
                'line_total' => round($line_total, 4),
            ];
        }

        return $rows;
    }

    /**
     * Persist SKU rows to both ACF repeater and associated meta for backups.
     *
     * @param array<int, array<string, mixed>> $skus
     */
    private function persist_po_items(int $po_id, array $skus): void {
        $skus = array_values(array_filter($skus, static function ($row) {
            return is_array($row) && !empty($row['sku']);
        }));

        $total = $this->calculate_po_total($skus);

        $acf_ready = function_exists('update_field') && did_action('acf/init');

        if ($acf_ready) {
            $updated = update_field('field_po_details_skus', $skus, $po_id);

            if ($updated === false) {
                $this->log('acf_update_failed', [
                    'po_id' => $po_id,
                    'field' => 'field_po_details_skus',
                ]);
                $acf_ready = false;
            }
        }

        if (!$acf_ready) {
            $this->write_acf_repeater_meta($po_id, 'skus', $skus);
        }

        update_post_meta($po_id, '_qpm_po_items', $skus);
        update_post_meta($po_id, '_previous_skus_data', $skus);

        if ($acf_ready && function_exists('update_field')) {
            update_field('field_po_total', $total, $po_id);
        } else {
            update_post_meta($po_id, 'po_total', $total);
        }
    }

    /**
     * Persist repeater-style meta rows when ACF helpers are unavailable.
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function write_acf_repeater_meta(int $post_id, string $field_name, array $rows): void {
        global $wpdb;

        if (!is_array($rows)) {
            $rows = [];
        }

        $like = $wpdb->esc_like($field_name . '_') . '%';
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s",
                $post_id,
                $like
            )
        );

        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                continue;
            }

            foreach ($row as $key => $value) {
                $meta_key = sprintf('%s_%d_%s', $field_name, $index, sanitize_key($key));
                update_post_meta($post_id, $meta_key, $value);
            }
        }

        update_post_meta($post_id, $field_name, count($rows));
    }

    /**
     * Calculate the purchase order total from the SKU repeater rows.
     *
     * @param array<int, array<string, mixed>> $skus
     */
    private function calculate_po_total(array $skus): float {
        $total = 0.0;

        foreach ($skus as $row) {
            if (!is_array($row)) {
                continue;
            }

            $total += (float) ($row['line_total'] ?? 0);
        }

        return round($total, 4);
    }

    private function normalise_sku(?string $sku): string {
        if (!is_string($sku)) {
            return '';
        }

        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return strtoupper(preg_replace('/\s+/', '', $sku));
    }

    /**
     * Stage PO generation batches grouped by vendor.
     *
     * @param array<int, int> $candidate_ids
     *
     * @return array{created:int,assigned_count:int,selected_count:int,missing_vendor:array<int,int>,errors:array<int,string>,batch_ids:array<int,int>}
     */
    public function stage_generation_batches(array $candidate_ids): array {
        $candidate_ids = array_values(array_unique(array_map('absint', $candidate_ids)));

        $selected_count = count($candidate_ids);

        if ($selected_count === 0) {
            return [
                'created' => 0,
                'assigned_count' => 0,
                'selected_count' => 0,
                'missing_vendor' => [],
                'errors' => [],
                'batch_ids' => [],
            ];
        }

        $this->discard_pending_generation_posts();

        $grouped = [];
        $missing_vendor = [];

        foreach ($candidate_ids as $candidate_id) {
            $post = get_post($candidate_id);
            if (!$post instanceof \WP_Post || $post->post_type !== 'quad_po_candidate') {
                continue;
            }

            if (!$this->candidate_is_included($candidate_id)) {
                continue;
            }

            $vendor_display = '';
            if (function_exists('get_field')) {
                $field_value = get_field('vendor', $candidate_id);
                if (is_string($field_value)) {
                    $vendor_display = trim($field_value);
                }
            }

            $vendor_meta = trim((string) get_post_meta($candidate_id, '_qpm_candidate_vendor', true));
            if ($vendor_display === '') {
                $vendor_display = trim((string) get_post_meta($candidate_id, 'vendor', true));
            }

            $vendor_lookup = $vendor_meta !== '' ? $vendor_meta : $vendor_display;

            if ($vendor_lookup === '' || strcasecmp($vendor_lookup, 'manual') === 0) {
                $missing_vendor[] = $candidate_id;
                continue;
            }

            $vendor_key = strtolower(preg_replace('/\s+/', ' ', $vendor_lookup));
            if (!isset($grouped[$vendor_key])) {
                $grouped[$vendor_key] = [
                    'name' => $vendor_display !== '' ? $vendor_display : $vendor_lookup,
                    'lookup' => $vendor_lookup,
                    'candidates' => [],
                ];
            }

            if ($grouped[$vendor_key]['name'] === '' && $vendor_display !== '') {
                $grouped[$vendor_key]['name'] = $vendor_display;
            }

            if ($grouped[$vendor_key]['lookup'] === '' && $vendor_lookup !== '') {
                $grouped[$vendor_key]['lookup'] = $vendor_lookup;
            }

            $grouped[$vendor_key]['candidates'][] = $candidate_id;
        }

        $created_batches = [];
        $errors = [];
        $assigned_count = 0;
        $timestamp = current_time('timestamp', true);

        foreach ($grouped as $vendor_key => $group) {
            $vendor_name = $group['name'];
            $vendor_lookup = $group['lookup'] ?? $vendor_name;
            $ids = $group['candidates'];

            // Resolve vendor details to get the actual display name from vendor post
            $resolved_details = $this->resolve_vendor_details($vendor_name, $vendor_lookup);
            $resolved_vendor_name = !empty($resolved_details['vendor_name']) ? $resolved_details['vendor_name'] : $vendor_name;

            $title = sprintf(
                __('PO Draft – %1$s – %2$s', 'quadica-purchasing'),
                strtoupper($resolved_vendor_name !== '' ? $resolved_vendor_name : __('Manual', 'quadica-purchasing')),
                gmdate('Y-m-d H:i:s', $timestamp)
            );

            $post_id = wp_insert_post([
                'post_title' => $title,
                'post_type' => 'quad_po_generation',
                'post_status' => 'draft',
            ], true);

            if (!is_int($post_id) || $post_id <= 0) {
                $errors[] = $resolved_vendor_name;
                continue;
            }

            update_post_meta($post_id, '_qpm_generation_vendor', $resolved_vendor_name);
            update_post_meta($post_id, '_qpm_generation_vendor_lookup', $vendor_lookup);
            update_post_meta($post_id, '_qpm_generation_candidate_ids', array_map('intval', $ids));
            update_post_meta($post_id, '_qpm_generation_status', 'pending');
            update_post_meta($post_id, '_qpm_generation_created', $timestamp);

            $this->populate_generation_acf_fields($post_id, $resolved_vendor_name, $vendor_lookup, $ids);

            $items = [];
            foreach ($ids as $candidate_id) {
                $raw_items = get_post_meta($candidate_id, '_qpm_candidate_items', true);
                if (!is_array($raw_items)) {
                    $raw_items = [];
                }

                $items[$candidate_id] = $this->sanitise_candidate_items($raw_items);

                update_post_meta($candidate_id, '_qpm_candidate_generation_id', $post_id);
                update_post_meta($candidate_id, '_qpm_candidate_generation_pending', 1);
            }

            update_post_meta($post_id, '_qpm_generation_items', $items);

            $created_batches[] = $post_id;
            $assigned_count += count($ids);
        }

        return [
            'created' => count($created_batches),
            'assigned_count' => $assigned_count,
            'selected_count' => $selected_count,
            'missing_vendor' => $missing_vendor,
            'errors' => $errors,
            'batch_ids' => $created_batches,
        ];
    }

    private function populate_generation_acf_fields(int $post_id, string $vendor_name, string $vendor_lookup, array $candidate_ids): void {
        $details = $this->resolve_vendor_details($vendor_name, $vendor_lookup);
        // Use the resolved vendor name if found, otherwise fall back to passed-in name
        $details['vendor'] = !empty($details['vendor_name']) ? $details['vendor_name'] : $vendor_name;

        $field_map = [
            'field_po_generation_vendor' => ['meta' => 'vendor', 'multiline' => false],
            'field_generate_vendor_address' => ['meta' => 'vendor_address', 'multiline' => true],
            'field_generate_contact_name' => ['meta' => 'contact_name', 'multiline' => false],
            'field_generate_vendor_email' => ['meta' => 'vendor_email', 'multiline' => false],
            'field_generate_ship_via' => ['meta' => 'ship_via', 'multiline' => false],
            'field_generate_terms' => ['meta' => 'terms', 'multiline' => false],
            'field_generate_notes_to_the_vendor' => ['meta' => 'notes_to_the_vendor', 'multiline' => true],
            'field_generate_internal_notes' => ['meta' => 'internal_notes', 'multiline' => true],
        ];

        foreach ($field_map as $field_key => $config) {
            $meta_key = $config['meta'];
            $multiline = (bool) $config['multiline'];
            $value = $details[$meta_key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            $this->set_acf_field($field_key, $meta_key, $value, $post_id, $multiline);
        }

        if (!empty($details['vendor_post_id'])) {
            update_post_meta($post_id, '_qpm_generation_vendor_id', (int) $details['vendor_post_id']);
        }

        update_post_meta($post_id, '_qpm_generation_candidate_count', count($candidate_ids));
    }

    private function resolve_vendor_details(string $vendor_name, string $vendor_lookup): array {
        $details = [
            'vendor_post_id' => null,
            'vendor_name' => '',
            'vendor_address' => '',
            'contact_name' => '',
            'vendor_email' => '',
            'ship_via' => '',
            'terms' => 'none',
            'notes_to_the_vendor' => '',
            'internal_notes' => '',
        ];

        $vendor_display = trim($vendor_name);
        $vendor_lookup = trim($vendor_lookup);

        $search_terms = array_unique(array_filter([
            $vendor_lookup,
            $vendor_display,
            sanitize_text_field($vendor_lookup),
            sanitize_text_field($vendor_display),
        ], static function ($value) {
            return is_string($value) && $value !== '' && strcasecmp($value, 'manual') !== 0;
        }));

        $vendor_post = null;
        foreach ($search_terms as $term) {
            $vendor_post = $this->find_vendor_post_by_name($term);
            if ($vendor_post instanceof WP_Post) {
                break;
            }
        }

        if (!$vendor_post instanceof WP_Post) {
            return $details;
        }

        $details['vendor_post_id'] = $vendor_post->ID;

        // Get the actual vendor display name from the vendor post
        $resolved_vendor_name = get_post_meta($vendor_post->ID, 'vendor_name', true);
        if (is_string($resolved_vendor_name) && $resolved_vendor_name !== '') {
            $details['vendor_name'] = $resolved_vendor_name;
        }

        $address = $this->format_vendor_address($vendor_post->ID);
        if ($address !== '') {
            $details['vendor_address'] = $address;
        }

        $contact = get_post_meta($vendor_post->ID, 'po_contact_name', true);
        if (is_string($contact) && $contact !== '') {
            $details['contact_name'] = $contact;
        }

        $email = get_post_meta($vendor_post->ID, 'po_email', true);
        if (is_string($email) && $email !== '') {
            $details['vendor_email'] = $email;
        }

        $ship_via = get_post_meta($vendor_post->ID, 'default_shipping_method', true);
        if (is_string($ship_via) && $ship_via !== '') {
            $details['ship_via'] = $ship_via;
        }

        $terms = get_post_meta($vendor_post->ID, 'terms', true);
        if (is_string($terms) && $terms !== '') {
            $details['terms'] = $this->map_generation_terms($terms);
        }

        return $details;
    }

    private function set_acf_field(string $field_key, string $meta_name, $value, int $post_id, bool $multiline = false): void {
        if (is_string($value)) {
            $value = $multiline ? sanitize_textarea_field($value) : sanitize_text_field($value);
        }

        if (function_exists('update_field')) {
            update_field($field_key, $value, $post_id);
            return;
        }

        update_post_meta($post_id, $meta_name, $value);
        update_post_meta($post_id, '_' . $meta_name, $field_key);
    }

    private function find_vendor_post_by_name(string $vendor_name): ?WP_Post {
        $vendor_name = trim($vendor_name);
        if ($vendor_name === '') {
            return null;
        }

        $args = [
            'post_type' => 'quad_vendor',
            'post_status' => ['publish'],
            'numberposts' => 1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => 'vendor_name',
                    'value' => $vendor_name,
                    'compare' => '=',
                ],
            ],
        ];

        $ids = get_posts($args);
        if (!empty($ids)) {
            return get_post((int) $ids[0]);
        }

        $args['meta_query'][0]['compare'] = 'LIKE';
        $ids = get_posts($args);
        if (!empty($ids)) {
            return get_post((int) $ids[0]);
        }

        // Search by vendor_slug ACF field (handles case where slug like "future" is passed)
        $slug_args = [
            'post_type' => 'quad_vendor',
            'post_status' => ['publish'],
            'numberposts' => 1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => 'vendor_slug',
                    'value' => $vendor_name,
                    'compare' => '=',
                ],
            ],
        ];
        $slug_ids = get_posts($slug_args);
        if (!empty($slug_ids)) {
            return get_post((int) $slug_ids[0]);
        }

        $slug = sanitize_title($vendor_name);
        if ($slug !== '') {
            $slug_posts = get_posts([
                'post_type' => 'quad_vendor',
                'post_status' => ['publish'],
                'numberposts' => 1,
                'fields' => 'ids',
                'name' => $slug,
            ]);

            if (!empty($slug_posts)) {
                return get_post((int) $slug_posts[0]);
            }
        }

        $search = get_posts([
            'post_type' => 'quad_vendor',
            'post_status' => ['publish'],
            'numberposts' => 1,
            'fields' => 'ids',
            's' => $vendor_name,
        ]);

        if (!empty($search)) {
            return get_post((int) $search[0]);
        }

        return null;
    }

    private function format_vendor_address(int $vendor_post_id): string {
        $line1 = (string) get_post_meta($vendor_post_id, 'address', true);
        $city = (string) get_post_meta($vendor_post_id, 'city', true);
        $state = (string) get_post_meta($vendor_post_id, 'state', true);
        $postal = (string) get_post_meta($vendor_post_id, 'postal_code', true);
        $country = (string) get_post_meta($vendor_post_id, 'country', true);

        $segments = [];
        if ($line1 !== '') {
            $segments[] = $line1;
        }

        $city_state = '';
        if ($city !== '' && $state !== '') {
            $city_state = sprintf('%s, %s', $city, $state);
        } elseif ($city !== '') {
            $city_state = $city;
        } elseif ($state !== '') {
            $city_state = $state;
        }

        if ($postal !== '') {
            $city_state = trim($city_state === '' ? $postal : $city_state . ' ' . $postal);
        }

        if ($city_state !== '') {
            $segments[] = $city_state;
        }

        if ($country !== '') {
            $segments[] = $country;
        }

        $segments = array_map('trim', $segments);
        $segments = array_filter($segments, static function ($segment) {
            return $segment !== '';
        });

        if (empty($segments)) {
            return '';
        }

        return implode("\n", $segments);
    }

    /**
     * Get individual vendor address fields.
     *
     * @param int $vendor_post_id The vendor post ID.
     *
     * @return array<string, string> Array with keys: address, city, state, postal_code, country.
     */
    private function get_vendor_address_fields(int $vendor_post_id): array {
        $defaults = [
            'address'     => '',
            'city'        => '',
            'state'       => '',
            'postal_code' => '',
            'country'     => '',
        ];

        if ($vendor_post_id <= 0) {
            return $defaults;
        }

        return [
            'address'     => (string) get_post_meta($vendor_post_id, 'address', true),
            'city'        => (string) get_post_meta($vendor_post_id, 'city', true),
            'state'       => (string) get_post_meta($vendor_post_id, 'state', true),
            'postal_code' => (string) get_post_meta($vendor_post_id, 'postal_code', true),
            'country'     => (string) get_post_meta($vendor_post_id, 'country', true),
        ];
    }

    private function map_generation_terms(string $terms): string {
        $normalised = strtolower(preg_replace('/[^a-z0-9]/', '', $terms));

        return match ($normalised) {
            'net30' => 'Net 30',
            'net60' => 'Net 60',
            'prepaid' => 'Prepaid',
            default => $terms,
        };
    }

    /**
     * Retrieve IDs for pending PO generation batches.
     *
     * @return array<int, int>
     */
    public function get_pending_generation_posts(): array {
        $posts = get_posts([
            'post_type' => 'quad_po_generation',
            'post_status' => ['draft'],
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => '_qpm_generation_status',
                    'value' => 'pending',
                    'compare' => '=',
                ],
            ],
        ]);

        if (empty($posts)) {
            return [];
        }

        return array_map('intval', $posts);
    }

    /**
     * Remove pending generation batches and release their candidate associations.
     */
    public function discard_pending_generation_posts(): int {
        $pending = $this->get_pending_generation_posts();
        if (empty($pending)) {
            return 0;
        }

        foreach ($pending as $post_id) {
            $this->abandon_generation_post((int) $post_id);
        }

        return count($pending);
    }

    private function abandon_generation_post(int $post_id): void {
        $candidate_ids = get_post_meta($post_id, '_qpm_generation_candidate_ids', true);
        if (is_array($candidate_ids)) {
            foreach ($candidate_ids as $candidate_id) {
                $candidate_id = (int) $candidate_id;
                delete_post_meta($candidate_id, '_qpm_candidate_generation_id');
                delete_post_meta($candidate_id, '_qpm_candidate_generation_pending');
            }
        }

        wp_delete_post($post_id, true);
    }

    /**
     * Simple placeholder PDF generator – stores JSON payload for later rendering.
     *
     * @param array<int, array<string, mixed>> $items
     */
    private function render_pdf_stub(int $po_id, array $items): string {
        $payload = [
            'po_id' => $po_id,
            'generated_at' => current_time('mysql', true),
            'items' => $items,
        ];

        return wp_json_encode($payload);
    }

    public function candidate_is_included(int $candidate_id): bool {
        if (function_exists('get_field')) {
            $acf_value = get_field('include_on_po', $candidate_id);
            if ($acf_value !== null) {
                return (bool) $acf_value;
            }
        }

        $flag = get_post_meta($candidate_id, 'include_on_po', true);
        if ($this->is_truthy_meta($flag)) {
            return true;
        }

        $fallback = get_post_meta($candidate_id, '_qpm_candidate_include_on_po', true);

        return $this->is_truthy_meta($fallback);
    }

    /**
     * @param mixed $value
     */
    private function is_truthy_meta($value): bool {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        if (is_string($value)) {
            return $value === '1' || strtolower($value) === 'yes';
        }

        return false;
    }

    /**
     * @param array<int, mixed> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function convert_generation_post(int $generation_post_id): ?array {
        $post = get_post($generation_post_id);
        if (!$post instanceof WP_Post || $post->post_type !== 'quad_po_generation') {
            return null;
        }

        $vendor = (string) get_post_meta($generation_post_id, '_qpm_generation_vendor', true);
        if ($vendor === '') {
            return null;
        }

        $items_map = get_post_meta($generation_post_id, '_qpm_generation_items', true);
        if (!is_array($items_map) || empty($items_map)) {
            return null;
        }

        $purchase_order_id = wp_insert_post([
            'post_title' => sprintf(__('PO %1$s – %2$s', 'quadica-purchasing'), strtoupper($vendor), gmdate('Y-m-d H:i:s')),
            'post_type' => 'quad_purchase_order',
            'post_status' => 'publish',
        ], true);

        if (!is_int($purchase_order_id) || $purchase_order_id <= 0) {
            return null;
        }

        $vendor_lookup = (string) get_post_meta($generation_post_id, '_qpm_generation_vendor_lookup', true);
        $this->apply_generation_metadata_to_po($generation_post_id, $purchase_order_id, $vendor, $vendor_lookup);

        $raw_items = [];
        $candidate_ids = [];
        $sku_keys = [];

        foreach ($items_map as $candidate_id => $items) {
            $candidate_id = (int) $candidate_id;
            $candidate_ids[] = $candidate_id;

            $candidate_items = $this->candidate_repository->get_candidate_items($candidate_id);
            if (is_array($candidate_items) && !empty($candidate_items)) {
                $items = $candidate_items;
            }

            if (!is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $sku = $this->normalise_sku($item['sku'] ?? '');
                if ($sku === '') {
                    continue;
                }

                $order_qty = isset($item['required_quantity']) ? (float) $item['required_quantity'] : (float) ($item['order_qty'] ?? 0);
                $vendor_price = isset($item['vendor_price']) ? (float) $item['vendor_price'] : 0.0;
                $lead_time = isset($item['lead_time_days']) ? (int) $item['lead_time_days'] : 0;

                $raw_items[] = [
                    'sku' => $sku,
                    'product_description' => $item['product_description'] ?? '',
                    'required_quantity' => $order_qty,
                    'qty_received' => 0,
                    'outstanding_balance' => $order_qty,
                    'lead_time_days' => $lead_time,
                    'vendor_sku' => $item['vendor_sku'] ?? '',
                    'vendor_price' => $vendor_price,
                    'line_total' => round($order_qty * $vendor_price, 4),
                    'notes' => $item['notes'] ?? '',
                ];
            }
        }

        $skus = $this->prepare_po_sku_rows($raw_items);
        $this->persist_po_items($purchase_order_id, $skus);
        update_post_meta($purchase_order_id, '_qpm_po_status', PurchaseOrderStatusService::STATUS_OUTSTANDING);
        update_post_meta($purchase_order_id, '_qpm_po_vendor', $vendor);

        $candidate_ids = array_unique(array_filter($candidate_ids));

        // Build SKU => quantity map for reducing backlog by ordered amounts
        $sku_quantities = [];
        foreach ($skus as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sku = $row['sku'] ?? '';
            $qty = (int) ($row['order_qty'] ?? $row['required_quantity'] ?? 0);
            if ($sku !== '' && $qty > 0) {
                $sku_quantities[$sku] = ($sku_quantities[$sku] ?? 0) + $qty;
            }
        }

        $candidates_removed = $this->cleanup_candidates($candidate_ids);
        $required_removed = $this->reduce_required_skus($sku_quantities);

        $this->abandon_generation_post($generation_post_id);

        // Fire generation completed action for OMS sync and other integrations
        do_action('qpm_po_generation_completed', $generation_post_id, $purchase_order_id, [
            'source' => 'batch_generation',
            'vendor' => $vendor,
        ]);

        return [
            'po_id' => $purchase_order_id,
            'candidates_removed' => $candidates_removed,
            'required_removed' => $required_removed,
        ];
    }

    private function apply_generation_metadata_to_po(int $generation_post_id, int $po_id, string $vendor, string $vendor_lookup): void {
        $po_number = $po_id;
        $po_date = gmdate('Ymd');

        $ship_via = function_exists('get_field') ? (string) get_field('ship_via', $generation_post_id) : '';
        $notes_to_vendor = function_exists('get_field') ? (string) get_field('notes_to_the_vendor', $generation_post_id) : '';
        $internal_notes = function_exists('get_field') ? (string) get_field('internal_notes', $generation_post_id) : '';
        $contact_name = function_exists('get_field') ? (string) get_field('contact_name', $generation_post_id) : '';
        $vendor_email = function_exists('get_field') ? (string) get_field('vendor_email', $generation_post_id) : '';
        $terms = function_exists('get_field') ? (string) get_field('terms', $generation_post_id) : '';

        // Get individual address fields from vendor post
        $vendor_id = (int) get_post_meta($generation_post_id, '_qpm_generation_vendor_id', true);
        $address_fields = $this->get_vendor_address_fields($vendor_id);

        $this->set_acf_field('field_po_details_po', 'po', $po_number, $po_id);
        $this->set_acf_field('field_po_details_po_date', 'po_date', $po_date, $po_id);
        $this->set_acf_field('field_po_status', 'status', 'Outstanding', $po_id);
        $this->set_acf_field('field_po_details_vendor', 'vendor', $vendor, $po_id);

        // Set individual address fields from vendor
        $this->set_acf_field('field_po_details_vendor_address', 'vendor_address', $address_fields['address'], $po_id);
        $this->set_acf_field('field_po_details_vendor_city', 'vendor_city', $address_fields['city'], $po_id);
        $this->set_acf_field('field_po_details_vendor_state', 'vendor_state', $address_fields['state'], $po_id);
        $this->set_acf_field('field_po_details_vendor_postal_code', 'vendor_postal_code', $address_fields['postal_code'], $po_id);
        $this->set_acf_field('field_po_details_vendor_country', 'vendor_country', $address_fields['country'], $po_id);

        $this->set_acf_field('field_po_details_contact_name', 'contact_name', $contact_name, $po_id);
        $this->set_acf_field('field_po_details_vendor_email', 'vendor_email', $vendor_email, $po_id);
        $this->set_acf_field('field_po_details_ship_via', 'ship_via', $ship_via, $po_id);
        $this->set_acf_field('field_po_details_terms', 'terms', $terms, $po_id);
        $this->set_acf_field('field_po_details_note_to_vendor', 'note_to_vendor', $notes_to_vendor, $po_id, true);
        $this->set_acf_field('field_po_details_internal_notes', 'internal_notes', $internal_notes, $po_id, true);

        // Store formatted address for backwards compatibility (used by printable PO)
        $vendor_address = $this->format_vendor_address($vendor_id);
        if ($vendor_address !== '') {
            update_post_meta($po_id, '_qpm_po_vendor_address', sanitize_textarea_field($vendor_address));
        }

        if ($contact_name !== '') {
            update_post_meta($po_id, '_qpm_po_contact_name', sanitize_text_field($contact_name));
        }

        if ($vendor_email !== '') {
            update_post_meta($po_id, '_qpm_po_vendor_email', sanitize_email($vendor_email));
        }

        if ($terms !== '') {
            update_post_meta($po_id, '_qpm_po_terms', sanitize_text_field($terms));
        }

        update_post_meta($po_id, '_qpm_po_generation_source', $generation_post_id);
        if ($vendor_lookup !== '') {
            update_post_meta($po_id, '_qpm_po_vendor_lookup', sanitize_text_field($vendor_lookup));
        }

        $vendor_id = (int) get_post_meta($generation_post_id, '_qpm_generation_vendor_id', true);
        if ($vendor_id > 0) {
            update_post_meta($po_id, '_qpm_po_vendor_id', $vendor_id);
        }
    }

    private function cleanup_candidates(array $candidate_ids): int {
        $removed = 0;

        foreach ($candidate_ids as $candidate_id) {
            delete_post_meta($candidate_id, '_qpm_candidate_generation_id');
            delete_post_meta($candidate_id, '_qpm_candidate_generation_pending');

            if (wp_delete_post($candidate_id, true)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Reduce required SKU backlog by the quantities ordered on the PO.
     *
     * Previously this cleared the entire backlog for each SKU. Now it reduces
     * by only the ordered quantity, preserving any remaining requirement for
     * future candidates (supports partial ordering).
     *
     * @param array<string, int> $sku_quantities Map of SKU => ordered quantity.
     *
     * @return int Number of SKUs processed.
     */
    private function reduce_required_skus(array $sku_quantities): int {
        $processed = 0;

        foreach ($sku_quantities as $sku => $quantity) {
            $normalised = $this->normalise_sku($sku);
            if ($normalised === '' || $quantity <= 0) {
                continue;
            }

            // Use the manager's reduce method which fires backlog update events
            $this->manager->mark_candidate_generated([
                'sku' => $normalised,
                'order_qty' => $quantity,
            ], [
                'reason' => 'po_generated_batch',
            ]);
            $processed++;
        }

        return $processed;
    }

    private function sanitise_candidate_items(array $items): array {
        $sanitised = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $sanitised_item = [];
            foreach ($item as $key => $value) {
                $key = sanitize_key((string) $key);

                if (is_string($value)) {
                    $sanitised_item[$key] = sanitize_text_field($value);
                } elseif (is_numeric($value)) {
                    $sanitised_item[$key] = 0 + $value;
                } elseif (is_array($value)) {
                    $sanitised_item[$key] = array_map(static function ($inner) {
                        if (is_string($inner)) {
                            return sanitize_text_field($inner);
                        }
                        if (is_numeric($inner)) {
                            return 0 + $inner;
                        }

                        return $inner;
                    }, $value);
                } else {
                    $sanitised_item[$key] = $value;
                }
            }

            if (!empty($sanitised_item)) {
                $sanitised[] = $sanitised_item;
            }
        }

        return $sanitised;
    }

    private function log(string $event, array $payload): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info(sprintf('PO[%s] %s', $event, (string) wp_json_encode($payload)));
        }
    }
}
