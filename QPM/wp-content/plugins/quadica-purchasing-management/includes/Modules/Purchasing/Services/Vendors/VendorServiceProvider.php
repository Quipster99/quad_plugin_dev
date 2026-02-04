<?php
/**
 * Bootstraps vendor availability clients and background tasks.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors;

use QuadicaPurchasingManagement\Services\LoggingService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorSkuMappingService;

class VendorServiceProvider {
    private const TOKEN_REFRESH_HOOK = 'qpm_vendor_refresh_tokens';

    private VendorAvailabilityService $availability;

    private VendorCredentialManager $credentials;

    private VendorRateLimiter $rate_limiter;

    private ?LoggingService $logger;

    private ?VendorSkuMappingService $sku_mapping;

    public function __construct(?LoggingService $logger = null, ?VendorSkuMappingService $sku_mapping = null) {
        $this->logger = $logger;
        $this->sku_mapping = $sku_mapping;
        $this->credentials = new VendorCredentialManager($logger);
        $this->rate_limiter = new VendorRateLimiter(); // Reads from WordPress options
        $this->availability = new VendorAvailabilityService([], $logger);

        $this->register_default_clients();
    }

    public function get_availability_service(): VendorAvailabilityService {
        return $this->availability;
    }

    public function get_credentials_manager(): VendorCredentialManager {
        return $this->credentials;
    }

    /**
     * Set VendorSkuMappingService for vendor clients.
     *
     * Allows late binding after module initialization.
     *
     * @param VendorSkuMappingService $sku_mapping
     */
    public function set_sku_mapping_service(VendorSkuMappingService $sku_mapping): void {
        $this->sku_mapping = $sku_mapping;

        // Re-register clients with SKU mapping service
        $this->register_default_clients();
    }

    public function register_hooks(): void {
        add_action('init', [$this, 'ensure_token_refresh_schedule']);
        add_action(self::TOKEN_REFRESH_HOOK, [$this, 'handle_token_refresh']);
    }

    public function ensure_token_refresh_schedule(): void {
        if (function_exists('as_has_scheduled_action') && function_exists('as_schedule_recurring_action')) {
            if (!as_has_scheduled_action(self::TOKEN_REFRESH_HOOK)) {
                /**
                 * Schedules recurring Action Scheduler job.
                 * @see https://woocommerce.com/document/action-scheduler/actions/
                 */
                as_schedule_recurring_action(time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::TOKEN_REFRESH_HOOK);
            }
            return;
        }

        if (!wp_next_scheduled(self::TOKEN_REFRESH_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::TOKEN_REFRESH_HOOK);
        }
    }

    public function handle_token_refresh(): void {
        $this->availability->refresh_tokens();
    }

    private function register_default_clients(): void {
        $logger = $this->logger;
        $sku_mapping = $this->sku_mapping;

        $digikey = new DigikeyVendorClient($this->credentials, $this->rate_limiter, $logger, $sku_mapping);
        $mouser = new MouserVendorClient($this->credentials, $this->rate_limiter, $logger, $sku_mapping);
        $future = new FutureVendorClient($this->credentials, $this->rate_limiter, $logger, $sku_mapping);

        $this->availability->register_client($digikey);
        $this->availability->register_client($mouser);
        $this->availability->register_client($future);
    }
}
