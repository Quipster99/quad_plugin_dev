<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/TestHarness.php';
}

namespace Tests\Unit\Purchasing {

require_once dirname(__DIR__, 3) . '/wp-content/plugins/quadica-purchasing-management/includes/autoloader.php';

use PHPUnit\Framework\TestCase;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\CandidateRepository;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderWorkflow;
use QuadicaPurchasingManagement\Services\DatabaseService;
use QuadicaPurchasingManagement\Services\LoggingService;

final class PurchaseOrderWorkflowTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['qpm_posts'] = [];
        $GLOBALS['qpm_post_meta'] = [];
        $GLOBALS['qpm_stock_monitor_time'] = 1_720_000_000;
        $GLOBALS['qpm_test_transients'] = [];
        $GLOBALS['qpm_action_scheduler'] = [];
        $GLOBALS['qpm_scheduled_events'] = [];
        $GLOBALS['wpdb'] = new FakeWpdb();
    }

    public function test_generate_from_candidate_creates_purchase_order(): void {
        $manager = $this->getMockBuilder(PurchaseOrderManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['mark_candidate_generated'])
            ->getMock();
        $manager->expects($this->exactly(2))->method('mark_candidate_generated');

        $candidate_id = wp_insert_post([
            'post_title' => 'Vendor Candidate',
            'post_type' => 'quad_po_candidate',
            'post_status' => 'publish',
        ]);

        update_post_meta($candidate_id, '_qpm_candidate_vendor', 'digikey');
        update_post_meta($candidate_id, '_qpm_candidate_items', [
            [
                'sku' => 'ABC-123',
                'required_quantity' => 5,
            ],
            [
                'sku' => 'XYZ-999',
                'required_quantity' => 3,
            ],
        ]);

        $workflow = new PurchaseOrderWorkflow(
            $manager,
            new CandidateRepository(),
            new DatabaseService(),
            new WorkflowLogger()
        );

        $po_id = $workflow->generate_from_candidate($candidate_id);

        $this->assertGreaterThan(0, $po_id);
        $this->assertSame('draft', $GLOBALS['qpm_posts'][$candidate_id]['post_status']);
        $this->assertSame('generated', get_post_meta($candidate_id, '_qpm_candidate_status', true));
        $this->assertSame('generated', get_post_meta($po_id, '_qpm_po_status', true));
        $this->assertNotEmpty(get_post_meta($po_id, '_qpm_po_pdf', true));
    }

    public function test_receive_items_records_receipts(): void {
        $manager = $this->getMockBuilder(PurchaseOrderManager::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['mark_candidate_generated'])
            ->getMock();

        $workflow = new PurchaseOrderWorkflow(
            $manager,
            new CandidateRepository(),
            new DatabaseService(),
            new WorkflowLogger()
        );

        $po_id = wp_insert_post([
            'post_title' => 'PO Example',
            'post_type' => 'quad_purchase_order',
            'post_status' => 'publish',
        ]);

        $workflow->receive_items($po_id, [
            ['sku' => 'ABC-123', 'quantity' => 4],
        ]);

        $receipts = get_post_meta($po_id, '_qpm_po_receipts', true);
        $this->assertIsArray($receipts);
        $this->assertSame('ABC-123', $receipts[0]['sku']);
        $this->assertSame(4.0, $receipts[0]['quantity']);
    }
}

final class WorkflowLogger extends LoggingService {
    /** @var array<int, string> */
    public array $messages = [];

    public function info(string $message): void {
        $this->messages[] = $message;
    }
}

final class FakeWpdb {
    public string $prefix = 'wp_';

    /** @var array<int, array<string, mixed>> */
    public array $inserted = [];

    public function prepare($query, $value) {
        return str_replace('%s', "'" . addslashes($value) . "'", $query);
    }

    public function get_var($query) {
        if (str_contains($query, 'SHOW TABLES LIKE')) {
            return 'wp_quad_purchasing_log';
        }

        return null;
    }

    public function get_results($query, $output = ARRAY_A) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        return [
            ['Field' => 'event_type'],
            ['Field' => 'payload'],
            ['Field' => 'created_at'],
        ];
    }

    public function insert($table, $data, $format) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
        $this->inserted[] = ['table' => $table, 'data' => $data];
        return true;
    }
}

}
