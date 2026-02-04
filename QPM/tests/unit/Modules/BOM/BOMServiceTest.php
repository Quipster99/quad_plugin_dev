<?php

namespace Tests\Unit\Modules\BOM;

require_once dirname(__DIR__, 4) . '/wp-content/plugins/quadica-purchasing-management/includes/autoloader.php';

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMService;

class BOMServiceTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_get_order_bom_for_item_returns_null_when_missing(): void {
        $repository = new class extends BOMRepository {
            public function get_order_bom(int $order_id, int $item_id): ?int {
                return null;
            }
        };

        $service = new BOMService($repository);

        $this->assertNull($service->get_order_bom_for_item(123, 5));
    }

    public function test_get_order_bom_for_item_returns_summary(): void {
        $repository = new class extends BOMRepository {
            public function get_order_bom(int $order_id, int $item_id): ?int {
                return ($order_id === 123 && $item_id === 5) ? 42 : null;
            }
        };

        $service = new BOMService($repository);

        Functions\when('get_post')->alias(static function ($post_id) {
            if ($post_id === 42) {
                return (object) [
                    'ID' => 42,
                    'post_status' => 'publish',
                    'post_title' => 'Order #1001 – Item #5 BOM',
                    'post_modified_gmt' => '2025-01-01 00:00:00',
                ];
            }

            return null;
        });

        $meta = [
            42 => [
                '_order_id' => '123',
                '_item_id' => '5',
                '_is_incomplete' => '0',
                '_missing_parts' => ['CN1'],
                'sku' => 'SKU123',
                'sku_description' => 'Example SKU',
                'order_id' => '1001',
                'customer' => 'Jane Doe',
                'optional_components_list' => 'OPT-1',
                'build_notes' => 'Auto generated',
                'non_led_components' => [
                    ['component_sku' => 'WIR-1', 'qty' => 2],
                ],
                'leds_and_positions' => [
                    ['led_sku' => 'LED-1', 'position' => '1'],
                ],
            ],
        ];

        Functions\when('get_post_meta')->alias(static function ($post_id, $key, $single = false) use ($meta) {
            return $meta[$post_id][$key] ?? ($single ? '' : []);
        });

        $summary = $service->get_order_bom_for_item(123, 5);

        $this->assertIsArray($summary);
        $this->assertSame(42, $summary['id']);
        $this->assertSame('publish', $summary['status']);
        $this->assertSame(123, $summary['order_id']);
        $this->assertSame(5, $summary['order_item_id']);
        $this->assertFalse($summary['is_incomplete']);
        $this->assertSame(['CN1'], $summary['missing_parts']);
        $this->assertSame('SKU123', $summary['sku']);
        $this->assertSame('Example SKU', $summary['sku_description']);
        $this->assertSame('1001', $summary['order_number']);
        $this->assertSame('Jane Doe', $summary['customer']);
        $this->assertSame('OPT-1', $summary['optional_components_list']);
        $this->assertSame('Auto generated', $summary['build_notes']);
        $this->assertCount(1, $summary['non_led_components']);
        $this->assertCount(1, $summary['leds']);
    }

    public function test_get_boms_for_order_aggregates_records(): void {
        $repository = new class extends BOMRepository {
            public function get_order_boms(int $order_id): array {
                return $order_id === 123 ? [42, 43] : [];
            }

            public function get_order_bom(int $order_id, int $item_id): ?int {
                return null;
            }
        };

        $service = new BOMService($repository);

        Functions\when('get_post')->alias(static function ($post_id) {
            if (in_array($post_id, [42, 43], true)) {
                return (object) [
                    'ID' => $post_id,
                    'post_status' => 'publish',
                    'post_title' => 'BOM #' . $post_id,
                    'post_modified_gmt' => '2025-01-01 00:00:00',
                ];
            }

            return null;
        });

        $meta = [
            42 => [
                '_order_id' => '123',
                '_item_id' => '5',
                '_is_incomplete' => '1',
                '_missing_parts' => [],
                'sku' => 'SKU123',
                'sku_description' => 'Example SKU',
                'order_id' => '1001',
                'customer' => 'Jane Doe',
                'optional_components_list' => '',
                'build_notes' => '',
                'non_led_components' => [],
                'leds_and_positions' => [],
            ],
            43 => [
                '_order_id' => '123',
                '_item_id' => '6',
                '_is_incomplete' => '0',
                '_missing_parts' => ['LED-MISSING'],
                'sku' => 'SKU456',
                'sku_description' => 'Another SKU',
                'order_id' => '1001',
                'customer' => 'Jane Doe',
                'optional_components_list' => 'OPT-2',
                'build_notes' => 'Manual change',
                'non_led_components' => [],
                'leds_and_positions' => [],
            ],
        ];

        Functions\when('get_post_meta')->alias(static function ($post_id, $key, $single = false) use ($meta) {
            return $meta[$post_id][$key] ?? ($single ? '' : []);
        });

        $summaries = $service->get_boms_for_order(123);

        $this->assertCount(2, $summaries);
        $this->assertSame(5, $summaries[0]['order_item_id']);
        $this->assertTrue($summaries[0]['is_incomplete']);
        $this->assertSame(['LED-MISSING'], $summaries[1]['missing_parts']);
    }
}
