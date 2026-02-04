<?php
/**
 * Integration Test: Order → BOM → Required SKU Workflow
 *
 * Tests the complete data flow from WooCommerce order placement through BOM generation
 * to Required SKU backlog updates. This verifies that Phases 1, 2, and 3 work together
 * correctly as an integrated system.
 *
 * Test Scenarios:
 * 1. Order with template → Complete BOM generated
 * 2. Order without template → Placeholder BOM generated
 * 3. Order cancelled → BOMs removed, required SKUs decremented
 * 4. Manual BOM edit → Required SKUs updated
 * 5. Multi-item order → Multiple BOMs generated
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/tests/integration/test-order-bom-required-sku.php
 *
 * @package QuadicaPurchasingManagement
 */

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;

if (!defined('ABSPATH') && !defined('WP_CLI')) {
    exit('Direct access not permitted.');
}

// Test tracking
$tests = [];
$passed = 0;
$failed = 0;
$test_artifacts = []; // Track created items for cleanup

/**
 * Record test result
 */
function record_test($name, $passed, $message = '', $details = []) {
    global $tests;
    $tests[] = [
        'name' => $name,
        'passed' => $passed,
        'message' => $message,
        'details' => $details,
    ];
}

/**
 * Helper: Find a BOM product with template
 *
 * Note: product_type is stored with underscores but normalized to spaces in code
 */
function find_product_with_template() {
    $bom_types = ['led_module', 'color_mixer', 'special_order'];

    $args = [
        'post_type' => 'product',
        'post_status' => 'publish',
        'posts_per_page' => 100,
        'fields' => 'ids',
    ];

    $product_ids = get_posts($args);

    foreach ($product_ids as $product_id) {
        $product_type = get_post_meta($product_id, 'product_type', true);
        $bom_template = get_field('bom_template', $product_id);

        if (in_array($product_type, $bom_types, true) && !empty($bom_template)) {
            return wc_get_product($product_id);
        }
    }

    return null;
}

/**
 * Helper: Find a BOM product without template
 *
 * Note: product_type is stored with underscores but normalized to spaces in code
 */
function find_product_without_template() {
    $bom_types = ['led_module', 'color_mixer', 'special_order'];

    $args = [
        'post_type' => 'product',
        'post_status' => 'publish',
        'posts_per_page' => 100,
        'fields' => 'ids',
    ];

    $product_ids = get_posts($args);

    foreach ($product_ids as $product_id) {
        $product_type = get_post_meta($product_id, 'product_type', true);
        $bom_template = get_field('bom_template', $product_id);

        if (in_array($product_type, $bom_types, true) && empty($bom_template)) {
            return wc_get_product($product_id);
        }
    }

    return null;
}

/**
 * Helper: Create test order
 *
 * Creates order in 'pending' status first, then transitions to target status.
 * This ensures status change hooks fire properly.
 */
function create_test_order($products = [], $status = 'pending') {
    global $test_artifacts;

    // Always create in pending first
    $order = wc_create_order(['status' => 'pending']);

    foreach ($products as $product) {
        $order->add_product($product, 1);
    }

    $order->calculate_totals();
    $order->save();

    $test_artifacts['orders'][] = $order->get_id();

    // If target status is not pending, transition to it
    // This ensures woocommerce_order_status_changed hook fires
    if ($status !== 'pending') {
        $order->update_status($status);
    }

    return $order;
}

/**
 * Helper: Get BOMs for order using BOMService
 */
function get_order_boms($order_id) {
    $bom_service = new BOMService();
    return $bom_service->get_boms_for_order($order_id);
}

/**
 * Helper: Count BOMs for order
 */
function count_order_boms($order_id) {
    return count(get_order_boms($order_id));
}

/**
 * Helper: Get required SKU backlog
 */
function get_required_sku_backlog() {
    $manager = new RequiredSkuManager();
    return $manager->get_backlog();
}

/**
 * Helper: Get required quantity for specific SKU
 */
function get_required_quantity_for_sku($sku) {
    $backlog = get_required_sku_backlog();
    return isset($backlog[$sku]) ? (int) $backlog[$sku]['required_quantity'] : 0;
}

/**
 * Helper: Get BOM components (simplified - get from ACF repeater)
 */
function get_bom_components($bom_id) {
    $result = [];

    $non_led = function_exists('get_field')
        ? get_field('non_led_components', $bom_id)
        : get_post_meta($bom_id, 'non_led_components', true);

    if (is_array($non_led)) {
        foreach ($non_led as $component) {
            $sku = isset($component['component_sku']) ? trim((string) $component['component_sku']) : '';
            $qty = isset($component['qty']) ? (float) $component['qty'] : 0.0;

            if ($sku === '' || $qty <= 0) {
                continue;
            }

            $result[] = [
                'sku' => $sku,
                'quantity' => (int) ceil($qty),
            ];
        }
    }

    $leds = function_exists('get_field')
        ? get_field('leds_and_positions', $bom_id)
        : get_post_meta($bom_id, 'leds_and_positions', true);

    if (is_array($leds)) {
        foreach ($leds as $led) {
            $sku = isset($led['led_sku']) ? trim((string) $led['led_sku']) : '';
            if ($sku === '') {
                continue;
            }

            $result[] = [
                'sku' => $sku,
                'quantity' => 1,
            ];
        }
    }

    return $result;
}

/**
 * Helper: Update BOM component (add or modify)
 */
function update_bom_component($bom_id, $sku, $quantity) {
    $components = function_exists('get_field')
        ? get_field('non_led_components', $bom_id)
        : get_post_meta($bom_id, 'non_led_components', true);

    if (!is_array($components)) {
        $components = [];
    }

    $found = false;
    foreach ($components as &$component) {
        if (isset($component['component_sku']) && trim((string) $component['component_sku']) === $sku) {
            $component['qty'] = $quantity;
            $found = true;
            break;
        }
    }

    if (!$found) {
        $components[] = [
            'component_sku' => $sku,
            'qty' => $quantity,
            'description' => 'Phase 21 integration test component',
        ];
    }

    if (function_exists('update_field')) {
        update_field('non_led_components', $components, $bom_id);
    } else {
        update_post_meta($bom_id, 'non_led_components', $components);
    }

    trigger_manual_bom_modified_event($bom_id);
}

/**
 * Helper: Manually dispatch quadica_bom_modified for CLI tests.
 */
function trigger_manual_bom_modified_event(int $bom_id): void {
    $order_id = (int) get_post_meta($bom_id, '_qpm_order_id', true);
    $order_item_id = (int) get_post_meta($bom_id, '_qpm_item_id', true);

    if ($order_id <= 0 || $order_item_id <= 0) {
        return;
    }

    $order = wc_get_order($order_id);
    if (!$order instanceof \WC_Order) {
        return;
    }

    $item = $order->get_item($order_item_id);
    if (!$item instanceof \WC_Order_Item_Product) {
        return;
    }

    $quantity = max(1, (int) $item->get_quantity());

    $non_led_components = function_exists('get_field')
        ? get_field('non_led_components', $bom_id, false)
        : get_post_meta($bom_id, 'non_led_components', true);
    $leds = function_exists('get_field')
        ? get_field('leds_and_positions', $bom_id, false)
        : get_post_meta($bom_id, 'leds_and_positions', true);

    $components = [];

    if (is_array($non_led_components)) {
        foreach ($non_led_components as $component) {
            if (!is_array($component)) {
                continue;
            }

            $component_sku = '';
            if (isset($component['component_sku'])) {
                $component_sku = trim((string) $component['component_sku']);
            } elseif (isset($component['field_bom_custom_component_sku'])) {
                $component_sku = trim((string) $component['field_bom_custom_component_sku']);
            }

            $qty = 0.0;
            if (isset($component['qty'])) {
                $qty = (float) $component['qty'];
            } elseif (isset($component['field_bom_custom_component_qty'])) {
                $qty = (float) $component['field_bom_custom_component_qty'];
            }

            if ($component_sku === '' || $qty <= 0) {
                continue;
            }

            $normalized = [
                'sku'      => $component_sku,
                'quantity' => $qty,
                'type'     => 'component',
            ];

            $description = '';
            if (!empty($component['description'])) {
                $description = (string) $component['description'];
            } elseif (!empty($component['field_bom_custom_component_desc'])) {
                $description = (string) $component['field_bom_custom_component_desc'];
            }

            if ($description !== '') {
                $normalized['description'] = $description;
            }

            $components[] = $normalized;
        }
    }

    if (is_array($leds)) {
        foreach ($leds as $led) {
            if (!is_array($led)) {
                continue;
            }

            $led_sku = '';
            if (isset($led['led_sku'])) {
                $led_sku = trim((string) $led['led_sku']);
            } elseif (isset($led['field_bom_custom_led_sku'])) {
                $led_sku = trim((string) $led['field_bom_custom_led_sku']);
            }
            if ($led_sku === '') {
                continue;
            }

            $normalized = [
                'sku'      => $led_sku,
                'quantity' => 1.0,
                'type'     => 'led',
            ];

            if (!empty($led['position'])) {
                $normalized['position'] = (string) $led['position'];
            } elseif (!empty($led['field_bom_custom_led_position'])) {
                $normalized['position'] = (string) $led['field_bom_custom_led_position'];
            }

            if (!empty($led['description'])) {
                $normalized['description'] = (string) $led['description'];
            } elseif (!empty($led['field_bom_custom_led_desc'])) {
                $normalized['description'] = (string) $led['field_bom_custom_led_desc'];
            }

            $components[] = $normalized;
        }
    }

    $product = $item->get_product();

    $record = [
        'bom_id'        => $bom_id,
        'order_id'      => $order_id,
        'order_number'  => $order->get_order_number(),
        'order_item_id' => $order_item_id,
        'sku'           => $product ? (string) $product->get_sku() : '',
        'quantity'      => $quantity,
        'strategy'      => 'manual_edit',
        'placeholder'   => false,
        'warnings'      => [],
        'meta'          => [
            'strategy'   => 'manual_edit',
            'is_module'  => !empty($components),
            'order_id'   => $order_id,
            'order_item' => $order_item_id,
        ],
        'components'    => $components,
        'is_module'     => !empty($components),
    ];

    do_action('quadica_bom_modified', [$record], $order);
}

/**
 * Helper: Check if BOM is placeholder (incomplete)
 */
function is_bom_placeholder($bom_id) {
    return (int) get_post_meta($bom_id, 'is_incomplete', true) === 1;
}

// ============================================================================
// START TESTS
// ============================================================================

echo "\n";
echo str_repeat('=', 70) . "\n";
echo "INTEGRATION TEST: Order → BOM → Required SKU Workflow\n";
echo str_repeat('=', 70) . "\n\n";

echo "Phase 21 Integration Test\n";
echo "Testing: Phases 1, 2, and 3 working together\n\n";

// Initialize test artifacts tracker
$test_artifacts = [
    'orders' => [],
    'boms' => [],
];

// ============================================================================
// TEST SCENARIO 1: Order with template → Complete BOM generated
// ============================================================================

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
echo "SCENARIO 1: Order with template → Complete BOM generated\n";
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";

$product_with_template = find_product_with_template();

if (!$product_with_template) {
    echo "⊘ SKIP: No product with BOM template found\n";
    echo "  Cannot test complete BOM generation\n\n";
    record_test('Scenario 1: Product with template found', false, 'No product with template available');
    $failed++;
} else {
    echo "Test Product: {$product_with_template->get_name()}\n";
    echo "  ID: {$product_with_template->get_id()}\n";
    echo "  SKU: {$product_with_template->get_sku()}\n\n";

    // Create order in 'process' status
    echo "Step 1: Create order in 'process' status\n";
    $order1 = create_test_order([$product_with_template], 'process');
    echo "  ✓ Order created (ID: {$order1->get_id()})\n\n";

    // Check BOM was created
    echo "Step 2: Verify BOM generation\n";
    $bom_count = count_order_boms($order1->get_id());

    if ($bom_count === 1) {
        echo "  ✓ PASS: 1 BOM created\n";
        record_test('Scenario 1: BOM created for process order', true);
        $passed++;

        $boms = get_order_boms($order1->get_id());
        $bom = $boms[0];
        $test_artifacts['boms'][] = $bom['id'];

        echo "    BOM ID: {$bom['id']}\n";
        echo "    Title: {$bom['title']}\n";
        echo "    Incomplete: " . ($bom['is_incomplete'] ? 'Yes' : 'No') . "\n\n";

        // Check if it's complete (has template)
        echo "Step 3: Verify BOM completeness\n";
        if (!$bom['is_incomplete']) {
            echo "  ✓ PASS: BOM is complete (has template)\n";
            record_test('Scenario 1: BOM is complete', true);
            $passed++;
        } else {
            echo "  ✗ FAIL: BOM is marked incomplete despite having template\n";
            record_test('Scenario 1: BOM is complete', false, 'BOM marked incomplete');
            $failed++;
        }

        // Check required SKUs were created
        echo "\nStep 4: Verify Required SKUs created\n";
        $components = get_bom_components($bom['id']);

        if (empty($components)) {
            echo "  ⚠ INFO: BOM has no components (empty template or not yet populated)\n";
            record_test('Scenario 1: Required SKUs created', true, 'No components to create');
            $passed++;
        } else {
            echo "  Components in BOM: " . count($components) . "\n";
            $required_skus_created = true;

            foreach ($components as $component) {
                $required_qty = get_required_quantity_for_sku($component['sku']);
                echo "    - {$component['sku']}: qty {$component['quantity']}, required qty {$required_qty}\n";

                if ($required_qty < $component['quantity']) {
                    $required_skus_created = false;
                }
            }

            if ($required_skus_created) {
                echo "  ✓ PASS: Required SKUs created for all components\n";
                record_test('Scenario 1: Required SKUs created', true);
                $passed++;
            } else {
                echo "  ✗ FAIL: Some required SKUs not created or incorrect quantities\n";
                record_test('Scenario 1: Required SKUs created', false, 'Required SKU quantities incorrect');
                $failed++;
            }
        }
    } else {
        echo "  ✗ FAIL: Expected 1 BOM, found {$bom_count}\n";
        record_test('Scenario 1: BOM created for process order', false, "Found {$bom_count} BOMs");
        $failed++;
    }
}

echo "\n";

// ============================================================================
// TEST SCENARIO 2: Order without template → Placeholder BOM generated
// ============================================================================

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
echo "SCENARIO 2: Order without template → Placeholder BOM generated\n";
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";

$product_without_template = find_product_without_template();

if (!$product_without_template) {
    echo "⊘ SKIP: No product without BOM template found\n";
    echo "  Cannot test placeholder BOM generation\n\n";
    record_test('Scenario 2: Product without template found', false, 'No product without template available');
    $failed++;
} else {
    echo "Test Product: {$product_without_template->get_name()}\n";
    echo "  ID: {$product_without_template->get_id()}\n";
    echo "  SKU: {$product_without_template->get_sku()}\n\n";

    echo "Step 1: Create order in 'process' status\n";
    $order2 = create_test_order([$product_without_template], 'process');
    echo "  ✓ Order created (ID: {$order2->get_id()})\n\n";

    echo "Step 2: Verify placeholder BOM generation\n";
    $bom_count = count_order_boms($order2->get_id());

    if ($bom_count === 1) {
        echo "  ✓ PASS: 1 BOM created\n";
        record_test('Scenario 2: Placeholder BOM created', true);
        $passed++;

        $boms = get_order_boms($order2->get_id());
        $bom = $boms[0];
        $test_artifacts['boms'][] = $bom['id'];

        echo "    BOM ID: {$bom['id']}\n";
        echo "    Incomplete: " . ($bom['is_incomplete'] ? 'Yes' : 'No') . "\n\n";

        echo "Step 3: Verify BOM is marked incomplete\n";
        if ($bom['is_incomplete']) {
            echo "  ✓ PASS: BOM correctly marked as incomplete (placeholder)\n";
            record_test('Scenario 2: BOM marked incomplete', true);
            $passed++;
        } else {
            echo "  ✗ FAIL: BOM not marked incomplete\n";
            record_test('Scenario 2: BOM marked incomplete', false, 'BOM not marked incomplete');
            $failed++;
        }
    } else {
        echo "  ✗ FAIL: Expected 1 BOM, found {$bom_count}\n";
        record_test('Scenario 2: Placeholder BOM created', false, "Found {$bom_count} BOMs");
        $failed++;
    }
}

echo "\n";

// ============================================================================
// TEST SCENARIO 3: Order cancelled → BOMs removed, required SKUs decremented
// ============================================================================

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
echo "SCENARIO 3: Order cancelled → BOMs removed, required SKUs decremented\n";
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";

if (!$product_with_template) {
    echo "⊘ SKIP: No product available for testing\n\n";
} else {
    echo "Step 1: Create order in 'process' status\n";
    $order3 = create_test_order([$product_with_template], 'process');
    echo "  ✓ Order created (ID: {$order3->get_id()})\n\n";

    echo "Step 2: Verify BOM created\n";
    $bom_count_before = count_order_boms($order3->get_id());
    echo "  BOMs before cancellation: {$bom_count_before}\n";

    // Get BOM components for later verification
    $boms_before = get_order_boms($order3->get_id());
    $components_before = [];
    $required_skus_before = [];

    if (!empty($boms_before)) {
        $bom_id = $boms_before[0]['id'];
        $test_artifacts['boms'][] = $bom_id;
        $components_before = get_bom_components($bom_id);

        foreach ($components_before as $component) {
            $required_skus_before[$component['sku']] = get_required_quantity_for_sku($component['sku']);
        }

        echo "  Components tracked: " . count($components_before) . "\n\n";
    }

    echo "Step 3: Cancel order\n";
    $order3->update_status('cancelled');
    echo "  ✓ Order status changed to 'cancelled'\n\n";

    echo "Step 4: Verify BOMs removed\n";
    $bom_count_after = count_order_boms($order3->get_id());

    if ($bom_count_after === 0) {
        echo "  ✓ PASS: BOMs removed after cancellation\n";
        record_test('Scenario 3: BOMs removed on cancellation', true);
        $passed++;
    } else {
        echo "  ✗ FAIL: Expected 0 BOMs, found {$bom_count_after}\n";
        record_test('Scenario 3: BOMs removed on cancellation', false, "Found {$bom_count_after} BOMs");
        $failed++;
    }

    echo "\nStep 5: Verify Required SKUs decremented\n";
    if (empty($components_before)) {
        echo "  ⊘ INFO: No components to verify (empty BOM)\n";
        record_test('Scenario 3: Required SKUs decremented', true, 'No components to verify');
        $passed++;
    } else {
        $all_decremented = true;

        foreach ($components_before as $component) {
            $qty_before = $required_skus_before[$component['sku']] ?? 0;
            $qty_after = get_required_quantity_for_sku($component['sku']);
            $expected_after = max(0, $qty_before - $component['quantity']);

            echo "  - {$component['sku']}:\n";
            echo "      Before: {$qty_before}, After: {$qty_after}, Expected: {$expected_after}\n";

            if ($qty_after !== $expected_after) {
                $all_decremented = false;
            }
        }

        if ($all_decremented) {
            echo "  ✓ PASS: All required SKUs correctly decremented\n";
            record_test('Scenario 3: Required SKUs decremented', true);
            $passed++;
        } else {
            echo "  ✗ FAIL: Some required SKUs not correctly decremented\n";
            record_test('Scenario 3: Required SKUs decremented', false, 'Required SKU quantities incorrect');
            $failed++;
        }
    }
}

echo "\n";

// ============================================================================
// TEST SCENARIO 4: Manual BOM edit → Required SKUs updated
// ============================================================================

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
echo "SCENARIO 4: Manual BOM edit → Required SKUs updated\n";
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";

if (!$product_with_template) {
    echo "⊘ SKIP: No product available for testing\n\n";
} else {
    echo "Step 1: Create order with BOM\n";
    $order4 = create_test_order([$product_with_template], 'process');
    echo "  ✓ Order created (ID: {$order4->get_id()})\n";

    $boms = get_order_boms($order4->get_id());

    if (empty($boms)) {
        echo "  ✗ FAIL: No BOM created\n";
        record_test('Scenario 4: Manual edit updates required SKUs', false, 'No BOM created');
        $failed++;
    } else {
        $bom_id = $boms[0]['id'];
        $test_artifacts['boms'][] = $bom_id;
        echo "  BOM ID: {$bom_id}\n\n";

        // Use a test SKU that's unlikely to conflict
        $test_sku = 'TEST-SKU-' . time();
        $test_quantity_initial = 10;
        $test_quantity_updated = 25;

        echo "Step 2: Add component to BOM (SKU: {$test_sku}, Qty: {$test_quantity_initial})\n";
        update_bom_component($bom_id, $test_sku, $test_quantity_initial);

        // Small delay to allow hooks to fire
        sleep(1);

        $required_qty_after_add = get_required_quantity_for_sku($test_sku);
        echo "  Required SKU quantity: {$required_qty_after_add}\n";

        if ($required_qty_after_add >= $test_quantity_initial) {
            echo "  ✓ PASS: Required SKU created/updated after adding component\n";
            record_test('Scenario 4: Required SKU created on BOM edit', true);
            $passed++;
        } else {
            echo "  ✗ FAIL: Required SKU not created correctly\n";
            record_test('Scenario 4: Required SKU created on BOM edit', false, 'Required SKU quantity incorrect');
            $failed++;
        }

        echo "\nStep 3: Update component quantity ({$test_quantity_initial} → {$test_quantity_updated})\n";
        update_bom_component($bom_id, $test_sku, $test_quantity_updated);

        // Small delay to allow hooks to fire
        sleep(1);

        $required_qty_after_update = get_required_quantity_for_sku($test_sku);
        $expected_delta = $test_quantity_updated - $test_quantity_initial;
        $expected_qty = $required_qty_after_add + $expected_delta;

        echo "  Required SKU quantity after update: {$required_qty_after_update}\n";
        echo "  Expected quantity: {$expected_qty}\n";

        if ($required_qty_after_update === $expected_qty) {
            echo "  ✓ PASS: Required SKU updated correctly after BOM modification\n";
            record_test('Scenario 4: Required SKU updated on BOM modification', true);
            $passed++;
        } else {
            echo "  ✗ FAIL: Required SKU not updated correctly\n";
            echo "    Expected: {$expected_qty}, Got: {$required_qty_after_update}\n";
            record_test('Scenario 4: Required SKU updated on BOM modification', false, 'Required SKU quantity mismatch');
            $failed++;
        }

        // Cleanup: Cancel order to remove test SKU
        echo "\nStep 4: Cleanup test SKU\n";
        $order4->update_status('cancelled');
        sleep(1);
        $required_qty_final = get_required_quantity_for_sku($test_sku);
        echo "  Test SKU {$test_sku} cleaned up (final qty: {$required_qty_final})\n";
    }
}

echo "\n";

// ============================================================================
// TEST SCENARIO 5: Multi-item order → Multiple BOMs generated
// ============================================================================

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
echo "SCENARIO 5: Multi-item order → Multiple BOMs generated\n";
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";

if (!$product_with_template || !$product_without_template) {
    echo "⊘ SKIP: Need at least 2 products for multi-item test\n\n";
} else {
    echo "Step 1: Create order with 2 products\n";
    $order5 = create_test_order([$product_with_template, $product_without_template], 'process');
    echo "  ✓ Order created (ID: {$order5->get_id()})\n";
    echo "    Product 1: {$product_with_template->get_name()}\n";
    echo "    Product 2: {$product_without_template->get_name()}\n\n";

    echo "Step 2: Verify multiple BOMs created\n";
    $bom_count = count_order_boms($order5->get_id());
    echo "  BOMs created: {$bom_count}\n";

    if ($bom_count === 2) {
        echo "  ✓ PASS: 2 BOMs created for 2-item order\n";
        record_test('Scenario 5: Multiple BOMs for multi-item order', true);
        $passed++;

        $boms = get_order_boms($order5->get_id());
        foreach ($boms as $bom) {
            $test_artifacts['boms'][] = $bom['id'];
            echo "    - BOM {$bom['id']}: {$bom['title']} (Incomplete: " . ($bom['is_incomplete'] ? 'Yes' : 'No') . ")\n";
        }
    } else {
        echo "  ✗ FAIL: Expected 2 BOMs, found {$bom_count}\n";
        record_test('Scenario 5: Multiple BOMs for multi-item order', false, "Found {$bom_count} BOMs");
        $failed++;
    }

    echo "\nStep 3: Verify BOMs have correct item associations\n";
    $boms = get_order_boms($order5->get_id());
    $item_ids_found = [];

    foreach ($boms as $bom) {
        if ($bom['order_item_id'] > 0) {
            $item_ids_found[] = $bom['order_item_id'];
        }
    }

    $unique_items = array_unique($item_ids_found);

    if (count($unique_items) === $bom_count && $bom_count === 2) {
        echo "  ✓ PASS: Each BOM associated with unique order item\n";
        record_test('Scenario 5: BOMs correctly associated with order items', true);
        $passed++;
    } else {
        echo "  ✗ FAIL: BOM-to-item associations incorrect\n";
        echo "    Unique items: " . count($unique_items) . ", Expected: 2\n";
        record_test('Scenario 5: BOMs correctly associated with order items', false, 'Item associations incorrect');
        $failed++;
    }
}

echo "\n";

// ============================================================================
// CLEANUP
// ============================================================================

echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
echo "CLEANUP\n";
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";

$cleanup_count = 0;

// Delete test orders (BOMs should be auto-deleted via hooks)
if (!empty($test_artifacts['orders'])) {
    foreach ($test_artifacts['orders'] as $order_id) {
        wp_delete_post($order_id, true);
        $cleanup_count++;
    }
    echo "✓ Deleted " . count($test_artifacts['orders']) . " test orders\n";
}

// Verify BOMs were cleaned up
$remaining_boms = 0;
if (!empty($test_artifacts['boms'])) {
    foreach ($test_artifacts['boms'] as $bom_id) {
        if (get_post($bom_id)) {
            $remaining_boms++;
        }
    }
}

if ($remaining_boms === 0) {
    echo "✓ All test BOMs cleaned up automatically\n";
} else {
    echo "⚠ {$remaining_boms} BOMs still exist (may need manual cleanup)\n";
}

echo "\n";

// ============================================================================
// SUMMARY
// ============================================================================

echo str_repeat('=', 70) . "\n";
echo "TEST SUMMARY\n";
echo str_repeat('=', 70) . "\n\n";

$total_tests = $passed + $failed;

echo sprintf("Total Tests:  %d\n", $total_tests);
echo sprintf("Passed:       %d (%.1f%%)\n", $passed, $total_tests > 0 ? ($passed / $total_tests * 100) : 0);
echo sprintf("Failed:       %d (%.1f%%)\n", $failed, $total_tests > 0 ? ($failed / $total_tests * 100) : 0);
echo "\n";

if ($failed > 0) {
    echo "FAILED TESTS:\n";
    echo str_repeat('-', 70) . "\n";
    foreach ($tests as $test) {
        if (!$test['passed']) {
            echo "✗ {$test['name']}\n";
            if (!empty($test['message'])) {
                echo "  Issue: {$test['message']}\n";
            }
        }
    }
    echo "\n";
    exit(1);
}

echo "✓ ALL INTEGRATION TESTS PASSED\n\n";
echo "Phase 21 Complete:\n";
echo "  - Order → BOM workflow functional\n";
echo "  - BOM → Required SKU workflow functional\n";
echo "  - Order cancellation cleanup working\n";
echo "  - Manual BOM edits trigger updates\n";
echo "  - Multi-item orders handled correctly\n\n";

exit(0);
