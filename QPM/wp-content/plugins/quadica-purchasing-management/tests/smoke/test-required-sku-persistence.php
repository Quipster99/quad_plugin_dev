<?php
/**
 * Smoke Test - Required SKU Persistence
 *
 * Run via WP-CLI: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-required-sku-persistence.php
 *
 * Purpose: Validate that Required SKU posts are preserved (set to qty=0) instead of deleted
 * when requirements are cleared or reduced to zero.
 */

if (!defined('ABSPATH')) {
    echo "Error: This script must be run through WP-CLI\n";
    exit(1);
}

use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\WordPressRequiredSkuStore;

echo "=== Required SKU Persistence Smoke Test ===\n\n";

$tests_passed = 0;
$tests_failed = 0;

// Initialize services
$store = new WordPressRequiredSkuStore();
$manager = new RequiredSkuManager($store);

// Test SKU for this smoke test
$test_sku = 'TEST-PERSISTENCE-' . time();

// Cleanup any existing test post
$existing = $store->find($test_sku);
if ($existing) {
    wp_delete_post($existing['post_id'], true);
}

// Test 1: Create a Required SKU
echo "Test 1: Create Required SKU\n";
$manager->add_requirement($test_sku, 10);
$record = $store->find($test_sku);

if ($record && $record['required_quantity'] === 10) {
    echo "  ✓ Required SKU '{$test_sku}' created with qty=10\n";
    echo "    Post ID: {$record['post_id']}\n";
    $tests_passed++;
    $post_id = $record['post_id'];
} else {
    echo "  ✗ Failed to create Required SKU\n";
    $tests_failed++;
    $post_id = null;
}

// Test 2: Reduce to non-zero quantity
echo "\nTest 2: Reduce quantity (remain > 0)\n";
if ($post_id) {
    $manager->reduce_requirement($test_sku, 3);
    $record = $store->find($test_sku);

    if ($record && $record['required_quantity'] === 7 && $record['post_id'] === $post_id) {
        echo "  ✓ Quantity reduced from 10 to 7, post preserved\n";
        $tests_passed++;
    } else {
        echo "  ✗ Unexpected state after reduction\n";
        if ($record) {
            echo "    Got: qty={$record['required_quantity']}, post_id={$record['post_id']}\n";
        }
        $tests_failed++;
    }
}

// Test 3: Reduce to zero - post should be preserved (NEW BEHAVIOR)
echo "\nTest 3: Reduce to zero (post should be preserved)\n";
if ($post_id) {
    $manager->reduce_requirement($test_sku, 7);
    $record = $store->find($test_sku);

    if ($record && $record['required_quantity'] === 0 && $record['post_id'] === $post_id) {
        echo "  ✓ POST PRESERVED with qty=0 (persistence model working!)\n";
        echo "    Post ID still: {$record['post_id']}\n";
        $tests_passed++;
    } else if (!$record) {
        echo "  ✗ FAILED: Post was deleted instead of preserved\n";
        $tests_failed++;
    } else {
        echo "  ✗ Unexpected state\n";
        echo "    Got: qty={$record['required_quantity']}, post_id={$record['post_id']}\n";
        $tests_failed++;
    }
}

// Test 4: Re-add quantity to existing zero-qty record
echo "\nTest 4: Re-add quantity to zero-qty record\n";
$record = $store->find($test_sku);
if ($record && $record['post_id'] === $post_id) {
    $manager->add_requirement($test_sku, 5);
    $record = $store->find($test_sku);

    if ($record && $record['required_quantity'] === 5 && $record['post_id'] === $post_id) {
        echo "  ✓ Quantity restored to 5 on existing post\n";
        echo "    Same Post ID: {$record['post_id']}\n";
        $tests_passed++;
    } else {
        echo "  ✗ Failed to re-add quantity\n";
        $tests_failed++;
    }
}

// Test 5: clear_requirement() should zero without deleting
echo "\nTest 5: clear_requirement() preserves post\n";
$record = $store->find($test_sku);
if ($record && $record['post_id'] === $post_id) {
    $manager->clear_requirement($test_sku);
    $record = $store->find($test_sku);

    if ($record && $record['required_quantity'] === 0 && $record['post_id'] === $post_id) {
        echo "  ✓ clear_requirement() set qty=0 and preserved post\n";
        $tests_passed++;
    } else if (!$record) {
        echo "  ✗ FAILED: clear_requirement() deleted the post\n";
        $tests_failed++;
    } else {
        echo "  ✗ Unexpected state after clear_requirement()\n";
        $tests_failed++;
    }
}

// Test 6: Verify zero_quantity() directly
echo "\nTest 6: Direct zero_quantity() call\n";
// First restore some quantity
$manager->add_requirement($test_sku, 15);
$record = $store->find($test_sku);
if ($record && $record['required_quantity'] === 15) {
    $store->zero_quantity($test_sku);
    $record = $store->find($test_sku);

    if ($record && $record['required_quantity'] === 0 && $record['post_id'] === $post_id) {
        echo "  ✓ zero_quantity() works correctly\n";
        $tests_passed++;
    } else {
        echo "  ✗ zero_quantity() failed\n";
        $tests_failed++;
    }
} else {
    echo "  ✗ Could not prepare test\n";
    $tests_failed++;
}

// Test 7: Verify candidate link is cleared when zeroing
echo "\nTest 7: Candidate link cleared on zero\n";
$record = $store->find($test_sku);
if ($record) {
    // Set a fake candidate link
    $payload = [
        'sku'               => $test_sku,
        'post_id'           => $post_id,
        'required_quantity' => 10,
        'po_candidate_id'   => 99999, // fake candidate ID
    ];
    $store->save($payload);

    // Now zero it
    $store->zero_quantity($test_sku);
    $record = $store->find($test_sku);

    if ($record && $record['po_candidate_id'] === null) {
        echo "  ✓ Candidate link cleared when zeroing\n";
        $tests_passed++;
    } else {
        echo "  ✗ Candidate link not cleared: " . var_export($record['po_candidate_id'], true) . "\n";
        $tests_failed++;
    }
}

// Cleanup
echo "\n--- Cleanup ---\n";
$record = $store->find($test_sku);
if ($record) {
    wp_delete_post($record['post_id'], true);
    echo "Deleted test post ID {$record['post_id']}\n";
}

// Summary
echo "\n" . str_repeat("=", 50) . "\n";
echo "REQUIRED SKU PERSISTENCE TEST RESULTS\n";
echo str_repeat("=", 50) . "\n";
echo "Tests Passed: {$tests_passed}\n";
echo "Tests Failed: {$tests_failed}\n";
echo "Total Tests:  " . ($tests_passed + $tests_failed) . "\n";

if ($tests_failed === 0) {
    echo "\n✓ ALL PERSISTENCE TESTS PASSED\n";
    echo "Required SKU posts are now preserved when quantity reaches zero.\n";
    exit(0);
} else {
    echo "\n✗ SOME TESTS FAILED - Please review output above\n";
    exit(1);
}
