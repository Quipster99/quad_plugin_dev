<?php
/**
 * Debug test for PO #278652 deletion issue
 *
 * Run via WP-CLI:
 * wp --path=/www/luxeonstarleds_546/public eval-file /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-po-278652-debug.php
 *
 * @package QuadicaPurchasingManagement\Tests\Smoke
 */

// Ensure we're in WP-CLI context
if (!defined('WP_CLI') || !WP_CLI) {
    echo "Error: This script must be run via WP-CLI.\n";
    exit(1);
}

WP_CLI::line('=== Debugging PO #278652 Deletion Issue ===');

$post_id = 278652;
$post = get_post($post_id);

if (!$post) {
    WP_CLI::error('PO #278652 not found!');
    exit(1);
}

WP_CLI::line('');
WP_CLI::line('Current PO State:');
WP_CLI::line("  Status: {$post->post_status}");
WP_CLI::line("  Modified: {$post->post_modified}");

// Check ACF field
$skus_acf = get_field('skus', $post_id, false);
WP_CLI::line('');
WP_CLI::line('ACF skus field:');
WP_CLI::line('  Type: ' . gettype($skus_acf));
WP_CLI::line('  Count: ' . (is_array($skus_acf) ? count($skus_acf) : 0));
WP_CLI::line('  Is Empty: ' . (empty($skus_acf) ? 'YES' : 'NO'));

// Check legacy meta
$items_meta = get_post_meta($post_id, '_qpm_po_items', true);
WP_CLI::line('');
WP_CLI::line('Legacy _qpm_po_items meta:');
WP_CLI::line('  Type: ' . gettype($items_meta));
WP_CLI::line('  Count: ' . (is_array($items_meta) ? count($items_meta) : 0));
if (is_array($items_meta) && !empty($items_meta)) {
    foreach ($items_meta as $item) {
        WP_CLI::line("  - SKU: {$item['sku']}, Qty: {$item['order_qty']}");
    }
}

// Check previous data
$previous_data = get_post_meta($post_id, '_previous_skus_data', true);
WP_CLI::line('');
WP_CLI::line('_previous_skus_data meta:');
WP_CLI::line('  Type: ' . gettype($previous_data));
WP_CLI::line('  Count: ' . (is_array($previous_data) ? count($previous_data) : 0));

// Check logs
$upload_dir = wp_upload_dir();
$log_file = $upload_dir['basedir'] . '/quadica-purchasing/logs/plugin.log';

WP_CLI::line('');
WP_CLI::line('Checking logs at: ' . $log_file);

if (file_exists($log_file)) {
    $lines = file($log_file);
    $found_logs = array();

    foreach ($lines as $line) {
        if (strpos($line, '278652') !== false) {
            $found_logs[] = $line;
        }
    }

    if (empty($found_logs)) {
        WP_CLI::warning('No log entries found for PO #278652');
    } else {
        WP_CLI::line('Found ' . count($found_logs) . ' log entries:');
        foreach ($found_logs as $log_line) {
            WP_CLI::line('  ' . trim($log_line));
        }
    }
} else {
    WP_CLI::warning('Log file not found');
}

// Check Required SKU backlog
WP_CLI::line('');
WP_CLI::line('Checking Required SKU backlog for LXML-PM01-0090:');

$args = array(
    'post_type' => 'quad_required_sku',
    'post_status' => 'publish',
    'posts_per_page' => -1,
    'meta_query' => array(
        array(
            'key' => 'sku',
            'value' => 'LXML-PM01-0090',
            'compare' => '='
        )
    )
);

$query = new WP_Query($args);

if ($query->have_posts()) {
    WP_CLI::line('Found ' . $query->post_count . ' Required SKU entries:');
    while ($query->have_posts()) {
        $query->the_post();
        $req_id = get_the_ID();
        $quantity = get_field('quantity', $req_id);
        $po_candidate_id = get_field('po_candidate_id', $req_id);
        WP_CLI::line("  - ID: $req_id | Quantity: $quantity | PO Candidate: " . ($po_candidate_id ? $po_candidate_id : 'none'));
    }
    wp_reset_postdata();
} else {
    WP_CLI::error('No Required SKU entries found! The SKU was NOT returned to backlog.', false);
}

WP_CLI::line('');
WP_CLI::line('=== Root Cause Analysis ===');
WP_CLI::line('');
WP_CLI::line('Issue: When the last SKU row was removed from PO #278652:');
WP_CLI::line('  1. ACF skus field became empty (correct)');
WP_CLI::line('  2. Legacy _qpm_po_items meta still contains old data (stale)');
WP_CLI::line('  3. PO was moved to trash (not force deleted)');
WP_CLI::line('  4. SKU was NOT returned to Required SKU backlog');
WP_CLI::line('  5. No redirect happened');
WP_CLI::line('');

// Test what the service WOULD see
WP_CLI::line('=== Simulating BacklogSync Service Logic ===');

// Simulate capture_original_quantities
$rows = get_field('skus', $post_id, false);
if (!is_array($rows)) {
    $rows = get_post_meta($post_id, '_qpm_po_items', true);
    if (!is_array($rows)) {
        $rows = array();
    }
}

WP_CLI::line('');
WP_CLI::line('At capture_original_quantities (priority 6):');
WP_CLI::line('  - Would read: ' . (is_array($rows) ? count($rows) : 0) . ' rows');
WP_CLI::line('  - Data source: ' . (!is_array(get_field('skus', $post_id, false)) && is_array($items_meta) ? 'Legacy _qpm_po_items' : 'ACF skus'));

if (is_array($rows) && !empty($rows)) {
    foreach ($rows as $row) {
        $sku = $row['sku'] ?? 'unknown';
        $qty = $row['order_qty'] ?? $row['required_quantity'] ?? $row['quantity'] ?? 0;
        WP_CLI::line("  - Would cache: $sku => $qty");
    }
}

WP_CLI::line('');
WP_CLI::line('At sync_backlog_on_save (priority 26):');
WP_CLI::line('  - Would read AGAIN from same source');
WP_CLI::line('  - Result: old_map and new_map would be IDENTICAL');
WP_CLI::line('  - Conclusion: No backlog sync would occur!');

WP_CLI::line('');
WP_CLI::line('=== HYPOTHESIS ===');
WP_CLI::line('The service reads from get_field() first, which returns false.');
WP_CLI::line('Then it falls back to _qpm_po_items meta.');
WP_CLI::line('BUT: Both capture_original_quantities AND sync_backlog_on_save');
WP_CLI::line('     use the SAME fallback logic.');
WP_CLI::line('');
WP_CLI::line('When ACF clears the repeater field:');
WP_CLI::line('  1. ACF deletes the field value');
WP_CLI::line('  2. But legacy meta is NOT updated');
WP_CLI::line('  3. Both hooks read the SAME stale data from legacy meta');
WP_CLI::line('  4. old_map == new_map, so no sync happens');
WP_CLI::line('  5. maybe_delete_purchase_order sees !empty($new_map) and returns early');

WP_CLI::success('Analysis complete');
