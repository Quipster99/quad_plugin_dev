<?php

declare(strict_types=1);

namespace {
    require_once __DIR__ . '/TestHarness.php';
}

namespace Tests\Unit\Purchasing {

require_once dirname(__DIR__, 3) . '/wp-content/plugins/quadica-purchasing-management/includes/autoloader.php';

use PHPUnit\Framework\TestCase;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorAvailabilityService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorCredentialManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorRateLimiter;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorServiceProvider;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\DigikeyVendorClient;

final class VendorServiceTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['qpm_stock_monitor_options'] = [];
        $GLOBALS['qpm_test_transients'] = [];
        $GLOBALS['qpm_http_mock'] = null;
    }

    public function test_rate_limiter_blocks_rapid_requests(): void {
        $credentials = new VendorCredentialManager(null);
        $rate_limiter = new VendorRateLimiter(10);
        $client = new DigikeyVendorClient($credentials, $rate_limiter, null);

        $GLOBALS['qpm_http_mock'] = static function () {
            return [
                'response' => ['code' => 200],
                'body' => json_encode(['items' => []]),
            ];
        };

        $first = $client->fetch_availability(['ABC-123']);
        $this->assertIsArray($first);

        $second = $client->fetch_availability(['ABC-123']);
        $this->assertSame([], $second);
        $this->assertArrayHasKey('qpm_vendor_rate_digikey', $GLOBALS['qpm_test_transients']);
    }

    public function test_vendor_availability_service_aggregates_client_results(): void {
        $provider = new VendorServiceProvider(null);
        $service = $provider->get_availability_service();

        $GLOBALS['qpm_http_mock'] = static function ($url) {
            if (str_contains($url, 'digikey')) {
                return [
                    'response' => ['code' => 200],
                    'body' => json_encode(['items' => [
                        [
                            'sku' => 'ABC-123',
                            'quantity_available' => 10,
                            'lead_time_days' => 5,
                        ],
                    ]]),
                ];
            }

            return [
                'response' => ['code' => 200],
                'body' => json_encode(['data' => [
                    [
                        'partNumber' => 'ABC-123',
                        'quantityAvailable' => 2,
                    ],
                ]]),
            ];
        };

        $results = $service->fetch_all(['ABC-123']);

        $this->assertArrayHasKey('ABC-123', $results);
        $this->assertCount(2, $results['ABC-123']);
    }
}

}
