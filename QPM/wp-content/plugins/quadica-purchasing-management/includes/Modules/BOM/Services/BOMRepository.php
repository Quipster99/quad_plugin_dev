<?php
/**
 * Repository helpers for BOM post management.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use WC_Order;
use WC_Order_Item_Product;
use WP_Error;

class BOMRepository {
    public function find_template_by_sku(string $sku): ?int {
        $sku = trim($sku);
        if ($sku === '') {
            return null;
        }

        $values = array_unique([
            $sku,
            strtoupper($sku),
            strtolower($sku),
        ]);

        $query = [
            'post_type'      => 'quad_bom_template',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [
                [
                    'key'     => 'sku',
                    'value'   => $values,
                    'compare' => 'IN',
                ],
            ],
        ];

        $posts = \get_posts($query);

        return $posts ? (int) $posts[0] : null;
    }

    public function get_order_bom(int $order_id, int $item_id): ?int {
        if ($order_id <= 0 || $item_id <= 0) {
            return null;
        }

        $query = [
            'post_type'      => 'quad_order_bom',
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'     => '_qpm_order_id',
                    'value'   => $order_id,
                    'compare' => '=',
                ],
                [
                    'key'     => '_qpm_item_id',
                    'value'   => $item_id,
                    'compare' => '=',
                ],
            ],
        ];

        $posts = \get_posts($query);

        return $posts ? (int) $posts[0] : null;
    }

    /**
     * Fetch all BOM post IDs associated with a WooCommerce order.
     *
     * @param int $order_id WooCommerce order ID.
     *
     * @return int[]
     */
    public function get_order_boms(int $order_id): array {
        if ($order_id <= 0) {
            return [];
        }

        $query = [
            'post_type'      => 'quad_order_bom',
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'meta_query'     => [
                [
                    'key'     => '_qpm_order_id',
                    'value'   => $order_id,
                    'compare' => '=',
                ],
            ],
        ];

        $posts = \get_posts($query);

        if (!is_array($posts)) {
            return [];
        }

        return array_map('intval', $posts);
    }

    /**
     * @return array{int,bool}
     */
    public function ensure_order_bom(WC_Order $order, WC_Order_Item_Product $item, array $options = []): array {
        $existing = $this->get_order_bom($order->get_id(), $item->get_id());
        if ($existing) {
            if (!empty($options['post_title'])) {
                \wp_update_post([
                    'ID'         => $existing,
                    'post_title' => $options['post_title'],
                ]);
            }

            return [$existing, false];
        }

        $post_data = [
            'post_type'   => 'quad_order_bom',
            'post_status' => 'publish',
            'post_title'  => $options['post_title'] ?? $this->build_default_order_bom_title($order, $item, $options),
        ];

        $bom_id = \wp_insert_post($post_data, true);
        if ($bom_id instanceof WP_Error) {
            return [0, false];
        }

        // Store order_id and item_id using dedicated QPM meta keys (not ACF fields)
        // This ensures reliable lookups that aren't affected by ACF's field key transformation
        \update_post_meta($bom_id, '_qpm_order_id', $order->get_id());
        \update_post_meta($bom_id, '_qpm_item_id', $item->get_id());

        // Legacy keys for backward compatibility during migration
        \update_post_meta($bom_id, '_order_id', $order->get_id());
        \update_post_meta($bom_id, '_item_id', $item->get_id());

        // Initialize _previous_ meta keys for DiffTracker baseline comparison
        // Without these, the first edit won't have a baseline to compare against
        \update_post_meta($bom_id, '_previous_non_led_components', []);
        \update_post_meta($bom_id, '_previous_leds', []);
        \update_post_meta($bom_id, '_previous_build_notes', '');
        \update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 0);

        return [$bom_id, true];
    }

    /**
     * Sync order context fields onto a BOM.
     *
     * @param int                   $bom_id        BOM post ID.
     * @param WC_Order              $order         WooCommerce order.
     * @param WC_Order_Item_Product $item          Order item.
     * @param array<string, mixed>  $options       Optional overrides (e.g., ['sku_override' => '...']).
     */
    public function sync_order_context(int $bom_id, WC_Order $order, WC_Order_Item_Product $item, array $options = []): void {
        if (!$bom_id) {
            return;
        }

        if (function_exists('update_field')) {
            \update_field('order_id', $order->get_order_number(), $bom_id);

            // Billing name: concatenate first/last, trim extra spaces
            $billing_name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
            \update_field('billing_name', $billing_name, $bom_id);

            // Shipping name: concatenate first/last; fallback to billing if empty
            $shipping_name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());
            if ($shipping_name === '') {
                $shipping_name = $billing_name;
            }
            \update_field('shipping_name', $shipping_name, $bom_id);

            // Company: prefer billing company, fallback to shipping company
            $company = trim($order->get_billing_company());
            if ($company === '') {
                $company = trim($order->get_shipping_company());
            }
            \update_field('company', $company, $bom_id);

            $product = $item->get_product();
            $sku_override = isset($options['sku_override']) ? (string) $options['sku_override'] : '';
            $sku_value = $sku_override !== '' ? $sku_override : ($product ? $product->get_sku() : '');
            \update_field('sku', $sku_value, $bom_id);
            \update_field('sku_description', $item->get_name(), $bom_id);

            // Product description: short description → title fallback
            // Only set if currently empty to avoid overwriting admin edits
            $existing_description = \get_field('product_description', $bom_id);
            if (empty($existing_description) && $product) {
                $description = $this->get_product_description($product);
                \update_field('product_description', $description, $bom_id);
            }
        }
    }

    /**
     * Get product description for BOM display.
     *
     * Uses product title (name) for concise, standardized descriptions.
     *
     * @param \WC_Product $product Product instance.
     *
     * @return string Plain text description.
     */
    private function get_product_description(\WC_Product $product): string {
        return trim($product->get_name());
    }

    public function copy_template_fields(int $template_id, int $target_bom_id): void {
        if (!$template_id || !$target_bom_id) {
            return;
        }

        if (!function_exists('get_field') || !function_exists('update_field')) {
            return;
        }

        // Map template field names to the order BOM field keys so ACF stores the data against the correct repeater.
        $fields = [
            'non_led_components' => [
                'type'       => 'repeater',
                'target_key' => 'field_bom_custom_components',
            ],
            'leds_and_positions' => [
                'type'       => 'repeater',
                'target_key' => 'field_bom_custom_leds',
            ],
            'build_notes' => [
                'type'       => 'text',
                'target_key' => 'field_bom_custom_notes',
            ],
            'product_description' => [
                'type'       => 'text',
                'target_key' => 'field_bom_custom_product_description',
            ],
        ];

        foreach ($fields as $field_name => $config) {
            $value = \get_field($field_name, $template_id);

            if ($config['type'] === 'repeater') {
                if (!is_array($value)) {
                    $value = [];
                }
            } else {
                if (!is_string($value)) {
                    $value = '';
                }
            }

            \update_field($config['target_key'], $value, $target_bom_id);
        }
    }

    public function update_completion_meta(int $bom_id, bool $is_incomplete, array $missing_parts = []): void {
        $is_incomplete_value = $is_incomplete ? 1 : 0;
        \update_post_meta($bom_id, '_qpm_bom_incomplete', $is_incomplete_value);

        if (!empty($missing_parts)) {
            \update_post_meta($bom_id, '_missing_parts', array_values($missing_parts));
        } else {
            \delete_post_meta($bom_id, '_missing_parts');
        }

        if (function_exists('update_field')) {
            \update_field('is_incomplete', $is_incomplete_value, $bom_id);
        }

        // Sync _qpm_bom_incomplete_prev to prevent spurious diff log entries
        // when completion status is changed by automation
        \update_post_meta($bom_id, '_qpm_bom_incomplete_prev', $is_incomplete_value);
    }

    public function promote_order_bom_to_template(int $order_bom_id): array {
        $post = get_post($order_bom_id);
        if (!$post || $post->post_type !== 'quad_order_bom') {
            return [
                'success' => false,
                'template_id' => 0,
                'created' => false,
                'error_message' => sprintf('Order BOM %d not found for template promotion.', $order_bom_id),
            ];
        }

        if (!function_exists('get_field') || !function_exists('update_field')) {
            return [
                'success' => false,
                'template_id' => 0,
                'created' => false,
                'error_message' => 'ACF functions unavailable when promoting BOM to template.',
            ];
        }

        $sku = (string) get_field('sku', $order_bom_id);
        if ($sku === '') {
            return [
                'success' => false,
                'template_id' => 0,
                'created' => false,
                'error_message' => sprintf('Order BOM %d is missing a SKU and cannot be promoted.', $order_bom_id),
            ];
        }

        $template_id = $this->find_template_by_sku($sku);
        $created = false;

        if (!$template_id) {
            $post_title = sprintf(__('BOM – %s', 'quadica-purchasing'), $sku);
            $template_id = wp_insert_post([
                'post_type' => 'quad_bom_template',
                'post_status' => 'publish',
                'post_title' => $post_title,
            ], true);

            if ($template_id instanceof WP_Error || !$template_id) {
                return [
                    'success' => false,
                    'template_id' => 0,
                    'created' => false,
                    'error_message' => $template_id instanceof WP_Error ? $template_id->get_error_message() : 'Failed to create BOM template.',
                ];
            }

            $created = true;
        } else {
            wp_update_post([
                'ID' => $template_id,
                'post_status' => 'publish',
                'post_title' => sprintf(__('BOM – %s', 'quadica-purchasing'), $sku),
            ]);
        }

        update_field('sku', $sku, $template_id);
        update_field('sku_description', get_field('sku_description', $order_bom_id), $template_id);
        update_field('product_description', get_field('product_description', $order_bom_id), $template_id);
        $order_components = get_field('non_led_components', $order_bom_id);
        if (!is_array($order_components)) {
            $order_components = [];
        }
        update_field('non_led_components', $order_components, $template_id);

        $order_leds = get_field('leds_and_positions', $order_bom_id);
        if (!is_array($order_leds)) {
            $order_leds = [];
        }
        update_field('leds_and_positions', $order_leds, $template_id);
        update_field('build_notes', get_field('build_notes', $order_bom_id), $template_id);

        $order_reference = (string) get_field('order_id', $order_bom_id);
        $source = sprintf(
            __('Promoted from order %s on %s', 'quadica-purchasing'),
            $order_reference !== '' ? $order_reference : '#?',
            current_time('Y-m-d')
        );
        update_field('source_info', $source, $template_id);

        $template_components = get_field('non_led_components', $template_id);
        if (!is_array($template_components)) {
            $template_components = [];
        }
        update_post_meta($template_id, '_previous_non_led_components', $template_components);

        $template_leds = get_field('leds_and_positions', $template_id);
        if (!is_array($template_leds)) {
            $template_leds = [];
        }
        update_post_meta($template_id, '_previous_leds', $template_leds);

        return [
            'success' => true,
            'template_id' => (int) $template_id,
            'created' => $created,
            'error_message' => '',
        ];
    }

    private function build_default_order_bom_title(WC_Order $order, WC_Order_Item_Product $item, array $options = []): string {
        $sku = $item->get_product() ? $item->get_product()->get_sku() : '';
        $title = sprintf(
            'Order #%s – Item #%s BOM%s',
            $order->get_order_number(),
            $item->get_id(),
            $sku ? sprintf(' (%s)', $sku) : ''
        );

        if (!empty($options['is_incomplete'])) {
            $title .= ' [INCOMPLETE]';
        }

        return $title;
    }
}
