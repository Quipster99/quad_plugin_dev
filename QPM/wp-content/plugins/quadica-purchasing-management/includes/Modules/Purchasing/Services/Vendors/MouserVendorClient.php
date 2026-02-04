<?php
/**
 * Mouser availability client.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors;

class MouserVendorClient extends AbstractVendorClient {
    public function get_vendor_id(): string {
        return 'mouser';
    }

    protected function build_request_payload(array $skus): array {
        // Mouser API only accepts single part number per request
        // Using first SKU from the array
        $part_number = !empty($skus) ? $skus[0] : '';

        return [
            'SearchByPartRequest' => [
                'mouserPartNumber' => $part_number,
                'partSearchOptions' => '',
            ],
        ];
    }

    protected function build_headers(): array {
        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        $headers = [
            'Content-Type' => 'application/json',
        ];

        if (!empty($credentials['api_key'])) {
            $headers['x-mouser-api-key'] = $credentials['api_key'];
        }

        return $headers;
    }

    protected function normalize_response(array $response): array {
        // Check for API errors
        if (isset($response['Errors']) && !empty($response['Errors'])) {
            return [];
        }

        // Get the parts array from SearchResults
        $parts = $response['SearchResults']['Parts'] ?? [];
        if (empty($parts) || !is_array($parts)) {
            return [];
        }

        // Mouser returns array of parts, use first one
        $part_data = $parts[0];
        if (!is_array($part_data) || empty($part_data['MouserPartNumber'])) {
            return [];
        }

        $sku = sanitize_text_field((string) $part_data['MouserPartNumber']);

        // Extract numeric quantity from availability string (e.g., "1000 In Stock")
        $stock = 0;
        $availability_str = $part_data['Availability'] ?? '';
        if (preg_match('/(\d+)/', $availability_str, $matches)) {
            $stock = (int) $matches[1];
        }

        // Extract lead time days from string (e.g., "14 Days")
        $leadtime_days = 0;
        $leadtime_str = $part_data['LeadTime'] ?? '';
        if (preg_match('/(\d+)/', $leadtime_str, $matches)) {
            $leadtime_days = (int) $matches[1];
        }

        // Extract price breaks from PriceBreaks array
        $price_breaks = [];
        $unit_price = 0.0;

        if (isset($part_data['PriceBreaks']) && is_array($part_data['PriceBreaks'])) {
            foreach ($part_data['PriceBreaks'] as $break) {
                if (isset($break['Quantity']) && isset($break['Price'])) {
                    $price_str = str_replace(['$', ','], '', $break['Price']);
                    $price_breaks[] = [
                        'qty' => (int) $break['Quantity'],
                        'unit_price' => (float) $price_str,
                    ];
                }
            }
        }

        // Sort by quantity ascending
        usort($price_breaks, static fn($a, $b) => $a['qty'] <=> $b['qty']);

        // Default unit_price to first break (will be overridden by price selection in AJAX handler)
        if (!empty($price_breaks)) {
            $unit_price = $price_breaks[0]['unit_price'];
        }

        // Check for obsolete status
        $is_obsolete = false;
        if (!empty($part_data['LifecycleStatus']) && strtolower($part_data['LifecycleStatus']) === 'obsolete') {
            $is_obsolete = true;
        }

        return [
            $sku => [
                'vendor' => $this->get_vendor_id(),
                'sku' => $sku,
                'quantity_available' => $stock,
                'lead_time_days' => $leadtime_days,
                'unit_price' => $unit_price,
                'price_breaks' => $price_breaks,
                'is_obsolete' => $is_obsolete,
                'last_updated' => time(),
            ],
        ];
    }

    protected function get_endpoint(): string {
        // Note: API key should be passed in URL query parameter, not in headers
        // The build_headers() method adds x-mouser-api-key header, but Mouser API
        // actually expects the key as a URL parameter
        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        $api_key = $credentials['api_key'] ?? '';

        return 'https://api.mouser.com/api/v1/search/partnumber?apiKey=' . $api_key;
    }

    protected function get_token_endpoint(): string {
        return '';
    }

    protected function build_token_request_body(array $credentials): array {
        return [];
    }

    /**
     * Override test_connection to provide Mouser-specific minimal test payload.
     *
     * Mouser API requires a valid payload structure even for connection testing.
     * Using a minimal test part number ensures the API accepts the request.
     *
     * @return array{success: bool, message: string}
     */
    public function test_connection(): array {
        $vendor_name = 'Mouser';

        // Check if credentials exist
        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        if (empty($credentials['api_key'])) {
            return [
                'success' => false,
                'message' => sprintf('%s requires an API Key.', $vendor_name),
            ];
        }

        $endpoint = $this->get_endpoint();

        $request_url = add_query_arg(
            ['apiKey' => $credentials['api_key']],
            'https://api.mouser.com/api/v1/search/partnumber'
        );

        $test_payload = [
            'SearchByPartNumberRequest' => [
                'mouserPartNumber' => 'TEST-CONNECTION',
            ],
        ];

        $args = [
            'timeout' => $this->get_api_timeout(),
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body'    => wp_json_encode($test_payload),
        ];

        $response = wp_remote_post($request_url, $args);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                'message' => sprintf('Connection failed: %s', $response->get_error_message()),
            ];
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code === 401 || $code === 403) {
            return [
                'success' => false,
                'message' => 'Invalid API Key. Please verify your credentials.',
            ];
        }

        if ($code >= 400 && $code < 500) {
            return [
                'success' => false,
                'message' => sprintf('API error (HTTP %d). Please check your API Key.', $code),
            ];
        }

        if ($code >= 500) {
            return [
                'success' => false,
                'message' => sprintf('Vendor API error (HTTP %d). Service may be temporarily unavailable.', $code),
            ];
        }

        // Any 2xx response indicates valid API key
        return [
            'success' => true,
            'message' => sprintf('%s connection successful!', $vendor_name),
        ];
    }
}
