<?php
/**
 * Find BOM Field Names
 *
 * Usage: wp eval-file find_bom_fields.php
 */

echo "=== Finding BOM/Component Fields ===" . PHP_EOL . PHP_EOL;

if (function_exists('acf_get_field_groups')) {
    $groups = acf_get_field_groups();

    foreach ($groups as $group) {
        if (stripos($group['title'], 'bom') !== false ||
            stripos($group['title'], 'component') !== false ||
            stripos($group['title'], 'assembly') !== false) {

            echo "Group: {$group['title']} ({$group['key']})" . PHP_EOL;

            $fields = acf_get_fields($group['key']);
            foreach ($fields as $field) {
                echo "  - {$field['name']} ({$field['label']})" . PHP_EOL;
            }
            echo PHP_EOL;
        }
    }
} else {
    echo "ACF not available" . PHP_EOL;
}

// Also check for products that might be modules/assemblies
echo "Checking for products with 'module' or 'assembly' in their attributes..." . PHP_EOL . PHP_EOL;

$products = get_posts([
    'post_type' => 'product',
    'posts_per_page' => 20,
    'post_status' => 'publish',
]);

foreach ($products as $product) {
    $title_lower = strtolower($product->post_title);

    if (stripos($title_lower, 'module') !== false ||
        stripos($title_lower, 'assembly') !== false ||
        stripos($title_lower, 'kit') !== false) {

        echo "Product: {$product->post_title} (ID: {$product->ID})" . PHP_EOL;

        // Check all meta keys
        $meta_keys = get_post_custom_keys($product->ID);
        if ($meta_keys) {
            foreach ($meta_keys as $key) {
                if (stripos($key, 'bom') !== false || stripos($key, 'component') !== false) {
                    echo "  - Meta key: $key" . PHP_EOL;
                }
            }
        }
        echo PHP_EOL;
    }
}
