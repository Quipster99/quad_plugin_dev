<?php
/**
 * Purchasing stock monitor service.
 *
 * Observes BOM automation hooks and WooCommerce stock events so purchasing
 * workflows can react to inventory pressure.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;
use WC_Order;
use WC_Product;

class StockMonitor {
    private const OPTION_KEY = 'qpm_stock_monitor_state';

    private const MAX_ORDER_ENTRIES_PER_SKU = 10;

    /**
     * Optional PSR-3 style logger.
     */
    private ?LoggingService $logger;

    /**
     * Required SKU ledger to keep requirements in sync with order activity.
     */
    private ?RequiredSkuManager $required_sku_manager;

    /**
     * Accept an optional logger for surfacing stock updates.
     */
    public function __construct(?LoggingService $logger = null, ?RequiredSkuManager $required_sku_manager = null) {
        $this->logger = $logger;
        $this->required_sku_manager = $required_sku_manager;
    }

    /**
     * Register event listeners covering BOM automation and WooCommerce stock lifecycle.
     *
     * @see https://developer.wordpress.org/reference/functions/add_action/
     * @see https://docs.woocommerce.com/document/introduction-to-hooks-actions-and-filters/
     */
    public function register_hooks(): void {
        add_action('quadica_boms_created', [$this, 'handle_bom_created'], 10, 2);
        add_action('quadica_bom_modified', [$this, 'handle_bom_modified'], 10, 2);
        add_action('quadica_boms_removed', [$this, 'handle_boms_removed'], 10, 2);
        add_action('quadica_non_bom_items_removed', [$this, 'handle_boms_removed'], 10, 2);
        add_action('quadica_non_bom_items_processed', [$this, 'handle_non_bom_items'], 10, 2);
        add_action('quadica_order_demand_changed', [$this, 'handle_order_demand_changed'], 10, 8);
        add_action('woocommerce_before_delete_order_item', [$this, 'handle_before_delete_order_item'], 10, 1);
        add_action('woocommerce_product_set_stock', [$this, 'handle_product_set_stock'], 10, 1);
        add_action('woocommerce_reduce_order_stock', [$this, 'handle_reduce_order_stock'], 10, 1);
        add_filter('qpm_stock_monitor_state_snapshot', [$this, 'filter_state_snapshot']);
    }

    /**
     * Ingest new BOM records created by the automation workflow.
     */
    public function handle_bom_created(array $records, $order): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        $this->ingest_bom_records($records, 'created');
    }

    /**
     * Ingest BOM diffs generated when an order BOM is modified.
     */
    public function handle_bom_modified(array $records, $order): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        $this->ingest_bom_records($records, 'modified');
    }

    /**
     * Handle BOMs removed due to order status change.
     *
     * When order status changes FROM 'process' to any other status, BOMs are removed
     * and Required SKUs must be decremented.
     *
     * @see https://developer.wordpress.org/reference/functions/do_action/
     *
     * @param array    $removed_boms Array of removed BOM data.
     * @param WC_Order $order        Order context.
     */
    public function handle_boms_removed(array $removed_boms, $order): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        if (empty($removed_boms)) {
            return;
        }

        $state = $this->load_state();
        $affected_orders = [];

        foreach ($removed_boms as $removed) {
            if (!is_array($removed)) {
                continue;
            }

            $order_id = (int) ($removed['order_id'] ?? 0);
            $order_item_id = (int) ($removed['order_item_id'] ?? 0);

            if ($order_id <= 0 || $order_item_id <= 0) {
                continue;
            }

            $order_key = $this->build_order_key($order_id, $order_item_id);
            $previous_order = $state['orders'][$order_key] ?? null;

            // Collect affected SKUs from the order being removed
            if ($previous_order !== null) {
                $affected_orders[] = $previous_order;
            }

            // Remove from state
            if (isset($state['orders'][$order_key])) {
                unset($state['orders'][$order_key]);
                $this->log(sprintf('Removed BOM for order %d (item %d) from stock monitor state.', $order_id, $order_item_id));
            }

            // Sync Required SKUs - this will decrement them
            $this->sync_required_skus_for_order($previous_order, null);
        }

        // Recalculate only affected SKU rollups
        $affected_keys = $this->extract_affected_sku_keys($affected_orders);
        $state['skus'] = $this->recalculate_affected_sku_rollups($state['orders'] ?? [], $state['skus'] ?? [], $affected_keys);
        $this->persist_state($state);
        $this->log(sprintf('Stock monitor removed %d BOM records due to order status change. Recalculated %d SKUs.', count($removed_boms), count($affected_keys)));
        $this->dispatch_state_change($state);
    }

    /**
     * Ingest non-BOM product line items so SKUs still reach the backlog.
     *
     * @see https://developer.wordpress.org/reference/functions/do_action/
     */
    public function handle_non_bom_items(array $records, $order): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        $this->ingest_bom_records($records, 'non_bom');
    }

    /**
     * Handle order demand changes when status transitions between contributing/non-contributing.
     *
     * BOMs are preserved - this handler only updates Required SKU quantities based on
     * whether the order's new status contributes demand.
     *
     * @see https://developer.wordpress.org/reference/functions/do_action/
     *
     * @param array<int, array<string, mixed>> $bom_records       BOM line item records.
     * @param array<int, array<string, mixed>> $non_bom_records   Non-BOM line item records.
     * @param WC_Order                         $order             Order context.
     * @param bool                             $old_contributes   Whether old status contributed demand.
     * @param bool                             $new_contributes   Whether new status contributes demand.
     * @param string                           $old_status        Previous status (without 'wc-' prefix).
     * @param string                           $new_status        New status (without 'wc-' prefix).
     */
    public function handle_order_demand_changed(
        array $bom_records,
        array $non_bom_records,
        $order,
        bool $old_contributes,
        bool $new_contributes,
        string $old_status,
        string $new_status
    ): void {
        if (!$this->required_sku_manager instanceof RequiredSkuManager) {
            return;
        }

        $all_records = array_merge($bom_records, $non_bom_records);
        if (empty($all_records)) {
            return;
        }

        $order_id = $order instanceof WC_Order ? $order->get_id() : 0;

        // Update StockMonitor internal state (state['orders']) based on contribution change
        // This keeps pending_quantity rollups accurate for dashboards
        $state = $this->load_state();
        $state_changed = false;

        // Process each line item's Required SKU contribution
        foreach ($all_records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $sku = $this->normalise_sku($record['sku'] ?? '');
            $quantity = max(0, (int) ($record['quantity'] ?? 0));
            $order_item_id = (int) ($record['order_item_id'] ?? 0);

            if ($sku === '' || $quantity <= 0) {
                continue;
            }

            // Demand is being added (order reactivated from pending/cancelled)
            if ($new_contributes && !$old_contributes) {
                // For BOM products (modules), add component SKUs, not the module SKU
                $is_module = !empty($record['is_module']);
                $components = $record['components'] ?? [];

                if ($is_module && !empty($components)) {
                    // Add each component SKU from the BOM
                    foreach ($components as $component) {
                        $component_sku = $this->normalise_sku($component['sku'] ?? '');
                        if ($component_sku === '') {
                            continue;
                        }
                        $component_qty = (int) ceil(($component['quantity'] ?? 0) * $quantity);
                        if ($component_qty > 0) {
                            $this->required_sku_manager->add_requirement($component_sku, $component_qty, [
                                'source'     => 'demand_change',
                                'order_id'   => $order_id,
                                'old_status' => $old_status,
                                'new_status' => $new_status,
                                'parent_sku' => $sku,
                            ]);
                        }
                    }
                } else {
                    // Non-BOM product: add the product SKU directly
                    $this->required_sku_manager->add_requirement($sku, $quantity, [
                        'source'     => 'demand_change',
                        'order_id'   => $order_id,
                        'old_status' => $old_status,
                        'new_status' => $new_status,
                    ]);
                }

                // Re-add to StockMonitor state for pending_quantity rollups
                if ($order_item_id > 0) {
                    $order_key = $this->build_order_key($order_id, $order_item_id);
                    $state['orders'][$order_key] = [
                        'order_id'      => $order_id,
                        'order_item_id' => $order_item_id,
                        'sku'           => $sku,
                        'quantity'      => $quantity,
                        'placeholder'   => !empty($record['placeholder']),
                        'warnings'      => $this->sanitize_warnings($record['warnings'] ?? []),
                        'updated_at'    => $this->timestamp(),
                        'context'       => 'demand_reactivated',
                        'components'    => $this->normalise_components($record['components'] ?? []),
                        'is_module'     => !empty($record['is_module']),
                    ];
                    $state_changed = true;
                }

                $this->log(sprintf(
                    'Added %d units of SKU %s to Required SKUs (order %d reactivated: %s → %s).',
                    $quantity,
                    $sku,
                    $order_id,
                    $old_status,
                    $new_status
                ));
            }
            // Demand is being removed (order moved to pending/cancelled)
            elseif (!$new_contributes && $old_contributes) {
                // For BOM products (modules), reduce component SKUs, not the module SKU
                $is_module = !empty($record['is_module']);
                $components = $record['components'] ?? [];

                if ($is_module && !empty($components)) {
                    // Reduce each component SKU from the BOM
                    foreach ($components as $component) {
                        $component_sku = $this->normalise_sku($component['sku'] ?? '');
                        if ($component_sku === '') {
                            continue;
                        }
                        $component_qty = (int) ceil(($component['quantity'] ?? 0) * $quantity);
                        if ($component_qty > 0) {
                            $this->required_sku_manager->reduce_requirement($component_sku, $component_qty, [
                                'source'     => 'demand_change',
                                'order_id'   => $order_id,
                                'old_status' => $old_status,
                                'new_status' => $new_status,
                                'parent_sku' => $sku,
                            ]);
                        }
                    }
                } else {
                    // Non-BOM product: reduce the product SKU directly
                    $this->required_sku_manager->reduce_requirement($sku, $quantity, [
                        'source'     => 'demand_change',
                        'order_id'   => $order_id,
                        'old_status' => $old_status,
                        'new_status' => $new_status,
                    ]);
                }

                // Remove from StockMonitor state to fix pending_quantity rollups
                if ($order_item_id > 0) {
                    $order_key = $this->build_order_key($order_id, $order_item_id);
                    if (isset($state['orders'][$order_key])) {
                        unset($state['orders'][$order_key]);
                        $state_changed = true;
                    }
                }

                $this->log(sprintf(
                    'Reduced %d units of SKU %s from Required SKUs (order %d deactivated: %s → %s).',
                    $quantity,
                    $sku,
                    $order_id,
                    $old_status,
                    $new_status
                ));
            }
        }

        // Persist state and recalculate only affected SKU rollups if state changed
        if ($state_changed) {
            $affected_keys = $this->extract_affected_sku_keys($all_records);
            $state['skus'] = $this->recalculate_affected_sku_rollups($state['orders'] ?? [], $state['skus'] ?? [], $affected_keys);
            $this->persist_state($state);
            $this->dispatch_state_change($state);
        }

        $direction = $new_contributes ? 'added' : 'removed';
        $this->log(sprintf(
            'Demand %s for order %d due to status change %s → %s. Processed %d items. State updated: %s.',
            $direction,
            $order_id,
            $old_status,
            $new_status,
            count($all_records),
            $state_changed ? 'yes' : 'no'
        ));
    }

    /**
     * Remove an order entry when WooCommerce deletes the associated item.
     *
     * @see https://developer.woocommerce.com/reference/hooks/woocommerce_before_delete_order_item/
     */
    public function handle_before_delete_order_item(int $item_id): void {
        if (!function_exists('wc_get_order_id_by_order_item_id')) {
            return;
        }

        $order_id = (int) wc_get_order_id_by_order_item_id($item_id);
        if ($order_id <= 0) {
            return;
        }

        $order_key = $this->build_order_key($order_id, $item_id);
        $state = $this->load_state();

        if (isset($state['orders'][$order_key])) {
            $previous_order = $state['orders'][$order_key];
            unset($state['orders'][$order_key]);
            $affected_keys = $this->extract_affected_sku_keys([$previous_order]);
            $state['skus'] = $this->recalculate_affected_sku_rollups($state['orders'] ?? [], $state['skus'] ?? [], $affected_keys);
            $this->persist_state($state);
            $this->log(sprintf('Removed order %d item %d from stock monitor state. Recalculated %d SKUs.', $order_id, $item_id, count($affected_keys)));
            $this->sync_required_skus_for_order($previous_order, null);
            $this->dispatch_state_change($state);
        }
    }

    /**
     * Sync WooCommerce product stock data into the monitor state.
     *
     * @see https://developer.woocommerce.com/reference/hooks/woocommerce_product_set_stock/
     */
    public function handle_product_set_stock($product): void {
        if (!$product instanceof WC_Product) {
            return;
        }

        $sku = $this->normalise_sku($product->get_sku());
        if ($sku === '') {
            return;
        }

        $state = $this->load_state();
        $key = strtolower($sku);

        $existing = $state['skus'][$key] ?? [];
        $state['skus'][$key] = [
            'sku'              => $sku,
            'product_id'       => (int) $product->get_id(),
            'stock_quantity'   => $this->normalise_stock_quantity($product->get_stock_quantity()),
            'stock_status'     => sanitize_text_field((string) $product->get_stock_status()),
            'backorders'       => sanitize_text_field((string) $product->get_backorders()),
            'managing_stock'   => (bool) $product->managing_stock(),
            'pending_quantity' => isset($existing['pending_quantity']) ? (int) $existing['pending_quantity'] : 0,
            'placeholder_count'=> isset($existing['placeholder_count']) ? (int) $existing['placeholder_count'] : 0,
            'warnings'         => $existing['warnings'] ?? [],
            'orders'           => $existing['orders'] ?? [],
            'kind'             => isset($existing['kind']) ? (string) $existing['kind'] : 'product',
            'parent_skus'      => isset($existing['parent_skus']) && is_array($existing['parent_skus']) ? $existing['parent_skus'] : [],
            'last_stock_sync'  => $this->timestamp(),
            'last_recalculated'=> $existing['last_recalculated'] ?? $this->timestamp(),
            'last_order_reduced' => $existing['last_order_reduced'] ?? null,
        ];

        $this->persist_state($state);
        $this->log(sprintf('Captured stock sync for SKU %s (product %d).', $sku, $product->get_id()));
        $this->dispatch_state_change($state);
    }

    /**
     * Record the last order that reduced stock for a monitored SKU.
     *
     * @see https://developer.woocommerce.com/reference/hooks/woocommerce_reduce_order_stock/
     */
    public function handle_reduce_order_stock($order): void {
        if (!$order instanceof WC_Order) {
            return;
        }

        $state = $this->load_state();
        $timestamp = $this->timestamp();

        foreach ($order->get_items('line_item') as $item) {
            if (!method_exists($item, 'get_product')) {
                continue;
            }

            $product = $item->get_product();
            if (!$product instanceof WC_Product) {
                continue;
            }

            $sku = $this->normalise_sku($product->get_sku());
            if ($sku === '') {
                continue;
            }

            $key = strtolower($sku);
            if (!isset($state['skus'][$key])) {
                $state['skus'][$key] = $this->bootstrap_rollup($sku);
            }

            $state['skus'][$key]['last_order_reduced'] = [
                'order_id'  => (int) $order->get_id(),
                'quantity'  => max(0, (int) $item->get_quantity()),
                'timestamp' => $timestamp,
            ];
        }

        $this->persist_state($state);
        $this->dispatch_state_change($state);
    }

    /**
     * Retrieve the persisted stock monitor state for dashboards.
     */
    public function get_state(): array {
        return $this->load_state();
    }

    /**
     * Refresh the monitor state from an externally computed orders snapshot.
     *
     * Used by RequiredSkuRebuildService to apply a rebuilt order state while
     * properly recalculating SKU rollups using the same logic as incremental updates.
     *
     * @param array<string, array> $orders_snapshot Map of order_key => order entry data.
     */
    public function refresh_from_snapshot(array $orders_snapshot): void {
        $state = $this->load_state();

        // Replace orders with the snapshot
        $state['orders'] = $orders_snapshot;

        // Recalculate SKU rollups using existing logic
        $state['skus'] = $this->recalculate_sku_rollups($state['orders'], $state['skus'] ?? []);

        // Persist and dispatch
        $this->persist_state($state);
        $this->log(sprintf('Stock monitor refreshed from external snapshot with %d orders.', count($orders_snapshot)));
        $this->dispatch_state_change($state);
    }

    /**
     * Provide state via filter for services that no longer depend directly on this class.
     *
     * @param array<string, mixed> $state
     *
     * @return array<string, mixed>
     */
    public function filter_state_snapshot($state): array {
        $current = $this->get_state();

        return !empty($current) ? $current : (is_array($state) ? $state : []);
    }

    /**
     * Ingest BOM record arrays and merge them into the monitor cache.
     */
    private function ingest_bom_records(array $records, string $context): void {
        if (empty($records)) {
            return;
        }

        $state = $this->load_state();
        $timestamp = $this->timestamp();

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $order_id = (int) ($record['order_id'] ?? 0);
            $order_item_id = (int) ($record['order_item_id'] ?? 0);
            $sku = $this->normalise_sku($record['sku'] ?? '');

            if ($order_id <= 0 || $order_item_id <= 0 || $sku === '') {
                continue;
            }

            $order_key = $this->build_order_key($order_id, $order_item_id);
            $previous_order = $state['orders'][$order_key] ?? null;

            $order_entry = [
                'order_id'      => $order_id,
                'order_item_id' => $order_item_id,
                'sku'           => $sku,
                'quantity'      => max(0, (int) ($record['quantity'] ?? 0)),
                'placeholder'   => !empty($record['placeholder']),
                'warnings'      => $this->sanitize_warnings($record['warnings'] ?? []),
                'updated_at'    => $timestamp,
                'context'       => $context,
                'components'    => $this->normalise_components($record['components'] ?? []),
                'is_module'     => !empty($record['is_module']),
            ];

            $state['orders'][$order_key] = $order_entry;

            $this->sync_required_skus_for_order($previous_order, $order_entry);
        }

        // Recalculate only affected SKU rollups
        $affected_keys = $this->extract_affected_sku_keys($records);
        $state['skus'] = $this->recalculate_affected_sku_rollups($state['orders'] ?? [], $state['skus'] ?? [], $affected_keys);
        $this->persist_state($state);
        $this->log(sprintf('Stock monitor ingested %d BOM %s records. Recalculated %d SKUs.', count($records), $context, count($affected_keys)));
        $this->dispatch_state_change($state);
    }

    /**
     * Rebuild aggregated SKU rollups only for affected SKUs.
     *
     * This optimized version only recalculates rollups for SKUs that were
     * affected by the change, preserving existing rollups for unaffected SKUs.
     *
     * @param array         $orders       All tracked orders.
     * @param array         $existing     Existing SKU rollups.
     * @param array<string> $affected_keys Lowercase SKU keys to recalculate.
     *
     * @return array Updated SKU rollups.
     */
    private function recalculate_affected_sku_rollups(array $orders, array $existing, array $affected_keys): array {
        if (empty($affected_keys)) {
            return $existing;
        }

        $affected_set = array_flip($affected_keys);
        $rollups = [];
        $now = $this->timestamp();

        // Start with existing rollups for unaffected SKUs
        foreach ($existing as $key => $rollup) {
            if (!isset($affected_set[$key])) {
                $rollups[$key] = $rollup;
            }
        }

        // Rebuild only affected SKUs from orders
        foreach ($orders as $order) {
            if (!is_array($order)) {
                continue;
            }

            $sku = isset($order['sku']) ? (string) $order['sku'] : '';
            if ($sku === '') {
                continue;
            }

            $key = strtolower($sku);
            $components = isset($order['components']) && is_array($order['components']) ? $order['components'] : [];

            // Check if this order affects any of the target SKUs
            $order_affects_targets = isset($affected_set[$key]);
            if (!$order_affects_targets) {
                foreach ($components as $component) {
                    $component_sku = isset($component['sku']) ? strtolower((string) $component['sku']) : '';
                    if ($component_sku !== '' && isset($affected_set[$component_sku])) {
                        $order_affects_targets = true;
                        break;
                    }
                }
            }

            if (!$order_affects_targets) {
                continue;
            }

            // Process this order for affected SKUs
            $order_quantity = max(0, (int) ($order['quantity'] ?? 0));
            $has_components = !empty($components);
            $order_is_module = !empty($order['is_module']);

            // Only process main SKU if it's affected
            if (isset($affected_set[$key])) {
                if (!isset($rollups[$key])) {
                    $baseline = $existing[$key] ?? [];
                    $rollups[$key] = $this->bootstrap_rollup($sku, $baseline);
                }

                $rollups[$key]['kind'] = ($has_components || $order_is_module) ? 'module' : ($rollups[$key]['kind'] ?? 'product');
                $rollups[$key]['pending_quantity'] += $order_quantity;

                if (!isset($rollups[$key]['parent_skus']) || !is_array($rollups[$key]['parent_skus'])) {
                    $rollups[$key]['parent_skus'] = [];
                }

                if (!empty($order['placeholder'])) {
                    $rollups[$key]['placeholder_count']++;
                }

                $warnings = isset($order['warnings']) && is_array($order['warnings']) ? $order['warnings'] : [];
                if (!empty($warnings)) {
                    $merged = array_merge($rollups[$key]['warnings'], $this->sanitize_warnings($warnings));
                    $rollups[$key]['warnings'] = array_values(array_unique($merged));
                }

                $rollups[$key]['orders'][] = [
                    'order_id'      => (int) ($order['order_id'] ?? 0),
                    'order_item_id' => (int) ($order['order_item_id'] ?? 0),
                    'quantity'      => $order_quantity,
                    'placeholder'   => !empty($order['placeholder']),
                    'updated_at'    => (int) ($order['updated_at'] ?? $now),
                ];
                $rollups[$key]['last_recalculated'] = $now;
            }

            // Process components if any are affected
            if ($has_components && $order_quantity > 0) {
                foreach ($components as $component) {
                    if (!is_array($component)) {
                        continue;
                    }

                    $component_sku = isset($component['sku']) ? (string) $component['sku'] : '';
                    if ($component_sku === '') {
                        continue;
                    }

                    $component_key = strtolower($component_sku);
                    if (!isset($affected_set[$component_key])) {
                        continue;
                    }

                    $pending = $this->calculate_component_quantity($order_quantity, $component);
                    if ($pending <= 0) {
                        continue;
                    }

                    if (!isset($rollups[$component_key])) {
                        $baseline = $existing[$component_key] ?? [];
                        $rollups[$component_key] = $this->bootstrap_rollup($component_sku, $baseline);
                    }

                    $rollups[$component_key]['kind'] = 'component';
                    $rollups[$component_key]['pending_quantity'] += $pending;

                    if (!isset($rollups[$component_key]['parent_skus']) || !is_array($rollups[$component_key]['parent_skus'])) {
                        $rollups[$component_key]['parent_skus'] = [];
                    }

                    if (!empty($order['sku'])) {
                        $rollups[$component_key]['parent_skus'][] = (string) $order['sku'];
                    }

                    if (!empty($order['placeholder'])) {
                        $rollups[$component_key]['placeholder_count']++;
                    }

                    $warnings = isset($order['warnings']) && is_array($order['warnings']) ? $order['warnings'] : [];
                    if (!empty($warnings)) {
                        $merged = array_merge($rollups[$component_key]['warnings'], $this->sanitize_warnings($warnings));
                        $rollups[$component_key]['warnings'] = array_values(array_unique($merged));
                    }

                    $rollups[$component_key]['orders'][] = [
                        'order_id'      => (int) ($order['order_id'] ?? 0),
                        'order_item_id' => (int) ($order['order_item_id'] ?? 0),
                        'quantity'      => $pending,
                        'placeholder'   => !empty($order['placeholder']),
                        'updated_at'    => $now,
                        'parent_sku'    => isset($order['sku']) ? (string) $order['sku'] : '',
                    ];
                    $rollups[$component_key]['last_recalculated'] = $now;
                }
            }
        }

        // Finalize affected rollups (trim orders, dedupe parent_skus)
        foreach ($affected_keys as $key) {
            if (!isset($rollups[$key])) {
                // SKU was removed entirely - create empty rollup
                $baseline = $existing[$key] ?? [];
                $rollups[$key] = $this->bootstrap_rollup($baseline['sku'] ?? $key, $baseline);
                $rollups[$key]['pending_quantity'] = 0;
                $rollups[$key]['placeholder_count'] = 0;
                $rollups[$key]['warnings'] = [];
                $rollups[$key]['orders'] = [];
                $rollups[$key]['last_recalculated'] = $now;
            } else {
                // Trim orders and dedupe parent_skus
                if (count($rollups[$key]['orders']) > self::MAX_ORDER_ENTRIES_PER_SKU) {
                    usort($rollups[$key]['orders'], static function (array $a, array $b): int {
                        return $b['updated_at'] <=> $a['updated_at'];
                    });
                    $rollups[$key]['orders'] = array_slice($rollups[$key]['orders'], 0, self::MAX_ORDER_ENTRIES_PER_SKU);
                }

                if (isset($rollups[$key]['parent_skus']) && is_array($rollups[$key]['parent_skus'])) {
                    $parents = array_filter(array_map([$this, 'normalise_sku'], $rollups[$key]['parent_skus']));
                    $rollups[$key]['parent_skus'] = array_values(array_unique($parents));
                } else {
                    $rollups[$key]['parent_skus'] = [];
                }
            }
        }

        return $rollups;
    }

    /**
     * Extract affected SKU keys from order entries or records.
     *
     * @param array $records Array of order/BOM records with 'sku' and optional 'components'.
     *
     * @return array<string> Lowercase SKU keys.
     */
    private function extract_affected_sku_keys(array $records): array {
        $keys = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $sku = isset($record['sku']) ? strtolower(trim((string) $record['sku'])) : '';
            if ($sku !== '') {
                $keys[$sku] = true;
            }

            $components = $record['components'] ?? [];
            if (is_array($components)) {
                foreach ($components as $component) {
                    if (!is_array($component)) {
                        continue;
                    }
                    $component_sku = isset($component['sku']) ? strtolower(trim((string) $component['sku'])) : '';
                    if ($component_sku !== '') {
                        $keys[$component_sku] = true;
                    }
                }
            }
        }

        return array_keys($keys);
    }

    /**
     * Rebuild aggregated SKU rollups from the tracked orders.
     *
     * @deprecated Use recalculate_affected_sku_rollups() for targeted updates.
     */
    private function recalculate_sku_rollups(array $orders, array $existing): array {
        $rollups = [];
        $now = $this->timestamp();

        foreach ($orders as $order) {
            if (!is_array($order)) {
                continue;
            }

            $sku = isset($order['sku']) ? (string) $order['sku'] : '';
            if ($sku === '') {
                continue;
            }

            $key = strtolower($sku);

            if (!isset($rollups[$key])) {
                $baseline = $existing[$key] ?? [];
                $rollups[$key] = $this->bootstrap_rollup($sku, $baseline);
            }

            $order_quantity = max(0, (int) ($order['quantity'] ?? 0));
            $components = isset($order['components']) && is_array($order['components']) ? $order['components'] : [];
            $has_components = !empty($components);
            $order_is_module = !empty($order['is_module']);

            $rollups[$key]['kind'] = ($has_components || $order_is_module) ? 'module' : ($rollups[$key]['kind'] ?? 'product');
            $rollups[$key]['pending_quantity'] += $order_quantity;

            if (!isset($rollups[$key]['parent_skus']) || !is_array($rollups[$key]['parent_skus'])) {
                $rollups[$key]['parent_skus'] = [];
            }

            if (!empty($order['placeholder'])) {
                $rollups[$key]['placeholder_count']++;
            }

            $warnings = isset($order['warnings']) && is_array($order['warnings']) ? $order['warnings'] : [];
            if (!empty($warnings)) {
                $merged = array_merge($rollups[$key]['warnings'], $this->sanitize_warnings($warnings));
                $rollups[$key]['warnings'] = array_values(array_unique($merged));
            }

            $rollups[$key]['orders'][] = [
                'order_id'      => (int) ($order['order_id'] ?? 0),
                'order_item_id' => (int) ($order['order_item_id'] ?? 0),
                'quantity'      => $order_quantity,
                'placeholder'   => !empty($order['placeholder']),
                'updated_at'    => (int) ($order['updated_at'] ?? $now),
            ];
            $rollups[$key]['last_recalculated'] = $now;

            if ($has_components && $order_quantity > 0) {
                $this->accumulate_component_rollups($rollups, $existing, $order, $components, $order_quantity, $now);
            }
        }

        foreach ($rollups as &$rollup) {
            if (count($rollup['orders']) > self::MAX_ORDER_ENTRIES_PER_SKU) {
                usort($rollup['orders'], static function (array $a, array $b): int {
                    return $b['updated_at'] <=> $a['updated_at'];
                });
                $rollup['orders'] = array_slice($rollup['orders'], 0, self::MAX_ORDER_ENTRIES_PER_SKU);
            }

            if (isset($rollup['parent_skus']) && is_array($rollup['parent_skus'])) {
                $parents = array_filter(array_map([$this, 'normalise_sku'], $rollup['parent_skus']));
                $rollup['parent_skus'] = array_values(array_unique($parents));
            } else {
                $rollup['parent_skus'] = [];
            }
        }
        unset($rollup);

        foreach ($existing as $key => $baseline) {
            if (!isset($rollups[$key])) {
                $rollups[$key] = $this->bootstrap_rollup($baseline['sku'] ?? $key, $baseline);
                $rollups[$key]['pending_quantity'] = 0;
                $rollups[$key]['placeholder_count'] = 0;
                $rollups[$key]['warnings'] = [];
                $rollups[$key]['orders'] = [];
                $rollups[$key]['last_recalculated'] = $now;
            }
        }

        return $rollups;
    }

    /**
     * @param array<string, array<string, mixed>> $rollups
     * @param array<string, array<string, mixed>> $existing
     * @param array<string, mixed>                $order
     * @param array<int, array<string, mixed>>    $components
     */
    private function accumulate_component_rollups(array &$rollups, array $existing, array $order, array $components, int $order_quantity, int $timestamp): void {
        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }

            $component_sku = isset($component['sku']) ? (string) $component['sku'] : '';
            if ($component_sku === '') {
                continue;
            }

            $pending = $this->calculate_component_quantity($order_quantity, $component);
            if ($pending <= 0) {
                continue;
            }

            $component_key = strtolower($component_sku);

            if (!isset($rollups[$component_key])) {
                $baseline = $existing[$component_key] ?? [];
                $rollups[$component_key] = $this->bootstrap_rollup($component_sku, $baseline);
            }

            $rollups[$component_key]['kind'] = 'component';
            $rollups[$component_key]['pending_quantity'] += $pending;

            if (!isset($rollups[$component_key]['parent_skus']) || !is_array($rollups[$component_key]['parent_skus'])) {
                $rollups[$component_key]['parent_skus'] = [];
            }

            if (!empty($order['sku'])) {
                $rollups[$component_key]['parent_skus'][] = (string) $order['sku'];
            }

            if (!empty($order['placeholder'])) {
                $rollups[$component_key]['placeholder_count']++;
            }

            $warnings = isset($order['warnings']) && is_array($order['warnings']) ? $order['warnings'] : [];
            if (!empty($warnings)) {
                $merged = array_merge($rollups[$component_key]['warnings'], $this->sanitize_warnings($warnings));
                $rollups[$component_key]['warnings'] = array_values(array_unique($merged));
            }

            $rollups[$component_key]['orders'][] = [
                'order_id'      => (int) ($order['order_id'] ?? 0),
                'order_item_id' => (int) ($order['order_item_id'] ?? 0),
                'quantity'      => $pending,
                'placeholder'   => !empty($order['placeholder']),
                'updated_at'    => $timestamp,
                'parent_sku'    => isset($order['sku']) ? (string) $order['sku'] : '',
            ];
            $rollups[$component_key]['last_recalculated'] = $timestamp;
        }
    }

    /**
     * Populate a rollup array with defaults when a SKU is first seen.
     */
    private function bootstrap_rollup(string $sku, array $baseline = []): array {
        $sku = $this->normalise_sku($sku);
        $timestamp = $this->timestamp();

        $parent_skus = [];
        if (isset($baseline['parent_skus']) && is_array($baseline['parent_skus'])) {
            foreach ($baseline['parent_skus'] as $parent) {
                $normalised = $this->normalise_sku((string) $parent);
                if ($normalised !== '') {
                    $parent_skus[$normalised] = $normalised;
                }
            }
        }

        return [
            'sku'                => $sku,
            'product_id'         => isset($baseline['product_id']) ? (int) $baseline['product_id'] : 0,
            'stock_quantity'     => $baseline['stock_quantity'] ?? null,
            'stock_status'       => isset($baseline['stock_status']) ? (string) $baseline['stock_status'] : 'unknown',
            'backorders'         => isset($baseline['backorders']) ? (string) $baseline['backorders'] : 'no',
            'managing_stock'     => isset($baseline['managing_stock']) ? (bool) $baseline['managing_stock'] : false,
            'pending_quantity'   => 0,
            'placeholder_count'  => 0,
            'warnings'           => [],
            'orders'             => [],
            'kind'               => isset($baseline['kind']) ? (string) $baseline['kind'] : 'product',
            'parent_skus'        => array_values($parent_skus),
            'last_stock_sync'    => $baseline['last_stock_sync'] ?? 0,
            'last_recalculated'  => $timestamp,
            'last_order_reduced' => $baseline['last_order_reduced'] ?? null,
        ];
    }

    private function load_state(): array {
        $state = get_option(self::OPTION_KEY, []);
        if (!is_array($state)) {
            $state = [];
        }

        if (!isset($state['orders']) || !is_array($state['orders'])) {
            $state['orders'] = [];
        }

        if (!isset($state['skus']) || !is_array($state['skus'])) {
            $state['skus'] = [];
        }

        return $state;
    }

    /**
     * Persist the monitor state using a single autoloaded option.
     */
    private function persist_state(array $state): void {
        update_option(self::OPTION_KEY, $state, false);
    }

    /**
     * Notify observers that the monitor state changed.
     */
    private function dispatch_state_change(array $state): void {
        do_action('qpm_stock_monitor_updated', $state);
    }

    /**
     * Keep the Required SKU ledger aligned with the latest order snapshot.
     */
    private function sync_required_skus_for_order(?array $previous, ?array $current): void {
        if (!$this->required_sku_manager instanceof RequiredSkuManager) {
            return;
        }

        $previous_totals = $this->extract_requirement_totals($previous);
        $current_totals = $this->extract_requirement_totals($current);

        if (empty($previous_totals) && empty($current_totals)) {
            return;
        }

        $all_skus = array_unique(array_merge(array_keys($previous_totals), array_keys($current_totals)));

        foreach ($all_skus as $sku) {
            $previous_quantity = $previous_totals[$sku] ?? 0;
            $current_quantity = $current_totals[$sku] ?? 0;
            $delta = $current_quantity - $previous_quantity;

            if ($delta > 0) {
                $this->required_sku_manager->add_requirement($sku, $delta, ['source' => 'stock_monitor']);
            } elseif ($delta < 0) {
                $this->required_sku_manager->reduce_requirement($sku, abs($delta), ['source' => 'stock_monitor']);
            }
        }
    }

    /**
     * Extract component or product shortages for the provided order snapshot.
     *
     * @return array<string,int>
     */
    private function extract_requirement_totals(?array $order): array {
        if (!is_array($order)) {
            return [];
        }

        $order_quantity = max(0, (int) ($order['quantity'] ?? 0));
        if ($order_quantity === 0) {
            return [];
        }

        $is_module = !empty($order['is_module']);
        $components = isset($order['components']) && is_array($order['components']) ? $order['components'] : [];

        if ($is_module && !empty($components)) {
            $totals = [];

            foreach ($components as $component) {
                if (!is_array($component)) {
                    continue;
                }

                $component_sku = $this->normalise_sku(isset($component['sku']) ? (string) $component['sku'] : '');
                if ($component_sku === '') {
                    continue;
                }

                $pending = $this->calculate_component_quantity($order_quantity, $component);
                if ($pending <= 0) {
                    continue;
                }

                $totals[$component_sku] = ($totals[$component_sku] ?? 0) + $pending;
            }

            return $totals;
        }

        if ($is_module) {
            return [];
        }

        $sku = $this->normalise_sku(isset($order['sku']) ? (string) $order['sku'] : '');
        if ($sku === '') {
            return [];
        }

        return [$sku => $order_quantity];
    }

    /**
     * @param mixed $components
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalise_components($components): array {
        if (!is_array($components)) {
            return [];
        }

        $normalised = [];

        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }

            $sku = $this->normalise_sku(isset($component['sku']) ? (string) $component['sku'] : '');
            if ($sku === '') {
                continue;
            }

            $quantity = $this->normalise_component_quantity($component['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }

            $entry = [
                'sku'      => $sku,
                'quantity' => $quantity,
            ];

            if (isset($component['type'])) {
                $entry['type'] = sanitize_text_field((string) $component['type']);
            }

            if (!empty($component['description'])) {
                $entry['description'] = sanitize_text_field((string) $component['description']);
            }

            if (!empty($component['position'])) {
                $entry['position'] = sanitize_text_field((string) $component['position']);
            }

            $normalised[] = $entry;
        }

        return $normalised;
    }

    private function calculate_component_quantity(int $order_quantity, array $component): int {
        if ($order_quantity <= 0) {
            return 0;
        }

        $per_parent = isset($component['quantity']) ? (float) $component['quantity'] : 0.0;
        if ($per_parent <= 0) {
            return 0;
        }

        $total = $per_parent * $order_quantity;

        return (int) max(0, ceil($total));
    }

    private function normalise_component_quantity($quantity): float {
        if (!is_numeric($quantity)) {
            return 0.0;
        }

        $value = (float) $quantity;

        return $value > 0 ? $value : 0.0;
    }

    private function normalise_sku(string $sku): string {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return sanitize_text_field($sku);
    }

    private function sanitize_warnings($warnings): array {
        if (!is_array($warnings)) {
            return [];
        }

        $clean = [];
        foreach ($warnings as $warning) {
            $clean[] = sanitize_text_field((string) $warning);
        }

        return array_values(array_filter(array_unique($clean)));
    }

    private function normalise_stock_quantity($quantity): ?float {
        if ($quantity === null) {
            return null;
        }

        if (is_numeric($quantity)) {
            return (float) $quantity;
        }

        return null;
    }

    private function build_order_key(int $order_id, int $order_item_id): string {
        return $order_id . ':' . $order_item_id;
    }

    private function timestamp(): int {
        return (int) current_time('timestamp', true);
    }

    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }
}
