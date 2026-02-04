<?php
/**
 * Smoke test for new vendor offer scoring logic
 *
 * Tests the stock-lead-price priority scoring model to ensure:
 * 1. Sufficient stock is prioritized over insufficient stock
 * 2. Shorter lead times win when stock is equal
 * 3. Lower prices break ties when stock and lead time are equal
 * 4. Offers without price data are ranked correctly by stock+lead
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') && !defined('ABSPATH')) {
	exit;
}

echo "=== Vendor Offer Scoring Test ===\n\n";

// Test counter - must be global to persist across function calls
global $tests_run, $tests_passed, $tests_failed;
$tests_run = 0;
$tests_passed = 0;
$tests_failed = 0;

/**
 * Helper function to run a test
 */
function run_test($name, $condition, $message = '') {
	global $tests_run, $tests_passed, $tests_failed;
	$tests_run++;

	if ($condition) {
		$tests_passed++;
		echo "✓ PASS: {$name}\n";
		if ($message) {
			echo "  → {$message}\n";
		}
		return true;
	}

	$tests_failed++;
	echo "✗ FAIL: {$name}\n";
	if ($message) {
		echo "  → {$message}\n";
	}
	return false;
}

// Verify required classes exist
$required_classes = [
	'QuadicaPurchasingManagement\\Modules\\Purchasing\\Admin\\PurchaseOrderAdmin',
];

foreach ($required_classes as $class) {
	if (!class_exists($class)) {
		echo "ERROR: Required class not found: {$class}\n";
		exit(1);
	}
}

echo "✓ All required classes loaded\n\n";

// Use reflection to access private method for testing
$reflection = new ReflectionClass('QuadicaPurchasingManagement\\Modules\\Purchasing\\Admin\\PurchaseOrderAdmin');
$calculate_method = $reflection->getMethod('calculate_offer_score');
$calculate_method->setAccessible(true);

// Create a mock PurchaseOrderAdmin instance for testing
// We'll need to mock dependencies
$mock_manager = $reflection->getConstructor()->getParameters()[0];
$mock_workflow = $reflection->getConstructor()->getParameters()[1];

// For testing, we can create a minimal instance
// Note: This approach may need adjustment based on actual dependencies
try {
	// Try to instantiate with null dependencies (some classes allow this)
	$admin = new QuadicaPurchasingManagement\Modules\Purchasing\Admin\PurchaseOrderAdmin(
		null,
		null,
		null,
		null,
		null
	);
} catch (TypeError $e) {
	echo "Note: Unable to instantiate PurchaseOrderAdmin directly. Using reflection approach.\n\n";
	$admin = $reflection->newInstanceWithoutConstructor();
}

// --- Test Scenario 1: Single vendor with sufficient stock wins ---
echo "--- Scenario 1: Single vendor with sufficient stock ---\n";

$offers_scenario1 = [
	[
		'vendor' => 'vendor_a',
		'quantity_available' => 100,
		'lead_time_days' => 30,
		'unit_price' => 5.00,
	],
	[
		'vendor' => 'vendor_b',
		'quantity_available' => 50,
		'lead_time_days' => 10,
		'unit_price' => 3.00,
	],
];

$required_qty_1 = 75;
$min_price_1 = 3.00;

$result_a = $calculate_method->invoke($admin, $offers_scenario1[0], $required_qty_1, $min_price_1);
$result_b = $calculate_method->invoke($admin, $offers_scenario1[1], $required_qty_1, $min_price_1);

run_test(
	'Vendor with sufficient stock (100) scores higher than insufficient (50)',
	$result_a['score'] > $result_b['score'],
	sprintf(
		'Vendor A: %d (stock: %d, lead_penalty: %d, price: %d) vs Vendor B: %d (stock: %d, lead_penalty: %d, price: %d)',
		$result_a['score'],
		$result_a['components']['stock'],
		$result_a['components']['lead_penalty'],
		$result_a['components']['price'],
		$result_b['score'],
		$result_b['components']['stock'],
		$result_b['components']['lead_penalty'],
		$result_b['components']['price']
	)
);

echo "\n--- Scenario 2: Multiple vendors with sufficient stock, lead time wins ---\n";

$offers_scenario2 = [
	[
		'vendor' => 'vendor_fast',
		'quantity_available' => 100,
		'lead_time_days' => 5,
		'unit_price' => 10.00,
	],
	[
		'vendor' => 'vendor_slow',
		'quantity_available' => 100,
		'lead_time_days' => 30,
		'unit_price' => 8.00,
	],
];

$required_qty_2 = 50;
$min_price_2 = 8.00;

$result_fast = $calculate_method->invoke($admin, $offers_scenario2[0], $required_qty_2, $min_price_2);
$result_slow = $calculate_method->invoke($admin, $offers_scenario2[1], $required_qty_2, $min_price_2);

run_test(
	'Vendor with shorter lead time (5 days) wins over longer (30 days) when both have sufficient stock',
	$result_fast['score'] > $result_slow['score'],
	sprintf(
		'Fast vendor: %d (lead: 5d, penalty: %d) vs Slow vendor: %d (lead: 30d, penalty: %d)',
		$result_fast['score'],
		$result_fast['components']['lead_penalty'],
		$result_slow['score'],
		$result_slow['components']['lead_penalty']
	)
);

echo "\n--- Scenario 3: Equal stock and lead time, price breaks tie ---\n";

$offers_scenario3 = [
	[
		'vendor' => 'vendor_cheap',
		'quantity_available' => 100,
		'lead_time_days' => 10,
		'unit_price' => 5.00,
	],
	[
		'vendor' => 'vendor_expensive',
		'quantity_available' => 100,
		'lead_time_days' => 10,
		'unit_price' => 8.00,
	],
];

$required_qty_3 = 50;
$min_price_3 = 5.00;

$result_cheap = $calculate_method->invoke($admin, $offers_scenario3[0], $required_qty_3, $min_price_3);
$result_expensive = $calculate_method->invoke($admin, $offers_scenario3[1], $required_qty_3, $min_price_3);

run_test(
	'Cheaper vendor wins when stock and lead time are equal',
	$result_cheap['score'] > $result_expensive['score'],
	sprintf(
		'Cheap ($5.00): %d (price component: %d) vs Expensive ($8.00): %d (price component: %d)',
		$result_cheap['score'],
		$result_cheap['components']['price'],
		$result_expensive['score'],
		$result_expensive['components']['price']
	)
);

echo "\n--- Scenario 4: Offers without price data ranked by stock+lead ---\n";

$offers_scenario4 = [
	[
		'vendor' => 'vendor_noPrice_goodStock',
		'quantity_available' => 200,
		'lead_time_days' => 20,
		// No unit_price
	],
	[
		'vendor' => 'vendor_noPrice_badStock',
		'quantity_available' => 50,
		'lead_time_days' => 5,
		// No unit_price
	],
];

$required_qty_4 = 100;
$min_price_4 = null; // No prices available

$result_good = $calculate_method->invoke($admin, $offers_scenario4[0], $required_qty_4, $min_price_4);
$result_bad = $calculate_method->invoke($admin, $offers_scenario4[1], $required_qty_4, $min_price_4);

run_test(
	'Vendor with sufficient stock (200) wins over insufficient (50) even without price data',
	$result_good['score'] > $result_bad['score'],
	sprintf(
		'Good stock (200): %d vs Bad stock (50): %d (both have price_component: 0)',
		$result_good['score'],
		$result_bad['score']
	)
);

echo "\n--- Scenario 5: Stock component calculation ---\n";

$test_cases = [
	[
		'name' => 'Full coverage (100/100)',
		'quantity' => 100,
		'required' => 100,
		'expected_min' => 2000,
		'expected_max' => 2000,
	],
	[
		'name' => 'Excess stock (200/100 = 2x)',
		'quantity' => 200,
		'required' => 100,
		'expected_min' => 2000,
		'expected_max' => 2400, // Base 2000 + up to 400 bonus
	],
	[
		'name' => 'Partial coverage (50/100 = 50%)',
		'quantity' => 50,
		'required' => 100,
		'expected_min' => 700, // ~750 (50% of 1500)
		'expected_max' => 800,
	],
	[
		'name' => 'No stock (0/100)',
		'quantity' => 0,
		'required' => 100,
		'expected_min' => 0,
		'expected_max' => 0,
	],
];

foreach ($test_cases as $case) {
	$offer = [
		'vendor' => 'test',
		'quantity_available' => $case['quantity'],
		'lead_time_days' => 0,
		'unit_price' => 1.00,
	];

	$result = $calculate_method->invoke($admin, $offer, $case['required'], 1.00);
	$stock_component = $result['components']['stock'];

	run_test(
		$case['name'] . ' stock component',
		$stock_component >= $case['expected_min'] && $stock_component <= $case['expected_max'],
		sprintf(
			'Stock component: %d (expected range: %d-%d)',
			$stock_component,
			$case['expected_min'],
			$case['expected_max']
		)
	);
}

echo "\n--- Scenario 6: Lead time penalty calculation ---\n";

$lead_test_cases = [
	['lead_time' => 0, 'expected_penalty' => 0],
	['lead_time' => 10, 'expected_penalty' => 100],
	['lead_time' => 30, 'expected_penalty' => 300],
	['lead_time' => 90, 'expected_penalty' => 900],
	['lead_time' => 120, 'expected_penalty' => 900], // Capped at 90 days
];

foreach ($lead_test_cases as $case) {
	$offer = [
		'vendor' => 'test',
		'quantity_available' => 100,
		'lead_time_days' => $case['lead_time'],
		'unit_price' => 1.00,
	];

	$result = $calculate_method->invoke($admin, $offer, 50, 1.00);
	$penalty = $result['components']['lead_penalty'];

	run_test(
		sprintf('Lead time %d days penalty', $case['lead_time']),
		$penalty === $case['expected_penalty'],
		sprintf('Penalty: %d (expected: %d)', $penalty, $case['expected_penalty'])
	);
}

echo "\n--- Scenario 7: Price component calculation ---\n";

$price_test_cases = [
	[
		'name' => 'Cheapest offer (min price)',
		'offer_price' => 5.00,
		'min_price' => 5.00,
		'expected' => 100,
	],
	[
		'name' => '20% more expensive',
		'offer_price' => 6.00,
		'min_price' => 5.00,
		'expected' => 80, // 100 - 20
	],
	[
		'name' => '50% more expensive',
		'offer_price' => 7.50,
		'min_price' => 5.00,
		'expected' => 50, // 100 - 50
	],
	[
		'name' => 'Double price',
		'offer_price' => 10.00,
		'min_price' => 5.00,
		'expected' => 0, // 100 - 100 (capped at 0)
	],
];

foreach ($price_test_cases as $case) {
	$offer = [
		'vendor' => 'test',
		'quantity_available' => 100,
		'lead_time_days' => 0,
		'unit_price' => $case['offer_price'],
	];

	$result = $calculate_method->invoke($admin, $offer, 50, $case['min_price']);
	$price_component = $result['components']['price'];

	run_test(
		$case['name'],
		$price_component === $case['expected'],
		sprintf(
			'Price component: %d (expected: %d) for $%.2f vs min $%.2f',
			$price_component,
			$case['expected'],
			$case['offer_price'],
			$case['min_price']
		)
	);
}

echo "\n=== Test Summary ===\n";
echo "Total tests: {$tests_run}\n";
echo "Passed: {$tests_passed}\n";
echo "Failed: {$tests_failed}\n";

if ($tests_failed > 0) {
	echo "\n⚠️ Some tests failed. Please review the scoring logic.\n";
	exit(1);
}

echo "\n✓ All tests passed!\n";
exit(0);
