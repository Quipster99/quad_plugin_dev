#!/usr/bin/env php
<?php
/**
 * Backfill _qpm_bom_review_notification_sent for existing incomplete BOMs.
 *
 * Purpose: Prevent spam on deployment by marking existing incomplete BOMs as "already notified"
 * so they don't trigger notifications when the new notification system goes live.
 *
 * Usage:
 *   wp eval-file docs/database/backfill-bom-notification-meta.php
 *
 * This is a one-time migration script.
 *
 * @package QuadicaPurchasingManagement
 */

// WP-CLI context check
if (!defined('WP_CLI') || !WP_CLI) {
    die('This script must be run via WP-CLI.' . PHP_EOL);
}

WP_CLI::log('Starting backfill of _qpm_bom_review_notification_sent meta for incomplete BOMs...');

// Query all BOMs that are marked incomplete
$args = [
    'post_type'      => 'quad_order_bom',
    'post_status'    => 'any',
    'posts_per_page' => -1,
    'meta_query'     => [
        [
            'key'     => '_is_incomplete',
            'value'   => '1',
            'compare' => '='
        ]
    ],
    'fields' => 'ids'
];

$bom_ids = get_posts($args);
$count = 0;
$already_set = 0;

if (empty($bom_ids)) {
    WP_CLI::success('No incomplete BOMs found. Nothing to backfill.');
    return;
}

WP_CLI::log(sprintf('Found %d incomplete BOM(s). Processing...', count($bom_ids)));

foreach ($bom_ids as $bom_id) {
    // Only set if not already set (avoid overwriting existing timestamps)
    if (get_post_meta($bom_id, '_qpm_bom_review_notification_sent', true)) {
        $already_set++;
        continue;
    }

    // Mark as notified with current timestamp
    update_post_meta($bom_id, '_qpm_bom_review_notification_sent', time());
    $count++;

    // Log progress every 10 BOMs
    if ($count % 10 === 0) {
        WP_CLI::log(sprintf('Processed %d BOMs...', $count));
    }
}

WP_CLI::success(sprintf(
    'Backfill complete! Set notification meta on %d incomplete BOM(s). %d already had the meta set.',
    $count,
    $already_set
));
