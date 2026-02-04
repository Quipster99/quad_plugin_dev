<?php
/**
 * Future Electronics availability client.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors;

class FutureVendorClient extends AbstractVendorClient {
    private const LOOKUP_ENDPOINT = 'https://api.futureelectronics.com/api/v1/pim-future/lookup';
    private const TEST_PART_NUMBER = 'LED';

    public function get_vendor_id(): string {
        return 'future';
    }

    protected function build_request_payload(array $skus): array {
        return [];
    }

    protected function build_headers(): array {
        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        $api_key = isset($credentials['api_key']) ? trim((string) $credentials['api_key']) : '';

        return $this->build_api_headers($api_key);
    }

    protected function normalize_response(array $response): array {
        $offers = $response['offers'] ?? [];
        if (!is_array($offers)) {
            $this->log(sprintf('[Future] Response missing offers array or not array. Response keys: %s', implode(', ', array_keys($response))), 'warn');
            return [];
        }

        $this->log(sprintf('[Future] Processing %d offers from API response', count($offers)), 'info');

        $normalized = [];
        foreach ($offers as $offer) {
            if (!is_array($offer)) {
                continue;
            }

            // Extract part number from part_id.mpn (new API structure)
            $part_number = '';
            if (isset($offer['part_id']['mpn'])) {
                $part_number = $offer['part_id']['mpn'];
            } elseif (isset($offer['part_number'])) {
                // Fallback for legacy API structure
                $part_number = $offer['part_number'];
            }

            if (empty($part_number)) {
                $this->log('[Future] Offer missing part_number/mpn, skipping', 'warn');
                continue;
            }

            $sku = sanitize_text_field((string) $part_number);
            $quantities = isset($offer['quantities']) && is_array($offer['quantities']) ? $offer['quantities'] : [];
            $quantity_available = isset($quantities['quantity_available']) ? (int) $quantities['quantity_available'] : 0;
            $lead_value = $quantities['factory_leadtime'] ?? 0;
            $lead_units = is_string($quantities['factory_leadtime_units'] ?? '') ? (string) $quantities['factory_leadtime_units'] : '';
            $lead_time_days = $this->convert_lead_time_to_days($lead_value, $lead_units);

            // Extract price breaks from pricing array
            $price_breaks = [];
            $unit_price = 0.0;

            if (!empty($offer['pricing']) && is_array($offer['pricing'])) {
                foreach ($offer['pricing'] as $break) {
                    if (is_array($break) && isset($break['unit_price'])) {
                        // Future API may use 'quantity' or 'minimum_quantity'
                        $qty = isset($break['quantity']) ? (int) $break['quantity'] : (isset($break['minimum_quantity']) ? (int) $break['minimum_quantity'] : 1);
                        $price_breaks[] = [
                            'qty' => $qty,
                            'unit_price' => (float) $break['unit_price'],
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

            $normalized[$sku] = [
                'vendor' => $this->get_vendor_id(),
                'sku' => $sku,
                'quantity_available' => $quantity_available,
                'lead_time_days' => $lead_time_days,
                'unit_price' => $unit_price,
                'price_breaks' => $price_breaks,
                'last_updated' => time(),
            ];
        }

        return $normalized;
    }

    protected function get_endpoint(): string {
        return self::LOOKUP_ENDPOINT;
    }

    protected function get_token_endpoint(): string {
        return '';
    }

    protected function build_token_request_body(array $credentials): array {
        return [];
    }

    public function fetch_availability(array $skus): array {
        $skus = array_values(array_filter(array_map('sanitize_text_field', $skus)));
        if (empty($skus)) {
            return [];
        }

        if (!$this->rate_limiter->can_request($this->get_vendor_id())) {
            $this->log('Rate limited request for future – skipping fetch.');
            return [];
        }

        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        $api_key = isset($credentials['api_key']) ? trim((string) $credentials['api_key']) : '';
        if ($api_key === '') {
            $this->log('Missing Future Electronics API key.', 'warn');
            return [];
        }

        $results = [];
        foreach ($this->translate_skus($skus) as $sku) {
            $this->log(sprintf('[Future] Requesting SKU: %s with lookup_type=contains', $sku), 'info');
            $response = $this->perform_lookup_request($sku, $api_key, 'contains');

            if (!$response['success']) {
                $this->log(sprintf('[Future] Request failed for %s: HTTP %d', $sku, $response['code']), 'warn');
                continue;
            }

            $this->log(sprintf('[Future] API response for %s: %s', $sku, json_encode($response['data'])), 'info');

            $normalized = $this->normalize_response($response['data']);
            $this->log(sprintf('[Future] Normalized %d offers for %s', count($normalized), $sku), 'info');

            if (isset($normalized[$sku])) {
                $results[$sku] = $normalized[$sku];
                $this->log(sprintf('[Future] Exact match found for %s', $sku), 'info');
                continue;
            }

            $fallback = $this->match_offer_to_sku($normalized, $sku);
            if ($fallback !== null) {
                $results[$sku] = $normalized[$fallback];
                $results[$sku]['sku'] = $sku;
                $this->log(sprintf('[Future] Fallback match found: %s matched to %s', $sku, $fallback), 'info');
            } else {
                $this->log(sprintf('[Future] No match found for %s. Normalized keys: %s', $sku, implode(', ', array_keys($normalized))), 'warn');
            }
        }

        return $results;
    }

    /**
     * Override to provide API key connectivity test.
     *
     * @return array{success: bool, message: string}
     */
    public function test_connection(): array {
        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        $api_key = isset($credentials['api_key']) ? trim((string) $credentials['api_key']) : '';

        if ($api_key === '') {
            return [
                'success' => false,
                'message' => __('Future Electronics requires an API Key.', 'quadica-purchasing'),
            ];
        }

        $response = $this->perform_lookup_request(self::TEST_PART_NUMBER, $api_key, 'contains', false);

        if (!$response['success']) {
            if ($response['code'] === 401 || $response['code'] === 403) {
                return [
                    'success' => false,
                    'message' => __('Invalid API Key. Please verify your credentials.', 'quadica-purchasing'),
                ];
            }

            if ($response['code'] >= 400) {
                return [
                    'success' => false,
                    'message' => sprintf(__('API error (HTTP %d). Please check your API Key.', 'quadica-purchasing'), $response['code']),
                ];
            }

            $message = isset($response['error'])
                ? sprintf(__('Connection failed: %s', 'quadica-purchasing'), $response['error'])
                : __('Connection test failed. Please try again.', 'quadica-purchasing');

            return [
                'success' => false,
                'message' => $message,
            ];
        }

        return [
            'success' => true,
            'message' => __('Future Electronics connection successful!', 'quadica-purchasing'),
        ];
    }

    /**
     * Perform lookup request against Future Electronics API.
     *
     * @param string $sku
     * @param string $api_key
     * @param string $lookup_type
     * @param bool   $log_errors
     * @return array{success: bool, data: array, code: int, error?: string}
     */
    private function perform_lookup_request(string $sku, string $api_key, string $lookup_type = 'exact', bool $log_errors = true): array {
        $query_args = [
            'part_number' => $sku,
            'lookup_type' => $lookup_type,
        ];

        $request_url = add_query_arg($query_args, self::LOOKUP_ENDPOINT);

        $response = wp_remote_get($request_url, [
            'timeout' => $this->get_api_timeout(),
            'headers' => $this->build_api_headers($api_key),
        ]);

        if (is_wp_error($response)) {
            if ($log_errors) {
                $this->log(sprintf('Future lookup failed for %s: %s', $sku, $response->get_error_message()), 'error');
            }

            return [
                'success' => false,
                'data' => [],
                'code' => 0,
                'error' => $response->get_error_message(),
            ];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 400) {
            if ($log_errors) {
                $this->log(sprintf('Future lookup returned HTTP %1$d for %2$s.', $code, $sku), 'warn');
            }

            return [
                'success' => false,
                'data' => [],
                'code' => $code,
            ];
        }

        $body = wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            if ($log_errors) {
                $this->log(sprintf('Future lookup returned invalid JSON for %s.', $sku), 'warn');
            }

            return [
                'success' => false,
                'data' => [],
                'code' => $code,
                'error' => __('Invalid JSON response from Future Electronics.', 'quadica-purchasing'),
            ];
        }

        return [
            'success' => true,
            'data' => $decoded,
            'code' => $code,
        ];
    }

    /**
     * Convert lead time value + units to days.
     *
     * @param mixed  $value
     * @param string $units
     */
    private function convert_lead_time_to_days($value, string $units): int {
        if (!is_numeric($value)) {
            if (is_string($value) && preg_match('/(\d+)/', $value, $matches)) {
                $value = (int) $matches[1];
            } else {
                return 0;
            }
        }

        $days = (int) $value;

        if ($days <= 0) {
            return 0;
        }

        if (stripos($units, 'week') !== false) {
            return $days * 7;
        }

        return $days;
    }

    /**
     * Attempt to match a vendor offer to requested SKU ignoring case/suffix variance.
     *
     * @param array<string, array<string, mixed>> $offers
     * @param string $requested_sku
     */
    private function match_offer_to_sku(array $offers, string $requested_sku): ?string {
        foreach ($offers as $sku => $_) {
            if (strcasecmp($sku, $requested_sku) === 0) {
                return $sku;
            }
        }

        return null;
    }

    /**
     * Build standard API headers for Future Electronics.
     */
    private function build_api_headers(string $api_key): array {
        $headers = [
            'Accept' => 'application/json,text/javascript',
            'Content-Type' => 'application/json',
        ];

        if ($api_key !== '') {
            $headers['x-orbweaver-licensekey'] = $api_key;
        }

        return $headers;
    }
}
