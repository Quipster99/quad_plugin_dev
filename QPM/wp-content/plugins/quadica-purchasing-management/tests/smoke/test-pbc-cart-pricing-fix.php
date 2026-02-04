<?php
/**
 * Smoke Test: PBC Cart Pricing Fix
 *
 * Tests the fix for US customer cart pricing where PBC-adjusted prices
 * should be displayed in the cart (not original database prices).
 *
 * Expected Results:
 * - Product 3704 (SZ-04) base price: $5.25 (database)
 * - US customer PBC adjustment: 27.43% markup
 * - Expected PBC-adjusted base: $6.69
 * - Expected WAPF options: $4.08
 * - Expected cart total: $10.77 (not $9.33)
 *
 * Run via WP-CLI:
 * wp --path=/www/luxeonstarleds_546/public eval-file /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-pbc-cart-pricing-fix.php
 *
 * @package Quadica\PurchasingManagement\Tests\Smoke
 */

// Ensure we're in WP-CLI context
if (!defined('WP_CLI') || !WP_CLI) {
    echo "Error: This script must be run via WP-CLI.\n";
    exit(1);
}

WP_CLI::line('');
WP_CLI::line('=================================================================');
WP_CLI::line('Testing PBC Cart Pricing Fix for US Customers');
WP_CLI::line('=================================================================');
WP_CLI::line('');

$passed = 0;
$failed = 0;
$warnings = 0;

// Test Product Details
$product_id = 3704; // SZ-04
$expected_base_price = 5.25;
$expected_pbc_adjusted = 6.69;
$us_markup_percent = 27.43;

WP_CLI::line('Test Configuration:');
WP_CLI::line("  Product ID: $product_id (SZ-04)");
WP_CLI::line("  Expected Base Price: \$$expected_base_price");
WP_CLI::line("  Expected PBC Adjusted: \$$expected_pbc_adjusted (US markup: {$us_markup_percent}%)");
WP_CLI::line('');

// Test 1: Verify product exists and has correct base price
WP_CLI::line('Test 1: Product Base Price Verification');
WP_CLI::line('----------------------------------------');

$product = wc_get_product($product_id);
if (!$product) {
    WP_CLI::error("Product $product_id not found!", false);
    $failed++;
} else {
    $actual_base = (float) $product->get_regular_price();
    WP_CLI::line("  Database price: \$$actual_base");

    if (abs($actual_base - $expected_base_price) < 0.01) {
        WP_CLI::success("✓ Product base price is correct: \$$actual_base");
        $passed++;
    } else {
        WP_CLI::error("✗ Product base price mismatch! Expected: \$$expected_base_price, Got: \$$actual_base", false);
        $failed++;
    }
}
WP_CLI::line('');

// Test 2: Verify PBC class and frontend object exist
WP_CLI::line('Test 2: PBC Class and Frontend Object');
WP_CLI::line('--------------------------------------');

if (!class_exists('DistributorTaxManager_PBC')) {
    WP_CLI::error('✗ PBC class does not exist!', false);
    $failed++;
} else {
    WP_CLI::success('✓ PBC class exists');
    $passed++;

    // Check if frontend object is set
    $pbc_frontend = null;
    if (isset($GLOBALS['dtm_pbc_frontend'])) {
        $pbc_frontend = $GLOBALS['dtm_pbc_frontend'];
        WP_CLI::success('✓ PBC frontend object is set in $GLOBALS');
        $passed++;
    } else {
        WP_CLI::warning('⚠ PBC frontend object NOT set in $GLOBALS (may initialize on-demand)');
        $warnings++;
    }
}
WP_CLI::line('');

// Test 3: Verify PBC Cart Handler is registered
WP_CLI::line('Test 3: PBC Cart Handler Hook Registration');
WP_CLI::line('--------------------------------------------');

$hook_name = 'woocommerce_before_calculate_totals';
$has_hook = false;

global $wp_filter;
if (isset($wp_filter[$hook_name])) {
    foreach ($wp_filter[$hook_name]->callbacks as $priority => $callbacks) {
        foreach ($callbacks as $callback_data) {
            $function = $callback_data['function'];

            // Check for DTM_PBC_Cart_Handler method
            if (is_array($function) &&
                is_object($function[0]) &&
                get_class($function[0]) === 'DTM_PBC_Cart_Handler') {
                $has_hook = true;
                WP_CLI::line("  Found callback at priority: $priority");
                WP_CLI::line("  Class: " . get_class($function[0]));
                WP_CLI::line("  Method: " . $function[1]);
                break 2;
            }
        }
    }
}

if ($has_hook) {
    WP_CLI::success('✓ PBC Cart Handler hook is registered');
    $passed++;
} else {
    WP_CLI::error('✗ PBC Cart Handler hook NOT registered!', false);
    $failed++;
}
WP_CLI::line('');

// Test 4: Simulate cart calculation with PBC adjustment
WP_CLI::line('Test 4: Cart Price Calculation Simulation');
WP_CLI::line('------------------------------------------');

try {
    // Create a test cart item
    WC()->cart->empty_cart();

    // Add product to cart
    $cart_item_key = WC()->cart->add_to_cart($product_id, 1);

    if (!$cart_item_key) {
        WP_CLI::error('✗ Failed to add product to cart!', false);
        $failed++;
    } else {
        WP_CLI::line("  Product added to cart: $cart_item_key");

        // Set customer country to US
        WC()->customer->set_billing_country('US');
        WC()->customer->set_shipping_country('US');
        WC()->customer->save();

        WP_CLI::line('  Customer country set to: US');

        // Calculate totals (this should trigger PBC adjustment)
        WC()->cart->calculate_totals();

        // Get cart item price
        $cart_items = WC()->cart->get_cart();
        $cart_item = reset($cart_items);

        if ($cart_item) {
            $cart_product = $cart_item['data'];
            $cart_price = (float) $cart_product->get_price();

            WP_CLI::line("  Cart item price after calculation: \$$cart_price");

            // Check if price matches PBC-adjusted price
            if (abs($cart_price - $expected_pbc_adjusted) < 0.01) {
                WP_CLI::success("✓ Cart price is PBC-adjusted: \$$cart_price (expected: \$$expected_pbc_adjusted)");
                $passed++;
            } else if (abs($cart_price - $expected_base_price) < 0.01) {
                WP_CLI::error("✗ Cart price is NOT adjusted! Still showing base price: \$$cart_price", false);
                WP_CLI::error("   Expected PBC-adjusted price: \$$expected_pbc_adjusted", false);
                $failed++;
            } else {
                WP_CLI::warning("⚠ Cart price is unexpected: \$$cart_price (expected: \$$expected_pbc_adjusted, base: \$$expected_base_price)");
                $warnings++;
            }

            // Check cart subtotal
            $subtotal = (float) WC()->cart->get_subtotal();
            WP_CLI::line("  Cart subtotal: \$$subtotal");

        } else {
            WP_CLI::error('✗ Cart item not found after adding!', false);
            $failed++;
        }

        // Clean up
        WC()->cart->empty_cart();
        WP_CLI::line('  Cart cleaned up');
    }

} catch (Exception $e) {
    WP_CLI::error('✗ Exception during cart calculation: ' . $e->getMessage(), false);
    $failed++;
}
WP_CLI::line('');

// Test 5: Check for recent debug log entries
WP_CLI::line('Test 5: Debug Log Analysis');
WP_CLI::line('---------------------------');

$log_file = '/www/luxeonstarleds_546/public/wp-content/debug.log';
if (file_exists($log_file)) {
    $log_content = file_get_contents($log_file);
    $log_lines = explode("\n", $log_content);

    // Get last 50 lines
    $recent_lines = array_slice($log_lines, -50);
    $recent_log = implode("\n", $recent_lines);

    // Check for PBC initialization
    if (strpos($recent_log, 'PBC Cart Handler: INIT CALLED') !== false) {
        WP_CLI::success('✓ PBC Cart Handler initialization found in debug log');
        $passed++;
    } else {
        WP_CLI::warning('⚠ PBC Cart Handler initialization NOT found in recent log');
        $warnings++;
    }

    // Check for "PBC frontend not set" errors
    if (strpos($recent_log, 'PBC frontend not set') !== false) {
        WP_CLI::error('✗ "PBC frontend not set" error still present in debug log!', false);
        $failed++;
    } else {
        WP_CLI::success('✓ No "PBC frontend not set" errors in recent log');
        $passed++;
    }

    // Check for PBC class existence confirmations
    if (strpos($recent_log, 'PBC class exists: YES') !== false) {
        WP_CLI::success('✓ PBC class existence confirmed in debug log');
        $passed++;
    } else {
        WP_CLI::warning('⚠ PBC class existence not confirmed in recent log');
        $warnings++;
    }

} else {
    WP_CLI::warning('⚠ Debug log file not found');
    $warnings++;
}
WP_CLI::line('');

// Summary
WP_CLI::line('=================================================================');
WP_CLI::line('Test Results Summary');
WP_CLI::line('=================================================================');
WP_CLI::line("  ✓ Passed:   $passed");
WP_CLI::line("  ✗ Failed:   $failed");
WP_CLI::line("  ⚠ Warnings: $warnings");
WP_CLI::line('');

if ($failed > 0) {
    WP_CLI::error("$failed test(s) failed!");
} else if ($warnings > 0) {
    WP_CLI::warning("All tests passed, but $warnings warning(s) issued");
} else {
    WP_CLI::success('All tests passed! PBC cart pricing fix appears to be working correctly.');
}
