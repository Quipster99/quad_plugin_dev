<?php
/**
 * Manages persistence for PO candidate groups.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

class CandidateRepository {
    private const POST_TYPE = 'quad_po_candidate';

    private const FIELD_MAP = [
        'our_sku'             => 'field_candidates_our_sku',
        'vendor_sku'          => 'field_candidates_vendor_sku',
        'product_description' => 'field_candidate_product_description',
        'wc_stock_status'     => 'field_candidates_wc_stock_status',
        'required_qty'        => 'field_candidates_required_qty',
        'reorder_qty'         => 'field_candidates_reorder_qty',
        'currently_on_order'  => 'field_candidates_currently_on_order',
        'last_po_qty'         => 'field_candidates_last_po_qty',
        'last_po_date'        => 'field_candidates_last_po_date',
        'vendor'              => 'field_candidate_vendor',
        'custom_vendor'       => 'field_candidates_custom_vendor',
        'lead_time_days'      => 'field_candidates_lead_time_days',
        'vendor_price'        => 'field_candidate_vendor_price',
        'vendor_stock'        => 'field_candidates_vendor_stock',
        'line_total'          => 'field_candidate_line_total',
        'comments'            => 'field_candidates_comments',
        'include_on_po'       => 'field_candidates_include_on_po',
    ];

    /**
     * Persist a single SKU candidate.
     *
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $summary
     */
    public function upsert_candidate(array $candidate, array $summary): int {
        $sku = $this->normalise_sku($candidate['sku'] ?? '');
        if ($sku === '') {
            return 0;
        }

        $existing_id = $this->find_candidate_post($sku);
        $post_data = [
            'post_type'   => self::POST_TYPE,
            'post_status' => 'publish',
            'post_title'  => '',
        ];

        if ($existing_id > 0) {
            $post_data['ID'] = $existing_id;
            $post_id = wp_update_post($post_data, true);
        } else {
            $slug = sanitize_title($sku);
            if ($slug === '') {
                $slug = 'po-candidate-' . absint($summary['generated_at'] ?? time());
            }

            $post_data['post_name'] = $slug;
            $post_id = wp_insert_post($post_data, true);
        }

        if (!is_int($post_id) || $post_id <= 0) {
            return 0;
        }

        $generated_at = (int) ($summary['generated_at'] ?? time());
        $priority = (int) ($summary['priority'] ?? 0);
        $vendor = isset($candidate['vendor']) ? (string) $candidate['vendor'] : '';
        $required_quantity = max(0, (int) ($candidate['required_quantity'] ?? 0));

        update_post_meta($post_id, '_qpm_candidate_sku', $sku);
        update_post_meta($post_id, '_qpm_candidate_vendor', sanitize_text_field($vendor));
        update_post_meta($post_id, '_qpm_candidate_generated_at', $generated_at);
        update_post_meta($post_id, '_qpm_candidate_priority', $priority);
        update_post_meta($post_id, '_qpm_candidate_required_quantity', $required_quantity);
        update_post_meta($post_id, '_qpm_candidate_items', [$candidate]);
        update_post_meta($post_id, '_qpm_candidate_summary', $summary);
        if (isset($candidate['assessment'])) {
            update_post_meta($post_id, '_qpm_candidate_assessment', $candidate['assessment']);
        }

        $this->sync_fields($post_id, $candidate, $summary);

        return $post_id;
    }

    /**
     * Delete a candidate post by SKU.
     *
     * Used for targeted rebuilds when a SKU no longer needs reorder.
     *
     * @param string $sku The SKU to delete.
     *
     * @return bool True if deleted, false if not found or error.
     */
    public function delete_candidate_by_sku(string $sku): bool {
        $post_id = $this->find_candidate_post($sku);
        if ($post_id <= 0) {
            return false;
        }

        $result = wp_delete_post($post_id, true);
        return $result !== false && $result !== null;
    }

    /**
     * Remove candidate posts for SKUs not present in the latest rebuild.
     *
     * @param array<int, string> $active_skus
     */
    public function purge_missing(array $active_skus): void {
        $posts = get_posts([
            'post_type'      => self::POST_TYPE,
            'post_status'    => ['publish', 'draft'],
            'numberposts'    => -1,
            'fields'         => 'ids',
        ]);

        if (empty($posts)) {
            return;
        }

        $active_lookup = array_fill_keys(array_map('strtolower', $active_skus), true);

        foreach ($posts as $post_id) {
            $sku = (string) get_post_meta($post_id, '_qpm_candidate_sku', true);
            if ($sku === '') {
                wp_delete_post($post_id, true);
                continue;
            }

            if (!isset($active_lookup[strtolower($sku)])) {
                wp_delete_post($post_id, true);
            }
        }
    }

    /**
     * Retrieve persisted candidate items for the provided post.
     *
     * Merges user-edited ACF field values (reorder_qty, vendor_price, etc.)
     * into the stored item data so manual adjustments are respected during
     * PO generation.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_candidate_items(int $post_id): array {
        $items = get_post_meta($post_id, '_qpm_candidate_items', true);
        if (!is_array($items)) {
            return [];
        }

        // Normalise nested single-item arrays saved by upsert_candidate.
        if (isset($items[0]) && is_array($items[0])) {
            $items = $items;
        } elseif (isset($items['sku'])) {
            $items = [$items];
        } else {
            $items = array_values(array_filter($items, 'is_array'));
        }

        $items = array_map(static function ($item) {
            return is_array($item) ? $item : [];
        }, $items);

        // Overlay user-edited ACF field values onto stored items.
        // This ensures manual adjustments persist to PO generation.
        $reorder_qty = null;
        $product_description = null;

        if (function_exists('get_field')) {
            $reorder_qty = get_field('reorder_qty', $post_id);
            $product_description = get_field('product_description', $post_id);
        }

        if ($reorder_qty === null || $reorder_qty === '') {
            $reorder_qty = get_post_meta($post_id, 'reorder_qty', true);
        }
        if ($product_description === null || $product_description === '') {
            $product_description = get_post_meta($post_id, 'product_description', true);
        }

        foreach ($items as &$item) {
            // Overlay reorder_qty if set
            if ($reorder_qty !== null && $reorder_qty !== '' && is_numeric($reorder_qty)) {
                $item['required_quantity'] = max(0, (int) $reorder_qty);
                $item['order_qty'] = max(0, (int) $reorder_qty);
            }

            // Overlay product_description if ACF field has a value but item doesn't
            if ($product_description !== null && $product_description !== '') {
                if (!isset($item['product_description']) || $item['product_description'] === '') {
                    $item['product_description'] = (string) $product_description;
                }
            }
        }
        unset($item);

        return $items;
    }

    /**
     * Update PO-related fields and optionally reorder_qty for a candidate.
     *
     * @param string      $sku                SKU to locate.
     * @param int         $currently_on_order Units on active POs.
     * @param int|null    $last_po_qty        Qty from most recent PO.
     * @param string|null $last_po_date       Date of most recent PO (Y-m-d).
     * @param int|null    $reorder_qty        Optional new reorder qty from assessment.
     *
     * @return bool True if updated, false if not found.
     */
    public function update_po_fields(
        string $sku,
        int $currently_on_order,
        ?int $last_po_qty = null,
        ?string $last_po_date = null,
        ?int $reorder_qty = null
    ): bool {
        $post_id = $this->find_candidate_post($sku);
        if ($post_id <= 0) {
            return false;
        }

        $this->update_field_value('currently_on_order', $currently_on_order, $post_id);
        $this->update_field_value('last_po_qty', $last_po_qty, $post_id);
        $this->update_field_value('last_po_date', $last_po_date, $post_id);

        if ($reorder_qty !== null) {
            $this->update_field_value('reorder_qty', $reorder_qty, $post_id);
            update_post_meta($post_id, '_qpm_candidate_required_quantity', $reorder_qty);
        }

        return true;
    }

    /**
     * Locate an existing candidate post by SKU.
     */
    public function find_candidate_post(string $sku): int {
        $posts = get_posts([
            'post_type'      => self::POST_TYPE,
            'post_status'    => ['publish', 'draft'],
            'posts_per_page' => 1,
            'meta_query'     => [
                [
                    'key'   => '_qpm_candidate_sku',
                    'value' => $this->normalise_sku($sku),
                ],
            ],
            'orderby'        => 'ID',
            'order'          => 'DESC',
            'fields'         => 'ids',
        ]);

        if (empty($posts)) {
            return 0;
        }

        return (int) $posts[0];
    }

    /**
     * Bridge candidate data into the ACF-managed fields for the CPT UI.
     *
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $summary
     */
    private function sync_fields(int $post_id, array $candidate, array $summary): void {
        $assessment = is_array($candidate['assessment'] ?? null) ? $candidate['assessment'] : [];
        $metrics = is_array($assessment['metrics'] ?? null) ? $assessment['metrics'] : [];
        $context = is_array($assessment['context'] ?? null) ? $assessment['context'] : [];
        $notes = is_array($assessment['notes'] ?? null) ? $assessment['notes'] : [];

        $vendor_value = $candidate['vendor'] ?? ($context['vendor'] ?? '');
        if (is_string($vendor_value) && strtolower($vendor_value) === 'manual') {
            $vendor_value = '';
        }

        // Only update custom_vendor if explicitly provided in candidate data
        $custom_vendor_value = null;
        if (isset($candidate['custom_vendor']) && is_string($candidate['custom_vendor']) && $candidate['custom_vendor'] !== '') {
            $custom_vendor_value = $candidate['custom_vendor'];
        }

        $fields = [
            'our_sku'            => $candidate['sku'] ?? '',
            'vendor_sku'         => $candidate['vendor_sku'] ?? '',
            'product_description'=> $candidate['product_description'] ?? '',
            'reorder_qty'        => max(0, (int) ($candidate['required_quantity'] ?? 0)),
            'currently_on_order' => isset($metrics['co']) ? (int) $metrics['co'] : null,
            'vendor'             => $vendor_value,
            'custom_vendor'      => $custom_vendor_value,
            'include_on_po'      => !empty($candidate['include_on_po']) ? 1 : 0,
        ];

        // Use actual WC stock quantity, not calculated bin count
        if (isset($context['wc_stock_quantity'])) {
            $fields['wc_stock_status'] = (int) $context['wc_stock_quantity'];
        } elseif (isset($metrics['ss'])) {
            // Fallback to bin count if WC stock not available
            $fields['wc_stock_status'] = (int) $metrics['ss'];
        }

        // Required Qty from backlog (os = outstanding SKU qty)
        if (isset($metrics['os'])) {
            $fields['required_qty'] = (int) $metrics['os'];
        }

        if (isset($candidate['lead_time_days'])) {
            $fields['lead_time_days'] = (int) $candidate['lead_time_days'];
        } elseif (isset($context['lead_time_days'])) {
            $fields['lead_time_days'] = (int) $context['lead_time_days'];
        }

        if (isset($candidate['vendor_price'])) {
            $fields['vendor_price'] = (float) $candidate['vendor_price'];
        } elseif (isset($context['vendor_price'])) {
            $fields['vendor_price'] = (float) $context['vendor_price'];
        }

        if (isset($candidate['vendor_stock'])) {
            $fields['vendor_stock'] = $candidate['vendor_stock'];
        } elseif (isset($context['vendor_stock'])) {
            $fields['vendor_stock'] = $context['vendor_stock'];
        }

        if (isset($candidate['line_total'])) {
            $fields['line_total'] = round((float) $candidate['line_total'], 4);
        }

        if (!empty($notes)) {
            $fields['comments'] = implode(', ', array_map('sanitize_text_field', $notes));
        }

        foreach ($fields as $name => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $this->update_field_value($name, $value, $post_id);
        }

        $this->update_field_value('last_po_qty', $summary['last_po_qty'] ?? null, $post_id);
        $this->update_field_value('last_po_date', $summary['last_po_date'] ?? null, $post_id);
    }

    private function update_field_value(string $field_name, $value, int $post_id): void {
        if ($value === null || $value === '') {
            return;
        }

        $field_key = self::FIELD_MAP[$field_name] ?? $field_name;

        if (is_string($value)) {
            $value = sanitize_text_field($value);
        }

        if (function_exists('update_field')) {
            update_field($field_key, $value, $post_id);
            return;
        }

        update_post_meta($post_id, $field_name, $value);
        update_post_meta($post_id, '_' . $field_name, $field_key);
    }

    private function normalise_sku(string $sku): string {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return sanitize_text_field($sku);
    }
}
