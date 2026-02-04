<?php
/**
 * Test Candidate 277296 Rendering
 *
 * Usage: wp eval-file test_candidate_277296.php
 */

$candidate_id = 277296;

echo "=== Testing Candidate $candidate_id ===" . PHP_EOL . PHP_EOL;

$vendor = get_field('vendor', $candidate_id);
$custom_vendor = get_field('custom_vendor', $candidate_id);
$stored_alias = get_post_meta($candidate_id, '_qpm_candidate_api_vendor', true);
$manual_selection_at = get_post_meta($candidate_id, '_qpm_candidate_vendor_selected_at', true);

echo "Field values:" . PHP_EOL;
echo "  vendor: " . var_export($vendor, true) . PHP_EOL;
echo "  custom_vendor: " . var_export($custom_vendor, true) . PHP_EOL;
echo "  _qpm_candidate_api_vendor: '$stored_alias'" . PHP_EOL;
echo "  _qpm_candidate_vendor_selected_at: '$manual_selection_at'" . PHP_EOL;

echo PHP_EOL . "Logic flow:" . PHP_EOL;

$vendor_string = trim((string) $vendor);
echo "  vendor_string: '$vendor_string'" . PHP_EOL;

$api_vendor = $stored_alias !== '' ? $stored_alias : '';
echo "  api_vendor: '$api_vendor'" . PHP_EOL;

$needs_selection = ($vendor_string === '');
echo "  needs_selection (vendor empty): " . ($needs_selection ? 'true' : 'false') . PHP_EOL;

if (!$needs_selection && $api_vendor !== '' && $manual_selection_at <= 0) {
    $needs_selection = true;
    echo "  needs_selection (has API vendor but no manual selection): true" . PHP_EOL;
}

echo PHP_EOL;
echo "Button should show: " . ($api_vendor !== '' ? 'YES' : 'NO') . PHP_EOL;
echo "Display value: " . ($needs_selection ? 'Selection Needed' : $vendor_string) . PHP_EOL;

// Simulate the column rendering
echo PHP_EOL . "Simulating column render:" . PHP_EOL;
ob_start();
do_action('manage_quad_po_candidate_posts_custom_column', '110fbb0a85e354', $candidate_id);
$output = ob_get_clean();

echo "Output:" . PHP_EOL;
echo $output . PHP_EOL;

if (strpos($output, 'qpm-compare-vendors-button') !== false) {
    echo PHP_EOL . "✓ Button IS in output" . PHP_EOL;
} else {
    echo PHP_EOL . "✗ Button NOT in output" . PHP_EOL;
}
