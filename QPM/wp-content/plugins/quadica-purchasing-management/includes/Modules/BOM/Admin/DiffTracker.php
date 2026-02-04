<?php
/**
 * Tracks BOM edits within the admin session and writes modification logs.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Admin;

use QuadicaPurchasingManagement\Services\LoggingService;

class DiffTracker {
    /**
     * Logging service for debugging.
     */
    private ?LoggingService $logger;

    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger;
    }

    /**
     * Cache the current BOM state for the editing user.
     */
    public function prime_session(int $post_id): void {
        if (!function_exists('get_field')) {
            return;
        }

        $snapshot = [
            'non_led_components' => $this->normalise_component_rows(get_field('non_led_components', $post_id) ?: []),
            'leds' => $this->normalise_led_rows(get_field('leds_and_positions', $post_id) ?: []),
            'build_notes' => (string) get_field('build_notes', $post_id),
            'is_incomplete' => (int) get_post_meta($post_id, 'is_incomplete', true) === 1,
        ];

        $this->store_snapshot($post_id, $snapshot);
    }

    /**
     * Handle ACF save events to derive differences and log modifications.
     */
    public function handle_save($post_id): void {
        $this->log_debug("DiffTracker::handle_save called for post {$post_id}");

        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'quad_order_bom') {
            $this->log_debug("Skipping: not a quad_order_bom post");
            return;
        }

        if (!function_exists('get_field') || !function_exists('update_field')) {
            $this->log_debug("Skipping: ACF functions not available");
            return;
        }

        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            $this->log_debug("Skipping: autosave in progress");
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            $this->log_debug("Skipping: user lacks manage_woocommerce capability");
            return;
        }

        $this->log_debug("Proceeding with diff tracking for BOM {$post_id}");

        $current = [
            'non_led_components' => $this->normalise_component_rows(get_field('non_led_components', $post_id) ?: []),
            'leds' => $this->normalise_led_rows(get_field('leds_and_positions', $post_id) ?: []),
            'build_notes' => (string) get_field('build_notes', $post_id),
            'is_incomplete' => (int) get_post_meta($post_id, 'is_incomplete', true) === 1,
        ];

        $this->log_debug("Current values retrieved - components: " . count($current['non_led_components']) . ", leds: " . count($current['leds']));

        $baseline_snapshot = $this->get_snapshot($post_id);
        if (!$baseline_snapshot) {
            $this->log_debug("No snapshot found, falling back to _previous_ meta keys");
            $baseline = [
                'non_led_components' => $this->normalise_component_rows((array) get_post_meta($post_id, '_previous_non_led_components', true)),
                'leds' => $this->normalise_led_rows((array) get_post_meta($post_id, '_previous_leds', true)),
                'build_notes' => (string) get_post_meta($post_id, '_previous_build_notes', true),
                'is_incomplete' => (int) get_post_meta($post_id, '_qpm_bom_incomplete_prev', true) === 1,
            ];
        } else {
            $this->log_debug("Snapshot found in transient cache");
            $baseline = [
                'non_led_components' => $this->normalise_component_rows($baseline_snapshot['non_led_components'] ?? []),
                'leds' => $this->normalise_led_rows($baseline_snapshot['leds'] ?? []),
                'build_notes' => (string) ($baseline_snapshot['build_notes'] ?? ''),
                'is_incomplete' => !empty($baseline_snapshot['is_incomplete']),
            ];
        }

        $this->log_debug("Baseline values - components: " . count($baseline['non_led_components']) . ", leds: " . count($baseline['leds']));

        // Ensure baseline arrays are properly formatted (not empty/false)
        if (!is_array($baseline['non_led_components'])) {
            $baseline['non_led_components'] = [];
        }
        if (!is_array($baseline['leds'])) {
            $baseline['leds'] = [];
        }

        $diffs = $this->diff_snapshot($baseline, $current);

        $this->log_debug("Computed " . count($diffs) . " diff messages");

        if (!empty($diffs)) {
            $this->log_debug("Writing diff messages to modification_log");
            $log = get_field('modification_log', $post_id, false);
            if (!is_array($log)) {
                $log = [];
            }

            $log_entry = [
                'modification' => implode("\n", $diffs),
                'log_date' => current_time('Y-m-d H:i:s'),
            ];

            $log[] = $log_entry;

            $this->log_debug("Saving modification_log with " . count($log) . " total entries");
            update_field('modification_log', array_values($log), $post_id);

            $last_modified = current_time('mysql');
            update_post_meta($post_id, 'manually_modified', $last_modified);
        } else {
            $this->log_debug("No diffs detected, skipping modification_log update");
        }

        update_post_meta($post_id, '_previous_non_led_components', $current['non_led_components']);
        update_post_meta($post_id, '_previous_leds', $current['leds']);
        update_post_meta($post_id, '_previous_build_notes', $current['build_notes']);
        update_post_meta($post_id, '_qpm_bom_incomplete_prev', $current['is_incomplete'] ? 1 : 0);

        $this->store_snapshot($post_id, $current);
    }


    /**
     * Compare the stored baseline snapshot against the current field values.
     */
    private function diff_snapshot(array $baseline, array $current): array {
        $messages = [];

        $messages = array_merge($messages, $this->diff_components($baseline['non_led_components'], $current['non_led_components']));
        $messages = array_merge($messages, $this->diff_leds($baseline['leds'], $current['leds']));

        if ($baseline['build_notes'] !== $current['build_notes']) {
            $messages[] = __('Build notes were edited.', 'quadica-purchasing');
        }

        if ($baseline['is_incomplete'] && !$current['is_incomplete']) {
            $messages[] = __('BOM marked complete.', 'quadica-purchasing');
        } elseif (!$baseline['is_incomplete'] && $current['is_incomplete']) {
            $messages[] = __('BOM flagged as requiring review.', 'quadica-purchasing');
        }

        return $messages;
    }

    /**
     * Build change messages for non-LED component rows.
     */
    private function diff_components(array $baseline, array $current): array {
        $messages = [];

        $this->log_debug("diff_components: baseline " . count($baseline) . " rows, current " . count($current) . " rows");

        $baseline_map = $this->map_components($baseline);
        $current_map = $this->map_components($current);

        $this->log_debug("diff_components: after mapping - baseline " . count($baseline_map) . " SKUs, current " . count($current_map) . " SKUs");

        foreach ($current_map as $sku => $row) {
            if (!isset($baseline_map[$sku])) {
                $messages[] = sprintf(
                    __('Component added: %1$s × %2$s', 'quadica-purchasing'),
                    $row['component_sku'],
                    $this->format_quantity($row['total_qty'])
                );
                continue;
            }

            $baseline_row = $baseline_map[$sku];

            if ($this->quantities_differ($baseline_row['total_qty'], $row['total_qty'])) {
                $messages[] = sprintf(
                    __('Component qty updated: %1$s (%2$s → %3$s)', 'quadica-purchasing'),
                    $row['component_sku'],
                    $this->format_quantity($baseline_row['total_qty']),
                    $this->format_quantity($row['total_qty'])
                );
            }

            if ($row['count'] > $baseline_row['count']) {
                $messages[] = sprintf(
                    __('Component entries added: %1$s (+%2$d)', 'quadica-purchasing'),
                    $row['component_sku'],
                    $row['count'] - $baseline_row['count']
                );
            } elseif ($row['count'] < $baseline_row['count']) {
                $messages[] = sprintf(
                    __('Component entries removed: %1$s (-%2$d)', 'quadica-purchasing'),
                    $row['component_sku'],
                    $baseline_row['count'] - $row['count']
                );
            }

            unset($baseline_map[$sku]);
        }

        foreach ($baseline_map as $row) {
            $messages[] = sprintf(__('Component removed: %s', 'quadica-purchasing'), $row['component_sku']);
        }

        return $messages;
    }

    /**
     * Build change messages for LED component rows.
     */
    private function diff_leds(array $baseline, array $current): array {
        $messages = [];

        $this->log_debug("diff_leds: baseline " . count($baseline) . " rows, current " . count($current) . " rows");

        $baseline_map = $this->map_leds($baseline);
        $current_map = $this->map_leds($current);

        $this->log_debug("diff_leds: after mapping - baseline " . count($baseline_map) . " positions, current " . count($current_map) . " positions");

        foreach ($current_map as $position => $row) {
            if (!isset($baseline_map[$position])) {
                $messages[] = sprintf(__('LED added: %s @ %s', 'quadica-purchasing'), $row['led_sku'], $position);
                continue;
            }

            if ($baseline_map[$position]['led_sku'] !== $row['led_sku']) {
                $messages[] = sprintf(
                    __('LED changed @ %1$s: %2$s → %3$s', 'quadica-purchasing'),
                    $position,
                    $baseline_map[$position]['led_sku'],
                    $row['led_sku']
                );
            }
        }

        foreach ($baseline_map as $position => $row) {
            if (!isset($current_map[$position])) {
                $messages[] = sprintf(__('LED removed from position %s', 'quadica-purchasing'), $position);
            }
        }

        return $messages;
    }

    /**
     * Normalise component rows keyed by SKU.
     */
    private function map_components(array $components): array {
        $map = [];
        foreach ($components as $row) {
            if (!is_array($row) || empty($row['component_sku'])) {
                continue;
            }
            $sku = trim((string) $row['component_sku']);
            if ($sku === '') {
                continue;
            }

            $key = strtoupper($sku);
            if (!isset($map[$key])) {
                $map[$key] = [
                    'component_sku' => $sku,
                    'total_qty' => 0.0,
                    'count' => 0,
                ];
            }

            $quantity = isset($row['qty']) && is_numeric($row['qty']) ? (float) $row['qty'] : 0.0;
            $map[$key]['total_qty'] += $quantity;
            $map[$key]['count']++;
        }

        return $map;
    }

    /**
     * Normalise LED rows keyed by positional identifier.
     */
    private function map_leds(array $leds): array {
        $map = [];
        foreach ($leds as $row) {
            if (!is_array($row) || empty($row['position'])) {
                continue;
            }
            $key = strtoupper((string) $row['position']);
            $map[$key] = [
                'position' => (string) $row['position'],
                'led_sku' => isset($row['led_sku']) ? (string) $row['led_sku'] : '',
            ];
        }

        return $map;
    }

    /**
     * Persist the current snapshot for the user session.
     */
    private function store_snapshot(int $post_id, array $snapshot): void {
        $key = $this->get_snapshot_key($post_id);
        if ($key) {
            set_transient($key, $snapshot, DAY_IN_SECONDS);
        }
    }

    /**
     * Retrieve the cached snapshot for the editing user.
     */
    private function get_snapshot(int $post_id): array {
        $key = $this->get_snapshot_key($post_id);
        if (!$key) {
            return [];
        }

        $snapshot = get_transient($key);

        return is_array($snapshot) ? $snapshot : [];
    }

    /**
     * Generate a transient key bound to the user session and BOM.
     */
    private function get_snapshot_key(int $post_id): string {
        $user_id = get_current_user_id();
        $token = wp_get_session_token();

        if (!$user_id || !$token) {
            return '';
        }

        return 'quadica_bom_snapshot_' . md5($user_id . '|' . $token . '|' . $post_id);
    }

    /**
     * Log debug message if logger is available.
     */
    private function log_debug(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->debug('[DiffTracker] ' . $message);
        }
    }

    /**
     * Normalise component repeater rows into a consistent structure.
     *
     * Handles both formatted ACF values (field names) and raw meta arrays (field keys).
     *
     * @param array<int, mixed> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function normalise_component_rows(array $rows): array {
        $normalised = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $sku = $row['component_sku'] ?? $row['field_bom_custom_component_sku'] ?? '';
            if (is_array($sku) && isset($sku['value'])) {
                $sku = $sku['value'];
            }
            $sku = is_string($sku) ? trim($sku) : '';
            if ($sku === '') {
                continue;
            }

            $qty = $row['qty'] ?? $row['field_bom_custom_component_qty'] ?? 0;
            if (is_array($qty) && isset($qty['value'])) {
                $qty = $qty['value'];
            }
            $qty = is_numeric($qty) ? (float) $qty : 0.0;

            $description = $row['description'] ?? $row['field_bom_custom_component_desc'] ?? '';
            if (is_array($description) && isset($description['value'])) {
                $description = $description['value'];
            }
            $description = is_string($description) ? $description : '';

            $normalised[] = [
                'component_sku' => $sku,
                'qty' => $qty,
                'description' => $description,
            ];
        }

        return array_values($normalised);
    }

    /**
     * Normalise LED repeater rows into a consistent structure.
     *
     * @param array<int, mixed> $rows
     *
     * @return array<int, array<string, string>>
     */
    private function normalise_led_rows(array $rows): array {
        $normalised = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $position = $row['position'] ?? $row['field_bom_custom_led_position'] ?? '';
            if (is_array($position) && isset($position['value'])) {
                $position = $position['value'];
            }
            $position = is_string($position) ? trim($position) : '';
            if ($position === '') {
                continue;
            }

            $sku = $row['led_sku'] ?? $row['field_bom_custom_led_sku'] ?? '';
            if (is_array($sku) && isset($sku['value'])) {
                $sku = $sku['value'];
            }
            $sku = is_string($sku) ? trim($sku) : '';

            $description = $row['description'] ?? $row['field_bom_custom_led_desc'] ?? '';
            if (is_array($description) && isset($description['value'])) {
                $description = $description['value'];
            }
            $description = is_string($description) ? $description : '';

            if ($sku === '') {
                continue;
            }

            $normalised[] = [
                'position' => $position,
                'led_sku' => $sku,
                'description' => $description,
            ];
        }

        return array_values($normalised);
    }

    /**
     * Determine whether two quantities should be treated as different.
     */
    private function quantities_differ(float $a, float $b): bool {
        return abs($a - $b) > 0.0001;
    }

    /**
     * Format quantities for human-readable logging.
     */
    private function format_quantity(float $quantity): string {
        if (abs($quantity - round($quantity)) < 0.0001) {
            return (string) (int) round($quantity);
        }

        return number_format($quantity, 2, '.', '');
    }
}
