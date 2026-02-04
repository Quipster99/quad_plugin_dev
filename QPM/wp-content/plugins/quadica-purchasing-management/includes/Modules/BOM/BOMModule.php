<?php
/**
 * BOM module placeholder.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM;

use QuadicaPurchasingManagement\Core\ModuleBase;
use QuadicaPurchasingManagement\Core\Plugin;
use QuadicaPurchasingManagement\Modules\BOM\Admin\AdminUI;
use QuadicaPurchasingManagement\Modules\BOM\Admin\DiffTracker;
use QuadicaPurchasingManagement\Modules\BOM\Automation\OrderAutomation;
use QuadicaPurchasingManagement\Modules\BOM\CLI\BOMCompletionCliCommand;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMCompletionHelper;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMDeletionService;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerator;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMService;
use QuadicaPurchasingManagement\Modules\BOM\Services\EmailNotificationService;
use QuadicaPurchasingManagement\Modules\BOM\Services\SlackNotificationService;
use QuadicaPurchasingManagement\Modules\BOM\Services\TemplatePromotionService;
use QuadicaPurchasingManagement\Modules\BOM\Strategies\PlaceholderStrategy;
use QuadicaPurchasingManagement\Modules\BOM\Strategies\TemplateCopyStrategy;
use QuadicaPurchasingManagement\Services\CPTService;
use QuadicaPurchasingManagement\Services\LoggingService;

class BOMModule extends ModuleBase {
    private ?BOMGenerator $generator = null;

    private ?BOMRepository $repository = null;

    private ?OrderAutomation $automation = null;

    private ?AdminUI $admin_ui = null;

    private ?BOMService $service = null;

    private ?EmailNotificationService $email_service = null;

    private ?SlackNotificationService $slack_service = null;

    private ?TemplatePromotionService $template_promotion_service = null;

    private ?BOMDeletionService $deletion_service = null;

    private ?BOMCompletionHelper $completion_helper = null;

    protected function set_properties(): void {
        $this->id = 'bom';
        $this->name = __('BOM Manager', 'quadica-purchasing');
        $this->description = __('Bill of Materials management will live here in future phases.', 'quadica-purchasing');
    }

    public function init(): void {
        parent::init();
        add_action('acf/init', [$this, 'register_acf_fields']);

        $this->bootstrap_automation();
        $this->bootstrap_admin_ui();
        $this->bootstrap_notifications();
        $this->bootstrap_template_promotion();
        $this->bootstrap_deletion_listener();
        $this->register_cache_invalidation_hooks();
        $this->register_completion_sync_hook();
        $this->register_cli_commands();
    }

    /**
     * Register cache invalidation hooks for menu badges.
     *
     * Invalidates incomplete BOM count cache when BOMs are created, removed, or updated.
     */
    private function register_cache_invalidation_hooks(): void {
        // Invalidate when BOMs are created or removed
        add_action('quadica_boms_created', [$this, 'invalidate_bom_badge_cache'], 10, 2);
        add_action('quadica_boms_removed', [$this, 'invalidate_bom_badge_cache'], 10, 2);

        // Invalidate when BOM is updated (is_incomplete status might change)
        add_action('acf/save_post', [$this, 'invalidate_bom_badge_on_save'], 20);
    }

    /**
     * Invalidate incomplete BOM badge cache.
     *
     * NOTE: No is_admin() guard - BOMs can be created via frontend checkout,
     * WP-CLI, or automation hooks. Cache must invalidate in all contexts
     * to ensure badge counts remain accurate.
     *
     * @param array $bom_records BOM records
     * @param mixed $order WC_Order instance (optional)
     */
    public function invalidate_bom_badge_cache(array $bom_records = [], $order = null): void {
        $admin_manager = $this->get_admin_manager();
        if (!$admin_manager) {
            return;
        }

        $badge_service = $admin_manager->get_menu_badge_service();
        if ($badge_service) {
            $badge_service->invalidate_incomplete_bom_cache();
        }
    }

    /**
     * Invalidate BOM badge cache when order BOM is saved.
     *
     * NOTE: No is_admin() guard - allows cache invalidation from WP-CLI
     * and automation contexts for consistency.
     *
     * @param int|string $post_id Post ID from ACF hook (can be string for users/options).
     */
    public function invalidate_bom_badge_on_save($post_id): void {
        // ACF passes non-numeric IDs for users (user_123), options, etc. - bail early.
        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;

        // Only invalidate for order BOMs (not templates)
        if (get_post_type($post_id) !== 'quad_order_bom') {
            return;
        }

        $admin_manager = $this->get_admin_manager();
        if (!$admin_manager) {
            return;
        }

        $badge_service = $admin_manager->get_menu_badge_service();
        if ($badge_service) {
            $badge_service->invalidate_incomplete_bom_cache();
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
     * Register the completion status sync hook.
     *
     * Syncs _qpm_bom_incomplete meta with computed completion status after admin saves.
     * Uses acf/save_post at priority 15 (after ACF saves fields at ~10, before DiffTracker at 20).
     *
     * Note: We use acf/save_post instead of save_post_quad_order_bom because:
     * 1. save_post_{post_type} fires BEFORE save_post (where ACF saves)
     * 2. We need ACF fields to be saved before we can read them
     *
     * The notification handlers (EmailNotificationService, SlackNotificationService) also
     * need updating to use acf/save_post so they run AFTER this sync.
     */
    private function register_completion_sync_hook(): void {
        add_action('acf/save_post', [$this, 'sync_completion_status'], 15);
    }

    /**
     * Static flag to prevent recursive saves when auto-clearing is_incomplete.
     *
     * @var bool
     */
    private static bool $is_auto_clearing = false;

    /**
     * Sync BOM completion status meta after admin saves.
     *
     * Status is determined automatically based on content:
     * - Incomplete = missing components (< 1) OR missing LEDs (< 1)
     * - Complete = has at least 1 component AND at least 1 LED
     *
     * Also handles the "Update Default BOM" toggle:
     * - When Yes, copies Order BOM fields to Default BOM Template
     * - Resets toggle to No after processing
     *
     * Fires on acf/save_post after ACF saves field values (~priority 10).
     *
     * @param int|string $post_id Post ID from ACF hook.
     */
    public function sync_completion_status($post_id): void {
        // Prevent recursive calls when we reset the Update Default BOM toggle
        if (self::$is_auto_clearing) {
            return;
        }

        // ACF passes post_id as string or int, and may include prefixes like 'options'
        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }

        // Only process order BOMs
        if (get_post_type($post_id) !== 'quad_order_bom') {
            return;
        }

        // Ignore autosaves and revisions
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id)) {
            return;
        }

        // Handle "Update Default BOM" toggle BEFORE status sync
        // If toggled Yes, copies fields to Default BOM Template and resets toggle
        $this->handle_update_default_bom($post_id);

        // Sync completion meta using the helper
        // Status is now automatic: incomplete if missing components OR missing LEDs
        $helper = $this->get_completion_helper();
        $helper->sync_completion_meta($post_id);

        // Backfill missing descriptions for components/LEDs from product data
        $helper->backfill_descriptions($post_id);

        // Note: _qpm_bom_incomplete_prev is updated by DiffTracker at priority 20
        // which runs after this hook and sets it to the CURRENT value for next save
    }

    /**
     * Handle the "Update Default BOM" toggle.
     *
     * When toggle is set to Yes:
     * 1. Find or create Default BOM Template by SKU
     * 2. Copy all fields from Order BOM to Template
     * 3. Reset toggle to No
     *
     * Uses update_post_meta directly to avoid triggering another acf/save_post.
     *
     * @param int $bom_id BOM post ID.
     */
    private function handle_update_default_bom(int $bom_id): void {
        // Check if "Update Default BOM" toggle is set to Yes
        // The field is still named 'is_incomplete' but now serves as "Update Default BOM"
        $update_default = get_field('is_incomplete', $bom_id);
        if (!$update_default) {
            return;
        }

        // Get SKU from Order BOM
        $sku = get_field('sku', $bom_id);
        if (empty($sku)) {
            $this->get_logger()?->warning(sprintf(
                '[BOMModule] Cannot update default BOM for %d: no SKU',
                $bom_id
            ));
            // Reset the toggle even on failure
            self::$is_auto_clearing = true;
            update_post_meta($bom_id, 'is_incomplete', '');
            self::$is_auto_clearing = false;
            return;
        }

        // Promote/update template using repository
        $result = $this->repository->promote_order_bom_to_template($bom_id);

        if ($result['success']) {
            $action = $result['created'] ? 'created' : 'updated';
            $this->get_logger()?->info(sprintf(
                '[BOMModule] Default BOM template %s for SKU %s (template ID: %d, from Order BOM %d)',
                $action,
                $sku,
                $result['template_id'],
                $bom_id
            ));
        } else {
            $this->get_logger()?->error(sprintf(
                '[BOMModule] Failed to update default BOM for SKU %s: %s',
                $sku,
                $result['error_message']
            ));
        }

        // Reset the toggle to No (prevent recursive trigger)
        self::$is_auto_clearing = true;
        update_post_meta($bom_id, 'is_incomplete', '');
        self::$is_auto_clearing = false;
    }

    /**
     * Get or create BOMCompletionHelper instance.
     *
     * @return BOMCompletionHelper
     */
    public function get_completion_helper(): BOMCompletionHelper {
        if (!$this->completion_helper instanceof BOMCompletionHelper) {
            $this->completion_helper = new BOMCompletionHelper($this->get_logger());
        }

        return $this->completion_helper;
    }

    /**
     * Register WP-CLI commands for BOM management.
     */
    private function register_cli_commands(): void {
        if (!defined('WP_CLI') || !WP_CLI) {
            return;
        }

        \WP_CLI::add_command(
            'quadica bom',
            new BOMCompletionCliCommand($this->get_completion_helper())
        );
    }

    public function register_post_types(): void {
        $service = new CPTService();

        $service->register_post_type('quad_bom_template', [
            'labels' => $this->make_labels(__('BOM', 'quadica-purchasing'), __('BOMs', 'quadica-purchasing')),
            'description' => __('Pre-configured BOM templates for different LED configurations.', 'quadica-purchasing'),
            'supports' => ['custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);

        $service->register_post_type('quad_order_bom', [
            'labels' => $this->make_labels(__('Order BOM', 'quadica-purchasing'), __('Order BOMs', 'quadica-purchasing')),
            'description' => __('Customer-specific BOM variations derived from templates for specific orders.', 'quadica-purchasing'),
            'supports' => ['title', 'custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);
    }

    public function register_acf_fields(): void {
        // ACF fields are now loaded from JSON files in acf-json/ directory
        // No manual registration needed as they sync automatically on activation
    }

    private function bootstrap_automation(): void {
        if ($this->automation instanceof OrderAutomation) {
            return;
        }

        $automation = new OrderAutomation(
            $this->get_generator(),
            $this->get_repository(),
            $this->get_logger()
        );

        $automation->register_hooks();
        $this->automation = $automation;
    }

    private function bootstrap_admin_ui(): void {
        if (!is_admin() || $this->admin_ui instanceof AdminUI) {
            return;
        }

        $this->admin_ui = new AdminUI(
            new DiffTracker($this->get_logger()),
            $this->get_repository(),
            $this->get_logger()
        );

        $this->admin_ui->register();
    }

    /**
     * Bootstrap notification services (Email and Slack).
     *
     * Both services listen to the same hooks but have independent deduplication.
     * Channel selection is controlled via qpm_bom_notification_channels option.
     */
    private function bootstrap_notifications(): void {
        $logger = $this->get_logger();

        // Email notifications
        if (!$this->email_service instanceof EmailNotificationService) {
            $this->email_service = new EmailNotificationService($logger);
            $this->email_service->register_hooks();
        }

        // Slack notifications - register hooks to dispatch alongside email
        if (!$this->slack_service instanceof SlackNotificationService) {
            $this->slack_service = new SlackNotificationService($logger);
            $this->register_slack_notification_hooks();
        }
    }

    /**
     * Register Slack notification hooks.
     *
     * Hooks into the same events as email notifications but with independent handling.
     * Manual transitions use acf/save_post (not save_post_quad_order_bom) because:
     * 1. save_post_{post_type} fires BEFORE save_post where ACF saves fields
     * 2. We need _qpm_bom_incomplete meta to be synced before detecting transitions
     * 3. BOMModule::sync_completion_status runs at acf/save_post priority 15
     */
    private function register_slack_notification_hooks(): void {
        // Hook into BOM creation event (same as email, runs after email at priority 15)
        add_action('quadica_boms_created', [$this, 'handle_slack_boms_created'], 15, 2);

        // Hook into manual incomplete transitions
        // Priority 18: after sync (15) and email (17), before DiffTracker (20)
        add_action('acf/save_post', [$this, 'handle_slack_manual_transition'], 18);
    }

    /**
     * Handle Slack notification for newly created incomplete BOMs.
     *
     * Recomputes completion status for each BOM before filtering to ensure
     * template-copied BOMs with complete data don't generate false notifications.
     *
     * @param array<int, array<string, mixed>> $created_records Event payload from OrderAutomation.
     * @param \WC_Order $order Order context.
     */
    public function handle_slack_boms_created(array $created_records, \WC_Order $order): void {
        if (!$this->slack_service instanceof SlackNotificationService) {
            return;
        }

        $helper = $this->get_completion_helper();

        // Recompute and sync completion status, then filter for incomplete BOMs
        $incomplete_records = array_filter($created_records, function ($record) use ($helper) {
            $bom_id = (int) ($record['bom_id'] ?? 0);
            if (!$bom_id) {
                return false;
            }

            // Recompute _qpm_bom_incomplete from source fields and update meta
            // This ensures template-copied BOMs with complete data are marked complete
            $helper->sync_completion_meta($bom_id);

            return (bool) get_post_meta($bom_id, '_qpm_bom_incomplete', true);
        });

        if (empty($incomplete_records)) {
            return;
        }

        $this->slack_service->send_alert($order, $incomplete_records);
    }

    /**
     * Handle Slack notification for manual incomplete transitions.
     *
     * Fires on acf/save_post at priority 18 (after sync at 15, email at 17, before DiffTracker at 20).
     *
     * @param int|string $post_id Post ID from ACF hook.
     */
    public function handle_slack_manual_transition($post_id): void {
        if (!$this->slack_service instanceof SlackNotificationService) {
            return;
        }

        // ACF passes post_id as string or int, and may include prefixes like 'options'
        if (!is_numeric($post_id)) {
            return;
        }

        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }

        // Only process order BOMs
        if (get_post_type($post_id) !== 'quad_order_bom') {
            return;
        }

        // Ignore autosaves and revisions
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (wp_is_post_revision($post_id)) {
            return;
        }

        $previous = (int) get_post_meta($post_id, '_qpm_bom_incomplete_prev', true);
        $current = (int) get_post_meta($post_id, '_qpm_bom_incomplete', true);

        // Transition from complete to incomplete - send Slack notification
        if ($previous === 0 && $current === 1) {
            $this->send_slack_for_single_bom($post_id);
        }

        // Transition from incomplete to complete - clear Slack notification meta
        if ($previous === 1 && $current === 0) {
            $this->slack_service->clear_notification_meta($post_id);
        }
    }

    /**
     * Send Slack notification for a single BOM that was manually marked incomplete.
     *
     * @param int $bom_id BOM post ID.
     */
    private function send_slack_for_single_bom(int $bom_id): void {
        if (!$this->slack_service instanceof SlackNotificationService) {
            return;
        }

        // Get associated order
        $order_id = (int) get_post_meta($bom_id, '_order_id', true);
        if (!$order_id) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }

        // Get order item for SKU and quantity
        $order_item_id = (int) get_post_meta($bom_id, '_order_item_id', true);
        if (!$order_item_id) {
            return;
        }

        $item = $order->get_item($order_item_id);
        if (!$item) {
            return;
        }

        $product = $item->get_product();
        $sku = $product ? (string) $product->get_sku() : '';
        $quantity = (int) $item->get_quantity();

        $record = [
            'bom_id'        => $bom_id,
            'order_id'      => $order_id,
            'order_number'  => $order->get_order_number(),
            'order_item_id' => $order_item_id,
            'sku'           => $sku,
            'quantity'      => $quantity,
            'placeholder'   => false,
        ];

        $this->slack_service->send_single_alert($bom_id, $order, $record);
    }

    private function bootstrap_template_promotion(): void {
        if ($this->template_promotion_service instanceof TemplatePromotionService) {
            return;
        }

        $this->template_promotion_service = new TemplatePromotionService(
            $this->get_repository(),
            $this->get_logger()
        );
        $this->template_promotion_service->register_hooks();
    }

    private function bootstrap_deletion_listener(): void {
        if ($this->deletion_service instanceof BOMDeletionService) {
            return;
        }

        $this->deletion_service = new BOMDeletionService($this->get_logger());
        $this->deletion_service->register_hooks();
    }

    private function get_generator(): BOMGenerator {
        if ($this->generator instanceof BOMGenerator) {
            return $this->generator;
        }

        $repository = $this->get_repository();

        $generator = new BOMGenerator(
            [
                ['priority' => 5, 'strategy' => new TemplateCopyStrategy($repository)],
                ['priority' => 100, 'strategy' => new PlaceholderStrategy($repository)],
            ],
            $this->get_logger()
        );

        $this->generator = $generator;

        return $this->generator;
    }

    private function get_repository(): BOMRepository {
        if ($this->repository instanceof BOMRepository) {
            return $this->repository;
        }

        $this->repository = new BOMRepository();

        return $this->repository;
    }

    public function get_service(): BOMService {
        if ($this->service instanceof BOMService) {
            return $this->service;
        }

        $this->service = new BOMService($this->get_repository());

        return $this->service;
    }

    private function get_logger(): ?LoggingService {
        $service = Plugin::get_instance()->get_service('logging');

        return $service instanceof LoggingService ? $service : null;
    }
}
