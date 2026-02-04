<?php
/**
 * Manages API credentials for the Sevalla PDF service.
 *
 * Stores API key encrypted in WordPress options using AES-256-CBC,
 * following the same patterns as VendorCredentialManager.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Services\Pdf;

use QuadicaPurchasingManagement\Services\LoggingService;

class SevallaPdfCredentialManager {
    private const OPTION_KEY = 'qpm_sevalla_pdf_credentials';

    /**
     * Credential keys that should be encrypted at rest.
     */
    private const ENCRYPTED_KEYS = [
        'api_key',
    ];

    /**
     * Capability required to manage credentials via the admin UI.
     */
    public const REQUIRED_CAPABILITY = 'manage_woocommerce';

    private ?LoggingService $logger;

    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger;
    }

    /**
     * Retrieve credentials for the Sevalla PDF service.
     *
     * @return array<string, string>
     */
    public function get_credentials(): array {
        $credentials = get_option(self::OPTION_KEY, []);
        if (!is_array($credentials)) {
            return [];
        }

        // Decrypt encrypted credential values
        $decrypted = [];
        foreach ($credentials as $key => $value) {
            if (in_array($key, self::ENCRYPTED_KEYS, true) && !empty($value)) {
                $decrypted[$key] = $this->decrypt_value($value);
            } else {
                $decrypted[$key] = $value;
            }
        }

        return $decrypted;
    }

    /**
     * Persist credentials for the Sevalla PDF service.
     *
     * @param array<string, string> $credentials
     */
    public function store_credentials(array $credentials): void {
        // Allow in WP-CLI context OR if user has the required capability
        $is_cli = (defined('WP_CLI') && WP_CLI);
        if (!$is_cli && !current_user_can(self::REQUIRED_CAPABILITY)) {
            return;
        }

        $existing = get_option(self::OPTION_KEY, []);
        if (!is_array($existing)) {
            $existing = [];
        }

        $processed = [];
        foreach ($credentials as $key => $value) {
            // Skip placeholder values (masked credentials that weren't changed)
            if ($value === '**********') {
                continue;
            }

            $sanitized = sanitize_text_field((string) $value);

            // Encrypt sensitive credential values
            if (in_array($key, self::ENCRYPTED_KEYS, true) && !empty($sanitized)) {
                $processed[$key] = $this->encrypt_value($sanitized);
            } else {
                $processed[$key] = $sanitized;
            }
        }

        // Merge with existing credentials to preserve unchanged values
        $merged = array_merge($existing, $processed);

        update_option(self::OPTION_KEY, $merged, false);
        $this->log('Updated Sevalla PDF credentials.');
    }

    /**
     * Check if credentials are configured.
     *
     * @return bool
     */
    public function has_credentials(): bool {
        $credentials = $this->get_credentials();
        return !empty($credentials['api_key']);
    }

    /**
     * Clear all stored credentials.
     */
    public function clear_credentials(): void {
        $is_cli = (defined('WP_CLI') && WP_CLI);
        if (!$is_cli && !current_user_can(self::REQUIRED_CAPABILITY)) {
            return;
        }

        delete_option(self::OPTION_KEY);
        $this->log('Cleared Sevalla PDF credentials.');
    }

    /**
     * Encrypt a credential value using AES-256-CBC.
     *
     * Uses WordPress salts for key and IV derivation per SECURITY.md standards.
     *
     * @param string $value The plaintext value to encrypt.
     * @return string Base64-encoded encrypted value.
     */
    private function encrypt_value(string $value): string {
        $key = substr(wp_salt(), 0, 32); // 256-bit key
        $iv = substr(wp_salt('secure_auth'), 0, 16); // 128-bit IV

        $encrypted = openssl_encrypt($value, 'AES-256-CBC', $key, 0, $iv);

        if ($encrypted === false) {
            $this->log('Failed to encrypt credential value');
            return '';
        }

        return base64_encode($encrypted);
    }

    /**
     * Decrypt a credential value using AES-256-CBC.
     *
     * Uses WordPress salts for key and IV derivation per SECURITY.md standards.
     *
     * @param string $encrypted_value Base64-encoded encrypted value.
     * @return string Decrypted plaintext value.
     */
    private function decrypt_value(string $encrypted_value): string {
        $key = substr(wp_salt(), 0, 32); // 256-bit key
        $iv = substr(wp_salt('secure_auth'), 0, 16); // 128-bit IV

        $decoded = base64_decode($encrypted_value, true);
        if ($decoded === false) {
            $this->log('Failed to decode encrypted credential value');
            return '';
        }

        $decrypted = openssl_decrypt($decoded, 'AES-256-CBC', $key, 0, $iv);

        if ($decrypted === false) {
            $this->log('Failed to decrypt credential value');
            return '';
        }

        return $decrypted;
    }

    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }
}
