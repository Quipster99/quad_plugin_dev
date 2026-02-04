<?php
/**
 * Smoke Test: PO Validation Post ID Resolution Fix
 *
 * Tests that validation service correctly resolves post ID from ACF form data.
 * This test verifies the fix for the security issue where validation was
 * bypassed because $_POST['post_id'] was never set by ACF.
 *
 * Usage:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-po-validation-post-id-fix.php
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
 * Simple logger spy to track validation execution.
 *
 * Extends LoggingService and captures log messages for testing.
 */
class ValidationLoggerSpy extends \QuadicaPurchasingManagement\Services\LoggingService {
	public $logged_events = [];

	/**
	 * Override info() to capture messages instead of logging to error_log.
	 *
	 * @param string $message Log message (may include JSON-encoded context)
	 */
	public function info( string $message ): void {
		// Parse message to extract event type
		// Format: "event_name {json_context}"
		$parts   = explode( ' ', $message, 2 );
		$event   = $parts[0];
		$context = isset( $parts[1] ) ? json_decode( $parts[1], true ) : [];

		$this->logged_events[] = [
			'message' => $event,
			'context' => is_array( $context ) ? $context : [],
		];
	}
}

/**
 * Get validation service instance with optional logger spy.
 */
function get_validation_service( $logger = null ) {
	return new \QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderValidationService( $logger );
}

/**
 * Assert that validation actually executed by checking for logged events.
 *
 * Only checks for po_validation_started which proves post ID was resolved
 * and validation logic began executing (not early return).
 */
function assert_validation_executed( $logger_spy ) {
	if ( ! $logger_spy ) {
		throw new Exception( 'Logger spy not provided' );
	}

	$found_start = false;

	foreach ( $logger_spy->logged_events as $event ) {
		if ( $event['message'] === 'po_validation_started' ) {
			$found_start = true;
			break;
		}
	}

	if ( ! $found_start ) {
		throw new Exception( 'Validation did not start - post ID resolution failed or early return occurred' );
	}

	return true;
}

/**
 * Create test PO.
 */
function create_test_po() {
	$po_id = wp_insert_post(
		[
			'post_type'   => 'quad_purchase_order',
			'post_title'  => 'Test PO Post ID Resolution ' . time(),
			'post_status' => 'publish',
		]
	);

	if ( ! $po_id || is_wp_error( $po_id ) ) {
		throw new Exception( 'Failed to create test PO' );
	}

	// Set ACF fields with initial data
	if ( function_exists( 'update_field' ) ) {
		update_field(
			'skus',
			[
				[
					'sku'          => 'TEST-001',
					'order_qty'    => 100,
					'qty_received' => 0,
				],
			],
			$po_id
		);
	}

	return $po_id;
}

// ============================================================================
// TEST SUITE START
// ============================================================================

test_section( 'PO Validation Post ID Resolution Tests' );

// Test 1: Validation service can resolve post ID via acf_get_form_data()
run_test( 'Resolve post ID via acf_get_form_data()', function() {
	// Clear any existing form data
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}

	// Create logger spy to verify execution
	$logger_spy = new ValidationLoggerSpy();
	$service    = get_validation_service( $logger_spy );
	$po_id      = create_test_po();

	// Ensure NO fallback methods are set
	unset( $_POST['_acf_post_id'] );
	unset( $_POST['post_ID'] );

	// Simulate ACF form submission - ACF stores post_id in form data
	if ( function_exists( 'acf_form_data' ) ) {
		acf_form_data(
			[
				'post_id' => $po_id,
			]
		);
	}

	// Set up ACF POST data (no $_POST['post_id'] as that's the bug)
	$_POST['acf'] = [
		'field_po_details_skus' => [
			0 => [
				'field_po_details_sku'       => 'TEST-001',
				'field_po_details_order_qty' => 100,
				'field_po_details_qty_received' => 0,
			],
		],
	];

	// Call validation method
	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_purchase_order' );
	$method->setAccessible( true );

	// This should NOT return early - it should process validation
	ob_start();
	$method->invoke( $service );
	ob_end_clean();

	// ASSERT: Validation actually executed (not early return)
	assert_validation_executed( $logger_spy );

	// Clean up
	unset( $_POST['acf'] );
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}
	wp_delete_post( $po_id, true );

	return true;
} );

// Test 2: Validation service can resolve post ID via $_POST['_acf_post_id']
run_test( 'Resolve post ID via $_POST[_acf_post_id]', function() {
	// Clear ACF form data to force fallback to $_POST['_acf_post_id']
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}

	// Create logger spy to verify execution
	$logger_spy = new ValidationLoggerSpy();
	$service    = get_validation_service( $logger_spy );
	$po_id      = create_test_po();

	// Ensure primary method is not available, but second fallback IS
	unset( $_POST['post_ID'] );

	// Simulate ACF form submission with _acf_post_id field
	$_POST['_acf_post_id'] = $po_id;
	$_POST['acf']          = [
		'field_po_details_skus' => [
			0 => [
				'field_po_details_sku'       => 'TEST-001',
				'field_po_details_order_qty' => 100,
				'field_po_details_qty_received' => 0,
			],
		],
	];

	// Call validation method
	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_purchase_order' );
	$method->setAccessible( true );

	ob_start();
	$method->invoke( $service );
	ob_end_clean();

	// ASSERT: Validation actually executed via $_POST['_acf_post_id'] fallback
	assert_validation_executed( $logger_spy );

	// Clean up
	unset( $_POST['_acf_post_id'] );
	unset( $_POST['acf'] );
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}
	wp_delete_post( $po_id, true );

	return true;
} );

// Test 3: Validation service can resolve post ID via $_POST['post_ID']
run_test( 'Resolve post ID via $_POST[post_ID]', function() {
	// Clear ACF form data to force fallback to $_POST['post_ID']
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}

	// Create logger spy to verify execution
	$logger_spy = new ValidationLoggerSpy();
	$service    = get_validation_service( $logger_spy );
	$po_id      = create_test_po();

	// Ensure both primary and second fallback are not available
	unset( $_POST['_acf_post_id'] );

	// Simulate WordPress native post edit with post_ID field
	$_POST['post_ID'] = $po_id;
	$_POST['acf']     = [
		'field_po_details_skus' => [
			0 => [
				'field_po_details_sku'       => 'TEST-001',
				'field_po_details_order_qty' => 100,
				'field_po_details_qty_received' => 0,
			],
		],
	];

	// Call validation method
	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_purchase_order' );
	$method->setAccessible( true );

	ob_start();
	$method->invoke( $service );
	ob_end_clean();

	// ASSERT: Validation actually executed via $_POST['post_ID'] fallback
	assert_validation_executed( $logger_spy );

	// Clean up
	unset( $_POST['post_ID'] );
	unset( $_POST['acf'] );
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}
	wp_delete_post( $po_id, true );

	return true;
} );

// Test 4: Validation correctly detects duplicate SKUs after fix
run_test( 'Duplicate SKU validation works after fix', function() {
	// Clear ACF form data for test isolation
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}

	$service = get_validation_service();
	$po_id   = create_test_po();

	// Simulate submission with duplicate SKUs
	$_POST['_acf_post_id'] = $po_id;
	$_POST['acf']          = [
		'field_po_details_skus' => [
			0 => [
				'field_po_details_sku'       => 'TEST-DUP',
				'field_po_details_order_qty' => 10,
			],
			1 => [
				'field_po_details_sku'       => 'TEST-DUP', // Duplicate!
				'field_po_details_order_qty' => 20,
			],
		],
	];

	// Call validation method
	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_purchase_order' );
	$method->setAccessible( true );

	ob_start();
	$method->invoke( $service );
	ob_end_clean();

	// Get errors from service
	$property = $reflection->getProperty( 'errors' );
	$property->setAccessible( true );
	$errors = $property->getValue( $service );

	// Clean up
	unset( $_POST['_acf_post_id'] );
	unset( $_POST['acf'] );
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}
	wp_delete_post( $po_id, true );

	// Should have error for duplicate SKU
	return count( $errors ) === 1;
} );

// Test 5: Validation correctly prevents quantity reduction below received
run_test( 'Quantity reduction validation works after fix', function() {
	// Clear ACF form data for test isolation
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}

	$service = get_validation_service();
	$po_id   = create_test_po();

	// Set existing data with received quantity
	if ( function_exists( 'update_field' ) ) {
		update_field(
			'skus',
			[
				[
					'sku'          => 'TEST-001',
					'order_qty'    => 100,
					'qty_received' => 50, // Already received 50
				],
			],
			$po_id
		);
	}

	// Try to reduce order_qty to 30 (below 50 received)
	$_POST['_acf_post_id'] = $po_id;
	$_POST['acf']          = [
		'field_po_details_skus' => [
			0 => [
				'field_po_details_sku'          => 'TEST-001',
				'field_po_details_order_qty'    => 30, // Invalid - below received!
				'field_po_details_qty_received' => 0,
			],
		],
	];

	// Call validation method
	$reflection = new ReflectionClass( $service );
	$method     = $reflection->getMethod( 'validate_purchase_order' );
	$method->setAccessible( true );

	ob_start();
	$method->invoke( $service );
	ob_end_clean();

	// Get errors
	$property = $reflection->getProperty( 'errors' );
	$property->setAccessible( true );
	$errors = $property->getValue( $service );

	// Clean up
	unset( $_POST['_acf_post_id'] );
	unset( $_POST['acf'] );
	if ( function_exists( 'acf_set_form_data' ) ) {
		acf_set_form_data( [] );
	}
	wp_delete_post( $po_id, true );

	// Should have error for reducing below received qty
	return count( $errors ) === 1;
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
	WP_CLI::success( 'All post ID resolution tests passed! Validation is now working correctly.' );
	exit( 0 );
} else {
	WP_CLI::error( "Some tests failed. Please review the output above.", false );
	exit( 1 );
}
