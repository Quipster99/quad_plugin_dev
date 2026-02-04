<?php
/**
 * Inspect product fields to find LED component data
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') && !defined('ABSPATH')) {
	exit;
}

echo "=== Inspecting Product Fields for LED Components ===\n\n";

// Test with SP-01-G3 which should use LXML-PB01-0013
$test_sku = 'SP-01-G3';

$products = get_posts([
	'post_type' => 'product',
	'meta_key' => '_sku',
	'meta_value' => $test_sku,
	'posts_per_page' => 1,
]);

if (empty($products)) {
	echo "Product $test_sku not found\n";
	exit(1);
}

$product = $products[0];
$product_id = $product->ID;

echo sprintf("Product: %s (ID: %d)\n\n", $test_sku, $product_id);

// Check all meta keys that might contain LED info
echo "=== Checking Meta Keys ===\n";
$all_meta = get_post_meta($product_id);
$led_related_keys = [];

foreach ($all_meta as $key => $values) {
	$key_lower = strtolower($key);
	if (
		strpos($key_lower, 'led') !== false ||
		strpos($key_lower, 'component') !== false ||
		strpos($key_lower, 'lxml') !== false ||
		strpos($key_lower, 'bom') !== false
	) {
		$led_related_keys[$key] = $values;
		echo sprintf("  %s: %s\n", $key, is_array($values) && count($values) === 1 ? $values[0] : print_r($values, true));
	}
}

if (empty($led_related_keys)) {
	echo "  (No LED-related meta keys found)\n";
}

echo "\n";

// Check ACF fields
if (function_exists('get_field_objects')) {
	echo "=== Checking ACF Fields ===\n";
	$fields = get_field_objects($product_id);

	if ($fields) {
		foreach ($fields as $field_name => $field) {
			$field_lower = strtolower($field_name);
			if (
				strpos($field_lower, 'led') !== false ||
				strpos($field_lower, 'component') !== false ||
				strpos($field_lower, 'bom') !== false ||
				!empty($field['value'])
			) {
				echo sprintf("  %s (%s):\n", $field_name, $field['type']);
				if (!empty($field['value'])) {
					echo sprintf("    Value: %s\n", is_array($field['value']) ? print_r($field['value'], true) : $field['value']);
				}
			}
		}
	} else {
		echo "  (No ACF fields found)\n";
	}
} else {
	echo "=== ACF Not Available ===\n";
}

echo "\n=== Product Content ===\n";
echo "Checking product description for LED references...\n";
$content = $product->post_content;
if (preg_match('/LXML[- ]?[A-Z0-9\-]+/', $content, $matches)) {
	echo sprintf("  Found LED SKU in content: %s\n", $matches[0]);
}

// Check product short description
$excerpt = $product->post_excerpt;
if (preg_match('/LXML[- ]?[A-Z0-9\-]+/', $excerpt, $matches)) {
	echo sprintf("  Found LED SKU in excerpt: %s\n", $matches[0]);
}

exit(0);
