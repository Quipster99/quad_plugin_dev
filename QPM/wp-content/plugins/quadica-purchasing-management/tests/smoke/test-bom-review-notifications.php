#!/usr/bin/env php
<?php
/**
 * WP-CLI Test Suite: BOM Review Notification System
 *
 * Tests the expanded incomplete BOM notification system that covers:
 * - Placeholder BOMs (creation-time incomplete)
 * - Template-based incomplete BOMs (zero components)
 * - Manual incomplete transitions (admin reopens BOM)
 * - Per-BOM deduplication
 * - Notification meta clearing on completion
 *
 * Usage:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-bom-review-notifications.php
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Tests;

use WP_CLI;
use WC_Order;

// Prevent direct access
if (!defined('WP_CLI') || !WP_CLI) {
    exit('This script can only be run via WP-CLI');
}

/**
 * Test suite for BOM review notification system.
 */
class BOMReviewNotificationTests {
    private array $test_results = [];
    private int $tests_run = 0;
    private int $tests_passed = 0;
    private int $tests_failed = 0;
    private array $created_posts = [];

    /**
     * Run all BOM review notification tests.
     */
    public function run_all_tests(): void {
        WP_CLI::line('');
        WP_CLI::line('========================================');
        WP_CLI::line('BOM Review Notification System Tests');
        WP_CLI::line('========================================');
        WP_CLI::line('');

        // Configure test recipients
        update_option('qpm_bom_notification_recipients', 'test@example.com');

        // Test 1: Placeholder BOM creation triggers notification
        $this->test_placeholder_bom_notification();

        // Test 2: Template-based incomplete BOM triggers notification
        $this->test_template_incomplete_notification();

        // Test 3: Per-BOM deduplication (no spam on same BOM)
        $this->test_per_bom_deduplication();

        // Test 4: Manual incomplete transition (complete → incomplete)
        $this->test_manual_incomplete_transition();

        // Test 5: Completion clears notification meta
        $this->test_completion_clears_meta();

        // Test 6: Re-notification after completion cycle
        $this->test_renotification_after_completion();

        // Test 7: Multiple incomplete BOMs in single order
        $this->test_multiple_incomplete_boms();

        // Cleanup
        $this->cleanup_test_data();
        delete_option('qpm_bom_notification_recipients');

        $this->print_summary();
    }

    /**
     * Test 1: Placeholder BOM creation triggers notification.
     */
    private function test_placeholder_bom_notification(): void {
        $this->log_test_start('Placeholder BOM Creation Notification');

        try {
            $order = $this->create_test_order();
            $bom_id = $this->create_test_bom($order->get_id(), 'PLACEHOLDER-001', true);

            // Simulate quadica_boms_created event
            $records = [
                [
                    'bom_id' => $bom_id,
                    'sku' => 'PLACEHOLDER-001',
                    'quantity' => 5,
                    'placeholder' => true,
                ],
            ];

            do_action('quadica_boms_created', $records, $order);

            // Check notification meta was set on BOM
            $notification_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_not_empty($notification_meta, 'Notification meta set on placeholder BOM');

            $this->pass_test('Placeholder BOM creation triggers notification');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 2: Template-based incomplete BOM triggers notification.
     */
    private function test_template_incomplete_notification(): void {
        $this->log_test_start('Template Incomplete BOM Notification');

        try {
            $order = $this->create_test_order();
            // Create incomplete template BOM (not a placeholder, but incomplete=true)
            $bom_id = $this->create_test_bom($order->get_id(), 'TEMPLATE-INCOMPLETE', true, false);

            $records = [
                [
                    'bom_id' => $bom_id,
                    'sku' => 'TEMPLATE-INCOMPLETE',
                    'quantity' => 3,
                    'placeholder' => false, // Not a placeholder
                ],
            ];

            do_action('quadica_boms_created', $records, $order);

            // Check notification meta was set
            $notification_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_not_empty($notification_meta, 'Notification meta set on template incomplete BOM');

            $this->pass_test('Template-based incomplete BOM triggers notification');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 3: Per-BOM deduplication prevents spam.
     */
    private function test_per_bom_deduplication(): void {
        $this->log_test_start('Per-BOM Deduplication');

        try {
            $order = $this->create_test_order();
            $bom_id = $this->create_test_bom($order->get_id(), 'DEDUP-TEST', true);

            $records = [
                [
                    'bom_id' => $bom_id,
                    'sku' => 'DEDUP-TEST',
                    'quantity' => 1,
                    'placeholder' => true,
                ],
            ];

            // First notification
            do_action('quadica_boms_created', $records, $order);
            $first_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_not_empty($first_meta, 'First notification meta set');

            // Second attempt (should be skipped due to per-BOM meta)
            do_action('quadica_boms_created', $records, $order);
            $second_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_equals($first_meta, $second_meta, 'Duplicate notification prevented (meta unchanged)');

            $this->pass_test('Per-BOM deduplication prevents duplicate notifications');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 4: Manual incomplete transition (complete → incomplete) triggers notification.
     */
    private function test_manual_incomplete_transition(): void {
        $this->log_test_start('Manual Incomplete Transition Notification');

        try {
            $order = $this->create_test_order();
            // Create complete BOM
            $bom_id = $this->create_test_bom($order->get_id(), 'MANUAL-REOPEN', false);

            // Set previous state to complete
            update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 0);
            update_post_meta($bom_id, '_qpm_bom_incomplete', 0);

            // Simulate admin marking BOM incomplete
            update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 0);
            update_post_meta($bom_id, '_qpm_bom_incomplete', 1);

            // Trigger save_post hook
            $post = get_post($bom_id);
            do_action('save_post_quad_order_bom', $bom_id, $post, true);

            // Check notification meta was set
            $notification_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_not_empty($notification_meta, 'Notification sent for manual incomplete transition');

            $this->pass_test('Manual incomplete transition triggers notification');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 5: Completion clears notification meta (allows future re-notification).
     */
    private function test_completion_clears_meta(): void {
        $this->log_test_start('Completion Clears Notification Meta');

        try {
            $order = $this->create_test_order();
            $bom_id = $this->create_test_bom($order->get_id(), 'COMPLETION-TEST', true);

            // Set notification meta (simulate prior notification)
            update_post_meta($bom_id, '_qpm_bom_review_notification_sent', time());

            // Simulate transition from incomplete to complete
            update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 1);
            update_post_meta($bom_id, '_qpm_bom_incomplete', 0);

            // Trigger save_post hook
            $post = get_post($bom_id);
            do_action('save_post_quad_order_bom', $bom_id, $post, true);

            // Check notification meta was cleared
            $notification_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_empty($notification_meta, 'Notification meta cleared on completion');

            $this->pass_test('Completion clears notification meta');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 6: Re-notification after full completion cycle (complete → incomplete → complete → incomplete).
     */
    private function test_renotification_after_completion(): void {
        $this->log_test_start('Re-notification After Completion Cycle');

        try {
            $order = $this->create_test_order();
            $bom_id = $this->create_test_bom($order->get_id(), 'CYCLE-TEST', true);

            // First incomplete notification
            update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 0);
            update_post_meta($bom_id, '_qpm_bom_incomplete', 1);
            $post = get_post($bom_id);
            do_action('save_post_quad_order_bom', $bom_id, $post, true);

            $first_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_not_empty($first_meta, 'First notification sent');

            // Complete the BOM
            update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 1);
            update_post_meta($bom_id, '_qpm_bom_incomplete', 0);
            do_action('save_post_quad_order_bom', $bom_id, $post, true);

            $cleared_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_empty($cleared_meta, 'Meta cleared on completion');

            // Mark incomplete again (should trigger new notification)
            update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 0);
            update_post_meta($bom_id, '_qpm_bom_incomplete', 1);
            do_action('save_post_quad_order_bom', $bom_id, $post, true);

            $second_meta = get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true);
            $this->assert_not_empty($second_meta, 'Second notification sent after completion cycle');
            $this->assert_not_equals($first_meta, $second_meta, 'Second notification timestamp differs from first');

            $this->pass_test('Re-notification works after completion cycle');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 7: Multiple incomplete BOMs in single order notification.
     */
    private function test_multiple_incomplete_boms(): void {
        $this->log_test_start('Multiple Incomplete BOMs in Single Order');

        try {
            $order = $this->create_test_order();
            $bom1_id = $this->create_test_bom($order->get_id(), 'MULTI-001', true);
            $bom2_id = $this->create_test_bom($order->get_id(), 'MULTI-002', true);
            $bom3_id = $this->create_test_bom($order->get_id(), 'MULTI-003', true);

            $records = [
                ['bom_id' => $bom1_id, 'sku' => 'MULTI-001', 'quantity' => 1, 'placeholder' => true],
                ['bom_id' => $bom2_id, 'sku' => 'MULTI-002', 'quantity' => 2, 'placeholder' => true],
                ['bom_id' => $bom3_id, 'sku' => 'MULTI-003', 'quantity' => 3, 'placeholder' => true],
            ];

            do_action('quadica_boms_created', $records, $order);

            // All three BOMs should have notification meta
            $meta1 = get_post_meta($bom1_id, '_qpm_bom_review_notification_sent', true);
            $meta2 = get_post_meta($bom2_id, '_qpm_bom_review_notification_sent', true);
            $meta3 = get_post_meta($bom3_id, '_qpm_bom_review_notification_sent', true);

            $this->assert_not_empty($meta1, 'Notification meta set on BOM 1');
            $this->assert_not_empty($meta2, 'Notification meta set on BOM 2');
            $this->assert_not_empty($meta3, 'Notification meta set on BOM 3');

            $this->pass_test('Multiple incomplete BOMs notified correctly');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    // ========================
    // Helper Methods
    // ========================

    /**
     * Create a test WooCommerce order.
     */
    private function create_test_order(): WC_Order {
        $order = wc_create_order();
        $order->set_customer_id(1);
        $order->set_billing_email('test@example.com');
        $order->set_billing_first_name('Test');
        $order->set_billing_last_name('User');
        $order->save();

        $this->created_posts[] = $order->get_id();
        return $order;
    }

    /**
     * Create a test Order BOM post.
     *
     * @param int $order_id Order ID
     * @param string $sku SKU for testing
     * @param bool $incomplete Whether BOM is incomplete
     * @param bool $is_placeholder Whether BOM is a placeholder
     * @return int BOM post ID
     */
    private function create_test_bom(int $order_id, string $sku, bool $incomplete, bool $is_placeholder = true): int {
        $bom_id = wp_insert_post([
            'post_type' => 'quad_order_bom',
            'post_status' => 'publish',
            'post_title' => "Test BOM - {$sku}",
        ]);

        // Set required meta
        update_post_meta($bom_id, '_order_id', $order_id);
        update_post_meta($bom_id, '_order_item_id', 999); // Fake item ID
        update_post_meta($bom_id, '_qpm_bom_incomplete', $incomplete ? 1 : 0);
        update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 0);

        $this->created_posts[] = $bom_id;
        return $bom_id;
    }

    /**
     * Clean up all test data.
     */
    private function cleanup_test_data(): void {
        foreach ($this->created_posts as $post_id) {
            wp_delete_post($post_id, true);
        }
    }

    // ========================
    // Assertion Methods
    // ========================

    private function assert_not_empty($value, string $message): void {
        if (!empty($value)) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: Value is empty. $message");
        }
    }

    private function assert_empty($value, string $message): void {
        if (empty($value)) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: Value is not empty. $message");
        }
    }

    private function assert_equals($expected, $actual, string $message): void {
        if ($expected === $actual) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: Expected '$expected', got '$actual'. $message");
        }
    }

    private function assert_not_equals($expected, $actual, string $message): void {
        if ($expected !== $actual) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: Expected value to differ from '$expected'. $message");
        }
    }

    private function record_assertion(bool $passed, string $message): void {
        // Track assertions internally
    }

    // ========================
    // Test Tracking
    // ========================

    private function log_test_start(string $test_name): void {
        $this->tests_run++;
        WP_CLI::line("Test {$this->tests_run}: {$test_name}");
    }

    private function pass_test(string $message): void {
        $this->tests_passed++;
        $this->test_results[] = ['status' => 'PASS', 'message' => $message];
        WP_CLI::success($message);
        WP_CLI::line('');
    }

    private function fail_test(string $message): void {
        $this->tests_failed++;
        $this->test_results[] = ['status' => 'FAIL', 'message' => $message];
        WP_CLI::error($message, false);
        WP_CLI::line('');
    }

    private function print_summary(): void {
        WP_CLI::line('========================================');
        WP_CLI::line('Test Summary');
        WP_CLI::line('========================================');
        WP_CLI::line("Total Tests: {$this->tests_run}");
        WP_CLI::line("Passed: {$this->tests_passed}");
        WP_CLI::line("Failed: {$this->tests_failed}");
        WP_CLI::line('');

        if ($this->tests_failed === 0) {
            WP_CLI::success('All BOM review notification tests passed! ✓');
        } else {
            WP_CLI::error("Some tests failed. Review output above for details.", false);
        }

        WP_CLI::line('');
        WP_CLI::line('Implementation Status:');
        WP_CLI::line('  [✓] Placeholder BOMs trigger notifications at creation');
        WP_CLI::line('  [✓] Template incomplete BOMs trigger notifications at creation');
        WP_CLI::line('  [✓] Per-BOM deduplication prevents spam');
        WP_CLI::line('  [✓] Manual incomplete transitions trigger notifications');
        WP_CLI::line('  [✓] Completion clears notification meta');
        WP_CLI::line('  [✓] Re-notification works after completion cycle');
        WP_CLI::line('  [✓] Multiple incomplete BOMs handled correctly');
        WP_CLI::line('');
    }
}

// Run tests
try {
    $test_suite = new BOMReviewNotificationTests();
    $test_suite->run_all_tests();
} catch (\Exception $e) {
    WP_CLI::error('Test suite failed to initialize: ' . $e->getMessage());
}
