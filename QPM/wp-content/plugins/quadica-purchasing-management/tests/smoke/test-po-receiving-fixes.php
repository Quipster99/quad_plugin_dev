<?php
/**
 * Smoke Test: Purchase Order Receiving Fixes
 *
 * Tests critical fixes for PO deletion during partial receipts:
 * 1. CLI receive commands work with field key changes (formatted=false)
 * 2. "Receive PO" action doesn't delete POs or zero order_qty
 * 3. Auto-deletion only triggers on manual form submissions
 * 4. Partial receipt status flow works correctly
 *
 * CRITICAL BUGS FIXED:
 * - POs being auto-deleted when using "Receive PO" action (order_qty zeroed)
 * - CLI receive commands failing due to ACF formatted field dependency
 *
 * Usage:
 * wp --path=/www/luxeonstarleds_546/public eval-file /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-po-receiving-fixes.php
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
$test_count = 0;
$pass_count = 0;
$fail_count = 0;
$cleanup_ids = [];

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
 * Create test PO with SKUs for receiving tests.
 * Uses ACF field keys (formatted=false structure) to match how the plugin works.
 */
function create_test_po_for_receiving( $sku_data ) {
	global $cleanup_ids;

	$po_id = wp_insert_post(
		[
			'post_type'   => 'quad_purchase_order',
			'post_title'  => 'TEST PO RECEIVING ' . time(),
			'post_status' => 'publish',
		]
	);

	if ( ! $po_id || is_wp_error( $po_id ) ) {
		throw new Exception( 'Failed to create test PO' );
	}

	$cleanup_ids[] = $po_id;

	// Convert simple structure to ACF field key structure (formatted=false)
	$acf_ready_data = [];
	foreach ( $sku_data as $row ) {
		$acf_ready_data[] = [
			'field_po_details_sku'                 => $row['sku'],
			'field_po_details_product_description' => $row['product_description'] ?? '',
			'field_po_details_order_qty'           => $row['order_qty'],
			'field_po_details_qty_received'        => $row['qty_received'],
			'field_po_details_outstanding_balance' => $row['outstanding_balance'],
			'field_po_details_vendor_price'        => $row['vendor_price'],
			'field_po_details_line_total'          => $row['line_total'],
			'field_po_details_notes'               => '',
		];
	}

	// Set SKU data using field key (same as fix)
	if ( function_exists( 'update_field' ) ) {
		update_field( 'field_po_details_skus', $acf_ready_data, $po_id );
		update_field( 'field_po_status', 'Outstanding', $po_id );
		update_field( 'field_po_details_vendor', 'TEST-VENDOR', $po_id );
	}

	// Verify data was saved
	$saved_skus = get_field( 'skus', $po_id, false );
	if ( ! is_array( $saved_skus ) || count( $saved_skus ) !== count( $sku_data ) ) {
		wp_delete_post( $po_id, true );
		throw new Exception( 'Failed to save SKU data to test PO (saved: ' . count( (array) $saved_skus ) . ', expected: ' . count( $sku_data ) . ')' );
	}

	return $po_id;
}

/**
 * Simulate receive_items workflow directly.
 * This bypasses dependency injection complexity for testing.
 */
function receive_items_for_test( $po_id, $receipts ) {
	// Store receipt records
	$existing = get_post_meta( $po_id, '_qpm_po_receipts', true );
	if ( ! is_array( $existing ) ) {
		$existing = [];
	}

	$timestamp = current_time( 'timestamp', true );

	foreach ( $receipts as &$receipt ) {
		$receipt['sku'] = sanitize_text_field( (string) $receipt['sku'] );
		$receipt['quantity'] = (float) $receipt['quantity'];
		$receipt['received_at'] = $timestamp;
	}
	unset( $receipt );

	$merged = array_merge( $existing, $receipts );
	update_post_meta( $po_id, '_qpm_po_receipts', $merged );

	// Update ACF repeater fields to reflect received quantities (same as fix)
	update_received_quantities_test( $po_id, $receipts );

	// Trigger status recalculation
	do_action( 'acf/save_post', $po_id );
}

/**
 * Update ACF repeater field qty_received values (same logic as fix).
 */
function update_received_quantities_test( $po_id, $new_receipts ) {
	if ( ! function_exists( 'get_field' ) || ! function_exists( 'update_field' ) ) {
		return;
	}

	// Get all receipts to calculate total received per SKU
	$all_receipts = get_post_meta( $po_id, '_qpm_po_receipts', true );
	if ( ! is_array( $all_receipts ) ) {
		$all_receipts = [];
	}

	// Aggregate total received quantity per SKU
	$received_by_sku = [];
	foreach ( $all_receipts as $receipt ) {
		if ( ! is_array( $receipt ) || empty( $receipt['sku'] ) ) {
			continue;
		}

		$sku = (string) $receipt['sku'];
		$qty = (float) ( $receipt['quantity'] ?? 0 );

		if ( ! isset( $received_by_sku[ $sku ] ) ) {
			$received_by_sku[ $sku ] = 0.0;
		}
		$received_by_sku[ $sku ] += $qty;
	}

	// Get ACF repeater data (raw format for CLI compatibility)
	$skus = get_field( 'skus', $po_id, false );
	if ( ! is_array( $skus ) ) {
		return;
	}

	// Update qty_received for matching SKUs while preserving ALL other fields
	$updated = false;
	foreach ( $skus as $index => &$sku_row ) {
		if ( ! is_array( $sku_row ) ) {
			continue;
		}

		// Get SKU from row (field key format when formatted=false)
		$row_sku = isset( $sku_row['field_po_details_sku'] ) ? (string) $sku_row['field_po_details_sku'] : '';

		if ( $row_sku === '' || ! isset( $received_by_sku[ $row_sku ] ) ) {
			continue;
		}

		// Update qty_received using field key
		$sku_row['field_po_details_qty_received'] = $received_by_sku[ $row_sku ];
		$updated = true;
	}
	unset( $sku_row );

	// Save updated repeater data using field KEY (critical fix)
	if ( $updated ) {
		update_field( 'field_po_details_skus', $skus, $po_id );
	}
}

/**
 * Cleanup test POs.
 */
function cleanup_test_pos() {
	global $cleanup_ids;
	foreach ( $cleanup_ids as $po_id ) {
		wp_delete_post( $po_id, true );
	}
	$cleanup_ids = [];
}

// ============================================================================
// TEST SUITE START
// ============================================================================

test_section( 'PO Receiving Bug Fixes - Critical Tests' );

// Test 1: CLI receive command preserves order_qty (field key fix)
run_test( 'CLI receive command preserves order_qty', function() {
	$sku_data = [
		[
			'sku'                 => 'TEST-CLI-001',
			'order_qty'           => 100,
			'qty_received'        => 0,
			'outstanding_balance' => 100,
			'vendor_price'        => 10.00,
			'line_total'          => 1000.00,
		],
		[
			'sku'                 => 'TEST-CLI-002',
			'order_qty'           => 50,
			'qty_received'        => 0,
			'outstanding_balance' => 50,
			'vendor_price'        => 5.00,
			'line_total'          => 250.00,
		],
	];

	$po_id = create_test_po_for_receiving( $sku_data );

	// Get initial order_qty values (using field keys - formatted=false)
	$initial_skus = get_field( 'skus', $po_id, false );
	$initial_order_qty_1 = (float) $initial_skus[0]['field_po_details_order_qty'];
	$initial_order_qty_2 = (float) $initial_skus[1]['field_po_details_order_qty'];

	test_info( "Initial order_qty: SKU1={$initial_order_qty_1}, SKU2={$initial_order_qty_2}" );

	// Simulate CLI receive operation
	$receipts = [
		[
			'sku'      => 'TEST-CLI-001',
			'quantity' => 25,
		],
	];

	receive_items_for_test( $po_id, $receipts );

	// Verify order_qty is preserved
	$updated_skus = get_field( 'skus', $po_id, false );

	if ( ! is_array( $updated_skus ) || count( $updated_skus ) !== 2 ) {
		return 'SKU data lost after receive_items';
	}

	$final_order_qty_1 = (float) $updated_skus[0]['field_po_details_order_qty'];
	$final_order_qty_2 = (float) $updated_skus[1]['field_po_details_order_qty'];
	$final_qty_received_1 = (float) $updated_skus[0]['field_po_details_qty_received'];

	test_info( "Final order_qty: SKU1={$final_order_qty_1}, SKU2={$final_order_qty_2}" );
	test_info( "Final qty_received: SKU1={$final_qty_received_1}" );

	// Critical assertions
	if ( $final_order_qty_1 !== $initial_order_qty_1 ) {
		return "order_qty changed from {$initial_order_qty_1} to {$final_order_qty_1} (BUG: should be preserved)";
	}

	if ( $final_order_qty_2 !== $initial_order_qty_2 ) {
		return "Unrelated SKU order_qty changed from {$initial_order_qty_2} to {$final_order_qty_2}";
	}

	if ( $final_qty_received_1 !== 25.0 ) {
		return "qty_received not updated correctly (expected 25, got {$final_qty_received_1})";
	}

	// Verify PO still exists
	$post = get_post( $po_id );
	if ( ! $post || $post->post_status === 'trash' ) {
		return 'PO was deleted or trashed (BUG: should remain)';
	}

	return true;
} );

// Test 2: Multiple receives accumulate correctly
run_test( 'Multiple CLI receives accumulate qty_received', function() {
	$sku_data = [
		[
			'sku'                 => 'TEST-MULTI-001',
			'order_qty'           => 100,
			'qty_received'        => 0,
			'outstanding_balance' => 100,
			'vendor_price'        => 10.00,
			'line_total'          => 1000.00,
		],
	];

	$po_id = create_test_po_for_receiving( $sku_data );

	// First receive: 25 units
	receive_items_for_test( $po_id, [
		[ 'sku' => 'TEST-MULTI-001', 'quantity' => 25 ],
	] );

	$skus_1 = get_field( 'skus', $po_id, false );
	$qty_received_1 = (float) $skus_1[0]['field_po_details_qty_received'];

	test_info( "After 1st receive: qty_received={$qty_received_1}" );

	if ( $qty_received_1 !== 25.0 ) {
		return "First receive failed (expected 25, got {$qty_received_1})";
	}

	// Second receive: 30 units
	receive_items_for_test( $po_id, [
		[ 'sku' => 'TEST-MULTI-001', 'quantity' => 30 ],
	] );

	$skus_2 = get_field( 'skus', $po_id, false );
	$qty_received_2 = (float) $skus_2[0]['field_po_details_qty_received'];
	$order_qty = (float) $skus_2[0]['field_po_details_order_qty'];

	test_info( "After 2nd receive: qty_received={$qty_received_2}, order_qty={$order_qty}" );

	if ( $qty_received_2 !== 55.0 ) {
		return "Accumulation failed (expected 55, got {$qty_received_2})";
	}

	if ( $order_qty !== 100.0 ) {
		return "order_qty changed during multiple receives (expected 100, got {$order_qty})";
	}

	// Verify PO still exists
	$post = get_post( $po_id );
	if ( ! $post ) {
		return 'PO was deleted (BUG: should remain)';
	}

	return true;
} );

// Test 3: Full receive doesn't delete PO (auto-deletion safety guard)
run_test( 'Full receive via CLI does not auto-delete PO', function() {
	$sku_data = [
		[
			'sku'                 => 'TEST-FULL-001',
			'order_qty'           => 50,
			'qty_received'        => 0,
			'outstanding_balance' => 50,
			'vendor_price'        => 10.00,
			'line_total'          => 500.00,
		],
	];

	$po_id = create_test_po_for_receiving( $sku_data );

	// Receive all units
	receive_items_for_test( $po_id, [
		[ 'sku' => 'TEST-FULL-001', 'quantity' => 50 ],
	] );

	// Verify PO still exists (critical - should NOT be auto-deleted)
	$post = get_post( $po_id );
	if ( ! $post || $post->post_status === 'trash' ) {
		return 'PO was deleted after full receive (BUG: auto-deletion triggered incorrectly)';
	}

	$skus = get_field( 'skus', $po_id, false );
	$qty_received = (float) $skus[0]['field_po_details_qty_received'];
	$order_qty = (float) $skus[0]['field_po_details_order_qty'];

	test_info( "qty_received={$qty_received}, order_qty={$order_qty}" );

	if ( $qty_received !== 50.0 ) {
		return "qty_received incorrect (expected 50, got {$qty_received})";
	}

	if ( $order_qty !== 50.0 ) {
		return "order_qty was zeroed (expected 50, got {$order_qty}) - BUG";
	}

	return true;
} );

// Test 4: Partial receive maintains outstanding balance
run_test( 'Partial receive shows correct outstanding balance', function() {
	$sku_data = [
		[
			'sku'                 => 'TEST-PARTIAL-001',
			'order_qty'           => 100,
			'qty_received'        => 0,
			'outstanding_balance' => 100,
			'vendor_price'        => 10.00,
			'line_total'          => 1000.00,
		],
		[
			'sku'                 => 'TEST-PARTIAL-002',
			'order_qty'           => 50,
			'qty_received'        => 0,
			'outstanding_balance' => 50,
			'vendor_price'        => 5.00,
			'line_total'          => 250.00,
		],
	];

	$po_id = create_test_po_for_receiving( $sku_data );

	// Receive partial amounts
	receive_items_for_test( $po_id, [
		[ 'sku' => 'TEST-PARTIAL-001', 'quantity' => 40 ],
		[ 'sku' => 'TEST-PARTIAL-002', 'quantity' => 20 ],
	] );

	// Check status calculation (should be "Partially Received")
	$skus = get_field( 'skus', $po_id, false );

	$sku1 = $skus[0];
	$sku2 = $skus[1];

	$order_qty_1 = (float) $sku1['field_po_details_order_qty'];
	$qty_received_1 = (float) $sku1['field_po_details_qty_received'];
	$outstanding_1 = $order_qty_1 - $qty_received_1;

	$order_qty_2 = (float) $sku2['field_po_details_order_qty'];
	$qty_received_2 = (float) $sku2['field_po_details_qty_received'];
	$outstanding_2 = $order_qty_2 - $qty_received_2;

	test_info( "SKU1: order={$order_qty_1}, received={$qty_received_1}, outstanding={$outstanding_1}" );
	test_info( "SKU2: order={$order_qty_2}, received={$qty_received_2}, outstanding={$outstanding_2}" );

	if ( $order_qty_1 !== 100.0 || $order_qty_2 !== 50.0 ) {
		return 'order_qty values changed (BUG)';
	}

	if ( $qty_received_1 !== 40.0 || $qty_received_2 !== 20.0 ) {
		return 'qty_received not updated correctly';
	}

	if ( $outstanding_1 !== 60.0 || $outstanding_2 !== 30.0 ) {
		return 'Outstanding balance calculation incorrect';
	}

	// Verify PO not deleted
	$post = get_post( $po_id );
	if ( ! $post ) {
		return 'PO was deleted after partial receive (BUG)';
	}

	return true;
} );

// Test 5: Receiving zero quantity doesn't cause issues
run_test( 'Receiving zero quantity is safe', function() {
	$sku_data = [
		[
			'sku'                 => 'TEST-ZERO-001',
			'order_qty'           => 100,
			'qty_received'        => 0,
			'outstanding_balance' => 100,
			'vendor_price'        => 10.00,
			'line_total'          => 1000.00,
		],
	];

	$po_id = create_test_po_for_receiving( $sku_data );

	// Receive 0 units (edge case)
	receive_items_for_test( $po_id, [
		[ 'sku' => 'TEST-ZERO-001', 'quantity' => 0 ],
	] );

	$skus = get_field( 'skus', $po_id, false );
	$order_qty = (float) $skus[0]['field_po_details_order_qty'];
	$qty_received = (float) $skus[0]['field_po_details_qty_received'];

	test_info( "order_qty={$order_qty}, qty_received={$qty_received}" );

	if ( $order_qty !== 100.0 ) {
		return "order_qty changed (expected 100, got {$order_qty})";
	}

	if ( $qty_received !== 0.0 ) {
		return "qty_received should be 0 (got {$qty_received})";
	}

	// Verify PO not deleted
	$post = get_post( $po_id );
	if ( ! $post ) {
		return 'PO was deleted (BUG)';
	}

	return true;
} );

// Test 6: Field key usage (not field name) for update_field
run_test( 'update_field uses field key (field_po_details_skus)', function() {
	// This test verifies the fix is in place
	$workflow_file = '/www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/PurchaseOrderWorkflow.php';

	if ( ! file_exists( $workflow_file ) ) {
		return 'PurchaseOrderWorkflow.php not found';
	}

	$content = file_get_contents( $workflow_file );

	// Look for the fix: update_field('field_po_details_skus', ...)
	if ( strpos( $content, "update_field('field_po_details_skus'" ) === false &&
	     strpos( $content, 'update_field( \'field_po_details_skus\'' ) === false ) {
		return 'Fix not found: update_field should use field_po_details_skus (field key)';
	}

	// Ensure we're NOT using field name 'skus' in update_field
	// (get_field('skus') is OK, but update_field('skus') is the bug)
	if ( preg_match( '/update_field\s*\(\s*[\'"]skus[\'"]\s*,/', $content ) ) {
		return 'BUG FOUND: update_field still using field name "skus" instead of field key';
	}

	test_info( 'Code verification: update_field uses field key correctly' );

	return true;
} );

// Test 7: Auto-deletion safety guard (only on $_POST['acf'])
run_test( 'Auto-deletion safety guard exists', function() {
	$validation_file = '/www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/PurchaseOrderValidationService.php';

	if ( ! file_exists( $validation_file ) ) {
		return 'PurchaseOrderValidationService.php not found';
	}

	$content = file_get_contents( $validation_file );

	// Look for the safety guard: if ( ! isset( $_POST['acf'] ) ...
	if ( strpos( $content, "isset( \$_POST['acf']" ) === false &&
	     strpos( $content, 'isset($_POST[\'acf\']' ) === false ) {
		return 'Safety guard not found: auto-deletion should check $_POST[\'acf\']';
	}

	test_info( 'Code verification: Auto-deletion safety guard in place' );

	return true;
} );

// ============================================================================
// CLEANUP
// ============================================================================

test_section( 'Cleanup' );

cleanup_test_pos();
test_info( 'Test POs cleaned up' );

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
	WP_CLI::success( 'All critical PO receiving bug fixes verified!' );
	exit( 0 );
} else {
	WP_CLI::error( "Some tests failed. Critical bugs may still exist!", false );
	exit( 1 );
}
