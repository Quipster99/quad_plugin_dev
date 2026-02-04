<?php
/**
 * Debug Vendor Column Duplication
 *
 * Usage: wp eval-file debug_vendor_column.php
 */

// Check registered hooks for vendor column
global $wp_filter;

echo "=== Checking manage_quad_po_candidate_posts_custom_column hooks ===" . PHP_EOL;
if (isset($wp_filter['manage_quad_po_candidate_posts_custom_column'])) {
    foreach ($wp_filter['manage_quad_po_candidate_posts_custom_column']->callbacks as $priority => $callbacks) {
        echo "Priority $priority:" . PHP_EOL;
        foreach ($callbacks as $callback) {
            if (is_array($callback['function'])) {
                $class = is_object($callback['function'][0]) ? get_class($callback['function'][0]) : $callback['function'][0];
                echo "  - {$class}::{$callback['function'][1]}" . PHP_EOL;
            } else {
                echo "  - " . print_r($callback['function'], true) . PHP_EOL;
            }
        }
    }
} else {
    echo "No hooks registered" . PHP_EOL;
}

echo PHP_EOL . "=== Checking ACF Extended render_field filters ===" . PHP_EOL;

$acf_filters = [
    'acf/admin_columns/render_field/name=vendor',
    'acf/admin_columns/render_field/key=field_candidate_vendor',
];

foreach ($acf_filters as $filter_name) {
    echo "Filter: $filter_name" . PHP_EOL;
    if (isset($wp_filter[$filter_name])) {
        foreach ($wp_filter[$filter_name]->callbacks as $priority => $callbacks) {
            echo "  Priority $priority:" . PHP_EOL;
            foreach ($callbacks as $callback) {
                if (is_array($callback['function'])) {
                    $class = is_object($callback['function'][0]) ? get_class($callback['function'][0]) : $callback['function'][0];
                    echo "    - {$class}::{$callback['function'][1]}" . PHP_EOL;
                } else {
                    echo "    - " . print_r($callback['function'], true) . PHP_EOL;
                }
            }
        }
    } else {
        echo "  No hooks registered" . PHP_EOL;
    }
}

echo PHP_EOL . "=== Getting sample candidate vendor data ===" . PHP_EOL;

$candidates = get_posts([
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 3,
    'post_status' => 'publish',
]);

if (empty($candidates)) {
    echo "No candidates found" . PHP_EOL;
} else {
    foreach ($candidates as $candidate) {
        echo PHP_EOL . "Candidate ID: {$candidate->ID}" . PHP_EOL;
        echo "Title: {$candidate->post_title}" . PHP_EOL;

        $vendor = get_field('vendor', $candidate->ID);
        echo "Vendor field value: " . print_r($vendor, true) . PHP_EOL;

        $custom_vendor = get_field('custom_vendor', $candidate->ID);
        echo "Custom vendor field value: " . print_r($custom_vendor, true) . PHP_EOL;

        $api_vendor = get_post_meta($candidate->ID, '_qpm_candidate_api_vendor', true);
        echo "API vendor meta: " . print_r($api_vendor, true) . PHP_EOL;
    }
}
