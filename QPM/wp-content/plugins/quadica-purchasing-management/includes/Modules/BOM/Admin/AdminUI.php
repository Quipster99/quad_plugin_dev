<?php
/**
 * Admin helpers for BOM module list and edit screens.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Admin;

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository;
use QuadicaPurchasingManagement\Services\LoggingService;
use WP_Post;

class AdminUI {
    /**
     * Handles snapshotting so admin edits can be compared against previous values.
     */
    private DiffTracker $diff_tracker;

    /**
     * Provides persistence helpers for BOM entities.
     */
    private BOMRepository $repository;

    /**
     * Optional logger instance for surfaced admin errors.
     */
    private ?LoggingService $logger;

    /**
     * Set up dependencies for the BOM admin interface.
     */
    public function __construct(DiffTracker $diff_tracker, BOMRepository $repository, ?LoggingService $logger = null) {
        $this->diff_tracker = $diff_tracker;
        $this->repository = $repository;
        $this->logger = $logger;
    }

    /**
     * Wire the admin UI to WordPress list table hooks.
     *
     * @see https://developer.wordpress.org/reference/hooks/manage_edit-post_type_columns/
     * @see https://developer.wordpress.org/reference/hooks/restrict_manage_posts/
     */
    public function register(): void {
        if (!is_admin()) {
            return;
        }

        add_filter('manage_edit-quad_bom_template_columns', [$this, 'register_template_columns']);
        add_action('manage_quad_bom_template_posts_custom_column', [$this, 'render_template_column'], 10, 2);

        add_filter('manage_edit-quad_order_bom_columns', [$this, 'register_order_columns']);
        add_action('manage_quad_order_bom_posts_custom_column', [$this, 'render_order_column'], 10, 2);

        add_action('restrict_manage_posts', [$this, 'render_filters']);
        add_action('pre_get_posts', [$this, 'apply_filters']);
        add_action('admin_head', [$this, 'maybe_output_admin_styles']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_bom_scripts']);
        add_action('load-post.php', [$this, 'maybe_prime_order_bom_snapshot']);
        add_action('admin_notices', [$this, 'display_template_auto_created_notice']);

        add_action('acf/save_post', [$this, 'handle_post_save'], 20);

        add_action('wp_ajax_qpm_search_products', [$this, 'handle_product_search']);
    }

    /**
     * Enqueue BOM autocomplete scripts on detail pages.
     */
    public function enqueue_bom_scripts(string $hook_suffix): void {
        $screen = get_current_screen();
        if (!$screen) {
            return;
        }

        $is_bom_edit_screen = in_array($screen->post_type ?? '', ['quad_bom_template', 'quad_order_bom'], true)
            && in_array($hook_suffix, ['post.php', 'post-new.php'], true);

        if (!$is_bom_edit_screen) {
            return;
        }

        wp_enqueue_script(
            'qpm-bom-autocomplete',
            QPM_PLUGIN_URL . 'assets/js/admin/bom-autocomplete.js',
            ['jquery', 'acf-input'],
            QPM_VERSION . '-' . time(),
            true
        );

        wp_localize_script('qpm-bom-autocomplete', 'qpmBomAutocomplete', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('qpm_search_products'),
        ]);
    }

    /**
     * AJAX handler for product SKU search with product type filtering.
     */
    public function handle_product_search(): void {
        check_ajax_referer('qpm_search_products', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Insufficient permissions', 'quadica-purchasing')], 403);
        }

        $query = isset($_POST['query']) ? sanitize_text_field(wp_unslash($_POST['query'])) : '';
        $product_type = isset($_POST['product_type']) ? sanitize_text_field(wp_unslash($_POST['product_type'])) : '';
        $limit = isset($_POST['limit']) ? (int) $_POST['limit'] : 5;

        if (empty($query) || strlen($query) < 3) {
            wp_send_json_success([]);
            return;
        }

        // Search by SKU first using meta query
        $meta_query = [];

        // Add product type filter (case-insensitive using REGEXP)
        if ($product_type === 'led') {
            $meta_query[] = [
                'key' => 'product_type',
                'value' => '^(led|LED)$',
                'compare' => 'REGEXP',
            ];
        } elseif ($product_type === 'component') {
            $meta_query[] = [
                'key' => 'product_type',
                'value' => '^(component|Component)$',
                'compare' => 'REGEXP',
            ];
        }

        // Add SKU search
        $meta_query[] = [
            'key' => '_sku',
            'value' => $query,
            'compare' => 'LIKE',
        ];

        $args = [
            'post_type' => 'product',
            'post_status' => ['publish', 'private'],
            'posts_per_page' => $limit,
            'meta_query' => $meta_query,
            'orderby' => 'meta_value',
            'meta_key' => '_sku',
            'order' => 'ASC',
        ];

        if (count($meta_query) > 1) {
            $args['meta_query']['relation'] = 'AND';
        }

        $products = get_posts($args);
        $results = [];

        foreach ($products as $product) {
            $product_obj = wc_get_product($product->ID);
            if (!$product_obj) {
                continue;
            }

            $sku = $product_obj->get_sku();
            if (empty($sku)) {
                continue;
            }

            $results[] = [
                'sku' => $sku,
                'description' => $product->post_title,
                'id' => $product->ID,
            ];
        }

        wp_send_json_success($results);
    }

    /**
     * Initialise diff snapshotting when loading the native order BOM editor.
     *
     * @see https://developer.wordpress.org/reference/hooks/load_page_hook/
     */
    public function maybe_prime_order_bom_snapshot(): void {
        $post_id = isset($_GET['post']) ? (int) $_GET['post'] : 0;
        if ($post_id <= 0) {
            return;
        }

        $post = get_post($post_id);
        if (!$post instanceof WP_Post || $post->post_type !== 'quad_order_bom') {
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $this->diff_tracker->prime_session($post_id);
    }

    /**
     * Inline minimal styling tweaks on the BOM list screens.
     *
     * @see https://developer.wordpress.org/reference/functions/get_current_screen/
     */
    public function maybe_output_admin_styles(): void {
        $screen = get_current_screen();
        if (!$screen) {
            return;
        }

        if (in_array($screen->id, ['edit-quad_order_bom', 'edit-quad_bom_template'], true)) {
            echo '<style>.quadica-bom-status{display:inline-block;padding:2px 6px;border-radius:3px;font-size:11px;font-weight:600}.quadica-bom-status.status-complete{background:#d1f1d3;color:#185c1b}.quadica-bom-status.status-incomplete{background:#fde2d0;color:#7f210b}</style>';
        }

        if (in_array($screen->post_type ?? '', ['quad_bom_template', 'quad_order_bom'], true)) {
            echo '<style>';
            echo '.acf-field[data-name="sku_description"],';
            echo '.acf-field[data-key="field_bom_custom_description"],';
            echo '.acf-field[data-key="field_bom_template_description"],';
            echo '.acf-field[data-name="source_info"],';
            echo '.acf-field[data-key="field_bom_template_source"]';
            echo '{display:none!important}';
            echo '</style>';
        }
    }

    /**
     * Inject BOM-specific columns into the template list table.
     *
     * @param array<string, string> $columns
     *
     * @return array<string, string>
     */
    public function register_template_columns(array $columns): array {
        $columns['sku'] = __('SKU', 'quadica-purchasing');
        $columns['component_count'] = __('Components', 'quadica-purchasing');
        $columns['led_count'] = __('LEDs', 'quadica-purchasing');
        $columns['source_info'] = __('Source', 'quadica-purchasing');
        $columns['modified'] = __('Updated', 'quadica-purchasing');

        return $columns;
    }

    /**
     * Render template-specific column values.
     *
     * @see https://developer.wordpress.org/reference/hooks/manage_post-post_type_posts_custom_column/
     */
    public function render_template_column(string $column, int $post_id): void {
        switch ($column) {
            case 'sku':
                echo esc_html($this->get_acf_value($post_id, 'sku'));
                break;
            case 'component_count':
                echo esc_html($this->count_items($post_id, 'non_led_components'));
                break;
            case 'led_count':
                echo esc_html($this->count_items($post_id, 'leds_and_positions'));
                break;
            case 'source_info':
                echo esc_html($this->get_acf_value($post_id, 'source_info'));
                break;
            case 'modified':
                $date = get_post_modified_time(get_option('date_format') . ' ' . get_option('time_format'), false, $post_id, true);
                echo esc_html($date ?: '—');
                break;
        }
    }

    /**
     * Augment the order BOM list table columns with purchasing data.
     *
     * @param array<string, string> $columns
     *
     * @return array<string, string>
     */
    public function register_order_columns(array $columns): array {
        $new_columns = [];
        foreach ($columns as $key => $label) {
            $new_columns[$key] = $label;
            if ($key === 'title') {
                $new_columns['order_id'] = __('Order #', 'quadica-purchasing');
                $new_columns['customer'] = __('Customer', 'quadica-purchasing');
                $new_columns['sku'] = __('SKU', 'quadica-purchasing');
                $new_columns['completion'] = __('Status', 'quadica-purchasing');
                $new_columns['component_count'] = __('Components', 'quadica-purchasing');
                $new_columns['led_count'] = __('LEDs', 'quadica-purchasing');
            }
        }

        $new_columns['modified'] = __('Updated', 'quadica-purchasing');

        return $new_columns;
    }

    /**
     * Render order BOM column output for the list table.
     *
     * @see https://developer.wordpress.org/reference/hooks/manage_post-post_type_posts_custom_column/
     */
    public function render_order_column(string $column, int $post_id): void {
        switch ($column) {
            case 'order_id':
                echo esc_html($this->get_acf_value($post_id, 'order_id'));
                break;
            case 'customer':
                echo esc_html($this->get_acf_value($post_id, 'customer'));
                break;
            case 'sku':
                echo esc_html($this->get_acf_value($post_id, 'sku'));
                break;
            case 'completion':
                // Read from _qpm_bom_incomplete (computed status), not is_incomplete (ACF toggle)
                $meta_value = get_post_meta($post_id, '_qpm_bom_incomplete', true);
                $incomplete = (int) $meta_value === 1;
                $label = $incomplete ? __('Requires Review', 'quadica-purchasing') : __('Ready', 'quadica-purchasing');
                $class = $incomplete ? 'status-incomplete' : 'status-complete';
                printf('<span class="quadica-bom-status %s">%s</span>', esc_attr($class), esc_html($label));
                break;
            case 'component_count':
                echo esc_html($this->count_items($post_id, 'non_led_components'));
                break;
            case 'led_count':
                echo esc_html($this->count_items($post_id, 'leds_and_positions'));
                break;
            case 'modified':
                $date = get_post_modified_time(get_option('date_format') . ' ' . get_option('time_format'), false, $post_id, true);
                echo esc_html($date ?: '—');
                break;
        }
    }

    /**
     * Output dropdown filters for BOM templates and orders.
     *
     * @see https://developer.wordpress.org/reference/hooks/restrict_manage_posts/
     */
    public function render_filters(string $post_type): void {
        global $typenow;

        if ($typenow === 'quad_order_bom') {
            $current = isset($_GET['bom_completion']) ? sanitize_key(wp_unslash($_GET['bom_completion'])) : '';
            $options = [
                '' => __('All Statuses', 'quadica-purchasing'),
                'complete' => __('Ready', 'quadica-purchasing'),
                'incomplete' => __('Requires Review', 'quadica-purchasing'),
            ];
            echo '<label class="screen-reader-text" for="filter-by-bom-completion">' . esc_html__('Filter by status', 'quadica-purchasing') . '</label>';
            echo '<select id="filter-by-bom-completion" name="bom_completion">';
            foreach ($options as $value => $label) {
                printf('<option value="%s" %s>%s</option>', esc_attr($value), selected($current, $value, false), esc_html($label));
            }
            echo '</select>';
        }

        if ($typenow === 'quad_bom_template') {
            $current = isset($_GET['bom_source']) ? sanitize_key(wp_unslash($_GET['bom_source'])) : '';
            $options = [
                '' => __('All Sources', 'quadica-purchasing'),
                'defined' => __('With Source Info', 'quadica-purchasing'),
                'undefined' => __('Without Source Info', 'quadica-purchasing'),
            ];
            echo '<label class="screen-reader-text" for="filter-by-bom-source">' . esc_html__('Filter by source', 'quadica-purchasing') . '</label>';
            echo '<select id="filter-by-bom-source" name="bom_source">';
            foreach ($options as $value => $label) {
                printf('<option value="%s" %s>%s</option>', esc_attr($value), selected($current, $value, false), esc_html($label));
            }
            echo '</select>';
        }
    }

    /**
     * Apply filter selections to the query that powers list tables.
     *
     * @param \WP_Query $query The query driving the current admin view.
     *
     * @see https://developer.wordpress.org/reference/hooks/pre_get_posts/
     */
    public function apply_filters($query): void {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }

        $post_type = $query->get('post_type');

        if ($post_type === 'quad_order_bom') {
            // Use _qpm_bom_incomplete (computed status) for filtering
            $filter = isset($_GET['bom_completion']) ? sanitize_key(wp_unslash($_GET['bom_completion'])) : '';
            if ($filter === 'complete') {
                $query->set('meta_query', [
                    'relation' => 'OR',
                    [
                        'key' => '_qpm_bom_incomplete',
                        'compare' => 'NOT EXISTS',
                    ],
                    [
                        'key' => '_qpm_bom_incomplete',
                        'value' => 0,
                        'compare' => '=',
                    ],
                ]);
            } elseif ($filter === 'incomplete') {
                $query->set('meta_query', [
                    [
                        'key' => '_qpm_bom_incomplete',
                        'value' => 1,
                        'compare' => '=',
                    ],
                ]);
            }
        }

        if ($post_type === 'quad_bom_template') {
            $filter = isset($_GET['bom_source']) ? sanitize_key(wp_unslash($_GET['bom_source'])) : '';
            if ($filter === 'defined') {
                $query->set('meta_query', [
                    [
                        'key' => 'source_info',
                        'compare' => '!=',
                        'value' => '',
                    ],
                ]);
            } elseif ($filter === 'undefined') {
                $query->set('meta_query', [
                    [
                        'key' => 'source_info',
                        'compare' => '=',
                        'value' => '',
                    ],
                ]);
            }
        }
    }



    /**
     * Persist modification log entries when an ACF save occurs.
     *
     * Also fires quadica_bom_modified hook for manual edits so StockMonitor
     * can update Required SKUs when admin manually edits order BOMs.
     *
     * @param int|string $post_id The ID passed by ACF hooks.
     *
     * @see https://www.advancedcustomfields.com/resources/acf-save_post/
     */
    public function handle_post_save($post_id): void {
        // Handle diff tracking (already exists)
        $this->diff_tracker->handle_save($post_id);

        // Handle manual BOM edits for Required SKU updates
        $this->handle_manual_bom_edit($post_id);
    }

    /**
     * Fire quadica_bom_modified hook when admin manually edits an order BOM.
     *
     * This ensures Required SKU aggregations stay in sync with manual admin changes.
     * Only processes quad_order_bom post type saves from admin interface.
     *
     * @param int|string $post_id The ID passed by ACF hooks.
     *
     * @return void
     */
    private function handle_manual_bom_edit($post_id): void {
        // Convert to int and validate
        $bom_id = is_numeric($post_id) ? (int) $post_id : 0;
        if ($bom_id <= 0) {
            return;
        }

        // Only process quad_order_bom post type
        $post = get_post($bom_id);
        if (!$post instanceof \WP_Post || $post->post_type !== 'quad_order_bom') {
            return;
        }

        $is_cli = defined('WP_CLI') && WP_CLI;

        // Only process in admin context (not during automated generation) unless running via WP-CLI tests
        if (
            !$is_cli
            && (!is_admin() || wp_doing_ajax() || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE))
        ) {
            return;
        }

        // Verify user has permission to edit BOMs
        if (!$is_cli && !current_user_can('manage_woocommerce')) {
            return;
        }

        // Extract BOM data and build event record
        $record = $this->build_manual_edit_event_record($bom_id);
        if ($record === null) {
            return;
        }

        // Get the order context
        $order_id = (int) get_post_meta($bom_id, '_qpm_order_id', true);
        $order = $order_id > 0 ? wc_get_order($order_id) : null;
        if (!$order instanceof \WC_Order) {
            if ($this->logger) {
                $this->logger->warn(sprintf(
                    'Manual BOM edit for BOM %d could not find order %d for context.',
                    $bom_id,
                    $order_id
                ));
            }
            return;
        }

        // Fire the hook so StockMonitor can update Required SKUs
        /**
         * Fires after admin manually edits an order BOM.
         *
         * This hook allows StockMonitor to update Required SKU aggregations
         * when BOMs are manually modified through the WordPress admin.
         *
         * @see https://developer.wordpress.org/reference/functions/do_action/
         *
         * @param array<int, array<string, mixed>> $records Array of BOM records (single record for manual edits).
         * @param \WC_Order                        $order   Order context.
         */
        do_action('quadica_bom_modified', [$record], $order);

        if ($this->logger) {
            $this->logger->info(sprintf(
                'Fired quadica_bom_modified hook for manual edit of BOM %d (order %d).',
                $bom_id,
                $order_id
            ));
        }
    }

    /**
     * Build event record for manual BOM edit.
     *
     * Extracts component data from ACF fields and formats it to match the
     * schema expected by StockMonitor's quadica_bom_modified hook handler.
     *
     * @param int $bom_id Order BOM post ID.
     *
     * @return array<string, mixed>|null Event record or null if data incomplete.
     */
    private function build_manual_edit_event_record(int $bom_id): ?array {
        if (!function_exists('get_field')) {
            return null;
        }

        // Extract required metadata
        $order_id = (int) get_post_meta($bom_id, '_qpm_order_id', true);
        $order_item_id = (int) get_post_meta($bom_id, '_qpm_item_id', true);
        $sku = (string) get_field('sku', $bom_id);

        if ($order_id <= 0 || $order_item_id <= 0 || $sku === '') {
            return null;
        }

        // Get order to extract quantity
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return null;
        }

        $item = $order->get_item($order_item_id);
        if (!$item instanceof \WC_Order_Item_Product) {
            return null;
        }

        $quantity = max(1, (int) $item->get_quantity());

        // Extract component arrays from ACF using field-name indexed rows.
        $non_led_components = $this->get_bom_repeater_rows('non_led_components', $bom_id);
        $leds = $this->get_bom_repeater_rows('leds_and_positions', $bom_id);

        $components = $this->normalize_bom_components($non_led_components, $leds);
        $is_module = !empty($components);

        return [
            'bom_id'        => $bom_id,
            'order_id'      => $order_id,
            'order_number'  => $order->get_order_number(),
            'order_item_id' => $order_item_id,
            'sku'           => $sku,
            'quantity'      => $quantity,
            'strategy'      => 'manual_edit',
            'placeholder'   => false,
            'warnings'      => [],
            'meta'          => [
                'strategy'   => 'manual_edit',
                'is_module'  => $is_module,
                'order_id'   => $order_id,
                'order_item' => $order_item_id,
            ],
            'components'    => $components,
            'is_module'     => $is_module,
        ];
    }

    /**
     * Fetch repeater rows keyed by sub field names, even if ACF stores raw field keys.
     */
    private function get_bom_repeater_rows(string $field_name, int $post_id): array {
        $value = get_field($field_name, $post_id);
        if (is_array($value)) {
            return $value;
        }

        $raw_value = get_field($field_name, $post_id, false);
        if (!is_array($raw_value)) {
            return [];
        }

        if (!function_exists('get_field_object')) {
            return $raw_value;
        }

        $field_object = get_field_object($field_name, $post_id);
        if (!is_array($field_object) || !isset($field_object['sub_fields']) || !is_array($field_object['sub_fields'])) {
            return $raw_value;
        }

        $sub_field_map = [];
        foreach ($field_object['sub_fields'] as $sub_field) {
            if (!is_array($sub_field)) {
                continue;
            }
            $sub_field_key = isset($sub_field['key']) ? (string) $sub_field['key'] : '';
            $sub_field_name = isset($sub_field['name']) ? (string) $sub_field['name'] : '';
            if ($sub_field_key === '' || $sub_field_name === '') {
                continue;
            }

            $sub_field_map[$sub_field_key] = $sub_field_name;
        }

        $normalised_rows = [];
        foreach ($raw_value as $row) {
            if (!is_array($row)) {
                continue;
            }

            $normalised_row = [];
            foreach ($row as $key => $entry_value) {
                if (isset($sub_field_map[$key])) {
                    $normalised_row[$sub_field_map[$key]] = $entry_value;
                    continue;
                }

                if (is_string($key) && \str_starts_with($key, 'field_') && function_exists('acf_get_field')) {
                    $sub_field = acf_get_field($key);
                    if (is_array($sub_field) && !empty($sub_field['name'])) {
                        $normalised_row[(string) $sub_field['name']] = $entry_value;
                        continue;
                    }
                }

                $normalised_row[$key] = $entry_value;
            }

            if (!empty($normalised_row)) {
                $normalised_rows[] = $normalised_row;
            }
        }

        return $normalised_rows;
    }

    /**
     * Normalize BOM component data from ACF repeater fields.
     *
     * Combines non-LED components and LEDs into a single component array
     * that matches the format expected by StockMonitor.
     *
     * @param mixed $non_led_components ACF repeater data for non-LED components.
     * @param mixed $leds               ACF repeater data for LEDs.
     *
     * @return array<int, array<string, mixed>> Normalized component array.
     */
    private function normalize_bom_components($non_led_components, $leds): array {
        $components = [];

        // Process non-LED components
        if (is_array($non_led_components)) {
            foreach ($non_led_components as $component) {
                if (!is_array($component)) {
                    continue;
                }

                $component_sku = '';
                if (isset($component['component_sku'])) {
                    $component_sku = trim((string) $component['component_sku']);
                } elseif (isset($component['field_bom_custom_component_sku'])) {
                    $component_sku = trim((string) $component['field_bom_custom_component_sku']);
                } elseif (isset($component['field_bom_template_component_sku'])) {
                    $component_sku = trim((string) $component['field_bom_template_component_sku']);
                }

                $qty = 0.0;
                if (isset($component['qty'])) {
                    $qty = (float) $component['qty'];
                } elseif (isset($component['field_bom_custom_component_qty'])) {
                    $qty = (float) $component['field_bom_custom_component_qty'];
                } elseif (isset($component['field_bom_template_component_qty'])) {
                    $qty = (float) $component['field_bom_template_component_qty'];
                }

                if ($component_sku === '' || $qty <= 0) {
                    error_log('[QPM normalize_bom_components] Skipping component due to empty sku/qty: ' . wp_json_encode($component));
                    continue;
                }

                $normalized = [
                    'sku'      => $component_sku,
                    'quantity' => $qty,
                    'type'     => 'component',
                ];

                $description = '';
                if (!empty($component['description'])) {
                    $description = sanitize_text_field((string) $component['description']);
                } elseif (!empty($component['field_bom_custom_component_desc'])) {
                    $description = sanitize_text_field((string) $component['field_bom_custom_component_desc']);
                } elseif (!empty($component['field_bom_template_component_desc'])) {
                    $description = sanitize_text_field((string) $component['field_bom_template_component_desc']);
                }

                if ($description !== '') {
                    $normalized['description'] = $description;
                }

                $components[] = $normalized;
                error_log('[QPM normalize_bom_components] Added component: ' . wp_json_encode($normalized));
            }
        }

        // Process LED components
        if (is_array($leds)) {
            foreach ($leds as $led) {
                if (!is_array($led)) {
                    continue;
                }

                $led_sku = '';
                if (isset($led['led_sku'])) {
                    $led_sku = trim((string) $led['led_sku']);
                } elseif (isset($led['field_bom_custom_led_sku'])) {
                    $led_sku = trim((string) $led['field_bom_custom_led_sku']);
                } elseif (isset($led['field_bom_template_led_sku'])) {
                    $led_sku = trim((string) $led['field_bom_template_led_sku']);
                }

                if ($led_sku === '') {
                    continue;
                }

                $position = '';
                if (isset($led['position'])) {
                    $position = trim((string) $led['position']);
                } elseif (isset($led['field_bom_custom_led_position'])) {
                    $position = trim((string) $led['field_bom_custom_led_position']);
                } elseif (isset($led['field_bom_template_led_position'])) {
                    $position = trim((string) $led['field_bom_template_led_position']);
                }

                $normalized = [
                    'sku'      => $led_sku,
                    'quantity' => 1.0, // LEDs are always quantity 1 per position
                    'type'     => 'led',
                ];

                if ($position !== '') {
                    $normalized['position'] = $position;
                }

                $description = '';
                if (!empty($led['description'])) {
                    $description = sanitize_text_field((string) $led['description']);
                } elseif (!empty($led['field_bom_custom_led_desc'])) {
                    $description = sanitize_text_field((string) $led['field_bom_custom_led_desc']);
                } elseif (!empty($led['field_bom_template_led_desc'])) {
                    $description = sanitize_text_field((string) $led['field_bom_template_led_desc']);
                }

                if ($description !== '') {
                    $normalized['description'] = $description;
                }

                $components[] = $normalized;
            }
        }

        return $components;
    }


    /**
     * Retrieve an ACF field value as a sanitized string.
     */
    private function get_acf_value(int $post_id, string $field_key): string {
        if (!function_exists('get_field')) {
            return '';
        }

        $value = get_field($field_key, $post_id);

        return is_string($value) ? $value : (is_numeric($value) ? (string) $value : '');
    }

    /**
     * Count non-empty repeater rows for display in the list tables.
     */
    private function count_items(int $post_id, string $field_key): int {
        if (!function_exists('get_field')) {
            return 0;
        }

        $rows = get_field($field_key, $post_id, false);

        if (!is_array($rows)) {
            return 0;
        }

        return count(array_filter($rows, static function ($row) {
            return is_array($row) && !empty(array_filter($row));
        }));
    }

    /**
     * Display admin notice when template is auto-created from order BOM.
     */
    public function display_template_auto_created_notice(): void {
        $transient_key = 'qpm_template_auto_created_' . get_current_user_id();
        $notice_data = get_transient($transient_key);

        if (!is_array($notice_data) || empty($notice_data['message'])) {
            return;
        }

        // Delete transient so it only shows once
        delete_transient($transient_key);

        // Display success notice
        printf(
            '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
            wp_kses_post($notice_data['message'])
        );
    }

}
