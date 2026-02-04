<?php
/**
 * Catalog seeder service for Required SKU population.
 *
 * Scans the WooCommerce product catalog for LED, Component, and Resold products
 * (both published and private) and ensures they exist in the Required SKU backlog.
 * Products without active order demand are seeded with qty=0 for reorder assessment.
 * Discontinued products are excluded from seeding.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;
use WC_Product;

class CatalogSeeder {
    /**
     * Product type meta key used to classify products.
     */
    private const PRODUCT_TYPE_META_KEY = 'product_type';

    /**
     * Product types that should be seeded into Required SKU backlog.
     *
     * @var array<int, string>
     */
    private array $target_product_types = [
        'led',
        'component',
        'resold',
    ];

    /**
     * Batch size for product queries to avoid memory spikes.
     */
    private const BATCH_SIZE = 100;

    /**
     * Category slug for discontinued products (excluded from seeding).
     */
    private const DISCONTINUED_CATEGORY_SLUG = 'discontinued-products';

    /**
     * Required SKU manager for creating/checking backlog entries.
     */
    private RequiredSkuManager $required_sku_manager;

    /**
     * Optional logger for surfacing seeding activity.
     */
    private ?LoggingService $logger;

    public function __construct(RequiredSkuManager $required_sku_manager, ?LoggingService $logger = null) {
        $this->required_sku_manager = $required_sku_manager;
        $this->logger = $logger;
    }

    /**
     * Register hooks for automatic catalog seeding.
     */
    public function register_hooks(): void {
        // Seed catalog before PO candidate rebuild (priority 5, before rebuild at 10)
        // Accept 0 args to avoid PHP 8 "too many arguments" error from backlog payload
        add_action('qpm_required_sku_backlog_updated', [$this, 'maybe_seed_catalog'], 5, 0);

        // Also run on scheduled rebuild
        add_action('qpm_po_rebuild_candidates', [$this, 'seed_catalog'], 5);
    }

    /**
     * Conditionally seed catalog if not recently seeded.
     *
     * Prevents seeding on every backlog update by checking a timestamp.
     * Full seeding runs at most once per hour via this hook.
     */
    public function maybe_seed_catalog(): void {
        $last_seed = (int) get_option('qpm_catalog_last_seeded', 0);
        $now = time();

        // Only seed if more than 1 hour since last seed
        if (($now - $last_seed) < HOUR_IN_SECONDS) {
            return;
        }

        $this->seed_catalog();
    }

    /**
     * Scan catalog and seed Required SKU backlog with target product types.
     *
     * Uses an optimized SQL query to find only products that are:
     * - Of target product_type (led, component, resold)
     * - Not already in the Required SKU backlog
     * - Not in the discontinued category
     *
     * This avoids loading hundreds of products into memory just to skip them.
     *
     * @return array{seeded: int, skipped: int, errors: int} Seeding statistics.
     */
    public function seed_catalog(): array {
        $stats = [
            'seeded'  => 0,
            'skipped' => 0,
            'errors'  => 0,
        ];

        // Get only the products that need seeding (not already in backlog)
        $missing_products = $this->get_products_missing_from_backlog();

        if (empty($missing_products)) {
            update_option('qpm_catalog_last_seeded', time(), false);
            return $stats;
        }

        // Process each missing product individually to minimize memory usage
        foreach ($missing_products as $product_data) {
            $result = $this->seed_product($product_data);

            if ($result === 'seeded') {
                $stats['seeded']++;
            } elseif ($result === 'skipped') {
                $stats['skipped']++;
            } else {
                $stats['errors']++;
            }

            // Clear object cache periodically to prevent memory buildup
            if (($stats['seeded'] + $stats['skipped'] + $stats['errors']) % 50 === 0) {
                wp_cache_flush();
            }
        }

        // Update last seeded timestamp
        update_option('qpm_catalog_last_seeded', time(), false);

        $this->log(sprintf(
            'Catalog seeding complete. Processed: %d, Seeded: %d, Skipped: %d, Errors: %d',
            count($missing_products),
            $stats['seeded'],
            $stats['skipped'],
            $stats['errors']
        ));

        return $stats;
    }

    /**
     * Get products that need seeding (not already in Required SKU backlog).
     *
     * Uses a single optimized SQL query to find products that:
     * - Have a target product_type (led, component, resold)
     * - Have a SKU defined
     * - Are published or private
     * - Don't already have a matching Required SKU post
     * - Are not in the discontinued category
     *
     * @return array<int, array{product_id: int, sku: string, product_type: string}> Products needing seeding.
     */
    private function get_products_missing_from_backlog(): array {
        global $wpdb;

        // Get the discontinued category term ID
        $discontinued_term = get_term_by('slug', self::DISCONTINUED_CATEGORY_SLUG, 'product_cat');
        $discontinued_term_id = $discontinued_term instanceof \WP_Term ? $discontinued_term->term_id : 0;

        // Build the product types for the IN clause
        $type_placeholders = implode(',', array_fill(0, count($this->target_product_types), '%s'));

        // Query to find products missing from backlog
        // This joins products with their SKU and product_type meta,
        // then LEFT JOINs to Required SKU posts to find those without matches
        $sql = $wpdb->prepare(
            "SELECT DISTINCT
                p.ID as product_id,
                sku_meta.meta_value as sku,
                type_meta.meta_value as product_type
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} sku_meta
                ON p.ID = sku_meta.post_id
                AND sku_meta.meta_key = '_sku'
                AND sku_meta.meta_value != ''
            INNER JOIN {$wpdb->postmeta} type_meta
                ON p.ID = type_meta.post_id
                AND type_meta.meta_key = %s
                AND type_meta.meta_value IN ({$type_placeholders})
            LEFT JOIN {$wpdb->posts} req_sku
                ON req_sku.post_type = 'quad_required_sku'
                AND req_sku.post_status = 'publish'
                AND req_sku.post_title = sku_meta.meta_value
            WHERE p.post_type = 'product'
                AND p.post_status IN ('publish', 'private')
                AND req_sku.ID IS NULL
            ORDER BY p.ID ASC
            LIMIT 500",
            array_merge(
                [self::PRODUCT_TYPE_META_KEY],
                $this->target_product_types
            )
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is prepared above
        $results = $wpdb->get_results($sql, ARRAY_A);

        if (!is_array($results)) {
            return [];
        }

        // Filter out discontinued products (checking term relationships)
        if ($discontinued_term_id > 0) {
            $results = array_filter($results, function ($row) use ($discontinued_term_id) {
                return !has_term($discontinued_term_id, 'product_cat', (int) $row['product_id']);
            });
        }

        return array_values($results);
    }

    /**
     * Seed a single product into the Required SKU backlog.
     *
     * @param array{product_id: int, sku: string, product_type: string} $product_data Product data from query.
     *
     * @return string 'seeded', 'skipped', or 'error'.
     */
    private function seed_product(array $product_data): string {
        $sku = trim((string) ($product_data['sku'] ?? ''));
        $product_id = (int) ($product_data['product_id'] ?? 0);
        $product_type = $this->normalise_product_type((string) ($product_data['product_type'] ?? ''));

        if ($sku === '' || $product_id <= 0) {
            return 'error';
        }

        // Verify product type is in target list (should always be true from query, but double-check)
        if (!in_array($product_type, $this->target_product_types, true)) {
            return 'skipped';
        }

        // Seed with qty=0 (no active demand, but eligible for reorder assessment)
        try {
            $created = $this->required_sku_manager->ensure_exists($sku, [
                'source'       => 'catalog_seeder',
                'product_id'   => $product_id,
                'product_type' => $product_type,
            ]);

            if ($created) {
                return 'seeded';
            }

            // ensure_exists returned false - already exists
            return 'skipped';
        } catch (\Throwable $e) {
            $this->log(sprintf(
                'Error seeding SKU %s: %s',
                $sku,
                $e->getMessage()
            ));
            return 'error';
        }
    }

    /**
     * Normalise product type value to match target list.
     *
     * Handles variations like underscores, mixed case, extra spaces.
     *
     * @param string $value Raw product type value.
     *
     * @return string Normalised product type.
     */
    private function normalise_product_type(string $value): string {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }

        // Replace underscores with spaces, collapse multiple spaces
        $value = str_replace('_', ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value);

        // Map to canonical values
        $value = trim($value);

        // Handle potential variations
        $mappings = [
            'led'       => 'led',
            'component' => 'component',
            'resold'    => 'resold',
        ];

        return $mappings[$value] ?? $value;
    }

    /**
     * Get the target product types for seeding.
     *
     * @return array<int, string> Array of product type values.
     */
    public function get_target_product_types(): array {
        return $this->target_product_types;
    }

    /**
     * Check if catalog seeding is due based on timestamp.
     *
     * @return bool True if seeding should run.
     */
    public function is_seeding_due(): bool {
        $last_seed = (int) get_option('qpm_catalog_last_seeded', 0);
        return (time() - $last_seed) >= HOUR_IN_SECONDS;
    }

    /**
     * Get timestamp of last catalog seeding.
     *
     * @return int Unix timestamp or 0 if never seeded.
     */
    public function get_last_seeded(): int {
        return (int) get_option('qpm_catalog_last_seeded', 0);
    }

    /**
     * Force reset the seeding timestamp to allow immediate re-seeding.
     */
    public function reset_seeding_timestamp(): void {
        delete_option('qpm_catalog_last_seeded');
    }

    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }
}
