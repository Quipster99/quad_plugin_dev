<?php
/**
 * Adds admin UI hooks for purchase order workflows.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Admin;

use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderWorkflow;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderStatusService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\HistoricalLeadTimeService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuRebuildService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\ReorderAssessmentService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorAvailabilityService;
use WP_Post;
use WP_Screen;

class PurchaseOrderAdmin {
    private const DETAILS_PAGE_SLUG = 'purchase-order-details';
    private const DELETE_ACTION = 'qpm_delete_purchase_order';

    private PurchaseOrderManager $manager;

    private PurchaseOrderWorkflow $workflow;

    private ?PurchaseOrderStatusService $status_service = null;

    private ?HistoricalLeadTimeService $lead_time_service = null;

    private ?VendorAvailabilityService $vendor_availability = null;

    private ?RequiredSkuRebuildService $required_sku_rebuild = null;

    /**
     * API-enabled vendors and their aliases.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $api_vendors = [];

    private ?string $purchase_order_details_hook = null;

    private bool $rendering_po_details = false;

    /**
     * Cache for product IDs mapped by SKU for batch lookup.
     *
     * @var array<string, int>|null
     */
    private ?array $product_id_cache = null;

    /**
     * Cache for SKUs already on draft POs.
     *
     * @var array<string, bool>|null
     */
    private ?array $draft_po_skus_cache = null;

    /**
     * Cache for vendor IDs mapped by slug for batch lookup.
     *
     * @var array<string, int>|null
     */
    private ?array $vendor_id_cache = null;

    public function __construct(
        PurchaseOrderManager $manager,
        PurchaseOrderWorkflow $workflow,
        ?PurchaseOrderStatusService $status_service = null,
        ?HistoricalLeadTimeService $lead_time_service = null,
        ?VendorAvailabilityService $vendor_availability = null,
        ?RequiredSkuRebuildService $required_sku_rebuild = null
    ) {
        $this->manager = $manager;
        $this->workflow = $workflow;
        $this->status_service = $status_service;
        $this->lead_time_service = $lead_time_service;
        $this->vendor_availability = $vendor_availability;
        $this->required_sku_rebuild = $required_sku_rebuild;
        $this->api_vendors = $this->get_api_vendor_config();
    }

    public function register_hooks(): void {
        add_action('admin_menu', [$this, 'register_admin_pages']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_po_details_assets']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_vendor_comparison_assets']);
        add_filter('post_row_actions', [$this, 'add_candidate_row_actions'], 10, 2);
        add_filter('post_row_actions', [$this, 'add_purchase_order_row_actions'], 10, 2);
        add_filter('manage_quad_po_candidate_posts_columns', [$this, 'add_candidate_duplicate_column']);
        // Render vendor column - but only if NOT using Admin Columns Pro (ACP handles via ac/column/value filter)
        add_action('manage_quad_po_candidate_posts_custom_column', [$this, 'render_candidate_vendor_column'], 5, 2);
        add_action('manage_quad_po_candidate_posts_custom_column', [$this, 'render_candidate_duplicate_column'], 10, 2);
        // Disable Admin Columns Pro automatic rendering for vendor field on quad_po_candidate only
        add_filter('ac/column/value', [$this, 'disable_acp_vendor_column_for_candidates'], 10, 3);
        // Render Our SKU column as clickable link to WooCommerce product edit page
        add_filter('ac/column/value', [$this, 'render_our_sku_column_link'], 10, 3);
        // Replace ACP include_on_po column with interactive checkbox
        add_filter('ac/column/value', [$this, 'render_include_on_po_checkbox'], 10, 3);
        add_action('wp_ajax_qpm_toggle_include_on_po', [$this, 'handle_toggle_include_on_po']);
        // Live adjustment columns for product thresholds (stock_alert, preferred_stock, order_increment)
        add_filter('manage_quad_po_candidate_posts_columns', [$this, 'add_live_adjustment_columns'], 15);
        add_action('manage_quad_po_candidate_posts_custom_column', [$this, 'render_live_adjustment_column'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_live_adjustment_assets']);
        add_action('wp_ajax_qpm_save_product_threshold', [$this, 'handle_save_product_threshold']);
        add_action('wp_ajax_qpm_recalculate_candidate', [$this, 'handle_recalculate_candidate']);
        // Disable ACP inline editing for vendor column to prevent duplicate display
        add_filter('ac/editing/editable', [$this, 'disable_acp_vendor_inline_editing'], 10, 2);
        // Also disable ACF Extended's automatic column rendering (in case it's active)
        add_filter('acf/admin_columns/render_field/name=vendor', [$this, 'disable_acf_vendor_column_for_candidates'], 10, 6);
        add_filter('acf/admin_columns/render_field/key=field_candidate_vendor', [$this, 'disable_acf_vendor_column_for_candidates'], 10, 6);
        add_filter('acf/prepare_field/key=field_candidate_line_total', [$this, 'prepare_candidate_line_total_field']);
        add_filter('acf/prepare_field/key=field_candidates_lead_time_days', [$this, 'prepare_candidate_lead_time_field']);
        add_filter('acf/prepare_field/key=field_po_details_vendor', [$this, 'prepare_po_vendor_field_with_link']);
        add_action('acf/save_post', [$this, 'calculate_lead_time_on_candidate_save'], 15);
        add_action('admin_post_qpm_generate_po', [$this, 'handle_generate_po']);
        add_action('admin_post_qpm_receive_po', [$this, 'handle_receive_po']);
        add_action('admin_post_qpm_duplicate_candidate', [$this, 'handle_duplicate_candidate']);
        add_action('admin_post_qpm_stage_po_generation', [$this, 'handle_stage_po_generation']);
        add_action('admin_notices', [$this, 'maybe_render_notice']);
        add_action('admin_notices', [$this, 'render_candidate_last_update_notice']);
        add_action('admin_footer', [$this, 'render_candidate_refresh_button']);
        add_action('admin_footer', [$this, 'render_vendor_comparison_modal']);
        add_action('admin_footer', [$this, 'render_compare_vendors_button']);
        add_action('admin_post_qpm_po_refresh', [$this, 'handle_manual_refresh']);
        add_action('admin_menu', [$this, 'remove_candidate_add_new_menu'], 99);
        add_action('wp_ajax_qpm_search_po_products', [$this, 'handle_po_product_search']);
        add_action('wp_ajax_qpm_get_vendor_offers', [$this, 'handle_get_vendor_offers']);
        add_action('wp_ajax_qpm_update_vendor_selection', [$this, 'handle_update_vendor_selection']);
        add_filter('acf/get_field_groups', [$this, 'maybe_filter_po_field_group'], 10, 2);
        add_filter('manage_quad_purchase_order_posts_columns', [$this, 'add_purchase_order_details_column']);
        add_action('manage_quad_purchase_order_posts_custom_column', [$this, 'render_purchase_order_details_column'], 10, 2);
        add_filter('acf/load_value/key=field_po_status', [$this, 'load_po_status_value'], 10, 3);
        add_filter('acf/update_value/key=field_po_status', [$this, 'prevent_po_status_save'], 10, 3);
        add_filter('redirect_post_location', [$this, 'redirect_purchase_order_creation'], 10, 2);
        add_action('load-post.php', [$this, 'maybe_redirect_purchase_order_edit']);
        add_action('load-edit.php', [$this, 'maybe_reset_candidate_vendor_defaults']);
        add_action('wp_ajax_qpm_get_warehouse_bin', [$this, 'handle_get_warehouse_bin']);
        add_action('admin_post_' . self::DELETE_ACTION, [$this, 'handle_delete_purchase_order']);
        add_action('quadica_po_auto_deleted', [$this, 'handle_auto_deleted_purchase_order'], 10, 2);
        add_action('admin_post_qpm_download_po_pdf', [$this, 'handle_download_po_pdf']);

        // Bulk actions for PO candidates (Phase 18)
        add_filter('bulk_actions-edit-quad_po_candidate', [$this, 'register_candidate_bulk_actions']);
        add_filter('handle_bulk_actions-edit-quad_po_candidate', [$this, 'handle_candidate_bulk_actions'], 10, 3);

        // Control which ACF columns are shown for PO Candidates to prevent horizontal overflow
        add_filter('manage_quad_po_candidate_posts_columns', [$this, 'filter_candidate_columns'], 20);
    }

    public function register_admin_pages(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $this->purchase_order_details_hook = add_submenu_page(
            null,
            __('Purchase Order Details', 'quadica-purchasing'),
            __('Purchase Order Details', 'quadica-purchasing'),
            'manage_woocommerce',
            self::DETAILS_PAGE_SLUG,
            [$this, 'render_purchase_order_details']
        );

        if (is_string($this->purchase_order_details_hook)) {
            add_action("load-{$this->purchase_order_details_hook}", [$this, 'prepare_purchase_order_details_screen']);
        }
    }

    public function prepare_purchase_order_details_screen(): void {
        if (!function_exists('acf_form_head')) {
            return;
        }

        acf_form_head();
    }

    public function render_purchase_order_details(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Insufficient permissions.', 'quadica-purchasing'));
        }

        $post_id = isset($_GET['post_id']) ? (int) $_GET['post_id'] : 0;
        if ($post_id <= 0) {
            echo '<div class="wrap"><h1>' . esc_html__('Purchase Order Details', 'quadica-purchasing') . '</h1>';
            echo '<p>' . esc_html__('No purchase order was specified.', 'quadica-purchasing') . '</p></div>';
            return;
        }

        $post = get_post($post_id);
        if (!$post instanceof WP_Post || $post->post_type !== 'quad_purchase_order') {
            echo '<div class="wrap"><h1>' . esc_html__('Invalid Purchase Order', 'quadica-purchasing') . '</h1>';
            echo '<p>' . esc_html__('The requested purchase order could not be found.', 'quadica-purchasing') . '</p></div>';
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_die(__('You do not have permission to edit this purchase order.', 'quadica-purchasing'));
        }

        if (!function_exists('acf_form')) {
            echo '<div class="wrap"><h1>' . esc_html__('Purchase Order Details', 'quadica-purchasing') . '</h1>';
            echo '<p>' . esc_html__('Advanced Custom Fields is required to edit purchase orders.', 'quadica-purchasing') . '</p></div>';
            return;
        }

        $print_url = $this->get_print_purchase_order_url($post_id);
        $pdf_url = $this->get_pdf_download_url($post_id);
        $delete_button_html = $this->get_delete_button_html($post_id);

        echo '<div class="wrap">';

        $args = [
            'post_id' => $post_id,
            'field_groups' => ['group_po_details'],
            'submit_value' => __('Update Purchase Order Details', 'quadica-purchasing'),
            'return' => $this->get_purchase_order_details_url($post_id),
        ];

        // Build submit button with Print, PDF Download, and Delete buttons
        $extra_buttons = '';
        if ($print_url !== '') {
            $extra_buttons .= sprintf(
                ' <a href="%s" class="button button-secondary" target="_blank" rel="noopener">%s</a>',
                esc_url($print_url),
                esc_html__('Print PO', 'quadica-purchasing')
            );
        }
        if ($pdf_url !== '') {
            $extra_buttons .= sprintf(
                ' <a href="%s" class="button button-secondary">%s</a>',
                esc_url($pdf_url),
                esc_html__('Download PDF', 'quadica-purchasing')
            );
        }
        $extra_buttons .= ' ' . $delete_button_html;

        $args['html_submit_button'] = sprintf(
            '<div class="acf-form-submit"><input type="submit" class="acf-button button button-primary button-large" value="%%s" />%s</div>',
            $extra_buttons
        );

        $this->rendering_po_details = true;
        acf_form($args);
        $this->rendering_po_details = false;
        echo '</div>';
    }

    private function get_purchase_order_details_url(int $post_id): string {
        return add_query_arg(
            [
                'page' => self::DETAILS_PAGE_SLUG,
                'post_id' => $post_id,
            ],
            admin_url('admin.php')
        );
    }

    private function get_print_purchase_order_url(int $post_id): string {
        if (!has_action('admin_post_print_purchase_order')) {
            return '';
        }

        return add_query_arg(
            [
                'action' => 'print_purchase_order',
                'post_id' => $post_id,
                '_wpnonce' => wp_create_nonce('print_purchase_order_' . $post_id),
            ],
            admin_url('admin-post.php')
        );
    }

    /**
     * Get the URL for downloading a purchase order as PDF.
     *
     * @param int $post_id The purchase order ID.
     * @return string The download URL, or empty string if service unavailable.
     */
    private function get_pdf_download_url(int $post_id): string {
        // Check if Sevalla PDF service is available
        $credential_manager = new \QuadicaPurchasingManagement\Services\Pdf\SevallaPdfCredentialManager();
        $pdf_service = new \QuadicaPurchasingManagement\Services\Pdf\SevallaPdfService($credential_manager);

        if (!$pdf_service->is_available()) {
            return '';
        }

        return add_query_arg(
            [
                'action' => 'qpm_download_po_pdf',
                'post_id' => $post_id,
                '_wpnonce' => wp_create_nonce('download_po_pdf_' . $post_id),
            ],
            admin_url('admin-post.php')
        );
    }

    public function enqueue_po_details_assets(string $hook_suffix): void {
        $screen = get_current_screen();

        // Check if on PO detail page OR PO edit screens
        $is_po_detail_page = is_string($this->purchase_order_details_hook) && $hook_suffix === $this->purchase_order_details_hook;
        $is_po_edit = $screen && $screen->post_type === 'quad_purchase_order' && in_array($hook_suffix, ['post.php', 'post-new.php'], true);

        if (!$is_po_detail_page && !$is_po_edit) {
            return;
        }

        wp_enqueue_script(
            'qpm-admin-po-details',
            QPM_PLUGIN_URL . 'assets/js/admin/po-details.js',
            ['jquery', 'acf-input'],
            QPM_VERSION . '-' . time(),
            true
        );

        wp_localize_script('qpm-admin-po-details', 'qpmPoDetails', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('qpm_get_warehouse_bin'),
        ]);

        // Enqueue receiving history popup (balance calculation now in po-details.js)
        wp_enqueue_script(
            'qpm-receiving-popup',
            QPM_PLUGIN_URL . 'assets/js/admin/po-receiving-popup.js',
            ['jquery', 'acf-input', 'qpm-admin-po-details'],
            QPM_VERSION . '-' . time(),
            true
        );

        wp_localize_script('qpm-receiving-popup', 'qpmReceivingLog', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'fetchNonce' => wp_create_nonce('qpm_fetch_sku_logs'),
        ]);

        // Enqueue SKU autocomplete
        wp_enqueue_script(
            'qpm-po-sku-autocomplete',
            QPM_PLUGIN_URL . 'assets/js/admin/po-sku-autocomplete.js',
            ['jquery', 'acf-input'],
            QPM_VERSION . '-' . time(),
            true
        );

        wp_localize_script('qpm-po-sku-autocomplete', 'qpmPoSkuAutocomplete', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('qpm_search_po_products'),
        ]);

        // Enqueue PO validation script
        wp_enqueue_script(
            'qpm-po-validation',
            QPM_PLUGIN_URL . 'assets/js/admin/po-validation.js',
            ['jquery', 'acf-input', 'qpm-admin-po-details'],
            QPM_VERSION . '-' . time(),
            true
        );

        // Enqueue PO validation styles
        wp_enqueue_style(
            'qpm-po-validation',
            QPM_PLUGIN_URL . 'assets/css/admin/po-validation.css',
            [],
            QPM_VERSION . '-' . time()
        );

        // Hide title field on PO pages (standard edit screens) and PO details page heading
        wp_add_inline_style('qpm-po-validation', '
            .post-type-quad_purchase_order #titlediv,
            .post-type-quad_purchase_order .editor-post-title,
            .post-type-quad_purchase_order #post-body-content > #titlediv,
            .purchasing_page_qpm-purchase-order-details .wrap > h1:first-of-type {
                display: none !important;
            }
        ');
    }

    /**
     * @return array<string, string>
     */
    public function add_purchase_order_details_column(array $columns): array {
        $new_columns = [];

        foreach ($columns as $key => $label) {
            $new_columns[$key] = $label;

            if ($key === 'title') {
                $new_columns['qpm_po_status'] = __('Status', 'quadica-purchasing');
            }

            if ($key === 'date') {
                $new_columns['qpm_po_delete'] = __('Delete', 'quadica-purchasing');
                $new_columns['qpm_po_print'] = __('Print', 'quadica-purchasing');
                $new_columns['qpm_po_details'] = __('PO Details', 'quadica-purchasing');
            }
        }

        foreach (['qpm_po_status' => __('Status', 'quadica-purchasing'), 'qpm_po_delete' => __('Delete', 'quadica-purchasing'), 'qpm_po_print' => __('Print', 'quadica-purchasing'), 'qpm_po_details' => __('PO Details', 'quadica-purchasing')] as $key => $label) {
            if (!isset($new_columns[$key])) {
                $new_columns[$key] = $label;
            }
        }

        return $new_columns;
    }

    public function render_purchase_order_details_column(string $column, int $post_id): void {
        switch ($column) {
            case 'qpm_po_status':
                if ($this->status_service) {
                    echo $this->status_service->get_status_badge($post_id);
                }
                break;
            case 'qpm_po_delete':
                $this->render_purchase_order_delete_button($post_id);
                break;
            case 'qpm_po_print':
                $this->render_purchase_order_print_button($post_id);
                break;
            case 'qpm_po_details':
                $this->render_purchase_order_details_button($post_id);
                break;
        }
    }

    private function render_purchase_order_details_button(int $post_id): void {
        if (!current_user_can('edit_post', $post_id)) {
            echo '&#8212;';
            return;
        }

        printf(
            '<a class="button button-primary" href="%s">%s</a>',
            esc_url($this->get_purchase_order_details_url($post_id)),
            esc_html__('Edit Details', 'quadica-purchasing')
        );
    }

    private function render_purchase_order_delete_button(int $post_id): void {
        if (!current_user_can('delete_post', $post_id)) {
            echo '&#8212;';
            return;
        }

        $status = $this->get_purchase_order_status($post_id);
        if ($this->is_purchase_order_deletion_locked($status)) {
            printf(
                '<button class="button button-secondary" disabled title="%s">%s</button>',
                esc_attr__('Cannot delete a partially or fully received purchase order.', 'quadica-purchasing'),
                esc_html__('Delete', 'quadica-purchasing')
            );
            return;
        }

        $url = wp_nonce_url(
            add_query_arg([
                'action'  => self::DELETE_ACTION,
                'post_id' => $post_id,
            ], admin_url('admin-post.php')),
            self::DELETE_ACTION . '_' . $post_id
        );

        printf(
            '<a class="button button-secondary" href="%s" onclick="return confirm(\'%s\');">%s</a>',
            esc_url($url),
            esc_js(__('Are you sure you want to delete this purchase order?', 'quadica-purchasing')),
            esc_html__('Delete', 'quadica-purchasing')
        );
    }

    private function render_purchase_order_print_button(int $post_id): void {
        if (!current_user_can('edit_post', $post_id)) {
            echo '&#8212;';
            return;
        }

        $buttons = [];

        $print_url = $this->get_print_purchase_order_url($post_id);
        if ($print_url !== '') {
            $buttons[] = sprintf(
                '<a class="button button-secondary button-small" href="%s" target="_blank" rel="noopener" title="%s">%s</a>',
                esc_url($print_url),
                esc_attr__('Open print preview in new tab', 'quadica-purchasing'),
                esc_html__('Print', 'quadica-purchasing')
            );
        }

        $pdf_url = $this->get_pdf_download_url($post_id);
        if ($pdf_url !== '') {
            $buttons[] = sprintf(
                '<a class="button button-secondary button-small" href="%s" title="%s">%s</a>',
                esc_url($pdf_url),
                esc_attr__('Download as PDF', 'quadica-purchasing'),
                esc_html__('PDF', 'quadica-purchasing')
            );
        }

        if (empty($buttons)) {
            echo '&#8212;';
            return;
        }

        echo implode(' ', $buttons);
    }

    private function get_purchase_orders_list_url(array $args = []): string {
        $args['post_type'] = 'quad_purchase_order';

        return add_query_arg($args, admin_url('edit.php'));
    }

    private function get_purchase_order_status(int $post_id): string {
        // Use PurchaseOrderStatusService to get current status
        if ($this->status_service) {
            return $this->status_service->get_status($post_id);
        }

        // Fallback to direct meta lookup if service unavailable
        $status = get_post_meta($post_id, '_qpm_po_status', true);
        return is_string($status) ? $status : '';
    }

    private function is_purchase_order_deletion_locked(string $status): bool {
        if ($status === '') {
            return false;
        }

        // Use the slug-based status constants from PurchaseOrderStatusService
        // Partially received or fully received POs should not be deletable
        return in_array($status, ['partially_received', 'received'], true);
    }

    /**
     * Get the HTML for the Delete PO button.
     *
     * Button is disabled when PO status is Partially Received or Received.
     *
     * @param int $post_id The purchase order post ID.
     *
     * @return string HTML for the delete button.
     */
    private function get_delete_button_html(int $post_id): string {
        if (!current_user_can('delete_post', $post_id)) {
            return '';
        }

        $status = $this->get_purchase_order_status($post_id);

        if ($this->is_purchase_order_deletion_locked($status)) {
            return sprintf(
                '<button type="button" class="button button-secondary" disabled title="%s" style="opacity: 0.5; cursor: not-allowed;">%s</button>',
                esc_attr__('Cannot delete a partially or fully received purchase order.', 'quadica-purchasing'),
                esc_html__('Delete PO', 'quadica-purchasing')
            );
        }

        $url = wp_nonce_url(
            add_query_arg([
                'action'  => self::DELETE_ACTION,
                'post_id' => $post_id,
            ], admin_url('admin-post.php')),
            self::DELETE_ACTION . '_' . $post_id
        );

        return sprintf(
            '<a class="button button-secondary" href="%s" onclick="return confirm(\'%s\');" style="color: #a00;">%s</a>',
            esc_url($url),
            esc_js(__('Are you sure you want to delete this purchase order? This action cannot be undone.', 'quadica-purchasing')),
            esc_html__('Delete PO', 'quadica-purchasing')
        );
    }

    /**
     * @return array<int, array{sku:string,quantity:int}>
     */
    private function collect_purchase_order_items(int $post_id): array {
        $rows = $this->workflow->get_purchase_order_item_rows($post_id);

        if (empty($rows)) {
            return [];
        }

        $aggregated = [];

        foreach ($rows as $row) {
            $sku = $row['sku'] ?? '';
            if ($sku === '') {
                continue;
            }

            $key = strtolower($sku);
            $quantity = isset($row['order_qty']) ? (float) $row['order_qty'] : 0.0;
            if ($quantity <= 0) {
                continue;
            }

            if (!isset($aggregated[$key])) {
                $aggregated[$key] = [
                    'sku' => $sku,
                    'quantity' => (int) round($quantity),
                ];
                continue;
            }

            $aggregated[$key]['quantity'] += (int) round($quantity);
        }

        return array_values($aggregated);
    }

    /**
     * Restore SKUs to the Required SKU backlog when a PO is deleted.
     *
     * Uses batch method for efficiency - triggers a single rebuild for all SKUs.
     *
     * @param array<int, array{sku:string,quantity:int}> $items
     */
    private function restore_purchase_order_requirements(array $items, int $post_id): void {
        if (empty($items)) {
            return;
        }

        $this->manager->add_requirements_batch($items, [
            'reason' => 'po_deleted',
            'po_id' => $post_id,
        ]);
    }

    public function redirect_purchase_order_creation(string $location, int $post_id): string {
        $post = get_post($post_id);
        if (!$post instanceof WP_Post || $post->post_type !== 'quad_purchase_order') {
            return $location;
        }

        if (strpos($location, 'message=6') === false) {
            return $location;
        }

        $query_args = [
            'page' => self::DETAILS_PAGE_SLUG,
            'post_id' => $post_id,
        ];

        $query = wp_parse_url($location, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $parsed);
            if (isset($parsed['message'])) {
                $query_args['message'] = $parsed['message'];
            }
        }

        return add_query_arg($query_args, admin_url('admin.php'));
    }

    public function maybe_redirect_purchase_order_edit(): void {
        if (!isset($_GET['post'], $_GET['action'])) {
            return;
        }

        if ((string) $_GET['action'] !== 'edit') {
            return;
        }

        $post_id = (int) $_GET['post'];
        if ($post_id <= 0) {
            return;
        }

        $post = get_post($post_id);
        if (!$post instanceof WP_Post || $post->post_type !== 'quad_purchase_order') {
            return;
        }

        if (!current_user_can('edit_post', $post_id)) {
            return;
        }

        wp_safe_redirect($this->get_purchase_order_details_url($post_id));
        exit;
    }

    public function handle_get_warehouse_bin(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([
                'message' => __('Insufficient permissions.', 'quadica-purchasing'),
            ], 403);
        }

        check_ajax_referer('qpm_get_warehouse_bin', 'nonce');

        $sku = isset($_POST['sku']) ? sanitize_text_field((string) $_POST['sku']) : '';
        if ($sku === '') {
            wp_send_json_success([
                'warehouse_bin' => '',
            ]);
        }

        $warehouse_bin = '';

        if (function_exists('wc_get_product_id_by_sku')) {
            $product_id = wc_get_product_id_by_sku($sku);

            if ($product_id > 0 && function_exists('wc_get_product')) {
                $product = wc_get_product($product_id);
                if ($product) {
                    $bin_number = trim((string) $product->get_meta('bin_number'));
                    $bin_location = trim((string) $product->get_meta('bin_location'));

                    if ($bin_location !== '' && $bin_number !== '') {
                        $warehouse_bin = $bin_location . ' - ' . $bin_number;
                    } elseif ($bin_location !== '') {
                        $warehouse_bin = $bin_location;
                    } elseif ($bin_number !== '') {
                        $warehouse_bin = $bin_number;
                    }
                }
            }
        }

        wp_send_json_success([
            'warehouse_bin' => $warehouse_bin,
        ]);
    }

    /**
     * @param array<int, array<string, mixed>>|false $field_groups
     * @param array<string, mixed>|false $args
     *
     * @return array<int, array<string, mixed>>|false
     */
    public function maybe_filter_po_field_group($field_groups, $args) {
        if (!is_array($field_groups)) {
            return $field_groups;
        }

        if ($this->rendering_po_details) {
            return $field_groups;
        }

        if (!is_array($args)) {
            return $field_groups;
        }

        if (($args['screen'] ?? '') !== 'post') {
            return $field_groups;
        }

        if (($args['post_type'] ?? '') !== 'quad_purchase_order') {
            return $field_groups;
        }

        return array_values(array_filter($field_groups, static function ($group) {
            return ($group['key'] ?? '') !== 'group_po_details';
        }));
    }

    /**
     * Filter which columns are shown for PO Candidates to prevent horizontal overflow.
     *
     * Only shows essential columns by removing less critical ACF fields.
     *
     * @param array<string, string> $columns
     *
     * @return array<string, string>
     */
    public function filter_candidate_columns(array $columns): array {
        // Remove less critical ACF columns to prevent horizontal overflow
        $columns_to_remove = [
            'acf-field_candidates_wc_stock_status',      // WC Stock Status
            'acf-field_candidates_currently_on_order',   // Currently On Order
            'acf-field_candidates_last_po_qty',          // Last PO Qty
            'acf-field_candidates_last_po_date',         // Last PO Date
            'acf-field_candidates_custom_vendor',        // Custom Vendor
            'acf-field_candidates_lead_time_days',       // Lead Time
            'acf-field_candidates_vendor_stock',         // Vendor Stock
            'acf-field_candidates_comments',             // Comments
        ];

        // Columns to always preserve (live adjustment columns)
        $columns_to_preserve = [
            'qpm_stock_alert',
            'qpm_preferred_stock',
            'qpm_order_increment',
        ];

        foreach ($columns_to_remove as $column_key) {
            // Never remove preserved columns
            if (in_array($column_key, $columns_to_preserve, true)) {
                continue;
            }
            unset($columns[$column_key]);
        }

        return $columns;
    }

    /**
     * Inject Duplicate Row column for PO candidates list table.
     *
     * Note: Vendor column is automatically registered by ACF via admin_columns setting.
     *
     * @param array<string, string> $columns
     *
     * @return array<string, string>
     */
    public function add_candidate_duplicate_column(array $columns): array {
        $new_columns = [];

        foreach ($columns as $key => $label) {
            if ($key === 'date') {
                $new_columns['qpm_duplicate_candidate'] = __('Duplicate Row', 'quadica-purchasing');
            }

            $new_columns[$key] = $label;
        }

        if (!isset($new_columns['qpm_duplicate_candidate'])) {
            $new_columns['qpm_duplicate_candidate'] = __('Duplicate Row', 'quadica-purchasing');
        }

        return $new_columns;
    }

    /**
     * Render the Duplicate Row button for the custom column.
     */
    public function render_candidate_duplicate_column(string $column, int $post_id): void {
        if ($column !== 'qpm_duplicate_candidate') {
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            echo '&#8212;';
            return;
        }

        $url = wp_nonce_url(
            add_query_arg(
                [
                    'action' => 'qpm_duplicate_candidate',
                    'post_id' => $post_id,
                ],
                admin_url('admin-post.php')
            ),
            'qpm_duplicate_candidate_' . $post_id
        );

        printf(
            '<a class="button button-secondary" href="%s">%s</a>',
            esc_url($url),
            esc_html__('Duplicate Row', 'quadica-purchasing')
        );
    }

    /**
     * Ensure the Line Total field renders with currency styling and four decimal precision.
     *
     * @param array<string, mixed> $field
     *
     * @return array<string, mixed>
     */
    public function prepare_candidate_line_total_field($field) {
        if (!is_array($field)) {
            return $field;
        }

        if (!isset($field['prepend']) || $field['prepend'] === '') {
            $field['prepend'] = '$';
        }

        $value = $field['value'] ?? null;
        if ($value !== null && $value !== '' && is_numeric($value)) {
            $field['value'] = number_format((float) $value, 4, '.', '');
        }

        return $field;
    }

    /**
     * Add a clickable link to the vendor detail page in the PO vendor field.
     *
     * @param array<string, mixed>|false $field ACF field array.
     *
     * @return array<string, mixed>|false Modified field array.
     */
    public function prepare_po_vendor_field_with_link($field) {
        if (!is_array($field)) {
            return $field;
        }

        $vendor_value = $field['value'] ?? '';
        if ($vendor_value === '' || !is_string($vendor_value)) {
            return $field;
        }

        // Look up the vendor post by vendor_name first, then by vendor_slug
        $vendor_posts = get_posts([
            'post_type'      => 'quad_vendor',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'meta_query'     => [
                [
                    'key'   => 'vendor_name',
                    'value' => $vendor_value,
                ],
            ],
        ]);

        // Fallback to vendor_slug if not found by name
        if (empty($vendor_posts)) {
            $vendor_posts = get_posts([
                'post_type'      => 'quad_vendor',
                'post_status'    => 'publish',
                'posts_per_page' => 1,
                'meta_query'     => [
                    [
                        'key'   => 'vendor_slug',
                        'value' => $vendor_value,
                    ],
                ],
            ]);
        }

        if (empty($vendor_posts)) {
            return $field;
        }

        $vendor_post = $vendor_posts[0];
        $vendor_edit_url = get_edit_post_link($vendor_post->ID, 'raw');

        if ($vendor_edit_url) {
            $field['instructions'] = sprintf(
                '<a href="%s" target="_blank" style="font-weight: 500;">View/Edit Vendor Details →</a>',
                esc_url($vendor_edit_url)
            );
        }

        return $field;
    }

    /**
     * Calculate and update lead time when candidate is saved.
     *
     * Runs at priority 15, AFTER ACF has saved the new SKU/vendor values at priority 10.
     * This ensures we always calculate lead time based on the current SKU/vendor combination.
     *
     * @param int|string $post_id The post ID being saved (can be string for users/options).
     */
    public function calculate_lead_time_on_candidate_save($post_id): void {
        // ACF passes non-numeric IDs for users (user_123), options, etc. - bail early.
        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;

        // Only process PO candidates
        if (get_post_type($post_id) !== 'quad_po_candidate') {
            return;
        }

        // Only in admin context and when lead time service is available
        if (!is_admin() || !$this->lead_time_service) {
            return;
        }

        // Get SKU and vendor from candidate (now using the SAVED values)
        $sku = get_field('our_sku', $post_id);
        $vendor = get_field('vendor', $post_id);

        if (empty($sku) || empty($vendor)) {
            // Clear lead time field when SKU or vendor is missing
            update_field('lead_time_days', '', $post_id);
            return;
        }

        // Calculate lead time based on current SKU/vendor combination
        $lead_time_result = $this->lead_time_service->calculate_lead_time($sku, $vendor);

        // Update the lead_time_days field with calculated value, or clear it if no history
        if ($lead_time_result['has_history'] && $lead_time_result['avg_days'] !== null) {
            update_field('lead_time_days', $lead_time_result['avg_days'], $post_id);
        } else {
            // Clear the field when there's no history to avoid showing stale data
            update_field('lead_time_days', '', $post_id);
        }
    }

    /**
     * Prepare lead time field for display.
     *
     * Shows calculated average with data point count, or "No History".
     *
     * @param array<string, mixed> $field ACF field array.
     * @return array<string, mixed>
     */
    public function prepare_candidate_lead_time_field($field) {
        if (!is_array($field)) {
            return $field;
        }

        // Make field read-only
        $field['readonly'] = 1;
        $field['disabled'] = 0;

        // Get post ID from field context
        $post_id = 0;
        if (isset($field['ID'])) {
            $post_id = (int) $field['ID'];
        } elseif (isset($_GET['post'])) {
            $post_id = (int) $_GET['post'];
        }

        if ($post_id === 0 || !$this->lead_time_service) {
            return $field;
        }

        // Get SKU and vendor
        $sku = get_field('our_sku', $post_id);
        $vendor = get_field('vendor', $post_id);

        if (empty($sku) || empty($vendor)) {
            $field['append'] = __('(No SKU/Vendor)', 'quadica-purchasing');
            return $field;
        }

        // Get cached lead time result
        $lead_time_result = $this->lead_time_service->calculate_lead_time($sku, $vendor);

        // Format append text with data point count or "No History"
        if ($lead_time_result['has_history'] && $lead_time_result['avg_days'] !== null) {
            $field['append'] = sprintf(
                // translators: %d is number of receipts analyzed
                _n(
                    'day (%d receipt)',
                    'days (%d receipts)',
                    $lead_time_result['data_points'],
                    'quadica-purchasing'
                ),
                $lead_time_result['data_points']
            );

            // Add cache status to instructions
            if ($lead_time_result['cached']) {
                $field['instructions'] = __('Calculated from receiving history (cached for 8 hours)', 'quadica-purchasing');
            } else {
                $field['instructions'] = __('Calculated from receiving history', 'quadica-purchasing');
            }
        } else {
            // No history available - clear the field value to avoid showing stale data
            $field['value'] = '';
            $field['append'] = __('No History', 'quadica-purchasing');
            $field['instructions'] = __('No receiving history available for this SKU/vendor combination', 'quadica-purchasing');
            $field['placeholder'] = '—';
        }

        return $field;
    }

    /**
     * Load the calculated status value for the status field.
     *
     * @param mixed $value The field value (will be null since we don't store it).
     * @param int $post_id The post ID.
     * @param array $field The field array.
     * @return string The calculated status label.
     */
    public function load_po_status_value($value, $post_id, $field) {
        if (!$this->status_service) {
            return $value;
        }

        // Recalculate status on-the-fly to ensure field shows current state
        $status = $this->status_service->calculate_status($post_id);
        $label = $this->status_service->get_status_label($status);

        return $label;
    }

    /**
     * Prevent ACF from saving the status field value.
     *
     * The status is calculated automatically and stored in _qpm_po_status meta.
     * This field is display-only, so we prevent ACF from saving any value to it.
     *
     * @param mixed $value The value to save.
     * @param int $post_id The post ID.
     * @param array $field The field array.
     * @return null Always returns null to prevent saving.
     */
    public function prevent_po_status_save($value, $post_id, $field) {
        // Return null to prevent ACF from saving this field
        return null;
    }

    public function remove_candidate_add_new_menu(): void {
        remove_submenu_page('edit.php?post_type=quad_po_candidate', 'post-new.php?post_type=quad_po_candidate');
    }

    /**
     * @param array<string, string> $actions
     */
    public function add_candidate_row_actions(array $actions, $post): array {
        if ($post->post_type !== 'quad_po_candidate') {
            return $actions;
        }

        $url = wp_nonce_url(
            add_query_arg([
                'action' => 'qpm_generate_po',
                'candidate_id' => (int) $post->ID,
            ], admin_url('admin-post.php')),
            'qpm_generate_po'
        );

        $actions['qpm_generate_po'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url($url),
            esc_html__('Generate PO', 'quadica-purchasing')
        );

        return $actions;
    }

    /**
     * @param array<string, string> $actions
     */
    public function add_purchase_order_row_actions(array $actions, $post): array {
        if ($post->post_type !== 'quad_purchase_order') {
            return $actions;
        }

        $url = wp_nonce_url(
            add_query_arg([
                'action' => 'qpm_receive_po',
                'po_id' => (int) $post->ID,
            ], admin_url('admin-post.php')),
            'qpm_receive_po'
        );

        $actions['qpm_receive_po'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url($url),
            esc_html__('Mark Received', 'quadica-purchasing')
        );

        return $actions;
    }

    public function handle_generate_po(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Insufficient permissions.', 'quadica-purchasing'));
        }

        check_admin_referer('qpm_generate_po');

        $candidate_id = isset($_GET['candidate_id']) ? (int) $_GET['candidate_id'] : 0;
        if ($candidate_id <= 0) {
            wp_safe_redirect(add_query_arg('qpm_po_notice', 'error', admin_url()));
            exit;
        }

        $po_id = $this->workflow->generate_from_candidate($candidate_id);
        $notice = $po_id > 0 ? 'generated' : 'error';

        wp_safe_redirect(add_query_arg([
            'post_type' => 'quad_po_candidate',
            'qpm_po_notice' => $notice,
            'po_id' => $po_id,
        ], admin_url('edit.php')));
        exit;
    }

    public function handle_receive_po(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Insufficient permissions.', 'quadica-purchasing'));
        }

        check_admin_referer('qpm_receive_po');

        $po_id = isset($_GET['po_id']) ? (int) $_GET['po_id'] : 0;
        if ($po_id <= 0) {
            wp_safe_redirect(add_query_arg('qpm_po_notice', 'error', admin_url()));
            exit;
        }

        $items = get_post_meta($po_id, '_qpm_po_items', true);
        if (!is_array($items)) {
            $items = [];
        }

        $receipts = [];
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['sku'])) {
                continue;
            }

            $receipts[] = [
                'sku' => $item['sku'],
                'quantity' => (int) ($item['required_quantity'] ?? 0),
            ];
        }

        $this->workflow->receive_items($po_id, $receipts);

        wp_safe_redirect(add_query_arg([
            'post_type' => 'quad_purchase_order',
            'qpm_po_notice' => 'received',
            'po_id' => $po_id,
        ], admin_url('edit.php')));
        exit;
    }

    public function handle_delete_purchase_order(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Insufficient permissions.', 'quadica-purchasing'));
        }

        $post_id = isset($_GET['post_id']) ? (int) $_GET['post_id'] : 0;
        $nonce = isset($_GET['_wpnonce']) ? (string) $_GET['_wpnonce'] : '';

        if ($post_id <= 0 || !wp_verify_nonce($nonce, self::DELETE_ACTION . '_' . $post_id)) {
            wp_die(__('Invalid request.', 'quadica-purchasing'));
        }

        if (!current_user_can('delete_post', $post_id)) {
            wp_die(__('You do not have permission to delete this purchase order.', 'quadica-purchasing'));
        }

        $status = $this->get_purchase_order_status($post_id);
        if ($this->is_purchase_order_deletion_locked($status)) {
            wp_safe_redirect($this->get_purchase_orders_list_url([
                'qpm_po_notice' => 'po_delete_forbidden',
                'po_id' => $post_id,
            ]));
            exit;
        }

        $items = $this->collect_purchase_order_items($post_id);

        $deleted = wp_delete_post($post_id, true);
        if ($deleted === false) {
            wp_safe_redirect($this->get_purchase_orders_list_url([
                'qpm_po_notice' => 'po_delete_error',
            ]));
            exit;
        }

        if (!empty($items)) {
            $this->restore_purchase_order_requirements($items, $post_id);
        }

        wp_safe_redirect($this->get_purchase_orders_list_url([
            'qpm_po_notice' => 'po_deleted',
        ]));
        exit;
    }

    /**
     * Handle PDF download request for a purchase order.
     *
     * Generates PDF via Sevalla PDF service and sends it to the browser.
     */
    public function handle_download_po_pdf(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Insufficient permissions.', 'quadica-purchasing'));
        }

        $post_id = isset($_GET['post_id']) ? (int) $_GET['post_id'] : 0;
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';

        if ($post_id <= 0 || !wp_verify_nonce($nonce, 'download_po_pdf_' . $post_id)) {
            wp_die(__('Invalid request.', 'quadica-purchasing'));
        }

        if (!current_user_can('edit_post', $post_id)) {
            wp_die(__('You do not have permission to view this purchase order.', 'quadica-purchasing'));
        }

        $post = get_post($post_id);
        if (!$post instanceof WP_Post || $post->post_type !== 'quad_purchase_order') {
            wp_die(__('The requested purchase order could not be found.', 'quadica-purchasing'));
        }

        // Get the print service to generate HTML
        $print_service = new \QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderPrintService($this->workflow);
        $html = $print_service->get_printable_html($post, false);

        if (empty($html)) {
            wp_die(__('Failed to generate purchase order HTML.', 'quadica-purchasing'));
        }

        // Get PDF service
        $credential_manager = new \QuadicaPurchasingManagement\Services\Pdf\SevallaPdfCredentialManager();
        $pdf_service = new \QuadicaPurchasingManagement\Services\Pdf\SevallaPdfService($credential_manager);

        if (!$pdf_service->is_available()) {
            wp_die(__('PDF service is not available. Please check settings.', 'quadica-purchasing'));
        }

        // Generate PDF
        $pdf = $pdf_service->generate_po_pdf($post_id, $html);

        if (is_wp_error($pdf)) {
            wp_die(esc_html($pdf->get_error_message()));
        }

        // Get PO number for filename
        $po_number = get_field('po', $post_id);
        if (empty($po_number)) {
            $po_number = (string) $post_id;
        }

        $filename = sprintf('PO-%s.pdf', sanitize_file_name($po_number));

        // Save a copy to the test directory for debugging/verification
        $upload_dir = wp_upload_dir();
        $test_dir = trailingslashit($upload_dir['basedir']) . 'pdf_gen_tests';
        if (!file_exists($test_dir)) {
            wp_mkdir_p($test_dir);
        }
        $test_filepath = trailingslashit($test_dir) . $filename;
        file_put_contents($test_filepath, $pdf);

        // Send PDF to browser
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');

        echo $pdf;
        exit;
    }

    /**
     * Handle automatic PO deletion from validation service.
     *
     * Restores SKUs to Required SKU backlog when a PO is auto-deleted
     * due to failed validation checks.
     *
     * @param int   $post_id The deleted PO post ID.
     * @param array $skus    Array of SKU data from the deleted PO (ACF repeater rows).
     */
    public function handle_auto_deleted_purchase_order(int $post_id, array $skus): void {
        if (empty($skus)) {
            return;
        }

        // Convert SKU data to items format expected by restore method
        // ACF repeater rows may have field name (order_qty) OR field key (field_po_details_order_qty)
        // depending on the format parameter passed to get_field()
        $items = [];
        foreach ($skus as $sku_data) {
            if (!is_array($sku_data)) {
                continue;
            }

            // Extract SKU - try field name first, then field key as fallback
            $sku = '';
            if (isset($sku_data['sku']) && is_string($sku_data['sku'])) {
                $sku = $sku_data['sku'];
            } elseif (isset($sku_data['field_po_details_sku']) && is_string($sku_data['field_po_details_sku'])) {
                $sku = $sku_data['field_po_details_sku'];
            }

            // Extract order quantity - try field name first, then field key as fallback
            $quantity = 0;
            if (isset($sku_data['order_qty'])) {
                $quantity = (int) round((float) $sku_data['order_qty']);
            } elseif (isset($sku_data['field_po_details_order_qty'])) {
                $quantity = (int) round((float) $sku_data['field_po_details_order_qty']);
            }

            if ($sku !== '' && $quantity > 0) {
                $items[] = [
                    'sku' => $sku,
                    'quantity' => $quantity,
                ];
            }
        }

        if (!empty($items)) {
            $this->restore_purchase_order_requirements($items, $post_id);
        }
    }

    public function handle_duplicate_candidate(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Insufficient permissions.', 'quadica-purchasing'));
        }

        $post_id = isset($_GET['post_id']) ? (int) $_GET['post_id'] : 0;
        if ($post_id <= 0) {
            wp_safe_redirect(add_query_arg([
                'post_type' => 'quad_po_candidate',
                'qpm_po_notice' => 'error',
            ], admin_url('edit.php')));
            exit;
        }

        check_admin_referer('qpm_duplicate_candidate_' . $post_id);

        $original = get_post($post_id);
        if (!$original instanceof WP_Post || $original->post_type !== 'quad_po_candidate') {
            wp_safe_redirect(add_query_arg([
                'post_type' => 'quad_po_candidate',
                'qpm_po_notice' => 'error',
            ], admin_url('edit.php')));
            exit;
        }

        $new_id = $this->duplicate_candidate_post($original);
        $notice = $new_id > 0 ? 'duplicated' : 'error';

        wp_safe_redirect(add_query_arg([
            'post_type' => 'quad_po_candidate',
            'qpm_po_notice' => $notice,
            'duplicate_id' => $new_id,
        ], admin_url('edit.php')));
        exit;
    }

    public function handle_stage_po_generation(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Insufficient permissions.', 'quadica-purchasing'));
        }

        check_admin_referer('qpm_stage_po_generation');

        $candidate_ids = $this->get_included_candidate_ids();

        if (empty($candidate_ids)) {
            wp_safe_redirect(add_query_arg([
                'post_type' => 'quad_po_candidate',
                'qpm_po_notice' => 'batches_none',
            ], admin_url('edit.php')));
            exit;
        }

        $stage_result = $this->workflow->stage_generation_batches($candidate_ids);

        if ($stage_result['created'] <= 0) {
            if (!empty($stage_result['missing_vendor'])) {
                wp_safe_redirect(add_query_arg([
                    'post_type' => 'quad_po_candidate',
                    'qpm_po_notice' => 'batches_missing_vendor',
                    'missing_vendor' => count($stage_result['missing_vendor']),
                ], admin_url('edit.php')));
                exit;
            }

            wp_safe_redirect(add_query_arg([
                'post_type' => 'quad_po_candidate',
                'qpm_po_notice' => 'batches_error',
            ], admin_url('edit.php')));
            exit;
        }

        // Directly process the staged batches into Purchase Orders
        $process_result = $this->workflow->process_generation_batches();

        $args = [
            'post_type' => 'quad_purchase_order',
            'qpm_po_notice' => 'pos_processed',
            'created' => $process_result['created'],
            'candidates_removed' => $process_result['candidates_removed'],
            'required_removed' => $process_result['required_removed'],
            'skipped' => $process_result['skipped'],
        ];

        if (!empty($stage_result['missing_vendor'])) {
            $args['missing_vendor'] = count($stage_result['missing_vendor']);
        }

        wp_safe_redirect(add_query_arg($args, admin_url('edit.php')));
        exit;
    }

    public function maybe_render_notice(): void {
        if (empty($_GET['qpm_po_notice'])) {
            return;
        }

        $notice = sanitize_key((string) $_GET['qpm_po_notice']);
        $po_id = isset($_GET['po_id']) ? (int) $_GET['po_id'] : 0;

        if ($notice === 'generated') {
            printf(
                '<div class="notice notice-success"><p>%s</p></div>',
                esc_html(sprintf(__('Purchase order %d generated successfully.', 'quadica-purchasing'), $po_id))
            );
        } elseif ($notice === 'received') {
            printf(
                '<div class="notice notice-success"><p>%s</p></div>',
                esc_html(sprintf(__('Purchase order %d marked as received.', 'quadica-purchasing'), $po_id))
            );
        } elseif ($notice === 'refreshed') {
            $summary = get_option('qpm_po_candidates_last_run', []);
            $created = isset($summary['created']) ? (int) $summary['created'] : 0;
            $processed = isset($summary['processed']) ? (int) $summary['processed'] : 0;
            $message = sprintf(
                __('PO candidates refreshed. Processed %1$d SKUs, created %2$d candidates.', 'quadica-purchasing'),
                $processed,
                $created
            );

            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
        } elseif ($notice === 'batches_none') {
            echo '<div class="notice notice-warning"><p>' . esc_html__('No PO candidates are marked with "Include On PO". Select candidates before generating purchase orders.', 'quadica-purchasing') . '</p></div>';
        } elseif ($notice === 'batches_missing_vendor') {
            $missing = isset($_GET['missing_vendor']) ? max(0, (int) $_GET['missing_vendor']) : 0;
            $message = $missing > 0
                ? sprintf(__('Unable to stage %d candidates because no vendor was assigned. Update the vendor and try again.', 'quadica-purchasing'), $missing)
                : __('Unable to stage candidates because vendor details are missing.', 'quadica-purchasing');

            echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        } elseif ($notice === 'pos_processed') {
            $created = isset($_GET['created']) ? max(0, (int) $_GET['created']) : 0;
            $candidates_removed = isset($_GET['candidates_removed']) ? max(0, (int) $_GET['candidates_removed']) : 0;
            $required_removed = isset($_GET['required_removed']) ? max(0, (int) $_GET['required_removed']) : 0;
            $skipped = isset($_GET['skipped']) ? max(0, (int) $_GET['skipped']) : 0;
            $missing_vendor = isset($_GET['missing_vendor']) ? max(0, (int) $_GET['missing_vendor']) : 0;

            $message = sprintf(
                __('Generated %1$d purchase orders (%2$d candidates removed, %3$d required SKUs cleared).', 'quadica-purchasing'),
                $created,
                $candidates_removed,
                $required_removed
            );

            if ($skipped > 0) {
                $message .= ' ' . sprintf(__('Skipped %d batches due to missing data.', 'quadica-purchasing'), $skipped);
            }

            if ($missing_vendor > 0) {
                $message .= ' ' . sprintf(__('Skipped %d candidates with missing vendor details.', 'quadica-purchasing'), $missing_vendor);
            }

            echo '<div class="notice notice-success"><p>' . esc_html($message) . '</p></div>';
        } elseif ($notice === 'po_deleted') {
            echo '<div class="notice notice-success"><p>' . esc_html__('Purchase order deleted and demand returned to the Required SKUs backlog.', 'quadica-purchasing') . '</p></div>';
        } elseif ($notice === 'po_delete_forbidden') {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Cannot delete a partially or fully received purchase order.', 'quadica-purchasing') . '</p></div>';
        } elseif ($notice === 'po_delete_error') {
            echo '<div class="notice notice-error"><p>' . esc_html__('Unable to delete the purchase order. Please try again or review the logs.', 'quadica-purchasing') . '</p></div>';
        } elseif ($notice === 'po_auto_deleted') {
            echo '<div class="notice notice-success"><p>' . esc_html__('Purchase order automatically deleted (all items removed). Demand returned to the Required SKUs backlog.', 'quadica-purchasing') . '</p></div>';
        } elseif ($notice === 'duplicated') {
            $duplicate_id = isset($_GET['duplicate_id']) ? (int) $_GET['duplicate_id'] : 0;
            $message = __('PO candidate duplicated.', 'quadica-purchasing');

            if ($duplicate_id > 0) {
                $link = get_edit_post_link($duplicate_id);
                if ($link) {
                    $message = sprintf(
                        __('PO candidate duplicated. <a href="%s">Edit the new copy</a>.', 'quadica-purchasing'),
                        esc_url($link)
                    );
                    echo '<div class="notice notice-success"><p>' . wp_kses($message, ['a' => ['href' => []]]) . '</p></div>';
                    return;
                }
            }

            echo '<div class="notice notice-success"><p>' . esc_html($message) . '</p></div>';
        } elseif ($notice === 'bulk_generated') {
            // Phase 18: Bulk PO generation notice
            $generated = isset($_GET['generated_count']) ? max(0, (int) $_GET['generated_count']) : 0;
            $errors = isset($_GET['error_count']) ? max(0, (int) $_GET['error_count']) : 0;

            if ($generated > 0) {
                $message = sprintf(
                    _n(
                        'Generated %d purchase order from %d candidate.',
                        'Generated %d purchase orders from %d candidates.',
                        $generated,
                        'quadica-purchasing'
                    ),
                    $generated,
                    $generated
                );

                if ($errors > 0) {
                    $message .= ' ' . sprintf(
                        _n(
                            '%d candidate could not be processed.',
                            '%d candidates could not be processed.',
                            $errors,
                            'quadica-purchasing'
                        ),
                        $errors
                    );
                }

                echo '<div class="notice notice-success"><p>' . esc_html($message) . '</p></div>';
            } elseif ($errors > 0) {
                $message = sprintf(
                    _n(
                        'Unable to generate purchase order from %d candidate. Please check candidate data and try again.',
                        'Unable to generate purchase orders from %d candidates. Please check candidate data and try again.',
                        $errors,
                        'quadica-purchasing'
                    ),
                    $errors
                );

                echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
            }
        } elseif ($notice === 'bulk_deleted') {
            // Phase 18: Bulk candidate deletion notice
            $deleted = isset($_GET['deleted_count']) ? max(0, (int) $_GET['deleted_count']) : 0;

            if ($deleted > 0) {
                $message = sprintf(
                    _n(
                        'Deleted %d candidate. Demand returned to the Required SKUs backlog.',
                        'Deleted %d candidates. Demand returned to the Required SKUs backlog.',
                        $deleted,
                        'quadica-purchasing'
                    ),
                    $deleted
                );

                echo '<div class="notice notice-success"><p>' . esc_html($message) . '</p></div>';
            } else {
                echo '<div class="notice notice-warning"><p>' . esc_html__('No candidates were deleted.', 'quadica-purchasing') . '</p></div>';
            }
        } elseif ($notice === 'error') {
            echo '<div class="notice notice-error"><p>' . esc_html__('Purchase order action failed.', 'quadica-purchasing') . '</p></div>';
        }
    }

    public function render_candidate_last_update_notice(): void {
        if (!$this->is_candidate_list_screen()) {
            return;
        }

        $summary = get_option('qpm_po_candidates_last_run');
        if (!is_array($summary)) {
            echo '<div class="notice notice-info"><p>' . esc_html__('PO candidates have not been generated yet.', 'quadica-purchasing') . '</p></div>';
            return;
        }

        $timestamp = isset($summary['generated_at']) ? (int) $summary['generated_at'] : 0;
        $processed = isset($summary['processed']) ? (int) $summary['processed'] : 0;
        $created = isset($summary['created']) ? (int) $summary['created'] : 0;
        $trigger = isset($summary['trigger']) ? (string) $summary['trigger'] : 'automatic';
        $skus = isset($summary['skus']) && is_array($summary['skus']) ? array_filter(array_map('sanitize_text_field', $summary['skus'])) : [];

        $trigger_labels = [
            'manual' => __('Manual refresh', 'quadica-purchasing'),
            'cli' => __('Command line', 'quadica-purchasing'),
            'event' => __('Backlog update', 'quadica-purchasing'),
            'scheduled' => __('Scheduled task', 'quadica-purchasing'),
            'automatic' => __('Automatic run', 'quadica-purchasing'),
        ];

        $trigger_label = $trigger_labels[$trigger] ?? $trigger_labels['automatic'];

        $formatted_time = $timestamp > 0
            ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $timestamp)
            : __('Unknown time', 'quadica-purchasing');

        if (!empty($skus) && count($skus) > 5) {
            $skus_list = sprintf(__('%d SKUs', 'quadica-purchasing'), count($skus));
        } elseif (!empty($skus)) {
            $skus_list = implode(', ', $skus);
        } else {
            $skus_list = __('None', 'quadica-purchasing');
        }

        printf(
            '<div class="notice notice-info"><p>%s</p><p>%s</p></div>',
            esc_html(sprintf(__('Last refreshed on %1$s via %2$s. Processed %3$d SKUs, created %4$d candidates.', 'quadica-purchasing'), $formatted_time, $trigger_label, $processed, $created)),
            esc_html(sprintf(__('Candidates: %s', 'quadica-purchasing'), $skus_list))
        );
    }

    public function render_candidate_refresh_button(): void {
        if (!$this->is_candidate_list_screen()) {
            return;
        }

        $refresh_nonce = wp_create_nonce('qpm_po_refresh');
        $refresh_url = add_query_arg(
            [
                'action' => 'qpm_po_refresh',
                '_wpnonce' => $refresh_nonce,
            ],
            admin_url('admin-post.php')
        );

        $stage_nonce = wp_create_nonce('qpm_stage_po_generation');
        $stage_url = add_query_arg(
            [
                'action' => 'qpm_stage_po_generation',
                '_wpnonce' => $stage_nonce,
            ],
            admin_url('admin-post.php')
        );

        printf(
            '<script type="text/javascript">jQuery(function($){var $wrap=$(".wrap");var $title=$wrap.find("h1").first();if(!$title.length){return;} $wrap.find(".page-title-action.qpm-po-refresh-button, .page-title-action.qpm-generate-po-button").remove(); $wrap.find(".page-title-action[href*=\'post-new.php?post_type=quad_po_candidate\']").remove(); var buttons=[{cls:"qpm-generate-po-button",url:%s,label:%s},{cls:"qpm-po-refresh-button",url:%s,label:%s}];
            buttons.forEach(function(btn){$("<a>").addClass("page-title-action "+btn.cls).attr("href",btn.url).text(btn.label).insertAfter($title);});});</script>',
            wp_json_encode($stage_url),
            wp_json_encode(__('Generate Purchase Orders', 'quadica-purchasing')),
            wp_json_encode($refresh_url),
            wp_json_encode(__('Refresh PO Candidates', 'quadica-purchasing'))
        );
    }

    public function handle_manual_refresh(): void {
        if (!current_user_can('manage_woocommerce') && !current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions.', 'quadica-purchasing'));
        }

        check_admin_referer('qpm_po_refresh');

        // First rebuild Required SKUs from orders/BOMs to ensure backlog is current
        if ($this->required_sku_rebuild instanceof RequiredSkuRebuildService) {
            $this->required_sku_rebuild->run_rebuild();
        }

        // Then rebuild PO candidates from the refreshed backlog
        $this->manager->rebuild_from_backlog('manual');

        wp_safe_redirect(add_query_arg([
            'post_type' => 'quad_po_candidate',
            'qpm_po_notice' => 'refreshed',
        ], admin_url('edit.php')));
        exit;
    }

    /**
     * Identify candidate posts that are flagged for inclusion on a purchase order.
     *
     * @return array<int, int>
     */
    private function get_included_candidate_ids(): array {
        $posts = get_posts([
            'post_type' => 'quad_po_candidate',
            'post_status' => ['publish'],
            'numberposts' => -1,
            'fields' => 'ids',
            'meta_query' => [
                'relation' => 'OR',
                [
                    'key' => '_qpm_candidate_generation_pending',
                    'compare' => 'NOT EXISTS',
                ],
                [
                    'key' => '_qpm_candidate_generation_pending',
                    'value' => '0',
                    'compare' => '=',
                ],
            ],
        ]);

        if (empty($posts)) {
            return [];
        }

        $included = [];
        foreach ($posts as $post_id) {
            $post_id = (int) $post_id;
            if (!$this->workflow->candidate_is_included($post_id)) {
                continue;
            }

            $included[] = $post_id;
        }

        return $included;
    }

    private function is_candidate_list_screen(): bool {
        if (function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if ($screen && $screen->id === 'edit-quad_po_candidate') {
                return true;
            }
        }

        return isset($_GET['post_type']) && $_GET['post_type'] === 'quad_po_candidate';
    }

    private function duplicate_candidate_post(WP_Post $original): int {
        $sku = (string) get_post_meta($original->ID, '_qpm_candidate_sku', true);
        $title_source = $sku !== '' ? $sku : ($original->post_title !== '' ? $original->post_title : $original->ID);
        $current_user = get_current_user_id();

        $new_post_id = wp_insert_post([
            'post_type' => 'quad_po_candidate',
            'post_status' => 'draft',
            'post_title' => $title_source !== '' ? sprintf(__('%s Duplicate', 'quadica-purchasing'), $title_source) : __('PO Candidate Duplicate', 'quadica-purchasing'),
            'post_author' => $current_user > 0 ? $current_user : $original->post_author,
        ], true);

        if (!is_int($new_post_id) || $new_post_id <= 0) {
            return 0;
        }

        $meta = get_post_meta($original->ID);
        foreach ($meta as $key => $values) {
            if ($key === '_edit_lock' || $key === '_edit_last') {
                continue;
            }

            foreach ($values as $value) {
                update_post_meta($new_post_id, $key, $value);
            }
        }

        $now = time();
        update_post_meta($new_post_id, '_qpm_candidate_generated_at', $now);

        $summary = get_post_meta($new_post_id, '_qpm_candidate_summary', true);
        if (is_array($summary)) {
            $summary['generated_at'] = $now;
            $summary['trigger'] = 'manual-duplicate';
            update_post_meta($new_post_id, '_qpm_candidate_summary', $summary);
        }

        $items = get_post_meta($new_post_id, '_qpm_candidate_items', true);
        if (is_array($items)) {
            foreach ($items as &$item) {
                if (is_array($item)) {
                    $item['po_candidate_id'] = $new_post_id;
                }
            }
            unset($item);
            update_post_meta($new_post_id, '_qpm_candidate_items', $items);
        }

        return $new_post_id;
    }

    /**
     * AJAX handler for PO product search by SKU.
     */
    public function handle_po_product_search(): void {
        check_ajax_referer('qpm_search_po_products', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Insufficient permissions', 'quadica-purchasing')], 403);
        }

        $query = isset($_POST['query']) ? sanitize_text_field(wp_unslash($_POST['query'])) : '';
        $limit = isset($_POST['limit']) ? (int) $_POST['limit'] : 10;

        if (empty($query)) {
            wp_send_json_success([]);
            return;
        }

        // Use single SQL query with JOINs to avoid N+1 queries
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- LIKE value is properly escaped
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT
                    p.ID,
                    p.post_title,
                    pm_sku.meta_value AS sku,
                    pm_cost.meta_value AS cost,
                    pm_bin_num.meta_value AS bin_number,
                    pm_bin_loc.meta_value AS bin_location
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} pm_sku ON p.ID = pm_sku.post_id AND pm_sku.meta_key = '_sku'
                LEFT JOIN {$wpdb->postmeta} pm_cost ON p.ID = pm_cost.post_id AND pm_cost.meta_key = 'cost'
                LEFT JOIN {$wpdb->postmeta} pm_bin_num ON p.ID = pm_bin_num.post_id AND pm_bin_num.meta_key = 'bin_number'
                LEFT JOIN {$wpdb->postmeta} pm_bin_loc ON p.ID = pm_bin_loc.post_id AND pm_bin_loc.meta_key = 'bin_location'
                WHERE p.post_type IN ('product', 'product_variation')
                AND p.post_status IN ('publish', 'private')
                AND pm_sku.meta_value LIKE %s
                ORDER BY pm_sku.meta_value ASC
                LIMIT %d",
                '%' . $wpdb->esc_like($query) . '%',
                $limit
            )
        );

        $formatted = [];
        foreach ($results as $row) {
            $bin_number = trim((string) ($row->bin_number ?? ''));
            $bin_location = trim((string) ($row->bin_location ?? ''));

            $warehouse_bin = '';
            if ($bin_location !== '' && $bin_number !== '') {
                $warehouse_bin = $bin_location . ' - ' . $bin_number;
            } elseif ($bin_location !== '') {
                $warehouse_bin = $bin_location;
            } elseif ($bin_number !== '') {
                $warehouse_bin = $bin_number;
            }

            $formatted[] = [
                'sku' => $row->sku,
                'description' => $row->post_title,
                'warehouse_bin' => $warehouse_bin,
                'vendor_price' => $row->cost ?: '',
            ];
        }

        wp_send_json_success($formatted);
    }

    /**
     * Enqueue vendor comparison modal assets on candidate edit screen.
     */
    public function enqueue_vendor_comparison_assets(string $hook_suffix): void {
        $screen = get_current_screen();

        // Only load on PO candidate edit or list screens
        $allowed_hooks = ['post.php', 'edit.php'];
        if (!$screen || $screen->post_type !== 'quad_po_candidate' || !in_array($hook_suffix, $allowed_hooks, true)) {
            return;
        }

        // Enqueue modal CSS
        wp_enqueue_style(
            'qpm-vendor-comparison-modal',
            QPM_PLUGIN_URL . 'assets/css/admin/vendor-comparison-modal.css',
            [],
            QPM_VERSION . '-' . time()
        );

        // Enqueue modal JavaScript
        wp_enqueue_script(
            'qpm-vendor-comparison-modal',
            QPM_PLUGIN_URL . 'assets/js/admin/vendor-comparison-modal.js',
            ['jquery'],
            QPM_VERSION . '-' . time(),
            true
        );

        // Localize script with AJAX data
        wp_localize_script('qpm-vendor-comparison-modal', 'qpmVendorComparison', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('qpm_vendor_comparison'),
            'includeOnPoNonce' => wp_create_nonce('qpm_toggle_include_on_po'),
            'listButtonLabel' => __('Compare Vendors', 'quadica-purchasing'),
            'listButtonTitle' => __('Compare vendors for this candidate', 'quadica-purchasing'),
            'apiVendors' => $this->api_vendors,
            'selectionNeededLabel' => __('Selection Needed', 'quadica-purchasing'),
            'messages' => [
                'empty' => __('No vendor offers found for this candidate.', 'quadica-purchasing'),
                'configMissing' => __('Vendor comparison configuration is missing. Please reload the page and try again.', 'quadica-purchasing'),
                'unexpectedResponse' => __('Unexpected response format received while loading vendor offers.', 'quadica-purchasing'),
            ],
        ]);
    }

    /**
     * Render vendor comparison modal template in admin footer.
     */
    public function render_vendor_comparison_modal(): void {
        $screen = get_current_screen();

        // Only render on PO candidate admin screens
        if (!$screen || $screen->post_type !== 'quad_po_candidate') {
            return;
        }

        $template_path = QPM_PLUGIN_DIR . 'templates/admin/vendor-comparison-modal.php';
        if (file_exists($template_path)) {
            include $template_path;
        }
    }

    /**
     * Render "Compare Vendors" button on candidate edit screen.
     */
    public function render_compare_vendors_button(): void {
        $screen = get_current_screen();

        // Only render on PO candidate edit screen
        if (!$screen || $screen->post_type !== 'quad_po_candidate' || !isset($_GET['post'])) {
            return;
        }

        $post_id = (int) $_GET['post'];
        if ($post_id <= 0) {
            return;
        }

        // Get vendor display name for button text
        $vendor_display = $this->get_vendor_button_label($post_id);
        // Show just vendor name if selected, otherwise "Compare Vendors"
        $button_text = $vendor_display !== ''
            ? $vendor_display
            : __('Compare Vendors', 'quadica-purchasing');

        ?>
        <script type="text/javascript">
            jQuery(function($) {
                // Find the publish meta box
                var $publishBox = $('#submitdiv');
                if (!$publishBox.length) {
                    return;
                }

                // Find the major publishing actions div
                var $majorActions = $publishBox.find('#major-publishing-actions');
                if (!$majorActions.length) {
                    return;
                }

                // Create Compare Vendors button
                var $button = $('<div>')
                    .addClass('misc-pub-section')
                    .css({
                        'border-top': '1px solid #ddd',
                        'padding': '10px',
                        'text-align': 'center'
                    })
                    .append(
                        $('<button>')
                            .attr('type', 'button')
                            .addClass('button button-secondary button-large qpm-compare-vendors-button')
                            .attr('data-candidate-id', <?php echo (int) $post_id; ?>)
                            .css('width', '100%')
                            .html('<span class="dashicons dashicons-chart-bar" style="margin-top: 3px;"></span> <?php echo esc_html($button_text); ?>')
                    );

                // Insert before major publishing actions
                $majorActions.before($button);
            });
        </script>
        <?php
    }

    /**
     * AJAX handler to get vendor offers for a candidate.
     */
    public function handle_get_vendor_offers(): void {
        check_ajax_referer('qpm_vendor_comparison', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([
                'message' => __('Insufficient permissions.', 'quadica-purchasing'),
            ], 403);
        }

        $candidate_id = isset($_POST['candidate_id']) ? (int) $_POST['candidate_id'] : 0;
        if ($candidate_id <= 0) {
            wp_send_json_error([
                'message' => __('Invalid candidate ID.', 'quadica-purchasing'),
            ]);
        }

        // Get candidate items meta
        $items = get_post_meta($candidate_id, '_qpm_candidate_items', true);
        if (!is_array($items) || empty($items)) {
            wp_send_json_error([
                'message' => __('No candidate data found.', 'quadica-purchasing'),
            ]);
        }

        // Extract first item (candidates are single-SKU)
        $candidate = is_array($items[0]) ? $items[0] : [];

        $sku = isset($candidate['sku']) ? sanitize_text_field((string) $candidate['sku']) : '';
        $offers = [];

        if ($this->vendor_availability instanceof VendorAvailabilityService && $sku !== '') {
            $availability = $this->vendor_availability->fetch_all([$sku]);

            // Log what fetch_all returned for debugging
            error_log(sprintf('[QPM] fetch_all returned for SKU %s: %s', $sku, print_r($availability, true)));

            // Aggregate offers from all returned SKUs (vendors may return different part numbers)
            foreach ($availability as $vendor_sku => $vendor_offers) {
                if (is_array($vendor_offers)) {
                    error_log(sprintf('[QPM] Aggregating offers from vendor_sku %s: %d offers', $vendor_sku, count($vendor_offers)));
                    $offers = array_merge($offers, $vendor_offers);
                }
            }

            error_log(sprintf('[QPM] Total offers aggregated for modal: %d', count($offers)));
        }

        if (empty($offers) && isset($candidate['offers']) && is_array($candidate['offers'])) {
            $offers = $candidate['offers'];
        }

        // Get current vendor from meta (source of truth for manual overrides)
        // Fall back to candidate item vendor if meta doesn't exist
        $current_vendor = get_post_meta($candidate_id, '_qpm_candidate_vendor', true);
        if (empty($current_vendor)) {
            $current_vendor = isset($candidate['vendor']) ? (string) $candidate['vendor'] : '';
        }
        $required_qty = isset($candidate['required_quantity']) ? (int) $candidate['required_quantity'] : 0;

        // Apply price break selection based on required quantity
        foreach ($offers as &$offer) {
            if (is_array($offer) && !empty($offer['price_breaks']) && is_array($offer['price_breaks'])) {
                $offer['unit_price'] = \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\AbstractVendorClient::select_price_for_quantity(
                    $offer['price_breaks'],
                    $required_qty
                );
            }
        }
        unset($offer); // Break reference

        // Pre-scan to find minimum price across all offers
        $min_price = null;
        foreach ($offers as $offer) {
            if (is_array($offer) && isset($offer['unit_price']) && is_numeric($offer['unit_price'])) {
                $price = (float) $offer['unit_price'];
                if ($min_price === null || $price < $min_price) {
                    $min_price = $price;
                }
            }
        }

        // Calculate score for each offer using new stock-lead-price model
        $scored_offers = [];
        foreach ($offers as $offer) {
            if (!is_array($offer) || empty($offer['vendor'])) {
                continue;
            }

            $result = $this->calculate_offer_score($offer, $required_qty, $min_price);
            // Store score internally but don't include in response (modal no longer displays it)
            $offer['score'] = $result['score'];
            $scored_offers[] = $offer;
        }

        // Sort offers by score descending
        usort($scored_offers, static function ($a, $b) {
            return ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
        });

        if (!empty($offers) && is_array($items)) {
            $manual_selection_at = (int) get_post_meta($candidate_id, '_qpm_candidate_vendor_selected_at', true);
            $candidate['offers'] = $offers;
            $items[0] = $candidate;

            $auto_vendor_alias = $this->match_vendor_alias($current_vendor);
            $has_auto_vendor = ($manual_selection_at <= 0) && ($auto_vendor_alias !== '');

            if ($has_auto_vendor) {
                $items = $this->reset_candidate_vendor_selection($candidate_id, $items, $auto_vendor_alias);
                $candidate = $items[0] ?? [];
                $current_vendor = '';
            } else {
                if ($current_vendor !== '') {
                    $selected_offer = null;
                    foreach ($offers as $offer) {
                        if (is_array($offer) && isset($offer['vendor']) && (string) $offer['vendor'] === $current_vendor) {
                            $selected_offer = $offer;
                            break;
                        }
                    }

                    if ($selected_offer !== null) {
                        $items = $this->apply_vendor_offer($candidate_id, $candidate, $selected_offer, $items);
                        $candidate = $items[0];
                    } else {
                        update_post_meta($candidate_id, '_qpm_candidate_items', $items);
                    }
                } else {
                    update_post_meta($candidate_id, '_qpm_candidate_items', $items);
                }
            }
        }

        wp_send_json_success([
            'offers' => $scored_offers,
            'current_vendor' => $current_vendor,
            'required_qty' => $required_qty,
        ]);
    }

    /**
     * AJAX handler to update vendor selection for a candidate.
     */
    public function handle_update_vendor_selection(): void {
        check_ajax_referer('qpm_vendor_comparison', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([
                'message' => __('Insufficient permissions.', 'quadica-purchasing'),
            ], 403);
        }

        $candidate_id = isset($_POST['candidate_id']) ? (int) $_POST['candidate_id'] : 0;
        $vendor = isset($_POST['vendor']) ? sanitize_text_field((string) $_POST['vendor']) : '';

        if ($candidate_id <= 0 || $vendor === '') {
            wp_send_json_error([
                'message' => __('Invalid request parameters.', 'quadica-purchasing'),
            ]);
        }

        // Verify post exists and is a candidate
        $post = get_post($candidate_id);
        if (!$post instanceof WP_Post || $post->post_type !== 'quad_po_candidate') {
            wp_send_json_error([
                'message' => __('Invalid candidate.', 'quadica-purchasing'),
            ]);
        }

        // Get candidate items to find the matching offer
        $items = get_post_meta($candidate_id, '_qpm_candidate_items', true);
        if (!is_array($items) || empty($items)) {
            wp_send_json_error([
                'message' => __('No candidate data found.', 'quadica-purchasing'),
            ]);
        }

        $candidate = is_array($items[0]) ? $items[0] : [];
        $offers = isset($candidate['offers']) && is_array($candidate['offers']) ? $candidate['offers'] : [];
        $candidate['offers'] = $offers;
        $items[0] = $candidate;

        // Find the selected offer
        $selected_offer = null;
        foreach ($offers as $offer) {
            if (is_array($offer) && isset($offer['vendor']) && $offer['vendor'] === $vendor) {
                $selected_offer = $offer;
                break;
            }
        }

        if ($selected_offer === null) {
            wp_send_json_error([
                'message' => __('Selected vendor not found in offers.', 'quadica-purchasing'),
            ]);
        }

        $items = $this->apply_vendor_offer($candidate_id, $candidate, $selected_offer, $items);

        wp_send_json_success([
            'message' => __('Vendor selection updated successfully.', 'quadica-purchasing'),
        ]);
    }

    /**
     * Calculate a vendor offer score using the stock-lead-price priority model.
     *
     * Scoring prioritizes:
     * 1. Stock availability (sufficient stock heavily favored)
     * 2. Lead time (shorter is better)
     * 3. Price (lower is better, when comparable)
     *
     * @param array<string, mixed> $offer Single vendor offer data.
     * @param int $required_qty Required quantity for comparison.
     * @param float|null $min_price Minimum price across all offers (null if no prices available).
     *
     * @return array{score: int, components: array{stock: int, lead_penalty: int, price: int}} Score and component breakdown.
     */
    private function calculate_offer_score(array $offer, int $required_qty, ?float $min_price): array {
        // Extract offer data
        $quantity = isset($offer['quantity_available']) ? (int) $offer['quantity_available'] : 0;
        $lead_time = isset($offer['lead_time_days']) ? (int) $offer['lead_time_days'] : 0;
        $offer_price = isset($offer['unit_price']) && is_numeric($offer['unit_price']) ? (float) $offer['unit_price'] : null;

        // 1. Stock component (highest priority)
        $stock_component = 0;
        if ($required_qty <= 0) {
            // Treat as fully covered when no quantity required
            $stock_component = 2000;
        } else {
            $coverage_ratio = $quantity / $required_qty;

            if ($coverage_ratio >= 1.0) {
                // Full coverage: base 2000 + bonus for extra stock (up to 400 points)
                $excess_stock_bonus = min(($coverage_ratio - 1.0) * 200, 400);
                $stock_component = 2000 + (int) round($excess_stock_bonus);
            } else {
                // Partial coverage: scale from 0 to 1500 based on coverage ratio
                $stock_component = max(0, (int) round(1500 * $coverage_ratio));
            }
        }

        // 2. Lead time penalty (medium priority)
        // Capped at 90 days, 10 points deducted per day
        $lead_penalty = min(max($lead_time, 0), 90) * 10;

        // 3. Price component (lowest priority, tie-breaker)
        $price_component = 0;
        if ($min_price !== null && $offer_price !== null && $min_price > 0) {
            // Calculate price penalty as percentage over minimum
            $price_penalty_percent = max(0, ($offer_price - $min_price) / $min_price);
            // Convert to points (0-100 scale, inverted so lower price = higher score)
            $price_component = max(0, (int) round(100 - ($price_penalty_percent * 100)));
        }

        // Final score: stock - lead_penalty + price (ensure non-negative)
        $score = max(0, $stock_component - $lead_penalty + $price_component);

        return [
            'score' => $score,
            'components' => [
                'stock' => $stock_component,
                'lead_penalty' => $lead_penalty,
                'price' => $price_component,
            ],
        ];
    }

    /**
     * Determine the highest scoring offer using stock-lead-price priority.
     *
     * @param int $required_quantity
     * @param array<int, array<string, mixed>> $offers
     */
    private function select_preferred_offer(int $required_quantity, array $offers): ?array {
        if (empty($offers)) {
            return null;
        }

        // Pre-scan to find minimum price across all offers
        $min_price = null;
        foreach ($offers as $offer) {
            if (is_array($offer) && isset($offer['unit_price']) && is_numeric($offer['unit_price'])) {
                $price = (float) $offer['unit_price'];
                if ($min_price === null || $price < $min_price) {
                    $min_price = $price;
                }
            }
        }

        // Calculate scores and find best offer
        $preferred = null;
        $best_score = -1;
        $best_components = null;

        foreach ($offers as $offer) {
            if (!is_array($offer) || empty($offer['vendor'])) {
                continue;
            }

            $result = $this->calculate_offer_score($offer, $required_quantity, $min_price);
            $score = $result['score'];
            $components = $result['components'];

            if ($score > $best_score) {
                $best_score = $score;
                $best_components = $components;
                $preferred = [
                    'vendor' => sanitize_text_field((string) $offer['vendor']),
                    'sku' => isset($offer['sku']) ? sanitize_text_field((string) $offer['sku']) : '',
                    'quantity_available' => isset($offer['quantity_available']) ? (int) $offer['quantity_available'] : 0,
                    'lead_time_days' => isset($offer['lead_time_days']) ? (int) $offer['lead_time_days'] : 0,
                    'unit_price' => isset($offer['unit_price']) ? (float) $offer['unit_price'] : null,
                ];
            }
        }

        // Log the selection decision at debug level
        if ($preferred !== null && $best_components !== null) {
            error_log(sprintf(
                '[QPM] Vendor selection: %s (score: %d, stock: %d, lead_penalty: %d, price: %d)',
                $preferred['vendor'],
                $best_score,
                $best_components['stock'],
                $best_components['lead_penalty'],
                $best_components['price']
            ));
        }

        return $preferred;
    }

    /**
     * Persist the supplied offer against the candidate's stored data.
     *
     * @param int $candidate_id
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $offer
     * @param array<int, array<string, mixed>> $items
     *
     * @return array<int, array<string, mixed>>
     */
    private function apply_vendor_offer(int $candidate_id, array $candidate, array $offer, array $items): array {
        $vendor = sanitize_text_field((string) ($offer['vendor'] ?? ''));
        if ($vendor === '') {
            return $items;
        }

        $candidate['vendor'] = $vendor;
        $candidate['vendor_sku'] = isset($offer['sku']) ? sanitize_text_field((string) $offer['sku']) : ($candidate['vendor_sku'] ?? '');
        $candidate['lead_time_days'] = isset($offer['lead_time_days']) ? (int) $offer['lead_time_days'] : ($candidate['lead_time_days'] ?? null);
        $candidate['vendor_price'] = isset($offer['unit_price']) ? (float) $offer['unit_price'] : ($candidate['vendor_price'] ?? null);
        $candidate['vendor_stock'] = isset($offer['quantity_available']) ? (int) $offer['quantity_available'] : ($candidate['vendor_stock'] ?? null);

        $required_qty = (int) ($candidate['required_quantity'] ?? 0);
        if (!empty($candidate['vendor_price']) && $required_qty > 0) {
            $candidate['line_total'] = round((float) $candidate['vendor_price'] * $required_qty, 4);
        }

        $items[0] = $candidate;
        update_post_meta($candidate_id, '_qpm_candidate_vendor', $vendor);
        update_post_meta($candidate_id, '_qpm_candidate_items', $items);
        update_post_meta($candidate_id, '_qpm_candidate_vendor_selected_at', time());
        $vendor_alias = $this->match_vendor_alias($vendor);
        if ($vendor_alias !== '') {
            update_post_meta($candidate_id, '_qpm_candidate_api_vendor', $vendor_alias);
        } else {
            delete_post_meta($candidate_id, '_qpm_candidate_api_vendor');
        }

        if (function_exists('update_field')) {
            update_field('field_candidate_vendor', $vendor, $candidate_id);
            update_field('field_candidates_vendor_sku', $candidate['vendor_sku'], $candidate_id);
            $price_value = $candidate['vendor_price'];
            update_field('field_candidate_vendor_price', $price_value !== null ? (float) $price_value : '', $candidate_id);
            $stock_value = $candidate['vendor_stock'];
            update_field('field_candidates_vendor_stock', $stock_value !== null ? (int) $stock_value : '', $candidate_id);
            $lead_value = $candidate['lead_time_days'];
            update_field('field_candidates_lead_time_days', $lead_value !== null ? (int) $lead_value : '', $candidate_id);

            if (isset($candidate['line_total'])) {
                update_field('field_candidate_line_total', $candidate['line_total'], $candidate_id);
            }
        }

        return $items;
    }

    /**
     * Clear vendor selection and related metadata for a candidate.
     */
    private function reset_candidate_vendor_selection(int $candidate_id, $items, ?string $api_vendor = null): array {
        if (!is_array($items)) {
            $items = [];
        }

        if (isset($items[0]) && is_array($items[0])) {
            $candidate = $items[0];
            $candidate['vendor'] = '';
            unset(
                $candidate['vendor_sku'],
                $candidate['vendor_price'],
                $candidate['vendor_stock'],
                $candidate['lead_time_days'],
                $candidate['line_total']
            );
            $items[0] = $candidate;
        }

        update_post_meta($candidate_id, '_qpm_candidate_items', $items);
        delete_post_meta($candidate_id, '_qpm_candidate_vendor');
        delete_post_meta($candidate_id, '_qpm_candidate_vendor_selected_at');
        if ($api_vendor !== null && $api_vendor !== '') {
            update_post_meta($candidate_id, '_qpm_candidate_api_vendor', $api_vendor);
        } else {
            delete_post_meta($candidate_id, '_qpm_candidate_api_vendor');
        }

        if (function_exists('update_field')) {
            update_field('field_candidate_vendor', '', $candidate_id);
            update_field('field_candidates_vendor_sku', '', $candidate_id);
            update_field('field_candidate_vendor_price', '', $candidate_id);
            update_field('field_candidates_vendor_stock', '', $candidate_id);
            update_field('field_candidates_lead_time_days', '', $candidate_id);
            update_field('field_candidate_line_total', '', $candidate_id);
        }

        return $items;
    }

    public function maybe_reset_candidate_vendor_defaults(): void {
        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'edit-quad_po_candidate') {
            return;
        }

        global $wpdb;

        $candidate_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT pm.post_id
                 FROM {$wpdb->postmeta} AS pm
                 LEFT JOIN {$wpdb->postmeta} AS manual
                   ON manual.post_id = pm.post_id
                  AND manual.meta_key = %s
                 WHERE pm.meta_key = %s
                   AND pm.meta_value <> ''
                   AND (manual.meta_value IS NULL OR manual.meta_value = '' OR manual.meta_value = '0')",
                '_qpm_candidate_vendor_selected_at',
                '_qpm_candidate_vendor'
            )
        );

        if (empty($candidate_ids)) {
            return;
        }

        foreach ($candidate_ids as $candidate_id) {
            $candidate_id = (int) $candidate_id;
            if ($candidate_id <= 0) {
                continue;
            }

            $vendor_value = get_post_meta($candidate_id, '_qpm_candidate_vendor', true);
            if (!is_string($vendor_value) || $vendor_value === '') {
                continue;
            }

            $alias = $this->match_vendor_alias($vendor_value);
            if ($alias === '') {
                continue;
            }

            $items = get_post_meta($candidate_id, '_qpm_candidate_items', true);
            $this->reset_candidate_vendor_selection($candidate_id, $items, $alias);
        }
    }

    /**
     * Register bulk actions for PO candidate list table.
     *
     * Phase 18: Add bulk actions for generating POs and deleting candidates.
     *
     * @param array<string, string> $bulk_actions Existing bulk actions.
     * @return array<string, string> Modified bulk actions.
     */
    public function register_candidate_bulk_actions(array $bulk_actions): array {
        $bulk_actions['qpm_generate_pos'] = __('Generate Purchase Orders', 'quadica-purchasing');
        $bulk_actions['qpm_delete_candidates'] = __('Delete Candidates', 'quadica-purchasing');

        return $bulk_actions;
    }

    /**
     * Render vendor column with API vendor detection for Compare Vendors button.
     *
     * Phase 17: Button shows only for candidates with API-integrated vendors (digikey, mouser, future).
     * Vendor offers are queried on-demand when user opens the modal.
     */
    public function render_candidate_vendor_column(string $column, int $post_id): void {
        if (!$this->is_vendor_column_identifier($column)) {
            return;
        }

        // When ACP is active, only render the Compare Vendors button here
        // The vendor display itself is handled by ac/column/value filter
        if (class_exists('AC\ListScreen')) {
            // Only output the button (outside ACP's inline editing wrapper)
            $stored_alias = (string) get_post_meta($post_id, '_qpm_candidate_api_vendor', true);
            $vendor_value = get_field('vendor', $post_id);
            $vendor_string = trim((string) $vendor_value);
            $current_alias = $this->match_vendor_alias($vendor_string);
            $api_vendor = $stored_alias !== '' ? $stored_alias : $current_alias;

            if ($api_vendor !== '') {
                // Get vendor display name for button text
                $vendor_display = $this->get_vendor_button_label($post_id);
                // Show just vendor name if selected, otherwise "Compare Vendors"
                $button_text = $vendor_display !== ''
                    ? esc_html($vendor_display)
                    : esc_html__('Compare Vendors', 'quadica-purchasing');

                printf(
                    '<div class="qpm-vendor-actions-inline"><button type="button" class="button button-small button-secondary qpm-compare-vendors-button qpm-vendor-list-button" data-candidate-id="%1$d" title="%2$s"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span> %3$s</button></div>',
                    $post_id,
                    esc_attr__('Compare vendors for this candidate', 'quadica-purchasing'),
                    $button_text
                );
            }
            return;
        }

        // No ACP - output full HTML
        echo $this->get_vendor_column_html($post_id);
    }

    /**
     * Get formatted vendor display name for button text.
     *
     * @param int $post_id The post ID.
     * @return string The formatted vendor name (e.g., "DigiKey", "Mouser"), or empty string if no selection.
     */
    private function get_vendor_button_label(int $post_id): string {
        $vendor_value = get_field('vendor', $post_id);
        if (is_array($vendor_value)) {
            $vendor_value = implode(', ', $vendor_value);
        }

        // Fall back to custom_vendor if standard vendor field is empty
        if (empty($vendor_value)) {
            $custom_vendor_value = get_field('custom_vendor', $post_id);
            if (is_string($custom_vendor_value) && $custom_vendor_value !== '') {
                $vendor_value = $custom_vendor_value;
            }
        }

        $vendor_string = trim((string) $vendor_value);
        if ($vendor_string === '') {
            return '';
        }

        // Capitalize vendor name for display (e.g., "digikey" -> "DigiKey")
        $vendor_map = [
            'digikey' => 'DigiKey',
            'mouser' => 'Mouser',
            'future' => 'Future Electronics',
            'future electronics' => 'Future Electronics',
        ];

        $vendor_lower = strtolower($vendor_string);
        if (isset($vendor_map[$vendor_lower])) {
            return $vendor_map[$vendor_lower];
        }

        // Default: capitalize first letter
        return ucfirst($vendor_string);
    }

    /**
     * Generate vendor display span (without button).
     *
     * Returns only the vendor display span for use in ACP's inline editing wrapper.
     *
     * @param int $post_id The post ID.
     * @return string The vendor display span HTML.
     */
    private function get_vendor_display_span(int $post_id): string {
        $vendor_value = get_field('vendor', $post_id);
        if (is_array($vendor_value)) {
            $vendor_value = implode(', ', $vendor_value);
        }

        // Fall back to custom_vendor if standard vendor field is empty
        if (empty($vendor_value)) {
            $custom_vendor_value = get_field('custom_vendor', $post_id);
            if (is_string($custom_vendor_value) && $custom_vendor_value !== '') {
                $vendor_value = $custom_vendor_value;
            }
        }

        $selection_needed_label = __('Selection Needed', 'quadica-purchasing');
        $manual_selection_at = (int) get_post_meta($post_id, '_qpm_candidate_vendor_selected_at', true);
        $stored_alias = (string) get_post_meta($post_id, '_qpm_candidate_api_vendor', true);
        $vendor_string = trim((string) $vendor_value);

        $current_alias = $this->match_vendor_alias($vendor_string);

        // Store API vendor alias for Compare Vendors button visibility
        if ($stored_alias === '' && $current_alias !== '') {
            update_post_meta($post_id, '_qpm_candidate_api_vendor', $current_alias);
            $stored_alias = $current_alias;
        }

        $api_vendor = $stored_alias !== '' ? $stored_alias : $current_alias;

        $needs_selection = ($vendor_string === '');
        if (!$needs_selection && $api_vendor !== '' && $manual_selection_at <= 0) {
            $needs_selection = true;
        }

        $display_value = $needs_selection ? $selection_needed_label : ($vendor_string !== '' ? $vendor_string : $selection_needed_label);

        // Don't show vendor display span when button will show the vendor name
        // Button is rendered separately via render_candidate_vendor_column()
        $vendor_display = $this->get_vendor_button_label($post_id);
        $button_will_show_vendor = ($api_vendor !== '' && $vendor_display !== '');

        if ($button_will_show_vendor) {
            // Button will show vendor name, so don't duplicate it here
            // Return a hidden span to prevent ACP from showing raw value
            return '<span style="display:none;"></span>';
        }

        // Try to get vendor edit link for clickable display
        $vendor_edit_link = $this->get_vendor_edit_link($vendor_string);

        // Build display HTML - wrap in link if vendor found
        if ($vendor_edit_link && $vendor_string !== '' && $display_value !== $selection_needed_label) {
            $display_html = sprintf(
                '<a href="%s" target="_blank" rel="noopener noreferrer" title="%s">%s</a>',
                esc_url($vendor_edit_link),
                esc_attr__('Edit vendor (opens in new tab)', 'quadica-purchasing'),
                esc_html($display_value)
            );
        } else {
            $display_html = esc_html($display_value);
        }

        // Return only the display span (button rendered separately)
        return sprintf(
            '<span class="qpm-vendor-display" data-qpm-candidate-id="%1$d" data-qpm-api-vendor="%2$s">%3$s</span>',
            $post_id,
            esc_attr($api_vendor),
            $display_html
        );
    }

    /**
     * Generate vendor column HTML for display.
     *
     * Shared logic used by both manage_posts_custom_column action and ac/column/value filter.
     *
     * @param int $post_id The post ID.
     * @return string The HTML output for the vendor column.
     */
    private function get_vendor_column_html(int $post_id): string {
        $vendor_value = get_field('vendor', $post_id);
        if (is_array($vendor_value)) {
            $vendor_value = implode(', ', $vendor_value);
        }

        // Fall back to custom_vendor if standard vendor field is empty
        $custom_vendor_value = '';
        if (empty($vendor_value)) {
            $custom_vendor_value = get_field('custom_vendor', $post_id);
            if (is_string($custom_vendor_value) && $custom_vendor_value !== '') {
                $vendor_value = $custom_vendor_value;
            }
        }

        $selection_needed_label = __('Selection Needed', 'quadica-purchasing');
        $manual_selection_at = (int) get_post_meta($post_id, '_qpm_candidate_vendor_selected_at', true);
        $stored_alias = (string) get_post_meta($post_id, '_qpm_candidate_api_vendor', true);
        $vendor_string = trim((string) $vendor_value);

        $current_alias = $this->match_vendor_alias($vendor_string);

        // Store API vendor alias for Compare Vendors button visibility
        if ($stored_alias === '' && $current_alias !== '') {
            update_post_meta($post_id, '_qpm_candidate_api_vendor', $current_alias);
            $stored_alias = $current_alias;
        }

        $api_vendor = $stored_alias !== '' ? $stored_alias : $current_alias;

        $needs_selection = ($vendor_string === '');
        if (!$needs_selection && $api_vendor !== '' && $manual_selection_at <= 0) {
            $needs_selection = true;
        }

        $display_value = $needs_selection ? $selection_needed_label : ($vendor_string !== '' ? $vendor_string : $selection_needed_label);

        // Get vendor display name for button text
        $vendor_display = $this->get_vendor_button_label($post_id);
        $has_button = ($api_vendor !== '');
        $button_shows_vendor = $has_button && $vendor_display !== '';

        // Build HTML output - hide vendor display span when button shows the vendor name
        $html = '';
        if (!$button_shows_vendor) {
            // Try to get vendor edit link for clickable display
            $vendor_edit_link = $this->get_vendor_edit_link($vendor_string);

            // Build display HTML - wrap in link if vendor found
            if ($vendor_edit_link && $vendor_string !== '' && $display_value !== $selection_needed_label) {
                $display_html = sprintf(
                    '<a href="%s" target="_blank" rel="noopener noreferrer" title="%s">%s</a>',
                    esc_url($vendor_edit_link),
                    esc_attr__('Edit vendor (opens in new tab)', 'quadica-purchasing'),
                    esc_html($display_value)
                );
            } else {
                $display_html = esc_html($display_value);
            }

            $html = sprintf(
                '<span class="qpm-vendor-display" data-qpm-candidate-id="%1$d" data-qpm-api-vendor="%2$s">%3$s</span>',
                $post_id,
                esc_attr($api_vendor),
                $display_html
            );
        }

        if ($has_button) {
            // Show just vendor name if selected, otherwise "Compare Vendors"
            $button_text = $button_shows_vendor
                ? esc_html($vendor_display)
                : esc_html__('Compare Vendors', 'quadica-purchasing');

            $html .= sprintf(
                '<div class="qpm-vendor-actions-inline"><button type="button" class="button button-small button-secondary qpm-compare-vendors-button qpm-vendor-list-button" data-candidate-id="%1$d" title="%2$s"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span> %3$s</button></div>',
                $post_id,
                esc_attr__('Compare vendors for this candidate', 'quadica-purchasing'),
                $button_text
            );
        }

        return $html;
    }

    /**
     * Provide custom HTML for Admin Columns Pro vendor field rendering.
     *
     * Replaces ACP's default value output with our custom vendor display including
     * "Selection Needed" logic and Compare Vendors button.
     *
     * @param string $value  The column value.
     * @param int    $id     The post ID.
     * @param object $column The Admin Columns column object.
     * @return string Custom HTML for vendor column, original value otherwise.
     */
    public function disable_acp_vendor_column_for_candidates(string $value, int $id, $column): string {
        // Check if this is quad_po_candidate post type
        $post = get_post($id);
        if (!$post || $post->post_type !== 'quad_po_candidate') {
            return $value;
        }

        if ($this->is_acp_vendor_column($column)) {
            // Return only vendor display span (button rendered separately via manage_posts_custom_column)
            return $this->get_vendor_display_span($id);
        }

        return $value;
    }

    /**
     * Render "Our SKU" column as a clickable link to the WooCommerce product edit page.
     *
     * Links open in a new tab. If the product is not found, returns plain text.
     *
     * @param string $value  The column value.
     * @param int    $id     The post ID.
     * @param object $column The Admin Columns column object.
     * @return string Modified HTML with link, or original value.
     */
    public function render_our_sku_column_link(string $value, int $id, $column): string {
        // Only modify quad_po_candidate post type
        $post = get_post($id);
        if (!$post || $post->post_type !== 'quad_po_candidate') {
            return $value;
        }

        // Check if this is the our_sku column (ACF field or ACP column)
        if (!$this->is_our_sku_column($column)) {
            return $value;
        }

        $sku = get_field('our_sku', $id);
        if (empty($sku)) {
            return $value;
        }

        // Use cached batch lookup for product ID
        $product_id = $this->get_product_id_from_sku($sku);
        if (!$product_id) {
            return esc_html($sku); // Return plain text if product not found
        }

        $edit_link = get_edit_post_link($product_id);
        if (!$edit_link) {
            return esc_html($sku);
        }

        return sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer" title="%s">%s</a>',
            esc_url($edit_link),
            esc_attr__('Edit product (opens in new tab)', 'quadica-purchasing'),
            esc_html($sku)
        );
    }

    /**
     * Check if a column is the "Our SKU" column.
     *
     * @param object $column The Admin Columns column object.
     * @return bool True if this is the our_sku column.
     */
    private function is_our_sku_column($column): bool {
        if (!is_object($column)) {
            return false;
        }

        // Check for ACF column type with our_sku field
        if (method_exists($column, 'get_meta_key')) {
            $meta_key = $column->get_meta_key();
            if ($meta_key === 'our_sku') {
                return true;
            }
        }

        // Check column type property for ACP ACF field column
        if (property_exists($column, 'type') && $column->type === 'column-acf_field') {
            if (method_exists($column, 'get_field_key')) {
                $field_key = $column->get_field_key();
                if ($field_key === 'field_candidates_our_sku') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get the edit link for a vendor by slug or name.
     *
     * Looks up the vendor in the quad_vendor CPT by the vendor_slug meta field
     * and returns the admin edit URL if found.
     *
     * @param string $vendor_identifier Vendor slug or name (e.g., "digikey", "DigiKey").
     * @return string|null Edit URL or null if vendor not found.
     */
    private function get_vendor_edit_link(string $vendor_identifier): ?string {
        if (empty($vendor_identifier)) {
            return null;
        }

        // Normalize to slug format (lowercase, hyphens)
        $vendor_slug = sanitize_title($vendor_identifier);

        // Use cached batch lookup for vendor ID
        $vendor_id = $this->get_vendor_id_from_slug($vendor_slug);
        if (!$vendor_id) {
            return null;
        }

        $edit_link = get_edit_post_link($vendor_id);

        return $edit_link ?: null;
    }

    /**
     * Disable ACF Extended's automatic vendor column rendering for quad_po_candidate post type only.
     *
     * Prevents duplicate vendor display by suppressing ACF Extended's default rendering
     * while allowing our custom render_candidate_vendor_column() to handle it.
     * ACF Extended identifies columns by field key (field_candidate_vendor), so we hook
     * into both name= and key= filter variants.
     * Other post types using the vendor field will still render normally.
     *
     * @param bool   $render       Whether to render the field (default true).
     * @param array  $field        The ACF field array.
     * @param object $post         The WP_Post object.
     * @param string $column       The column name.
     * @param int    $post_id      The post ID.
     * @param object $field_object The ACF field object.
     * @return bool False to disable rendering for quad_po_candidate, true otherwise.
     */
    public function disable_acf_vendor_column_for_candidates(bool $render, array $field, $post, string $column, int $post_id, $field_object): bool {
        // Only disable ACF rendering for vendor column on quad_po_candidate post type
        if ($post && isset($post->post_type) && $post->post_type === 'quad_po_candidate') {
            return false;
        }

        return $render;
    }

    /**
     * Disable Admin Columns Pro inline editing for vendor column on quad_po_candidate.
     *
     * Prevents ACP from rendering the vendor field value as an editable element,
     * which would duplicate the vendor display shown in our Compare Vendors button.
     *
     * @param bool   $editable Whether the column is editable.
     * @param object $column   The Admin Columns column object.
     * @return bool False to disable editing for vendor column on quad_po_candidate, original value otherwise.
     */
    public function disable_acp_vendor_inline_editing(bool $editable, $column): bool {
        if ($this->is_acp_vendor_column($column)) {
            // Check if we're on quad_po_candidate list screen
            $screen = get_current_screen();
            if ($screen && $screen->post_type === 'quad_po_candidate' && $screen->base === 'edit') {
                return false; // Disable inline editing for vendor column
            }
        }

        return $editable;
    }

    /**
     * Handle bulk actions for PO candidates.
     *
     * Phase 18: Process bulk generation of POs and bulk deletion of candidates.
     *
     * @param string $redirect_to Redirect URL.
     * @param string $doaction     The action being taken.
     * @param int[]  $post_ids     Array of post IDs.
     * @return string Modified redirect URL with query args for admin notices.
     */
    public function handle_candidate_bulk_actions(string $redirect_to, string $doaction, array $post_ids): string {
        // Remove existing notice query args to prevent conflicts
        $redirect_to = remove_query_arg(['qpm_po_notice', 'generated_count', 'deleted_count', 'error_count'], $redirect_to);

        if ($doaction === 'qpm_generate_pos') {
            return $this->handle_bulk_generate_pos($post_ids, $redirect_to);
        }

        if ($doaction === 'qpm_delete_candidates') {
            return $this->handle_bulk_delete_candidates($post_ids, $redirect_to);
        }

        return $redirect_to;
    }

    /**
     * Bulk generate purchase orders from selected candidates.
     *
     * Phase 18: Iterates through selected candidates and generates POs using existing workflow.
     *
     * @param int[]  $candidate_ids Array of candidate post IDs.
     * @param string $redirect_to   Redirect URL.
     * @return string Modified redirect URL with success/error counts.
     */
    private function handle_bulk_generate_pos(array $candidate_ids, string $redirect_to): string {
        $generated_count = 0;
        $error_count = 0;

        foreach ($candidate_ids as $candidate_id) {
            // Validate candidate exists and is correct post type
            $post = get_post($candidate_id);
            if (!$post instanceof WP_Post || $post->post_type !== 'quad_po_candidate') {
                $error_count++;
                continue;
            }

            // Generate PO using existing workflow
            $po_id = $this->workflow->generate_from_candidate($candidate_id);

            if ($po_id > 0) {
                $generated_count++;
            } else {
                $error_count++;
            }
        }

        // Add query args for admin notice
        return add_query_arg([
            'qpm_po_notice' => 'bulk_generated',
            'generated_count' => $generated_count,
            'error_count' => $error_count,
        ], $redirect_to);
    }

    /**
     * Bulk delete selected PO candidates.
     *
     * Phase 18: Deletes candidates and returns demand back to Required SKUs.
     *
     * @param int[]  $candidate_ids Array of candidate post IDs.
     * @param string $redirect_to   Redirect URL.
     * @return string Modified redirect URL with deletion count.
     */
    private function handle_bulk_delete_candidates(array $candidate_ids, string $redirect_to): string {
        $deleted_count = 0;

        foreach ($candidate_ids as $candidate_id) {
            // Validate candidate exists and is correct post type
            $post = get_post($candidate_id);
            if (!$post instanceof WP_Post || $post->post_type !== 'quad_po_candidate') {
                continue;
            }

            // Get candidate data before deletion for demand restoration
            $items = get_post_meta($candidate_id, '_qpm_candidate_items', true);
            if (!is_array($items)) {
                $items = [];
            }

            // Delete the candidate post
            $result = wp_delete_post($candidate_id, true);

            if ($result instanceof WP_Post) {
                $deleted_count++;

                // Return demand to Required SKUs
                // Candidates store demand in 'required_quantity' field within items array
                $this->restore_candidate_requirements($items, $candidate_id);
            }
        }

        // Add query args for admin notice
        return add_query_arg([
            'qpm_po_notice' => 'bulk_deleted',
            'deleted_count' => $deleted_count,
        ], $redirect_to);
    }

    /**
     * Return API vendor configuration for reuse in PHP/JS.
     *
     * @return array<int, array<string, mixed>>
     */
    private function get_api_vendor_config(): array {
        return [
            [
                'value' => 'digikey',
                'aliases' => ['digikey', 'digi-key'],
            ],
            [
                'value' => 'mouser',
                'aliases' => ['mouser'],
            ],
            [
                'value' => 'future',
                'aliases' => ['future', 'future electronics'],
            ],
        ];
    }

    /**
     * Match a vendor string against configured aliases.
     */
    private function match_vendor_alias($vendor): string {
        if (!is_string($vendor) || $vendor === '') {
            return '';
        }

        $needle = strtolower(trim($vendor));

        foreach ($this->api_vendors as $definition) {
            if (!isset($definition['value'], $definition['aliases']) || !is_array($definition['aliases'])) {
                continue;
            }

            foreach ($definition['aliases'] as $alias) {
                if (strpos($needle, strtolower((string) $alias)) !== false) {
                    return (string) $definition['value'];
                }
            }
        }

        return '';
    }

    /**
     * Restore candidate demand back to Required SKUs.
     *
     * Phase 18 Fix: When candidates are deleted, their demand must be returned to Required SKUs
     * so the quantities aren't lost. Uses batch method for efficiency - triggers a single rebuild.
     *
     * @param array<int, array<string, mixed>> $items       Candidate items array from _qpm_candidate_items meta.
     * @param int                               $candidate_id Candidate post ID for context.
     * @return void
     */
    private function restore_candidate_requirements(array $items, int $candidate_id): void {
        if (empty($items)) {
            return;
        }

        // Transform candidate items to batch format (candidates use 'required_quantity', batch expects 'quantity')
        $batch_items = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $sku = $item['sku'] ?? '';
            $quantity = (int) ($item['required_quantity'] ?? 0);

            if ($sku !== '' && $quantity > 0) {
                $batch_items[] = [
                    'sku' => $sku,
                    'quantity' => $quantity,
                ];
            }
        }

        if (!empty($batch_items)) {
            $this->manager->add_requirements_batch($batch_items, [
                'reason' => 'candidate_deleted',
                'candidate_id' => $candidate_id,
            ]);
        }
    }

    /**
     * Determine whether a given column identifier maps to the vendor column.
     */
    private function is_vendor_column_identifier($column): bool {
        if (!is_string($column) || $column === '') {
            return false;
        }

        $normalized = strtolower($column);

        $known_identifiers = [
            'vendor',
            'field_candidate_vendor',
            'acf-field_candidate_vendor',
            'acf-field_candidates_vendor',
            '39769af23851ec',
            '4e8c88570d9168', // ACF-generated hash for vendor field
        ];

        if (in_array($normalized, $known_identifiers, true) || $column === '110fbb0a85e354' || $column === '39769af23851ec') {
            return true;
        }

        // Check if column contains field_candidate_vendor anywhere
        if (strpos($normalized, 'field_candidate_vendor') !== false) {
            return true;
        }

        if (preg_match('/candidates?[-_]?vendor/', $normalized)) {
            return true;
        }

        if (function_exists('acf_get_field')) {
            $vendor_field = acf_get_field('field_candidate_vendor');
            if ($vendor_field && isset($vendor_field['key']) && $column === $vendor_field['key']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect if an Admin Columns Pro column instance represents the vendor column.
     *
     * @param object $column Column object provided by ACP filters.
     */
    private function is_acp_vendor_column($column): bool {
        if (!is_object($column)) {
            return false;
        }

        $identifiers = [];

        if (method_exists($column, 'get_name')) {
            $identifiers[] = (string) $column->get_name();
        }

        if (method_exists($column, 'get_field_key')) {
            $identifiers[] = (string) $column->get_field_key();
        }

        if (method_exists($column, 'get_field_name')) {
            $identifiers[] = (string) $column->get_field_name();
        }

        if (isset($column->name)) {
            $identifiers[] = (string) $column->name;
        }

        foreach ($identifiers as $identifier) {
            if ($this->is_vendor_column_identifier($identifier)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replace ACP include_on_po column with an interactive checkbox.
     *
     * @param string $value  The column value.
     * @param int    $id     The post ID.
     * @param object $column The Admin Columns column object.
     * @return string Checkbox HTML for include_on_po column, original value otherwise.
     */
    public function render_include_on_po_checkbox(string $value, int $id, $column): string {
        // Check if this is quad_po_candidate post type
        $post = get_post($id);
        if (!$post || $post->post_type !== 'quad_po_candidate') {
            return $value;
        }

        if (!$this->is_include_on_po_column($column)) {
            return $value;
        }

        // Get current value
        $include_on_po = get_field('include_on_po', $id);
        $checked = !empty($include_on_po) ? 'checked' : '';

        return sprintf(
            '<input type="checkbox" class="qpm-include-on-po-checkbox" data-candidate-id="%d" %s />',
            esc_attr($id),
            $checked
        );
    }

    /**
     * Detect if an Admin Columns Pro column instance represents the include_on_po column.
     *
     * @param object $column Column object provided by ACP filters.
     */
    private function is_include_on_po_column($column): bool {
        if (!is_object($column)) {
            return false;
        }

        $identifiers = [];

        if (method_exists($column, 'get_name')) {
            $identifiers[] = (string) $column->get_name();
        }

        if (method_exists($column, 'get_field_key')) {
            $identifiers[] = (string) $column->get_field_key();
        }

        if (method_exists($column, 'get_field_name')) {
            $identifiers[] = (string) $column->get_field_name();
        }

        if (isset($column->name)) {
            $identifiers[] = (string) $column->name;
        }

        // Also check the meta key for ACF columns
        if (method_exists($column, 'get_meta_key')) {
            $identifiers[] = (string) $column->get_meta_key();
        }

        $target_identifiers = [
            'include_on_po',
            'field_candidates_include_on_po',
            '14294cd89db22d', // ACP-generated hash for include_on_po column
        ];

        foreach ($identifiers as $identifier) {
            if (in_array($identifier, $target_identifiers, true)) {
                return true;
            }
            // Also check if identifier contains the field name
            if (stripos($identifier, 'include_on_po') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * AJAX handler to toggle include_on_po value for a candidate.
     */
    public function handle_toggle_include_on_po(): void {
        check_ajax_referer('qpm_toggle_include_on_po', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'quadica-purchasing')], 403);
        }

        $candidate_id = isset($_POST['candidate_id']) ? (int) $_POST['candidate_id'] : 0;
        $checked = isset($_POST['checked']) && $_POST['checked'] === 'true';

        if ($candidate_id <= 0) {
            wp_send_json_error(['message' => __('Invalid candidate ID.', 'quadica-purchasing')]);
        }

        // Verify post exists and is a candidate
        $post = get_post($candidate_id);
        if (!$post instanceof \WP_Post || $post->post_type !== 'quad_po_candidate') {
            wp_send_json_error(['message' => __('Invalid candidate.', 'quadica-purchasing')]);
        }

        // Update the ACF field
        update_field('include_on_po', $checked ? 1 : 0, $candidate_id);

        wp_send_json_success([
            'candidate_id' => $candidate_id,
            'include_on_po' => $checked,
        ]);
    }

    /**
     * Add live adjustment columns for product thresholds.
     *
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public function add_live_adjustment_columns(array $columns): array {
        $new_columns = [];

        foreach ($columns as $key => $label) {
            $new_columns[$key] = $label;

            // Insert threshold columns after reorder_qty
            if ($key === 'acf-field_candidates_reorder_qty') {
                $new_columns['qpm_stock_alert'] = __('Low Stock Alert', 'quadica-purchasing');
                $new_columns['qpm_preferred_stock'] = __('Preferred Stock', 'quadica-purchasing');
                $new_columns['qpm_order_increment'] = __('Order Increment', 'quadica-purchasing');
            }
        }

        // Fallback if reorder_qty column not found
        if (!isset($new_columns['qpm_stock_alert'])) {
            $new_columns['qpm_stock_alert'] = __('Low Stock Alert', 'quadica-purchasing');
            $new_columns['qpm_preferred_stock'] = __('Preferred Stock', 'quadica-purchasing');
            $new_columns['qpm_order_increment'] = __('Order Increment', 'quadica-purchasing');
        }

        return $new_columns;
    }

    /**
     * Pre-fetch product IDs for all candidates on the current list page.
     * Called once per page load to batch the lookup.
     */
    private function prefetch_product_ids(): void {
        if ($this->product_id_cache !== null) {
            return;
        }

        $this->product_id_cache = [];

        global $wp_query;
        if (!$wp_query || empty($wp_query->posts)) {
            return;
        }

        $skus = [];
        foreach ($wp_query->posts as $post) {
            $sku = get_field('our_sku', $post->ID);
            if (!empty($sku)) {
                $skus[$sku] = true;
            }
        }

        if (empty($skus)) {
            return;
        }

        global $wpdb;
        $sku_list = array_keys($skus);
        $placeholders = implode(',', array_fill(0, count($sku_list), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are dynamically generated
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.meta_value AS sku, p.ID
                FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                WHERE pm.meta_key = '_sku'
                AND pm.meta_value IN ($placeholders)
                AND p.post_type IN ('product', 'product_variation')
                AND p.post_status IN ('publish', 'private')",
                ...$sku_list
            )
        );

        foreach ($results as $row) {
            $this->product_id_cache[$row->sku] = (int) $row->ID;
        }
    }

    /**
     * Get product ID from SKU using cached lookup.
     */
    private function get_product_id_from_sku(string $sku): int {
        $this->prefetch_product_ids();

        return $this->product_id_cache[$sku] ?? 0;
    }

    /**
     * Pre-fetch vendor IDs for all candidates on the current list page.
     * Called once per page load to batch the lookup.
     */
    private function prefetch_vendor_ids(): void {
        if ($this->vendor_id_cache !== null) {
            return;
        }

        $this->vendor_id_cache = [];

        global $wp_query;
        if (!$wp_query || empty($wp_query->posts)) {
            return;
        }

        $vendor_slugs = [];
        foreach ($wp_query->posts as $post) {
            $vendor = get_field('vendor', $post->ID);
            if (!empty($vendor)) {
                $vendor_slugs[sanitize_title($vendor)] = true;
            }
        }

        if (empty($vendor_slugs)) {
            return;
        }

        global $wpdb;
        $slug_list = array_keys($vendor_slugs);
        $placeholders = implode(',', array_fill(0, count($slug_list), '%s'));

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are dynamically generated
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT pm.meta_value AS vendor_slug, pm.post_id
                FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
                WHERE pm.meta_key = 'vendor_slug'
                AND pm.meta_value IN ($placeholders)
                AND p.post_type = 'quad_vendor'
                AND p.post_status = 'publish'",
                ...$slug_list
            )
        );

        foreach ($results as $row) {
            $this->vendor_id_cache[$row->vendor_slug] = (int) $row->post_id;
        }
    }

    /**
     * Get vendor post ID from slug using cached lookup.
     */
    private function get_vendor_id_from_slug(string $vendor_slug): int {
        $this->prefetch_vendor_ids();

        return $this->vendor_id_cache[$vendor_slug] ?? 0;
    }

    /**
     * Pre-fetch SKUs that are already on draft POs.
     */
    private function prefetch_draft_po_skus(): void {
        if ($this->draft_po_skus_cache !== null) {
            return;
        }

        $this->draft_po_skus_cache = [];

        // Limit to 100 most recent draft POs to avoid performance issues
        $draft_pos = get_posts([
            'post_type' => 'quad_purchase_order',
            'post_status' => 'draft',
            'numberposts' => 100,
            'orderby' => 'modified',
            'order' => 'DESC',
            'fields' => 'ids',
        ]);

        foreach ($draft_pos as $po_id) {
            $items = get_post_meta($po_id, '_qpm_po_items', true);
            if (!is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                $item_sku = trim((string) ($item['sku'] ?? ''));
                if ($item_sku !== '') {
                    $this->draft_po_skus_cache[$item_sku] = true;
                }
            }
        }
    }

    /**
     * Check if a SKU is already on a draft PO.
     */
    private function is_sku_on_draft_po(string $sku): bool {
        $this->prefetch_draft_po_skus();

        return isset($this->draft_po_skus_cache[$sku]);
    }

    /**
     * Render live adjustment column value.
     */
    public function render_live_adjustment_column(string $column, int $post_id): void {
        $threshold_columns = ['qpm_stock_alert', 'qpm_preferred_stock', 'qpm_order_increment'];

        if (!in_array($column, $threshold_columns, true)) {
            return;
        }

        // Get SKU and product ID
        $sku = get_field('our_sku', $post_id);
        if (empty($sku)) {
            echo '<span class="qpm-threshold-na">&#8212;</span>';
            return;
        }

        $product_id = $this->get_product_id_from_sku($sku);

        // Check if user has permission
        $can_edit = current_user_can('manage_woocommerce');

        // Check if SKU is on a draft PO (read-only in that case)
        $is_on_draft_po = $this->is_sku_on_draft_po($sku);

        // Map column to meta key
        $meta_key_map = [
            'qpm_stock_alert' => 'stock_alert',
            'qpm_preferred_stock' => 'preferred_stock',
            'qpm_order_increment' => 'order_increment',
        ];

        $tooltip_map = [
            'qpm_stock_alert' => __('When stock falls to this level, the product is flagged for reorder.', 'quadica-purchasing'),
            'qpm_preferred_stock' => __('Target stock level used to calculate recommended reorder quantity.', 'quadica-purchasing'),
            'qpm_order_increment' => __('Reorder quantity will be rounded up to multiples of this value.', 'quadica-purchasing'),
        ];

        $meta_key = $meta_key_map[$column];

        // Product not found
        if ($product_id <= 0) {
            echo '<span class="qpm-threshold-na" title="' . esc_attr__('Product not found', 'quadica-purchasing') . '">&#8212;</span>';
            return;
        }

        // Get current value
        $value = get_post_meta($product_id, $meta_key, true);
        $value = $value !== '' ? (int) $value : '';

        // Determine min value
        $min_value = $column === 'qpm_order_increment' ? 1 : 0;

        // Build the input
        $disabled = !$can_edit || $is_on_draft_po;
        $disabled_reason = '';
        if (!$can_edit) {
            $disabled_reason = __('You do not have permission to edit thresholds.', 'quadica-purchasing');
        } elseif ($is_on_draft_po) {
            $disabled_reason = __('This SKU is on a draft PO. Complete or delete the draft to edit.', 'quadica-purchasing');
        }

        $input_attrs = sprintf(
            'type="number" min="%d" step="1" class="qpm-threshold-input" data-column="%s" data-meta-key="%s" data-product-id="%d" data-candidate-id="%d" data-sku="%s"',
            $min_value,
            esc_attr($column),
            esc_attr($meta_key),
            esc_attr($product_id),
            esc_attr($post_id),
            esc_attr($sku)
        );

        if ($disabled) {
            $input_attrs .= ' disabled';
        }

        $value_attr = $value !== '' ? sprintf(' value="%s"', esc_attr($value)) : '';
        $placeholder = $value === '' ? ' placeholder="&#8212;"' : '';
        $title = !empty($disabled_reason) ? ' title="' . esc_attr($disabled_reason) . '"' : ' title="' . esc_attr($tooltip_map[$column]) . '"';

        printf(
            '<div class="qpm-threshold-cell"><input %s%s%s%s /><span class="qpm-threshold-status"></span></div>',
            $input_attrs,
            $value_attr,
            $placeholder,
            $title
        );
    }

    /**
     * Enqueue assets for live adjustment columns on PO Candidates list.
     */
    public function enqueue_live_adjustment_assets(string $hook_suffix): void {
        $screen = get_current_screen();

        // Only load on PO candidate list screen
        if (!$screen || $screen->post_type !== 'quad_po_candidate' || $hook_suffix !== 'edit.php') {
            return;
        }

        // Enqueue CSS
        wp_enqueue_style(
            'qpm-live-adjustment',
            QPM_PLUGIN_URL . 'assets/css/admin/live-adjustment-columns.css',
            [],
            QPM_VERSION . '-' . time()
        );

        // Enqueue JavaScript
        wp_enqueue_script(
            'qpm-live-adjustment',
            QPM_PLUGIN_URL . 'assets/js/admin/live-adjustment-columns.js',
            ['jquery'],
            QPM_VERSION . '-' . time(),
            true
        );

        // Localize script
        wp_localize_script('qpm-live-adjustment', 'qpmLiveAdjustment', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'saveNonce' => wp_create_nonce('qpm_save_product_threshold'),
            'recalcNonce' => wp_create_nonce('qpm_recalculate_candidate'),
            'debounceDelay' => 5000, // 5 seconds
            'messages' => [
                'saving' => __('Saving...', 'quadica-purchasing'),
                'saved' => __('Saved', 'quadica-purchasing'),
                'error' => __('Error', 'quadica-purchasing'),
                'recalculating' => __('Recalculating...', 'quadica-purchasing'),
                'invalidValue' => __('Invalid value', 'quadica-purchasing'),
            ],
        ]);
    }

    /**
     * AJAX handler to save product threshold meta.
     */
    public function handle_save_product_threshold(): void {
        check_ajax_referer('qpm_save_product_threshold', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'quadica-purchasing')], 403);
        }

        $product_id = isset($_POST['product_id']) ? (int) $_POST['product_id'] : 0;
        $meta_key = isset($_POST['meta_key']) ? sanitize_key($_POST['meta_key']) : '';
        $value = isset($_POST['value']) ? trim($_POST['value']) : '';

        // Validate product ID
        if ($product_id <= 0) {
            wp_send_json_error(['message' => __('Invalid product ID.', 'quadica-purchasing')]);
        }

        // Validate meta key
        $allowed_keys = ['stock_alert', 'preferred_stock', 'order_increment'];
        if (!in_array($meta_key, $allowed_keys, true)) {
            wp_send_json_error(['message' => __('Invalid meta key.', 'quadica-purchasing')]);
        }

        // Validate product exists
        $product = wc_get_product($product_id);
        if (!$product) {
            wp_send_json_error(['message' => __('Product not found.', 'quadica-purchasing')]);
        }

        // Validate and normalize value
        if ($value === '') {
            // Allow empty to clear the value
            $normalized_value = '';
        } else {
            $normalized_value = (int) $value;

            // Enforce minimum values
            if ($meta_key === 'order_increment' && $normalized_value < 1) {
                $normalized_value = 1;
            } elseif ($normalized_value < 0) {
                $normalized_value = 0;
            }
        }

        // Update product meta using WooCommerce method
        if ($normalized_value === '') {
            $product->delete_meta_data($meta_key);
        } else {
            $product->update_meta_data($meta_key, $normalized_value);
        }
        $product->save();

        wp_send_json_success([
            'product_id' => $product_id,
            'meta_key' => $meta_key,
            'value' => $normalized_value,
        ]);
    }

    /**
     * AJAX handler to recalculate a single candidate's reorder quantity.
     */
    public function handle_recalculate_candidate(): void {
        check_ajax_referer('qpm_recalculate_candidate', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('Insufficient permissions.', 'quadica-purchasing')], 403);
        }

        $candidate_id = isset($_POST['candidate_id']) ? (int) $_POST['candidate_id'] : 0;
        $sku = isset($_POST['sku']) ? sanitize_text_field($_POST['sku']) : '';

        // Validate candidate
        if ($candidate_id <= 0) {
            wp_send_json_error(['message' => __('Invalid candidate ID.', 'quadica-purchasing')]);
        }

        $post = get_post($candidate_id);
        if (!$post instanceof WP_Post || $post->post_type !== 'quad_po_candidate') {
            wp_send_json_error(['message' => __('Invalid candidate.', 'quadica-purchasing')]);
        }

        if (empty($sku)) {
            $sku = get_field('our_sku', $candidate_id);
        }

        if (empty($sku)) {
            wp_send_json_error(['message' => __('SKU not found for candidate.', 'quadica-purchasing')]);
        }

        // Get existing candidate items to find required_quantity
        $items = get_post_meta($candidate_id, '_qpm_candidate_items', true);
        $required_quantity = 0;
        if (is_array($items) && !empty($items[0]['required_quantity'])) {
            $required_quantity = (int) $items[0]['required_quantity'];
        }

        // Run reorder assessment
        $assessment_service = new ReorderAssessmentService();
        $assessment = $assessment_service->assess([
            'sku' => $sku,
            'required_quantity' => $required_quantity,
        ]);

        $new_reorder_qty = $assessment->get_recommended_quantity();
        $metrics = $assessment->get_metrics();

        // Update the ACF reorder_qty field
        update_field('reorder_qty', $new_reorder_qty, $candidate_id);

        // Also update the candidate items meta with new assessment
        if (is_array($items) && !empty($items[0])) {
            $items[0]['assessment'] = $assessment->to_array();
            update_post_meta($candidate_id, '_qpm_candidate_items', $items);
        }

        // Calculate new line total if vendor price exists
        $context = $assessment->get_context();
        $vendor_price = $context['vendor_price'] ?? null;
        $new_line_total = null;
        if ($vendor_price !== null && $new_reorder_qty > 0) {
            $new_line_total = round((float) $vendor_price * $new_reorder_qty, 4);
            update_field('line_total', $new_line_total, $candidate_id);
        }

        wp_send_json_success([
            'candidate_id' => $candidate_id,
            'sku' => $sku,
            'reorder_qty' => $new_reorder_qty,
            'line_total' => $new_line_total,
            'metrics' => [
                'stock_alert' => $metrics['ls'] ?? 0,
                'preferred_stock' => $metrics['pl'] ?? 0,
                'order_increment' => $metrics['in'] ?? 1,
                'current_stock' => $metrics['ss'] ?? 0,
            ],
        ]);
    }
}
