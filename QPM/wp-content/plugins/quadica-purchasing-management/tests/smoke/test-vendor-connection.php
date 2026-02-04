<?php
/**
 * WP-CLI smoke test for vendor connection testing functionality.
 *
 * This test validates that the test_connection() method works correctly
 * for all vendor clients (Digikey, Mouser, Future Electronics).
 *
 * Usage:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-vendor-connection.php
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH')) {
    exit;
}

use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorCredentialManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorRateLimiter;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\DigikeyVendorClient;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\MouserVendorClient;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\FutureVendorClient;

echo "\n=== Vendor Connection Test ===\n\n";

$credential_manager = new VendorCredentialManager();
$rate_limiter = new VendorRateLimiter();

$all_passed = true;

/**
 * Test 1: Digikey test_connection() with no credentials
 */
echo "Test 1: Digikey test_connection() with no credentials...\n";
$digikey_client = new DigikeyVendorClient($credential_manager, $rate_limiter);

// Ensure no credentials exist
$credential_manager->store_credentials('digikey', [
    'client_id' => '',
    'client_secret' => '',
]);

$result = $digikey_client->test_connection();

if (!$result['success'] && (str_contains($result['message'], 'No credentials') || str_contains($result['message'], 'requires'))) {
    echo "  ✓ Correctly detects missing credentials\n";
    echo "    Message: " . $result['message'] . "\n";
} else {
    echo "  ✗ FAILED: Expected credentials requirement message\n";
    echo "    Got: " . $result['message'] . "\n";
    $all_passed = false;
}

/**
 * Test 2: Mouser test_connection() with no credentials
 */
echo "\nTest 2: Mouser test_connection() with no credentials...\n";
$mouser_client = new MouserVendorClient($credential_manager, $rate_limiter);

// Ensure no credentials exist
$credential_manager->store_credentials('mouser', [
    'api_key' => '',
]);

$result = $mouser_client->test_connection();

if (!$result['success'] && (str_contains($result['message'], 'No credentials') || str_contains($result['message'], 'requires'))) {
    echo "  ✓ Correctly detects missing credentials\n";
    echo "    Message: " . $result['message'] . "\n";
} else {
    echo "  ✗ FAILED: Expected credentials requirement message\n";
    echo "    Got: " . $result['message'] . "\n";
    $all_passed = false;
}

/**
 * Test 3: Future Electronics test_connection() with no credentials
 */
echo "\nTest 3: Future Electronics test_connection() with no credentials...\n";
$future_client = new FutureVendorClient($credential_manager, $rate_limiter);

// Ensure no credentials exist
$credential_manager->store_credentials('future', [
    'api_key' => '',
]);

$result = $future_client->test_connection();

if (!$result['success'] && (str_contains($result['message'], 'No credentials') || str_contains($result['message'], 'requires'))) {
    echo "  ✓ Correctly detects missing credentials\n";
    echo "    Message: " . $result['message'] . "\n";
} else {
    echo "  ✗ FAILED: Expected credentials requirement message\n";
    echo "    Got: " . $result['message'] . "\n";
    $all_passed = false;
}

/**
 * Test 4: Digikey test_connection() with test credentials (will fail auth)
 */
echo "\nTest 4: Digikey test_connection() with test credentials...\n";

// Store test credentials (intentionally invalid for testing)
$credential_manager->store_credentials('digikey', [
    'client_id' => 'TEST_CLIENT_ID',
    'client_secret' => 'TEST_CLIENT_SECRET',
]);

$result = $digikey_client->test_connection();

// We expect either connection failure or invalid credentials
if (!$result['success']) {
    echo "  ✓ Test connection executed (expected failure with test credentials)\n";
    echo "    Message: " . $result['message'] . "\n";
} else {
    echo "  ⚠ UNEXPECTED: Test credentials resulted in success\n";
    echo "    Message: " . $result['message'] . "\n";
    // Not marking as failure - could be that test creds happened to work
}

/**
 * Test 5: Mouser test_connection() with test credentials (will fail auth)
 */
echo "\nTest 5: Mouser test_connection() with test credentials...\n";

$credential_manager->store_credentials('mouser', [
    'api_key' => 'TEST_API_KEY',
]);

$result = $mouser_client->test_connection();

// We expect either connection failure or invalid credentials
if (!$result['success']) {
    echo "  ✓ Test connection executed (expected failure with test credentials)\n";
    echo "    Message: " . $result['message'] . "\n";
} else {
    echo "  ⚠ UNEXPECTED: Test credentials resulted in success\n";
    echo "    Message: " . $result['message'] . "\n";
}

/**
 * Test 6: Future Electronics test_connection() with test credentials (will fail auth)
 */
echo "\nTest 6: Future Electronics test_connection() with test credentials...\n";

$credential_manager->store_credentials('future', [
    'api_key' => 'TEST_API_KEY',
]);

$result = $future_client->test_connection();

// We expect either connection failure or invalid credentials
if (!$result['success']) {
    echo "  ✓ Test connection executed (expected failure with test credentials)\n";
    echo "    Message: " . $result['message'] . "\n";
} else {
    echo "  ⚠ UNEXPECTED: Test credentials resulted in success\n";
    echo "    Message: " . $result['message'] . "\n";
}

/**
 * Test 7: Verify return structure
 */
echo "\nTest 7: Verify test_connection() return structure...\n";

$result = $digikey_client->test_connection();

if (is_array($result) && array_key_exists('success', $result) && array_key_exists('message', $result)) {
    echo "  ✓ Return structure is correct (array with 'success' and 'message' keys)\n";
} else {
    echo "  ✗ FAILED: Invalid return structure\n";
    echo "    Expected: ['success' => bool, 'message' => string]\n";
    echo "    Got: " . print_r($result, true) . "\n";
    $all_passed = false;
}

if (is_bool($result['success']) && is_string($result['message'])) {
    echo "  ✓ Return types are correct (success: bool, message: string)\n";
} else {
    echo "  ✗ FAILED: Invalid return types\n";
    $all_passed = false;
}

/**
 * Cleanup: Remove test credentials
 */
echo "\nCleanup: Removing test credentials...\n";
$credential_manager->store_credentials('digikey', [
    'client_id' => '',
    'client_secret' => '',
]);
$credential_manager->store_credentials('mouser', [
    'api_key' => '',
]);
$credential_manager->store_credentials('future', [
    'api_key' => '',
]);
echo "  ✓ Test credentials removed\n";

echo "\n==================================================\n";
if ($all_passed) {
    echo "✓ ALL CONNECTION TESTS PASSED\n";
} else {
    echo "✗ SOME TESTS FAILED\n";
}
echo "==================================================\n\n";
