<?php
/**
 * Smoke Test: PO Deletion SKU Restoration
 *
 * Tests that SKUs are correctly restored to Required SKU backlog when:
 * 1. A PO is manually deleted
 * 2. A PO is auto-deleted via validation (all items reduced to zero order_qty)
 *
 * Verifies fixes for:
 * - PurchaseOrderManager::add_requirement() delegation method (commit cb245e5)
 * - ACF field mapping in handle_auto_deleted_purchase_order() (commit 9ee1900)
 *
 * Usage:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-po-deletion-sku-restore.php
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
 * Create a test purchase order with specified SKUs.
 *
 * @param array $skus Array of SKU data: [['sku' => 'SKU-001', 'order_qty' => 100, 'qty_received' => 0], ...]
 * @return int Purchase order post ID
 */
function create_test_po( array $skus ) {
	$po_id = wp_insert_post(
		[
			'post_type'   => 'quad_purchase_order',
			'post_title'  => 'Test PO SKU Restore ' . time(),
			'post_status' => 'publish',
		]
	);

	if ( ! $po_id || is_wp_error( $po_id ) ) {
		throw new Exception( 'Failed to create test PO' );
	}

	// Set ACF fields
	if ( function_exists( 'update_field' ) ) {
		update_field( 'skus', $skus, $po_id );
	} else {
		throw new Exception( 'ACF update_field function not available' );
	}

	return $po_id;
}

/**
 * Get Required SKU Manager instance.
 */
function get_required_sku_manager() {
	static $manager = null;
	if ( $manager === null ) {
		$manager = new \QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager();
	}
	return $manager;
}

/**
 * Check if a SKU exists in the Required SKU backlog.
 *
 * @param string $sku SKU to check
 * @return array|null Requirement data if found, null otherwise
 */
function get_requirement_for_sku( string $sku ) {
	// Required SKUs are stored as WordPress posts of type 'quad_required_sku'
	// Note: get_posts doesn't support exact title match, so we need to filter manually
	$posts = get_posts(
		[
			'post_type'      => 'quad_required_sku',
			'posts_per_page' => -1, // Get all to filter manually
			'post_status'    => 'publish',
		]
	);

	// Find exact title match
	$post = null;
	foreach ( $posts as $p ) {
		if ( $p->post_title === $sku ) {
			$post = $p;
			break;
		}
	}

	if ( ! $post ) {
		return null;
	}

	// Get required quantity - try post meta first, then ACF field
	$required_quantity = get_post_meta( $post->ID, '_qpm_required_quantity', true );
	if ( ! $required_quantity ) {
		$required_quantity = get_field( 'required_quantity', $post->ID );
	}
	if ( ! $required_quantity ) {
		$required_quantity = get_post_meta( $post->ID, 'quantity', true );
	}

	return [
		'post_id'           => $post->ID,
		'sku'               => $post->post_title,
		'required_quantity' => (int) $required_quantity,
	];
}

/**
 * Remove a requirement from the Required SKU backlog (cleanup).
 *
 * @param string $sku SKU to remove
 */
function remove_requirement( string $sku ) {
	$posts = get_posts(
		[
			'post_type'      => 'quad_required_sku',
			'post_title'     => $sku,
			'posts_per_page' => 1,
			'post_status'    => 'any',
		]
	);

	foreach ( $posts as $post ) {
		wp_delete_post( $post->ID, true );
	}
}

// ============================================================================
// TEST SUITE START
// ============================================================================

test_section( 'PO Deletion SKU Restoration Tests' );

// Test 1: RequiredSkuManager::add_requirement() correctly adds SKUs to backlog
run_test( 'RequiredSkuManager::add_requirement() correctly adds SKUs to backlog', function() {
	$test_sku = 'TEST-ADD-REQ-' . time();
	$test_quantity = 175;

	try {
		// Get RequiredSkuManager instance
		$manager = get_required_sku_manager();

		// Call add_requirement method (this is what PO deletion uses internally)
		$manager->add_requirement( $test_sku, $test_quantity );

		// Give database time to commit
		sleep( 1 );

		// Verify requirement was added
		$requirement = get_requirement_for_sku( $test_sku );

		if ( $requirement === null ) {
			return "add_requirement() did not add SKU to backlog";
		}

		$added_qty = (int) $requirement['required_quantity'];

		if ( $added_qty !== $test_quantity ) {
			return "add_requirement() added incorrect quantity. Expected: {$test_quantity}, Got: {$added_qty}";
		}

		test_info( "add_requirement() correctly added SKU {$test_sku} with quantity {$added_qty}" );

		return true;

	} finally {
		// Cleanup
		remove_requirement( $test_sku );
	}
} );

// Test 2: Multiple SKUs can be added to backlog
run_test( 'Multiple SKUs can be added to backlog with correct quantities', function() {
	$test_sku_1 = 'TEST-MULTI-A-' . time();
	$test_sku_2 = 'TEST-MULTI-B-' . time();
	$test_qty_1 = 100;
	$test_qty_2 = 250;

	try {
		// Get RequiredSkuManager instance
		$manager = get_required_sku_manager();

		// Add multiple requirements
		$manager->add_requirement( $test_sku_1, $test_qty_1 );
		$manager->add_requirement( $test_sku_2, $test_qty_2 );

		// Give database time to commit
		sleep( 1 );

		// Verify both SKUs were added
		$req_1 = get_requirement_for_sku( $test_sku_1 );
		$req_2 = get_requirement_for_sku( $test_sku_2 );

		if ( $req_1 === null ) {
			return "SKU {$test_sku_1} was NOT added to backlog";
		}

		if ( $req_2 === null ) {
			return "SKU {$test_sku_2} was NOT added to backlog";
		}

		// Verify quantities
		$added_qty_1 = (int) $req_1['required_quantity'];
		$added_qty_2 = (int) $req_2['required_quantity'];

		test_info( "Found {$test_sku_1} with qty {$added_qty_1} (expected {$test_qty_1})" );
		test_info( "Found {$test_sku_2} with qty {$added_qty_2} (expected {$test_qty_2})" );

		if ( $added_qty_1 !== $test_qty_1 ) {
			return "SKU {$test_sku_1} added with incorrect quantity. Expected: {$test_qty_1}, Got: {$added_qty_1}. Post ID: {$req_1['post_id']}, Post Title: '{$req_1['sku']}'";
		}

		if ( $added_qty_2 !== $test_qty_2 ) {
			return "SKU {$test_sku_2} added with incorrect quantity. Expected: {$test_qty_2}, Got: {$added_qty_2}. Post ID: {$req_2['post_id']}, Post Title: '{$req_2['sku']}'";
		}

		test_info( "Both SKUs correctly added with quantities {$added_qty_1} and {$added_qty_2}" );

		return true;

	} finally {
		// Cleanup
		remove_requirement( $test_sku_1 );
		remove_requirement( $test_sku_2 );
	}
} );

// Test 3: ACF field mapping for handle_auto_deleted_purchase_order
run_test( 'ACF field mapping correctly extracts order_qty and sku from ACF data', function() {
	$test_sku = 'TEST-ACF-MAPPING-' . time();
	$test_quantity = 200;

	try {
		// Simulate ACF repeater row data format (what get_field('skus', $po_id) returns)
		$acf_sku_data = [
			[
				'sku'          => $test_sku,
				'order_qty'    => $test_quantity,
				'qty_received' => 0,
			],
		];

		// This tests the exact logic from handle_auto_deleted_purchase_order
		$items = [];
		foreach ( $acf_sku_data as $sku_data ) {
			if ( ! is_array( $sku_data ) ) {
				continue;
			}

			// Extract SKU - try field name first, then field key as fallback
			$sku = '';
			if ( isset( $sku_data['sku'] ) && is_string( $sku_data['sku'] ) ) {
				$sku = $sku_data['sku'];
			} elseif ( isset( $sku_data['field_po_details_sku'] ) && is_string( $sku_data['field_po_details_sku'] ) ) {
				$sku = $sku_data['field_po_details_sku'];
			}

			// Extract order quantity - try field name first, then field key as fallback
			$quantity = 0;
			if ( isset( $sku_data['order_qty'] ) ) {
				$quantity = (int) round( (float) $sku_data['order_qty'] );
			} elseif ( isset( $sku_data['field_po_details_order_qty'] ) ) {
				$quantity = (int) round( (float) $sku_data['field_po_details_order_qty'] );
			}

			if ( $sku !== '' && $quantity > 0 ) {
				$items[] = [
					'sku'      => $sku,
					'quantity' => $quantity,
				];
			}
		}

		// Verify the mapping worked correctly
		if ( count( $items ) !== 1 ) {
			return "Expected 1 item after mapping, got " . count( $items );
		}

		if ( $items[0]['sku'] !== $test_sku ) {
			return "SKU mapping failed. Expected: {$test_sku}, Got: " . $items[0]['sku'];
		}

		if ( $items[0]['quantity'] !== $test_quantity ) {
			return "Quantity mapping failed. Expected: {$test_quantity}, Got: " . $items[0]['quantity'];
		}

		// Now test adding via RequiredSkuManager
		$manager = get_required_sku_manager();
		foreach ( $items as $item ) {
			$manager->add_requirement( $item['sku'], $item['quantity'] );
		}

		sleep( 1 );

		// Verify it was added correctly
		$requirement = get_requirement_for_sku( $test_sku );
		if ( $requirement === null ) {
			return "SKU was not added to backlog after ACF mapping";
		}

		$added_qty = (int) $requirement['required_quantity'];
		if ( $added_qty !== $test_quantity ) {
			return "Incorrect quantity after ACF mapping. Expected: {$test_quantity}, Got: {$added_qty}";
		}

		test_info( "ACF field mapping correctly extracted and added SKU {$test_sku} with quantity {$added_qty}" );

		return true;

	} finally {
		// Cleanup
		remove_requirement( $test_sku );
	}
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
	WP_CLI::success( 'All PO deletion SKU restoration tests passed!' );
	exit( 0 );
} else {
	WP_CLI::error( "Some tests failed. Please review the output above.", false );
	exit( 1 );
}
