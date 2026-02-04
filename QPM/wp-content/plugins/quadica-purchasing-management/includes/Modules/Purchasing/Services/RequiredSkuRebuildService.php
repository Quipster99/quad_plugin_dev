<?php
/**
 * Service for rebuilding Required SKU backlog from source orders and BOMs.
 *
 * Acts as an hourly reconciliation backstop to ensure Required SKU quantities
 * match the actual BOM data from contributing orders.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Modules\BOM\Automation\OrderAutomation;
use QuadicaPurchasingManagement\Services\LoggingService;
use WC_Order;
use WC_Order_Item_Product;

class RequiredSkuRebuildService {
    /**
     * Rolling window in days for order scanning.
     * Orders older than this are logged as anomalies but not included in rebuild.
     */
    private const ROLLING_WINDOW_DAYS = 180;

    /**
     * Action Scheduler hook name for hourly rebuild.
     */
    public const SCHEDULED_HOOK = 'qpm_required_sku_rebuild';

    /**
     * Option key for storing last rebuild timestamp.
     */
    private const LAST_REBUILD_OPTION = 'qpm_required_sku_last_rebuild';

    private RequiredSkuManager $required_sku_manager;

    private StockMonitor $stock_monitor;

    private ?LoggingService $logger;

    public function __construct(
        RequiredSkuManager $required_sku_manager,
        StockMonitor $stock_monitor,
        ?LoggingService $logger = null
    ) {
        $this->required_sku_manager = $required_sku_manager;
        $this->stock_monitor = $stock_monitor;
        $this->logger = $logger;
    }

    /**
     * Register hooks for scheduled rebuild and WP-CLI.
     */
    public function register_hooks(): void {
        // Register the scheduled action handler
        add_action(self::SCHEDULED_HOOK, [$this, 'run_rebuild']);

        // Schedule hourly rebuild if not already scheduled
        add_action('init', [$this, 'schedule_hourly_rebuild']);
    }

    /**
     * Schedule the hourly rebuild if not already scheduled.
     */
    public function schedule_hourly_rebuild(): void {
        // Prefer Action Scheduler if available
        if (function_exists('as_has_scheduled_action') && function_exists('as_schedule_recurring_action')) {
            if (!as_has_scheduled_action(self::SCHEDULED_HOOK)) {
                as_schedule_recurring_action(
                    time() + HOUR_IN_SECONDS,
                    HOUR_IN_SECONDS,
                    self::SCHEDULED_HOOK,
                    [],
                    'quadica-purchasing'
                );
                $this->log('Scheduled hourly Required SKU rebuild via Action Scheduler.');
            }
        } else {
            // Fallback to wp_schedule_event
            if (!wp_next_scheduled(self::SCHEDULED_HOOK)) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::SCHEDULED_HOOK);
                $this->log('Scheduled hourly Required SKU rebuild via wp_cron.');
            }
        }
    }

    /**
     * Run the full rebuild process.
     *
     * @param bool $dry_run If true, compute but don't apply changes.
     *
     * @return array{
     *     success: bool,
     *     orders_scanned: int,
     *     orders_with_boms: int,
     *     skus_updated: int,
     *     skus_zeroed: int,
     *     skus_created: int,
     *     anomaly_orders: array<int, array{order_id: int, status: string, date: string}>,
     *     duration_ms: float,
     *     error: string
     * }
     */
    public function run_rebuild(bool $dry_run = false): array {
        $start_time = microtime(true);

        $result = [
            'success' => false,
            'orders_scanned' => 0,
            'orders_with_boms' => 0,
            'skus_updated' => 0,
            'skus_zeroed' => 0,
            'skus_created' => 0,
            'anomaly_orders' => [],
            'duration_ms' => 0,
            'error' => '',
        ];

        try {
            // Step 1: Get contributing orders within rolling window
            $orders_data = $this->fetch_contributing_orders();
            $result['orders_scanned'] = $orders_data['total_count'];
            $result['anomaly_orders'] = $orders_data['anomalies'];

            // Step 2: Extract BOM data and aggregate SKU requirements
            $aggregation = $this->aggregate_requirements($orders_data['orders']);
            $result['orders_with_boms'] = $aggregation['orders_with_boms'];

            // NOTE: PO quantities are NOT subtracted here. The backlog represents
            // true demand from orders. The ReorderAssessmentService accounts for
            // quantities already on order via the 'co' metric in its formulas.
            // Previously, PO quantities were subtracted here AND in the assessment,
            // causing double-counting that made gating too restrictive.

            // Step 3: Build state snapshot for StockMonitor
            $state_snapshot = $this->build_state_snapshot($orders_data['orders'], $aggregation);

            if (!$dry_run) {
                // Step 4: Refresh StockMonitor state first (before backlog sync
                // triggers downstream rebuilds)
                $this->refresh_stock_monitor_state($state_snapshot);

                // Step 5: Sync backlog from computed snapshot
                // This dispatches qpm_required_sku_backlog_updated which triggers
                // PO candidate rebuild via PurchaseOrderManager::handle_backlog_updated()
                $sync_result = $this->required_sku_manager->sync_from_snapshot($aggregation['sku_totals']);
                $result['skus_updated'] = $sync_result['updated'];
                $result['skus_zeroed'] = $sync_result['zeroed'];
                $result['skus_created'] = $sync_result['created'];

                // Step 6: Store last rebuild timestamp
                update_option(self::LAST_REBUILD_OPTION, time(), false);
            }

            $result['success'] = true;

        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
            $this->log_error('Required SKU rebuild failed: ' . $e->getMessage());
        }

        $result['duration_ms'] = round((microtime(true) - $start_time) * 1000, 2);

        $this->log(sprintf(
            'Required SKU rebuild %s. Scanned %d orders, %d with BOMs. Updated %d SKUs, zeroed %d, created %d. Duration: %.2fms.',
            $result['success'] ? 'completed' : 'failed',
            $result['orders_scanned'],
            $result['orders_with_boms'],
            $result['skus_updated'],
            $result['skus_zeroed'],
            $result['skus_created'],
            $result['duration_ms']
        ));

        return $result;
    }

    /**
     * Fetch orders in contributing statuses within the rolling window.
     *
     * Uses date_after filter to limit query to rolling window, then runs a
     * separate lightweight query for anomalies (older contributing orders).
     *
     * @return array{
     *     orders: array<int, WC_Order>,
     *     total_count: int,
     *     anomalies: array<int, array{order_id: int, status: string, date: string}>
     * }
     */
    private function fetch_contributing_orders(): array {
        $contributing_statuses = OrderAutomation::get_contributing_statuses();
        $cutoff_date = gmdate('Y-m-d', strtotime('-' . self::ROLLING_WINDOW_DAYS . ' days'));

        $orders = [];
        $total_count = 0;

        // Query orders in contributing statuses WITHIN the rolling window
        // Use date_after to filter at DB level, not in PHP
        $page = 1;
        $per_page = 100;

        do {
            $query_args = [
                'status' => array_map(fn($s) => 'wc-' . $s, $contributing_statuses),
                'limit' => $per_page,
                'page' => $page,
                'orderby' => 'ID',
                'order' => 'ASC',
                'return' => 'objects',
                'date_created' => '>=' . $cutoff_date,
            ];

            $batch = wc_get_orders($query_args);

            if (empty($batch)) {
                break;
            }

            foreach ($batch as $order) {
                if (!$order instanceof WC_Order) {
                    continue;
                }

                $total_count++;
                $orders[$order->get_id()] = $order;
            }

            $page++;
        } while (count($batch) === $per_page);

        // Separate query for anomalies: contributing orders OLDER than window
        // This is a lightweight IDs-only query to identify stuck orders
        $anomalies = $this->fetch_anomaly_orders($contributing_statuses, $cutoff_date);

        return [
            'orders' => $orders,
            'total_count' => $total_count,
            'anomalies' => $anomalies,
        ];
    }

    /**
     * Fetch anomaly orders (contributing status but older than rolling window).
     *
     * @param array  $contributing_statuses Statuses that contribute demand.
     * @param string $cutoff_date           Cutoff date (Y-m-d format).
     *
     * @return array<int, array{order_id: int, status: string, date: string}>
     */
    private function fetch_anomaly_orders(array $contributing_statuses, string $cutoff_date): array {
        $anomalies = [];

        // Query for orders older than cutoff in contributing statuses
        // Limit to 100 to avoid overwhelming the log
        $query_args = [
            'status' => array_map(fn($s) => 'wc-' . $s, $contributing_statuses),
            'limit' => 100,
            'orderby' => 'date',
            'order' => 'ASC',
            'return' => 'objects',
            'date_created' => '<' . $cutoff_date,
        ];

        $old_orders = wc_get_orders($query_args);

        foreach ($old_orders as $order) {
            if (!$order instanceof WC_Order) {
                continue;
            }

            $order_date = $order->get_date_created();
            $order_date_str = $order_date ? $order_date->format('Y-m-d H:i:s') : '';

            $anomalies[] = [
                'order_id' => $order->get_id(),
                'status' => $order->get_status(),
                'date' => $order_date_str,
            ];

            $this->log(sprintf(
                'Anomaly: Order %d (%s) in contributing status "%s" is older than %d days.',
                $order->get_id(),
                $order_date_str,
                $order->get_status(),
                self::ROLLING_WINDOW_DAYS
            ));
        }

        return $anomalies;
    }

    /**
     * Aggregate SKU requirements from order BOMs and non-BOM items.
     *
     * Handles two cases:
     * 1. Products that need BOMs (led module, color mixer, special order):
     *    - If BOM exists → aggregate component SKUs
     *    - If BOM missing → skip (BOM generation is gated to 'process' status)
     * 2. Products that don't need BOMs (heatsinks, resold items, etc.):
     *    - Count the product SKU directly as a requirement
     *
     * @param array<int, WC_Order> $orders Orders to process.
     *
     * @return array{
     *     sku_totals: array<string, int>,
     *     orders_with_boms: int,
     *     order_items: array<string, array{order_id: int, order_item_id: int, sku: string, quantity: int, components: array, is_module: bool}>
     * }
     */
    private function aggregate_requirements(array $orders): array {
        $sku_totals = [];
        $order_items = [];
        $orders_with_boms = 0;

        foreach ($orders as $order) {
            $order_has_bom = false;

            foreach ($order->get_items('line_item') as $item_id => $item) {
                if (!$item instanceof WC_Order_Item_Product) {
                    continue;
                }

                $product = $item->get_product();
                $sku = $product ? trim((string) $product->get_sku()) : '';
                $quantity = max(0, (int) $item->get_quantity());

                if ($sku === '' || $quantity <= 0) {
                    continue;
                }

                // Check if this product type needs a BOM
                $needs_bom = OrderAutomation::product_type_needs_bom($product);

                // Check for existing BOM
                $bom_id = $this->get_order_bom($order->get_id(), (int) $item_id);

                if ($needs_bom) {
                    // Product SHOULD have a BOM
                    if (!$bom_id) {
                        // BOM missing - skip this item
                        // BOM generation is gated to 'process' status via OrderAutomation
                        // If order has already been in 'process' but BOM is missing, it's an
                        // anomaly that should be fixed manually, not by the rebuild service
                        $this->log(sprintf(
                            'Order %d item %d (SKU: %s) needs BOM but has none - skipping.',
                            $order->get_id(),
                            $item_id,
                            $sku
                        ));
                        continue;
                    }

                    $order_has_bom = true;

                    // Extract BOM components
                    $bom_data = $this->extract_bom_data($bom_id);

                    $order_key = $order->get_id() . ':' . $item_id;
                    $order_items[$order_key] = [
                        'order_id' => $order->get_id(),
                        'order_item_id' => (int) $item_id,
                        'sku' => $sku,
                        'quantity' => $quantity,
                        'components' => $bom_data['components'],
                        'is_module' => $bom_data['is_module'],
                        'placeholder' => $bom_data['placeholder'],
                    ];

                    // Aggregate component SKUs from the BOM
                    if (!empty($bom_data['components'])) {
                        foreach ($bom_data['components'] as $component) {
                            $component_sku = $this->normalise_sku($component['sku'] ?? '');
                            if ($component_sku === '') {
                                continue;
                            }

                            $component_qty = $this->calculate_component_quantity(
                                $quantity,
                                (float) ($component['quantity'] ?? 0)
                            );

                            if ($component_qty > 0) {
                                $sku_totals[$component_sku] = ($sku_totals[$component_sku] ?? 0) + $component_qty;
                            }
                        }
                    }
                    // Note: If BOM exists but has no components (placeholder or incomplete),
                    // we intentionally do NOT add the parent/module SKU as a requirement.
                    // Only the BOM's component SKUs should appear in Required SKUs.
                } else {
                    // Product does NOT need a BOM (heatsinks, resold items, etc.)
                    // Count the product SKU directly as a requirement
                    $sku_totals[$sku] = ($sku_totals[$sku] ?? 0) + $quantity;

                    // Track in order_items for StockMonitor state
                    $order_key = $order->get_id() . ':' . $item_id;
                    $order_items[$order_key] = [
                        'order_id' => $order->get_id(),
                        'order_item_id' => (int) $item_id,
                        'sku' => $sku,
                        'quantity' => $quantity,
                        'components' => [],
                        'is_module' => false,
                        'placeholder' => false,
                    ];
                }
            }

            if ($order_has_bom) {
                $orders_with_boms++;
            }
        }

        return [
            'sku_totals' => $sku_totals,
            'orders_with_boms' => $orders_with_boms,
            'order_items' => $order_items,
        ];
    }

    /**
     * Get BOM post ID for an order item.
     *
     * @param int $order_id Order ID.
     * @param int $item_id  Order item ID.
     *
     * @return int|null BOM post ID or null if not found.
     */
    private function get_order_bom(int $order_id, int $item_id): ?int {
        if ($order_id <= 0 || $item_id <= 0) {
            return null;
        }

        $query = [
            'post_type' => 'quad_order_bom',
            'post_status' => 'any',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => [
                'relation' => 'AND',
                [
                    'key' => '_qpm_order_id',
                    'value' => $order_id,
                    'compare' => '=',
                ],
                [
                    'key' => '_qpm_item_id',
                    'value' => $item_id,
                    'compare' => '=',
                ],
            ],
        ];

        $posts = get_posts($query);

        return $posts ? (int) $posts[0] : null;
    }

    /**
     * Extract BOM data from a BOM post.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return array{
     *     components: array<int, array{sku: string, quantity: float, type: string}>,
     *     is_module: bool,
     *     placeholder: bool
     * }
     */
    private function extract_bom_data(int $bom_id): array {
        $result = [
            'components' => [],
            'is_module' => false,
            'placeholder' => false,
        ];

        if ($bom_id <= 0) {
            return $result;
        }

        $result['placeholder'] = (bool) get_post_meta($bom_id, '_is_placeholder', true);
        $result['is_module'] = (bool) get_post_meta($bom_id, '_is_module', true);

        // Non-LED components
        // ACF field structure: component_sku, qty, description
        $non_led = function_exists('get_field') ? get_field('non_led_components', $bom_id) : [];
        if (is_array($non_led)) {
            foreach ($non_led as $component) {
                if (!is_array($component)) {
                    continue;
                }
                $sku = isset($component['component_sku']) ? trim((string) $component['component_sku']) : '';
                $qty = isset($component['qty']) ? (float) $component['qty'] : 0;
                if ($sku !== '' && $qty > 0) {
                    $result['components'][] = [
                        'sku' => $sku,
                        'quantity' => $qty,
                        'type' => 'component',
                    ];
                }
            }
        }

        // LEDs - each row represents 1 LED at a position, aggregate by SKU
        // ACF field structure: led_sku, position, description
        $leds = function_exists('get_field') ? get_field('leds_and_positions', $bom_id) : [];
        if (is_array($leds)) {
            $led_counts = [];
            foreach ($leds as $led) {
                if (!is_array($led)) {
                    continue;
                }
                $sku = isset($led['led_sku']) ? trim((string) $led['led_sku']) : '';
                if ($sku !== '') {
                    $led_counts[$sku] = ($led_counts[$sku] ?? 0) + 1;
                }
            }
            foreach ($led_counts as $sku => $qty) {
                $result['components'][] = [
                    'sku' => $sku,
                    'quantity' => (float) $qty,
                    'type' => 'led',
                ];
            }
        }

        // If has components, it's a module
        if (!empty($result['components'])) {
            $result['is_module'] = true;
        }

        return $result;
    }

    /**
     * Build state snapshot for StockMonitor refresh.
     *
     * @param array<int, WC_Order> $orders      Orders processed.
     * @param array                $aggregation Aggregation results.
     *
     * @return array<string, array> State snapshot compatible with StockMonitor.
     */
    private function build_state_snapshot(array $orders, array $aggregation): array {
        $state = [
            'orders' => [],
            'skus' => [],
        ];

        $timestamp = (int) current_time('timestamp', true);

        foreach ($aggregation['order_items'] as $order_key => $item_data) {
            $state['orders'][$order_key] = [
                'order_id' => $item_data['order_id'],
                'order_item_id' => $item_data['order_item_id'],
                'sku' => $item_data['sku'],
                'quantity' => $item_data['quantity'],
                'placeholder' => $item_data['placeholder'],
                'warnings' => [],
                'updated_at' => $timestamp,
                'context' => 'rebuild',
                'components' => $item_data['components'],
                'is_module' => $item_data['is_module'],
            ];
        }

        return $state;
    }

    /**
     * Refresh StockMonitor state from rebuild snapshot.
     *
     * Uses StockMonitor::refresh_from_snapshot() to properly recalculate
     * SKU rollups using the same logic as incremental updates.
     *
     * @param array $state_snapshot State data to apply.
     */
    private function refresh_stock_monitor_state(array $state_snapshot): void {
        $this->stock_monitor->refresh_from_snapshot($state_snapshot['orders'] ?? []);
        $this->log('StockMonitor state refreshed from rebuild snapshot.');
    }

    /**
     * Calculate component quantity based on order quantity and per-parent quantity.
     *
     * @param int   $order_quantity Order item quantity.
     * @param float $per_parent     Component quantity per parent unit.
     *
     * @return int Ceiling of total component quantity.
     */
    private function calculate_component_quantity(int $order_quantity, float $per_parent): int {
        if ($order_quantity <= 0 || $per_parent <= 0) {
            return 0;
        }

        return (int) ceil($per_parent * $order_quantity);
    }

    /**
     * Normalise SKU string.
     *
     * @param string $sku Raw SKU.
     *
     * @return string Normalised SKU.
     */
    private function normalise_sku(string $sku): string {
        $sku = trim($sku);
        return $sku === '' ? '' : sanitize_text_field($sku);
    }

    /**
     * Get the timestamp of the last rebuild.
     *
     * @return int Unix timestamp or 0 if never run.
     */
    public function get_last_rebuild_time(): int {
        return (int) get_option(self::LAST_REBUILD_OPTION, 0);
    }

    /**
     * Log informational message.
     *
     * @param string $message Message to log.
     */
    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }

    /**
     * Log error message.
     *
     * @param string $message Error message to log.
     */
    private function log_error(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->error($message);
        }
    }

}
