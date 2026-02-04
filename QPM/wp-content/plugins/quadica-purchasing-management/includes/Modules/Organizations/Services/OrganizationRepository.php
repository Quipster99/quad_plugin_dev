<?php
/**
 * Data helper for Organizations module.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Organizations\Services;

use WP_Post;

use function absint;
use function array_map;
use function array_values;
use function floatval;
use function function_exists;
use function get_field;
use function get_post;
use function get_post_meta;
use function maybe_unserialize;
use function sanitize_email;
use function sanitize_text_field;
use function usort;
use function wp_cache_delete;
use function wp_cache_get;
use function wp_cache_set;
use function wp_json_encode;
use wpdb;
use const MINUTE_IN_SECONDS;

class OrganizationRepository {
    /**
     * Fetch the underlying post if available.
     */
    public function get_post(int $post_id): ?WP_Post {
        $post = get_post($post_id);

        return $post instanceof WP_Post ? $post : null;
    }

    /**
     * Retrieve the organization identifier.
     */
    public function get_organization_id(int $post_id): string {
        return sanitize_text_field((string) get_post_meta($post_id, 'organization_id', true));
    }

    /**
     * Retrieve the primary organization name from ACF/meta.
     */
    public function get_organization_name(int $post_id): string {
        $value = function_exists('get_field') ? get_field('organization_name', $post_id) : get_post_meta($post_id, 'organization_name', true);
        $value = sanitize_text_field((string) $value);

        if ($value !== '') {
            return $value;
        }

        $post = get_post($post_id);

        if ($post instanceof WP_Post) {
            return sanitize_text_field($post->post_title);
        }

        return '';
    }

    /**
     * Determine whether the account is on hold.
     */
    public function is_on_hold(int $post_id): bool {
        $value = get_post_meta($post_id, 'account_on_hold', true);

        if ($value === '') {
            return false;
        }

        return (int) $value === 1;
    }

    /**
     * Number of assigned front-end customer contacts.
     */
    public function get_assigned_customer_count(int $post_id): int {
        return count($this->get_assigned_customers($post_id));
    }

    /**
     * Fetch sanitized customer assignment rows.
     */
    public function get_assigned_customers(int $post_id): array {
        $rows = function_exists('get_field') ? get_field('assigned_users', $post_id) : [];

        if (!is_array($rows)) {
            return [];
        }

        $sanitized = [];

        foreach ($rows as $row) {
            $email = isset($row['customer_email']) ? sanitize_email($row['customer_email']) : '';
            $name = isset($row['customer_name']) ? sanitize_text_field((string) $row['customer_name']) : '';

            if ($email === '' && $name === '') {
                continue;
            }

            $sanitized[] = [
                'customer_email' => $email,
                'customer_name' => $name,
                'ai_score' => isset($row['ai_score']) ? floatval($row['ai_score']) : null,
                'ai_reasoning' => isset($row['ai_reasoning']) ? sanitize_text_field((string) $row['ai_reasoning']) : '',
            ];
        }

        return $sanitized;
    }

    /**
     * Fetch WordPress user assignments as integer IDs.
     */
    public function get_assigned_wp_user_ids(int $post_id): array {
        $value = function_exists('get_field') ? get_field('assigned_wp_users', $post_id, false) : get_post_meta($post_id, 'assigned_wp_users', true);

        if (is_string($value) && $value !== '') {
            $value = maybe_unserialize($value);
        }

        if (!is_array($value)) {
            return [];
        }

        $ids = array_map('absint', $value);
        $ids = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));

        return $ids;
    }

    /**
     * Fetch sanitized special pricing rows.
     */
    public function get_special_pricing(int $post_id): array {
        $rows = function_exists('get_field') ? get_field('special_pricing', $post_id) : [];

        if (!is_array($rows)) {
            return [];
        }

        $sanitized = [];

        foreach ($rows as $row) {
            $sku = isset($row['sku']) ? sanitize_text_field((string) $row['sku']) : '';

            if ($sku === '') {
                continue;
            }

            $entry = [
                'sku' => $sku,
                'special_price' => isset($row['special_price']) ? floatval($row['special_price']) : null,
                'minimum_quantity' => isset($row['minimum_quantity']) ? absint($row['minimum_quantity']) : null,
                'valid_from' => isset($row['valid_from']) ? sanitize_text_field((string) $row['valid_from']) : '',
                'valid_to' => isset($row['valid_to']) ? sanitize_text_field((string) $row['valid_to']) : '',
            ];

            if (isset($row['description'])) {
                $entry['description'] = sanitize_text_field((string) $row['description']);
            }

            $sanitized[] = $entry;
        }

        if (count($sanitized) > 1) {
            usort(
                $sanitized,
                static fn(array $a, array $b): int => strcmp($a['sku'], $b['sku'])
            );
        }

        return $sanitized;
    }

    /**
     * Snapshot of tracked fields for diffing and downstream listeners.
     */
    public function get_snapshot(int $post_id): array {
        return [
            'organization_id' => $this->get_organization_id($post_id),
            'account_on_hold' => $this->is_on_hold($post_id),
            'assigned_wp_users' => $this->get_assigned_wp_user_ids($post_id),
            'assigned_customers' => $this->get_assigned_customers($post_id),
            'special_pricing' => $this->get_special_pricing($post_id),
        ];
    }

    /**
     * Generate a hashable representation to compare complex snapshots.
     */
    public function snapshot_hash(array $snapshot): string {
        return wp_json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Count organizations matching an "on hold" status.
     */
    public function count_on_hold(): int {
        $cached = wp_cache_get('qpm_org_on_hold_count', 'quadica');
        if ($cached !== false) {
            return (int) $cached;
        }

        global $wpdb;
        $sql = $wpdb->prepare(
            "SELECT COUNT(1)
            FROM {$wpdb->posts} AS p
            INNER JOIN {$wpdb->postmeta} AS pm
                ON pm.post_id = p.ID
            WHERE p.post_type = %s
              AND p.post_status NOT IN ('trash', 'auto-draft')
              AND pm.meta_key = 'account_on_hold'
              AND pm.meta_value = '1'",
            'quad_organization'
        );

        $count = (int) $wpdb->get_var($sql);
        wp_cache_set('qpm_org_on_hold_count', $count, 'quadica', MINUTE_IN_SECONDS);

        return $count;
    }

    /**
     * Count organizations missing a generated identifier.
     */
    public function count_missing_ids(): int {
        $cached = wp_cache_get('qpm_org_missing_id_count', 'quadica');
        if ($cached !== false) {
            return (int) $cached;
        }

        global $wpdb;
        $sql = $wpdb->prepare(
            "SELECT COUNT(1)
            FROM {$wpdb->posts} AS p
            LEFT JOIN {$wpdb->postmeta} AS pm
                ON pm.post_id = p.ID
                AND pm.meta_key = 'organization_id'
            WHERE p.post_type = %s
              AND p.post_status NOT IN ('trash', 'auto-draft')
              AND (pm.meta_value IS NULL OR pm.meta_value = '')",
            'quad_organization'
        );

        $count = (int) $wpdb->get_var($sql);
        wp_cache_set('qpm_org_missing_id_count', $count, 'quadica', MINUTE_IN_SECONDS);

        return $count;
    }

    /**
     * Reset cached aggregates to ensure fresh values post-update.
     */
    public function bust_caches(): void {
        wp_cache_delete('qpm_org_on_hold_count', 'quadica');
        wp_cache_delete('qpm_org_missing_id_count', 'quadica');
    }
}
