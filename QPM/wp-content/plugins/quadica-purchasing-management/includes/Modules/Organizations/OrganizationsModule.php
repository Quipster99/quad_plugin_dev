<?php
/**
 * Organizations module.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Organizations;

use QuadicaPurchasingManagement\Core\ModuleBase;
use QuadicaPurchasingManagement\Core\Plugin;
use QuadicaPurchasingManagement\Modules\Organizations\Admin\AdminUI;
use QuadicaPurchasingManagement\Modules\Organizations\Services\OrganizationIdService;
use QuadicaPurchasingManagement\Modules\Organizations\Services\OrganizationRepository;
use QuadicaPurchasingManagement\Modules\Organizations\Services\OrganizationUserSyncService;
use QuadicaPurchasingManagement\Services\CPTService;
use QuadicaPurchasingManagement\Services\LoggingService;
use WP_Post;

use function acf_get_form_data;
use function add_action;
use function add_filter;
use function do_action;
use function current_time;
use function current_user_can;
use function get_field;
use function get_post;
use function get_post_meta;
use function is_admin;
use function remove_meta_box;
use function sanitize_title;
use function sprintf;
use function wp_is_post_autosave;
use function wp_is_post_revision;
use function wp_json_encode;
use function wp_update_post;
use function update_post_meta;

class OrganizationsModule extends ModuleBase {
    private ?OrganizationIdService $id_service = null;
    private ?OrganizationUserSyncService $user_sync_service = null;
    private ?OrganizationRepository $repository = null;
    private ?AdminUI $admin_ui = null;

    /** @var array<int, array> */
    private array $pre_update_snapshots = [];

    /** Prevent recursive post title syncing. */
    private bool $syncing_post_title = false;

    protected function set_properties(): void {
        $this->id = 'organizations';
        $this->name = __('Organizations', 'quadica-purchasing');
        $this->description = __('Organization management with special pricing, user assignments, and LED allocations.', 'quadica-purchasing');
    }

    public function init(): void {
        parent::init();
        add_action('acf/init', [$this, 'register_acf_fields']);

        $this->register_identity_hooks();
        $this->register_event_hooks();
        $this->register_editor_overrides();
        $this->bootstrap_admin_ui();
    }

    public function register_post_types(): void {
        $service = new CPTService();

        $service->register_post_type('quad_organization', [
            'labels' => $this->make_labels(__('Organization', 'quadica-purchasing'), __('Organizations', 'quadica-purchasing')),
            'description' => __('Organizations with special pricing, user assignments, and LED allocations.', 'quadica-purchasing'),
            'supports' => ['custom-fields'],
            'show_in_menu' => false,
            'capability_type' => 'post',
        ]);
    }

    public function register_acf_fields(): void {
        // ACF fields are now loaded from JSON files in acf-json/ directory
        // No manual registration needed as they sync automatically on activation
    }

    /**
     * After ACF saves an organization, ensure it has a deterministic ID.
     */
    public function handle_acf_save($post_id): void {
        $resolved_id = $this->resolve_post_id($post_id);

        if ($resolved_id === null) {
            return;
        }

        $post = get_post($resolved_id);

        if (!$post instanceof WP_Post || $post->post_type !== 'quad_organization') {
            return;
        }

        if (wp_is_post_revision($resolved_id) || wp_is_post_autosave($resolved_id)) {
            return;
        }

        if (function_exists('current_user_can') && !current_user_can('edit_post', $resolved_id)) {
            return;
        }

        $name = function_exists('get_field') ? (string) get_field('organization_name', $resolved_id) : (string) get_post_meta($resolved_id, 'organization_name', true);
        $current = (string) get_post_meta($resolved_id, 'organization_id', true);

        $this->get_id_service()->ensure_id($resolved_id, $name, $current);

        $selected_users = function_exists('get_field') ? get_field('assigned_wp_users', $resolved_id, false) : [];

        if (!is_array($selected_users)) {
            $selected_users = [];
        }

        $this->get_user_sync_service()->sync($resolved_id, $selected_users);

        $this->sync_post_title($resolved_id, $name);
    }

    /**
     * Toggle the organization ID field to read-only when users are linked.
     */
    public function maybe_lock_id_field(array $field): array {
        $post_id = acf_get_form_data('post_id');

        if (!$post_id && isset($_GET['post'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only context
            $post_id = (int) $_GET['post'];
        }

        $resolved_id = $this->resolve_post_id($post_id);

        if ($resolved_id === null) {
            return $field;
        }

        if ($this->get_id_service()->has_assigned_users($resolved_id)) {
            $field['readonly'] = 1;
            $field['wrapper']['class'] = trim(($field['wrapper']['class'] ?? '') . ' qpm-id-locked');

            $message = __('Organization ID locked while users are assigned.', 'quadica-purchasing');
            if (strpos($field['instructions'] ?? '', $message) === false) {
                $field['instructions'] = trim(($field['instructions'] ?? '') . ' ' . $message);
            }
        }

        return $field;
    }

    /**
     * Prevent updates to the organization ID when immutable constraints apply.
     */
    public function guard_organization_id($value, $post_id, array $field) {
        $resolved_id = $this->resolve_post_id($post_id);

        if ($resolved_id === null) {
            return $value;
        }

        if (function_exists('current_user_can') && !current_user_can('edit_post', $resolved_id)) {
            return (string) get_post_meta($resolved_id, 'organization_id', true);
        }

        $value = is_string($value) ? $value : '';

        $enforced = $this->get_id_service()->enforce_existing_id($resolved_id, $value);

        return $enforced ?? '';
    }

    private function sync_post_title(int $post_id, string $name): void {
        if ($name === '') {
            return;
        }

        if ($this->syncing_post_title) {
            return;
        }

        $post = get_post($post_id);

        if (!$post instanceof WP_Post) {
            return;
        }

        $desired_title = $name;
        $desired_slug = sanitize_title($name);

        $needs_update = $post->post_title !== $desired_title || ($desired_slug !== '' && $post->post_name !== $desired_slug);

        if (!$needs_update) {
            return;
        }

        $this->syncing_post_title = true;

        wp_update_post([
            'ID' => $post_id,
            'post_title' => $desired_title,
            'post_name' => $desired_slug !== '' ? $desired_slug : $post->post_name,
        ]);

        $this->syncing_post_title = false;
    }

    private function register_identity_hooks(): void {
        add_action('acf/save_post', [$this, 'handle_acf_save'], 20);
        add_filter('acf/load_field/name=organization_id', [$this, 'maybe_lock_id_field']);
        add_filter('acf/update_value/name=organization_id', [$this, 'guard_organization_id'], 10, 3);
    }

    private function register_event_hooks(): void {
        add_action('pre_post_update', [$this, 'capture_pre_update_snapshot'], 10, 2);
        add_action('save_post_quad_organization', [$this, 'emit_update_event'], 20, 3);
    }

    private function register_editor_overrides(): void {
        add_filter('use_block_editor_for_post_type', [$this, 'disable_block_editor'], 10, 2);
        add_action('admin_menu', [$this, 'remove_title_field_metabox']);
    }

    private function get_id_service(): OrganizationIdService {
        if ($this->id_service instanceof OrganizationIdService) {
            return $this->id_service;
        }

        $logger = Plugin::get_instance()->get_service('logging');
        $logger = $logger instanceof LoggingService ? $logger : null;

        $this->id_service = new OrganizationIdService($logger);

        return $this->id_service;
    }

    private function get_user_sync_service(): OrganizationUserSyncService {
        if ($this->user_sync_service instanceof OrganizationUserSyncService) {
            return $this->user_sync_service;
        }

        $logger = Plugin::get_instance()->get_service('logging');
        $logger = $logger instanceof LoggingService ? $logger : null;

        $this->user_sync_service = new OrganizationUserSyncService($logger);

        return $this->user_sync_service;
    }

    private function get_repository(): OrganizationRepository {
        if ($this->repository instanceof OrganizationRepository) {
            return $this->repository;
        }

        $this->repository = new OrganizationRepository();

        return $this->repository;
    }

    private function bootstrap_admin_ui(): void {
        if (!is_admin() || $this->admin_ui instanceof AdminUI) {
            return;
        }

        $this->admin_ui = new AdminUI($this->get_repository());
        $this->admin_ui->register();
    }

    public function capture_pre_update_snapshot(int $post_id, array $data): void {
        if (($data['post_type'] ?? '') !== 'quad_organization') {
            return;
        }

        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $this->pre_update_snapshots[$post_id] = $this->get_repository()->get_snapshot($post_id);
    }

    public function emit_update_event(int $post_id, WP_Post $post, bool $update): void {
        if ($post->post_type !== 'quad_organization') {
            return;
        }

        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $current = $this->get_repository()->get_snapshot($post_id);
        $previous = $this->pre_update_snapshots[$post_id] ?? null;

        if (!$update) {
            $changes = $current;
        } else {
            $changes = $this->calculate_changes($previous ?? [], $current);
        }

        unset($this->pre_update_snapshots[$post_id]);

        if (empty($changes)) {
            return;
        }

        $payload = [
            'post_id' => $post_id,
            'organization_id' => $current['organization_id'] ?? '',
            'previous' => $previous,
            'current' => $current,
            'changes' => $changes,
            'updated_at_gmt' => current_time('mysql', true),
        ];

        do_action('quadica_organization_updated', $payload);

        $this->get_repository()->bust_caches();

        $this->log(sprintf('Emitted quadica_organization_updated for organization %d', $post_id));
    }

    private function calculate_changes(array $previous, array $current): array {
        $keys = ['organization_id', 'account_on_hold', 'assigned_wp_users', 'assigned_customers', 'special_pricing'];
        $changes = [];

        foreach ($keys as $key) {
            $prev_value = $previous[$key] ?? null;
            $curr_value = $current[$key] ?? null;

            if ($this->values_differ($prev_value, $curr_value)) {
                $changes[$key] = [
                    'previous' => $prev_value,
                    'current' => $curr_value,
                ];
            }
        }

        return $changes;
    }

    private function values_differ($previous, $current): bool {
        if (is_array($previous) || is_array($current)) {
            return wp_json_encode($previous) !== wp_json_encode($current);
        }

        return $previous !== $current;
    }

    private function log(string $message): void {
        $logger = Plugin::get_instance()->get_service('logging');

        if ($logger instanceof LoggingService) {
            $logger->info($message);
        }
    }

    public function disable_block_editor(bool $use_block_editor, string $post_type): bool {
        if ($post_type === 'quad_organization') {
            return false;
        }

        return $use_block_editor;
    }

    public function remove_title_field_metabox(): void {
        remove_meta_box('titlediv', 'quad_organization', 'normal');
    }

    private function resolve_post_id($post_id): ?int {
        if (is_numeric($post_id)) {
            $post_id = (int) $post_id;
            return $post_id > 0 ? $post_id : null;
        }

        if (is_string($post_id) && str_starts_with($post_id, 'post_')) {
            $numeric = (int) substr($post_id, 5);
            return $numeric > 0 ? $numeric : null;
        }

        return null;
    }

}
