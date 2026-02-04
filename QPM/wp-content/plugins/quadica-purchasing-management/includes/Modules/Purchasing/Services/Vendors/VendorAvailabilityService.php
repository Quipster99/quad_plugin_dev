<?php
/**
 * Aggregates vendor availability responses.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors;

use QuadicaPurchasingManagement\Services\LoggingService;
use RuntimeException;

class VendorAvailabilityService {
    /**
     * @var array<string, VendorClientInterface>
     */
    private array $clients = [];

    private ?LoggingService $logger;

    public function __construct(array $clients = [], ?LoggingService $logger = null) {
        foreach ($clients as $client) {
            if ($client instanceof VendorClientInterface) {
                $this->clients[$client->get_vendor_id()] = $client;
            }
        }

        $this->logger = $logger;
    }

    public function register_client(VendorClientInterface $client): void {
        $this->clients[$client->get_vendor_id()] = $client;
    }

    /**
     * Fetch availability across all registered vendors.
     *
     * @param array<int, string> $skus
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function fetch_all(array $skus): array {
        $results = [];

        $this->log(sprintf('[fetch_all] Starting fetch for %d SKUs from %d vendors', count($skus), count($this->clients)), 'info');

        foreach ($this->clients as $vendor_id => $client) {
            try {
                $this->log(sprintf('[fetch_all] Fetching from vendor: %s', $vendor_id), 'info');
                $data = $client->fetch_availability($skus);

                if (!empty($data)) {
                    $offer_count = 0;
                    foreach ($data as $sku => $payload) {
                        $results[$sku][] = $payload;
                        $offer_count++;
                    }
                    $this->log(sprintf('[fetch_all] Vendor %s returned %d offers', $vendor_id, $offer_count), 'info');
                } else {
                    $this->log(sprintf('[fetch_all] Vendor %s returned empty data', $vendor_id), 'warn');
                }
            } catch (RuntimeException $exception) {
                $this->log(sprintf('[fetch_all] Vendor %s threw exception: %s', $vendor_id, $exception->getMessage()), 'error');
            }
        }

        $total_offers = 0;
        foreach ($results as $sku => $offers) {
            $total_offers += count($offers);
        }
        $this->log(sprintf('[fetch_all] Completed: %d total offers from %d SKUs', $total_offers, count($results)), 'info');

        return $results;
    }

    public function refresh_tokens(): void {
        foreach ($this->clients as $client) {
            $client->refresh_token();
        }
    }

    private function log(string $message, string $level = 'info'): void {
        if (!$this->logger instanceof LoggingService) {
            return;
        }

        if ($level === 'error') {
            $this->logger->error($message);
        } elseif ($level === 'warn') {
            $this->logger->warn($message);
        } else {
            $this->logger->info($message);
        }
    }
}
