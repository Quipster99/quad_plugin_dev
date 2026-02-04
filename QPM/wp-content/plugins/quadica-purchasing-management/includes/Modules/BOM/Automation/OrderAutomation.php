<?php
/**
 * WooCommerce integration layer that drives BOM generation from order events.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Automation;

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerator;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMDeletionService;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationResult;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository;
use QuadicaPurchasingManagement\Services\LoggingService;
use Throwable;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

class OrderAutomation {
    private BOMGenerator $generator;

    private BOMRepository $repository;

    private ?LoggingService $logger;

    /**
     * Meta key for storing order item signature to detect meaningful changes.
     *
     * @var string
     */
    private const SIGNATURE_META_KEY = '_qpm_order_item_signature';


    /**
     * Current signature algorithm version.
     * Increment when signature inputs change to invalidate old signatures.
     *
     * @var string
     */
    private const SIGNATURE_VERSION = 'v1';

    /**
     * Allowed `product_type` values that should produce BOM records.
     *
     * @var array<int, string>
     */
    private static array $permitted_product_types = ['led module', 'color mixer', 'special order'];

    /**
     * Order statuses that should trigger automatic generation on transition.
     *
     * Only 'process' status generates BOMs - this means order is released for production.
     *
     * @var array<int, string>
     */
    private array $generation_statuses = [
        'process',
    ];

    /**
     * Order statuses that should trigger BOM removal when transitioning FROM 'process'.
     *
     * @deprecated No longer used - BOMs are now preserved on status changes.
     * @var array<int, string>
     */
    private array $removal_statuses = [];

    /**
     * Order statuses that do NOT contribute to Required SKU demand.
     *
     * All statuses EXCEPT these contribute demand.
     * This allows orders to be tracked for purchasing even before/after production.
     *
     * @var array<int, string>
     */
    private static array $non_contributing_statuses = [
        'pending',
        'cancelled',
        'quote',
        'completed',
        'refunded',
        'failed',
        'scheduled',
    ];

    /**
     * Get the list of order statuses that contribute to Required SKU demand.
     *
     * Returns all WooCommerce order statuses except those in $non_contributing_statuses.
     * Used by the hourly Required SKU rebuild service and status change listeners.
     *
     * @return array<int, string> Array of status slugs (without 'wc-' prefix).
     */
    public static function get_contributing_statuses(): array {
        if (!function_exists('wc_get_order_statuses')) {
            // Fallback if WooCommerce not loaded - common contributing statuses
            return ['process', 'processing', 'on-hold'];
        }

        $all_statuses = wc_get_order_statuses();
        $contributing = [];

        foreach (array_keys($all_statuses) as $status_key) {
            // Remove 'wc-' prefix to get the slug
            $status_slug = str_replace('wc-', '', $status_key);

            if (!in_array($status_slug, self::$non_contributing_statuses, true)) {
                $contributing[] = $status_slug;
            }
        }

        return $contributing;
    }

    /**
     * Get the list of order statuses that do NOT contribute to Required SKU demand.
     *
     * @return array<int, string> Array of non-contributing status slugs.
     */
    public static function get_non_contributing_statuses(): array {
        return self::$non_contributing_statuses;
    }

    /**
     * Check if an order status contributes to Required SKU demand.
     *
     * @param string $status Order status (without 'wc-' prefix).
     *
     * @return bool True if status contributes demand, false otherwise.
     */
    public static function status_contributes_demand_static(string $status): bool {
        return !in_array($status, self::$non_contributing_statuses, true);
    }

    /**
     * Check if a product needs BOM generation based on product type.
     *
     * Uses Tier 1 of the BOM eligibility logic: checks if the product's
     * product_type meta is in the permitted list (led module, color mixer,
     * special order).
     *
     * This is a simplified static check that ONLY examines product_type.
     * It does NOT check for BOM templates or existing BOMs (Tiers 2/3).
     *
     * Used by the Required SKU rebuild service to determine:
     * - If product needs BOM → expect BOM components as requirements
     * - If product doesn't need BOM → count product SKU directly
     *
     * @param \WC_Product|null $product WooCommerce product object.
     *
     * @return bool True if product type requires BOM generation.
     */
    public static function product_type_needs_bom(?\WC_Product $product): bool {
        if (!$product instanceof \WC_Product) {
            return false;
        }

        $raw_type = (string) $product->get_meta('product_type', true);
        if ($raw_type === '') {
            return false;
        }

        // Normalise: lowercase, replace separators with spaces, collapse whitespace
        $normalised = strtolower(trim($raw_type));
        $normalised = str_replace(['_', '-'], ' ', $normalised);
        $normalised = preg_replace('/\s+/', ' ', $normalised);

        return in_array($normalised, self::$permitted_product_types, true);
    }

    /**
     * Get the permitted product types that require BOM generation.
     *
     * @return array<int, string> Array of permitted product type values.
     */
    public static function get_permitted_product_types(): array {
        return self::$permitted_product_types;
    }

    public function __construct(BOMGenerator $generator, BOMRepository $repository, ?LoggingService $logger = null) {
        $this->generator = $generator;
        $this->repository = $repository;
        $this->logger = $logger;

        // Dynamically build removal statuses from all WooCommerce statuses except 'process'
        // This ensures coverage of core statuses (pending, on-hold, processing, completed, cancelled,
        // refunded, failed, trash) plus any custom statuses (quote, scheduled, manufacturing, etc.)
        $this->removal_statuses = $this->build_removal_statuses();
    }

    public function register_hooks(): void {
        add_action('woocommerce_new_order', [$this, 'handle_new_order'], 20, 2);
        add_action('woocommerce_saved_order_items', [$this, 'handle_save_order_items'], 20, 2);
        add_action('woocommerce_order_status_changed', [$this, 'handle_order_status_changed'], 20, 4);
        add_action('woocommerce_before_delete_order_item', [$this, 'handle_before_delete_order_item'], 20, 1);

        // Phone Orders for WooCommerce Pro integration
        add_action('wpo_order_created', [$this, 'handle_phone_order_created'], 20, 2);
        add_action('wpo_order_updated', [$this, 'handle_phone_order_updated'], 20, 2);
    }

    public function handle_new_order(int $order_id, ?WC_Order $order = null): void {
        $order = $order instanceof WC_Order ? $order : wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return;
        }

        // Only process BOMs if order is in 'process' status
        // New orders default to 'pending' and should NOT trigger BOM generation
        $status = $order->get_status();
        if (!in_array($status, $this->generation_statuses, true)) {
            $this->log_info(sprintf(
                'Skipping BOM generation for new order %d with status "%s" (not in generation_statuses).',
                $order_id,
                $status
            ));
            return;
        }

        $this->process_order($order, [
            'context' => 'new_order',
        ]);
    }

    public function handle_save_order_items(int $order_id, $items): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        // TEMPORARY DEBUG - remove after testing
        $this->debug_log("handle_save_order_items called for order {$order_id}");

        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            $this->debug_log("Order {$order_id} not found, returning");
            return;
        }

        // Only process BOMs if order is in 'process' status
        // Editing items on non-'process' orders should NOT trigger BOM generation
        $status = $order->get_status();
        $this->debug_log("Order {$order_id} status: {$status}, generation_statuses: " . implode(',', $this->generation_statuses));

        if (!in_array($status, $this->generation_statuses, true)) {
            $this->debug_log("Order {$order_id} status '{$status}' not in generation_statuses, skipping");
            $this->log_info(sprintf(
                'Skipping BOM generation for order %d items save with status "%s" (not in generation_statuses).',
                $order_id,
                $status
            ));
            return;
        }

        // Gate BOM regeneration using signature comparison
        // Skip if line items haven't changed and BOMs already exist
        $this->debug_log("Order {$order_id} calling should_skip_bom_processing");
        if ($this->should_skip_bom_processing($order, 'order_items_saved')) {
            $this->debug_log("Order {$order_id} should_skip_bom_processing returned true, skipping");
            return;
        }

        $this->debug_log("Order {$order_id} proceeding to process_order");
        $this->process_order($order, [
            'context' => 'order_items_saved',
            'force'   => true,
        ]);
        $this->debug_log("Order {$order_id} process_order completed");
    }

    /**
     * Temporary debug logging - uses WooCommerce logger.
     * REMOVE AFTER DEBUGGING.
     */
    private function debug_log(string $message): void {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->debug($message, ['source' => 'qpm-bom-debug']);
        }
    }

    public function handle_order_status_changed(int $order_id, string $old_status, string $new_status, WC_Order $order): void {
        if ($old_status === $new_status) {
            return;
        }

        // Check if demand contribution changes based on status transition
        // BOMs are PRESERVED - only demand tracking is updated
        if ($this->should_emit_demand_change($old_status, $new_status)) {
            $this->emit_demand_change($order, $old_status, $new_status);
            // Don't return early - may also need to generate BOMs if transitioning TO process
        }

        // Check if transitioning TO 'process' status (generate BOMs)
        if (!in_array($new_status, $this->generation_statuses, true)) {
            return;
        }

        // Gate BOM regeneration using signature comparison
        // Skip if line items haven't changed and BOMs already exist
        if ($this->should_skip_bom_processing($order, 'status_changed')) {
            return;
        }

        $this->process_order($order, [
            'context' => 'status_changed',
            'force'   => true,
        ]);
    }

    public function handle_before_delete_order_item(int $item_id): void {
        if (!function_exists('wc_get_order_id_by_order_item_id')) {
            return;
        }

        $order_id = wc_get_order_id_by_order_item_id($item_id);
        if (!$order_id) {
            return;
        }

        $bom_id = $this->repository->get_order_bom($order_id, $item_id);
        if ($bom_id) {
            wp_trash_post($bom_id);
            $this->log_info(sprintf('Trashed order BOM %d after item %d was removed from order %d.', $bom_id, $item_id, $order_id));
        }
    }

    /**
     * Handle order created via Phone Orders for WooCommerce Pro.
     *
     * Triggered by the 'wpo_order_created' hook when a new order is created
     * through the Phone Orders admin interface.
     *
     * @param WC_Order $order The newly created order.
     * @param array    $cart  The cart data used to create the order.
     *
     * @return void
     */
    public function handle_phone_order_created(WC_Order $order, array $cart): void {
        $order_id = $order->get_id();
        $status = $order->get_status();

        $this->debug_log("handle_phone_order_created called for order {$order_id} with status {$status}");

        // Only process BOMs if order is in a generation status
        if (!in_array($status, $this->generation_statuses, true)) {
            $this->log_info(sprintf(
                'Skipping BOM generation for Phone Order %d with status "%s" (not in generation_statuses).',
                $order_id,
                $status
            ));
            return;
        }

        $this->log_info(sprintf(
            'Processing BOM generation for new Phone Order %d with status "%s".',
            $order_id,
            $status
        ));

        $this->process_order($order, [
            'context' => 'phone_order_created',
        ]);
    }

    /**
     * Handle order updated via Phone Orders for WooCommerce Pro.
     *
     * Triggered by the 'wpo_order_updated' hook when an existing order is modified
     * through the Phone Orders admin interface. This includes adding, removing,
     * or modifying line items.
     *
     * @param WC_Order $order The updated order.
     * @param array    $cart  The cart data used to update the order.
     *
     * @return void
     */
    public function handle_phone_order_updated(WC_Order $order, array $cart): void {
        $order_id = $order->get_id();
        $status = $order->get_status();

        $this->debug_log("handle_phone_order_updated called for order {$order_id} with status {$status}");

        // Only process BOMs if order is in a generation status
        if (!in_array($status, $this->generation_statuses, true)) {
            $this->log_info(sprintf(
                'Skipping BOM generation for updated Phone Order %d with status "%s" (not in generation_statuses).',
                $order_id,
                $status
            ));
            return;
        }

        // Gate BOM regeneration using signature comparison
        // Skip if line items haven't changed and BOMs already exist for all eligible items
        if ($this->should_skip_bom_processing($order, 'phone_order_updated')) {
            $this->debug_log("Order {$order_id} should_skip_bom_processing returned true, skipping");
            return;
        }

        $this->log_info(sprintf(
            'Processing BOM generation for updated Phone Order %d with status "%s".',
            $order_id,
            $status
        ));

        $this->process_order($order, [
            'context' => 'phone_order_updated',
            'force'   => true,
        ]);
    }

    /**
     * Determine if a demand change event should be emitted based on status transition.
     *
     * A demand change occurs when an order moves between contributing and non-contributing statuses.
     * Contributing statuses: all except 'pending' and 'cancelled'.
     *
     * @param string $old_status Previous order status (without 'wc-' prefix).
     * @param string $new_status New order status (without 'wc-' prefix).
     *
     * @return bool True if demand change should be emitted, false otherwise.
     */
    private function should_emit_demand_change(string $old_status, string $new_status): bool {
        $old_contributes = self::status_contributes_demand_static($old_status);
        $new_contributes = self::status_contributes_demand_static($new_status);

        // Emit if contribution status changes
        return $old_contributes !== $new_contributes;
    }

    /**
     * Check if a status contributes to Required SKU demand.
     *
     * @param string $status Order status (without 'wc-' prefix).
     *
     * @return bool True if status contributes demand, false otherwise.
     */
    private function status_contributes_demand(string $status): bool {
        return self::status_contributes_demand_static($status);
    }

    /**
     * Emit a demand change event when order status affects Required SKU contributions.
     *
     * BOMs are PRESERVED - this method only signals that demand tracking should be updated.
     * The StockMonitor listens to this hook and recalculates Required SKU quantities.
     *
     * @param WC_Order $order      The order whose demand changed.
     * @param string   $old_status Previous order status (without 'wc-' prefix).
     * @param string   $new_status New order status (without 'wc-' prefix).
     *
     * @return void
     */
    private function emit_demand_change(WC_Order $order, string $old_status, string $new_status): void {
        $order_id = $order->get_id();
        $old_contributes = $this->status_contributes_demand($old_status);
        $new_contributes = $this->status_contributes_demand($new_status);

        $bom_records = [];
        $non_bom_records = [];

        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $product = $item->get_product();
            $sku = $product ? (string) $product->get_sku() : '';
            $quantity = (int) $item->get_quantity();

            if ($sku === '' || $quantity <= 0) {
                continue;
            }

            $bom_id = $this->repository->get_order_bom($order_id, $item_id);

            $record = [
                'bom_id'        => $bom_id,
                'order_id'      => $order_id,
                'order_number'  => $order->get_order_number(),
                'order_item_id' => $item_id,
                'sku'           => $sku,
                'quantity'      => $quantity,
                'placeholder'   => false,
                'warnings'      => [],
                'components'    => [],
                'is_module'     => false,
            ];

            if ($bom_id) {
                // Fetch full BOM data for StockMonitor state reconstruction
                $bom_data = $this->get_bom_data_for_demand($bom_id);
                $record['placeholder'] = $bom_data['placeholder'];
                $record['warnings'] = $bom_data['warnings'];
                $record['components'] = $bom_data['components'];
                $record['is_module'] = $bom_data['is_module'];
                $bom_records[] = $record;
            } elseif (!self::product_type_needs_bom($product)) {
                // Only add to non_bom_records if the product truly doesn't need a BOM.
                // Products that need BOMs but don't have one yet will be handled by
                // process_order() → quadica_boms_created, which fires after this.
                $non_bom_records[] = $record;
            }
            // Products needing BOMs but without one yet are intentionally skipped here.
            // They'll be processed via quadica_boms_created after BOM generation.
        }

        /**
         * Fires when an order's demand contribution changes due to status transition.
         *
         * This hook signals that Required SKU quantities should be recalculated.
         * BOMs are NOT deleted - they are preserved for potential order reactivation.
         *
         * Listeners should:
         * - Add demand if $new_contributes is true and $old_contributes is false
         * - Remove demand if $new_contributes is false and $old_contributes is true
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
        do_action(
            'quadica_order_demand_changed',
            $bom_records,
            $non_bom_records,
            $order,
            $old_contributes,
            $new_contributes,
            $old_status,
            $new_status
        );

        $direction = $new_contributes ? 'added' : 'removed';
        $this->log_info(sprintf(
            'Order %d demand %s due to status change %s → %s. BOMs preserved. %d BOM items, %d non-BOM items.',
            $order_id,
            $direction,
            $old_status,
            $new_status,
            count($bom_records),
            count($non_bom_records)
        ));
    }

    /**
     * @deprecated No longer used - BOMs are now preserved on status changes.
     */
    private function should_remove_boms(string $old_status, string $new_status): bool {
        return false; // BOMs are never removed on status changes anymore
    }

    /**
     * Build removal statuses array from WooCommerce statuses.
     *
     * Excludes statuses where BOMs should persist:
     * - 'process': The production status where BOMs are actively used.
     * - 'processing' (Ready to Ship): Orders often toggle back to Process from here,
     *   so BOMs are preserved to avoid spurious regeneration/notifications.
     *
     * BOMs ARE removed for:
     * - Cancellation states: cancelled, refunded, failed, trash
     * - Pre-production states: pending, on-hold, quote
     * - Post-production: completed (order shipped, BOMs no longer needed)
     * - Other custom statuses not explicitly preserved
     *
     * @see https://developer.woocommerce.com/docs/wc_get_order_statuses/
     *
     * @return array<int, string> Array of status slugs (without 'wc-' prefix).
     */
    private function build_removal_statuses(): array {
        // Statuses where BOMs should be preserved (not removed)
        $preserve_statuses = [
            'process',    // Production status - BOMs are actively used
            'processing', // Ready to Ship - often toggles back to Process
        ];

        if (!function_exists('wc_get_order_statuses')) {
            // Fallback if WooCommerce not loaded yet - use common core statuses minus preserved
            $this->log_warn('wc_get_order_statuses() not available, using fallback removal statuses.');
            return [
                'pending',
                'on-hold',
                'completed',
                'cancelled',
                'refunded',
                'failed',
                'trash',
            ];
        }

        $all_statuses = wc_get_order_statuses();
        $removal_statuses = [];

        foreach (array_keys($all_statuses) as $status_key) {
            // Remove 'wc-' prefix to get the slug
            $status_slug = str_replace('wc-', '', $status_key);

            // Skip statuses where BOMs should be preserved
            if (in_array($status_slug, $preserve_statuses, true)) {
                continue;
            }

            $removal_statuses[] = $status_slug;
        }

        return $removal_statuses;
    }

    private function process_order(WC_Order $order, array $options = []): void {
        $force = !empty($options['force']);
        $created_records = [];
        $modified_records = [];
        $non_bom_records = [];

        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $product = $item->get_product();
            if (!$this->should_generate_bom_for_product($product, $order->get_id(), $item_id)) {
                $non_bom_record = $this->build_non_bom_event_record($order, $item);
                if ($non_bom_record !== null) {
                    $non_bom_records[] = $non_bom_record;
                }

                $this->log_info(sprintf(
                    'Skipping BOM generation for order %d (item %d); product does not require BOM.',
                    $order->get_id(),
                    $item_id
                ));

                continue;
            }

            try {
                $existing_bom_id = $this->repository->get_order_bom($order->get_id(), $item_id);
                $payload = $this->build_order_item_payload($item, $options);

                $context = $this->generator->build_context(
                    $order,
                    $item_id,
                    $payload,
                    $existing_bom_id,
                    $force
                );

                $result = $this->generator->generate($context);
                $this->handle_generation_result($result, $order->get_id(), $item_id);

                if ($result->get_bom_post_id()) {
                    $record = $this->build_event_record($order, $item, $result);

                    if ($result->is_new_record()) {
                        $created_records[] = $record;
                    } else {
                        $modified_records[] = $record;
                    }
                }
            } catch (Throwable $exception) {
                $this->log_error(sprintf(
                    'Failed generating BOM for order %d (item %d): %s',
                    $order->get_id(),
                    $item_id,
                    $exception->getMessage()
                ));
            }
        }

        if (!empty($created_records)) {
            /**
             * Fires after automation creates one or more order BOM records.
             *
             * Each record in $created_records follows the documented schema in
             * {@see OrderAutomation::build_event_record()}.
             *
             * @see https://developer.wordpress.org/reference/functions/do_action/
             *
             * @param array<int, array<string, mixed>> $created_records Event payload.
             * @param WC_Order                         $order           Order context.
             */
            do_action('quadica_boms_created', $created_records, $order);
        }

        if (!empty($modified_records)) {
            /**
             * Fires after automation updates one or more existing order BOM records.
             *
             * Record schema matches {@see OrderAutomation::build_event_record()}.
             *
             * @see https://developer.wordpress.org/reference/functions/do_action/
             *
             * @param array<int, array<string, mixed>> $modified_records Event payload.
             * @param WC_Order                          $order            Order context.
             */
            do_action('quadica_bom_modified', $modified_records, $order);
        }

        if (!empty($non_bom_records)) {
            /**
             * Surface non-BOM line items so purchasing can record required SKUs.
             *
             * @see https://developer.wordpress.org/reference/functions/do_action/
             *
             * @param array<int, array<string, mixed>> $non_bom_records Event payload.
             * @param WC_Order                          $order            Order context.
             */
            do_action('quadica_non_bom_items_processed', $non_bom_records, $order);
        }

        // Store signature after successful processing (created or modified BOMs)
        // Only store if order is in Process status and we actually processed BOMs
        if ((!empty($created_records) || !empty($modified_records)) && $order->get_status() === 'process') {
            $this->store_signature($order, $this->build_order_signature($order));
        }
    }

    private function build_order_item_payload(WC_Order_Item_Product $item, array $options = []): array {
        $product = $item->get_product();

        $payload = [
            'sku'      => $product ? (string) $product->get_sku() : '',
            'quantity' => (int) $item->get_quantity(),
        ];

        $custom_sku = (string) $item->get_meta('Custom SKU', true);
        if ($custom_sku !== '') {
            $payload['custom_sku'] = $custom_sku;
            $base = $this->derive_base_type($custom_sku);
            if ($base !== '') {
                $payload['base_type'] = $base;
            }
        }

        $base_type_meta = (string) $item->get_meta('Base Type', true);
        if ($base_type_meta !== '') {
            $payload['base_type'] = strtoupper($base_type_meta);
        }

        $led_map = $item->get_meta('LED Positions', true);
        if (is_array($led_map) && !empty($led_map)) {
            $payload['leds'] = $this->normalise_led_positions($led_map);
        }

        if (!empty($options['placeholder_reason'])) {
            $payload['placeholder_reason'] = (string) $options['placeholder_reason'];
        }

        if (!empty($options['missing_components']) && is_array($options['missing_components'])) {
            $payload['missing_components'] = array_values($options['missing_components']);
        }

        return $payload;
    }

    /**
     * @param array<int|string, mixed> $led_map
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalise_led_positions(array $led_map): array {
        $normalised = [];

        foreach ($led_map as $position => $value) {
            if (empty($value)) {
                continue;
            }

            $sku = is_array($value) && isset($value['sku']) ? (string) $value['sku'] : (string) $value;
            if ($sku === '') {
                continue;
            }

            $normalised[] = [
                'led_sku'    => $sku,
                'position'   => is_string($position) ? $position : (string) ($position + 1),
                'description'=> is_array($value) && isset($value['description']) ? (string) $value['description'] : '',
            ];
        }

        return $normalised;
    }

    /**
     * Build standardized event payload describing a generated BOM.
     *
     * @see https://developer.wordpress.org/reference/functions/do_action/
     *
     * @return array<string, mixed>
     */
    private function build_event_record(WC_Order $order, WC_Order_Item_Product $item, BOMGenerationResult $result): array {
        $product = $item->get_product();
        $meta = $result->get_meta();
        $components = [];
        $is_module = false;

        if (isset($meta['components']) && is_array($meta['components'])) {
            $components = $meta['components'];
        }

        if (!empty($meta['is_module'])) {
            $is_module = true;
        }

        // Read _qpm_bom_incomplete meta to determine if BOM needs review
        $bom_id = $result->get_bom_post_id();
        $is_incomplete = (bool) get_post_meta($bom_id, '_qpm_bom_incomplete', true);

        return [
            'bom_id'        => $bom_id,
            'order_id'      => $order->get_id(),
            'order_number'  => $order->get_order_number(),
            'order_item_id' => $item->get_id(),
            'sku'           => $product ? (string) $product->get_sku() : '',
            'quantity'      => (int) $item->get_quantity(),
            'strategy'      => isset($meta['strategy']) && is_string($meta['strategy']) ? $meta['strategy'] : 'unknown',
            'placeholder'   => $result->is_placeholder(),
            'is_incomplete' => $is_incomplete,
            'warnings'      => $result->get_warnings(),
            'meta'          => $meta,
            'components'    => $components,
            'is_module'     => $is_module,
        ];
    }

    private function build_non_bom_event_record(WC_Order $order, WC_Order_Item_Product $item): ?array {
        $product = $item->get_product();
        if (!$product instanceof WC_Product) {
            return null;
        }

        $sku = trim((string) $product->get_sku());
        $quantity = max(0, (int) $item->get_quantity());

        if ($sku === '' || $quantity <= 0) {
            return null;
        }

        return [
            'bom_id'        => null,
            'order_id'      => $order->get_id(),
            'order_number'  => $order->get_order_number(),
            'order_item_id' => $item->get_id(),
            'sku'           => $sku,
            'quantity'      => $quantity,
            'strategy'      => 'no_bom_required',
            'placeholder'   => false,
            'warnings'      => [],
            'meta'          => [
                'strategy'    => 'no_bom_required',
                'order_id'    => $order->get_id(),
                'order_item'  => $item->get_id(),
                'is_module'   => false,
            ],
            'components'    => [],
            'is_module'     => false,
        ];
    }

    private function derive_base_type(string $value): string {
        if ($value === '') {
            return '';
        }

        if (preg_match('/^([A-Z]{2}-\d{2})/i', $value, $matches)) {
            return strtoupper($matches[1]);
        }

        return '';
    }

    /**
     * Determine if a product should generate a BOM record.
     *
     * Uses a three-tier decision process:
     * 1. Check if product_type matches the permitted whitelist (led_module, color_mixer, special_order)
     * 2. If not matched, check if a BOM template exists for this product's SKU
     * 3. If not matched, check if an order BOM already exists for this order item
     *
     * This prevents finished modules with valid BOM templates from being misclassified as
     * non-BOM consumables and incorrectly added to the Required SKU backlog.
     *
     * @param WC_Product|null $product  The product to evaluate.
     * @param int             $order_id Order ID for existing BOM lookup (0 if not available).
     * @param int             $item_id  Order item ID for existing BOM lookup (0 if not available).
     *
     * @return bool True if BOM generation should proceed, false if product should be treated as non-BOM.
     */
    private function should_generate_bom_for_product(?WC_Product $product, int $order_id = 0, int $item_id = 0): bool {
        if (!$product instanceof WC_Product) {
            return false;
        }

        $sku = (string) $product->get_sku();

        // Tier 1: Check product_type whitelist
        $raw_type = (string) $product->get_meta('product_type', true);
        if ($raw_type !== '') {
            $normalised = $this->normalise_product_type($raw_type);
            if (in_array($normalised, self::$permitted_product_types, true)) {
                $this->log_debug(sprintf(
                    'BOM generation approved for SKU "%s" (product_type: "%s" → "%s")',
                    $sku,
                    $raw_type,
                    $normalised
                ));
                return true;
            }
        }

        // Tier 2: Check if BOM template exists for this SKU
        $template_id = $this->repository->find_template_by_sku($sku);
        if ($template_id) {
            $this->log_info(sprintf(
                'BOM generation approved for SKU "%s" (product_type: "%s" not in whitelist, but BOM template %d exists)',
                $sku,
                $raw_type,
                $template_id
            ));
            return true;
        }

        // Tier 3: Check if order BOM already exists
        if ($order_id > 0 && $item_id > 0) {
            $existing_bom_id = $this->repository->get_order_bom($order_id, $item_id);
            if ($existing_bom_id) {
                $this->log_info(sprintf(
                    'BOM generation approved for SKU "%s" (product_type: "%s" not in whitelist, but order BOM %d already exists)',
                    $sku,
                    $raw_type,
                    $existing_bom_id
                ));
                return true;
            }
        }

        // No criteria matched - treat as non-BOM item
        $this->log_info(sprintf(
            'BOM generation DENIED for SKU "%s" (product_type: "%s", no template, no existing BOM)',
            $sku,
            $raw_type
        ));

        return false;
    }

    private function normalise_product_type(string $value): string {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }

        $value = str_replace(['_', '-'], ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value);

        return $value;
    }

    private function handle_generation_result(BOMGenerationResult $result, int $order_id, int $item_id): void {
        $bom_id = $result->get_bom_post_id();
        if ($bom_id) {
            $this->log_info(sprintf(
                'Generated BOM %d for order %d (item %d). Placeholder: %s',
                $bom_id,
                $order_id,
                $item_id,
                $result->is_placeholder() ? 'yes' : 'no'
            ));
        }

        foreach ($result->get_warnings() as $warning) {
            $this->log_warn(sprintf(
                'Generation warning for order %d (item %d): %s',
                $order_id,
                $item_id,
                $warning
            ));
        }
    }

    /**
     * Build a versioned signature from order line items for change detection.
     *
     * The signature captures meaningful product data that affects BOM generation:
     * - Product ID and variation ID
     * - SKU and quantity
     * - Custom SKU, Base Type, LED Positions (WAPF fields)
     *
     * Used to gate BOM regeneration when orders toggle between statuses
     * without actual line item changes.
     *
     * @param WC_Order $order The order to build signature for.
     *
     * @return string Versioned signature in format "v1:<md5hash>".
     */
    private function build_order_signature(WC_Order $order): string {
        $items_data = [];

        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $product = $item->get_product();

            // Build item data array matching build_order_item_payload() sources
            $item_data = [
                'order_item_id' => (int) $item_id,
                'product_id'    => $product ? (int) $product->get_id() : 0,
                'variation_id'  => $product && method_exists($product, 'get_parent_id') && $product->get_parent_id() > 0
                    ? (int) $product->get_id()
                    : 0,
                'sku'           => $product ? (string) $product->get_sku() : '',
                'quantity'      => (int) $item->get_quantity(),
            ];

            // Include WAPF fields - use same accessors as build_order_item_payload()
            $custom_sku = (string) $item->get_meta('Custom SKU', true);
            if ($custom_sku !== '') {
                $item_data['custom_sku'] = $custom_sku;
            }

            $base_type = (string) $item->get_meta('Base Type', true);
            if ($base_type !== '') {
                $item_data['base_type'] = strtoupper($base_type);
            }

            $led_map = $item->get_meta('LED Positions', true);
            if (is_array($led_map) && !empty($led_map)) {
                // Normalize using same method as build_order_item_payload()
                $item_data['leds'] = $this->normalise_led_positions($led_map);
            }

            $items_data[] = $item_data;
        }

        // Sort by order_item_id for deterministic ordering
        usort($items_data, function ($a, $b) {
            return $a['order_item_id'] <=> $b['order_item_id'];
        });

        // Generate versioned hash
        $json = wp_json_encode($items_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $hash = md5($json !== false ? $json : '');

        return self::SIGNATURE_VERSION . ':' . $hash;
    }

    /**
     * Get stored order item signature.
     *
     * @param WC_Order $order The order to get signature for.
     *
     * @return string|null Stored signature or null if not set.
     */
    private function get_stored_signature(WC_Order $order): ?string {
        $signature = $order->get_meta(self::SIGNATURE_META_KEY, true);
        return is_string($signature) && $signature !== '' ? $signature : null;
    }

    /**
     * Store order item signature.
     *
     * @param WC_Order $order     The order to store signature for.
     * @param string   $signature The signature to store.
     *
     * @return void
     */
    private function store_signature(WC_Order $order, string $signature): void {
        $order->update_meta_data(self::SIGNATURE_META_KEY, $signature);
        $order->save_meta_data();

        $this->log_debug(sprintf(
            'Stored order item signature for order %d: %s',
            $order->get_id(),
            $signature
        ));
    }

    /**
     * Check if order has existing BOMs for any line items.
     *
     * @param WC_Order $order The order to check.
     *
     * @return bool True if at least one BOM exists, false otherwise.
     */
    private function order_has_boms(WC_Order $order): bool {
        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $bom_id = $this->repository->get_order_bom($order->get_id(), $item_id);
            if ($bom_id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if all eligible line items have BOMs.
     *
     * Used by lazy backfill to ensure we don't skip processing when new items
     * have been added to an order that already has BOMs for other items.
     *
     * @param WC_Order $order The order to check.
     *
     * @return bool True if all eligible items have BOMs, false if any eligible item is missing a BOM.
     */
    private function all_eligible_items_have_boms(WC_Order $order): bool {
        $order_id = $order->get_id();
        $this->debug_log("all_eligible_items_have_boms for order {$order_id}:");

        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $product = $item->get_product();
            $sku = $product ? $product->get_sku() : 'no-product';

            // Skip items that don't require BOMs
            if (!$this->should_generate_bom_for_product($product, $order->get_id(), $item_id)) {
                $this->debug_log("  item {$item_id} (SKU: {$sku}): not eligible for BOM, skipping");
                continue;
            }

            // Check if this eligible item has a BOM
            $bom_id = $this->repository->get_order_bom($order->get_id(), $item_id);
            $this->debug_log("  item {$item_id} (SKU: {$sku}): eligible, BOM ID = " . ($bom_id ?: 'NONE'));
            if (!$bom_id) {
                $this->debug_log("  -> Found eligible item WITHOUT BOM, returning false");
                return false; // Found an eligible item without a BOM
            }
        }

        $this->debug_log("  -> All eligible items have BOMs, returning true");
        return true; // All eligible items have BOMs
    }

    /**
     * Check if BOM processing should be skipped based on signature comparison.
     *
     * Implements the gating logic:
     * 1. If signature matches AND BOMs exist → skip processing (return true)
     * 2. If signature missing but BOMs exist for ALL eligible items → lazy backfill, skip (return true)
     *    If signature missing but some eligible items lack BOMs → allow processing (return false)
     * 3. If signature different OR BOMs missing → allow processing (return false)
     *
     * @param WC_Order $order   The order to evaluate.
     * @param string   $context Description for logging (e.g., 'status_changed', 'items_saved').
     *
     * @return bool True if processing should be skipped, false if processing should proceed.
     */
    private function should_skip_bom_processing(WC_Order $order, string $context): bool {
        $order_id = $order->get_id();
        $current_signature = $this->build_order_signature($order);
        $stored_signature = $this->get_stored_signature($order);
        $has_boms = $this->order_has_boms($order);

        // TEMPORARY DEBUG
        $this->debug_log("should_skip_bom_processing for order {$order_id}:");
        $this->debug_log("  stored_signature: " . ($stored_signature ?? 'NULL'));
        $this->debug_log("  current_signature: {$current_signature}");
        $this->debug_log("  has_boms: " . ($has_boms ? 'true' : 'false'));
        $this->debug_log("  signatures_match: " . ($stored_signature === $current_signature ? 'true' : 'false'));

        // Case 1: Signature matches and BOMs exist - skip processing
        if ($stored_signature !== null && $stored_signature === $current_signature && $has_boms) {
            $this->debug_log("  -> Case 1: Signatures match and BOMs exist, SKIPPING");
            $this->log_debug(sprintf(
                'Skipping BOM processing for order %d (%s): signature unchanged (%s) and BOMs exist.',
                $order_id,
                $context,
                $current_signature
            ));
            return true;
        }

        // Case 2: No signature but BOMs exist - lazy backfill
        // Only skip if ALL eligible items have BOMs (handles new items added to old orders)
        if ($stored_signature === null && $has_boms) {
            $this->debug_log("  -> Case 2: No signature but BOMs exist, checking all_eligible_items_have_boms");
            $all_covered = $this->all_eligible_items_have_boms($order);
            $this->debug_log("  -> all_covered: " . ($all_covered ? 'true' : 'false'));
            if ($all_covered) {
                $this->store_signature($order, $current_signature);
                $this->debug_log("  -> All items covered, storing signature and SKIPPING");
                $this->log_info(sprintf(
                    'Lazy backfill: stored signature for order %d with existing BOMs (%s). Skipping regeneration.',
                    $order_id,
                    $current_signature
                ));
                return true;
            }
            // Some eligible items don't have BOMs - proceed with processing
            $this->debug_log("  -> Some items missing BOMs, PROCEEDING");
            $this->log_info(sprintf(
                'Order %d has BOMs but not for all eligible items. Proceeding with BOM processing.',
                $order_id
            ));
            return false;
        }

        // Case 3: Signature changed or no BOMs - proceed with processing
        if ($stored_signature !== null && $stored_signature !== $current_signature) {
            $this->log_info(sprintf(
                'Order %d signature changed (%s → %s). Proceeding with BOM processing.',
                $order_id,
                $stored_signature,
                $current_signature
            ));
        } elseif (!$has_boms) {
            $this->log_debug(sprintf(
                'Order %d has no BOMs. Proceeding with BOM processing.',
                $order_id
            ));
        }

        return false;
    }

    private function log_debug(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->debug($message);
        }
    }

    private function log_info(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }

    private function log_warn(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->warn($message);
        }
    }

    private function log_error(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->error($message);
        }
    }

    /**
     * Get BOM data needed for demand/StockMonitor state reconstruction.
     *
     * Extracts component details, placeholder status, and module flag from BOM post.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return array{placeholder: bool, warnings: array, components: array, is_module: bool}
     */
    private function get_bom_data_for_demand(int $bom_id): array {
        $result = [
            'placeholder' => false,
            'warnings'    => [],
            'components'  => [],
            'is_module'   => false,
        ];

        if ($bom_id <= 0) {
            return $result;
        }

        // Check if this is a placeholder BOM
        $is_placeholder = (bool) get_post_meta($bom_id, '_is_placeholder', true);
        $result['placeholder'] = $is_placeholder;

        // Check if this is a module (LED module product)
        $is_module = (bool) get_post_meta($bom_id, '_is_module', true);
        $result['is_module'] = $is_module;

        // Get warnings if any
        $warnings = get_post_meta($bom_id, '_warnings', true);
        if (is_array($warnings)) {
            $result['warnings'] = $warnings;
        }

        // Build component list from BOM fields
        // Components come from non_led_components and leds_and_positions ACF fields
        $components = [];

        // Non-LED components (resistors, connectors, etc.)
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
                    $components[] = [
                        'sku'      => $sku,
                        'quantity' => $qty,
                        'type'     => 'component',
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
                $components[] = [
                    'sku'      => $sku,
                    'quantity' => (float) $qty,
                    'type'     => 'led',
                ];
            }
        }

        $result['components'] = $components;

        return $result;
    }
}
