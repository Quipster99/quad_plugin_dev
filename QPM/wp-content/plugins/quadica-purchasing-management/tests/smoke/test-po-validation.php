<?php
/**
 * Smoke Test: Purchase Order Validation Rules
 *
 * Tests Phase 13 validation rules:
 * - Cannot reduce order_qty below qty_received
 * - Cannot increase order_qty on fully received POs
 * - Cannot add duplicate SKUs
 * - Auto-delete PO when all items removed
 *
 * Usage:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-po-validation.php
 *
 * @package QuadicaPurchasingManagement
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	die( 'This script can only be run via WP-CLI.' );
}

// Color output helpers
function test_pass( $message ) {
	WP_CLI::success( $message );
}

function test_fail( $message ) {
	WP_CLI::error( $message, false );
}

function test_info( $message ) {
	WP_CLI::log( WP_CLI::colorize( "%C{$message}%n" ) );
}

function test_section( $message ) {
	WP_CLI::log( '' );
	WP_CLI::log( WP_CLI::colorize( "%B=== {$message} ===%n" ) );
}

// Test counter
$test_count  = 0;
$pass_count  = 0;
$fail_count  = 0;

/**
 * Run a test and track results.
 */
function run_test( $name, $callback ) {
	global $test_count, $pass_count, $fail_count;
	$test_count++;

	test_info( "Test #{$test_count}: {$name}" );

	try {
		$result = $callback();
		if ( $result === true ) {
			$pass_count++;
			test_pass( "PASS - {$name}" );
			return true;
		} else {
			$fail_count++;
			test_fail( "FAIL - {$name}: " . ( is_string( $result ) ? $result : 'Assertion failed' ) );
			return false;
		}
	} catch ( Exception $e ) {
		$fail_count++;
		test_fail( "FAIL - {$name}: " . $e->getMessage() );
		return false;
	}
}

/**
 * Create test purchase order with ACF fields.
 */
function create_test_po( $skus ) {
	$po_id = wp_insert_post(
		[
			'post_type'   => 'quad_purchase_order',
			'post_title'  => 'Test PO ' . time(),
			'post_status' => 'publish',
		]
	);

	if ( ! $po_id || is_wp_error( $po_id ) ) {
		throw new Exception( 'Failed to create test PO' );
	}

	// Set ACF fields
	if ( function_exists( 'update_field' ) ) {
		update_field( 'skus', $skus, $po_id );
	}

	return $po_id;
}

/**
 * Delete test PO.
 */
function delete_test_po( $po_id ) {
	wp_delete_post( $po_id, true );
}

/**
 * Get validation service instance.
 */
function get_validation_service() {
	// Directly instantiate the service for testing
	return new \QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderValidationService( null );
}

// ============================================================================
// TEST SUITE START
// ============================================================================

test_section( 'Purchase Order Validation Service Tests' );

// Test 1: Validation service exists and is registered
run_test( 'Validation service exists', function() {
	$service = get_validation_service();
	return $service instanceof \QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderValidationService;
} );

// Test 2: Can create PO with valid data
run_test( 'Create PO with valid SKUs', function() {
	$skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 100,
			'qty_received' => 0,
		],
		[
			'sku'          => 'TEST-SKU-002',
			'order_qty'    => 50,
			'qty_received' => 0,
		],
	];

	$po_id = create_test_po( $skus );
	$post  = get_post( $po_id );
	$valid = $post && $post->post_type === 'quad_purchase_order';

	delete_test_po( $po_id );

	return $valid;
} );

// Test 3: Duplicate SKU validation (server-side logic test)
run_test( 'Duplicate SKU detection logic', function() {
	$service = get_validation_service();

	// Use reflection to access private method
	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_duplicate_skus' );
	$method->setAccessible( true );

	// Simulate duplicate SKUs in submitted data
	$property = $reflection->getProperty( 'errors' );
	$property->setAccessible( true );

	// Test with duplicate SKUs
	$_POST['acf']['field_po_details_skus'] = [
		0 => [
			'field_po_details_sku'       => 'TEST-DUP',
			'field_po_details_order_qty' => 10,
		],
		1 => [
			'field_po_details_sku'       => 'TEST-DUP', // Duplicate
			'field_po_details_order_qty' => 20,
		],
	];

	// Get submitted SKU data
	$get_method = $reflection->getMethod( 'get_submitted_sku_data' );
	$get_method->setAccessible( true );
	$submitted = $get_method->invoke( $service );

	// Clear errors
	$property->setValue( $service, [] );

	// Run validation
	$method->invoke( $service, $submitted );

	// Get errors
	$errors = $property->getValue( $service );

	// Clean up
	unset( $_POST['acf'] );

	// Should have 1 error for duplicate SKU
	return count( $errors ) === 1;
} );

// Test 4: Quantity reduction validation logic
run_test( 'Quantity reduction below received fails', function() {
	$service = get_validation_service();

	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_quantity_reduction' );
	$method->setAccessible( true );

	$property = $reflection->getProperty( 'errors' );
	$property->setAccessible( true );

	// Simulate reducing order qty below qty_received
	$submitted_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 30, // Reducing from 100 to 30
			'qty_received' => 0,
		],
	];

	$existing_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 100,
			'qty_received' => 50, // Already received 50
		],
	];

	// Clear errors
	$property->setValue( $service, [] );

	// Run validation
	$method->invoke( $service, $submitted_skus, $existing_skus );

	// Get errors
	$errors = $property->getValue( $service );

	// Should have 1 error because trying to reduce to 30 when 50 already received
	return count( $errors ) === 1;
} );

// Test 5: Quantity reduction validation - valid case
run_test( 'Quantity reduction above received succeeds', function() {
	$service = get_validation_service();

	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_quantity_reduction' );
	$method->setAccessible( true );

	$property = $reflection->getProperty( 'errors' );
	$property->setAccessible( true );

	// Simulate reducing order qty but still above qty_received
	$submitted_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 80, // Reducing from 100 to 80
			'qty_received' => 0,
		],
	];

	$existing_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 100,
			'qty_received' => 50, // Already received 50
		],
	];

	// Clear errors
	$property->setValue( $service, [] );

	// Run validation
	$method->invoke( $service, $submitted_skus, $existing_skus );

	// Get errors
	$errors = $property->getValue( $service );

	// Should have no errors because reducing to 80 which is above 50 received
	return count( $errors ) === 0;
} );

// Test 6: Fully received PO detection
run_test( 'Fully received PO detection', function() {
	$service = get_validation_service();

	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'is_purchase_order_fully_received' );
	$method->setAccessible( true );

	// Fully received case
	$fully_received_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 100,
			'qty_received' => 100,
		],
		[
			'sku'          => 'TEST-SKU-002',
			'order_qty'    => 50,
			'qty_received' => 50,
		],
	];

	$result1 = $method->invoke( $service, $fully_received_skus );

	// Partially received case
	$partially_received_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 100,
			'qty_received' => 50,
		],
	];

	$result2 = $method->invoke( $service, $partially_received_skus );

	return $result1 === true && $result2 === false;
} );

// Test 7: Cannot increase quantity on fully received PO
run_test( 'Cannot increase qty on fully received PO', function() {
	$service = get_validation_service();

	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_quantity_increase_on_received' );
	$method->setAccessible( true );

	$property = $reflection->getProperty( 'errors' );
	$property->setAccessible( true );

	// Simulate increasing qty on fully received PO
	$submitted_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 150, // Increasing from 100 to 150
			'qty_received' => 0,
		],
	];

	$existing_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 100,
			'qty_received' => 100, // Fully received
		],
	];

	// Clear errors
	$property->setValue( $service, [] );

	// Run validation (pass post_id as 0 for test)
	$method->invoke( $service, $submitted_skus, $existing_skus, 0 );

	// Get errors
	$errors = $property->getValue( $service );

	// Should have 1 error because trying to increase qty on fully received PO
	return count( $errors ) === 1;
} );

// Test 8: Can increase quantity on partially received PO
run_test( 'Can increase qty on partially received PO', function() {
	$service = get_validation_service();

	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_quantity_increase_on_received' );
	$method->setAccessible( true );

	$property = $reflection->getProperty( 'errors' );
	$property->setAccessible( true );

	// Simulate increasing qty on partially received PO
	$submitted_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 150, // Increasing from 100 to 150
			'qty_received' => 0,
		],
	];

	$existing_skus = [
		[
			'sku'          => 'TEST-SKU-001',
			'order_qty'    => 100,
			'qty_received' => 50, // Partially received (not fully)
		],
	];

	// Clear errors
	$property->setValue( $service, [] );

	// Run validation
	$method->invoke( $service, $submitted_skus, $existing_skus, 0 );

	// Get errors
	$errors = $property->getValue( $service );

	// Should have no errors because PO is not fully received
	return count( $errors ) === 0;
} );

// ============================================================================
// TEST RESULTS SUMMARY
// ============================================================================

test_section( 'Test Results Summary' );

$total = $test_count;
WP_CLI::log( "Total tests run: {$total}" );
WP_CLI::log( WP_CLI::colorize( "%GTests passed: {$pass_count}%n" ) );
if ( $fail_count > 0 ) {
	WP_CLI::log( WP_CLI::colorize( "%RTests failed: {$fail_count}%n" ) );
} else {
	WP_CLI::log( WP_CLI::colorize( "%GTests failed: 0%n" ) );
}

if ( $fail_count === 0 ) {
	WP_CLI::success( 'All tests passed!' );
	exit( 0 );
} else {
	WP_CLI::error( "Some tests failed. Please review the output above.", false );
	exit( 1 );
}
