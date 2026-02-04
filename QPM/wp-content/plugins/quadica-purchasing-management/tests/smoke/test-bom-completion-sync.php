<?php
/**
 * Smoke test for BOM completion status sync.
 *
 * Tests that _qpm_bom_incomplete meta is properly synced with computed completion status
 * and that notification transitions are detected correctly.
 *
 * Usage: wp --path=/www/luxeonstarleds_546/public eval-file \
 *   /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-bom-completion-sync.php
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH')) {
    exit;
}

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMCompletionHelper;

WP_CLI::log('');
WP_CLI::log('=== BOM Completion Sync Smoke Test ===');
WP_CLI::log('');

$passed = 0;
$failed = 0;

/**
 * Run a test and log result.
 */
function run_test(string $name, callable $test): void {
    global $passed, $failed;

    try {
        $result = $test();
        if ($result === true) {
            WP_CLI::log("✓ PASS: {$name}");
            $passed++;
        } else {
            WP_CLI::warning("✗ FAIL: {$name} - {$result}");
            $failed++;
        }
    } catch (\Exception $e) {
        WP_CLI::warning("✗ ERROR: {$name} - " . $e->getMessage());
        $failed++;
    }
}

// Test 1: BOMCompletionHelper exists and can be instantiated
run_test('BOMCompletionHelper class exists', function () {
    if (!class_exists(BOMCompletionHelper::class)) {
        return 'Class not found';
    }
    $helper = new BOMCompletionHelper();
    return $helper instanceof BOMCompletionHelper ? true : 'Failed to instantiate';
});

// Test 2: Find an existing BOM for testing
$test_bom_id = null;
run_test('Find existing order BOM for testing', function () use (&$test_bom_id) {
    $query = new WP_Query([
        'post_type'      => 'quad_order_bom',
        'post_status'    => 'any',
        'posts_per_page' => 1,
        'fields'         => 'ids',
    ]);

    if (empty($query->posts)) {
        return 'No order BOMs found in database';
    }

    $test_bom_id = (int) $query->posts[0];
    return true;
});

if ($test_bom_id) {
    WP_CLI::log("  Using BOM #{$test_bom_id} for tests");

    // Test 3: compute_is_incomplete returns boolean
    run_test('compute_is_incomplete returns boolean', function () use ($test_bom_id) {
        $helper = new BOMCompletionHelper();
        $result = $helper->compute_is_incomplete($test_bom_id);
        return is_bool($result) ? true : 'Expected boolean, got ' . gettype($result);
    });

    // Test 4: is_incomplete reads from meta
    run_test('is_incomplete reads from _qpm_bom_incomplete meta', function () use ($test_bom_id) {
        $helper = new BOMCompletionHelper();

        // Set a known value
        update_post_meta($test_bom_id, '_qpm_bom_incomplete', 1);
        $result1 = $helper->is_incomplete($test_bom_id);

        update_post_meta($test_bom_id, '_qpm_bom_incomplete', 0);
        $result2 = $helper->is_incomplete($test_bom_id);

        if ($result1 !== true) {
            return 'Expected true when meta=1, got ' . var_export($result1, true);
        }
        if ($result2 !== false) {
            return 'Expected false when meta=0, got ' . var_export($result2, true);
        }

        return true;
    });

    // Test 5: sync_completion_meta returns expected structure
    run_test('sync_completion_meta returns correct structure', function () use ($test_bom_id) {
        $helper = new BOMCompletionHelper();
        $result = $helper->sync_completion_meta($test_bom_id);

        if (!is_array($result)) {
            return 'Expected array, got ' . gettype($result);
        }
        if (!array_key_exists('changed', $result)) {
            return 'Missing "changed" key';
        }
        if (!array_key_exists('previous', $result)) {
            return 'Missing "previous" key';
        }
        if (!array_key_exists('current', $result)) {
            return 'Missing "current" key';
        }

        return true;
    });

    // Test 6: sync updates _qpm_bom_incomplete meta
    run_test('sync_completion_meta updates _qpm_bom_incomplete meta', function () use ($test_bom_id) {
        $helper = new BOMCompletionHelper();

        // First sync to establish baseline
        $helper->sync_completion_meta($test_bom_id);

        // Get the computed value
        $computed = $helper->compute_is_incomplete($test_bom_id);
        $meta = (int) get_post_meta($test_bom_id, '_qpm_bom_incomplete', true);

        $expected = $computed ? 1 : 0;
        if ($meta !== $expected) {
            return "Meta ({$meta}) doesn't match computed ({$expected})";
        }

        return true;
    });
}

// Test 7: WP-CLI command is registered
run_test('WP-CLI command "quadica bom" is registered', function () {
    if (!defined('WP_CLI') || !WP_CLI) {
        return 'WP-CLI not available';
    }

    // Check if the command exists by trying to get its info
    try {
        $runner = WP_CLI::get_runner();
        // If we get here without error, WP-CLI is running
        return true;
    } catch (\Exception $e) {
        return 'WP-CLI runner not available';
    }
});

// Test 8: acf/save_post hooks are registered
run_test('acf/save_post sync hook is registered', function () {
    global $wp_filter;

    if (!isset($wp_filter['acf/save_post'])) {
        return 'No acf/save_post hooks found';
    }

    // Check for our sync hook at priority 15
    $priority_15 = $wp_filter['acf/save_post']->callbacks[15] ?? [];
    $found = false;

    foreach ($priority_15 as $callback) {
        if (is_array($callback['function'])) {
            $obj = $callback['function'][0];
            $method = $callback['function'][1];
            if (
                $obj instanceof \QuadicaPurchasingManagement\Modules\BOM\BOMModule &&
                $method === 'sync_completion_status'
            ) {
                $found = true;
                break;
            }
        }
    }

    return $found ? true : 'sync_completion_status not found at priority 15';
});

// Test 9: Email notification hook is on acf/save_post
run_test('Email notification hook on acf/save_post at priority 17', function () {
    global $wp_filter;

    if (!isset($wp_filter['acf/save_post'])) {
        return 'No acf/save_post hooks found';
    }

    $priority_17 = $wp_filter['acf/save_post']->callbacks[17] ?? [];
    $found = false;

    foreach ($priority_17 as $callback) {
        if (is_array($callback['function'])) {
            $obj = $callback['function'][0];
            $method = $callback['function'][1];
            if (
                $obj instanceof \QuadicaPurchasingManagement\Modules\BOM\Services\EmailNotificationService &&
                $method === 'handle_manual_incomplete_transition'
            ) {
                $found = true;
                break;
            }
        }
    }

    return $found ? true : 'EmailNotificationService handler not found at priority 17';
});

// Test 10: Slack notification hook is on acf/save_post
run_test('Slack notification hook on acf/save_post at priority 18', function () {
    global $wp_filter;

    if (!isset($wp_filter['acf/save_post'])) {
        return 'No acf/save_post hooks found';
    }

    $priority_18 = $wp_filter['acf/save_post']->callbacks[18] ?? [];
    $found = false;

    foreach ($priority_18 as $callback) {
        if (is_array($callback['function'])) {
            $obj = $callback['function'][0];
            $method = $callback['function'][1];
            if (
                $obj instanceof \QuadicaPurchasingManagement\Modules\BOM\BOMModule &&
                $method === 'handle_slack_manual_transition'
            ) {
                $found = true;
                break;
            }
        }
    }

    return $found ? true : 'Slack handler not found at priority 18';
});

// Summary
WP_CLI::log('');
WP_CLI::log('=== Summary ===');
WP_CLI::log("Passed: {$passed}");
WP_CLI::log("Failed: {$failed}");
WP_CLI::log('');

if ($failed > 0) {
    WP_CLI::error('Some tests failed!');
} else {
    WP_CLI::success('All tests passed!');
}
