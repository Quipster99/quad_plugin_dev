<?php
/**
 * Service for automatically promoting complete order BOMs to templates.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use QuadicaPurchasingManagement\Services\LoggingService;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

class TemplatePromotionService {
    private BOMRepository $repository;

    private ?LoggingService $logger;

    public function __construct(BOMRepository $repository, ?LoggingService $logger = null) {
        $this->repository = $repository;
        $this->logger = $logger;
    }

    /**
     * Register hooks for auto-template promotion.
     */
    public function register_hooks(): void {
        // Hook into ACF save_post with priority 25 (after ACF saves data at priority 10)
        add_action('acf/save_post', [$this, 'handle_order_bom_save'], 25);
    }

    /**
     * Handle order BOM save and promote to template if conditions met.
     *
     * @param int|string $post_id Post ID from ACF hook (can be string for users/options).
     */
    public function handle_order_bom_save($post_id): void {
        // ACF passes non-numeric IDs for users (user_123), options, etc. - bail early.
        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;

        // Check if auto-template creation is enabled
        if (!$this->is_auto_template_enabled()) {
            return;
        }

        // Verify post type is order BOM
        $post = get_post($post_id);
        if (!$post || $post->post_type !== 'quad_order_bom') {
            return;
        }

        // Check if BOM is complete
        if (!$this->is_bom_complete($post_id)) {
            $this->log('Order BOM ' . $post_id . ' is incomplete, skipping template promotion');
            return;
        }

        // Check if BOM has content
        if (!$this->has_bom_content($post_id)) {
            $this->log('Order BOM ' . $post_id . ' has no content, skipping template promotion');
            return;
        }

        // Get SKU from order BOM
        $sku = $this->get_bom_sku($post_id);
        if (empty($sku)) {
            $this->log('Order BOM ' . $post_id . ' has no SKU, skipping template promotion', 'warn');
            return;
        }

        if ($this->is_color_mixer_bom($post_id, $sku)) {
            $this->log('Order BOM ' . $post_id . ' is a color mixer, skipping template promotion');
            return;
        }

        // Check if template already exists for this SKU
        if ($this->template_exists_for_sku($sku)) {
            $this->log('Template already exists for SKU ' . $sku . ', skipping promotion');
            return;
        }

        // Promote order BOM to template
        $result = $this->repository->promote_order_bom_to_template($post_id);

        if ($result['success'] && $result['created']) {
            $this->log('Successfully created template ' . $result['template_id'] . ' from order BOM ' . $post_id);

            // Store admin notice for display
            $this->store_admin_notice($sku, $result['template_id']);

            /**
             * Fires after a BOM template is automatically created from an order BOM.
             *
             * @param int $template_id   The ID of the newly created template
             * @param int $order_bom_id  The ID of the source order BOM
             * @param string $sku        The SKU for which the template was created
             */
            do_action('quadica_bom_template_auto_created', $result['template_id'], $post_id, $sku);
        } else {
            $error_msg = $result['error_message'] ?? 'Unknown error';
            $this->log('Failed to promote order BOM ' . $post_id . ' to template: ' . $error_msg, 'error');
        }
    }

    /**
     * Check if auto-template creation is enabled in settings.
     *
     * @return bool
     */
    private function is_auto_template_enabled(): bool {
        return (bool) get_option('qpm_auto_template_creation', true);
    }

    /**
     * Check if BOM is marked as complete.
     *
     * @param int $post_id
     * @return bool
     */
    private function is_bom_complete(int $post_id): bool {
        if (!function_exists('get_field')) {
            return false;
        }

        // BOM is complete if is_incomplete is false/unchecked
        $is_incomplete = get_field('is_incomplete', $post_id);
        return empty($is_incomplete);
    }

    /**
     * Check if BOM has content (components or LEDs).
     *
     * @param int $post_id
     * @return bool
     */
    private function has_bom_content(int $post_id): bool {
        if (!function_exists('get_field')) {
            return false;
        }

        // Check for non-LED components (actual ACF field name)
        $non_led_components = get_field('non_led_components', $post_id);
        if (is_array($non_led_components) && !empty($non_led_components)) {
            return true;
        }

        // Check for LED configuration (actual ACF field name)
        $leds_and_positions = get_field('leds_and_positions', $post_id);
        if (is_array($leds_and_positions) && !empty($leds_and_positions)) {
            return true;
        }

        return false;
    }

    /**
     * Get SKU from order BOM.
     *
     * @param int $post_id
     * @return string
     */
    private function get_bom_sku(int $post_id): string {
        if (!function_exists('get_field')) {
            return '';
        }

        $sku = get_field('sku', $post_id);
        return is_string($sku) ? trim($sku) : '';
    }

    /**
     * Check if a template already exists for the given SKU.
     *
     * @param string $sku
     * @return bool
     */
    private function template_exists_for_sku(string $sku): bool {
        $args = [
            'post_type' => 'quad_bom_template',
            'posts_per_page' => 1,
            'post_status' => 'any',
            'meta_query' => [
                [
                    'key' => 'sku',
                    'value' => $sku,
                    'compare' => '=',
                ],
            ],
            'fields' => 'ids',
        ];

        $query = new \WP_Query($args);
        return $query->have_posts();
    }

    private function is_color_mixer_bom(int $bom_id, string $sku): bool {
        $product = $this->get_product_for_bom($bom_id, $sku);

        return $this->is_color_mixer_product($product);
    }

    private function get_product_for_bom(int $bom_id, string $sku): ?WC_Product {
        $order_id = (int) get_post_meta($bom_id, '_qpm_order_id', true);
        $item_id = (int) get_post_meta($bom_id, '_qpm_item_id', true);

        if ($order_id && $item_id && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
            if ($order instanceof WC_Order) {
                $item = $order->get_item($item_id);
                if ($item instanceof WC_Order_Item_Product) {
                    $product = $item->get_product();
                    if ($product instanceof WC_Product) {
                        return $product;
                    }
                }
            }
        }

        if ($sku !== '' && function_exists('wc_get_product_id_by_sku')) {
            $product_id = wc_get_product_id_by_sku($sku);
            if ($product_id) {
                $product = wc_get_product($product_id);
                if ($product instanceof WC_Product) {
                    return $product;
                }
            }
        }

        return null;
    }

    private function is_color_mixer_product(?WC_Product $product): bool {
        if (!$product instanceof WC_Product) {
            return false;
        }

        $raw_type = (string) $product->get_meta('product_type', true);
        $type = $this->normalise_product_type($raw_type);
        if (in_array($type, ['color mixer', 'colour mixer'], true)) {
            return true;
        }

        if (function_exists('wp_get_post_terms')) {
            $tags = wp_get_post_terms($product->get_id(), 'product_tag', ['fields' => 'slugs']);
            if (is_array($tags)) {
                foreach ($tags as $slug) {
                    if (in_array($this->normalise_product_type((string) $slug), ['color mixer', 'colour mixer'], true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function normalise_product_type(string $value): string {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }

        $value = str_replace(['_', '-'], ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value);

        return $value;
    }

    /**
     * Store admin notice to display after redirect.
     *
     * @param string $sku
     * @param int $template_id
     */
    private function store_admin_notice(string $sku, int $template_id): void {
        // Use transient to persist notice across redirect
        $notice_data = [
            'sku' => $sku,
            'template_id' => $template_id,
            'message' => sprintf(
                /* translators: 1: SKU, 2: Template edit link */
                __('BOM template automatically created for SKU %1$s. <a href="%2$s">Edit template</a>', 'quadica-purchasing'),
                esc_html($sku),
                esc_url(admin_url('post.php?post=' . $template_id . '&action=edit'))
            ),
        ];

        set_transient('qpm_template_auto_created_' . get_current_user_id(), $notice_data, 60);
    }

    /**
     * Log a message using the logging service.
     *
     * @param string $message
     * @param string $level Level: 'info', 'warn', 'error', or 'debug'
     */
    private function log(string $message, string $level = 'info'): void {
        if (!$this->logger instanceof LoggingService) {
            return;
        }

        $prefixed_message = '[TemplatePromotionService] ' . $message;

        if ($level === 'error') {
            $this->logger->error($prefixed_message);
        } elseif ($level === 'warn') {
            $this->logger->warn($prefixed_message);
        } elseif ($level === 'debug') {
            $this->logger->debug($prefixed_message);
        } else {
            $this->logger->info($prefixed_message);
        }
    }
}
