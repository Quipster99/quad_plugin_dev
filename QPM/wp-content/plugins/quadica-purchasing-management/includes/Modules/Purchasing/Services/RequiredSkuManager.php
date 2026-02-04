<?php
/**
 * Computes and maintains the required SKU backlog.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class RequiredSkuManager {
    /**
     * Storage backend for backlog entries.
     */
    private RequiredSkuStoreInterface $store;

    /**
     * Optional logger instance.
     */
    private ?LoggingService $logger;

    /**
     * Configure the SKU manager with its dependencies.
     */
    public function __construct(?RequiredSkuStoreInterface $store = null, ?LoggingService $logger = null) {
        $this->store = $store instanceof RequiredSkuStoreInterface ? $store : new WordPressRequiredSkuStore();
        $this->logger = $logger;
    }

    /**
     * Register supporting hooks.
     *
     * Note: WP-CLI command registration moved to PurchasingModule::init()
     * to allow injection of RequiredSkuRebuildService.
     */
	public function register_hooks(): void {
		if (is_admin()) {
			add_action('acf/save_post', [$this, 'sync_required_sku_admin_edit'], 20);
		}
	}

	/**
	 * Align required SKUs when PO receiving quantities change.
	 *
	 * @param mixed $data   Receiving payload from ReceivingLogService.
	 * @param int   $log_id Log entry identifier (optional).
	 */
	public function sync_requirement_on_receiving($data, int $log_id = 0): void {
		// Intentionally left blank: receiving adjustments no longer affect Required SKUs.
	}

	/**
	 * Return the currently cached required SKU backlog.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_backlog(): array {
        return $this->store->all();
    }

    /**
     * Increase the required quantity for a SKU, creating the record if needed.
     *
     * @see https://developer.wordpress.org/reference/functions/update_post_meta/
     */
    public function add_requirement(string $sku, int $quantity, array $context = []): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        $sku = $this->normalise_sku($sku);
        if ($sku === '' || $quantity <= 0) {
            return;
        }

        $existing = $this->store->find($sku);
        $current_quantity = (int) ($existing['required_quantity'] ?? 0);
        $new_quantity = $current_quantity + $quantity;

        $payload = [
            'sku'               => $sku,
            'post_id'           => $existing['post_id'] ?? null,
            'required_quantity' => $new_quantity,
            'po_candidate_id'   => $existing['po_candidate_id'] ?? null,
        ];

        $this->store->save($payload);
        $this->log(sprintf('Added %d units to required SKU %s (total %d).', $quantity, $sku, $new_quantity));
        $this->dispatch_backlog_updated([$sku]);
    }

    /**
     * Batch add requirements for multiple SKUs, dispatching a single event at the end.
     *
     * More efficient than calling add_requirement() in a loop when restoring
     * multiple SKUs (e.g., when deleting a PO with multiple line items).
     *
     * @param array<int, array{sku: string, quantity: int}> $items Array of SKU/quantity pairs.
     * @param array $context Optional context for logging.
     */
    public function add_requirements_batch(array $items, array $context = []): void {
        $changed_skus = [];

        foreach ($items as $item) {
            $sku = $this->normalise_sku($item['sku'] ?? '');
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($sku === '' || $quantity <= 0) {
                continue;
            }

            $existing = $this->store->find($sku);
            $current_quantity = (int) ($existing['required_quantity'] ?? 0);
            $new_quantity = $current_quantity + $quantity;

            $payload = [
                'sku'               => $sku,
                'post_id'           => $existing['post_id'] ?? null,
                'required_quantity' => $new_quantity,
                'po_candidate_id'   => $existing['po_candidate_id'] ?? null,
            ];

            $this->store->save($payload);
            $this->log(sprintf('Batch: Added %d units to required SKU %s (total %d).', $quantity, $sku, $new_quantity));
            $changed_skus[] = $sku;
        }

        // Dispatch single event for all changed SKUs
        if (!empty($changed_skus)) {
            $this->dispatch_backlog_updated($changed_skus);
        }
    }

    /**
     * Decrease the required quantity for a SKU, zeroing the record when it reaches zero.
     *
     * The Required SKU post is preserved for reorder assessment and audit trail.
     */
    public function reduce_requirement(string $sku, int $quantity, array $context = []): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        $sku = $this->normalise_sku($sku);
        if ($sku === '' || $quantity <= 0) {
            return;
        }

        $existing = $this->store->find($sku);
        if ($existing === null) {
            return;
        }

        $current_quantity = max(0, (int) ($existing['required_quantity'] ?? 0));
        $new_quantity = max(0, $current_quantity - $quantity);

        if ($new_quantity === 0) {
            $this->store->zero_quantity($sku);
            $this->log(sprintf('Zeroed required SKU %s after reducing by %d (post preserved).', $sku, $quantity));
        } else {
            $payload = [
                'sku'               => $sku,
                'post_id'           => $existing['post_id'] ?? null,
                'required_quantity' => $new_quantity,
                'po_candidate_id'   => $existing['po_candidate_id'] ?? null,
            ];
            $this->store->save($payload);
            $this->log(sprintf('Reduced required SKU %s by %d (remaining %d).', $sku, $quantity, $new_quantity));
        }

        $this->dispatch_backlog_updated([$sku]);
    }

    /**
     * Manually fire the backlog update event so downstream consumers can refresh.
     */
    public function recompute(): void {
        $this->dispatch_backlog_updated();
    }

    /**
     * Update candidate links after rebuilds or manual edits.
     *
     * @param array<string,int> $assignments Map of SKU => candidate post ID.
     */
    public function refresh_candidate_links(array $assignments): void {
        $backlog = $this->store->all();
        $did_update = false;

        foreach ($backlog as $record) {
            $sku = $record['sku'] ?? '';
            if ($sku === '') {
                continue;
            }

            $candidate_id = $assignments[strtolower($sku)] ?? null;
            $current = $record['po_candidate_id'] ?? null;

            if ($candidate_id === $current) {
                continue;
            }

            $payload = [
                'sku'               => $sku,
                'post_id'           => $record['post_id'] ?? null,
                'required_quantity' => (int) ($record['required_quantity'] ?? 0),
                'po_candidate_id'   => $candidate_id,
            ];

            $this->store->save($payload);
            $did_update = true;
        }

        if ($did_update) {
            $this->dispatch_backlog_updated();
        }
    }

    /**
     * Clear a requirement when a purchase order is placed or fulfilled.
     *
     * Sets the quantity to zero but preserves the Required SKU post for
     * reorder assessment and audit trail.
     */
    public function clear_requirement(string $sku): void {
        $sku = $this->normalise_sku($sku);
        if ($sku === '') {
            return;
        }

        $this->store->zero_quantity($sku);
        $this->log(sprintf('Cleared required SKU %s after PO generation (post preserved).', $sku));
        $this->dispatch_backlog_updated([$sku]);
    }

    /**
     * Remove a requirement entirely when a purchase order is placed or fulfilled.
     *
     * @deprecated Use clear_requirement() instead for persistence model.
     */
    public function remove_requirement(string $sku): void {
        $this->clear_requirement($sku);
    }

    /**
     * Ensure a Required SKU record exists, creating with qty=0 if needed.
     *
     * Used by catalog seeding to add products to the backlog without demand.
     * Zero-qty records are eligible for reorder assessment.
     *
     * Does NOT trigger backlog updated hook to avoid recursive seeding.
     *
     * @param string $sku     The SKU to ensure exists.
     * @param array  $context Optional context for logging.
     *
     * @return bool True if record was created, false if already exists or error.
     */
    public function ensure_exists(string $sku, array $context = []): bool {
        $sku = $this->normalise_sku($sku);
        if ($sku === '') {
            return false;
        }

        $existing = $this->store->find($sku);
        if ($existing !== null) {
            // Already exists, don't modify
            return false;
        }

        // Create new record with qty=0
        $payload = [
            'sku'               => $sku,
            'post_id'           => null,
            'required_quantity' => 0,
            'po_candidate_id'   => null,
        ];

        $post_id = $this->store->save($payload);
        if ($post_id <= 0) {
            return false;
        }

        $source = $context['source'] ?? 'unknown';
        $this->log(sprintf('Created Required SKU %s with qty=0 (source: %s).', $sku, $source));

        // Note: Intentionally NOT dispatching backlog_updated to avoid recursive seeding
        return true;
    }

    /**
     * Synchronize the backlog from a computed snapshot of SKU quantities.
     *
     * Used by the hourly Required SKU rebuild service to reconcile the backlog
     * against actual order/BOM data. This is a set-based operation:
     * - SKUs in the snapshot are upserted to match computed quantities
     * - SKUs in the backlog but absent from the snapshot are zeroed
     *
     * @param array<string, int> $sku_totals Map of SKU => total required quantity.
     *
     * @return array{updated: int, zeroed: int, created: int}
     */
    public function sync_from_snapshot(array $sku_totals): array {
        $result = [
            'updated' => 0,
            'zeroed' => 0,
            'created' => 0,
        ];

        // Normalise snapshot keys
        $normalised_totals = [];
        foreach ($sku_totals as $sku => $quantity) {
            $normalised_sku = $this->normalise_sku((string) $sku);
            if ($normalised_sku !== '') {
                $normalised_totals[$normalised_sku] = max(0, (int) $quantity);
            }
        }

        // Get current backlog
        $current_backlog = $this->store->all();

        // Track SKUs we've seen in the snapshot
        $snapshot_skus = array_keys($normalised_totals);

        // Process snapshot: upsert each SKU
        foreach ($normalised_totals as $sku => $quantity) {
            $existing = $this->store->find($sku);

            if ($existing === null) {
                // Create new record
                $payload = [
                    'sku' => $sku,
                    'post_id' => null,
                    'required_quantity' => $quantity,
                    'po_candidate_id' => null,
                ];
                $this->store->save($payload);
                $result['created']++;
                $this->log(sprintf('Rebuild: Created Required SKU %s with qty %d.', $sku, $quantity));
            } else {
                $current_qty = (int) ($existing['required_quantity'] ?? 0);
                if ($current_qty !== $quantity) {
                    // Update existing record
                    $payload = [
                        'sku' => $sku,
                        'post_id' => $existing['post_id'] ?? null,
                        'required_quantity' => $quantity,
                        'po_candidate_id' => $existing['po_candidate_id'] ?? null,
                    ];
                    $this->store->save($payload);
                    $result['updated']++;
                    $this->log(sprintf('Rebuild: Updated Required SKU %s from %d to %d.', $sku, $current_qty, $quantity));
                }
            }
        }

        // Zero SKUs that are in backlog but not in snapshot
        foreach ($current_backlog as $backlog_key => $record) {
            $sku = $record['sku'] ?? '';
            if ($sku === '') {
                continue;
            }

            $normalised_sku = $this->normalise_sku($sku);
            $in_snapshot = in_array($normalised_sku, $snapshot_skus, true);

            // Debug: Log SKUs being checked for zeroing
            if (stripos($sku, 'L1C1-PCA') !== false || stripos($sku, 'L1C2-PCA') !== false) {
                error_log(sprintf(
                    '[QPM Rebuild Debug] SKU=%s | backlog_key=%s | normalised=%s | in_snapshot=%s | qty=%d',
                    $sku,
                    $backlog_key,
                    $normalised_sku,
                    $in_snapshot ? 'YES' : 'NO',
                    (int) ($record['required_quantity'] ?? 0)
                ));
            }

            if (!$in_snapshot) {
                $current_qty = (int) ($record['required_quantity'] ?? 0);
                if ($current_qty > 0) {
                    $this->store->zero_quantity($normalised_sku);
                    $result['zeroed']++;
                    $this->log(sprintf('Rebuild: Zeroed Required SKU %s (was %d, not in snapshot).', $normalised_sku, $current_qty));
                }
            }
        }

        // Dispatch single backlog updated event
        $this->dispatch_backlog_updated();

        $this->log(sprintf(
            'Rebuild sync complete: %d updated, %d zeroed, %d created.',
            $result['updated'],
            $result['zeroed'],
            $result['created']
        ));

        return $result;
    }

    /**
     * Sanitise SKU values.
     */
    private function normalise_sku(string $sku): string {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return sanitize_text_field($sku);
    }

    /**
     * Emit informational logs when available.
     */
    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }

    /**
     * Broadcast that the backlog has changed.
     *
     * @param array $changed_skus Optional list of SKUs that changed. Empty array triggers full rebuild.
     */
    private function dispatch_backlog_updated(array $changed_skus = []): void {
        do_action('qpm_required_sku_backlog_updated', $this->store->all(), $changed_skus);
    }

    /**
     * Mirror admin edits made through the Required SKU CPT back into the backlog meta.
     *
     * @param int|string $post_id Post identifier provided by ACF.
     *
     * @see https://developer.wordpress.org/reference/functions/wp_is_post_autosave/
     * @see https://developer.wordpress.org/reference/functions/wp_is_post_revision/
     * @see https://developer.wordpress.org/reference/functions/get_post_type/
     */
    public function sync_required_sku_admin_edit($post_id): void {
        if (!is_admin()) {
            return;
        }

        if (empty($_POST['acf'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- ACF handles nonce validation.
            return;
        }

        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }

        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        if (get_post_type($post_id) !== 'quad_required_sku') {
            return;
        }

        $raw_sku = get_post_meta($post_id, 'sku', true);
        if (!is_string($raw_sku)) {
            $raw_sku = '';
        }
        $sku = $this->normalise_sku($raw_sku);
        if ($sku === '') {
            $sku = $this->normalise_sku((string) get_post_meta($post_id, '_qpm_sku', true));
            if ($sku === '') {
                return;
            }
        }

        $current_ui_sku = (string) get_post_meta($post_id, 'sku', true);
        if ($current_ui_sku !== $sku) {
            update_post_meta($post_id, 'sku', $sku);
        }

        $existing_sku = $this->normalise_sku((string) get_post_meta($post_id, '_qpm_sku', true));
        if ($existing_sku !== $sku) {
            update_post_meta($post_id, '_qpm_sku', $sku);
            wp_update_post([
                'ID' => $post_id,
                'post_title' => $sku,
            ]);
        }

        $quantity_meta = get_post_meta($post_id, 'quantity', true);
        if (is_array($quantity_meta)) {
            $quantity_meta = reset($quantity_meta);
        }
        $quantity = absint($quantity_meta);
        $existing_quantity = absint(get_post_meta($post_id, '_qpm_required_quantity', true));

        if ($existing_quantity === $quantity) {
            return;
        }

        update_post_meta($post_id, '_qpm_required_quantity', $quantity);
        $this->log(sprintf('Synced Required SKU %s quantity from admin edit to %d.', $sku, $quantity));
        $this->dispatch_backlog_updated([$sku]);
    }
}
