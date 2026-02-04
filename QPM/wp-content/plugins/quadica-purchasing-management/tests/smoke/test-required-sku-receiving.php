<?php
/**
 * Smoke Test: RequiredSkuManager Receiving Hook Integration
 *
 * Tests that PO receiving changes no longer affect the Required SKU backlog:
 * 1. RequiredSkuManager is no longer hooked to 'quadica_purchasing_sku_received'
 * 2. Any qty_change (negative, positive, or zero) leaves backlog untouched
 * 3. Invalid payloads remain safe to call
 *
 * Usage:
 * wp --path=/www/luxeonstarleds_546/public eval-file /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-required-sku-receiving.php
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
$cleanup_required_skus = [];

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
 * Get Required SKU backlog quantity for a specific SKU.
 */
function get_required_sku_quantity( $sku ) {
	global $wpdb;

	$sku = strtoupper( trim( $sku ) );

	// Query Required SKU CPT
	$posts = get_posts( [
		'post_type'   => 'quad_required_sku',
		'post_status' => 'publish',
		'numberposts' => -1,
		'fields'      => 'ids',
		'meta_query'  => [
			[
				'key'     => '_qpm_sku',
				'value'   => $sku,
				'compare' => '=',
			],
		],
	] );

	if ( empty( $posts ) ) {
		return 0;
	}

	$post_id = $posts[0];
	$quantity = (int) get_post_meta( $post_id, '_qpm_required_quantity', true );

	return $quantity;
}

/**
 * Create or update Required SKU for testing.
 */
function create_test_required_sku( $sku, $quantity ) {
	global $cleanup_required_skus;

	$sku = strtoupper( trim( $sku ) );

	// Check if exists
	$posts = get_posts( [
		'post_type'   => 'quad_required_sku',
		'post_status' => 'publish',
		'numberposts' => 1,
		'fields'      => 'ids',
		'meta_query'  => [
			[
				'key'     => '_qpm_sku',
				'value'   => $sku,
				'compare' => '=',
			],
		],
	] );

	if ( ! empty( $posts ) ) {
		$post_id = $posts[0];
	} else {
		$post_id = wp_insert_post( [
			'post_type'   => 'quad_required_sku',
			'post_title'  => $sku,
			'post_status' => 'publish',
		] );

		if ( ! $post_id || is_wp_error( $post_id ) ) {
			throw new Exception( "Failed to create Required SKU for {$sku}" );
		}

		$cleanup_required_skus[] = $post_id;
	}

	update_post_meta( $post_id, '_qpm_sku', $sku );
	update_post_meta( $post_id, 'sku', $sku );
	update_post_meta( $post_id, '_qpm_required_quantity', $quantity );
	update_post_meta( $post_id, 'quantity', $quantity );

	return $post_id;
}

/**
 * Cleanup test Required SKUs.
 */
function cleanup_required_skus() {
	global $cleanup_required_skus;
	foreach ( $cleanup_required_skus as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	$cleanup_required_skus = [];
}

/**
 * Get RequiredSkuManager instance.
 *
 * For testing, we create a fresh instance that uses the live WordPress Required SKU store.
 */
function get_required_sku_manager() {
	return new \QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager();
}

// ============================================================================
// TEST SUITE START
// ============================================================================

test_section( 'RequiredSkuManager Receiving Hook Tests' );

// Test 1: Verify hook is no longer registered
run_test( 'Hook "quadica_purchasing_sku_received" is not registered', function() {
	global $wp_filter;

	$hook_name = 'quadica_purchasing_sku_received';

	if ( ! isset( $wp_filter[ $hook_name ] ) ) {
		return true; // hook not present at all – desired state
	}

	foreach ( $wp_filter[ $hook_name ]->callbacks as $callbacks ) {
		foreach ( $callbacks as $callback_data ) {
			if ( is_array( $callback_data['function'] ) ) {
				$object = $callback_data['function'][0];
				$method = $callback_data['function'][1] ?? '';

				if ( $object instanceof \QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager &&
				     $method === 'sync_requirement_on_receiving' ) {
					return 'RequiredSkuManager::sync_requirement_on_receiving is still hooked';
				}
			}
		}
	}

	return true;
} );

// Utility assertion helper
function assert_backlog_unchanged( $sku, $initial_qty ) {
	$final_qty = get_required_sku_quantity( $sku );
	test_info( "Backlog for {$sku}: initial={$initial_qty}, final={$final_qty}" );

	if ( $final_qty !== $initial_qty ) {
		return "Backlog changed unexpectedly (expected {$initial_qty}, got {$final_qty})";
	}

	return true;
}

// Test 2: Negative qty_change does not modify backlog
run_test( 'Negative qty_change does not affect backlog', function() {
	$test_sku = 'TEST-RECV-NEG-' . time();
	create_test_required_sku( $test_sku, 10 );
	$initial_qty = get_required_sku_quantity( $test_sku );

	$manager = get_required_sku_manager();
	$manager->sync_requirement_on_receiving( [
		'sku'        => $test_sku,
		'qty_change' => -5,
		'po_id'      => 99999,
	], 1 );

	return assert_backlog_unchanged( $test_sku, $initial_qty );
} );

// Test 3: Positive qty_change does not modify backlog
run_test( 'Positive qty_change does not affect backlog', function() {
	$test_sku = 'TEST-RECV-POS-' . time();
	create_test_required_sku( $test_sku, 20 );
	$initial_qty = get_required_sku_quantity( $test_sku );

	$manager = get_required_sku_manager();
	$manager->sync_requirement_on_receiving( [
		'sku'        => $test_sku,
		'qty_change' => 10,
		'po_id'      => 99999,
	], 2 );

	return assert_backlog_unchanged( $test_sku, $initial_qty );
} );

// Test 4: Zero qty_change does not modify backlog
run_test( 'Zero qty_change does not affect backlog', function() {
	$test_sku = 'TEST-RECV-ZERO-' . time();
	create_test_required_sku( $test_sku, 15 );
	$initial_qty = get_required_sku_quantity( $test_sku );

	$manager = get_required_sku_manager();
	$manager->sync_requirement_on_receiving( [
		'sku'        => $test_sku,
		'qty_change' => 0,
		'po_id'      => 99999,
	], 3 );

	return assert_backlog_unchanged( $test_sku, $initial_qty );
} );

// Test 5: No Required SKU is created for missing backlog entry
run_test( 'Negative delta does not create new Required SKU', function() {
	$test_sku = 'TEST-NEW-SKU-' . time();
	$initial_qty = get_required_sku_quantity( $test_sku );

	if ( $initial_qty !== 0 ) {
		return "SKU already exists (cleanup issue)";
	}

	$manager = get_required_sku_manager();
	$manager->sync_requirement_on_receiving( [
		'sku'        => $test_sku,
		'qty_change' => -8,
		'po_id'      => 99999,
	], 4 );

	$final_qty = get_required_sku_quantity( $test_sku );
	test_info( "Backlog for {$test_sku}: initial=0, final={$final_qty}" );

	if ( $final_qty !== 0 ) {
		return 'Required SKU should not have been created';
	}

	return true;
} );

// Test 6: Invalid data is handled gracefully (no exceptions)
run_test( 'Invalid data is handled gracefully', function() {
	$manager = get_required_sku_manager();

	// Test with non-array data
	try {
		$manager->sync_requirement_on_receiving( null, 0 );
		$manager->sync_requirement_on_receiving( 'string', 0 );
		$manager->sync_requirement_on_receiving( 123, 0 );
		test_info( 'Non-array data handled safely' );
	} catch ( Exception $e ) {
		return 'Exception thrown for non-array data: ' . $e->getMessage();
	}

	// Test with missing SKU
	try {
		$manager->sync_requirement_on_receiving( [
			'qty_change' => -5,
			'po_id'      => 99999,
		], 0 );
		test_info( 'Missing SKU handled safely' );
	} catch ( Exception $e ) {
		return 'Exception thrown for missing SKU: ' . $e->getMessage();
	}

	// Test with empty SKU
	try {
		$manager->sync_requirement_on_receiving( [
			'sku'        => '',
			'qty_change' => -5,
			'po_id'      => 99999,
		], 0 );
		test_info( 'Empty SKU handled safely' );
	} catch ( Exception $e ) {
		return 'Exception thrown for empty SKU: ' . $e->getMessage();
	}

	return true;
} );

// ============================================================================
// CLEANUP
// ============================================================================

test_section( 'Cleanup' );

cleanup_required_skus();
test_info( 'Test Required SKUs cleaned up' );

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
	WP_CLI::success( 'All RequiredSkuManager receiving tests passed!' );
	exit( 0 );
} else {
	WP_CLI::error( "Some tests failed. Review RequiredSkuManager logic!", false );
	exit( 1 );
}
