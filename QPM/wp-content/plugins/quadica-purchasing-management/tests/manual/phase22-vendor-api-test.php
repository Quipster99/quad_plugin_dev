<?php
/**
 * Manual verification script for Phase 22 vendor API connectivity.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/phase22-vendor-api-test.php
 *
 * @package QuadicaPurchasingManagement
 */

use QuadicaPurchasingManagement\Core\Plugin;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorSkuMappingService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorCredentialManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorRateLimiter;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorAvailabilityService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\DigikeyVendorClient;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\MouserVendorClient;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\FutureVendorClient;

if (!defined('ABSPATH') && !defined('WP_CLI')) {
    exit('Direct access not permitted.');
}

require_once dirname(__DIR__, 2) . '/includes/autoloader.php';

$plugin = Plugin::get_instance();

$logger = $plugin->get_service('logging');
$sku_mapping = new VendorSkuMappingService($logger);
$sku_mapping->clear_cache();

$credentials = new VendorCredentialManager($logger);
$rate_limiter = new VendorRateLimiter();

$clients = [
    new DigikeyVendorClient($credentials, $rate_limiter, $logger, $sku_mapping),
    new MouserVendorClient($credentials, $rate_limiter, $logger, $sku_mapping),
    new FutureVendorClient($credentials, $rate_limiter, $logger, $sku_mapping),
];

echo PHP_EOL . '=== Vendor API Connection Tests ===' . PHP_EOL . PHP_EOL;

$availability = new VendorAvailabilityService([], $logger);

foreach ($clients as $client) {
    $availability->register_client($client);
    $result = $client->test_connection();
    $status = $result['success'] ? 'OK' : 'FAIL';
    printf("• %s: %s%s", $client->get_vendor_id(), $status, PHP_EOL);
    if (!empty($result['message'])) {
        printf("    Message: %s%s", $result['message'], PHP_EOL);
    }
}

$test_skus = [
    '296-16374-5-ND',   // Digi-Key common part (LM1117 regulator)
    '512-1N4148',       // Mouser diode part number
    'NCV8402ASTT1G',    // Future Electronics automotive MOSFET
];

echo PHP_EOL . '=== Vendor Availability Probe ===' . PHP_EOL . PHP_EOL;
printf("Requested SKUs: %s%s%s", implode(', ', $test_skus), PHP_EOL, PHP_EOL);

$offers = $availability->fetch_all($test_skus);

if (empty($offers)) {
    echo "No offers returned. Check credentials or SKU mappings." . PHP_EOL;
    return;
}

foreach ($offers as $sku => $vendor_offers) {
    printf("SKU: %s%s", $sku, PHP_EOL);
    foreach ($vendor_offers as $offer) {
        printf(
            "  - Vendor: %s | Stock: %s | Lead Time (days): %s | Price: %s%s",
            $offer['vendor'] ?? 'unknown',
            $offer['quantity_available'] ?? 'n/a',
            $offer['lead_time_days'] ?? 'n/a',
            isset($offer['unit_price']) ? '$' . $offer['unit_price'] : 'n/a',
            PHP_EOL
        );
    }
    echo PHP_EOL;
}
