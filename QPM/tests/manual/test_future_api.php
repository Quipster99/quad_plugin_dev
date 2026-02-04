<?php
/**
 * Test Future Electronics API for LX18-P135-3
 */

require_once __DIR__ . '/wp-load.php';

$vendor_avail = quadica_purchasing()->get('purchasing.vendor_availability');

echo "Testing Future Electronics API for LX18-P135-3...\n\n";

$result = $vendor_avail->fetch_vendor_availability('future', ['LX18-P135-3']);

echo "Result:\n";
print_r($result);

echo "\n\nTesting all vendors for LX18-P135-3...\n\n";
$all_vendors = $vendor_avail->fetch_all(['LX18-P135-3']);

echo "All vendors result:\n";
print_r($all_vendors);
