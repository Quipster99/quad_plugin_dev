<?php
/**
 * Debug ALL column rendering hooks
 *
 * Usage: wp eval-file debug_all_column_hooks.php
 */

global $wp_filter;

echo "=== ALL manage_posts_custom_column hooks (ACF Extended might use this) ===" . PHP_EOL;
if (isset($wp_filter['manage_posts_custom_column'])) {
    foreach ($wp_filter['manage_posts_custom_column']->callbacks as $priority => $callbacks) {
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

echo PHP_EOL . "=== Checking for ACF Extended column class ===" . PHP_EOL;

if (class_exists('acfe_field_extended')) {
    echo "✓ ACF Extended loaded" . PHP_EOL;
} else {
    echo "✗ ACF Extended NOT loaded" . PHP_EOL;
}

if (class_exists('acfe_admin_columns')) {
    echo "✓ ACF Extended admin_columns class exists" . PHP_EOL;
} else {
    echo "✗ ACF Extended admin_columns class does NOT exist" . PHP_EOL;
}

echo PHP_EOL . "=== Check if field has admin column enabled ===" . PHP_EOL;
$vendor_field = acf_get_field('field_candidate_vendor');
if ($vendor_field) {
    echo "Vendor field settings:" . PHP_EOL;
    echo "  - Key: " . ($vendor_field['key'] ?? 'N/A') . PHP_EOL;
    echo "  - Name: " . ($vendor_field['name'] ?? 'N/A') . PHP_EOL;
    echo "  - Label: " . ($vendor_field['label'] ?? 'N/A') . PHP_EOL;

    // Check for ACF Extended column settings
    if (isset($vendor_field['acfe_admin_column'])) {
        echo "  - ACFE Admin Column: " . ($vendor_field['acfe_admin_column'] ? 'ENABLED' : 'disabled') . PHP_EOL;
    } else {
        echo "  - ACFE Admin Column: not set" . PHP_EOL;
    }

    if (isset($vendor_field['admin_column'])) {
        echo "  - Admin Column (ACF Pro): " . ($vendor_field['admin_column'] ? 'ENABLED' : 'disabled') . PHP_EOL;
    } else {
        echo "  - Admin Column (ACF Pro): not set" . PHP_EOL;
    }
} else {
    echo "Vendor field not found" . PHP_EOL;
}
