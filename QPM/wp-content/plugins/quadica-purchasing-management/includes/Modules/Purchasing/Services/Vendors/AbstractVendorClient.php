<?php
/**
 * Base vendor client with HTTP helpers and credential storage.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors;

use QuadicaPurchasingManagement\Services\LoggingService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorSkuMappingService;

abstract class AbstractVendorClient implements VendorClientInterface {
    protected VendorCredentialManager $credentials;

    protected VendorRateLimiter $rate_limiter;

    protected ?LoggingService $logger;

    protected ?VendorSkuMappingService $sku_mapping;

    /**
     * Minimum seconds between requests for this vendor.
     */
    protected int $rate_limit_interval = 5;

    /**
     * Default API timeout in seconds.
     */
    private const DEFAULT_TIMEOUT = 15;

    public function __construct(
        VendorCredentialManager $credentials,
        VendorRateLimiter $rate_limiter,
        ?LoggingService $logger = null,
        ?VendorSkuMappingService $sku_mapping = null
    ) {
        $this->credentials = $credentials;
        $this->rate_limiter = $rate_limiter;
        $this->logger = $logger;
        $this->sku_mapping = $sku_mapping;
    }

    /**
     * Get configured API timeout from WordPress options.
     *
     * @return int Timeout in seconds (5-60 range)
     */
    protected function get_api_timeout(): int {
        $timeout = (int) get_option('qpm_api_timeout', self::DEFAULT_TIMEOUT);
        return max(5, min(60, $timeout));
    }

    public function fetch_availability(array $skus): array {
        $skus = array_values(array_filter(array_map('sanitize_text_field', $skus)));
        if (empty($skus)) {
            return [];
        }

        if (!$this->rate_limiter->can_request($this->get_vendor_id())) {
            $this->log(sprintf('Rate limited request for %s – skipping fetch.', $this->get_vendor_id()));
            return [];
        }

        // Translate internal SKUs to vendor-specific SKUs
        $translated_skus = $this->translate_skus($skus);

        $payload = $this->build_request_payload($translated_skus);
        $endpoint = $this->get_endpoint();

        $args = [
            'timeout' => $this->get_api_timeout(),
            'headers' => $this->build_headers(),
        ];

        if (!empty($payload)) {
            $args['body'] = wp_json_encode($payload);
            $response = wp_remote_post($endpoint, $args);
        } else {
            $response = wp_remote_get($endpoint, $args);
        }

        if (is_wp_error($response)) {
            $this->log(sprintf('HTTP error contacting %s: %s', $this->get_vendor_id(), $response->get_error_message()), 'error');
            return [];
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        // Handle 401 Unauthorized - attempt automatic token refresh and retry once
        if ($code === 401 && $this->get_token_endpoint() !== '') {
            $this->log(sprintf('Vendor %s responded with HTTP 401. Attempting automatic token refresh...', $this->get_vendor_id()), 'warn');

            $refresh_success = $this->refresh_token();

            if ($refresh_success) {
                $this->log(sprintf('Token refresh successful for %s. Retrying request...', $this->get_vendor_id()), 'info');

                // Rebuild headers with new token
                $args['headers'] = $this->build_headers();

                // Retry the request
                if (!empty($payload)) {
                    $response = wp_remote_post($endpoint, $args);
                } else {
                    $response = wp_remote_get($endpoint, $args);
                }

                if (is_wp_error($response)) {
                    $this->log(sprintf('HTTP error on retry for %s: %s', $this->get_vendor_id(), $response->get_error_message()), 'error');
                    return [];
                }

                $code = (int) wp_remote_retrieve_response_code($response);
                if ($code >= 400) {
                    $this->log(sprintf('Vendor %s responded with HTTP %d on retry.', $this->get_vendor_id(), $code), 'error');
                    return [];
                }

                // Success - continue with normalized response below
                $this->log(sprintf('Retry successful for %s', $this->get_vendor_id()), 'info');
            } else {
                $this->log(sprintf('Token refresh failed for %s. Cannot retry request.', $this->get_vendor_id()), 'error');
                return [];
            }
        } elseif ($code >= 400) {
            $this->log(sprintf('Vendor %s responded with HTTP %d.', $this->get_vendor_id(), $code), 'error');
            return [];
        }

        $body = wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            $this->log(sprintf('Vendor %s returned unexpected payload.', $this->get_vendor_id()), 'warn');
            return [];
        }

        return $this->normalize_response($decoded);
    }

    public function refresh_token(): bool {
        $endpoint = $this->get_token_endpoint();
        if ($endpoint === '') {
            return false;
        }

        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        if (empty($credentials['client_id']) || empty($credentials['client_secret'])) {
            $this->log(sprintf('Missing client credentials for %s token refresh.', $this->get_vendor_id()), 'warn');
            return false;
        }

        $args = [
            'timeout' => $this->get_api_timeout(),
            'headers' => [
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'body'    => $this->build_token_request_body($credentials),
        ];

        /**
         * Token refresh uses documented WP HTTP API helper.
         */
        $response = wp_remote_post($endpoint, $args);
        if (is_wp_error($response)) {
            $this->log(sprintf('Token refresh failed for %s: %s', $this->get_vendor_id(), $response->get_error_message()), 'error');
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
     * Test the vendor API connection with current credentials.
     *
     * Default implementation attempts to fetch token (for OAuth vendors)
     * or makes a minimal test request. Individual vendor clients can override
     * this method for vendor-specific test approaches.
     *
     * @return array{success: bool, message: string}
     */
    public function test_connection(): array {
        $vendor_name = ucfirst($this->get_vendor_id());

        // Check if credentials exist
        $credentials = $this->credentials->get_credentials($this->get_vendor_id());
        if (empty($credentials)) {
            return [
                'success' => false,
                'message' => sprintf('No credentials configured for %s.', $vendor_name),
            ];
        }

        // Determine test approach based on vendor type
        $token_endpoint = $this->get_token_endpoint();

        if (!empty($token_endpoint)) {
            // OAuth vendor - test by refreshing token
            return $this->test_oauth_connection($vendor_name, $credentials, $token_endpoint);
        } else {
            // API key vendor - test by making minimal request
            return $this->test_api_key_connection($vendor_name, $credentials);
        }
    }

    /**
     * Test OAuth connection by attempting token refresh.
     *
     * @param string $vendor_name
     * @param array<string, string> $credentials
     * @param string $token_endpoint
     *
     * @return array{success: bool, message: string}
     */
    protected function test_oauth_connection(string $vendor_name, array $credentials, string $token_endpoint): array {
        if (empty($credentials['client_id']) || empty($credentials['client_secret'])) {
            return [
                'success' => false,
                'message' => sprintf('%s requires both Client ID and Client Secret.', $vendor_name),
            ];
        }

        $args = [
            'timeout' => $this->get_api_timeout(),
            'body'    => $this->build_token_request_body($credentials),
        ];

        $response = wp_remote_post($token_endpoint, $args);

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
                'message' => 'Invalid credentials. Please verify your Client ID and Client Secret.',
            ];
        }

        if ($code >= 400) {
            return [
                'success' => false,
                'message' => sprintf('API error (HTTP %d). Please check your credentials.', $code),
            ];
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['access_token'])) {
            return [
                'success' => false,
                'message' => 'Unexpected API response. Please verify your credentials.',
            ];
        }

        return [
            'success' => true,
            'message' => sprintf('%s connection successful!', $vendor_name),
        ];
    }

    /**
     * Test API key connection by making minimal request.
     *
     * @param string $vendor_name
     * @param array<string, string> $credentials
     *
     * @return array{success: bool, message: string}
     */
    protected function test_api_key_connection(string $vendor_name, array $credentials): array {
        if (empty($credentials['api_key'])) {
            return [
                'success' => false,
                'message' => sprintf('%s requires an API Key.', $vendor_name),
            ];
        }

        $endpoint = $this->get_endpoint();
        $args = [
            'timeout' => $this->get_api_timeout(),
            'headers' => $this->build_headers(),
            'body'    => wp_json_encode([]),
        ];

        $response = wp_remote_post($endpoint, $args);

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

        return [
            'success' => true,
            'message' => sprintf('%s connection successful!', $vendor_name),
        ];
    }

    /**
     * Translate internal SKUs to vendor-specific SKUs.
     *
     * Uses VendorSkuMappingService to look up vendor-specific part numbers.
     * Falls back to internal SKU if no mapping exists.
     *
     * @param array<int, string> $skus Internal SKUs
     *
     * @return array<int, string> Vendor-specific SKUs (or internal SKUs if no mapping)
     */
    protected function translate_skus(array $skus): array {
        // If no mapping service available, return SKUs unchanged
        if (!$this->sku_mapping instanceof VendorSkuMappingService) {
            return $skus;
        }

        return $this->sku_mapping->translate_skus($skus, $this->get_vendor_id());
    }

    /**
     * Select the best unit price from price breaks based on required quantity.
     *
     * Finds the highest quantity break that the required quantity qualifies for.
     * If required quantity is below all breaks, returns the first (lowest) break price.
     *
     * @param array<int, array{qty: int, unit_price: float}> $price_breaks Sorted ascending by qty
     * @param int $required_qty The quantity being ordered
     *
     * @return float The selected unit price, or 0.0 if no breaks available
     */
    public static function select_price_for_quantity(array $price_breaks, int $required_qty): float {
        if (empty($price_breaks)) {
            return 0.0;
        }

        // Price breaks should already be sorted ascending by qty
        // Find the highest break where qty <= required_qty
        $selected_price = $price_breaks[0]['unit_price']; // Default to first break

        foreach ($price_breaks as $break) {
            if ($break['qty'] <= $required_qty) {
                $selected_price = $break['unit_price'];
            } else {
                // Breaks are sorted ascending, so once we exceed required_qty, stop
                break;
            }
        }

        return (float) $selected_price;
    }

    protected function log(string $message, string $level = 'info'): void {
        if (!$this->logger instanceof LoggingService) {
            return;
        }

        switch ($level) {
            case 'error':
                $this->logger->error($message);
                break;
            case 'warn':
                $this->logger->warn($message);
                break;
            default:
                $this->logger->info($message);
        }
    }

    /**
     * Provide request payload for a vendor availability query.
     *
     * @param array<int, string> $skus
     *
     * @return array<string, mixed>
     */
    abstract protected function build_request_payload(array $skus): array;

    /**
     * Provide HTTP headers for the vendor API call.
     *
     * @return array<string, string>
     */
    abstract protected function build_headers(): array;

    /**
     * Convert vendor API response into normalized availability data.
     *
     * @param array<string, mixed> $response
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function normalize_response(array $response): array;

    /**
     * Provide the base endpoint for availability requests.
     */
    abstract protected function get_endpoint(): string;

    /**
     * Provide token endpoint when refresh support is available.
     */
    abstract protected function get_token_endpoint(): string;

    /**
     * Build the token request body for a refresh operation.
     *
     * @param array<string, string> $credentials
     *
     * @return array<string, string>
     */
    abstract protected function build_token_request_body(array $credentials): array;
}
