<?php
/**
 * Smoke test for Vendor SKU Mapping functionality.
 *
 * Tests basic vendor SKU mapping registration, lookup, and translation.
 *
 * Usage: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-vendor-sku-mapping.php
 *
 * @package QuadicaPurchasingManagement
 */

use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorSkuMappingService;

if ( ! defined( 'ABSPATH' ) ) {
	die( 'Direct access not permitted.' );
}

echo "=== Vendor SKU Mapping - Smoke Test ===" . PHP_EOL . PHP_EOL;

$tests_passed = 0;
$tests_failed = 0;

/**
 * Test 1: CPT Registration
 */
echo "Test 1: quad_vendor_sku CPT Registration" . PHP_EOL;
if ( post_type_exists( 'quad_vendor_sku' ) ) {
	echo "  ✓ CPT 'quad_vendor_sku' registered" . PHP_EOL;
	$tests_passed++;
} else {
	echo "  ✗ CPT 'quad_vendor_sku' NOT registered" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 2: ACF Field Group
 */
echo "Test 2: ACF Field Group Registration" . PHP_EOL;
if ( function_exists( 'acf_get_field_group' ) ) {
	$field_group = acf_get_field_group( 'group_vendor_sku_mapping' );
	if ( $field_group ) {
		echo "  ✓ ACF field group 'group_vendor_sku_mapping' registered" . PHP_EOL;

		// Check for required fields
		$fields        = acf_get_fields( 'group_vendor_sku_mapping' );
		$required_keys = [ 'our_sku', 'vendor', 'vendor_sku' ];
		$field_names   = array_column( $fields, 'name' );

		$missing_fields = array_diff( $required_keys, $field_names );

		if ( empty( $missing_fields ) ) {
			echo "  ✓ All required fields present (our_sku, vendor, vendor_sku)" . PHP_EOL;
			$tests_passed++;
		} else {
			echo "  ✗ Missing fields: " . implode( ', ', $missing_fields ) . PHP_EOL;
			$tests_failed++;
		}
	} else {
		echo "  ✗ ACF field group 'group_vendor_sku_mapping' NOT registered" . PHP_EOL;
		$tests_failed++;
	}
} else {
	echo "  ✗ ACF functions not available" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 3: VendorSkuMappingService instantiation
 */
echo "Test 3: VendorSkuMappingService Class" . PHP_EOL;
try {
	$mapping_service = new VendorSkuMappingService();
	echo "  ✓ VendorSkuMappingService instantiated successfully" . PHP_EOL;
	$tests_passed++;
} catch ( Exception $e ) {
	echo "  ✗ Failed to instantiate VendorSkuMappingService: " . $e->getMessage() . PHP_EOL;
	$tests_failed++;
	$mapping_service = null;
}
echo PHP_EOL;

/**
 * Test 4: SKU Translation (No Mapping - Fallback)
 */
echo "Test 4: SKU Translation Fallback (No Mapping)" . PHP_EOL;
if ( $mapping_service ) {
	$internal_sku = 'TEST-SKU-NOMAPPING-' . time();
	$vendor_sku   = $mapping_service->translate_sku( $internal_sku, 'digikey' );

	if ( $vendor_sku === $internal_sku ) {
		echo "  ✓ Fallback works: returns internal SKU when no mapping exists" . PHP_EOL;
		$tests_passed++;
	} else {
		echo "  ✗ Fallback failed: expected '{$internal_sku}', got '{$vendor_sku}'" . PHP_EOL;
		$tests_failed++;
	}
} else {
	echo "  ⊘ Skipped (VendorSkuMappingService not available)" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 5: Create Vendor SKU Mapping
 */
echo "Test 5: Create Vendor SKU Mapping" . PHP_EOL;
$test_our_sku    = 'TEST-LED-5050-' . time();
$test_vendor     = 'digikey';
$test_vendor_sku = 'TEST-LED-5050-RGB-ND-' . time();

$mapping_id = wp_insert_post(
	[
		'post_type'   => 'quad_vendor_sku',
		'post_status' => 'publish',
		'post_title'  => sprintf( '%s → %s (%s)', $test_our_sku, ucfirst( $test_vendor ), $test_vendor_sku ),
	]
);

if ( $mapping_id && ! is_wp_error( $mapping_id ) ) {
	// Set ACF fields
	update_field( 'our_sku', $test_our_sku, $mapping_id );
	update_field( 'vendor', $test_vendor, $mapping_id );
	update_field( 'vendor_sku', $test_vendor_sku, $mapping_id );

	echo "  ✓ Created test mapping (ID: {$mapping_id})" . PHP_EOL;
	echo "    {$test_our_sku} → {$test_vendor} ({$test_vendor_sku})" . PHP_EOL;
	$tests_passed++;
} else {
	$error_message = is_wp_error( $mapping_id ) ? $mapping_id->get_error_message() : 'Unknown error';
	echo "  ✗ Failed to create mapping: {$error_message}" . PHP_EOL;
	$tests_failed++;
	$mapping_id = null;
}
echo PHP_EOL;

/**
 * Test 6: SKU Translation (With Mapping)
 */
echo "Test 6: SKU Translation (With Mapping)" . PHP_EOL;
if ( $mapping_service && $mapping_id ) {
	// Clear cache to force fresh lookup
	$mapping_service->clear_cache();

	$translated = $mapping_service->translate_sku( $test_our_sku, $test_vendor );

	if ( $translated === $test_vendor_sku ) {
		echo "  ✓ Translation works: '{$test_our_sku}' → '{$translated}'" . PHP_EOL;
		$tests_passed++;
	} else {
		echo "  ✗ Translation failed: expected '{$test_vendor_sku}', got '{$translated}'" . PHP_EOL;
		$tests_failed++;
	}
} else {
	echo "  ⊘ Skipped (mapping or service not available)" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 7: Bulk SKU Translation
 */
echo "Test 7: Bulk SKU Translation" . PHP_EOL;
if ( $mapping_service && $mapping_id ) {
	$mapping_service->clear_cache();

	$skus       = [ $test_our_sku, 'UNMAPPED-SKU-123' ];
	$translated = $mapping_service->translate_skus( $skus, $test_vendor );

	if (
		count( $translated ) === 2 &&
		$translated[0] === $test_vendor_sku &&
		$translated[1] === 'UNMAPPED-SKU-123'
	) {
		echo "  ✓ Bulk translation works correctly" . PHP_EOL;
		echo "    Mapped: {$skus[0]} → {$translated[0]}" . PHP_EOL;
		echo "    Unmapped: {$skus[1]} → {$translated[1]}" . PHP_EOL;
		$tests_passed++;
	} else {
		echo "  ✗ Bulk translation failed" . PHP_EOL;
		echo "    Expected: [{$test_vendor_sku}, UNMAPPED-SKU-123]" . PHP_EOL;
		echo "    Got: [" . implode( ', ', $translated ) . ']' . PHP_EOL;
		$tests_failed++;
	}
} else {
	echo "  ⊘ Skipped (mapping or service not available)" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Test 8: has_mapping() Method
 */
echo "Test 8: has_mapping() Method" . PHP_EOL;
if ( $mapping_service && $mapping_id ) {
	$has_mapping    = $mapping_service->has_mapping( $test_our_sku, $test_vendor );
	$has_no_mapping = $mapping_service->has_mapping( 'NONEXISTENT-SKU', $test_vendor );

	if ( $has_mapping && ! $has_no_mapping ) {
		echo "  ✓ has_mapping() works correctly" . PHP_EOL;
		echo "    Existing mapping: true" . PHP_EOL;
		echo "    Non-existent mapping: false" . PHP_EOL;
		$tests_passed++;
	} else {
		echo "  ✗ has_mapping() failed" . PHP_EOL;
		echo "    Existing mapping: " . ( $has_mapping ? 'true' : 'false' ) . PHP_EOL;
		echo "    Non-existent mapping: " . ( $has_no_mapping ? 'true' : 'false' ) . PHP_EOL;
		$tests_failed++;
	}
} else {
	echo "  ⊘ Skipped (mapping or service not available)" . PHP_EOL;
	$tests_failed++;
}
echo PHP_EOL;

/**
 * Cleanup: Delete test mapping
 */
if ( $mapping_id ) {
	wp_delete_post( $mapping_id, true );
	echo "Cleanup: Deleted test mapping (ID: {$mapping_id})" . PHP_EOL . PHP_EOL;
}

/**
 * Final Results
 */
echo str_repeat( '=', 50 ) . PHP_EOL;
echo "SMOKE TEST RESULTS" . PHP_EOL;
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
