<?php
/**
 * Digi-Key availability client.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors;

class DigikeyVendorClient extends AbstractVendorClient {
    public function get_vendor_id(): string {
        return 'digikey';
    }

    protected function build_request_payload(array $skus): array {
        // DigiKey v4 API uses Keywords field
        return [
            'Keywords' => $skus[0] ?? '',  // v4 API searches one part at a time
            'RecordCount' => 1,
        ];
    }

    protected function build_headers(): array {
        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];

        if (!empty($credentials['client_id'])) {
            $headers['X-DIGIKEY-Client-Id'] = $credentials['client_id'];
        }

        if (!empty($credentials['access_token'])) {
            $headers['Authorization'] = 'Bearer ' . $credentials['access_token'];
        }

        return $headers;
    }

    protected function normalize_response(array $response): array {
        // DigiKey v4 API returns Products array
        if (!isset($response['Products'][0])) {
            return [];
        }

        $product = $response['Products'][0];
        $sku = sanitize_text_field((string) ($product['ManufacturerProductNumber'] ?? $product['ManufacturerPartNumber'] ?? $product['DigiKeyPartNumber'] ?? ''));

        if (empty($sku)) {
            return [];
        }

        // Convert lead weeks to days
        $lead_time_days = 0;
        if (isset($product['ManufacturerLeadWeeks']) && is_numeric($product['ManufacturerLeadWeeks'])) {
            $lead_time_days = (int) ($product['ManufacturerLeadWeeks'] * 7);
        }

        // Extract price breaks from StandardPricing array
        $price_breaks = [];
        $unit_price = 0.0;

        if (isset($product['ProductVariations'][0]['StandardPricing']) && is_array($product['ProductVariations'][0]['StandardPricing'])) {
            foreach ($product['ProductVariations'][0]['StandardPricing'] as $break) {
                if (isset($break['BreakQuantity']) && isset($break['UnitPrice'])) {
                    $price_breaks[] = [
                        'qty' => (int) $break['BreakQuantity'],
                        'unit_price' => (float) $break['UnitPrice'],
                    ];
                }
            }
        }

        // Sort by quantity ascending
        usort($price_breaks, static fn($a, $b) => $a['qty'] <=> $b['qty']);

        // Default unit_price to first break (will be overridden by price selection in AJAX handler)
        if (!empty($price_breaks)) {
            $unit_price = $price_breaks[0]['unit_price'];
        } elseif (isset($product['UnitPrice'])) {
            $unit_price = (float) $product['UnitPrice'];
        }

        $normalized = [];
        $normalized[$sku] = [
            'vendor' => $this->get_vendor_id(),
            'sku' => $sku,
            'part_number' => $sku,
            'quantity_available' => isset($product['QuantityAvailable']) ? (int) $product['QuantityAvailable'] : 0,
            'lead_time_days' => $lead_time_days,
            'unit_price' => $unit_price,
            'price_breaks' => $price_breaks,
            'last_updated' => time(),
        ];

        return $normalized;
    }

    protected function get_endpoint(): string {
        return 'https://api.digikey.com/products/v4/search/keyword';
    }

    protected function get_token_endpoint(): string {
        return 'https://api.digikey.com/v1/oauth2/token';
    }

    protected function build_token_request_body(array $credentials): array {
        return [
            'grant_type' => 'client_credentials',
            'scope'      => 'productinformation',
        ];
    }

    /**
     * Request an OAuth token using HTTP Basic authentication.
     *
     * @param array<string, string> $credentials
     * @return array|\WP_Error
     */
    private function request_token(array $credentials) {
        $client_id = isset($credentials['client_id']) ? trim((string) $credentials['client_id']) : '';
        $client_secret = isset($credentials['client_secret']) ? trim((string) $credentials['client_secret']) : '';

        if ($client_id === '' || $client_secret === '') {
            return new \WP_Error(
                'missing_credentials',
                __('Digikey requires both Client ID and Client Secret.', 'quadica-purchasing')
            );
        }

        $authorization = base64_encode($client_id . ':' . $client_secret);

        $args = [
            'timeout' => $this->get_api_timeout(),
            'headers' => [
                'Content-Type'  => 'application/x-www-form-urlencoded',
                'Authorization' => 'Basic ' . $authorization,
            ],
            'body'    => $this->build_token_request_body($credentials),
        ];

        return wp_remote_post($this->get_token_endpoint(), $args);
    }

    /**
     * Override to ensure OAuth request uses required headers.
     */
    public function refresh_token(): bool {
        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        $response = $this->request_token($credentials);

        if (is_wp_error($response)) {
            $this->log(sprintf('Token refresh failed for %s: %s', $this->get_vendor_id(), $response->get_error_message()), 'error');
            return false;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 400) {
            $this->log(sprintf('Token refresh returned HTTP %d for %s.', $code, $this->get_vendor_id()), 'warn');
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['access_token'])) {
            $this->log(sprintf('Token refresh missing access_token for %s.', $this->get_vendor_id()), 'warn');
            return false;
        }

        $credentials['access_token'] = sanitize_text_field((string) $body['access_token']);

        if (!empty($body['expires_in'])) {
            $credentials['expires_at'] = (string) (time() + (int) $body['expires_in']);
        }

        $this->credentials->store_credentials($this->get_vendor_id(), $credentials);
        $this->log(sprintf('Refreshed %s access token.', $this->get_vendor_id()));

        return true;
    }

    /**
     * Override to ensure credential test mirrors production token request.
     *
     * @return array{success: bool, message: string}
     */
    public function test_connection(): array {
        $response = $this->request_token($this->credentials->get_credentials($this->get_vendor_id()));

        if (is_wp_error($response)) {
            return [
                'success' => false,
                'message' => $response->get_error_message(),
            ];
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code === 401 || $code === 403) {
            return [
                'success' => false,
                'message' => __('Invalid credentials. Please verify your Client ID and Client Secret.', 'quadica-purchasing'),
            ];
        }

        if ($code >= 400) {
            return [
                'success' => false,
                'message' => sprintf(__('API error (HTTP %d). Please check your credentials.', 'quadica-purchasing'), $code),
            ];
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['access_token'])) {
            return [
                'success' => false,
                'message' => __('Unexpected API response. Please verify your credentials.', 'quadica-purchasing'),
            ];
        }

        return [
            'success' => true,
            'message' => __('Digikey connection successful!', 'quadica-purchasing'),
        ];
    }
}
