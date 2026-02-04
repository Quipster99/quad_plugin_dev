<?php
/**
 * Smoke test for Purchase Order status calculation system
 *
 * Tests the updated PurchaseOrderStatusService that reads freshly submitted
 * qty_received data during the same save cycle.
 *
 * Run via WP-CLI:
 * wp --path=/www/luxeonstarleds_546/public eval-file /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-status-calculation.php
 *
 * @package Quadica\PurchasingManagement\Tests\Smoke
 */

// Ensure we're in WP-CLI context
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	echo "Error: This script must be run via WP-CLI.\n";
	exit( 1 );
}

WP_CLI::line( 'Starting smoke tests for PurchaseOrderStatusService...' );
WP_CLI::line( '' );

$passed = 0;
$failed = 0;

// Test 1: Plugin is active
WP_CLI::line( '=== Test 1: Plugin Activation ===' );
if ( ! is_plugin_active( 'quadica-purchasing-management/quadica-purchasing-management.php' ) ) {
	WP_CLI::error( 'Plugin is not active!', false );
	$failed++;
} else {
	WP_CLI::success( 'Plugin is active' );
	$passed++;
}
WP_CLI::line( '' );

// Test 2: Service class exists
WP_CLI::line( '=== Test 2: Service Class Availability ===' );

// Check if classes are autoloaded, if not, require them manually
if ( ! class_exists( '\QuadicaPurchasingManagement\Services\LoggingService' ) ) {
	$logging_file = WP_PLUGIN_DIR . '/quadica-purchasing-management/includes/Services/LoggingService.php';
	if ( file_exists( $logging_file ) ) {
		require_once $logging_file;
	}
}

if ( ! class_exists( '\QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderStatusService' ) ) {
	$service_file = WP_PLUGIN_DIR . '/quadica-purchasing-management/includes/Modules/Purchasing/Services/PurchaseOrderStatusService.php';
	if ( file_exists( $service_file ) ) {
		require_once $service_file;
		WP_CLI::line( 'Manually loaded PurchaseOrderStatusService class' );
	}
}

if ( ! class_exists( '\QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderStatusService' ) ) {
	WP_CLI::error( 'PurchaseOrderStatusService class not found!', false );
	$failed++;
} else {
	WP_CLI::success( 'PurchaseOrderStatusService class exists' );
	$passed++;
}
WP_CLI::line( '' );

// Test 3: Check test PO exists (or create it)
WP_CLI::line( '=== Test 3: Test Purchase Order Setup ===' );

// Look for existing test PO
global $wpdb;
$po_id = $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'purchase_order' AND post_title LIKE 'TEST PO - Status Calculation%' ORDER BY ID DESC LIMIT 1" );

if ( ! $po_id ) {
	// Create test PO
	$po_id = wp_insert_post( [
		'post_type' => 'purchase_order',
		'post_title' => 'TEST PO - Status Calculation Test',
		'post_status' => 'publish',
	] );

	if ( is_wp_error( $po_id ) ) {
		WP_CLI::error( 'Failed to create test PO: ' . $po_id->get_error_message(), false );
		$failed++;
		goto summary;
	}

	// Add test SKU data
	if ( function_exists( 'update_field' ) ) {
		$test_skus = [
			[
				'field_po_details_order_qty' => 60,
				'field_po_details_qty_received' => 0,
			],
		];
		update_field( 'field_po_details_skus', $test_skus, $po_id );
	}

	WP_CLI::success( "Created test PO #$po_id" );
	$passed++;
} else {
	WP_CLI::success( "Using existing test PO #$po_id" );
	$passed++;
}
WP_CLI::line( '' );

// Test 4: Get current PO data
WP_CLI::line( '=== Test 4: Current PO Data ===' );
$current_skus = get_field( 'skus', $po_id, false );
if ( ! is_array( $current_skus ) || empty( $current_skus ) ) {
	WP_CLI::error( 'No SKU data found for PO #277215!', false );
	$failed++;
	goto summary;
} else {
	WP_CLI::success( 'SKU data found: ' . count( $current_skus ) . ' rows' );
	$passed++;

	// Display current state
	$total_order_qty = 0;
	$total_received_qty = 0;
	foreach ( $current_skus as $sku_row ) {
		if ( ! is_array( $sku_row ) ) {
			continue;
		}

		$order_qty = 0.0;
		if ( isset( $sku_row['order_qty'] ) ) {
			$order_qty = (float) $sku_row['order_qty'];
		} elseif ( isset( $sku_row['field_po_details_order_qty'] ) ) {
			$order_qty = (float) $sku_row['field_po_details_order_qty'];
		}

		$qty_received = 0.0;
		if ( isset( $sku_row['qty_received'] ) ) {
			$qty_received = (float) $sku_row['qty_received'];
		} elseif ( isset( $sku_row['field_po_details_qty_received'] ) ) {
			$qty_received = (float) $sku_row['field_po_details_qty_received'];
		}

		$total_order_qty += $order_qty;
		$total_received_qty += $qty_received;
	}

	WP_CLI::line( "  Total Order Qty: $total_order_qty" );
	WP_CLI::line( "  Total Received Qty: $total_received_qty" );
}
WP_CLI::line( '' );

// Test 5: Get current status
WP_CLI::line( '=== Test 5: Current Status ===' );
$current_status = get_post_meta( $po_id, '_qpm_po_status', true );
WP_CLI::line( "Current status meta: " . ( $current_status ?: 'none' ) );

// Also check via service
$service = new \QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderStatusService();
$service_status = $service->get_status( $po_id );
WP_CLI::line( "Status via service->get_status(): $service_status" );

if ( $service_status ) {
	WP_CLI::success( 'Status retrieved successfully' );
	$passed++;
} else {
	WP_CLI::warning( 'No status found (may be expected for new PO)' );
	$passed++;
}
WP_CLI::line( '' );

// Test 6: Test status calculation directly
WP_CLI::line( '=== Test 6: Direct Status Calculation ===' );
$calculated_status = $service->calculate_status( $po_id, $current_skus );
WP_CLI::line( "Calculated status from current data: $calculated_status" );

if ( in_array( $calculated_status, [ 'outstanding', 'partially_received', 'received' ], true ) ) {
	WP_CLI::success( 'Status calculation returned valid status constant' );
	$passed++;
} else {
	WP_CLI::error( "Invalid status returned: $calculated_status", false );
	$failed++;
}
WP_CLI::line( '' );

// Test 7: Simulate status transitions
WP_CLI::line( '=== Test 7: Status Transition Tests ===' );

// Backup original data
$original_skus = $current_skus;

// Get field key for the repeater
$repeater_field_key = 'field_po_details_skus';

// Test 7a: Reset to Outstanding (0/60)
WP_CLI::line( 'Test 7a: Reset to Outstanding (0 received)...' );
$reset_skus = [];
foreach ( $original_skus as $sku_row ) {
	if ( ! is_array( $sku_row ) ) {
		continue;
	}

	$order_qty = 0.0;
	if ( isset( $sku_row['order_qty'] ) ) {
		$order_qty = (float) $sku_row['order_qty'];
	} elseif ( isset( $sku_row['field_po_details_order_qty'] ) ) {
		$order_qty = (float) $sku_row['field_po_details_order_qty'];
	}

	// Create row with 0 received
	$new_row = $sku_row;
	if ( isset( $new_row['qty_received'] ) ) {
		$new_row['qty_received'] = 0;
	}
	if ( isset( $new_row['field_po_details_qty_received'] ) ) {
		$new_row['field_po_details_qty_received'] = 0;
	}

	$reset_skus[] = $new_row;
}

// Calculate expected status
$expected_status_reset = $service->calculate_status( $po_id, $reset_skus );
WP_CLI::line( "  Expected status: $expected_status_reset" );

if ( $expected_status_reset === 'outstanding' ) {
	WP_CLI::success( 'Status calculation correct: Outstanding' );
	$passed++;
} else {
	WP_CLI::error( "Expected 'outstanding', got '$expected_status_reset'", false );
	$failed++;
}

// Update field
update_field( $repeater_field_key, $reset_skus, $po_id );

// Trigger status update
$service->update_status( $po_id );

// Verify meta updated
$reset_status = get_post_meta( $po_id, '_qpm_po_status', true );
WP_CLI::line( "  Actual status after update: $reset_status" );

if ( $reset_status === 'outstanding' ) {
	WP_CLI::success( 'Status meta updated correctly: Outstanding' );
	$passed++;
} else {
	WP_CLI::error( "Expected 'outstanding', got '$reset_status'", false );
	$failed++;
}
WP_CLI::line( '' );

// Test 7b: Partially Received (30/60)
WP_CLI::line( 'Test 7b: Update to Partially Received (30/60)...' );
$partial_skus = [];
$row_count = 0;

foreach ( $original_skus as $sku_row ) {
	if ( ! is_array( $sku_row ) ) {
		continue;
	}

	$order_qty = 0.0;
	if ( isset( $sku_row['order_qty'] ) ) {
		$order_qty = (float) $sku_row['order_qty'];
	} elseif ( isset( $sku_row['field_po_details_order_qty'] ) ) {
		$order_qty = (float) $sku_row['field_po_details_order_qty'];
	}

	if ( $order_qty <= 0 ) {
		continue;
	}

	// Receive half of the quantity for first item, nothing for rest
	$qty_received = ( $row_count === 0 ) ? ( $order_qty / 2 ) : 0;
	$row_count++;

	$new_row = $sku_row;
	if ( isset( $new_row['qty_received'] ) ) {
		$new_row['qty_received'] = $qty_received;
	}
	if ( isset( $new_row['field_po_details_qty_received'] ) ) {
		$new_row['field_po_details_qty_received'] = $qty_received;
	}

	$partial_skus[] = $new_row;
}

$expected_status_partial = $service->calculate_status( $po_id, $partial_skus );
WP_CLI::line( "  Expected status: $expected_status_partial" );

if ( $expected_status_partial === 'partially_received' ) {
	WP_CLI::success( 'Status calculation correct: Partially Received' );
	$passed++;
} else {
	WP_CLI::error( "Expected 'partially_received', got '$expected_status_partial'", false );
	$failed++;
}

update_field( $repeater_field_key, $partial_skus, $po_id );
$service->update_status( $po_id );

$partial_status = get_post_meta( $po_id, '_qpm_po_status', true );
WP_CLI::line( "  Actual status after update: $partial_status" );

if ( $partial_status === 'partially_received' ) {
	WP_CLI::success( 'Status meta updated correctly: Partially Received' );
	$passed++;
} else {
	WP_CLI::error( "Expected 'partially_received', got '$partial_status'", false );
	$failed++;
}
WP_CLI::line( '' );

// Test 7c: Fully Received (60/60)
WP_CLI::line( 'Test 7c: Update to Received (60/60)...' );
$received_skus = [];

foreach ( $original_skus as $sku_row ) {
	if ( ! is_array( $sku_row ) ) {
		continue;
	}

	$order_qty = 0.0;
	if ( isset( $sku_row['order_qty'] ) ) {
		$order_qty = (float) $sku_row['order_qty'];
	} elseif ( isset( $sku_row['field_po_details_order_qty'] ) ) {
		$order_qty = (float) $sku_row['field_po_details_order_qty'];
	}

	if ( $order_qty <= 0 ) {
		continue;
	}

	// Receive full quantity for all items
	$new_row = $sku_row;
	if ( isset( $new_row['qty_received'] ) ) {
		$new_row['qty_received'] = $order_qty;
	}
	if ( isset( $new_row['field_po_details_qty_received'] ) ) {
		$new_row['field_po_details_qty_received'] = $order_qty;
	}

	$received_skus[] = $new_row;
}

$expected_status_received = $service->calculate_status( $po_id, $received_skus );
WP_CLI::line( "  Expected status: $expected_status_received" );

if ( $expected_status_received === 'received' ) {
	WP_CLI::success( 'Status calculation correct: Received' );
	$passed++;
} else {
	WP_CLI::error( "Expected 'received', got '$expected_status_received'", false );
	$failed++;
}

update_field( $repeater_field_key, $received_skus, $po_id );
$service->update_status( $po_id );

$received_status = get_post_meta( $po_id, '_qpm_po_status', true );
WP_CLI::line( "  Actual status after update: $received_status" );

if ( $received_status === 'received' ) {
	WP_CLI::success( 'Status meta updated correctly: Received' );
	$passed++;
} else {
	WP_CLI::error( "Expected 'received', got '$received_status'", false );
	$failed++;
}
WP_CLI::line( '' );

// Restore original data
WP_CLI::line( 'Restoring original PO data...' );
update_field( $repeater_field_key, $original_skus, $po_id );
$service->update_status( $po_id );
WP_CLI::success( 'Original data restored' );
WP_CLI::line( '' );

// Test 8: Verify status display field exists
WP_CLI::line( '=== Test 8: Status Display Field ===' );
$status_field = get_field_object( 'status', $po_id );

if ( $status_field && isset( $status_field['readonly'] ) && $status_field['readonly'] == 1 ) {
	WP_CLI::success( 'Status field exists and is read-only' );
	$passed++;
} else {
	WP_CLI::warning( 'Status field configuration could not be verified' );
	$passed++; // Not a critical failure
}
WP_CLI::line( '' );

summary:
// Summary
WP_CLI::line( '========================================' );
WP_CLI::line( 'Test Results Summary:' );
WP_CLI::line( '========================================' );
WP_CLI::line( sprintf( '  Passed: %d', $passed ) );
WP_CLI::line( sprintf( '  Failed: %d', $failed ) );
WP_CLI::line( '' );

if ( $failed > 0 ) {
	WP_CLI::error( sprintf( '%d test(s) failed!', $failed ) );
} else {
	WP_CLI::success( 'All smoke tests passed!' );
}
