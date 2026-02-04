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
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\ReorderAssessment;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\ReorderAssessmentService;
use QuadicaPurchasingManagement\Services\LoggingService;

final class PurchaseOrderManagerTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['qpm_test_actions'] = [];
        $GLOBALS['qpm_posts'] = [];
        $GLOBALS['qpm_post_meta'] = [];
        delete_option('qpm_po_candidates_last_run');
    }

    public function test_rebuild_candidates_sorts_and_caches_payload(): void {
        $logger = new CollectingLogger();

        $requiredSkuManager = new StubRequiredSkuManager([
            'abc-123' => [
                'sku' => 'ABC-123',
                'required_quantity' => 10,
            ],
            'xyz-999' => [
                'sku' => 'XYZ-999',
                'required_quantity' => 5,
            ],
        ]);

        $manager = new PurchaseOrderManager(
            $requiredSkuManager,
            new CandidateRepository(),
            $logger,
            new FakeReorderAssessmentService([
                'ABC-123' => [
                    'recommended_quantity' => 20,
                    'vendor' => 'manual',
                ],
                'XYZ-999' => [
                    'recommended_quantity' => 12,
                    'vendor' => 'manual',
                ],
            ])
        );

        $manager->rebuild_candidates($requiredSkuManager->get_backlog());

        $cache = get_option('qpm_po_candidates_cache', []);
        $this->assertIsArray($cache);
        $this->assertArrayHasKey('items', $cache);
        $this->assertCount(2, $cache['items']);
        $this->assertSame('ABC-123', $cache['items'][0]['sku']);
        $this->assertGreaterThanOrEqual($cache['items'][1]['priority'], $cache['items'][0]['priority']);
        $this->assertSame(20, $cache['items'][0]['required_quantity']);
        $this->assertSame(2, $cache['processed']);
        $this->assertSame(2, $cache['created']);
        $this->assertSame(0, $cache['skipped']);

        $this->assertNotEmpty($logger->messages);
        $hooks = array_map(static function ($entry) {
            return $entry[0] ?? '';
        }, $GLOBALS['qpm_test_actions']);
        $this->assertContains('qpm_po_event', $hooks);
        $this->assertContains('qpm_po_candidates_rebuilt', $hooks);

        // Required SKU manager should receive candidate link updates.
        $this->assertSame(['abc-123', 'xyz-999'], $requiredSkuManager->linkedSkus);
    }

    public function test_mark_candidate_generated_logs_and_purges_cache(): void {
        update_option('qpm_po_candidates_cache', [
            'generated_at' => 1_720_000_000,
            'items' => [
                [
                    'sku' => 'ABC-123',
                    'required_quantity' => 10,
                ],
                [
                    'sku' => 'XYZ-999',
                    'required_quantity' => 5,
                ],
            ],
        ]);

        $logger = new CollectingLogger();
        $requiredSkuManager = new StubRequiredSkuManager([
            'abc-123' => [
                'sku' => 'ABC-123',
                'required_quantity' => 10,
            ],
            'xyz-999' => [
                'sku' => 'XYZ-999',
                'required_quantity' => 5,
            ],
        ]);

        $manager = new PurchaseOrderManager(
            $requiredSkuManager,
            new CandidateRepository(),
            $logger,
            new FakeReorderAssessmentService([
                'ABC-123' => [
                    'recommended_quantity' => 10,
                    'vendor' => 'manual',
                ],
                'XYZ-999' => [
                    'recommended_quantity' => 5,
                    'vendor' => 'manual',
                ],
            ])
        );

        $manager->mark_candidate_generated([
            'sku' => 'ABC-123',
            'required_quantity' => 10,
        ], [
            'po_number' => 'PO-1001',
            'notes' => 'Rush',
        ]);

        $cache = get_option('qpm_po_candidates_cache');
        $this->assertCount(1, $cache['items']);
        $this->assertSame('XYZ-999', $cache['items'][0]['sku']);

        $this->assertNotEmpty($logger->messages);
        $hooks = array_map(static function ($entry) {
            return $entry[0] ?? '';
        }, $GLOBALS['qpm_test_actions']);
        $this->assertContains('qpm_po_event', $hooks);
        $this->assertContains('qpm_po_generated', $hooks);
        $this->assertSame(['ABC-123'], $requiredSkuManager->removedSkus);
    }

    public function test_rebuild_candidates_emits_empty_hook_when_no_reorders(): void {
        $logger = new CollectingLogger();
        $requiredSkuManager = new StubRequiredSkuManager([
            'abc-123' => [
                'sku' => 'ABC-123',
                'required_quantity' => 10,
            ],
        ]);

        $manager = new PurchaseOrderManager(
            $requiredSkuManager,
            new CandidateRepository(),
            $logger,
            new FakeReorderAssessmentService([
                'ABC-123' => [
                    'recommended_quantity' => 0,
                    'vendor' => 'manual',
                    'needs_reorder' => false,
                    'conditions' => ['condition1' => false, 'condition2' => false],
                ],
            ])
        );

        $GLOBALS['qpm_test_actions'] = [];
        $manager->rebuild_candidates($requiredSkuManager->get_backlog());

        $hooks = array_map(static function ($entry) {
            return $entry[0] ?? '';
        }, $GLOBALS['qpm_test_actions']);

        $this->assertContains('qpm_po_candidates_rebuilt', $hooks);
        $this->assertContains('qpm_po_candidates_empty', $hooks);
    }
}

final class CollectingLogger extends LoggingService {
    /** @var array<int, string> */
    public array $messages = [];

    public function info(string $message): void {
        $this->messages[] = $message;
    }

    public function warn(string $message): void {
        $this->messages[] = $message;
    }

    public function error(string $message): void {
        $this->messages[] = $message;
    }
}

final class StubRequiredSkuManager extends RequiredSkuManager {
    /** @var array<int, string> */
    public array $linkedSkus = [];

    /** @var array<int, string> */
    public array $removedSkus = [];

    /**
     * @param array<string, array<string, mixed>> $backlog
     */
    public function __construct(array $backlog) {
        parent::__construct(new InMemoryRequiredSkuStore($backlog));
    }

    public function get_backlog(): array {
        return parent::get_backlog();
    }

    public function refresh_candidate_links(array $assignments): void {
        parent::refresh_candidate_links($assignments);
        foreach ($assignments as $sku => $_) {
            $this->linkedSkus[] = strtolower($sku);
        }
    }

    public function remove_requirement(string $sku): void {
        parent::remove_requirement($sku);
        $this->removedSkus[] = $sku;
    }
}

final class InMemoryRequiredSkuStore implements RequiredSkuStoreInterface {
    /** @var array<string, array<string, mixed>> */
    private array $records = [];

    public function __construct(array $seed = []) {
        foreach ($seed as $sku => $payload) {
            $this->records[strtolower($sku)] = array_merge([
                'post_id' => random_int(1, 9999),
                'sku' => $payload['sku'],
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

final class FakeReorderAssessmentService extends ReorderAssessmentService {
    /** @var array<string, array<string, mixed>> */
    private array $map;

    /**
     * @param array<string, array<string, mixed>> $map
     */
    public function __construct(array $map) {
        $normalised = [];
        foreach ($map as $sku => $config) {
            $normalised[strtoupper($sku)] = $config;
        }
        $this->map = $normalised;
    }

    public function assess(array $record): ReorderAssessment {
        $sku = strtoupper((string) ($record['sku'] ?? ''));
        $required = (int) ($record['required_quantity'] ?? 0);

        if (!isset($this->map[$sku])) {
            return new ReorderAssessment(false, 0, [
                'ls' => 0,
                'pl' => 0,
                'in' => 1,
                'ss' => 0,
                'co' => 0,
                'os' => $required,
            ], [
                'condition1' => false,
                'condition2' => false,
            ], [
                'sku' => $record['sku'] ?? '',
                'required_quantity' => $required,
                'product_id' => null,
                'product_description' => '',
                'vendor' => 'manual',
                'vendor_sku' => '',
                'include_on_po' => false,
                'missing_meta' => [],
            ], ['no_assessment']);
        }

        $config = $this->map[$sku];

        $metrics = array_merge([
            'ls' => 0,
            'pl' => 0,
            'in' => 1,
            'ss' => 0,
            'co' => 0,
            'os' => $required,
        ], $config['metrics'] ?? []);

        $conditions = array_merge([
            'condition1' => true,
            'condition2' => true,
        ], $config['conditions'] ?? []);

        $context = array_merge([
            'sku' => $record['sku'] ?? '',
            'required_quantity' => $required,
            'product_id' => null,
            'product_description' => $config['product_description'] ?? '',
            'vendor' => $config['vendor'] ?? 'manual',
            'vendor_sku' => $config['vendor_sku'] ?? '',
            'include_on_po' => $config['include_on_po'] ?? false,
            'missing_meta' => [],
        ], $config['context'] ?? []);

        $recommended = (int) ($config['recommended_quantity'] ?? $required);
        $needs_reorder = (bool) ($config['needs_reorder'] ?? true);

        return new ReorderAssessment(
            $needs_reorder && $recommended > 0,
            $recommended,
            $metrics,
            $conditions,
            $context,
            []
        );
    }
}

}
