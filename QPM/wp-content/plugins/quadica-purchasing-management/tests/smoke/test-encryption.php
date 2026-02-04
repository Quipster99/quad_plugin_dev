<?php
/**
 * Encryption Test - Verify Credential Encryption Works
 *
 * Run via WP-CLI: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-encryption.php
 *
 * Purpose: Test encryption/decryption roundtrip for vendor credentials
 */

if (!defined('ABSPATH')) {
    echo "Error: This script must be run through WP-CLI\n";
    exit(1);
}

echo "=== Vendor Credential Encryption Test ===\n\n";

// Get credential manager instance
$credential_manager = new \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorCredentialManager();

// Test 1: Store test credentials
echo "Test 1: Storing test credentials...\n";
$test_credentials = [
    'client_id' => 'TEST_CLIENT_ID_12345',
    'client_secret' => 'TEST_SECRET_67890_ABCDEF',
    'api_key' => 'TEST_API_KEY_QWERTY',
];

$credential_manager->store_credentials('test_vendor', $test_credentials);
echo "  ✓ Credentials stored\n";

// Test 2: Retrieve credentials
echo "\nTest 2: Retrieving credentials...\n";
$retrieved = $credential_manager->get_credentials('test_vendor');

if (empty($retrieved)) {
    echo "  ✗ Failed to retrieve credentials\n";
    exit(1);
}
echo "  ✓ Credentials retrieved\n";

// Test 3: Verify decrypted values match original
echo "\nTest 3: Verifying decrypted values match original...\n";
$all_match = true;

foreach ($test_credentials as $key => $original_value) {
    $retrieved_value = $retrieved[$key] ?? '';

    if ($retrieved_value !== $original_value) {
        echo "  ✗ Mismatch for '$key'\n";
        echo "    Expected: $original_value\n";
        echo "    Got: $retrieved_value\n";
        $all_match = false;
    }
}

if ($all_match) {
    echo "  ✓ All values match after decryption\n";
} else {
    echo "  ✗ Decryption failed - values don't match\n";
    exit(1);
}

// Test 4: Verify encrypted values in database are NOT plaintext
echo "\nTest 4: Verifying values are encrypted in database...\n";
$stored_option = get_option('qpm_vendor_credentials', []);
$stored_vendor_creds = $stored_option['test_vendor'] ?? [];

if (empty($stored_vendor_creds)) {
    echo "  ✗ No credentials found in database\n";
    exit(1);
}

$plaintext_found = false;
foreach ($stored_vendor_creds as $key => $stored_value) {
    // Check if the stored value matches the plaintext (it shouldn't)
    $original_value = $test_credentials[$key] ?? '';
    if ($stored_value === $original_value) {
        echo "  ✗ SECURITY ISSUE: '$key' is stored as plaintext!\n";
        echo "    Stored value: $stored_value\n";
        $plaintext_found = true;
    }
}

if (!$plaintext_found) {
    echo "  ✓ All credentials are encrypted (not readable as plaintext)\n";
    echo "  Sample encrypted value: " . substr($stored_vendor_creds['client_id'] ?? '', 0, 50) . "...\n";
} else {
    echo "  ✗ CRITICAL: Credentials are NOT encrypted!\n";
    exit(1);
}

// Test 5: Test placeholder handling (should preserve existing value)
echo "\nTest 5: Testing placeholder handling...\n";
$placeholder_credentials = [
    'client_id' => '**********',
    'client_secret' => 'NEW_SECRET_VALUE',
    'api_key' => '**********',
];

$credential_manager->store_credentials('test_vendor', $placeholder_credentials);
$after_placeholder = $credential_manager->get_credentials('test_vendor');

// client_id should be unchanged (placeholder skipped)
if ($after_placeholder['client_id'] === $test_credentials['client_id']) {
    echo "  ✓ Placeholder preserved existing client_id\n";
} else {
    echo "  ✗ Placeholder did NOT preserve client_id\n";
    echo "    Expected: {$test_credentials['client_id']}\n";
    echo "    Got: {$after_placeholder['client_id']}\n";
    exit(1);
}

// client_secret should be updated
if ($after_placeholder['client_secret'] === 'NEW_SECRET_VALUE') {
    echo "  ✓ New client_secret value saved correctly\n";
} else {
    echo "  ✗ New client_secret value NOT saved\n";
    exit(1);
}

// api_key should be unchanged (placeholder skipped)
if ($after_placeholder['api_key'] === $test_credentials['api_key']) {
    echo "  ✓ Placeholder preserved existing api_key\n";
} else {
    echo "  ✗ Placeholder did NOT preserve api_key\n";
    exit(1);
}

// Cleanup: Remove test credentials
echo "\nCleanup: Removing test credentials...\n";
$all_creds = get_option('qpm_vendor_credentials', []);
unset($all_creds['test_vendor']);
update_option('qpm_vendor_credentials', $all_creds, false);
echo "  ✓ Test credentials removed\n";

echo "\n" . str_repeat("=", 50) . "\n";
echo "✓ ALL ENCRYPTION TESTS PASSED\n";
echo str_repeat("=", 50) . "\n";
exit(0);
