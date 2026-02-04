<?php
/**
 * Caches active Purchase Order quantities to avoid repeated queries.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

/**
 * Provides cached access to active PO quantities.
 *
 * This service calculates outstanding quantities across all active POs once,
 * then returns cached results for subsequent calls within the same request.
 * Significantly reduces database queries during candidate rebuilds.
 */
class ActivePOQuantityCache {
    private const ACTIVE_STATUSES = ['outstanding', 'partially_received', 'generated'];

    /**
     * Cached map of SKU => outstanding quantity.
     *
     * @var array<string, int>|null
     */
    private static ?array $quantity_cache = null;

    /**
     * Cached map of SKU => last PO info.
     *
     * @var array<string, array{qty: int, date: string}>|null
     */
    private static ?array $last_po_cache = null;

    /**
     * Get all active PO quantities, using cache if available.
     *
     * @return array<string, int> Map of SKU => outstanding quantity.
     */
    public static function get_all_quantities(): array {
        if (self::$quantity_cache !== null) {
            return self::$quantity_cache;
        }

        self::build_cache();
        return self::$quantity_cache;
    }

    /**
     * Get outstanding quantity for a specific SKU.
     *
     * @param string $sku SKU to look up.
     *
     * @return int Outstanding quantity on active POs.
     */
    public static function get_quantity_for_sku(string $sku): int {
        $quantities = self::get_all_quantities();
        $sku_lower = strtolower(trim($sku));
        return $quantities[$sku_lower] ?? 0;
    }

    /**
     * Get last PO info for a specific SKU.
     *
     * @param string $sku SKU to look up.
     *
     * @return array{qty: int|null, date: string|null}
     */
    public static function get_last_po_for_sku(string $sku): array {
        if (self::$last_po_cache === null) {
            self::build_cache();
        }

        $sku_lower = strtolower(trim($sku));
        $info = self::$last_po_cache[$sku_lower] ?? null;

        return [
            'qty' => $info['qty'] ?? null,
            'date' => $info['date'] ?? null,
        ];
    }

    /**
     * Clear the cache. Call this after PO changes.
     */
    public static function clear(): void {
        self::$quantity_cache = null;
        self::$last_po_cache = null;
    }

    /**
     * Build the cache from active POs.
     */
    private static function build_cache(): void {
        self::$quantity_cache = [];
        self::$last_po_cache = [];

        // Query only POs with active statuses using meta_query
        $posts = get_posts([
            'post_type'   => 'quad_purchase_order',
            'post_status' => ['publish'],
            'numberposts' => -1,
            'fields'      => 'ids',
            'meta_query'  => [
                'relation' => 'OR',
                // Include POs with active status
                [
                    'key'     => '_qpm_po_status',
                    'value'   => self::ACTIVE_STATUSES,
                    'compare' => 'IN',
                ],
                // Also include POs with no status set (default to active)
                [
                    'key'     => '_qpm_po_status',
                    'compare' => 'NOT EXISTS',
                ],
                // Include POs with empty status (default to active)
                [
                    'key'     => '_qpm_po_status',
                    'value'   => '',
                    'compare' => '=',
                ],
            ],
            'orderby'     => 'date',
            'order'       => 'DESC',
        ]);

        foreach ($posts as $post_id) {
            $items = get_post_meta($post_id, '_qpm_po_items', true);
            if (!is_array($items)) {
                continue;
            }

            $po_date = get_the_date('Y-m-d', $post_id) ?: null;

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $sku = trim((string) ($item['sku'] ?? ''));
                if ($sku === '') {
                    continue;
                }

                $sku_lower = strtolower($sku);
                $ordered = (int) ($item['order_qty'] ?? $item['quantity'] ?? 0);
                $received = (int) ($item['qty_received'] ?? $item['received'] ?? 0);
                $remaining = max(0, $ordered - $received);

                // Aggregate outstanding quantities
                if ($remaining > 0) {
                    self::$quantity_cache[$sku_lower] = (self::$quantity_cache[$sku_lower] ?? 0) + $remaining;
                }

                // Track last PO info (first encountered since sorted DESC by date)
                if (!isset(self::$last_po_cache[$sku_lower])) {
                    self::$last_po_cache[$sku_lower] = [
                        'qty' => $ordered,
                        'date' => $po_date,
                    ];
                }
            }
        }
    }
}
