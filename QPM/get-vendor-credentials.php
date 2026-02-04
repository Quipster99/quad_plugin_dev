<?php
/**
 * Script to retrieve and display vendor API credentials.
 * Run with: wp eval-file get-vendor-credentials.php
 */

// Ensure we're in WP-CLI context
if (!defined('WP_CLI') || !WP_CLI) {
    die('This script must be run via WP-CLI');
}

require_once __DIR__ . '/wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/Vendors/VendorCredentialManager.php';

use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorCredentialManager;

$credential_manager = new VendorCredentialManager();

WP_CLI::line('=== Vendor API Credentials ===');
WP_CLI::line('');

// Digikey credentials
WP_CLI::line('DIGIKEY:');
$digikey_creds = $credential_manager->get_credentials('digikey');
if (!empty($digikey_creds)) {
    WP_CLI::line('  Client ID: ' . ($digikey_creds['client_id'] ?? '[not set]'));
    WP_CLI::line('  Client Secret: ' . ($digikey_creds['client_secret'] ?? '[not set]'));
} else {
    WP_CLI::line('  [No credentials configured]');
}
WP_CLI::line('');

// Mouser credentials
WP_CLI::line('MOUSER:');
$mouser_creds = $credential_manager->get_credentials('mouser');
if (!empty($mouser_creds)) {
    WP_CLI::line('  API Key: ' . ($mouser_creds['api_key'] ?? '[not set]'));
} else {
    WP_CLI::line('  [No credentials configured]');
}
WP_CLI::line('');

// Future Electronics credentials
WP_CLI::line('FUTURE ELECTRONICS:');
$future_creds = $credential_manager->get_credentials('future');
if (!empty($future_creds)) {
    WP_CLI::line('  API Key: ' . ($future_creds['api_key'] ?? '[not set]'));
} else {
    WP_CLI::line('  [No credentials configured]');
}
WP_CLI::line('');

WP_CLI::success('Credentials retrieved successfully');
