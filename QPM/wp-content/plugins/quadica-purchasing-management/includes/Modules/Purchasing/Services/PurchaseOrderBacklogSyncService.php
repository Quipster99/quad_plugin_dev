<?php
/**
 * Keeps the Required SKU backlog aligned with manual PO quantity edits.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class PurchaseOrderBacklogSyncService {
    private RequiredSkuManager $required_sku_manager;

    private ?LoggingService $logger;

    private ?ReorderAssessmentService $assessment_service;

    private ?CandidateRepository $candidate_repository;

    /**
     * Holds the order quantities that existed prior to an edit.
     *
     * @var array<int, array<string, int>>
     */
    private array $original_quantities = [];

    public function __construct(
        RequiredSkuManager $required_sku_manager,
        ?LoggingService $logger = null,
        ?ReorderAssessmentService $assessment_service = null,
        ?CandidateRepository $candidate_repository = null
    ) {
        $this->required_sku_manager = $required_sku_manager;
        $this->logger = $logger;
        $this->assessment_service = $assessment_service;
        $this->candidate_repository = $candidate_repository;
    }

    public function register_hooks(): void {
        // Capture the current quantities before ACF persists changes (priority < 10).
        add_action('acf/save_post', [$this, 'capture_original_quantities'], 6);
        // Sync ACF skus field to _qpm_po_items meta (after ACF saves at 10, before other handlers).
        add_action('acf/save_post', [$this, 'sync_po_items_meta'], 12);
        // Apply backlog adjustments after ACF has saved the new quantities.
        add_action('acf/save_post', [$this, 'sync_backlog_on_save'], 26);
    }

    /**
     * Cache the existing order quantities before ACF saves new data.
     *
     * @param int|string $post_id Raw identifier received from acf/save_post.
     */
    public function capture_original_quantities($post_id): void {
        $post_id = $this->normalise_post_id($post_id);
        if ($post_id <= 0 || get_post_type($post_id) !== 'quad_purchase_order') {
            return;
        }

        $rows = get_field('skus', $post_id, false);
        if (!is_array($rows)) {
            $rows = get_post_meta($post_id, '_qpm_po_items', true);
            if (!is_array($rows)) {
                $rows = [];
            }
        }

        $this->original_quantities[$post_id] = $this->map_quantities_by_sku($rows);

        $this->log(sprintf('[BacklogSync] Cached %d existing SKU rows for PO %d.', count($this->original_quantities[$post_id]), $post_id));
    }

    /**
     * Sync ACF skus field to _qpm_po_items meta after ACF saves.
     *
     * This ensures the printable PO and other consumers read fresh data.
     *
     * @param int|string $post_id Raw identifier received from acf/save_post.
     */
    public function sync_po_items_meta($post_id): void {
        $post_id = $this->normalise_post_id($post_id);
        if ($post_id <= 0 || get_post_type($post_id) !== 'quad_purchase_order') {
            return;
        }

        $acf_rows = function_exists('get_field') ? get_field('skus', $post_id, false) : null;

        if (!is_array($acf_rows)) {
            // ACF field is empty or cleared - sync empty array
            $acf_rows = [];
        }

        // Normalise the ACF rows to the expected _qpm_po_items format
        $normalised_items = [];
        foreach ($acf_rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $item = [];

            // Map ACF field keys to normalised keys
            $field_mappings = [
                'field_po_details_sku' => 'sku',
                'field_po_details_product_description' => 'product_description',
                'field_po_details_order_qty' => 'order_qty',
                'field_po_details_vendor_price' => 'vendor_price',
                'field_po_details_qty_received' => 'qty_received',
                'field_po_details_outstanding_balance' => 'outstanding_balance',
                'field_po_details_line_total' => 'line_total',
            ];

            foreach ($field_mappings as $acf_key => $normalised_key) {
                if (isset($row[$acf_key])) {
                    $item[$normalised_key] = $row[$acf_key];
                } elseif (isset($row[$normalised_key])) {
                    $item[$normalised_key] = $row[$normalised_key];
                }
            }

            // Skip rows without a SKU
            if (empty($item['sku'])) {
                continue;
            }

            $normalised_items[] = $item;
        }

        update_post_meta($post_id, '_qpm_po_items', $normalised_items);

        $this->log(sprintf('[BacklogSync] Synced %d ACF SKU rows to _qpm_po_items for PO %d.', count($normalised_items), $post_id));
    }

    /**
     * Compare new vs. old order quantities and adjust Required SKUs accordingly.
     *
     * @param int|string $post_id Raw identifier received from acf/save_post.
     */
    public function sync_backlog_on_save($post_id): void {
        $post_id = $this->normalise_post_id($post_id);
        if ($post_id <= 0 || get_post_type($post_id) !== 'quad_purchase_order') {
            return;
        }

        // Clear PO quantity cache since we're modifying a PO
        ActivePOQuantityCache::clear();

        $old_map = $this->original_quantities[$post_id] ?? [];

        // Check if ACF explicitly cleared the field (returns false when deleted)
        $acf_value = get_field('skus', $post_id, false);
        $is_acf_cleared = ($acf_value === false || $acf_value === null || $acf_value === []);

        if ($is_acf_cleared && !empty($old_map)) {
            // ACF field was cleared but we had previous data - treat as empty
            $this->log(sprintf('[BacklogSync] Detected ACF field clearing for PO %d (had %d SKUs).', $post_id, count($old_map)));
            $new_map = [];
        } else {
            // Normal processing - read current data
            $rows = get_field('skus', $post_id, false);
            if (!is_array($rows)) {
                // If ACF helpers unavailable, fall back to raw meta
                $rows = get_post_meta($post_id, '_qpm_po_items', true);
                if (!is_array($rows)) {
                    $rows = [];
                }
            }
            $new_map = $this->map_quantities_by_sku($rows);
        }

        $all_skus = array_unique(array_merge(array_keys($old_map), array_keys($new_map)));
        foreach ($all_skus as $sku) {
            $old_qty = $old_map[$sku] ?? 0;
            $new_qty = $new_map[$sku] ?? 0;

            if ($new_qty === $old_qty) {
                continue;
            }

            if ($new_qty < $old_qty) {
                $difference = $old_qty - $new_qty;
                $this->required_sku_manager->add_requirement($sku, $difference, [
                    'reason' => 'po_order_qty_decreased',
                    'po_id' => $post_id,
                    'old_qty' => $old_qty,
                    'new_qty' => $new_qty,
                ]);
                $this->log(sprintf('[BacklogSync] PO %d reduced order qty for %s by %d. Added back to backlog.', $post_id, $sku, $difference));
            } else {
                $difference = $new_qty - $old_qty;
                $this->required_sku_manager->reduce_requirement($sku, $difference, [
                    'reason' => 'po_order_qty_increased',
                    'po_id' => $post_id,
                    'old_qty' => $old_qty,
                    'new_qty' => $new_qty,
                ]);
                $this->log(sprintf('[BacklogSync] PO %d increased order qty for %s by %d. Reduced backlog if present.', $post_id, $sku, $difference));
            }
        }

        $this->maybe_delete_purchase_order($post_id, $old_map, $new_map);

        // Sync PO Candidates for affected SKUs
        $this->sync_candidates_for_skus($all_skus);

        unset($this->original_quantities[$post_id]);
    }

    /**
     * Sync PO Candidates to match the backlog for the given SKUs.
     *
     * Simple logic:
     * - Backlog qty > 0 → create/update candidate with that qty
     * - Backlog qty = 0 → delete candidate
     *
     * @param array<int, string> $skus SKUs that may need candidate updates.
     */
    private function sync_candidates_for_skus(array $skus): void {
        if (empty($skus)) {
            return;
        }

        if (!$this->candidate_repository instanceof CandidateRepository) {
            $this->log('[BacklogSync] Candidate repository not available, skipping candidate sync.');
            return;
        }

        $backlog = $this->required_sku_manager->get_backlog();

        foreach ($skus as $sku) {
            $sku = $this->normalise_sku($sku);
            if ($sku === '') {
                continue;
            }

            // Find the backlog qty for this SKU
            $required_qty = 0;
            foreach ($backlog as $entry) {
                if (strcasecmp($entry['sku'] ?? '', $sku) === 0) {
                    $required_qty = (int) ($entry['required_quantity'] ?? 0);
                    break;
                }
            }

            // Simple: if backlog is 0, delete candidate; otherwise create/update
            if ($required_qty <= 0) {
                $deleted = $this->candidate_repository->delete_candidate_by_sku($sku);
                if ($deleted) {
                    $this->log(sprintf('[BacklogSync] Deleted candidate %s: backlog qty=0.', $sku));
                }
                continue;
            }

            // Use assessment only for metadata (vendor, description, etc.)
            $assessment = null;
            if ($this->assessment_service instanceof ReorderAssessmentService) {
                $assessment = $this->assessment_service->assess(['sku' => $sku, 'required_quantity' => $required_qty]);
            }

            // Try to update existing candidate
            $updated = $this->candidate_repository->update_po_fields(
                $sku,
                $assessment ? ($assessment->get_metrics()['co'] ?? 0) : 0,
                $assessment ? ($assessment->get_context()['last_po_qty'] ?? null) : null,
                $assessment ? ($assessment->get_context()['last_po_date'] ?? null) : null,
                $required_qty
            );

            if ($updated) {
                $this->log(sprintf('[BacklogSync] Updated candidate %s: reorder_qty=%d.', $sku, $required_qty));
            } else {
                // No existing candidate - create one
                $vendor = $assessment ? $assessment->get_vendor() : '';
                $candidate = [
                    'sku' => $sku,
                    'required_quantity' => $required_qty,
                    'priority' => $required_qty,
                    'vendor' => $vendor !== '' ? $vendor : 'manual',
                    'vendor_sku' => $assessment ? $assessment->get_vendor_sku() : '',
                    'product_description' => $assessment ? $assessment->get_product_description() : '',
                    'include_on_po' => $assessment ? $assessment->should_include_on_po() : false,
                ];

                if ($assessment) {
                    $candidate['assessment'] = $assessment->to_array();
                    $vendor_price = $assessment->get_vendor_price();
                    if ($vendor_price !== null) {
                        $candidate['vendor_price'] = round((float) $vendor_price, 4);
                        $candidate['line_total'] = round((float) $vendor_price * $required_qty, 4);
                    }
                }

                $summary = [
                    'generated_at' => (int) current_time('timestamp', true),
                    'priority' => $required_qty,
                    'required_qty' => $required_qty,
                ];

                $post_id = $this->candidate_repository->upsert_candidate($candidate, $summary);
                if ($post_id > 0) {
                    $this->log(sprintf('[BacklogSync] Created candidate %s: reorder_qty=%d.', $sku, $required_qty));
                }
            }
        }
    }

    /**
     * Build a SKU => quantity map, aggregating duplicates.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, int>
     */
    private function map_quantities_by_sku(array $rows): array {
        $map = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $raw_sku = '';
            if (isset($row['sku'])) {
                $raw_sku = $row['sku'];
            } elseif (isset($row['field_po_details_sku'])) {
                $raw_sku = $row['field_po_details_sku'];
            }

            $sku = $this->normalise_sku($raw_sku);
            if ($sku === '') {
                continue;
            }

            $quantity = $this->extract_quantity($row);
            if ($quantity <= 0) {
                continue;
            }

            if (!isset($map[$sku])) {
                $map[$sku] = 0;
            }

            $map[$sku] += $quantity;
        }

        return $map;
    }

    /**
     * Delete the purchase order when all SKUs have been removed.
     *
     * @param array<string, int> $old_map
     * @param array<string, int> $new_map
     */
    private function maybe_delete_purchase_order(int $post_id, array $old_map, array $new_map): void {
        if (empty($old_map) || !empty($new_map)) {
            return;
        }

        $deleted = wp_delete_post($post_id, true);
        if ($deleted === false) {
            $this->log(sprintf('[BacklogSync] Failed to delete empty PO %d.', $post_id));
            return;
        }

        $this->log(sprintf('[BacklogSync] Deleted PO %d after removing final SKU row.', $post_id));

        if (function_exists('is_admin') && is_admin() && (!function_exists('wp_doing_ajax') || !wp_doing_ajax())) {
            $redirect_url = admin_url('edit.php');
            $redirect_url = add_query_arg([
                'post_type' => 'quad_purchase_order',
                'qpm_po_notice' => 'po_auto_deleted',
            ], $redirect_url);

            if (function_exists('wp_safe_redirect')) {
                wp_safe_redirect($redirect_url);
                exit;
            }
        }
    }

    /**
     * Extract order quantity from possible field names.
     *
     * @param array<string, mixed> $row
     */
    private function extract_quantity(array $row): int {
        if (isset($row['order_qty'])) {
            return (int) round((float) $row['order_qty']);
        }

        if (isset($row['field_po_details_order_qty'])) {
            return (int) round((float) $row['field_po_details_order_qty']);
        }

        if (isset($row['required_quantity'])) {
            return (int) round((float) $row['required_quantity']);
        }

        if (isset($row['quantity'])) {
            return (int) round((float) $row['quantity']);
        }

        return 0;
    }

    private function normalise_sku($sku): string {
        if (!is_string($sku)) {
            return '';
        }

        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return sanitize_text_field($sku);
    }

    /**
     * Normalise raw post identifiers coming from acf/save_post.
     *
     * @param mixed $post_id
     */
    private function normalise_post_id($post_id): int {
        if (is_string($post_id) && is_numeric($post_id)) {
            return (int) $post_id;
        }

        if (is_int($post_id)) {
            return $post_id;
        }

        return 0;
    }

    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }
}
