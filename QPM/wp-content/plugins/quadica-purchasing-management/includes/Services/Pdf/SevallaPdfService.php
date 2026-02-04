<?php
/**
 * Sevalla PDF generation service.
 *
 * Sends HTML to the Sevalla PDF API and returns PDF binary data.
 * Follows patterns from AbstractVendorClient for HTTP handling.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Services\Pdf;

use QuadicaPurchasingManagement\Services\LoggingService;
use WP_Error;

class SevallaPdfService {
    private const SETTINGS_OPTION_KEY = 'qpm_sevalla_pdf_settings';
    private const DEFAULT_TIMEOUT = 30;
    private const MIN_TIMEOUT = 5;
    private const MAX_TIMEOUT = 60;

    private SevallaPdfCredentialManager $credentials;
    private ?LoggingService $logger;

    public function __construct(
        SevallaPdfCredentialManager $credentials,
        ?LoggingService $logger = null
    ) {
        $this->credentials = $credentials;
        $this->logger = $logger;
    }

    /**
     * Check if the service is available (credentials configured and enabled).
     *
     * @return bool
     */
    public function is_available(): bool {
        $settings = $this->get_settings();

        if (empty($settings['enabled'])) {
            return false;
        }

        if (empty($settings['endpoint'])) {
            return false;
        }

        return $this->credentials->has_credentials();
    }

    /**
     * Generate a PDF from HTML content.
     *
     * @param string $html The HTML content to convert.
     * @param array<string, mixed> $options Optional PDF options (format, margin, printBackground).
     * @param array<string, string> $metadata Optional metadata for logging (document_type, document_id).
     *
     * @return string|WP_Error PDF binary data on success, WP_Error on failure.
     */
    public function generate_pdf(string $html, array $options = [], array $metadata = []) {
        if (!$this->is_available()) {
            return new WP_Error(
                'sevalla_pdf_unavailable',
                __('Sevalla PDF service is not available. Check configuration.', 'quadica-purchasing')
            );
        }

        if (empty($html)) {
            return new WP_Error(
                'sevalla_pdf_empty_html',
                __('Cannot generate PDF from empty HTML.', 'quadica-purchasing')
            );
        }

        $settings = $this->get_settings();
        $credentials = $this->credentials->get_credentials();
        $endpoint = trailingslashit($settings['endpoint']) . 'api/generate';

        $payload = [
            'html' => $html,
        ];

        if (!empty($options)) {
            $payload['options'] = $this->sanitize_pdf_options($options);
        }

        if (!empty($metadata)) {
            $payload['metadata'] = array_map('sanitize_text_field', $metadata);
        }

        $args = [
            'timeout' => $this->get_timeout(),
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $credentials['api_key'],
                'Accept' => 'application/pdf',
            ],
            'body' => wp_json_encode($payload),
        ];

        $document_id = $metadata['document_id'] ?? 'unknown';
        $this->log(sprintf('Generating PDF for %s', $document_id));

        $response = wp_remote_post($endpoint, $args);

        if (is_wp_error($response)) {
            $this->log(sprintf('HTTP error generating PDF: %s', $response->get_error_message()), 'error');
            return new WP_Error(
                'sevalla_pdf_http_error',
                sprintf(__('Failed to connect to PDF service: %s', 'quadica-purchasing'), $response->get_error_message())
            );
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code === 401) {
            $this->log('PDF service returned 401 Unauthorized', 'error');
            return new WP_Error(
                'sevalla_pdf_unauthorized',
                __('PDF service authentication failed. Check API key.', 'quadica-purchasing')
            );
        }

        if ($code === 429) {
            $this->log('PDF service rate limit exceeded', 'warn');
            return new WP_Error(
                'sevalla_pdf_rate_limited',
                __('PDF service rate limit exceeded. Please try again later.', 'quadica-purchasing')
            );
        }

        if ($code === 408) {
            $this->log('PDF generation timed out', 'warn');
            return new WP_Error(
                'sevalla_pdf_timeout',
                __('PDF generation timed out. The document may be too complex.', 'quadica-purchasing')
            );
        }

        if ($code >= 400) {
            $error_message = 'Unknown error';
            $decoded = json_decode($body, true);
            if (is_array($decoded) && isset($decoded['message'])) {
                $error_message = $decoded['message'];
            }

            $this->log(sprintf('PDF service error (HTTP %d): %s', $code, $error_message), 'error');
            return new WP_Error(
                'sevalla_pdf_api_error',
                sprintf(__('PDF service error: %s', 'quadica-purchasing'), $error_message)
            );
        }

        // Verify we got a PDF
        $content_type = wp_remote_retrieve_header($response, 'content-type');
        if (strpos($content_type, 'application/pdf') === false) {
            $this->log('PDF service returned unexpected content type: ' . $content_type, 'error');
            return new WP_Error(
                'sevalla_pdf_invalid_response',
                __('PDF service returned unexpected response.', 'quadica-purchasing')
            );
        }

        $this->log(sprintf('PDF generated successfully for %s (%d bytes)', $document_id, strlen($body)));

        return $body;
    }

    /**
     * Generate a PDF for a purchase order.
     *
     * @param int $po_id The purchase order post ID.
     * @param string $html The rendered HTML for the PO.
     *
     * @return string|WP_Error PDF binary data on success, WP_Error on failure.
     */
    public function generate_po_pdf(int $po_id, string $html) {
        $po_number = get_field('po', $po_id);
        if (empty($po_number)) {
            $po_number = (string) $po_id;
        }

        $metadata = [
            'document_type' => 'purchase-order',
            'document_id' => 'PO-' . $po_number,
        ];

        $options = [
            'format' => 'Letter',
            'printBackground' => true,
            'margin' => [
                'top' => '0.5in',
                'bottom' => '0.5in',
                'left' => '0.5in',
                'right' => '0.5in',
            ],
        ];

        return $this->generate_pdf($html, $options, $metadata);
    }

    /**
     * Save a PDF for a purchase order to the uploads directory.
     *
     * @param int $po_id The purchase order post ID.
     * @param string $html The rendered HTML for the PO.
     *
     * @return string|WP_Error Path to saved PDF on success, WP_Error on failure.
     */
    public function save_po_pdf(int $po_id, string $html) {
        $pdf = $this->generate_po_pdf($po_id, $html);

        if (is_wp_error($pdf)) {
            return $pdf;
        }

        $po_number = get_field('po', $po_id);
        if (empty($po_number)) {
            $po_number = (string) $po_id;
        }

        $upload_dir = wp_upload_dir();
        $pdf_dir = trailingslashit($upload_dir['basedir']) . 'qpm-pdfs/' . gmdate('Y/m');

        if (!wp_mkdir_p($pdf_dir)) {
            return new WP_Error(
                'sevalla_pdf_dir_error',
                __('Failed to create PDF directory.', 'quadica-purchasing')
            );
        }

        $filename = sprintf('PO-%s-%s.pdf', sanitize_file_name($po_number), gmdate('Ymd-His'));
        $filepath = trailingslashit($pdf_dir) . $filename;

        $result = file_put_contents($filepath, $pdf);

        if ($result === false) {
            return new WP_Error(
                'sevalla_pdf_save_error',
                __('Failed to save PDF file.', 'quadica-purchasing')
            );
        }

        $this->log(sprintf('Saved PDF to %s', $filepath));

        return $filepath;
    }

    /**
     * Test the connection to the Sevalla PDF service.
     *
     * @return array{success: bool, message: string}
     */
    public function test_connection(): array {
        $settings = $this->get_settings();

        if (empty($settings['endpoint'])) {
            return [
                'success' => false,
                'message' => __('Endpoint URL is not configured.', 'quadica-purchasing'),
            ];
        }

        if (!$this->credentials->has_credentials()) {
            return [
                'success' => false,
                'message' => __('API key is not configured.', 'quadica-purchasing'),
            ];
        }

        // Test the health endpoint first
        $health_url = trailingslashit($settings['endpoint']) . 'health';
        $health_response = wp_remote_get($health_url, [
            'timeout' => 10,
        ]);

        if (is_wp_error($health_response)) {
            return [
                'success' => false,
                'message' => sprintf(__('Connection failed: %s', 'quadica-purchasing'), $health_response->get_error_message()),
            ];
        }

        $health_code = (int) wp_remote_retrieve_response_code($health_response);
        if ($health_code !== 200) {
            return [
                'success' => false,
                'message' => sprintf(__('Health check failed (HTTP %d)', 'quadica-purchasing'), $health_code),
            ];
        }

        // Test authentication with a minimal PDF generation request
        $credentials = $this->credentials->get_credentials();
        $generate_url = trailingslashit($settings['endpoint']) . 'api/generate';

        $test_html = '<!DOCTYPE html><html><body><h1>Connection Test</h1></body></html>';

        $response = wp_remote_post($generate_url, [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $credentials['api_key'],
            ],
            'body' => wp_json_encode([
                'html' => $test_html,
                'metadata' => [
                    'document_type' => 'connection-test',
                    'document_id' => 'test-' . time(),
                ],
            ]),
        ]);

        if (is_wp_error($response)) {
            return [
                'success' => false,
                'message' => sprintf(__('PDF generation test failed: %s', 'quadica-purchasing'), $response->get_error_message()),
            ];
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code === 401) {
            return [
                'success' => false,
                'message' => __('Authentication failed. Check your API key.', 'quadica-purchasing'),
            ];
        }

        if ($code >= 400) {
            return [
                'success' => false,
                'message' => sprintf(__('PDF service error (HTTP %d)', 'quadica-purchasing'), $code),
            ];
        }

        $content_type = wp_remote_retrieve_header($response, 'content-type');
        if (strpos($content_type, 'application/pdf') === false) {
            return [
                'success' => false,
                'message' => __('Unexpected response from PDF service.', 'quadica-purchasing'),
            ];
        }

        return [
            'success' => true,
            'message' => __('Connection successful! PDF service is working correctly.', 'quadica-purchasing'),
        ];
    }

    /**
     * Get service settings.
     *
     * @return array<string, mixed>
     */
    public function get_settings(): array {
        $defaults = [
            'endpoint' => '',
            'timeout' => self::DEFAULT_TIMEOUT,
            'enabled' => false,
        ];

        $settings = get_option(self::SETTINGS_OPTION_KEY, []);
        if (!is_array($settings)) {
            return $defaults;
        }

        return array_merge($defaults, $settings);
    }

    /**
     * Update service settings.
     *
     * @param array<string, mixed> $settings
     */
    public function update_settings(array $settings): void {
        $is_cli = (defined('WP_CLI') && WP_CLI);
        if (!$is_cli && !current_user_can(SevallaPdfCredentialManager::REQUIRED_CAPABILITY)) {
            return;
        }

        $existing = $this->get_settings();
        $sanitized = [];

        if (isset($settings['endpoint'])) {
            $sanitized['endpoint'] = esc_url_raw($settings['endpoint']);
        }

        if (isset($settings['timeout'])) {
            $timeout = (int) $settings['timeout'];
            $sanitized['timeout'] = max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, $timeout));
        }

        if (isset($settings['enabled'])) {
            $sanitized['enabled'] = (bool) $settings['enabled'];
        }

        $merged = array_merge($existing, $sanitized);
        update_option(self::SETTINGS_OPTION_KEY, $merged, false);

        $this->log('Updated Sevalla PDF settings.');
    }

    /**
     * Get configured timeout.
     *
     * @return int Timeout in seconds.
     */
    private function get_timeout(): int {
        $settings = $this->get_settings();
        $timeout = (int) ($settings['timeout'] ?? self::DEFAULT_TIMEOUT);
        return max(self::MIN_TIMEOUT, min(self::MAX_TIMEOUT, $timeout));
    }

    /**
     * Sanitize PDF options for the API request.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function sanitize_pdf_options(array $options): array {
        $sanitized = [];

        $allowed_formats = ['Letter', 'Legal', 'Tabloid', 'Ledger', 'A0', 'A1', 'A2', 'A3', 'A4', 'A5', 'A6'];
        if (isset($options['format']) && in_array($options['format'], $allowed_formats, true)) {
            $sanitized['format'] = $options['format'];
        }

        if (isset($options['printBackground'])) {
            $sanitized['printBackground'] = (bool) $options['printBackground'];
        }

        if (isset($options['margin']) && is_array($options['margin'])) {
            $sanitized['margin'] = [];
            foreach (['top', 'bottom', 'left', 'right'] as $side) {
                if (isset($options['margin'][$side])) {
                    $value = sanitize_text_field($options['margin'][$side]);
                    // Validate margin format (e.g., "0.5in", "10mm")
                    if (preg_match('/^\d+(\.\d+)?(in|cm|mm|px|pt)$/', $value)) {
                        $sanitized['margin'][$side] = $value;
                    }
                }
            }
        }

        return $sanitized;
    }

    private function log(string $message, string $level = 'info'): void {
        if (!$this->logger instanceof LoggingService) {
            return;
        }

        switch ($level) {
            case 'error':
                $this->logger->error('[SevallaPDF] ' . $message);
                break;
            case 'warn':
                $this->logger->warn('[SevallaPDF] ' . $message);
                break;
            default:
                $this->logger->info('[SevallaPDF] ' . $message);
        }
    }
}
