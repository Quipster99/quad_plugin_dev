<?php
/**
 * Helper facade for querying BOM data from other modules.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use WP_Post;

class BOMService {
    private BOMRepository $repository;

    public function __construct(?BOMRepository $repository = null) {
        $this->repository = $repository instanceof BOMRepository ? $repository : new BOMRepository();
    }

    /**
     * Locate and summarize the BOM associated with a specific order item.
     *
     * @param int $order_id WooCommerce order ID.
     * @param int $order_item_id WooCommerce order item ID.
     */
    public function get_order_bom_for_item(int $order_id, int $order_item_id): ?array {
        if ($order_id <= 0 || $order_item_id <= 0) {
            return null;
        }

        $bom_id = $this->repository->get_order_bom($order_id, $order_item_id);
        if (!$bom_id) {
            return null;
        }

        return $this->get_bom_summary($bom_id);
    }

    /**
     * Retrieve all BOM summaries for a given WooCommerce order.
     *
     * @param int $order_id WooCommerce order ID.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_boms_for_order(int $order_id): array {
        if ($order_id <= 0) {
            return [];
        }

        $ids = $this->repository->get_order_boms($order_id);
        if (empty($ids)) {
            return [];
        }

        $summaries = [];
        foreach ($ids as $bom_id) {
            $summary = $this->get_bom_summary($bom_id);
            if (!empty($summary)) {
                $summaries[] = $summary;
            }
        }

        return $summaries;
    }

    /**
     * Build a structured summary for a BOM post.
     *
     * @param int $bom_id BOM post ID.
     *
     * @return array<string, mixed>|null
     */
    public function get_bom_summary(int $bom_id): ?array {
        if ($bom_id <= 0) {
            return null;
        }

        $post = \get_post($bom_id);
        if (!$post instanceof WP_Post) {
            return null;
        }

        $missing_parts = \get_post_meta($bom_id, '_missing_parts', true);
        if (!is_array($missing_parts)) {
            $missing_parts = $missing_parts !== '' ? [(string) $missing_parts] : [];
        }

        $summary = [
            'id'               => $bom_id,
            'status'           => isset($post->post_status) ? (string) $post->post_status : '',
            'title'            => isset($post->post_title) ? (string) $post->post_title : '',
            'order_id'         => (int) \get_post_meta($bom_id, '_order_id', true),
            'order_item_id'    => (int) \get_post_meta($bom_id, '_item_id', true),
            'is_incomplete'    => (int) \get_post_meta($bom_id, 'is_incomplete', true) === 1,
            'missing_parts'    => array_values($missing_parts),
            'last_modified_gmt'=> isset($post->post_modified_gmt) ? (string) $post->post_modified_gmt : '',
            'sku'              => $this->get_text_field($bom_id, 'sku'),
            'sku_description'  => $this->get_text_field($bom_id, 'sku_description'),
            'order_number'     => $this->get_text_field($bom_id, 'order_id'),
            'customer'         => $this->get_text_field($bom_id, 'customer'),
            'build_notes'      => $this->get_text_field($bom_id, 'build_notes'),
            'non_led_components' => $this->get_repeater_field($bom_id, 'non_led_components'),
            'leds'             => $this->get_repeater_field($bom_id, 'leds_and_positions'),
        ];

        return $summary;
    }

    private function get_text_field(int $post_id, string $field): string {
        if (function_exists('get_field')) {
            $value = \get_field($field, $post_id);
        } else {
            $value = \get_post_meta($post_id, $field, true);
        }

        return is_string($value) ? $value : (is_numeric($value) ? (string) $value : '');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function get_repeater_field(int $post_id, string $field): array {
        if (function_exists('get_field')) {
            $value = \get_field($field, $post_id, false);
        } else {
            $value = \get_post_meta($post_id, $field, true);
        }

        return is_array($value) ? $value : [];
    }
}
