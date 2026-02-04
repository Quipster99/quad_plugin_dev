<?php
/**
 * Phase 24 – Auto Template Creation workflow tests.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/phase24-auto-template-test.php
 *
 * @package QuadicaPurchasingManagement
 */

use QuadicaPurchasingManagement\Core\Plugin;

if (!defined('WP_CLI') || !WP_CLI) {
    exit('This script is intended to be run via WP-CLI.');
}

require_once dirname(__DIR__, 2) . '/includes/autoloader.php';

Plugin::get_instance()->init();

/**
 * Ensure a simple WooCommerce product exists and is configured for BOM generation.
 */
function phase24_ensure_product(string $sku, string $name): int {
    $product_id = wc_get_product_id_by_sku($sku);

    if ($product_id) {
        $product = wc_get_product($product_id);
    } else {
        $product = new WC_Product_Simple();
        $product->set_name($name);
        $product->set_sku($sku);
        $product->set_status('publish');
        $product->set_catalog_visibility('hidden');
        $product->set_regular_price('0');
        $product->set_manage_stock(false);
        $product_id = $product->save();
    }

    update_post_meta($product_id, 'product_type', 'special_order');
    update_post_meta($product_id, '_manage_stock', 'no');
    update_post_meta($product_id, '_stock_status', 'instock');
    update_post_meta($product_id, '_regular_price', '0');
    update_post_meta($product_id, '_price', '0');

    return $product_id;
}

/**
 * Retrieve order BOM IDs for a WooCommerce order.
 *
 * @return int[]
 */
function phase24_get_boms_for_order(int $order_id): array {
    return get_posts([
        'post_type'      => 'quad_order_bom',
        'post_status'    => 'any',
        'fields'         => 'ids',
        'posts_per_page' => -1,
        'meta_query'     => [
            [
                'key'     => '_qpm_order_id',
                'value'   => $order_id,
                'compare' => '=',
            ],
        ],
    ]);
}

/**
 * Complete a placeholder BOM by injecting component data and toggling completion flag.
 *
 * @param int   $bom_id      BOM post ID.
 * @param array $components  Component rows (non_led_components repeater format).
 * @param bool  $mark_complete Whether to mark BOM as complete.
 */
function phase24_complete_bom(int $bom_id, array $components, bool $mark_complete = true): void {
    if (function_exists('update_field')) {
        update_field('non_led_components', $components, $bom_id);
        update_field('leds_and_positions', [], $bom_id);

        if ($mark_complete) {
            update_field('is_incomplete', 0, $bom_id);
        }
    } else {
        update_post_meta($bom_id, 'non_led_components', $components);
        update_post_meta($bom_id, 'leds_and_positions', []);
        if ($mark_complete) {
            update_post_meta($bom_id, 'is_incomplete', 0);
        }
    }

    if ($mark_complete) {
        do_action('acf/save_post', $bom_id);
        sleep(1);
    }
}

/**
 * Fetch template IDs for a SKU.
 *
 * @return int[]
 */
function phase24_get_templates_for_sku(string $sku): array {
    return get_posts([
        'post_type'      => 'quad_bom_template',
        'post_status'    => 'any',
        'fields'         => 'ids',
        'posts_per_page' => -1,
        'meta_query'     => [
            [
                'key'     => 'sku',
                'value'   => $sku,
                'compare' => '=',
            ],
        ],
    ]);
}

/**
 * Create an order for a SKU and return order ID and BOM IDs.
 *
 * @return array{order:int,boms:int[]}
 */
function phase24_create_order_with_sku(string $sku, int $quantity = 1): array {
    $product_id = wc_get_product_id_by_sku($sku);
    if (!$product_id) {
        throw new RuntimeException("Product {$sku} not found.");
    }

    $product = wc_get_product($product_id);
    $order   = wc_create_order();

    $order->set_billing_email('phase24@example.com');
    $order->set_billing_first_name('Phase24');
    $order->set_billing_last_name('Test');
    $order->set_customer_id(0);

    $order->add_product($product, $quantity);
    $order->calculate_totals();
    $order->save();

    $order->update_status('process');
    sleep(1);

    $boms = phase24_get_boms_for_order($order->get_id());

    return [
        'order' => $order->get_id(),
        'boms'  => $boms,
    ];
}

$summary           = [];
$cleanup_orders    = [];
$cleanup_boms      = [];
$cleanup_templates = [];
$cleanup_products  = [];

try {
    // Scenario 1: Completing BOM creates template.
    $sku_promoted = 'PHASE24-AUTO1';
    $product_id   = phase24_ensure_product($sku_promoted, 'Phase 24 Auto Template Module');
    $cleanup_products[] = $product_id;

    $initial_templates = phase24_get_templates_for_sku($sku_promoted);

    $order_context = phase24_create_order_with_sku($sku_promoted);
    $cleanup_orders[] = $order_context['order'];
    $cleanup_boms     = array_merge($cleanup_boms, $order_context['boms']);

    $bom_id = $order_context['boms'][0] ?? 0;
    $components = [
        [
            'component_sku' => 'PHASE24-COMP-1',
            'qty'           => 2,
            'description'   => 'Phase 24 auto component',
        ],
    ];

    phase24_complete_bom($bom_id, $components, true);

    $templates_after_promotion = phase24_get_templates_for_sku($sku_promoted);
    $new_templates             = array_diff($templates_after_promotion, $initial_templates);

    if (!empty($new_templates)) {
        $summary[] = ['Scenario 1', 'PASS', 'Template created: #' . implode(', #', $new_templates)];
        $cleanup_templates = array_merge($cleanup_templates, $new_templates);
    } else {
        $summary[] = ['Scenario 1', 'FAIL', 'No template created for ' . $sku_promoted];
    }

    // Scenario 2: Second order uses template (no placeholder BOM).
    $order2 = phase24_create_order_with_sku($sku_promoted);
    $cleanup_orders[] = $order2['order'];
    $cleanup_boms     = array_merge($cleanup_boms, $order2['boms']);

    $bom2_id         = $order2['boms'][0] ?? 0;
    $is_incomplete_2 = (int) get_post_meta($bom2_id, 'is_incomplete', true);
    $components2     = get_field('non_led_components', $bom2_id, false);

    if ($is_incomplete_2 === 0 && !empty($components2)) {
        $summary[] = ['Scenario 2', 'PASS', 'Second order BOM auto-populated from template.'];
    } else {
        $summary[] = ['Scenario 2', 'FAIL', 'Second order BOM still placeholder or missing components.'];
    }

    // Scenario 3: Empty BOM completion should NOT create template.
    $sku_empty = 'PHASE24-AUTO2';
    $product_empty = phase24_ensure_product($sku_empty, 'Phase 24 Empty BOM Module');
    $cleanup_products[] = $product_empty;

    $templates_empty_initial = phase24_get_templates_for_sku($sku_empty);

    $order_empty = phase24_create_order_with_sku($sku_empty);
    $cleanup_orders[] = $order_empty['order'];
    $cleanup_boms     = array_merge($cleanup_boms, $order_empty['boms']);

    $bom_empty = $order_empty['boms'][0] ?? 0;
    // Mark complete without adding components.
    phase24_complete_bom($bom_empty, [], true);

    $templates_empty_after = phase24_get_templates_for_sku($sku_empty);

    if (count($templates_empty_after) === count($templates_empty_initial)) {
        $summary[] = ['Scenario 3', 'PASS', 'Empty BOM completion did not create template.'];
    } else {
        $summary[] = ['Scenario 3', 'FAIL', 'Unexpected template created for empty BOM.'];
        $extra_templates = array_diff($templates_empty_after, $templates_empty_initial);
        $cleanup_templates = array_merge($cleanup_templates, $extra_templates);
    }

    // Scenario 4: Existing template does not create duplicate.
    $templates_before_dup_check = phase24_get_templates_for_sku($sku_promoted);
    $order_dup = phase24_create_order_with_sku($sku_promoted);
    $cleanup_orders[] = $order_dup['order'];
    $cleanup_boms     = array_merge($cleanup_boms, $order_dup['boms']);

    $templates_after_dup_check = phase24_get_templates_for_sku($sku_promoted);

    if (count($templates_after_dup_check) === count($templates_before_dup_check)) {
        $summary[] = ['Scenario 4', 'PASS', 'No duplicate template created for existing template SKU.'];
    } else {
        $summary[] = ['Scenario 4', 'FAIL', 'Duplicate template(s) detected for ' . $sku_promoted];
        $extra_templates = array_diff($templates_after_dup_check, $templates_before_dup_check);
        $cleanup_templates = array_merge($cleanup_templates, $extra_templates);
    }
} catch (Throwable $exception) {
    $summary[] = ['ERROR', 'FAIL', $exception->getMessage()];
} finally {
    // Cleanup templates created during test.
    foreach ($cleanup_templates as $template_id) {
        wp_delete_post($template_id, true);
    }

    // Cleanup BOM posts.
    foreach ($cleanup_boms as $bom_id) {
        wp_delete_post($bom_id, true);
    }

    // Cleanup orders.
    foreach ($cleanup_orders as $order_id) {
        wp_delete_post($order_id, true);
    }

    // Cleanup products.
    foreach ($cleanup_products as $product_id) {
        wp_delete_post($product_id, true);
    }
}

echo PHP_EOL . "=== Phase 24 Auto Template Creation ===" . PHP_EOL . PHP_EOL;
foreach ($summary as [$scenario, $status, $details]) {
    printf("%-20s : %-4s - %s%s", $scenario, $status, $details, PHP_EOL);
}
echo PHP_EOL;
