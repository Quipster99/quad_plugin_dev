<?php
/**
 * Debug script to test vendor comparison modal AJAX response
 *
 * This script simulates the AJAX call to qpm_get_vendor_offers to see
 * what data is being returned.
 */

// Find a test candidate with vendor offers
$candidates = get_posts([
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 5,
    'post_status' => 'publish',
]);

echo "=== Testing Vendor Comparison Modal AJAX ===\n\n";

if (empty($candidates)) {
    echo "ERROR: No PO candidates found in database\n";
    exit(1);
}

foreach ($candidates as $candidate) {
    $candidate_id = $candidate->ID;

    echo "Testing Candidate ID: {$candidate_id}\n";
    echo "Title: {$candidate->post_title}\n";

    // Get candidate items
    $items = get_post_meta($candidate_id, '_qpm_candidate_items', true);

    if (!is_array($items) || empty($items)) {
        echo "  ❌ No _qpm_candidate_items found\n\n";
        continue;
    }

    $candidate_data = $items[0] ?? [];

    // Check for offers
    $offers = $candidate_data['offers'] ?? [];
    $sku = $candidate_data['sku'] ?? '';
    $vendor = $candidate_data['vendor'] ?? '';
    $required_qty = $candidate_data['required_quantity'] ?? 0;

    echo "  SKU: {$sku}\n";
    echo "  Vendor: {$vendor}\n";
    echo "  Required Qty: {$required_qty}\n";
    echo "  Offers count: " . count($offers) . "\n";

    if (empty($offers)) {
        echo "  ❌ No offers array found\n\n";
        continue;
    }

    // Check meta vendor
    $meta_vendor = get_post_meta($candidate_id, '_qpm_candidate_vendor', true);
    echo "  Meta vendor: " . ($meta_vendor ?: '(empty)') . "\n";

    // Simulate the AJAX handler logic
    echo "\n  --- Simulating AJAX Response ---\n";

    // Calculate scores
    $scored_offers = [];
    foreach ($offers as $offer) {
        if (!is_array($offer) || empty($offer['vendor'])) {
            continue;
        }

        $quantity = isset($offer['quantity_available']) ? (int) $offer['quantity_available'] : 0;
        $lead_time = isset($offer['lead_time_days']) ? (int) $offer['lead_time_days'] : 0;
        $score = ($quantity >= $required_qty ? 50 : $quantity) - ($lead_time * 2);

        $offer['score'] = max(0, $score);
        $scored_offers[] = $offer;
    }

    // Sort by score
    usort($scored_offers, static function ($a, $b) {
        return ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
    });

    $current_vendor = $meta_vendor ?: $vendor;

    $response_data = [
        'offers' => $scored_offers,
        'current_vendor' => $current_vendor,
        'required_qty' => $required_qty,
    ];

    echo "  Response data:\n";
    echo "    - Offers count: " . count($scored_offers) . "\n";
    echo "    - Current vendor: {$current_vendor}\n";
    echo "    - Required qty: {$required_qty}\n";

    // Show each offer
    if (!empty($scored_offers)) {
        echo "\n  Offers details:\n";
        foreach ($scored_offers as $i => $offer) {
            echo "    " . ($i + 1) . ". {$offer['vendor']}\n";
            echo "       - SKU: " . ($offer['sku'] ?? $offer['part_number'] ?? 'N/A') . "\n";
            echo "       - Price: $" . number_format($offer['unit_price'] ?? 0, 2) . "\n";
            echo "       - Stock: " . ($offer['quantity_available'] ?? 0) . "\n";
            echo "       - Lead time: " . ($offer['lead_time_days'] ?? 0) . " days\n";
            echo "       - Score: " . ($offer['score'] ?? 0) . "\n";
        }

        echo "\n  ✅ This candidate should work for modal testing\n";
        echo "  Test URL: " . admin_url("edit.php?post_type=quad_po_candidate") . "\n";

        // Output JSON for testing
        echo "\n  JSON Response (copy for manual testing):\n";
        echo json_encode($response_data, JSON_PRETTY_PRINT) . "\n";

        break; // Found a good candidate, stop here
    }

    echo "\n";
}

echo "\n=== JavaScript Debug Instructions ===\n";
echo "1. Open browser console (F12)\n";
echo "2. Click 'Compare Vendors' button\n";
echo "3. Look for these console messages:\n";
echo "   - '[QPM] Vendor comparison loadOffers triggered for candidate X'\n";
echo "   - '[QPM] Vendor comparison AJAX response: {...}'\n";
echo "   - '[QPM] Vendor comparison renderOffers payload: {...}'\n";
echo "4. Check if any errors appear\n";
echo "5. Verify the response data structure matches expected format\n";

echo "\n=== Common Issues ===\n";
echo "1. Empty offers array → Shows 'No vendor offers found'\n";
echo "2. Invalid response format → Shows error message\n";
echo "3. JavaScript errors → Check console for errors\n";
echo "4. CSS issues → Modal content hidden by CSS\n";

echo "\nDONE\n";
