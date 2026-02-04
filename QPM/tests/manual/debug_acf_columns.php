<?php
/**
 * Debug ACF Pro columns
 *
 * Usage: wp eval-file debug_acf_columns.php
 */

global $wp_filter;

echo "=== ACF Pro column hooks ===" . PHP_EOL . PHP_EOL;

// Check for ACF Pro admin columns hook
$acf_hooks = [
    'acf/admin_columns',
    'acf/admin/columns',
    'manage_posts_custom_column',
];

foreach ($acf_hooks as $hook) {
    echo "Hook: $hook" . PHP_EOL;
    if (isset($wp_filter[$hook])) {
        foreach ($wp_filter[$hook]->callbacks as $priority => $callbacks) {
            echo "  Priority $priority:" . PHP_EOL;
            foreach ($callbacks as $idx => $callback) {
                if (is_array($callback['function'])) {
                    $class = is_object($callback['function'][0]) ? get_class($callback['function'][0]) : $callback['function'][0];
                    $method = $callback['function'][1];
                    echo "    [$idx] {$class}::{$method}" . PHP_EOL;
                } else {
                    echo "    [$idx] " . print_r($callback['function'], true) . PHP_EOL;
                }
            }
        }
    } else {
        echo "  No hooks registered" . PHP_EOL;
    }
    echo PHP_EOL;
}

echo "=== Getting registered columns for quad_po_candidate ===" . PHP_EOL;

// Simulate getting columns
$columns = apply_filters('manage_quad_po_candidate_posts_columns', []);

echo "Registered columns:" . PHP_EOL;
foreach ($columns as $key => $label) {
    if (strpos($key, 'vendor') !== false || strpos(strtolower($label), 'vendor') !== false) {
        echo "  ⭐ $key => $label" . PHP_EOL;
    } else {
        echo "  - $key => $label" . PHP_EOL;
    }
}
