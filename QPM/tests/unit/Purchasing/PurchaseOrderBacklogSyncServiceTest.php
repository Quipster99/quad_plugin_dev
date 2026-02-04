<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/TestHarness.php';

    if (!function_exists('get_post_type')) {
        function get_post_type($post_id) {
            return $GLOBALS['qpm_test_post_types'][$post_id] ?? '';
        }
    }

    if (!function_exists('get_field')) {
        function get_field($field_key, $post_id, $format_value = true) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            return $GLOBALS['qpm_test_acf'][$post_id]['current'] ?? [];
        }
    }

    if (!function_exists('get_post_meta')) {
        function get_post_meta($post_id, $key, $single = false) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            $value = $GLOBALS['qpm_test_meta'][$post_id][$key] ?? [];
            if ($single && is_array($value)) {
                return $value;
            }

            return $value;
        }
    }
}

namespace Tests\Unit\Purchasing {

require_once dirname(__DIR__, 3) . '/wp-content/plugins/quadica-purchasing-management/includes/autoloader.php';

use PHPUnit\Framework\TestCase;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderBacklogSyncService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuStoreInterface;

final class PurchaseOrderBacklogSyncServiceTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['qpm_test_post_types'] = [];
        $GLOBALS['qpm_test_acf'] = [];
        $GLOBALS['qpm_test_meta'] = [];
        $GLOBALS['qpm_test_actions'] = [];
        $GLOBALS['qpm_test_deleted_posts'] = [];
        $GLOBALS['qpm_test_redirect'] = null;
        $GLOBALS['qpm_test_is_admin'] = false;
        $GLOBALS['qpm_test_doing_ajax'] = false;
    }

    public function test_reducing_order_quantity_returns_to_backlog(): void {
        $post_id = 501;
        $GLOBALS['qpm_test_post_types'][$post_id] = 'quad_purchase_order';

        $store = new ArrayRequiredSkuStore();
        $manager = new RequiredSkuManager($store);
        $service = new PurchaseOrderBacklogSyncService($manager);

        // Existing order qty: 120 units
        $GLOBALS['qpm_test_acf'][$post_id]['current'] = [
            ['sku' => 'RES-10K', 'order_qty' => 120],
        ];
        $service->capture_original_quantities($post_id);

        // New order qty reduced to 90 → backlog should gain 30 units
        $GLOBALS['qpm_test_acf'][$post_id]['current'] = [
            ['sku' => 'RES-10K', 'order_qty' => 90],
        ];
        $service->sync_backlog_on_save($post_id);

        $record = $store->find('RES-10K');
        $this->assertNotNull($record);
        $this->assertSame(30, $record['required_quantity']);
    }

    public function test_increasing_order_quantity_reduces_backlog_when_available(): void {
        $post_id = 777;
        $GLOBALS['qpm_test_post_types'][$post_id] = 'quad_purchase_order';

        $store = new ArrayRequiredSkuStore([
            'CAP-22' => [
                'sku' => 'CAP-22',
                'required_quantity' => 40,
            ],
        ]);
        $manager = new RequiredSkuManager($store);
        $service = new PurchaseOrderBacklogSyncService($manager);

        // Original PO ordered 15 units
        $GLOBALS['qpm_test_acf'][$post_id]['current'] = [
            ['sku' => 'CAP-22', 'order_qty' => 15],
        ];
        $service->capture_original_quantities($post_id);

        // Increase order qty to 30 → backlog reduced by 15 (down to 25 remaining)
        $GLOBALS['qpm_test_acf'][$post_id]['current'] = [
            ['sku' => 'CAP-22', 'order_qty' => 30],
        ];
        $service->sync_backlog_on_save($post_id);

        $record = $store->find('CAP-22');
        $this->assertNotNull($record);
        $this->assertSame(25, $record['required_quantity']);
    }

    public function test_deleting_last_sku_triggers_po_deletion(): void {
        $post_id = 888;
        $GLOBALS['qpm_test_post_types'][$post_id] = 'quad_purchase_order';

        $store = new ArrayRequiredSkuStore();
        $manager = new RequiredSkuManager($store);
        $service = new PurchaseOrderBacklogSyncService($manager);

        // Original PO had one SKU with order qty 12
        $GLOBALS['qpm_test_acf'][$post_id]['current'] = [
            ['sku' => 'IC-555', 'order_qty' => 12],
        ];
        $service->capture_original_quantities($post_id);

        // After edit, all rows removed
        $GLOBALS['qpm_test_acf'][$post_id]['current'] = [];
        $service->sync_backlog_on_save($post_id);

        $record = $store->find('IC-555');
        $this->assertNotNull($record);
        $this->assertSame(12, $record['required_quantity']);

        $this->assertSame(1, count($GLOBALS['qpm_test_deleted_posts']));
        $this->assertSame($post_id, $GLOBALS['qpm_test_deleted_posts'][0]['post_id']);
    }
}

final class ArrayRequiredSkuStore implements RequiredSkuStoreInterface {
    /** @var array<string, array<string, mixed>> */
    private array $records = [];

    public function __construct(array $seed = []) {
        foreach ($seed as $sku => $payload) {
            $index = strtolower((string) $sku);
            $this->records[$index] = array_merge([
                'post_id' => random_int(1, 9999),
                'sku' => strtoupper((string) $sku),
                'required_quantity' => (int) ($payload['required_quantity'] ?? 0),
                'po_candidate_id' => $payload['po_candidate_id'] ?? null,
            ], $payload);
        }
    }

    public function find(string $sku): ?array {
        return $this->records[strtolower($sku)] ?? null;
    }

    public function save(array $payload): int {
        $sku = strtolower((string) ($payload['sku'] ?? ''));
        if ($sku === '') {
            return 0;
        }

        $existing = $this->records[$sku]['post_id'] ?? random_int(1, 9999);
        $this->records[$sku] = [
            'post_id' => $existing,
            'sku' => strtoupper($sku),
            'required_quantity' => (int) ($payload['required_quantity'] ?? 0),
            'po_candidate_id' => $payload['po_candidate_id'] ?? ($this->records[$sku]['po_candidate_id'] ?? null),
        ];

        return $existing;
    }

    public function delete(string $sku): void {
        unset($this->records[strtolower($sku)]);
    }

    public function all(): array {
        return $this->records;
    }
}

}
