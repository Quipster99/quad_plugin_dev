<?php
/**
 * Contract for vendor availability clients.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors;

interface VendorClientInterface {
    /**
     * Fetch vendor stock and pricing data for the provided SKU list.
     *
     * @see https://developer.wordpress.org/plugins/http-api/ for HTTP API details.
     *
     * @param array<int, string> $skus
     *
     * @return array<string, array<string, mixed>> Indexed by SKU.
     */
    public function fetch_availability(array $skus): array;

    /**
     * Force refresh of authentication tokens/cached credentials.
     */
    public function refresh_token(): bool;

    /**
     * Human readable vendor identifier (e.g. `digikey`).
     */
    public function get_vendor_id(): string;

    /**
     * Test the vendor API connection with current credentials.
     *
     * Makes a lightweight API call to verify credentials are valid.
     * Returns associative array with 'success' boolean and 'message' string.
     *
     * @return array{success: bool, message: string}
     */
    public function test_connection(): array;
}
