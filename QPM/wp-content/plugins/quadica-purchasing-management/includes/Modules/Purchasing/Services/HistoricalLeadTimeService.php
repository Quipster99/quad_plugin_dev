<?php
/**
 * Historical Lead Time Calculator Service.
 *
 * Calculates average lead times from receiving history for SKU/vendor combinations.
 * Excludes statistical outliers and caches results for performance.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class HistoricalLeadTimeService {
    /**
     * Cache TTL in seconds (8 hours).
     */
    private const CACHE_TTL = 28800;

    /**
     * Default outlier threshold in days.
     */
    private const DEFAULT_OUTLIER_THRESHOLD = 30;

    /**
     * Default analysis period in months.
     */
    private const DEFAULT_ANALYSIS_PERIOD = 12;

    /**
     * Default minimum data points required for calculation.
     */
    private const DEFAULT_MIN_DATA_POINTS = 3;

    private LoggingService $logger;

    public function __construct(LoggingService $logger) {
        $this->logger = $logger;
    }

    /**
     * Calculate average lead time for a SKU/vendor combination.
     *
     * @param string $sku Our internal SKU.
     * @param string $vendor Vendor identifier (digikey, mouser, future).
     * @return array{
     *     avg_days: float|null,
     *     data_points: int,
     *     has_history: bool,
     *     cached: bool
     * }
     */
    public function calculate_lead_time(string $sku, string $vendor): array {
        $cache_key = $this->get_cache_key($sku, $vendor);

        // Check cache first
        $cached_result = get_transient($cache_key);
        if (false !== $cached_result) {
            $this->logger->debug(sprintf(
                'Lead time cache hit for SKU: %s, Vendor: %s',
                $sku,
                $vendor
            ));

            return array_merge($cached_result, ['cached' => true]);
        }

        // Calculate from database
        $result = $this->calculate_from_history($sku, $vendor);

        // Cache the result
        set_transient($cache_key, $result, self::CACHE_TTL);

        $this->logger->info(sprintf(
            'Calculated lead time for SKU: %s, Vendor: %s - Avg: %s days, Data points: %d',
            $sku,
            $vendor,
            $result['avg_days'] !== null ? number_format($result['avg_days'], 1) : 'N/A',
            $result['data_points']
        ));

        return array_merge($result, ['cached' => false]);
    }

    /**
     * Calculate lead time from historical receiving data.
     *
     * @param string $sku Our internal SKU.
     * @param string $vendor Vendor identifier.
     * @return array{
     *     avg_days: float|null,
     *     data_points: int,
     *     has_history: bool
     * }
     */
    private function calculate_from_history(string $sku, string $vendor): array {
        global $wpdb;

        $outlier_threshold = $this->get_outlier_threshold();
        $analysis_period_months = $this->get_analysis_period();
        $min_data_points = $this->get_min_data_points();

        // Get vendor-specific PO IDs for this SKU within the analysis period
        $po_ids = $this->get_vendor_po_ids($sku, $vendor, $analysis_period_months);

        if (empty($po_ids)) {
            return [
                'avg_days' => null,
                'data_points' => 0,
                'has_history' => false,
            ];
        }

        // Query receiving log for lead times
        $table_name = $wpdb->prefix . 'received_sku_log';
        $placeholders = implode(',', array_fill(0, count($po_ids), '%d'));

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table_name is safe, $placeholders is generated
        $query = $wpdb->prepare(
            "SELECT
                rsl.po_id,
                rsl.sku,
                rsl.receive_date,
                po.post_date as po_date,
                DATEDIFF(rsl.receive_date, po.post_date) as lead_time_days
            FROM {$table_name} rsl
            INNER JOIN {$wpdb->posts} po ON rsl.po_id = po.ID
            WHERE rsl.sku = %s
            AND rsl.po_id IN ($placeholders)
            AND DATEDIFF(rsl.receive_date, po.post_date) > 0
            AND DATEDIFF(rsl.receive_date, po.post_date) <= %d
            ORDER BY rsl.receive_date DESC",
            array_merge(
                [$sku],
                $po_ids,
                [$outlier_threshold]
            )
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is prepared above
        $results = $wpdb->get_results($query);

        if (empty($results)) {
            return [
                'avg_days' => null,
                'data_points' => 0,
                'has_history' => false,
            ];
        }

        // Extract lead times
        $lead_times = array_map(function($row) {
            return (float) $row->lead_time_days;
        }, $results);

        $data_point_count = count($lead_times);

        // Check minimum data points requirement
        if ($data_point_count < $min_data_points) {
            $this->logger->debug(sprintf(
                'Insufficient data points for SKU: %s, Vendor: %s - Found: %d, Required: %d',
                $sku,
                $vendor,
                $data_point_count,
                $min_data_points
            ));

            return [
                'avg_days' => null,
                'data_points' => $data_point_count,
                'has_history' => false,
            ];
        }

        // Calculate average
        $avg_days = array_sum($lead_times) / count($lead_times);

        return [
            'avg_days' => round($avg_days, 1),
            'data_points' => $data_point_count,
            'has_history' => true,
        ];
    }

    /**
     * Get vendor PO IDs for a SKU within analysis period.
     *
     * @param string $sku Our internal SKU.
     * @param string $vendor Vendor identifier.
     * @param int $months Number of months to look back.
     * @return array<int> PO IDs.
     */
    private function get_vendor_po_ids(string $sku, string $vendor, int $months): array {
        global $wpdb;

        // Calculate cutoff date
        $cutoff_date = gmdate('Y-m-d H:i:s', strtotime("-{$months} months"));

        // Query POs for this vendor containing this SKU
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb->postmeta is safe
        $query = $wpdb->prepare(
            "SELECT DISTINCT p.ID
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm_vendor ON p.ID = pm_vendor.post_id
            INNER JOIN {$wpdb->postmeta} pm_skus ON p.ID = pm_skus.post_id
            WHERE p.post_type = 'quad_purchase_order'
            AND p.post_status = 'publish'
            AND p.post_date >= %s
            AND pm_vendor.meta_key = 'vendor'
            AND pm_vendor.meta_value = %s
            AND pm_skus.meta_key LIKE %s
            AND pm_skus.meta_value = %s
            ORDER BY p.post_date DESC",
            $cutoff_date,
            $vendor,
            'skus_%_sku',
            $sku
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query is prepared above
        $results = $wpdb->get_col($query);

        return array_map('intval', $results);
    }

    /**
     * Invalidate cache for a specific SKU/vendor combination.
     *
     * @param string $sku Our internal SKU.
     * @param string $vendor Vendor identifier.
     * @return bool True if cache was deleted.
     */
    public function invalidate_cache(string $sku, string $vendor): bool {
        $cache_key = $this->get_cache_key($sku, $vendor);
        return delete_transient($cache_key);
    }

    /**
     * Invalidate all lead time caches.
     *
     * Useful when settings change (outlier threshold, analysis period).
     *
     * @return int Number of caches invalidated.
     */
    public function invalidate_all_caches(): int {
        global $wpdb;

        // Delete all transients matching our pattern
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $wpdb->options is safe
        $deleted = $wpdb->query(
            "DELETE FROM {$wpdb->options}
            WHERE option_name LIKE '_transient_qpm_lead_time_%'
            OR option_name LIKE '_transient_timeout_qpm_lead_time_%'"
        );

        $this->logger->info(sprintf('Invalidated all lead time caches: %d entries', $deleted));

        return (int) $deleted;
    }

    /**
     * Get formatted display string for lead time.
     *
     * @param array $result Result from calculate_lead_time().
     * @return string Human-readable lead time.
     */
    public function get_display_string(array $result): string {
        if (!$result['has_history'] || $result['avg_days'] === null) {
            return __('No History', 'quadica-purchasing');
        }

        $days = $result['avg_days'];
        $data_points = $result['data_points'];

        if ($days < 1) {
            return __('< 1 day', 'quadica-purchasing');
        }

        return sprintf(
            // translators: %1$s is average days, %2$d is number of data points
            _n(
                '%1$s day (%2$d receipt)',
                '%1$s days (%2$d receipts)',
                $data_points,
                'quadica-purchasing'
            ),
            number_format_i18n($days, 1),
            $data_points
        );
    }

    /**
     * Get cache key for SKU/vendor combination.
     *
     * @param string $sku Our internal SKU.
     * @param string $vendor Vendor identifier.
     * @return string Transient key.
     */
    private function get_cache_key(string $sku, string $vendor): string {
        return 'qpm_lead_time_' . md5($sku . '|' . $vendor);
    }

    /**
     * Get outlier threshold from settings.
     *
     * @return int Maximum lead time in days to include.
     */
    private function get_outlier_threshold(): int {
        return (int) get_option('qpm_lead_time_outlier_threshold', self::DEFAULT_OUTLIER_THRESHOLD);
    }

    /**
     * Get analysis period from settings.
     *
     * @return int Number of months to analyze.
     */
    private function get_analysis_period(): int {
        return (int) get_option('qpm_lead_time_analysis_period', self::DEFAULT_ANALYSIS_PERIOD);
    }

    /**
     * Get minimum data points requirement from settings.
     *
     * @return int Minimum receipts required for calculation.
     */
    private function get_min_data_points(): int {
        return (int) get_option('qpm_lead_time_min_data_points', self::DEFAULT_MIN_DATA_POINTS);
    }
}
