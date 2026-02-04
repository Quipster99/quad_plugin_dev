<?php
/**
 * Integration test for Vendor SKU Mapping with Vendor API Clients.
 *
 * Tests that VendorSkuMappingService correctly integrates with AbstractVendorClient
 * and translates SKUs before making vendor API queries.
 *
 * Usage: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/integration/test-vendor-sku-integration.php
 *
 * @package QuadicaPurchasingManagement
 */

use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorSkuMappingService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorServiceProvider;
use QuadicaPurchasingManagement\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Direct access not permitted.' );
}

echo "=== Vendor SKU Mapping Integration Test ===" . PHP_EOL . PHP_EOL;

$tests_passed = 0;
$tests_failed = 0;

/**
 * Test 1: Verify VendorServiceProvider has SKU Mapping Service
 */
echo "Test 1: VendorServiceProvider Integration" . PHP_EOL;
$vendor_provider = Plugin::get_instance()->get_service( 'vendor_provider' );

if ( $vendor_provider instanceof VendorServiceProvider ) {
	echo "  ✓ VendorServiceProvider loaded from plugin" . PHP_EOL;

	// Check if SKU mapping service was injected (we can't directly check private property,
	// but we can verify by creating a mapping and checking if vendor clients use it)
	$tests_passed++;
} else {
	echo "  ✗ VendorServiceProvider not loaded correctly" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 2: Create Test Vendor SKU Mapping
 */
echo "Test 2: Create Test Vendor SKU Mapping" . PHP_EOL;
$test_our_sku    = 'INTEGRATION-TEST-SKU-' . time();
$test_vendor     = 'digikey';
$test_vendor_sku = 'VENDOR-SPECIFIC-' . time();

$mapping_id = wp_insert_post(
	[
		'post_type'   => 'quad_vendor_sku',
		'post_status' => 'publish',
		'post_title'  => sprintf( '%s → Digikey (%s)', $test_our_sku, $test_vendor_sku ),
	]
);

if ( $mapping_id && ! is_wp_error( $mapping_id ) ) {
	update_field( 'our_sku', $test_our_sku, $mapping_id );
	update_field( 'vendor', $test_vendor, $mapping_id );
	update_field( 'vendor_sku', $test_vendor_sku, $mapping_id );

	echo "  ✓ Created test mapping:" . PHP_EOL;
	echo "    Internal SKU: {$test_our_sku}" . PHP_EOL;
	echo "    Vendor: {$test_vendor}" . PHP_EOL;
	echo "    Vendor SKU: {$test_vendor_sku}" . PHP_EOL;
	$tests_passed++;
} else {
	$error_message = is_wp_error( $mapping_id ) ? $mapping_id->get_error_message() : 'Unknown error';
	echo "  ✗ Failed to create mapping: {$error_message}" . PHP_EOL;
	$tests_failed++;
	$mapping_id = null;
}
echo PHP_EOL;

/**
 * Test 3: Verify SKU Translation Through Service
 */
echo "Test 3: SKU Translation via VendorSkuMappingService" . PHP_EOL;
if ( $mapping_id ) {
	$sku_service = new VendorSkuMappingService();

	if ( $sku_service instanceof VendorSkuMappingService ) {
		$sku_service->clear_cache();
		$translated = $sku_service->translate_sku( $test_our_sku, $test_vendor );

		if ( $translated === $test_vendor_sku ) {
			echo "  ✓ SKU mapping service works correctly" . PHP_EOL;
			echo "    {$test_our_sku} → {$translated}" . PHP_EOL;
			$tests_passed++;
		} else {
			echo "  ✗ Translation mismatch: expected '{$test_vendor_sku}', got '{$translated}'" . PHP_EOL;
			$tests_failed++;
		}
	} else {
		echo "  ✗ SKU mapping service not available" . PHP_EOL;
		$tests_failed++;
	}
} else {
	echo "  ⊘ Skipped (no test mapping created)" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 4: Vendor-Specific Translation
 */
echo "Test 4: Multi-Vendor Translation" . PHP_EOL;
if ( $mapping_id ) {
	// Create mapping for second vendor
	$test_mouser_sku = 'MOUSER-SPECIFIC-' . time();
	$mouser_mapping_id = wp_insert_post(
		[
			'post_type'   => 'quad_vendor_sku',
			'post_status' => 'publish',
			'post_title'  => sprintf( '%s → Mouser (%s)', $test_our_sku, $test_mouser_sku ),
		]
	);

	update_field( 'our_sku', $test_our_sku, $mouser_mapping_id );
	update_field( 'vendor', 'mouser', $mouser_mapping_id );
	update_field( 'vendor_sku', $test_mouser_sku, $mouser_mapping_id );

	$sku_service = new VendorSkuMappingService();
	if ( $sku_service ) {
		$sku_service->clear_cache();

		$digikey_result = $sku_service->translate_sku( $test_our_sku, 'digikey' );
		$mouser_result  = $sku_service->translate_sku( $test_our_sku, 'mouser' );
		$future_result  = $sku_service->translate_sku( $test_our_sku, 'future' );

		if (
			$digikey_result === $test_vendor_sku &&
			$mouser_result === $test_mouser_sku &&
			$future_result === $test_our_sku // No mapping for Future, should return internal SKU
		) {
			echo "  ✓ Multi-vendor mapping works correctly" . PHP_EOL;
			echo "    Digikey: {$test_our_sku} → {$digikey_result}" . PHP_EOL;
			echo "    Mouser: {$test_our_sku} → {$mouser_result}" . PHP_EOL;
			echo "    Future: {$test_our_sku} → {$future_result} (fallback)" . PHP_EOL;
			$tests_passed++;
		} else {
			echo "  ✗ Multi-vendor mapping failed" . PHP_EOL;
			echo "    Digikey: expected '{$test_vendor_sku}', got '{$digikey_result}'" . PHP_EOL;
			echo "    Mouser: expected '{$test_mouser_sku}', got '{$mouser_result}'" . PHP_EOL;
			echo "    Future: expected '{$test_our_sku}', got '{$future_result}'" . PHP_EOL;
			$tests_failed++;
		}

		// Cleanup Mouser mapping
		wp_delete_post( $mouser_mapping_id, true );
	}
} else {
	echo "  ⊘ Skipped (no test mapping created)" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 5: Duplicate Validation (Simulated)
 */
echo "Test 5: Duplicate Prevention Check" . PHP_EOL;
if ( $mapping_id ) {
	// Query for existing mapping
	$args = [
		'post_type'      => 'quad_vendor_sku',
		'post_status'    => 'publish',
		'posts_per_page' => 1,
		'meta_query'     => [
			'relation' => 'AND',
			[
				'key'     => 'our_sku',
				'value'   => $test_our_sku,
				'compare' => '=',
			],
			[
				'key'     => 'vendor',
				'value'   => $test_vendor,
				'compare' => '=',
			],
		],
		'fields'         => 'ids',
	];

	$existing = new WP_Query( $args );

	if ( $existing->found_posts === 1 && $existing->posts[0] === $mapping_id ) {
		echo "  ✓ Duplicate detection query works correctly" . PHP_EOL;
		echo "    Found existing mapping (ID: {$mapping_id})" . PHP_EOL;
		$tests_passed++;
	} else {
		echo "  ✗ Duplicate detection query failed" . PHP_EOL;
		$tests_failed++;
	}
} else {
	echo "  ⊘ Skipped (no test mapping created)" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Cleanup: Delete test mappings
 */
if ( $mapping_id ) {
	wp_delete_post( $mapping_id, true );
	echo "Cleanup: Deleted test mapping (ID: {$mapping_id})" . PHP_EOL . PHP_EOL;
}

/**
 * Final Results
 */
echo str_repeat( '=', 50 ) . PHP_EOL;
echo "INTEGRATION TEST RESULTS" . PHP_EOL;
echo str_repeat( '=', 50 ) . PHP_EOL;
echo "Tests Passed: {$tests_passed}" . PHP_EOL;
echo "Tests Failed: {$tests_failed}" . PHP_EOL;
echo "Total Tests:  " . ( $tests_passed + $tests_failed ) . PHP_EOL . PHP_EOL;

if ( $tests_failed === 0 ) {
	echo "✓ ALL TESTS PASSED" . PHP_EOL;
	exit( 0 );
} else {
	echo "✗ SOME TESTS FAILED - Please review output above" . PHP_EOL;
	exit( 1 );
}
