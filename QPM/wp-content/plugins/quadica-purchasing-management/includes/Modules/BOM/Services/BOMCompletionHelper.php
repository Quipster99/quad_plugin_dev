<?php
/**
 * Helper for determining and syncing BOM completion status.
 *
 * Provides a canonical source of truth for whether a BOM is incomplete,
 * and syncs the cached `_qpm_bom_incomplete` meta with the computed value.
 *
 * Note: Uses `_qpm_bom_incomplete` instead of `_is_incomplete` to avoid
 * collision with ACF's internal field reference storage (ACF auto-creates
 * `_fieldname` meta keys for its own tracking).
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class BOMCompletionHelper {
    /**
     * Logging service for debugging.
     */
    private ?LoggingService $logger;

    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger;
    }

    /**
     * Determine if a BOM is incomplete using the canonical rule.
     *
     * Canonical rule:
     * incomplete = (components < 1) OR (leds < 1)
     *
     * A BOM requires at least 1 non-LED component AND at least 1 LED to be considered complete.
     *
     * This method reads from the cached `_qpm_bom_incomplete` meta for performance.
     * Use compute_is_incomplete() to recalculate from source fields.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return bool True if BOM is incomplete.
     */
    public function is_incomplete(int $bom_id): bool {
        if ($bom_id <= 0) {
            return false;
        }

        return (bool) get_post_meta($bom_id, '_qpm_bom_incomplete', true);
    }

    /**
     * Compute the canonical incomplete status from source fields.
     *
     * This recalculates from ACF fields and meta, not the cached value.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return bool True if BOM should be considered incomplete.
     */
    public function compute_is_incomplete(int $bom_id): bool {
        if ($bom_id <= 0) {
            return false;
        }

        // Count components and LEDs
        $component_count = $this->count_components($bom_id);
        $led_count = $this->count_leds($bom_id);

        // Incomplete if missing components OR missing LEDs
        // Complete requires at least 1 component AND at least 1 LED
        if ($component_count < 1 || $led_count < 1) {
            $this->log_debug(sprintf(
                'BOM %d: incomplete (components=%d, leds=%d) - requires 1+ of each',
                $bom_id,
                $component_count,
                $led_count
            ));
            return true;
        }

        $this->log_debug(sprintf(
            'BOM %d: complete (components=%d, leds=%d)',
            $bom_id,
            $component_count,
            $led_count
        ));

        return false;
    }

    /**
     * Sync the _qpm_bom_incomplete meta with the computed canonical value.
     *
     * Call this after admin saves to ensure meta matches the content-based rule.
     * Incomplete = missing components OR missing LEDs.
     * Complete = has at least 1 component AND at least 1 LED.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return array{changed: bool, previous: int, current: int, flags: array} Sync result with computed flags.
     */
    public function sync_completion_meta(int $bom_id): array {
        $default_result = [
            'changed'  => false,
            'previous' => 0,
            'current'  => 0,
            'flags'    => [
                'component_count' => 0,
                'led_count'       => 0,
            ],
        ];

        if ($bom_id <= 0) {
            return $default_result;
        }

        // Count components and LEDs
        $component_count = $this->count_components($bom_id);
        $led_count = $this->count_leds($bom_id);

        $flags = [
            'component_count' => $component_count,
            'led_count'       => $led_count,
        ];

        $previous = (int) get_post_meta($bom_id, '_qpm_bom_incomplete', true);

        // Incomplete if missing components OR missing LEDs
        // Complete requires at least 1 component AND at least 1 LED
        $computed = ($component_count < 1 || $led_count < 1);
        $current = $computed ? 1 : 0;

        // Always update to ensure consistency
        update_post_meta($bom_id, '_qpm_bom_incomplete', $current);

        $changed = $previous !== $current;

        if ($changed) {
            $this->log_debug(sprintf(
                'BOM %d: synced _qpm_bom_incomplete %d → %d (components=%d, leds=%d)',
                $bom_id,
                $previous,
                $current,
                $component_count,
                $led_count
            ));
        }

        return [
            'changed'  => $changed,
            'previous' => $previous,
            'current'  => $current,
            'flags'    => $flags,
        ];
    }

    /**
     * Get the ACF is_incomplete field value.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return bool True if ACF field indicates incomplete.
     */
    private function get_acf_is_incomplete(int $bom_id): bool {
        if (!function_exists('get_field')) {
            // Fallback to direct meta if ACF not available
            return (bool) get_post_meta($bom_id, 'is_incomplete', true);
        }

        $value = get_field('is_incomplete', $bom_id);

        // ACF checkbox/toggle can return various types
        if (is_array($value)) {
            return !empty($value);
        }

        return (bool) $value;
    }

    /**
     * Count non-LED components in the BOM.
     *
     * Uses the same normalization logic as DiffTracker to ensure consistency.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return int Number of valid component rows.
     */
    private function count_components(int $bom_id): int {
        if (!function_exists('get_field')) {
            return 0;
        }

        $rows = get_field('non_led_components', $bom_id);
        if (!is_array($rows)) {
            return 0;
        }

        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            // Extract SKU using same logic as DiffTracker::normalise_component_rows
            $sku = $row['component_sku'] ?? $row['field_bom_custom_component_sku'] ?? '';
            if (is_array($sku) && isset($sku['value'])) {
                $sku = $sku['value'];
            }
            $sku = is_string($sku) ? trim($sku) : '';

            if ($sku !== '') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Count LED positions in the BOM.
     *
     * Uses the same normalization logic as DiffTracker to ensure consistency.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return int Number of valid LED rows.
     */
    private function count_leds(int $bom_id): int {
        if (!function_exists('get_field')) {
            return 0;
        }

        $rows = get_field('leds_and_positions', $bom_id);
        if (!is_array($rows)) {
            return 0;
        }

        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            // Extract position and SKU using same logic as DiffTracker::normalise_led_rows
            $position = $row['position'] ?? $row['field_bom_custom_led_position'] ?? '';
            if (is_array($position) && isset($position['value'])) {
                $position = $position['value'];
            }
            $position = is_string($position) ? trim($position) : '';

            $sku = $row['led_sku'] ?? $row['field_bom_custom_led_sku'] ?? '';
            if (is_array($sku) && isset($sku['value'])) {
                $sku = $sku['value'];
            }
            $sku = is_string($sku) ? trim($sku) : '';

            // LED row is valid if it has both position and SKU
            if ($position !== '' && $sku !== '') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Backfill missing descriptions for component/LED rows.
     *
     * Looks up product by SKU and sets description from product title.
     * Only fills empty descriptions to preserve admin edits.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return array{components_filled: int, leds_filled: int} Count of descriptions filled.
     */
    public function backfill_descriptions(int $bom_id): array {
        $result = ['components_filled' => 0, 'leds_filled' => 0];

        if ($bom_id <= 0 || !function_exists('get_field') || !function_exists('update_field')) {
            return $result;
        }

        // Backfill component descriptions
        $components = get_field('non_led_components', $bom_id);
        if (is_array($components) && !empty($components)) {
            $updated = false;
            foreach ($components as $index => &$row) {
                if (!is_array($row)) {
                    continue;
                }

                $sku = $row['component_sku'] ?? '';
                $description = $row['description'] ?? '';

                // Only fill if SKU present and description empty
                if (!empty($sku) && empty($description)) {
                    $product_desc = $this->get_description_for_sku($sku);
                    if (!empty($product_desc)) {
                        $row['description'] = $product_desc;
                        $result['components_filled']++;
                        $updated = true;
                    }
                }
            }
            unset($row);

            if ($updated) {
                update_field('non_led_components', $components, $bom_id);
            }
        }

        // Backfill LED descriptions
        $leds = get_field('leds_and_positions', $bom_id);
        if (is_array($leds) && !empty($leds)) {
            $updated = false;
            foreach ($leds as $index => &$row) {
                if (!is_array($row)) {
                    continue;
                }

                $sku = $row['led_sku'] ?? '';
                $description = $row['description'] ?? '';

                // Only fill if SKU present and description empty
                if (!empty($sku) && empty($description)) {
                    $product_desc = $this->get_description_for_sku($sku);
                    if (!empty($product_desc)) {
                        $row['description'] = $product_desc;
                        $result['leds_filled']++;
                        $updated = true;
                    }
                }
            }
            unset($row);

            if ($updated) {
                update_field('leds_and_positions', $leds, $bom_id);
            }
        }

        if ($result['components_filled'] > 0 || $result['leds_filled'] > 0) {
            $this->log_debug(sprintf(
                'BOM %d: backfilled %d component descriptions, %d LED descriptions',
                $bom_id,
                $result['components_filled'],
                $result['leds_filled']
            ));
        }

        return $result;
    }

    /**
     * Get product description for a SKU.
     *
     * Uses product title for concise, standardized descriptions.
     *
     * @param string $sku Product SKU.
     *
     * @return string Product description or empty string.
     */
    private function get_description_for_sku(string $sku): string {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        $product_id = wc_get_product_id_by_sku($sku);
        if (!$product_id) {
            return '';
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            return '';
        }

        return trim($product->get_name());
    }

    /**
     * Log debug message if logger is available.
     *
     * @param string $message Log message.
     */
    private function log_debug(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->debug('[BOMCompletionHelper] ' . $message);
        }
    }
}
