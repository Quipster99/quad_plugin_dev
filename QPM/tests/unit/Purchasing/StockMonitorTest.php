<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/TestHarness.php';
}

namespace Tests\Unit\Purchasing {

require_once dirname(__DIR__, 3) . '/wp-content/plugins/quadica-purchasing-management/includes/autoloader.php';

use PHPUnit\Framework\TestCase;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\StockMonitor;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

final class StockMonitorTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();

        $GLOBALS['qpm_stock_monitor_options'] = [];
        $GLOBALS['qpm_stock_monitor_last_action'] = null;
        $GLOBALS['qpm_stock_monitor_order_item_map'] = [];
        $GLOBALS['qpm_stock_monitor_time'] = 1_720_000_000;
        $GLOBALS['qpm_test_actions'] = [];
    }

    public function test_ingest_bom_records_rolls_up_quantities(): void {
        $monitor = new StockMonitor();

        $records = [
            [
                'order_id' => 200,
                'order_item_id' => 11,
                'sku' => 'MOD-123',
                'quantity' => 2,
                'warnings' => ['Needs resistor'],
                'is_module' => true,
                'components' => [
                    ['sku' => 'COMP-9', 'quantity' => 3, 'type' => 'non_led'],
                    ['sku' => 'LED-1', 'quantity' => 2, 'type' => 'led', 'position' => 'A1'],
                ],
            ],
            [
                'order_id' => 201,
                'order_item_id' => 12,
                'sku' => 'MOD-123',
                'quantity' => 1,
                'placeholder' => true,
                'warnings' => ['Needs resistor', 'Custom note'],
                'is_module' => true,
                'components' => [
                    ['sku' => 'COMP-9', 'quantity' => 3, 'type' => 'non_led'],
                    ['sku' => 'LED-1', 'quantity' => 2, 'type' => 'led', 'position' => 'A2'],
                ],
            ],
        ];

        $monitor->handle_bom_created($records, null);

        $state = $GLOBALS['qpm_stock_monitor_options']['qpm_stock_monitor_state'];

        $this->assertArrayHasKey('orders', $state);
        $this->assertCount(2, $state['orders']);
        $this->assertArrayHasKey('200:11', $state['orders']);

        $firstOrder = $state['orders']['200:11'];
        $this->assertSame('MOD-123', $firstOrder['sku']);
        $this->assertCount(2, $firstOrder['components']);
        $this->assertSame('COMP-9', $firstOrder['components'][0]['sku']);
        $this->assertSame(3.0, $firstOrder['components'][0]['quantity']);

        $this->assertArrayHasKey('skus', $state);
        $this->assertArrayHasKey('mod-123', $state['skus']);

        $moduleRollup = $state['skus']['mod-123'];
        $this->assertSame('module', $moduleRollup['kind']);
        $this->assertSame(3, $moduleRollup['pending_quantity']);
        $this->assertSame(1, $moduleRollup['placeholder_count']);
        $this->assertSame(['Needs resistor', 'Custom note'], $moduleRollup['warnings']);
        $this->assertCount(2, $moduleRollup['orders']);

        $this->assertArrayHasKey('comp-9', $state['skus']);
        $componentRollup = $state['skus']['comp-9'];
        $this->assertSame('component', $componentRollup['kind']);
        $this->assertSame(9, $componentRollup['pending_quantity']);
        $this->assertSame(['MOD-123'], $componentRollup['parent_skus']);
        $this->assertSame(1, $componentRollup['placeholder_count']);
        $this->assertSame(['Needs resistor', 'Custom note'], $componentRollup['warnings']);
        $this->assertCount(2, $componentRollup['orders']);
        $this->assertSame('MOD-123', $componentRollup['orders'][0]['parent_sku']);

        $this->assertArrayHasKey('led-1', $state['skus']);
        $ledRollup = $state['skus']['led-1'];
        $this->assertSame('component', $ledRollup['kind']);
        $this->assertSame(6, $ledRollup['pending_quantity']);

        $this->assertSame('qpm_stock_monitor_updated', $GLOBALS['qpm_stock_monitor_last_action'][0] ?? '');
    }

    public function test_module_without_components_still_classified_as_module(): void {
        $monitor = new StockMonitor();

        $records = [
            [
                'order_id' => 300,
                'order_item_id' => 21,
                'sku' => 'MOD-EMPTY',
                'quantity' => 1,
                'is_module' => true,
            ],
        ];

        $monitor->handle_bom_created($records, null);

        $state = $GLOBALS['qpm_stock_monitor_options']['qpm_stock_monitor_state'];

        $this->assertArrayHasKey('mod-empty', $state['skus']);
        $rollup = $state['skus']['mod-empty'];
        $this->assertSame('module', $rollup['kind']);
        $this->assertSame(1, $rollup['pending_quantity']);
    }

    public function test_handle_product_set_stock_updates_stock_snapshot(): void {
        $GLOBALS['qpm_stock_monitor_options']['qpm_stock_monitor_state'] = [
            'orders' => [],
            'skus' => [],
        ];

        $monitor = new StockMonitor();
        $product = new WC_Product(9, 'SKU-9', 12, 'instock', 'notify', true);

        $GLOBALS['qpm_stock_monitor_time'] = 1_720_000_100;
        $monitor->handle_product_set_stock($product);

        $state = $GLOBALS['qpm_stock_monitor_options']['qpm_stock_monitor_state'];
        $this->assertArrayHasKey('sku-9', $state['skus']);

        $snapshot = $state['skus']['sku-9'];
        $this->assertSame(9, $snapshot['product_id']);
        $this->assertSame(12.0, $snapshot['stock_quantity']);
        $this->assertSame('notify', $snapshot['backorders']);
        $this->assertTrue($snapshot['managing_stock']);
        $this->assertSame(1_720_000_100, $snapshot['last_stock_sync']);
    }

    public function test_handle_before_delete_order_item_clears_state(): void {
        $GLOBALS['qpm_stock_monitor_options']['qpm_stock_monitor_state'] = [
            'orders' => [
                '200:11' => [
                    'order_id' => 200,
                    'order_item_id' => 11,
                    'sku' => 'ABC-123',
                    'quantity' => 4,
                    'placeholder' => false,
                    'warnings' => [],
                    'updated_at' => 1_720_000_000,
                    'context' => 'created',
                ],
            ],
            'skus' => [
                'abc-123' => [
                    'sku' => 'ABC-123',
                    'product_id' => 0,
                    'stock_quantity' => null,
                    'stock_status' => 'unknown',
                    'backorders' => 'no',
                    'managing_stock' => false,
                    'pending_quantity' => 4,
                    'placeholder_count' => 0,
                    'warnings' => [],
                    'orders' => [
                        [
                            'order_id' => 200,
                            'order_item_id' => 11,
                            'quantity' => 4,
                            'placeholder' => false,
                            'updated_at' => 1_720_000_000,
                        ],
                    ],
                    'last_stock_sync' => 0,
                    'last_recalculated' => 1_720_000_000,
                    'last_order_reduced' => null,
                ],
            ],
        ];

        $GLOBALS['qpm_stock_monitor_order_item_map'] = [11 => 200];

        $monitor = new StockMonitor();
        $GLOBALS['qpm_stock_monitor_time'] = 1_720_000_200;
        $monitor->handle_before_delete_order_item(11);

        $state = $GLOBALS['qpm_stock_monitor_options']['qpm_stock_monitor_state'];
        $this->assertSame([], $state['orders']);
        $this->assertSame(0, $state['skus']['abc-123']['pending_quantity']);
        $this->assertSame([], $state['skus']['abc-123']['orders']);
        $this->assertSame('qpm_stock_monitor_updated', $GLOBALS['qpm_stock_monitor_last_action'][0] ?? '');
    }

    public function test_handle_reduce_order_stock_tracks_last_reduction(): void {
        $GLOBALS['qpm_stock_monitor_options']['qpm_stock_monitor_state'] = [
            'orders' => [],
            'skus' => [
                'sku-9' => [
                    'sku' => 'SKU-9',
                    'product_id' => 9,
                    'stock_quantity' => 12.0,
                    'stock_status' => 'instock',
                    'backorders' => 'no',
                    'managing_stock' => true,
                    'pending_quantity' => 0,
                    'placeholder_count' => 0,
                    'warnings' => [],
                    'orders' => [],
                    'last_stock_sync' => 1_720_000_100,
                    'last_recalculated' => 1_720_000_100,
                    'last_order_reduced' => null,
                ],
            ],
        ];

        $monitor = new StockMonitor();
        $GLOBALS['qpm_stock_monitor_time'] = 1_720_000_300;

        $product = new WC_Product(9, 'SKU-9');
        $order = new WC_Order(300, [new WC_Order_Item_Product($product, 5)]);

        $monitor->handle_reduce_order_stock($order);

        $state = $GLOBALS['qpm_stock_monitor_options']['qpm_stock_monitor_state'];
        $lastReduction = $state['skus']['sku-9']['last_order_reduced'];

        $this->assertSame(300, $lastReduction['order_id']);
        $this->assertSame(5, $lastReduction['quantity']);
        $this->assertSame(1_720_000_300, $lastReduction['timestamp']);
    }
}

}
