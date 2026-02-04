<?php

declare(strict_types=1);

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', __DIR__ . '/');
    }

    if (!function_exists('sanitize_text_field')) {
        function sanitize_text_field($value) {
            if (!is_scalar($value)) {
                return '';
            }

            $value = (string) $value;
            $value = strip_tags($value);
            $value = preg_replace('/[\r\n\t]+/', ' ', $value);

            return trim($value);
        }
    }

    if (!function_exists('sanitize_key')) {
        function sanitize_key($key) {
            $key = strtolower((string) $key);
            return preg_replace('/[^a-z0-9_\-]/', '', $key);
        }
    }

    if (!function_exists('current_time')) {
        function current_time($type, $gmt = false) {
            $timestamp = (int) ($GLOBALS['qpm_stock_monitor_time'] ?? time());

            if ($type === 'mysql') {
                return gmdate('Y-m-d H:i:s', $timestamp);
            }

            return $timestamp;
        }
    }

    if (!function_exists('get_option')) {
        function get_option($key, $default = false) {
            return $GLOBALS['qpm_stock_monitor_options'][$key] ?? $default;
        }
    }

    if (!function_exists('update_option')) {
        function update_option($key, $value, $autoload = null) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            $GLOBALS['qpm_stock_monitor_options'][$key] = $value;
            return true;
        }
    }

    if (!function_exists('set_transient')) {
        function set_transient($key, $value, $expiration = 0) {
            $store = $GLOBALS['qpm_test_transients'] ?? [];
            $store[$key] = [
                'value' => $value,
                'expires' => $expiration > 0 ? time() + (int) $expiration : 0,
            ];
            $GLOBALS['qpm_test_transients'] = $store;
            return true;
        }
    }

    if (!function_exists('get_transient')) {
        function get_transient($key) {
            $store = $GLOBALS['qpm_test_transients'] ?? [];
            if (!isset($store[$key])) {
                return false;
            }

            $entry = $store[$key];
            if (!is_array($entry)) {
                return false;
            }

            if (!empty($entry['expires']) && $entry['expires'] < time()) {
                unset($store[$key]);
                $GLOBALS['qpm_test_transients'] = $store;
                return false;
            }

            return $entry['value'];
        }
    }

    if (!function_exists('delete_transient')) {
        function delete_transient($key) {
            $store = $GLOBALS['qpm_test_transients'] ?? [];
            unset($store[$key]);
            $GLOBALS['qpm_test_transients'] = $store;
        }
    }

    if (!function_exists('do_action')) {
        function do_action($hook, ...$args) {
            $first = $args[0] ?? null;
            $GLOBALS['qpm_stock_monitor_last_action'] = [$hook, $first];
            if (!isset($GLOBALS['qpm_test_actions']) || !is_array($GLOBALS['qpm_test_actions'])) {
                $GLOBALS['qpm_test_actions'] = [];
            }

            $GLOBALS['qpm_test_actions'][] = array_merge([$hook], $args);
        }
    }

    if (!function_exists('wp_json_encode')) {
        function wp_json_encode($data) {
            return json_encode($data);
        }
    }

    if (!function_exists('add_action')) {
        function add_action(...$args) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            // no-op shim for unit tests.
        }
    }

    if (!function_exists('apply_filters')) {
        function apply_filters($hook, $value) {
            return $value;
        }
    }

    if (!function_exists('is_admin')) {
        function is_admin() {
            return $GLOBALS['qpm_test_is_admin'] ?? false;
        }
    }

    if (!function_exists('wp_doing_ajax')) {
        function wp_doing_ajax() {
            return $GLOBALS['qpm_test_doing_ajax'] ?? false;
        }
    }

    if (!function_exists('admin_url')) {
        function admin_url($path = '') {
            return 'admin://' . ltrim($path, '/');
        }
    }

    if (!function_exists('add_query_arg')) {
        function add_query_arg($args, $url = '') {
            $query = http_build_query($args);
            if (strpos($url, '?') !== false) {
                return $url . '&' . $query;
            }

            return $url . '?' . $query;
        }
    }

    if (!function_exists('wp_safe_redirect')) {
        function wp_safe_redirect($url) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            $GLOBALS['qpm_test_redirect'] = $url;
            return true;
        }
    }

    if (!function_exists('wp_delete_post')) {
        function wp_delete_post($post_id, $force_delete = false) {
            if (!isset($GLOBALS['qpm_test_deleted_posts'])) {
                $GLOBALS['qpm_test_deleted_posts'] = [];
            }

            $GLOBALS['qpm_test_deleted_posts'][] = [
                'post_id' => $post_id,
                'force' => $force_delete,
            ];

            return (object) ['ID' => $post_id];
        }
    }

    if (!function_exists('wp_schedule_event')) {
        function wp_schedule_event($timestamp, $recurrence, $hook, $args = []) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            $GLOBALS['qpm_scheduled_events'][$hook] = $timestamp;
            return true;
        }
    }

    if (!function_exists('wp_next_scheduled')) {
        function wp_next_scheduled($hook) {
            return $GLOBALS['qpm_scheduled_events'][$hook] ?? false;
        }
    }

    if (!function_exists('as_has_scheduled_action')) {
        function as_has_scheduled_action($hook) {
            return !empty($GLOBALS['qpm_action_scheduler'][$hook]);
        }
    }

    if (!function_exists('as_schedule_recurring_action')) {
        function as_schedule_recurring_action($timestamp, $interval, $hook, $args = []) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            $GLOBALS['qpm_action_scheduler'][$hook] = ['timestamp' => $timestamp, 'interval' => $interval];
            return true;
        }
    }

    if (!function_exists('wp_list_pluck')) {
        function wp_list_pluck($list, $field) {
            $values = [];
            foreach ($list as $item) {
                if (is_array($item) && isset($item[$field])) {
                    $values[] = $item[$field];
                }
            }
            return $values;
        }
    }

    if (!function_exists('wp_remote_post')) {
        function wp_remote_post($url, $args = []) {
            if (isset($GLOBALS['qpm_http_mock']) && is_callable($GLOBALS['qpm_http_mock'])) {
                return call_user_func($GLOBALS['qpm_http_mock'], $url, $args);
            }

            return [
                'response' => ['code' => 200],
                'body' => '{}',
            ];
        }
    }

    if (!function_exists('wp_remote_retrieve_response_code')) {
        function wp_remote_retrieve_response_code($response) {
            if (is_array($response) && isset($response['response']['code'])) {
                return (int) $response['response']['code'];
            }

            return 0;
        }
    }

    if (!function_exists('wp_remote_retrieve_body')) {
        function wp_remote_retrieve_body($response) {
            if (is_array($response) && isset($response['body'])) {
                return (string) $response['body'];
            }

            return '';
        }
    }

    if (!function_exists('is_wp_error')) {
        function is_wp_error($thing) {
            return $thing instanceof WP_Error;
        }
    }

    if (!class_exists('WP_Error')) {
        class WP_Error {
            private string $message;

            public function __construct(string $message) {
                $this->message = $message;
            }

            public function get_error_message(): string {
                return $this->message;
            }
        }
    }

    if (!function_exists('wc_get_order_id_by_order_item_id')) {
        function wc_get_order_id_by_order_item_id($item_id) {
            return $GLOBALS['qpm_stock_monitor_order_item_map'][$item_id] ?? 0;
        }
    }

    if (!defined('DAY_IN_SECONDS')) {
        define('DAY_IN_SECONDS', 86400);
    }

    if (!defined('HOUR_IN_SECONDS')) {
        define('HOUR_IN_SECONDS', 3600);
    }

    if (!defined('ARRAY_A')) {
        define('ARRAY_A', 'ARRAY_A');
    }

    if (!class_exists('WC_Product')) {
        class WC_Product {
            private int $id;

            private string $sku;

            private $stock_quantity;

            private string $stock_status;

            private string $backorders;

            private bool $managing_stock;

            private string $name;

            public function __construct(
                int $id,
                string $sku,
                $stock_quantity = null,
                string $stock_status = 'instock',
                string $backorders = 'no',
                bool $managing_stock = true,
                string $name = ''
            ) {
                $this->id = $id;
                $this->sku = $sku;
                $this->stock_quantity = $stock_quantity;
                $this->stock_status = $stock_status;
                $this->backorders = $backorders;
                $this->managing_stock = $managing_stock;
                $this->name = $name !== '' ? $name : sprintf('Product %s', $sku);
            }

            public function get_id(): int {
                return $this->id;
            }

            public function get_sku(): string {
                return $this->sku;
            }

            public function get_stock_quantity() {
                return $this->stock_quantity;
            }

            public function get_stock_status(): string {
                return $this->stock_status;
            }

            public function get_backorders(): string {
                return $this->backorders;
            }

            public function managing_stock(): bool {
                return $this->managing_stock;
            }

            public function get_name(): string {
                return $this->name;
            }
        }
    }

    if (!function_exists('wc_get_product_id_by_sku')) {
        function wc_get_product_id_by_sku($sku) {
            $sku = strtoupper((string) $sku);
            foreach ($GLOBALS['qpm_products'] ?? [] as $id => $product) {
                if (strtoupper($product['sku']) === $sku) {
                    return (int) $id;
                }
            }

            return 0;
        }
    }

    if (!function_exists('wc_get_product')) {
        function wc_get_product($product_id) {
            $product_id = (int) $product_id;
            if (isset($GLOBALS['qpm_products'][$product_id]['object'])) {
                return $GLOBALS['qpm_products'][$product_id]['object'];
            }

            return null;
        }
    }

    if (!class_exists('WC_Order_Item_Product')) {
        class WC_Order_Item_Product {
            private WC_Product $product;

            private int $quantity;

            public function __construct(WC_Product $product, int $quantity) {
                $this->product = $product;
                $this->quantity = $quantity;
            }

            public function get_product(): WC_Product {
                return $this->product;
            }

            public function get_quantity(): int {
                return $this->quantity;
            }
        }
    }

    if (!class_exists('WC_Order')) {
        class WC_Order {
            private int $id;

            /** @var array<int, WC_Order_Item_Product> */
            private array $items;

            public function __construct(int $id, array $items) {
                $this->id = $id;
                $this->items = $items;
            }

            public function get_id(): int {
                return $this->id;
            }

            /**
             * @return array<int, WC_Order_Item_Product>
             */
            public function get_items($item_type = null): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
                return $this->items;
            }
        }
    }

    if (!function_exists('get_post')) {
        function get_post($post_id) {
            if (isset($GLOBALS['qpm_posts'][$post_id])) {
                return (object) $GLOBALS['qpm_posts'][$post_id];
            }

            return null;
        }
    }

    if (!function_exists('get_the_title')) {
        function get_the_title($post_id) {
            $post_id = (int) $post_id;
            return $GLOBALS['qpm_posts'][$post_id]['post_title'] ?? '';
        }
    }

    if (!function_exists('wp_insert_post')) {
        function wp_insert_post($postarr, $wp_error = false) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            $id = $GLOBALS['qpm_post_id'] = ($GLOBALS['qpm_post_id'] ?? 0) + 1;
            $post = [
                'ID' => $id,
                'post_title' => $postarr['post_title'] ?? '',
                'post_type' => $postarr['post_type'] ?? 'post',
                'post_status' => $postarr['post_status'] ?? 'draft',
            ];
            $GLOBALS['qpm_posts'][$id] = $post;
            return $id;
        }
    }

    if (!function_exists('wp_update_post')) {
        function wp_update_post($postarr, $wp_error = false) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            $id = (int) ($postarr['ID'] ?? 0);
            if ($id <= 0 || empty($GLOBALS['qpm_posts'][$id])) {
                return 0;
            }

            $post = $GLOBALS['qpm_posts'][$id];
            foreach (['post_title', 'post_status', 'post_type'] as $field) {
                if (isset($postarr[$field])) {
                    $post[$field] = $postarr[$field];
                }
            }

            $GLOBALS['qpm_posts'][$id] = $post;

            return $id;
        }
    }

    if (!function_exists('get_posts')) {
        function get_posts($args = []) {
            $defaults = [
                'post_type' => 'post',
                'post_status' => ['publish'],
                'numberposts' => 5,
                'fields' => 'all',
            ];

            $args = array_merge($defaults, $args);
            $posts = $GLOBALS['qpm_posts'] ?? [];
            $results = [];

            foreach ($posts as $post) {
                if (!in_array($post['post_type'], (array) $args['post_type'], true)) {
                    continue;
                }

                if (!in_array($post['post_status'], (array) $args['post_status'], true)) {
                    continue;
                }

                $results[] = $post;
            }

            if (!empty($args['meta_query'])) {
                $results = array_filter($results, function ($post) use ($args) {
                    foreach ($args['meta_query'] as $meta) {
                        $key = $meta['key'] ?? '';
                        $value = $meta['value'] ?? '';
                        $stored = get_post_meta($post['ID'], $key, true);
                        if ((string) $stored !== (string) $value) {
                            return false;
                        }
                    }

                    return true;
                });
            }

            if (($args['orderby'] ?? '') === 'ID') {
                usort($results, static function ($a, $b) use ($args) {
                    $order = strtoupper($args['order'] ?? 'ASC');
                    return $order === 'DESC' ? $b['ID'] <=> $a['ID'] : $a['ID'] <=> $b['ID'];
                });
            }

            $results = array_slice($results, 0, (int) ($args['numberposts'] ?? count($results)));

            if (($args['fields'] ?? 'all') === 'ids') {
                return array_map(static function ($post) {
                    return $post['ID'];
                }, $results);
            }

            return $results;
        }
    }

    if (!function_exists('update_post_meta')) {
        function update_post_meta($post_id, $key, $value) {
            $post_id = (int) $post_id;
            $meta = $GLOBALS['qpm_post_meta'] ?? [];
            $meta[$post_id][$key] = $value;
            $GLOBALS['qpm_post_meta'] = $meta;
            return true;
        }
    }

    if (!function_exists('get_post_meta')) {
        function get_post_meta($post_id, $key, $single = false) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface
            $post_id = (int) $post_id;
            $meta = $GLOBALS['qpm_post_meta'][$post_id][$key] ?? '';
            return $meta;
        }
    }

    if (!function_exists('wp_trash_post')) {
        function wp_trash_post($post_id) {
            if (!isset($GLOBALS['qpm_posts'][$post_id])) {
                return;
            }

            $GLOBALS['qpm_posts'][$post_id]['post_status'] = 'trash';
        }
    }
}
