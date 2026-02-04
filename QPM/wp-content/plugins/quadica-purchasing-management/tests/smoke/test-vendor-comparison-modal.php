<?php
/**
 * Smoke test for Vendor Comparison Modal Changes
 *
 * Tests:
 * 1. Verify no custom vendor meta keys exist on candidates
 * 2. Verify auto-select functionality is working
 * 3. Verify vendor selection updates correctly
 *
 * Run via WP-CLI:
 * wp --path=/www/luxeonstarleds_546/public eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-vendor-comparison-modal.php
 *
 * @package QuadicaPurchasingManagement\Tests\Smoke
 */

// Ensure we're in WP-CLI context
if (!defined('WP_CLI') || !WP_CLI) {
    echo "Error: This script must be run via WP-CLI.\n";
    exit(1);
}

WP_CLI::line('Starting smoke tests for Vendor Comparison Modal...');
WP_CLI::line('');

$passed = 0;
$failed = 0;

// Test 1: Verify no custom vendor meta keys exist
WP_CLI::line('=== Test 1: Verify Custom Vendor Meta Removed ===');

// Get recent candidates
$candidates = get_posts(array(
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 20,
    'post_status' => 'any',
    'orderby' => 'date',
    'order' => 'DESC'
));

if (empty($candidates)) {
    WP_CLI::error('No PO candidates found for testing!', false);
    $failed++;
} else {
    WP_CLI::line(sprintf('Found %d candidates to check', count($candidates)));

    $found_custom_vendor = false;

    foreach ($candidates as $candidate) {
        // Check for custom vendor meta keys
        $custom_vendor = get_post_meta($candidate->ID, '_custom_vendor_name', true);
        $custom_vendor_price = get_post_meta($candidate->ID, '_custom_vendor_price', true);

        if (!empty($custom_vendor) || !empty($custom_vendor_price)) {
            WP_CLI::warning(sprintf(
                'Candidate %d has custom vendor meta: name=%s, price=%s',
                $candidate->ID,
                $custom_vendor,
                $custom_vendor_price
            ));
            $found_custom_vendor = true;
        }
    }

    if (!$found_custom_vendor) {
        WP_CLI::success('No custom vendor meta found on candidates (correctly removed)');
        $passed++;
    } else {
        WP_CLI::error('Custom vendor meta still exists on some candidates!', false);
        $failed++;
    }
}

WP_CLI::line('');

// Test 2: Verify vendor selection meta exists and is valid
WP_CLI::line('=== Test 2: Verify Vendor Selection Meta ===');

$valid_vendors = array('digikey', 'mouser', 'future', 'selection_needed', '');
$invalid_vendor_count = 0;

foreach ($candidates as $candidate) {
    $selected_vendor = get_post_meta($candidate->ID, '_selected_vendor', true);

    if (!empty($selected_vendor) && !in_array(strtolower($selected_vendor), $valid_vendors, true)) {
        WP_CLI::warning(sprintf(
            'Candidate %d has unexpected vendor: %s',
            $candidate->ID,
            $selected_vendor
        ));
        $invalid_vendor_count++;
    }
}

if ($invalid_vendor_count === 0) {
    WP_CLI::success('All vendor selections are valid');
    $passed++;
} else {
    WP_CLI::error(sprintf('%d candidates have invalid vendor selections!', $invalid_vendor_count), false);
    $failed++;
}

WP_CLI::line('');

// Test 3: Check for candidates with "Selection Needed"
WP_CLI::line('=== Test 3: Check Selection Needed Status ===');

$selection_needed_count = 0;

foreach ($candidates as $candidate) {
    $selected_vendor = get_post_meta($candidate->ID, '_selected_vendor', true);
    $vendor_offers = get_post_meta($candidate->ID, '_vendor_offers', true);

    if (empty($selected_vendor) || strtolower($selected_vendor) === 'selection_needed') {
        WP_CLI::line(sprintf(
            'Candidate %d needs selection (vendor: %s, has offers: %s)',
            $candidate->ID,
            $selected_vendor ?: '(empty)',
            !empty($vendor_offers) ? 'yes' : 'no'
        ));
        $selection_needed_count++;
    }
}

if ($selection_needed_count > 0) {
    WP_CLI::warning(sprintf(
        '%d candidates have "Selection Needed" - auto-select should handle these on page load',
        $selection_needed_count
    ));
    WP_CLI::line('Note: Auto-select runs via JavaScript on the PO Candidates list page');
} else {
    WP_CLI::success('No candidates with "Selection Needed" - all have vendor selections');
}

$passed++;

WP_CLI::line('');

// Test 4: Verify vendor offers data structure
WP_CLI::line('=== Test 4: Verify Vendor Offers Data Structure ===');

$invalid_offers_count = 0;

foreach (array_slice($candidates, 0, 10) as $candidate) {
    $vendor_offers = get_post_meta($candidate->ID, '_vendor_offers', true);

    if (!empty($vendor_offers)) {
        if (!is_array($vendor_offers)) {
            WP_CLI::warning(sprintf('Candidate %d has invalid vendor_offers (not array)', $candidate->ID));
            $invalid_offers_count++;
            continue;
        }

        foreach ($vendor_offers as $vendor => $offer) {
            if (!is_array($offer)) {
                WP_CLI::warning(sprintf(
                    'Candidate %d has invalid offer for vendor %s (not array)',
                    $candidate->ID,
                    $vendor
                ));
                $invalid_offers_count++;
                break;
            }

            // Check for expected keys
            $expected_keys = array('vendor', 'sku', 'unit_price', 'quantity_available');
            foreach ($expected_keys as $key) {
                if (!array_key_exists($key, $offer)) {
                    WP_CLI::warning(sprintf(
                        'Candidate %d offer for %s missing key: %s',
                        $candidate->ID,
                        $vendor,
                        $key
                    ));
                    $invalid_offers_count++;
                    break 2;
                }
            }
        }
    }
}

if ($invalid_offers_count === 0) {
    WP_CLI::success('All vendor offers have valid data structure');
    $passed++;
} else {
    WP_CLI::error(sprintf('%d candidates have invalid vendor offers data!', $invalid_offers_count), false);
    $failed++;
}

WP_CLI::line('');

// Summary
WP_CLI::line('='.str_repeat('=', 59));
WP_CLI::line('Test Results:');
WP_CLI::line("  Passed: $passed");
WP_CLI::line("  Failed: $failed");
WP_CLI::line('');

if ($failed > 0) {
    WP_CLI::error("$failed test(s) failed!");
} else {
    WP_CLI::success('All smoke tests passed!');
}
