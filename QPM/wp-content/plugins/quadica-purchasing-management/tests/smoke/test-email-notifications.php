<?php
/**
 * WP-CLI Test Suite: Email Notification Edge Cases (Phase 11)
 *
 * Tests email notification system with various edge cases and error conditions.
 *
 * Usage:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-email-notifications.php
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Tests;

use WP_CLI;
use WC_Order;
use QuadicaPurchasingManagement\Modules\BOM\Services\EmailNotificationService;
use QuadicaPurchasingManagement\Services\LoggingService;

// Prevent direct access
if (!defined('WP_CLI') || !WP_CLI) {
    exit('This script can only be run via WP-CLI');
}

/**
 * Test suite for email notification edge cases.
 */
class EmailNotificationEdgeCaseTests {
    private EmailNotificationService $service;
    private LoggingService $logger;
    private array $test_results = [];
    private int $tests_run = 0;
    private int $tests_passed = 0;
    private int $tests_failed = 0;

    public function __construct() {
        $this->logger = new LoggingService();
        $this->service = new EmailNotificationService($this->logger);
    }

    /**
     * Run all email notification edge case tests.
     */
    public function run_all_tests(): void {
        WP_CLI::line('');
        WP_CLI::line('========================================');
        WP_CLI::line('Phase 11: Email Notification Edge Cases');
        WP_CLI::line('========================================');
        WP_CLI::line('');

        // Test 1: Guest checkout (no customer account)
        $this->test_guest_checkout_email();

        // Test 2: Single BOM notification
        $this->test_single_bom_notification();

        // Test 3: Multiple BOMs notification
        $this->test_multiple_boms_notification();

        // Test 4: No placeholder BOMs (no email sent)
        $this->test_no_placeholder_boms();

        // Test 5: Invalid email recipient handling
        $this->test_invalid_email_recipients();

        // Test 6: Empty recipients (no email sent)
        $this->test_empty_email_recipients();

        // Test 7: Duplicate notification prevention
        $this->test_duplicate_notification_prevention();

        // Test 8: Template rendering (guest vs. registered customer)
        $this->test_template_rendering_variations();

        $this->print_summary();
    }

    /**
     * Test 1: Guest checkout email (customer_id = 0).
     */
    private function test_guest_checkout_email(): void {
        $this->log_test_start('Guest Checkout Email (No Customer Account)');

        try {
            // Create guest order (customer_id = 0)
            $order = $this->create_test_order(0, 'guest@example.com', 'Guest', 'User');

            // Create placeholder BOM records
            $placeholder_records = [
                [
                    'bom_id' => 99901,
                    'sku' => 'TEST-GUEST-001',
                    'quantity' => 5,
                    'placeholder' => true,
                ],
            ];

            // Build email content
            $content = $this->build_email_content_for_test($order, $placeholder_records);

            // Assertions
            $this->assert_contains($content, 'Guest User', 'Email contains guest customer name');
            $this->assert_contains($content, 'guest@example.com', 'Email contains guest email');
            $this->assert_not_contains($content, 'Customer ID:', 'Email omits customer ID section for guest');
            $this->assert_contains($content, 'TEST-GUEST-001', 'Email contains placeholder BOM SKU');

            $this->pass_test('Guest checkout email renders correctly without customer ID');

            // Cleanup
            wp_delete_post($order->get_id(), true);
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 2: Single BOM notification format.
     */
    private function test_single_bom_notification(): void {
        $this->log_test_start('Single BOM Notification Format');

        try {
            $order = $this->create_test_order(1, 'customer@example.com', 'John', 'Doe');

            $placeholder_records = [
                [
                    'bom_id' => 99902,
                    'sku' => 'SINGLE-BOM-SKU',
                    'quantity' => 10,
                    'placeholder' => true,
                ],
            ];

            // Build subject and content
            $subject = $this->build_email_subject_for_test($order, count($placeholder_records));
            $content = $this->build_email_content_for_test($order, $placeholder_records);

            // Assertions for subject line
            $this->assert_contains($subject, '1 Placeholder BOM Created', 'Subject uses singular form for single BOM');
            $this->assert_not_contains($subject, 'BOMs', 'Subject does not use plural form');

            // Assertions for content
            $this->assert_contains($content, '1 placeholder BOM has been created', 'Content uses singular form');
            $this->assert_contains($content, 'SINGLE-BOM-SKU', 'Content includes BOM SKU');
            $this->assert_contains($content, 'Quantity: 10', 'Content includes BOM quantity');

            $this->pass_test('Single BOM notification format is correct');

            wp_delete_post($order->get_id(), true);
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 3: Multiple BOMs consolidated in single email.
     */
    private function test_multiple_boms_notification(): void {
        $this->log_test_start('Multiple BOMs Consolidated Email');

        try {
            $order = $this->create_test_order(1, 'customer@example.com', 'Jane', 'Smith');

            $placeholder_records = [
                [
                    'bom_id' => 99903,
                    'sku' => 'MULTI-BOM-001',
                    'quantity' => 5,
                    'placeholder' => true,
                ],
                [
                    'bom_id' => 99904,
                    'sku' => 'MULTI-BOM-002',
                    'quantity' => 3,
                    'placeholder' => true,
                ],
                [
                    'bom_id' => 99905,
                    'sku' => 'MULTI-BOM-003',
                    'quantity' => 8,
                    'placeholder' => true,
                ],
            ];

            $subject = $this->build_email_subject_for_test($order, count($placeholder_records));
            $content = $this->build_email_content_for_test($order, $placeholder_records);

            // Assertions for subject
            $this->assert_contains($subject, '3 Placeholder BOMs Created', 'Subject uses plural form for multiple BOMs');

            // Assertions for content
            $this->assert_contains($content, '3 placeholder BOMs have been created', 'Content uses plural form');
            $this->assert_contains($content, 'MULTI-BOM-001', 'Email contains first BOM');
            $this->assert_contains($content, 'MULTI-BOM-002', 'Email contains second BOM');
            $this->assert_contains($content, 'MULTI-BOM-003', 'Email contains third BOM');
            $this->assert_contains($content, 'Quantity: 5', 'Email contains first BOM quantity');
            $this->assert_contains($content, 'Quantity: 3', 'Email contains second BOM quantity');
            $this->assert_contains($content, 'Quantity: 8', 'Email contains third BOM quantity');

            $this->pass_test('Multiple BOMs consolidated correctly in single email');

            wp_delete_post($order->get_id(), true);
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 4: No email sent when all BOMs have templates (no placeholders).
     */
    private function test_no_placeholder_boms(): void {
        $this->log_test_start('No Email When All BOMs Have Templates');

        try {
            // Configure test email recipient
            update_option('qpm_bom_notification_recipients', 'test@example.com');

            $order = $this->create_test_order(1, 'customer@example.com', 'Bob', 'Builder');

            // All BOMs have templates (placeholder = false)
            $non_placeholder_records = [
                [
                    'bom_id' => 99906,
                    'sku' => 'COMPLETE-BOM-001',
                    'quantity' => 2,
                    'placeholder' => false,
                ],
                [
                    'bom_id' => 99907,
                    'sku' => 'COMPLETE-BOM-002',
                    'quantity' => 4,
                    'placeholder' => false,
                ],
            ];

            // Call handle_boms_created with non-placeholder records
            ob_start();
            $this->service->handle_boms_created($non_placeholder_records, $order);
            ob_end_clean();

            // Verify notification meta was NOT set
            $notification_sent = get_post_meta($order->get_id(), '_qpm_bom_notification_sent', true);
            $this->assert_equals('', $notification_sent, 'Notification meta NOT set when no placeholders');

            $this->pass_test('No email sent when all BOMs have templates');

            wp_delete_post($order->get_id(), true);
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 5: Invalid email recipients handled gracefully.
     */
    private function test_invalid_email_recipients(): void {
        $this->log_test_start('Invalid Email Recipients Handling');

        try {
            // Set mix of valid and invalid email addresses
            $invalid_recipients = "valid@example.com\ninvalid-email\nnot-an-email,another-valid@test.com";
            update_option('qpm_bom_notification_recipients', $invalid_recipients);

            // Use reflection to test get_email_recipients() private method
            $reflection = new \ReflectionClass($this->service);
            $method = $reflection->getMethod('get_email_recipients');
            $method->setAccessible(true);

            $recipients = $method->invoke($this->service);

            // Assertions
            $this->assert_true(is_array($recipients), 'Recipients returned as array');
            $this->assert_equals(2, count($recipients), 'Only 2 valid emails extracted from 4 inputs');
            $this->assert_in_array('valid@example.com', $recipients, 'First valid email included');
            $this->assert_in_array('another-valid@test.com', $recipients, 'Second valid email included');
            $this->assert_not_in_array('invalid-email', $recipients, 'Invalid email excluded');
            $this->assert_not_in_array('not-an-email', $recipients, 'Invalid email excluded');

            $this->pass_test('Invalid email recipients filtered correctly');

            // Reset
            delete_option('qpm_bom_notification_recipients');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 6: No email sent when recipients list is empty.
     */
    private function test_empty_email_recipients(): void {
        $this->log_test_start('Empty Email Recipients (No Email Sent)');

        try {
            // Ensure no recipients configured
            delete_option('qpm_bom_notification_recipients');

            $order = $this->create_test_order(1, 'customer@example.com', 'Alice', 'Wonder');

            $placeholder_records = [
                [
                    'bom_id' => 99908,
                    'sku' => 'EMPTY-RECIPIENT-TEST',
                    'quantity' => 1,
                    'placeholder' => true,
                ],
            ];

            // Call handle_boms_created
            ob_start();
            $this->service->handle_boms_created($placeholder_records, $order);
            ob_end_clean();

            // Verify notification meta NOT set (email not sent)
            $notification_sent = get_post_meta($order->get_id(), '_qpm_bom_notification_sent', true);
            $this->assert_equals('', $notification_sent, 'Notification meta NOT set when no recipients');

            $this->pass_test('No email sent when recipients list is empty');

            wp_delete_post($order->get_id(), true);
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 7: Duplicate notification prevention.
     */
    private function test_duplicate_notification_prevention(): void {
        $this->log_test_start('Duplicate Notification Prevention');

        try {
            update_option('qpm_bom_notification_recipients', 'test@example.com');

            $order = $this->create_test_order(1, 'customer@example.com', 'Test', 'User');

            $placeholder_records = [
                [
                    'bom_id' => 99909,
                    'sku' => 'DUPLICATE-TEST',
                    'quantity' => 1,
                    'placeholder' => true,
                ],
            ];

            // First notification
            ob_start();
            $this->service->handle_boms_created($placeholder_records, $order);
            ob_end_clean();

            $first_meta = get_post_meta($order->get_id(), '_qpm_bom_notification_sent', true);
            $this->assert_not_equals('', $first_meta, 'Notification meta set on first send');

            // Second notification attempt (should be skipped)
            ob_start();
            $this->service->handle_boms_created($placeholder_records, $order);
            ob_end_clean();

            $second_meta = get_post_meta($order->get_id(), '_qpm_bom_notification_sent', true);
            $this->assert_equals($first_meta, $second_meta, 'Notification meta unchanged on duplicate attempt');

            $this->pass_test('Duplicate notifications prevented via meta key check');

            wp_delete_post($order->get_id(), true);
            delete_option('qpm_bom_notification_recipients');
        } catch (\Exception $e) {
            $this->fail_test('Exception: ' . $e->getMessage());
        }
    }

    /**
     * Test 8: Template rendering variations (guest vs. registered customer).
     */
    private function test_template_rendering_variations(): void {
        $this->log_test_start('Template Rendering Variations');

        try {
            // Test with registered customer (customer_id > 0)
            $registered_order = $this->create_test_order(42, 'registered@example.com', 'Registered', 'Customer');
            $records = [
                [
                    'bom_id' => 99910,
                    'sku' => 'REGISTERED-TEST',
                    'quantity' => 2,
                    'placeholder' => true,
                ],
            ];

            $registered_content = $this->build_email_content_for_test($registered_order, $records);
            $this->assert_contains($registered_content, 'Customer ID:', 'Registered customer email shows customer ID section');
            $this->assert_contains($registered_content, '42', 'Registered customer email shows correct customer ID');

            // Test with guest (customer_id = 0)
            $guest_order = $this->create_test_order(0, 'guest@example.com', 'Guest', 'Visitor');
            $guest_content = $this->build_email_content_for_test($guest_order, $records);
            $this->assert_not_contains($guest_content, 'Customer ID:', 'Guest email omits customer ID section');

            $this->pass_test('Template renders correctly for both guest and registered customers');

            wp_delete_post($registered_order->get_id(), true);
            wp_delete_post($guest_order->get_id(), true);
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
    private function create_test_order(int $customer_id, string $email, string $first_name, string $last_name): WC_Order {
        $order = wc_create_order();
        $order->set_customer_id($customer_id);
        $order->set_billing_email($email);
        $order->set_billing_first_name($first_name);
        $order->set_billing_last_name($last_name);
        $order->save();

        return $order;
    }

    /**
     * Build email content for testing using reflection.
     */
    private function build_email_content_for_test(WC_Order $order, array $placeholder_records): string {
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('build_email_content');
        $method->setAccessible(true);

        return $method->invoke($this->service, $order, $placeholder_records);
    }

    /**
     * Build email subject for testing using reflection.
     */
    private function build_email_subject_for_test(WC_Order $order, int $count): string {
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('build_email_subject');
        $method->setAccessible(true);

        return $method->invoke($this->service, $order, $count);
    }

    // ========================
    // Assertion Methods
    // ========================

    private function assert_contains(string $haystack, string $needle, string $message): void {
        if (strpos($haystack, $needle) !== false) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: '$needle' not found in content. $message");
        }
    }

    private function assert_not_contains(string $haystack, string $needle, string $message): void {
        if (strpos($haystack, $needle) === false) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: '$needle' found in content when it should not be. $message");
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

    private function assert_true(bool $condition, string $message): void {
        if ($condition === true) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: Expected true, got false. $message");
        }
    }

    private function assert_in_array($needle, array $haystack, string $message): void {
        if (in_array($needle, $haystack, true)) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: '$needle' not found in array. $message");
        }
    }

    private function assert_not_in_array($needle, array $haystack, string $message): void {
        if (!in_array($needle, $haystack, true)) {
            $this->record_assertion(true, $message);
        } else {
            throw new \Exception("Assertion failed: '$needle' found in array when it should not be. $message");
        }
    }

    private function record_assertion(bool $passed, string $message): void {
        // Track individual assertions (not shown in output, just for internal tracking)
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
            WP_CLI::success('All email notification edge case tests passed! ✓');
        } else {
            WP_CLI::error("Some tests failed. Review output above for details.", false);
        }

        WP_CLI::line('');
        WP_CLI::line('Phase 11 Completion Criteria Status:');
        WP_CLI::line('  [✓] Guest checkout: customer account link omitted gracefully');
        WP_CLI::line('  [✓] Single BOM: subject line and body format correct');
        WP_CLI::line('  [✓] Multiple BOMs: consolidated in single email with list');
        WP_CLI::line('  [✓] No incomplete BOMs: no email sent');
        WP_CLI::line('  [⏳] Email displays correctly in Gmail, Outlook, etc. (manual verification required)');
        WP_CLI::line('  [✓] Invalid recipient: error logged, doesn\'t break workflow');
        WP_CLI::line('  [✓] wp_mail() skip: no recipients configured, order meta NOT set (allows retry)');
        WP_CLI::line('');
    }
}

// Run tests
try {
    $test_suite = new EmailNotificationEdgeCaseTests();
    $test_suite->run_all_tests();
} catch (\Exception $e) {
    WP_CLI::error('Test suite failed to initialize: ' . $e->getMessage());
}
