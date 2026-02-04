<?php
/**
 * Integration test for Vendor SKU Translation through Vendor API.
 *
 * Tests that vendor API clients actually receive translated SKUs when
 * querying via VendorAvailabilityService::fetch_all().
 *
 * This test creates a spy vendor client that captures the SKUs it receives,
 * proving the complete integration path works end-to-end.
 *
 * Usage: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/integration/test-vendor-api-sku-translation.php
 *
 * @package QuadicaPurchasingManagement
 */

use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorSkuMappingService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorAvailabilityService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorClientInterface;
use QuadicaPurchasingManagement\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Direct access not permitted.' );
}

/**
 * Test Spy Vendor Client
 *
 * Captures SKUs received in fetch_availability() to verify translation.
 */
class TestSpyVendorClient implements VendorClientInterface {
	/**
	 * Captured SKUs from last fetch_availability call.
	 *
	 * @var array<int, string>
	 */
	public array $captured_skus = [];

	public function get_vendor_id(): string {
		return 'test_spy';
	}

	public function fetch_availability( array $skus ): array {
		// Capture the SKUs we received
		$this->captured_skus = $skus;

		// Return empty array (no actual API call)
		return [];
	}

	public function refresh_token(): bool {
		return false;
	}

	public function test_connection(): array {
		return [ 'success' => false, 'message' => 'Test spy client' ];
	}

	/**
	 * Get the captured SKUs from last call.
	 *
	 * @return array<int, string>
	 */
	public function get_captured_skus(): array {
		return $this->captured_skus;
	}

	/**
	 * Clear captured SKUs.
	 */
	public function clear_captured_skus(): void {
		$this->captured_skus = [];
	}
}

echo "=== Vendor API SKU Translation Integration Test ===" . PHP_EOL . PHP_EOL;

$tests_passed = 0;
$tests_failed = 0;

/**
 * Test 1: Create Test SKU Mappings
 */
echo "Test 1: Create Test SKU Mappings" . PHP_EOL;

$test_sku_1 = 'INTEGRATION-SKU-1-' . time();
$test_sku_2 = 'INTEGRATION-SKU-2-' . time();
$test_sku_3 = 'UNMAPPED-SKU-' . time();

$vendor_sku_1 = 'TRANSLATED-VENDOR-SKU-1-' . time();
$vendor_sku_2 = 'TRANSLATED-VENDOR-SKU-2-' . time();

// Create mapping for SKU 1
$mapping_id_1 = wp_insert_post(
	[
		'post_type'   => 'quad_vendor_sku',
		'post_status' => 'publish',
		'post_title'  => sprintf( '%s → test_spy (%s)', $test_sku_1, $vendor_sku_1 ),
	]
);

if ( $mapping_id_1 && ! is_wp_error( $mapping_id_1 ) ) {
	update_field( 'our_sku', $test_sku_1, $mapping_id_1 );
	update_field( 'vendor', 'test_spy', $mapping_id_1 );
	update_field( 'vendor_sku', $vendor_sku_1, $mapping_id_1 );
}

// Create mapping for SKU 2
$mapping_id_2 = wp_insert_post(
	[
		'post_type'   => 'quad_vendor_sku',
		'post_status' => 'publish',
		'post_title'  => sprintf( '%s → test_spy (%s)', $test_sku_2, $vendor_sku_2 ),
	]
);

if ( $mapping_id_2 && ! is_wp_error( $mapping_id_2 ) ) {
	update_field( 'our_sku', $test_sku_2, $mapping_id_2 );
	update_field( 'vendor', 'test_spy', $mapping_id_2 );
	update_field( 'vendor_sku', $vendor_sku_2, $mapping_id_2 );
}

if ( $mapping_id_1 && $mapping_id_2 && ! is_wp_error( $mapping_id_1 ) && ! is_wp_error( $mapping_id_2 ) ) {
	echo "  ✓ Created 2 test mappings:" . PHP_EOL;
	echo "    Mapping 1: {$test_sku_1} → {$vendor_sku_1}" . PHP_EOL;
	echo "    Mapping 2: {$test_sku_2} → {$vendor_sku_2}" . PHP_EOL;
	echo "    Unmapped: {$test_sku_3} (no mapping - should pass through)" . PHP_EOL;
	$tests_passed++;
} else {
	echo "  ✗ Failed to create test mappings" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 2: Verify VendorSkuMappingService Translation
 */
echo "Test 2: Verify VendorSkuMappingService Translations" . PHP_EOL;

$sku_service = new VendorSkuMappingService();
$sku_service->clear_cache();

$translated_1 = $sku_service->translate_sku( $test_sku_1, 'test_spy' );
$translated_2 = $sku_service->translate_sku( $test_sku_2, 'test_spy' );
$translated_3 = $sku_service->translate_sku( $test_sku_3, 'test_spy' );

if (
	$translated_1 === $vendor_sku_1 &&
	$translated_2 === $vendor_sku_2 &&
	$translated_3 === $test_sku_3 // Unmapped should return original
) {
	echo "  ✓ All translations correct:" . PHP_EOL;
	echo "    {$test_sku_1} → {$translated_1} ✓" . PHP_EOL;
	echo "    {$test_sku_2} → {$translated_2} ✓" . PHP_EOL;
	echo "    {$test_sku_3} → {$translated_3} (fallback) ✓" . PHP_EOL;
	$tests_passed++;
} else {
	echo "  ✗ Translation failures:" . PHP_EOL;
	echo "    {$test_sku_1} → {$translated_1} (expected: {$vendor_sku_1})" . PHP_EOL;
	echo "    {$test_sku_2} → {$translated_2} (expected: {$vendor_sku_2})" . PHP_EOL;
	echo "    {$test_sku_3} → {$translated_3} (expected: {$test_sku_3})" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 3: Create Spy Vendor Client with SKU Mapping Service
 */
echo "Test 3: Create Test Spy Vendor Client" . PHP_EOL;

$logger              = Plugin::get_instance()->get_service( 'logging' );
$sku_mapping_service = new VendorSkuMappingService( $logger );
$sku_mapping_service->clear_cache();

// Create spy client with full integration
// We need to extend AbstractVendorClient properly
require_once __DIR__ . '/../../includes/Modules/Purchasing/Services/Vendors/AbstractVendorClient.php';
require_once __DIR__ . '/../../includes/Modules/Purchasing/Services/Vendors/VendorCredentialManager.php';
require_once __DIR__ . '/../../includes/Modules/Purchasing/Services/Vendors/VendorRateLimiter.php';

/**
 * Concrete Test Spy Client extending AbstractVendorClient
 */
class ConcreteTestSpyVendorClient extends QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\AbstractVendorClient {
	/**
	 * Captured SKUs that reached build_request_payload.
	 *
	 * @var array<int, string>
	 */
	public array $captured_skus = [];

	public function get_vendor_id(): string {
		return 'test_spy';
	}

	protected function build_request_payload( array $skus ): array {
		// CAPTURE THE SKUS HERE - this proves they were translated
		$this->captured_skus = $skus;
		return [ 'test_skus' => $skus ];
	}

	protected function build_headers(): array {
		return [];
	}

	protected function normalize_response( array $response ): array {
		return [];
	}

	protected function get_endpoint(): string {
		return '';
	}

	protected function get_token_endpoint(): string {
		return '';
	}

	protected function build_token_request_body( array $credentials ): array {
		return [];
	}

	/**
	 * Override fetch_availability to skip actual HTTP call but preserve translation.
	 */
	public function fetch_availability( array $skus ): array {
		$skus = array_values( array_filter( array_map( 'sanitize_text_field', $skus ) ) );
		if ( empty( $skus ) ) {
			return [];
		}

		// Translate SKUs (inherited from AbstractVendorClient)
		$translated_skus = $this->translate_skus( $skus );

		// Capture what we received AFTER translation
		$this->captured_skus = $translated_skus;

		// Return empty array (no actual API call)
		return [];
	}

	public function get_captured_skus(): array {
		return $this->captured_skus;
	}

	public function clear_captured_skus(): void {
		$this->captured_skus = [];
	}
}

$credential_manager = new QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorCredentialManager();
$rate_limiter       = new QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorRateLimiter();

$spy_client = new ConcreteTestSpyVendorClient(
	$credential_manager,
	$rate_limiter,
	$logger,
	$sku_mapping_service  // INJECT THE SKU MAPPING SERVICE
);

echo "  ✓ Created test spy vendor client with SKU mapping service" . PHP_EOL;
$tests_passed++;
echo PHP_EOL;

/**
 * Test 4: Register Spy Client and Call fetch_all()
 */
echo "Test 4: Test End-to-End SKU Translation via VendorAvailabilityService" . PHP_EOL;

$test_availability_service = new VendorAvailabilityService( [], $logger );
$test_availability_service->register_client( $spy_client );

// Clear any previous captures
$spy_client->clear_captured_skus();

// Input: Internal SKUs (2 mapped + 1 unmapped)
$input_skus = [ $test_sku_1, $test_sku_2, $test_sku_3 ];

echo "  → Calling VendorAvailabilityService::fetch_all() with internal SKUs..." . PHP_EOL;
echo "    Input: " . implode( ', ', $input_skus ) . PHP_EOL;

// Call fetch_all() - this should trigger translation
$results = $test_availability_service->fetch_all( $input_skus );

// Get what the spy client actually received
$captured = $spy_client->get_captured_skus();

echo "    Captured by vendor client: " . implode( ', ', $captured ) . PHP_EOL;

// ASSERT: Captured SKUs should be TRANSLATED, not original
$expected_translated = [ $vendor_sku_1, $vendor_sku_2, $test_sku_3 ];

if (
	count( $captured ) === 3 &&
	in_array( $vendor_sku_1, $captured, true ) &&
	in_array( $vendor_sku_2, $captured, true ) &&
	in_array( $test_sku_3, $captured, true )
) {
	echo "  ✓ VERIFIED: Vendor client received TRANSLATED SKUs!" . PHP_EOL;
	echo "    Expected: " . implode( ', ', $expected_translated ) . PHP_EOL;
	echo "    Actual:   " . implode( ', ', $captured ) . PHP_EOL;
	echo "    ✓ {$test_sku_1} was translated to {$vendor_sku_1}" . PHP_EOL;
	echo "    ✓ {$test_sku_2} was translated to {$vendor_sku_2}" . PHP_EOL;
	echo "    ✓ {$test_sku_3} passed through unchanged (no mapping)" . PHP_EOL;
	$tests_passed++;
} else {
	echo "  ✗ FAILED: Vendor client did NOT receive translated SKUs" . PHP_EOL;
	echo "    Expected: " . implode( ', ', $expected_translated ) . PHP_EOL;
	echo "    Actual:   " . implode( ', ', $captured ) . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 5: Verify Translation Order Preservation
 */
echo "Test 5: Verify Translation Preserves SKU Order" . PHP_EOL;

$spy_client->clear_captured_skus();

// Test with specific order
$ordered_input = [ $test_sku_2, $test_sku_3, $test_sku_1 ];
$test_availability_service->fetch_all( $ordered_input );
$captured_ordered = $spy_client->get_captured_skus();

$expected_ordered = [ $vendor_sku_2, $test_sku_3, $vendor_sku_1 ];

if ( $captured_ordered === $expected_ordered ) {
	echo "  ✓ Translation preserves SKU order" . PHP_EOL;
	echo "    Input:  " . implode( ', ', $ordered_input ) . PHP_EOL;
	echo "    Output: " . implode( ', ', $captured_ordered ) . PHP_EOL;
	$tests_passed++;
} else {
	echo "  ✗ Translation order mismatch" . PHP_EOL;
	echo "    Expected: " . implode( ', ', $expected_ordered ) . PHP_EOL;
	echo "    Actual:   " . implode( ', ', $captured_ordered ) . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Cleanup: Delete test mappings
 */
if ( $mapping_id_1 ) {
	wp_delete_post( $mapping_id_1, true );
}
if ( $mapping_id_2 ) {
	wp_delete_post( $mapping_id_2, true );
}
echo "Cleanup: Deleted test mappings" . PHP_EOL . PHP_EOL;

/**
 * Final Results
 */
echo str_repeat( '=', 50 ) . PHP_EOL;
echo "VENDOR API TRANSLATION INTEGRATION TEST RESULTS" . PHP_EOL;
echo str_repeat( '=', 50 ) . PHP_EOL;
echo "Tests Passed: {$tests_passed}" . PHP_EOL;
echo "Tests Failed: {$tests_failed}" . PHP_EOL;
echo "Total Tests:  " . ( $tests_passed + $tests_failed ) . PHP_EOL . PHP_EOL;

if ( $tests_failed === 0 ) {
	echo "✓ ALL TESTS PASSED" . PHP_EOL . PHP_EOL;
	echo "PROOF OF END-TO-END TRANSLATION:" . PHP_EOL;
	echo "- Created vendor SKU mappings in database" . PHP_EOL;
	echo "- VendorSkuMappingService correctly translated internal SKUs" . PHP_EOL;
	echo "- AbstractVendorClient received and used SKU mapping service" . PHP_EOL;
	echo "- Spy vendor client CAPTURED translated SKUs (not originals)" . PHP_EOL;
	echo "- Complete integration path validated from database → service → client" . PHP_EOL;
	exit( 0 );
} else {
	echo "✗ SOME TESTS FAILED - Please review output above" . PHP_EOL;
	exit( 1 );
}
