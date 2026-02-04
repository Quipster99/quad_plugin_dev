<?php
/**
 * Refresh DigiKey OAuth token and test all vendor APIs
 */

require_once __DIR__ . '/wp-load.php';

$vendor_avail = quadica_purchasing()->get('purchasing.vendor_availability');

echo "========================================\n";
echo "Refreshing DigiKey OAuth Token...\n";
echo "========================================\n";
$vendor_avail->refresh_tokens();
echo "✅ Token refresh completed\n\n";

echo "========================================\n";
echo "Testing LX18-P135-3 on All Vendors\n";
echo "========================================\n\n";

$sku = 'LX18-P135-3';

echo "--- DigiKey ---\n";
$digikey = $vendor_avail->fetch_vendor_availability('digikey', [$sku]);
if (!empty($digikey)) {
    print_r($digikey);
} else {
    echo "❌ No offers from DigiKey\n";
}

echo "\n--- Mouser ---\n";
$mouser = $vendor_avail->fetch_vendor_availability('mouser', [$sku]);
if (!empty($mouser)) {
    print_r($mouser);
} else {
    echo "❌ No offers from Mouser\n";
}

echo "\n--- Future Electronics ---\n";
$future = $vendor_avail->fetch_vendor_availability('future', [$sku]);
if (!empty($future)) {
    print_r($future);
} else {
    echo "❌ No offers from Future\n";
}

echo "\n========================================\n";
echo "Testing fetch_all() (Combined)\n";
echo "========================================\n";
$all = $vendor_avail->fetch_all([$sku]);
print_r($all);

echo "\n========================================\n";
echo "Summary\n";
echo "========================================\n";
$total_offers = 0;
foreach ($all as $vendor_sku => $offers) {
    $total_offers += count($offers);
}
echo "Total offers aggregated: $total_offers\n";
echo "SKUs with offers: " . count($all) . "\n";
