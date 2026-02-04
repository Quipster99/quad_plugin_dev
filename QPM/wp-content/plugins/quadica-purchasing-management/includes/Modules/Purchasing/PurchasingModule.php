<?php
/**
 * Purchasing module placeholder.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing;

use QuadicaPurchasingManagement\Core\ModuleBase;
use QuadicaPurchasingManagement\Core\Plugin;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\CatalogSeeder;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderBacklogSyncService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderWorkflow;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuRebuildService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\StockMonitor;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\CandidateRepository;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\ReorderAssessmentService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderPrintService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\ReceivingLogService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\StockAdjustmentService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\BinCountSyncService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderValidationService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderStatusService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\HistoricalLeadTimeService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorSkuMappingService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorSkuValidationService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorHelper;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorAvailabilityService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\OmsPurchaseOrderSync;
use QuadicaPurchasingManagement\Modules\Purchasing\Admin\PurchaseOrderAdmin;
use QuadicaPurchasingManagement\Modules\Purchasing\Admin\VendorSkuMappingAdmin;
use QuadicaPurchasingManagement\Services\CPTService;
use QuadicaPurchasingManagement\Services\LoggingService;
use QuadicaPurchasingManagement\Services\DatabaseService;

class PurchasingModule extends ModuleBase {
    private ?StockMonitor $stock_monitor = null;

    private ?RequiredSkuManager $required_sku_manager = null;

    private ?PurchaseOrderManager $purchase_order_manager = null;

    private ?PurchaseOrderWorkflow $purchase_order_workflow = null;

    private ?PurchaseOrderAdmin $purchase_order_admin = null;

    private ?PurchaseOrderPrintService $purchase_order_print = null;

    private ?ReceivingLogService $receiving_log = null;

    private ?StockAdjustmentService $stock_adjustment = null;

    private ?BinCountSyncService $bin_count_sync = null;

    private ?PurchaseOrderValidationService $po_validation = null;

    private ?PurchaseOrderStatusService $po_status = null;

    private ?HistoricalLeadTimeService $lead_time_service = null;

    private ?VendorSkuMappingService $vendor_sku_mapping = null;

    private ?VendorSkuValidationService $vendor_sku_validation = null;

    private ?PurchaseOrderBacklogSyncService $po_backlog_sync = null;

    private ?CatalogSeeder $catalog_seeder = null;

    private ?VendorSkuMappingAdmin $vendor_sku_admin = null;

    private ?RequiredSkuRebuildService $required_sku_rebuild = null;

    private ?OmsPurchaseOrderSync $oms_sync = null;

    protected function set_properties(): void {
        $this->id = 'purchasing';
        $this->name = __('Purchase Orders', 'quadica-purchasing');
        $this->description = __('Purchase order workflows will be added in later development phases.', 'quadica-purchasing');
    }

    public function init(): void {
        parent::init();
        add_action('acf/init', [$this, 'register_acf_fields']);

        // Dynamic vendor choices for vendor SKU mapping dropdown
        add_filter('acf/load_field/key=field_vendor_sku_vendor', [$this, 'load_vendor_choices']);

        // Auto-generate vendor slug on save and invalidate cache
        add_action('acf/save_post', [$this, 'handle_vendor_save'], 20);
        add_action('trashed_post', [$this, 'handle_vendor_delete']);
        add_action('deleted_post', [$this, 'handle_vendor_delete']);

        // Auto-fill PO number with post ID on publish
        add_action('acf/save_post', [$this, 'handle_po_save'], 20);

        // AJAX endpoints for vendor autocomplete
        add_action('wp_ajax_qpm_search_vendors', [$this, 'ajax_search_vendors']);
        add_action('wp_ajax_qpm_get_vendor_details', [$this, 'ajax_get_vendor_details']);

        // Enqueue admin scripts for PO edit page
        add_action('admin_enqueue_scripts', [$this, 'enqueue_po_admin_scripts']);

        $logging = Plugin::get_instance()->get_service('logging');
        $logger = $logging instanceof LoggingService ? $logging : null;

        $this->required_sku_manager = new RequiredSkuManager(null, $logger);
        $this->required_sku_manager->register_hooks();

        $this->stock_monitor = new StockMonitor($logger, $this->required_sku_manager);
        $this->stock_monitor->register_hooks();

        $vendor_availability = Plugin::get_instance()->get_service('vendor_availability');
        if (!$vendor_availability instanceof VendorAvailabilityService) {
            $vendor_availability = new VendorAvailabilityService([], $logger);
        }

        $candidate_repository = new CandidateRepository();

        // Instantiate VendorSkuMappingService early so it can be injected into ReorderAssessmentService
        $this->vendor_sku_mapping = new VendorSkuMappingService($logger);

        $reorder_assessment = new ReorderAssessmentService($this->vendor_sku_mapping);

        $database_service = Plugin::get_instance()->get_service('database');
        if (!$database_service instanceof DatabaseService) {
            $database_service = new DatabaseService();
        }

        $this->purchase_order_manager = new PurchaseOrderManager(
            $this->required_sku_manager,
            $candidate_repository,
            $logger,
            $reorder_assessment
        );
        $this->purchase_order_manager->register_hooks();

        $this->po_backlog_sync = new PurchaseOrderBacklogSyncService(
            $this->required_sku_manager,
            $logger,
            $reorder_assessment,
            $candidate_repository
        );
        $this->po_backlog_sync->register_hooks();

        $this->catalog_seeder = new CatalogSeeder($this->required_sku_manager, $logger);
        $this->catalog_seeder->register_hooks();

        // Required SKU rebuild service
        $this->required_sku_rebuild = new RequiredSkuRebuildService(
            $this->required_sku_manager,
            $this->stock_monitor,
            $logger
        );
        $this->required_sku_rebuild->register_hooks();

        $this->purchase_order_workflow = new PurchaseOrderWorkflow(
            $this->purchase_order_manager,
            $candidate_repository,
            $database_service,
            $logger
        );

        $this->purchase_order_print = new PurchaseOrderPrintService($this->purchase_order_workflow);
        $this->purchase_order_print->register_hooks();

        $this->receiving_log = new ReceivingLogService($database_service, $logger);
        $this->receiving_log->register_hooks();

        $this->stock_adjustment = new StockAdjustmentService($logger);
        $this->stock_adjustment->register_hooks();

        $this->bin_count_sync = new BinCountSyncService();
        $this->bin_count_sync->register_hooks();

        $this->po_validation = new PurchaseOrderValidationService($logger);
        $this->po_validation->register();

        $this->po_status = new PurchaseOrderStatusService($logger);
        $this->po_status->register_hooks();

        // OMS Purchase Order Sync - syncs QPM POs to legacy oms_po/oms_po_items tables
        $this->oms_sync = new OmsPurchaseOrderSync($logger);
        $this->oms_sync->register_hooks();

        $this->lead_time_service = new HistoricalLeadTimeService($logger);

        // VendorSkuMappingService already instantiated earlier (line ~92) for ReorderAssessmentService

        $this->vendor_sku_validation = new VendorSkuValidationService($logger);
        $this->vendor_sku_validation->register_hooks();

        // Inject SKU mapping service into vendor provider
        $vendor_provider = Plugin::get_instance()->get_service('vendor_provider');
        if ($vendor_provider instanceof \QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorServiceProvider) {
            $vendor_provider->set_sku_mapping_service($this->vendor_sku_mapping);
        }

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command(
                'quadica purchasing po',
                new \QuadicaPurchasingManagement\Modules\Purchasing\CLI\PurchaseOrderCliCommand(
                    $this->purchase_order_manager,
                    $this->purchase_order_workflow
                )
            );

            \WP_CLI::add_command(
                'quadica purchasing required-skus',
                new \QuadicaPurchasingManagement\Modules\Purchasing\CLI\RequiredSkuCliCommand(
                    $this->required_sku_manager,
                    $this->required_sku_rebuild
                )
            );
        }

        // Initialize admin hooks in all contexts
        // Required for ACF Extended column rendering which happens outside is_admin() context
        $this->purchase_order_admin = new PurchaseOrderAdmin(
            $this->purchase_order_manager,
            $this->purchase_order_workflow,
            $this->po_status,
            $this->lead_time_service,
            $vendor_availability,
            $this->required_sku_rebuild
        );
        $this->purchase_order_admin->register_hooks();

        if (is_admin()) {
            $this->vendor_sku_admin = new VendorSkuMappingAdmin($logger);
            $this->vendor_sku_admin->register_hooks();
        }

        $this->register_cache_invalidation_hooks();
    }

    /**
     * Register cache invalidation hooks for menu badges.
     *
     * Invalidates PO candidate count cache when candidates are created or deleted.
     */
    private function register_cache_invalidation_hooks(): void {
        // Invalidate when PO candidates are created or deleted
        add_action('transition_post_status', [$this, 'invalidate_po_candidate_cache_on_transition'], 10, 3);

        // Invalidate when candidate is converted to PO (deleted)
        add_action('delete_post', [$this, 'invalidate_po_candidate_cache_on_delete'], 10, 2);
    }

    /**
     * Invalidate PO candidate badge cache on post status transition.
     *
     * NOTE: No is_admin() guard - allows cache invalidation from WP-CLI
     * and automation contexts for consistency.
     *
     * @param string $new_status New post status
     * @param string $old_status Old post status
     * @param \WP_Post $post Post object
     */
    public function invalidate_po_candidate_cache_on_transition(string $new_status, string $old_status, \WP_Post $post): void {
        // Only invalidate for PO candidates
        if ($post->post_type !== 'quad_po_candidate') {
            return;
        }

        // Only invalidate if status changed to or from publish
        if ($new_status !== $old_status && ($new_status === 'publish' || $old_status === 'publish')) {
            $this->invalidate_po_candidate_cache();
        }
    }

    /**
     * Invalidate PO candidate badge cache on post deletion.
     *
     * NOTE: No is_admin() guard - allows cache invalidation from WP-CLI
     * and automation contexts for consistency.
     *
     * @param int $post_id Post ID being deleted
     * @param \WP_Post $post Post object
     */
    public function invalidate_po_candidate_cache_on_delete(int $post_id, \WP_Post $post): void {
        // Only invalidate for PO candidates
        if ($post->post_type !== 'quad_po_candidate') {
            return;
        }

        $this->invalidate_po_candidate_cache();
    }

    /**
     * Invalidate PO candidate badge cache.
     */
    private function invalidate_po_candidate_cache(): void {
        $admin_manager = $this->get_admin_manager();
        if (!$admin_manager) {
            return;
        }

        $badge_service = $admin_manager->get_menu_badge_service();
        if ($badge_service) {
            $badge_service->invalidate_po_candidate_cache();
        }
    }

    /**
     * Get AdminManager instance.
     *
     * @return \QuadicaPurchasingManagement\Admin\AdminManager|null
     */
    private function get_admin_manager() {
        global $qpm_admin_manager;
        return $qpm_admin_manager ?? null;
    }

    /**
     * Get VendorSkuMappingService instance.
     *
     * @return VendorSkuMappingService|null
     */
    public function get_vendor_sku_mapping_service(): ?VendorSkuMappingService {
        return $this->vendor_sku_mapping;
    }

    public function register_post_types(): void {
        $service = new CPTService();

        $service->register_post_type('quad_required_sku', [
            'labels' => $this->make_labels(__('Required SKU', 'quadica-purchasing'), __('Required SKUs', 'quadica-purchasing')),
            'description' => __('SKUs required for upcoming production runs.', 'quadica-purchasing'),
            'supports' => ['title', 'custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);

        $service->register_post_type('quad_purchase_order', [
            'labels' => $this->make_labels(__('Purchase Order', 'quadica-purchasing'), __('Purchase Orders', 'quadica-purchasing')),
            'description' => __('Formal purchase orders generated from candidate lists.', 'quadica-purchasing'),
            'supports' => ['custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);

        $service->register_post_type('quad_po_candidate', [
            'labels' => $this->make_labels(__('PO Candidate', 'quadica-purchasing'), __('PO Candidates', 'quadica-purchasing')),
            'description' => __('Candidate groupings awaiting purchase order approval.', 'quadica-purchasing'),
            'supports' => ['custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);

        $service->register_post_type('quad_po_generation', [
            'labels' => $this->make_labels(__('PO Generation', 'quadica-purchasing'), __('PO Generations', 'quadica-purchasing')),
            'description' => __('Internal staging lists used to produce purchase orders.', 'quadica-purchasing'),
            'supports' => ['title', 'custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);

        $service->register_post_type('quad_vendor', [
            'labels' => $this->make_labels(__('Vendor', 'quadica-purchasing'), __('Vendor Directory', 'quadica-purchasing')),
            'description' => __('Vendor master records for procurement operations.', 'quadica-purchasing'),
            'supports' => ['title', 'custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);

        $service->register_post_type('quad_vendor_sku', [
            'labels' => $this->make_labels(__('Vendor SKU Mapping', 'quadica-purchasing'), __('Vendor SKU Mappings', 'quadica-purchasing')),
            'description' => __('Maps internal SKUs to vendor-specific part numbers.', 'quadica-purchasing'),
            'supports' => ['title', 'custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);
    }

    public function register_acf_fields(): void {
        if (!function_exists('acf_add_local_field_group')) {
            return;
        }

        $this->register_vendor_fields();
        $this->register_vendor_sku_fields();
        $this->register_required_sku_fields();
        $this->register_po_candidate_fields();
        $this->register_po_generation_fields();
        $this->register_purchase_order_fields();
    }

    private function register_vendor_fields(): void {
        if (acf_get_field_group('group_vendor_list')) {
            return;
        }

        acf_add_local_field_group([
            'key' => 'group_vendor_list',
            'title' => 'Vendor Details',
            'fields' => [
                // Basic Vendor Information
                [
                    'key' => 'field_vendor_name',
                    'label' => 'Vendor Name',
                    'name' => 'vendor_name',
                    'type' => 'text',
                    'required' => 1,
                    'wrapper' => ['width' => '50'],
                ],
                [
                    'key' => 'field_vendor_slug',
                    'label' => 'Vendor Slug',
                    'name' => 'vendor_slug',
                    'type' => 'text',
                    'required' => 0,
                    'instructions' => 'Unique identifier for this vendor (e.g., digikey, mouser). Auto-generated from name if blank.',
                    'wrapper' => ['width' => '50'],
                ],
                [
                    'key' => 'field_vendor_address',
                    'label' => 'Address',
                    'name' => 'address',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_vendor_city',
                    'label' => 'City',
                    'name' => 'city',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_vendor_state',
                    'label' => 'State/Province',
                    'name' => 'state',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_vendor_postal_code',
                    'label' => 'Postal Code',
                    'name' => 'postal_code',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_vendor_country',
                    'label' => 'Country',
                    'name' => 'country',
                    'type' => 'text',
                    'default_value' => 'United States',
                ],

                // Contact Information
                [
                    'key' => 'field_po_contact_name',
                    'label' => 'PO Contact Name',
                    'name' => 'po_contact_name',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_email',
                    'label' => 'PO Email',
                    'name' => 'po_email',
                    'type' => 'email',
                ],
                [
                    'key' => 'field_account_rep_name',
                    'label' => 'Account Rep Name',
                    'name' => 'account_rep_name',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_account_rep_email',
                    'label' => 'Account Rep Email',
                    'name' => 'account_rep_email',
                    'type' => 'email',
                ],

                // Business Terms and Operations
                [
                    'key' => 'field_default_shipping_method',
                    'label' => 'Default Shipping Method',
                    'name' => 'default_shipping_method',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_vendor_terms',
                    'label' => 'Payment Terms',
                    'name' => 'terms',
                    'type' => 'select',
                    'choices' => [
                        'Net 10' => 'Net 10',
                        'Net 15' => 'Net 15',
                        'Net 30' => 'Net 30',
                        'Net 45' => 'Net 45',
                        'Net 60' => 'Net 60',
                        'Prepaid' => 'Prepaid',
                        'Other' => 'Other',
                    ],
                    'default_value' => 'Net 30',
                    'allow_null' => 0,
                ],

                // API and Technical Features
                [
                    'key' => 'field_has_api',
                    'label' => 'Has API Integration',
                    'name' => 'has_api',
                    'type' => 'true_false',
                    'ui' => 1,
                    'default_value' => 0,
                ],
                [
                    'key' => 'field_typical_ship_time',
                    'label' => 'Typical Ship Time (Days)',
                    'name' => 'typical_ship_time',
                    'type' => 'number',
                    'min' => 0,
                    'max' => 365,
                    'step' => 1,
                ],
            ],
            'location' => [
                [
                    [
                        'param' => 'post_type',
                        'operator' => '==',
                        'value' => 'quad_vendor',
                    ],
                ],
            ],
            'menu_order' => 0,
            'position' => 'normal',
            'style' => 'default',
            'label_placement' => 'top',
            'instruction_placement' => 'label',
        ]);
    }

    private function register_vendor_sku_fields(): void {
        if (acf_get_field_group('group_vendor_sku_mapping')) {
            return;
        }

        acf_add_local_field_group([
            'key' => 'group_vendor_sku_mapping',
            'title' => 'Vendor SKU Mapping',
            'fields' => [
                [
                    'key' => 'field_vendor_sku_our_sku',
                    'label' => 'Our SKU',
                    'name' => 'our_sku',
                    'type' => 'text',
                    'required' => 1,
                    'instructions' => 'Internal SKU/part number used in our system',
                ],
                [
                    'key' => 'field_vendor_sku_vendor',
                    'label' => 'Vendor',
                    'name' => 'vendor',
                    'type' => 'select',
                    'required' => 1,
                    'choices' => [
                        'digikey' => 'Digikey',
                        'mouser' => 'Mouser',
                        'future' => 'Future Electronics',
                    ],
                    'instructions' => 'Select the vendor for this mapping',
                ],
                [
                    'key' => 'field_vendor_sku_vendor_sku',
                    'label' => 'Vendor SKU',
                    'name' => 'vendor_sku',
                    'type' => 'text',
                    'required' => 1,
                    'instructions' => 'Vendor-specific part number for this component',
                ],
            ],
            'location' => [
                [
                    [
                        'param' => 'post_type',
                        'operator' => '==',
                        'value' => 'quad_vendor_sku',
                    ],
                ],
            ],
            'menu_order' => 0,
            'position' => 'normal',
            'style' => 'default',
            'label_placement' => 'top',
            'instruction_placement' => 'label',
        ]);
    }

    private function register_required_sku_fields(): void {
        if (acf_get_field_group('group_required_skus')) {
            return;
        }

        acf_add_local_field_group([
            'key' => 'group_required_skus',
            'title' => 'Required SKU',
            'fields' => [
                [
                    'key' => 'field_required_sku',
                    'label' => 'SKU',
                    'name' => 'sku',
                    'type' => 'text',
                    'required' => 1,
                ],
                [
                    'key' => 'field_required_quantity',
                    'label' => 'Quantity',
                    'name' => 'quantity',
                    'type' => 'text',
                    'required' => 1,
                ],
                [
                    'key' => 'field_required_po_candidate_id',
                    'label' => 'PO Candidate',
                    'name' => 'po_candidate_id',
                    'type' => 'number',
                    'required' => 0,
                ],
            ],
            'location' => [
                [
                    [
                        'param' => 'post_type',
                        'operator' => '==',
                        'value' => 'quad_required_sku',
                    ],
                ],
            ],
            'menu_order' => 0,
            'position' => 'normal',
            'style' => 'default',
            'label_placement' => 'top',
            'instruction_placement' => 'label',
        ]);
    }

    private function register_po_candidate_fields(): void {
        if (acf_get_field_group('group_candidate_components')) {
            return;
        }

        acf_add_local_field_group([
            'key' => 'group_candidate_components',
            'title' => 'Candidate Details',
            'fields' => [
                [
                    'key' => 'field_candidates_our_sku',
                    'label' => 'Our SKU',
                    'name' => 'our_sku',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_candidates_vendor_sku',
                    'label' => 'Vendor SKU',
                    'name' => 'vendor_sku',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_candidate_product_description',
                    'label' => 'Product Description',
                    'name' => 'product_description',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_candidates_wc_stock_status',
                    'label' => 'WC Stock Status',
                    'name' => 'wc_stock_status',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_candidates_required_qty',
                    'label' => 'Required Qty',
                    'name' => 'required_qty',
                    'type' => 'number',
                ],
                [
                    'key' => 'field_candidates_reorder_qty',
                    'label' => 'Reorder Qty',
                    'name' => 'reorder_qty',
                    'type' => 'number',
                ],
                [
                    'key' => 'field_candidates_currently_on_order',
                    'label' => 'Currently On Order',
                    'name' => 'currently_on_order',
                    'type' => 'number',
                ],
                [
                    'key' => 'field_candidates_last_po_qty',
                    'label' => 'Last PO Qty',
                    'name' => 'last_po_qty',
                    'type' => 'number',
                ],
                [
                    'key' => 'field_candidates_last_po_date',
                    'label' => 'Last PO Date',
                    'name' => 'last_po_date',
                    'type' => 'date_picker',
                    'display_format' => 'd/m/Y',
                    'return_format' => 'd/m/Y',
                    'first_day' => 1,
                ],
                [
                    'key' => 'field_candidate_vendor',
                    'label' => 'Vendor',
                    'name' => 'vendor',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_candidates_custom_vendor',
                    'label' => 'Custom Vendor',
                    'name' => 'custom_vendor',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_candidates_lead_time_days',
                    'label' => 'Lead Time (Days)',
                    'name' => 'lead_time_days',
                    'type' => 'number',
                ],
                [
                    'key' => 'field_candidate_vendor_price',
                    'label' => 'Vendor Price',
                    'name' => 'vendor_price',
                    'type' => 'number',
                    'prepend' => '$',
                    'step' => '0.0001',
                ],
                [
                    'key' => 'field_candidates_vendor_stock',
                    'label' => 'Vendor Stock',
                    'name' => 'vendor_stock',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_candidate_line_total',
                    'label' => 'Line Total',
                    'name' => 'line_total',
                    'type' => 'number',
                    'prepend' => '$',
                    'step' => '0.0001',
                ],
                [
                    'key' => 'field_candidates_comments',
                    'label' => 'Comments',
                    'name' => 'comments',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_candidates_include_on_po',
                    'label' => 'Include On PO',
                    'name' => 'include_on_po',
                    'type' => 'true_false',
                    'default_value' => 0,
                    'ui' => 1,
                ],
            ],
            'location' => [
                [
                    [
                        'param' => 'post_type',
                        'operator' => '==',
                        'value' => 'quad_po_candidate',
                    ],
                ],
            ],
            'menu_order' => 0,
            'position' => 'normal',
            'style' => 'default',
            'label_placement' => 'top',
            'instruction_placement' => 'label',
        ]);
    }

    private function register_po_generation_fields(): void {
        if (acf_get_field_group('group_purchase_order_generate')) {
            return;
        }

        acf_add_local_field_group([
            'key' => 'group_purchase_order_generate',
            'title' => 'Purchase Order Generate',
            'fields' => [
                [
                    'key' => 'field_po_generation_vendor',
                    'label' => 'Vendor',
                    'name' => 'vendor',
                    'type' => 'text',
                    'required' => 0,
                ],
                [
                    'key' => 'field_generate_notes_to_the_vendor',
                    'label' => 'Notes To The Vendor',
                    'name' => 'notes_to_the_vendor',
                    'type' => 'text',
                    'required' => 0,
                ],
                [
                    'key' => 'field_generate_internal_notes',
                    'label' => 'Internal Notes',
                    'name' => 'internal_notes',
                    'type' => 'text',
                    'required' => 0,
                ],
                [
                    'key' => 'field_generate_vendor_address',
                    'label' => 'Vendor Address',
                    'name' => 'vendor_address',
                    'type' => 'text',
                    'required' => 0,
                ],
                [
                    'key' => 'field_generate_contact_name',
                    'label' => 'Contact Name',
                    'name' => 'contact_name',
                    'type' => 'text',
                    'required' => 0,
                ],
                [
                    'key' => 'field_generate_vendor_email',
                    'label' => 'Vendor Email',
                    'name' => 'vendor_email',
                    'type' => 'text',
                    'required' => 0,
                ],
                [
                    'key' => 'field_generate_ship_via',
                    'label' => 'Ship Via',
                    'name' => 'ship_via',
                    'type' => 'text',
                    'required' => 0,
                ],
                [
                    'key' => 'field_generate_terms',
                    'label' => 'Terms',
                    'name' => 'terms',
                    'type' => 'select',
                    'required' => 0,
                    'choices' => [
                        'net30' => 'Net 30',
                        'net60' => 'Net 60',
                        'prepaid' => 'Prepaid',
                        'none' => '',
                    ],
                    'return_format' => 'label',
                ],
            ],
            'location' => [
                [
                    [
                        'param' => 'post_type',
                        'operator' => '==',
                        'value' => 'quad_po_generation',
                    ],
                ],
            ],
            'menu_order' => 0,
            'position' => 'normal',
            'style' => 'default',
            'label_placement' => 'top',
            'instruction_placement' => 'label',
        ]);
    }

    private function register_purchase_order_fields(): void {
        if (acf_get_field_group('group_po_details')) {
            return;
        }

        acf_add_local_field_group([
            'key' => 'group_po_details',
            'title' => 'PO Details',
            'fields' => [
                // Purchase Order Header
                [
                    'key' => 'field_po_details_po',
                    'label' => 'PO',
                    'name' => 'po',
                    'type' => 'number',
                    'required' => 0,
                ],
                [
                    'key' => 'field_po_details_po_date',
                    'label' => 'PO Date',
                    'name' => 'po_date',
                    'type' => 'date_picker',
                    'display_format' => 'Ymd',
                    'return_format' => 'Ymd',
                    'first_day' => 1,
                ],
                [
                    'key' => 'field_po_status',
                    'label' => 'Receiving Status',
                    'name' => 'receiving_status',
                    'type' => 'message',
                    'message' => '', // Populated dynamically via prepare_field filter
                    'new_lines' => '',
                    'esc_html' => 0,
                ],
                [
                    'key' => 'field_po_details_vendor',
                    'label' => 'Vendor',
                    'name' => 'vendor',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_details_vendor_address',
                    'label' => 'Vendor Address',
                    'name' => 'vendor_address',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_details_vendor_city',
                    'label' => 'City',
                    'name' => 'vendor_city',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_details_vendor_state',
                    'label' => 'State/Province',
                    'name' => 'vendor_state',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_details_vendor_postal_code',
                    'label' => 'Postal Code',
                    'name' => 'vendor_postal_code',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_details_vendor_country',
                    'label' => 'Country',
                    'name' => 'vendor_country',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_details_contact_name',
                    'label' => 'Contact Name',
                    'name' => 'contact_name',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_details_vendor_email',
                    'label' => 'Vendor Email',
                    'name' => 'vendor_email',
                    'type' => 'text',
                ],

                // SKUs Repeater Field
                [
                    'key' => 'field_po_details_skus',
                    'label' => 'SKUs',
                    'name' => 'skus',
                    'type' => 'repeater',
                    'layout' => 'table',
                    'button_label' => 'Add SKU',
                    'sub_fields' => [
                        [
                            'key' => 'field_po_details_sku',
                            'label' => 'SKU',
                            'name' => 'sku',
                            'type' => 'text',
                            'required' => 1,
                        ],
                        [
                            'key' => 'field_po_details_product_description',
                            'label' => 'Product Description',
                            'name' => 'product_description',
                            'type' => 'text',
                        ],
                        [
                            'key' => 'field_po_details_order_qty',
                            'label' => 'Order Qty',
                            'name' => 'order_qty',
                            'type' => 'number',
                            'min' => 0,
                        ],
                        [
                            'key' => 'field_po_details_qty_received',
                            'label' => 'Qty Received',
                            'name' => 'qty_received',
                            'type' => 'number',
                            'min' => 0,
                            'default_value' => 0,
                        ],
                        [
                            'key' => 'field_po_details_outstanding_balance',
                            'label' => 'Outstanding Balance',
                            'name' => 'outstanding_balance',
                            'type' => 'number',
                            'min' => 0,
                        ],
                        [
                            'key' => 'field_po_details_projected_receive_date',
                            'label' => 'Projected Receive Date',
                            'name' => 'projected_receive_date',
                            'type' => 'date_picker',
                            'display_format' => 'Ymd',
                            'return_format' => 'Ymd',
                            'first_day' => 1,
                        ],
                        [
                            'key' => 'field_po_details_vendor_price',
                            'label' => 'Vendor Price',
                            'name' => 'vendor_price',
                            'type' => 'number',
                            'min' => 0,
                            'step' => '0.0001',
                            'prepend' => '$',
                        ],
                        [
                            'key' => 'field_po_details_notes',
                            'label' => 'Notes',
                            'name' => 'notes',
                            'type' => 'text',
                        ],
                        [
                            'key' => 'field_po_details_warehouse_bin',
                            'label' => 'Warehouse Bin',
                            'name' => 'warehouse_bin',
                            'type' => 'text',
                        ],
                        [
                            'key' => 'field_po_details_line_total',
                            'label' => 'Line Total',
                            'name' => 'line_total',
                            'type' => 'number',
                            'min' => 0,
                            'step' => '0.0001',
                            'prepend' => '$',
                        ],
                    ],
                ],

                // Purchase Order Footer
                [
                    'key' => 'field_po_details_ship_via',
                    'label' => 'Ship Via',
                    'name' => 'ship_via',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_po_details_terms',
                    'label' => 'Terms',
                    'name' => 'terms',
                    'type' => 'text',
                    'placeholder' => 'e.g. Net 30',
                ],
                [
                    'key' => 'field_po_details_note_to_vendor',
                    'label' => 'Note To Vendor',
                    'name' => 'note_to_vendor',
                    'type' => 'textarea',
                    'rows' => 3,
                ],
                [
                    'key' => 'field_po_details_internal_notes',
                    'label' => 'Internal Notes',
                    'name' => 'internal_notes',
                    'type' => 'textarea',
                    'rows' => 3,
                ],
            ],
            'location' => [
                [
                    [
                        'param' => 'post_type',
                        'operator' => '==',
                        'value' => 'quad_purchase_order',
                    ],
                ],
            ],
            'menu_order' => 0,
            'position' => 'normal',
            'style' => 'default',
            'label_placement' => 'top',
            'instruction_placement' => 'label',
        ]);
    }

    /**
     * Load dynamic vendor choices for the vendor SKU mapping dropdown.
     *
     * @param array $field ACF field configuration.
     *
     * @return array Modified field with dynamic choices.
     */
    public function load_vendor_choices(array $field): array {
        $field['choices'] = VendorHelper::get_vendor_choices();

        return $field;
    }

    /**
     * Handle vendor save to auto-generate slug and invalidate cache.
     *
     * @param int|string $post_id Post ID being saved.
     */
    public function handle_vendor_save($post_id): void {
        // Skip if not a vendor post
        if (get_post_type($post_id) !== 'quad_vendor') {
            return;
        }

        // Skip autosave and revisions
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        // Auto-generate slug if empty
        if (function_exists('get_field') && function_exists('update_field')) {
            $slug = (string) get_field('vendor_slug', $post_id);
            $name = (string) get_field('vendor_name', $post_id);

            if ($slug === '' && $name !== '') {
                $generated_slug = VendorHelper::generate_slug_from_name($name);

                // Ensure uniqueness by appending number if needed
                $base_slug = $generated_slug;
                $counter = 1;
                while (VendorHelper::slug_exists($generated_slug, (int) $post_id)) {
                    $generated_slug = $base_slug . '-' . $counter;
                    $counter++;
                }

                update_field('vendor_slug', $generated_slug, $post_id);
            }
        }

        // Invalidate vendor choices cache
        VendorHelper::invalidate_cache();
    }

    /**
     * Handle vendor deletion to invalidate cache.
     *
     * @param int $post_id Post ID being deleted.
     */
    public function handle_vendor_delete(int $post_id): void {
        if (get_post_type($post_id) !== 'quad_vendor') {
            return;
        }

        VendorHelper::invalidate_cache();
    }

    /**
     * Handle PO save to auto-fill PO number with post ID.
     *
     * @param int|string $post_id Post ID being saved.
     */
    public function handle_po_save($post_id): void {
        // Skip if not a purchase order
        if (get_post_type($post_id) !== 'quad_purchase_order') {
            return;
        }

        // Skip autosave and revisions
        if (wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)) {
            return;
        }

        // Check if PO number is already set
        $existing_po = null;
        if (function_exists('get_field')) {
            $existing_po = get_field('po', $post_id);
        }

        // Auto-fill PO number with post ID if not set
        if (empty($existing_po) && function_exists('update_field')) {
            update_field('po', (int) $post_id, $post_id);
        }
    }

    /**
     * AJAX handler for vendor search autocomplete.
     */
    public function ajax_search_vendors(): void {
        check_ajax_referer('qpm_vendor_search', 'nonce');

        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Unauthorized', 403);
        }

        $search_term = isset($_GET['term']) ? sanitize_text_field(wp_unslash($_GET['term'])) : '';

        if (strlen($search_term) < 2) {
            wp_send_json_success([]);
        }

        $vendors = VendorHelper::search_vendors($search_term, 10);

        // Format for jQuery UI autocomplete
        $results = array_map(function ($vendor) {
            return [
                'label'   => $vendor['name'],
                'value'   => $vendor['name'],
                'post_id' => $vendor['post_id'],
            ];
        }, $vendors);

        wp_send_json_success($results);
    }

    /**
     * AJAX handler for getting vendor details.
     */
    public function ajax_get_vendor_details(): void {
        check_ajax_referer('qpm_vendor_search', 'nonce');

        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Unauthorized', 403);
        }

        $vendor_name = isset($_GET['vendor_name']) ? sanitize_text_field(wp_unslash($_GET['vendor_name'])) : '';

        if ($vendor_name === '') {
            wp_send_json_error('Vendor name required');
        }

        $details = VendorHelper::get_vendor_details_by_name($vendor_name);

        if ($details === null) {
            wp_send_json_error('Vendor not found');
        }

        wp_send_json_success($details);
    }

    /**
     * Enqueue admin scripts for PO edit page.
     *
     * @param string $hook Current admin page hook.
     */
    public function enqueue_po_admin_scripts(string $hook): void {
        // Only load on post edit screen
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        // Only load for purchase order post type
        $screen = get_current_screen();
        if (!$screen || $screen->post_type !== 'quad_purchase_order') {
            return;
        }

        // jQuery UI autocomplete is included with WordPress
        wp_enqueue_script('jquery-ui-autocomplete');

        // Inline script for vendor autocomplete
        $script = $this->get_vendor_autocomplete_script();

        wp_add_inline_script('jquery-ui-autocomplete', $script, 'after');

        // Add some basic styling for autocomplete
        wp_add_inline_style('wp-admin', '
            .ui-autocomplete {
                max-height: 200px;
                overflow-y: auto;
                overflow-x: hidden;
                z-index: 999999 !important;
            }
            .ui-autocomplete .ui-menu-item {
                padding: 8px 12px;
            }
            .ui-autocomplete .ui-menu-item:hover,
            .ui-autocomplete .ui-state-active {
                background: #0073aa;
                color: #fff;
            }
        ');
    }

    /**
     * Get the inline JavaScript for vendor autocomplete.
     *
     * @return string JavaScript code.
     */
    private function get_vendor_autocomplete_script(): string {
        $nonce = wp_create_nonce('qpm_vendor_search');
        $ajax_url = admin_url('admin-ajax.php');

        return <<<JS
(function($) {
    'use strict';

    function initVendorAutocomplete() {
        // Find the vendor field using the ID shown in the DOM
        var vendorInput = $('#acf-field_po_details_vendor');

        if (!vendorInput.length) {
            // Fallback to name selector
            vendorInput = $('input[name="acf[field_po_details_vendor]"]');
        }

        if (!vendorInput.length) {
            return;
        }

        // Skip if already initialized
        if (vendorInput.data('ui-autocomplete')) {
            return;
        }

        vendorInput.autocomplete({
            source: function(request, response) {
                $.ajax({
                    url: '{$ajax_url}',
                    dataType: 'json',
                    data: {
                        action: 'qpm_search_vendors',
                        nonce: '{$nonce}',
                        term: request.term
                    },
                    success: function(data) {
                        if (data.success && data.data) {
                            response(data.data);
                        } else {
                            response([]);
                        }
                    },
                    error: function() {
                        response([]);
                    }
                });
            },
            minLength: 2,
            select: function(event, ui) {
                // Fetch and populate vendor details
                $.ajax({
                    url: '{$ajax_url}',
                    dataType: 'json',
                    data: {
                        action: 'qpm_get_vendor_details',
                        nonce: '{$nonce}',
                        vendor_name: ui.item.value
                    },
                    success: function(data) {
                        if (data.success && data.data) {
                            var details = data.data;

                            // Fill vendor address (street)
                            var addressField = $('input[name="acf[field_po_details_vendor_address]"]');
                            if (addressField.length && details.address) {
                                addressField.val(details.address);
                            }

                            // Fill city
                            var cityField = $('input[name="acf[field_po_details_vendor_city]"]');
                            if (cityField.length && details.city) {
                                cityField.val(details.city);
                            }

                            // Fill state/province
                            var stateField = $('input[name="acf[field_po_details_vendor_state]"]');
                            if (stateField.length && details.state) {
                                stateField.val(details.state);
                            }

                            // Fill postal code
                            var postalField = $('input[name="acf[field_po_details_vendor_postal_code]"]');
                            if (postalField.length && details.postal_code) {
                                postalField.val(details.postal_code);
                            }

                            // Fill country
                            var countryField = $('input[name="acf[field_po_details_vendor_country]"]');
                            if (countryField.length && details.country) {
                                countryField.val(details.country);
                            }

                            // Fill contact name
                            var contactField = $('input[name="acf[field_po_details_contact_name]"]');
                            if (contactField.length && details.po_contact_name) {
                                contactField.val(details.po_contact_name);
                            }

                            // Fill vendor email
                            var emailField = $('input[name="acf[field_po_details_vendor_email]"]');
                            if (emailField.length && details.po_email) {
                                emailField.val(details.po_email);
                            }

                            // Fill ship via from default shipping method
                            var shipViaField = $('input[name="acf[field_po_details_ship_via]"]');
                            if (shipViaField.length && details.default_shipping_method) {
                                shipViaField.val(details.default_shipping_method);
                            }

                            // Fill terms if vendor has default terms (text field)
                            if (details.terms) {
                                var termsField = $('input[name="acf[field_po_details_terms]"]');
                                if (termsField.length) {
                                    termsField.val(details.terms);
                                }
                            }
                        }
                    }
                });
            }
        });
    }

    // Initialize on document ready
    $(document).ready(function() {
        initVendorAutocomplete();
    });

    // Also initialize when ACF is ready (for dynamically loaded fields)
    if (typeof acf !== 'undefined') {
        acf.addAction('ready', function() {
            initVendorAutocomplete();
        });
    }
})(jQuery);
JS;
    }
}
