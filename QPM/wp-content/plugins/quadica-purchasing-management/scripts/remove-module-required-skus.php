<?php
/**
 * Remove module SKUs from Required SKU backlog.
 *
 * Usage (dry run): DRY_RUN=1 wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/remove-module-required-skus.php
 * Usage (delete):   wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/remove-module-required-skus.php
 */

if (!defined('ABSPATH')) {
    exit;
}

$dry_run = !empty(getenv('DRY_RUN')) || (defined('DRY_RUN') && DRY_RUN);
$module_types = ['led_module', 'color_mixer', 'colour_mixer', 'special_order', 'led module', 'color mixer', 'colour mixer', 'special order'];
$deleted = 0;
$kept = 0;
$missing_product = 0;
$batch_size = 200;
$offset = 0;

WP_CLI::log($dry_run ? 'Dry run: will list module SKUs to remove.' : 'Removing module SKUs from Required SKU backlog...');

do {
    $query = new WP_Query([
        'post_type'      => 'quad_required_sku',
        'post_status'    => 'any',
        'posts_per_page' => $batch_size,
        'offset'         => $offset,
        'fields'         => 'ids',
        'orderby'        => 'ID',
        'order'          => 'ASC',
    ]);

    if (!$query->have_posts()) {
        break;
    }

    foreach ($query->posts as $post_id) {
        $sku = '';
        if (function_exists('get_field')) {
            $sku = (string) get_field('sku', $post_id);
        }
        if ($sku === '') {
            $sku = (string) get_post_meta($post_id, 'sku', true);
        }
        $sku = trim($sku);

        if ($sku === '') {
            $kept++;
            continue;
        }

        $product_id = function_exists('wc_get_product_id_by_sku') ? wc_get_product_id_by_sku($sku) : 0;
        if (!$product_id) {
            $missing_product++;
            continue;
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            $missing_product++;
            continue;
        }

        $raw_type = (string) $product->get_meta('product_type', true);
        $type = normalise_product_type($raw_type);

        $is_module = in_array($type, $module_types, true);

        if ($is_module) {
            if ($dry_run) {
                WP_CLI::log(sprintf('[DRY RUN] Would delete Required SKU #%d (%s) product_type=%s product_id=%d', $post_id, $sku, $raw_type, $product_id));
            } else {
                wp_delete_post($post_id, true);
                WP_CLI::log(sprintf('Deleted Required SKU #%d (%s) product_type=%s product_id=%d', $post_id, $sku, $raw_type, $product_id));
            }
            $deleted++;
        } else {
            $kept++;
        }
    }

    $offset += $batch_size;
} while ($query->post_count === $batch_size);

WP_CLI::success(sprintf('Done. Deleted: %d, Kept: %d, Missing product: %d%s', $deleted, $kept, $missing_product, $dry_run ? ' (dry run)' : ''));

function normalise_product_type(string $value): string {
    $value = strtolower(trim($value));
    if ($value === '') {
        return '';
    }

    $value = str_replace(['_', '-'], ' ', $value);
    $value = preg_replace('/\s+/', ' ', $value);

    return $value;
}
