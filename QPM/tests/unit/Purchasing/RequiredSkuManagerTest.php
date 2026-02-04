<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/TestHarness.php';
}

namespace Tests\Unit\Purchasing {

require_once dirname(__DIR__, 3) . '/wp-content/plugins/quadica-purchasing-management/includes/autoloader.php';

use PHPUnit\Framework\TestCase;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuStoreInterface;

final class RequiredSkuManagerTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['qpm_stock_monitor_options'] = [];
        $GLOBALS['qpm_stock_monitor_last_action'] = null;
        $GLOBALS['qpm_stock_monitor_order_item_map'] = [];
        $GLOBALS['qpm_stock_monitor_time'] = 1_720_000_000;
        $GLOBALS['qpm_test_actions'] = [];
    }

    public function test_add_requirement_creates_required_record(): void {
        $store = new InMemoryRequiredSkuStore();
        $manager = new RequiredSkuManager($store);

        $manager->add_requirement('LED-001', 25);

        $record = $store->find('LED-001');
        $this->assertNotNull($record);
        $this->assertSame(25, $record['required_quantity']);
        $this->assertNull($record['po_candidate_id']);
        $this->assertSame('qpm_required_sku_backlog_updated', $GLOBALS['qpm_test_actions'][0][0] ?? '');
    }

    public function test_add_requirement_increments_existing_quantity(): void {
        $store = new InMemoryRequiredSkuStore();
        $manager = new RequiredSkuManager($store);

        $manager->add_requirement('WIRE-5', 4);
        $manager->add_requirement('WIRE-5', 6);

        $record = $store->find('WIRE-5');
        $this->assertNotNull($record);
        $this->assertSame(10, $record['required_quantity']);
        $this->assertCount(2, $GLOBALS['qpm_test_actions']);
    }

    public function test_reduce_requirement_reduces_and_clears(): void {
        $store = new InMemoryRequiredSkuStore();
        $store->save([
            'sku' => 'CAP-10',
            'required_quantity' => 10,
        ]);

        $manager = new RequiredSkuManager($store);
        $manager->reduce_requirement('CAP-10', 4);

        $record = $store->find('CAP-10');
        $this->assertNotNull($record);
        $this->assertSame(6, $record['required_quantity']);

        $manager->reduce_requirement('CAP-10', 10);
        $this->assertNull($store->find('CAP-10'));
    }

    public function test_refresh_candidate_links_updates_and_clears(): void {
        $store = new InMemoryRequiredSkuStore();
        $store->save([
            'sku' => 'CAP-10',
            'required_quantity' => 5,
        ]);
        $store->save([
            'sku' => 'CAP-20',
            'required_quantity' => 7,
            'po_candidate_id' => 42,
        ]);

        $manager = new RequiredSkuManager($store);
        $manager->refresh_candidate_links([
            'cap-10' => 100,
        ]);

        $cap10 = $store->find('CAP-10');
        $cap20 = $store->find('CAP-20');

        $this->assertSame(100, $cap10['po_candidate_id']);
        $this->assertNull($cap20['po_candidate_id']);
        $this->assertNotEmpty($GLOBALS['qpm_test_actions']);
    }

	public function test_remove_requirement_deletes_row(): void {
		$store = new InMemoryRequiredSkuStore();
		$store->save([
			'sku' => 'LED-XYZ',
			'required_quantity' => 12,
		]);

		$manager = new RequiredSkuManager($store);
		$manager->remove_requirement('LED-XYZ');

		$this->assertNull($store->find('LED-XYZ'));
		$this->assertSame('qpm_required_sku_backlog_updated', $GLOBALS['qpm_test_actions'][0][0] ?? '');
	}

	public function test_sync_requirement_on_receiving_does_not_change_backlog(): void {
		$store = new InMemoryRequiredSkuStore();
		$store->save([
			'sku' => 'LED-ABC',
			'required_quantity' => 20,
		]);

		$manager = new RequiredSkuManager($store);

		$manager->sync_requirement_on_receiving([
			'sku' => 'LED-ABC',
			'qty_change' => -7,
			'po_id' => 123,
		]);

		$record = $store->find('LED-ABC');
		$this->assertNotNull($record);
		$this->assertSame(20, $record['required_quantity']);
		$this->assertSame([], $GLOBALS['qpm_test_actions']);
	}
}

final class InMemoryRequiredSkuStore implements RequiredSkuStoreInterface {
    /** @var array<string, array<string, mixed>> */
    private array $records = [];

    private int $next_id = 1;

    public function find(string $sku): ?array {
        $key = $this->key($sku);
        return $this->records[$key] ?? null;
    }

    public function save(array $payload): int {
        $sku = $payload['sku'] ?? '';
        $key = $this->key($sku);

        $record = $this->records[$key] ?? [
            'post_id' => isset($payload['post_id']) ? (int) $payload['post_id'] : $this->next_id++,
            'sku' => $sku,
            'required_quantity' => 0,
            'po_candidate_id' => null,
        ];

        $record['sku'] = $sku;
        $record['post_id'] = (int) ($record['post_id'] ?? $this->next_id++);

        if (array_key_exists('required_quantity', $payload)) {
            $record['required_quantity'] = (int) $payload['required_quantity'];
        }

        if (array_key_exists('po_candidate_id', $payload)) {
            $record['po_candidate_id'] = $payload['po_candidate_id'] === null ? null : (int) $payload['po_candidate_id'];
        }

        $this->records[$key] = $record;

        return $record['post_id'];
    }

    public function delete(string $sku): void {
        unset($this->records[$this->key($sku)]);
    }

    public function all(): array {
        return $this->records;
    }

    private function key(string $sku): string {
        return strtolower($sku);
    }
}

}
