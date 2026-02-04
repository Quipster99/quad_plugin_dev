<?php
/**
 * Test vendor API calls directly
 * Run via: wp eval-file test-vendor-api-direct.php
 */

// Get vendor availability service
$plugin = QuadicaPurchasingManagement\Core\Plugin::get_instance();
$vendor_provider = $plugin->get_service('vendor_provider');

if (!$vendor_provider) {
    echo "ERROR: vendor_provider service not found\n";
    exit(1);
}

$vendor_avail = $vendor_provider->get_availability_service();

// Use reflection to get clients
$reflection = new ReflectionClass($vendor_avail);
$clientsProp = $reflection->getProperty('clients');
$clientsProp->setAccessible(true);
$clients = $clientsProp->getValue($vendor_avail);

echo "=== Vendor API Test ===\n";
echo "Clients registered: " . count($clients) . "\n\n";

// Test each client individually
$test_sku = 'LX18-P135-3';

foreach ($clients as $vendor_id => $client) {
    echo "Testing {$vendor_id}...\n";

    try {
        $result = $client->fetch_availability([$test_sku]);
        echo "  Result: " . json_encode($result) . "\n";

        if (empty($result)) {
            echo "  WARNING: Empty result returned\n";

            // Check rate limiter
            $rate_limiter = $plugin->get_service('vendor_provider');
            $rateLimiterReflection = new ReflectionClass($vendor_provider);
            $rateLimiterProp = $rateLimiterReflection->getProperty('rate_limiter');
            $rateLimiterProp->setAccessible(true);
            $rateLimiter = $rateLimiterProp->getValue($vendor_provider);

            $can_request = $rateLimiter->can_request($vendor_id);
            echo "  Can make request (rate limit check): " . ($can_request ? 'YES' : 'NO') . "\n";
        }
    } catch (Exception $e) {
        echo "  ERROR: " . $e->getMessage() . "\n";
    }

    echo "\n";
}

// Check debug log
echo "=== Recent Debug Log Entries ===\n";
$log_file = WP_CONTENT_DIR . '/debug.log';
if (file_exists($log_file)) {
    $lines = file($log_file);
    $recent = array_slice($lines, -20);

    $found_vendor_logs = false;
    foreach ($recent as $line) {
        if (stripos($line, 'vendor') !== false ||
            stripos($line, 'qpm') !== false ||
            stripos($line, 'digikey') !== false ||
            stripos($line, 'mouser') !== false) {
            echo $line;
            $found_vendor_logs = true;
        }
    }

    if (!$found_vendor_logs) {
        echo "(No vendor-related log entries found in last 20 lines)\n";
    }
} else {
    echo "(Debug log file not found)\n";
}

echo "\nDONE\n";
