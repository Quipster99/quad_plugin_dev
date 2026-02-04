<?php
/**
 * Organizations admin experience enhancements.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Organizations\Admin;

use QuadicaPurchasingManagement\Modules\Organizations\Services\OrganizationRepository;
use WP_Query;

use function __;
use function add_action;
use function add_filter;
use function admin_url;
use function check_ajax_referer;
use function current_user_can;
use function esc_attr;
use function esc_html;
use function esc_html__;
use function esc_url;
use function get_current_screen;
use function get_edit_post_link;
use function in_array;
use function is_admin;
use function sanitize_key;
use function sanitize_email;
use function sanitize_text_field;
use function selected;
use function sprintf;
use function trim;
use function wp_create_nonce;
use function wp_enqueue_script;
use function wp_enqueue_style;
use function wp_localize_script;
use function wp_send_json_error;
use function wp_send_json_success;
use function wp_unslash;

use const QPM_PLUGIN_URL;
use const QPM_VERSION;

class AdminUI {
    private OrganizationRepository $repository;

    public function __construct(OrganizationRepository $repository) {
        $this->repository = $repository;
    }

    public function register(): void {
        if (!is_admin()) {
            return;
        }

        add_filter('manage_edit-quad_organization_columns', [$this, 'register_columns']);
        add_action('manage_quad_organization_posts_custom_column', [$this, 'render_column'], 10, 2);
        add_filter('manage_edit-quad_organization_sortable_columns', [$this, 'register_sortable_columns']);

        add_action('restrict_manage_posts', [$this, 'render_filters']);
        add_action('pre_get_posts', [$this, 'apply_filters']);
        add_action('pre_get_posts', [$this, 'handle_sorting']);
        add_action('admin_notices', [$this, 'render_admin_notices']);
        add_action('admin_head', [$this, 'output_list_styles']);
        add_filter('list_table_primary_column', [$this, 'set_primary_column'], 10, 2);

        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);

        add_action('wp_ajax_qpm_org_search_skus', [$this, 'handle_sku_autocomplete']);
        add_action('wp_ajax_qpm_org_search_contacts', [$this, 'handle_contact_autocomplete']);
    }

    public function register_columns(array $columns): array {
        $new_columns = [];

        if (isset($columns['cb'])) {
            $new_columns['cb'] = $columns['cb'];
        }

        $new_columns['organization_name'] = esc_html__('Organization', 'quadica-purchasing');
        $new_columns['organization_id'] = esc_html__('Org ID', 'quadica-purchasing');
        $new_columns['customer_count'] = esc_html__('Customers', 'quadica-purchasing');
        $new_columns['special_pricing'] = esc_html__('Special Pricing', 'quadica-purchasing');
        $new_columns['on_hold'] = esc_html__('Status', 'quadica-purchasing');

        if (isset($columns['date'])) {
            $new_columns['date'] = $columns['date'];
        } else {
            $new_columns['date'] = esc_html__('Updated', 'quadica-purchasing');
        }

        return $new_columns;
    }

    public function render_column(string $column, int $post_id): void {
        switch ($column) {
            case 'organization_name':
                $name = $this->repository->get_organization_name($post_id);
                $link = get_edit_post_link($post_id);
                $label = $name !== '' ? $name : __('(No organization name)', 'quadica-purchasing');

                if ($link) {
                    printf('<a class="row-title" href="%s"><strong>%s</strong></a>', esc_url($link), esc_html($label));
                } else {
                    echo esc_html($label);
                }
                break;
            case 'organization_id':
                echo esc_html($this->repository->get_organization_id($post_id) ?: '—');
                break;
            case 'customer_count':
                echo esc_html((string) $this->repository->get_assigned_customer_count($post_id));
                break;
            case 'special_pricing':
                echo esc_html((string) count($this->repository->get_special_pricing($post_id)));
                break;
            case 'on_hold':
                $status = $this->repository->is_on_hold($post_id);
                $label = $status ? esc_html__('On Hold', 'quadica-purchasing') : esc_html__('Active', 'quadica-purchasing');
                $class = $status ? 'status-on-hold' : 'status-active';
                printf('<span class="qpm-org-status %s">%s</span>', esc_attr($class), esc_html($label));
                break;
        }
    }

    public function register_sortable_columns(array $columns): array {
        $columns['organization_name'] = 'organization_name';
        $columns['organization_id'] = 'organization_id';
        $columns['on_hold'] = 'account_on_hold';

        return $columns;
    }

    public function render_filters(string $post_type): void {
        if ($post_type !== 'quad_organization') {
            return;
        }

        $current = isset($_GET['organization_hold']) ? sanitize_key(wp_unslash($_GET['organization_hold'])) : '';
        $options = [
            '' => esc_html__('All statuses', 'quadica-purchasing'),
            'active' => esc_html__('Active accounts', 'quadica-purchasing'),
            'hold' => esc_html__('On-hold accounts', 'quadica-purchasing'),
        ];

        echo '<label class="screen-reader-text" for="filter-by-organization-hold">' . esc_html__('Filter organizations by status', 'quadica-purchasing') . '</label>';
        echo '<select id="filter-by-organization-hold" name="organization_hold">';

        foreach ($options as $value => $label) {
            printf(
                '<option value="%s" %s>%s</option>',
                esc_attr($value),
                selected($current, $value, false),
                esc_html($label)
            );
        }

        echo '</select>';
    }

    public function apply_filters(WP_Query $query): void {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }

        if ($query->get('post_type') !== 'quad_organization') {
            return;
        }

        $filter = isset($_GET['organization_hold']) ? sanitize_key(wp_unslash($_GET['organization_hold'])) : '';

        if ($filter === 'hold') {
            $query->set(
                'meta_query',
                [
                    [
                        'key' => 'account_on_hold',
                        'value' => '1',
                        'compare' => '=',
                    ],
                ]
            );
        } elseif ($filter === 'active') {
            $query->set(
                'meta_query',
                [
                    'relation' => 'OR',
                    [
                        'key' => 'account_on_hold',
                        'compare' => 'NOT EXISTS',
                    ],
                    [
                        'key' => 'account_on_hold',
                        'value' => '0',
                        'compare' => '=',
                    ],
                    [
                        'key' => 'account_on_hold',
                        'value' => '',
                        'compare' => '=',
                    ],
                ]
            );
        }
    }

    public function handle_sorting(WP_Query $query): void {
        if (!is_admin() || !$query->is_main_query()) {
            return;
        }

        if ($query->get('post_type') !== 'quad_organization') {
            return;
        }

        $orderby = $query->get('orderby');

        if ($orderby === 'organization_name') {
            $query->set('meta_key', 'organization_name');
            $query->set('orderby', 'meta_value');
        } elseif ($orderby === 'organization_id') {
            $query->set('meta_key', 'organization_id');
            $query->set('orderby', 'meta_value');
        } elseif ($orderby === 'account_on_hold') {
            $query->set('meta_key', 'account_on_hold');
            $query->set('orderby', 'meta_value_num');
        }
    }

    public function render_admin_notices(): void {
        $screen = get_current_screen();

        if (!$screen || $screen->id !== 'edit-quad_organization') {
            return;
        }

        $on_hold = $this->repository->count_on_hold();
        if ($on_hold > 0) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: %d: count of on-hold organizations */
                        __('%d organization accounts are currently on hold. Use the status filter to review them.', 'quadica-purchasing'),
                        $on_hold
                    )
                )
            );
        }

        $missing_ids = $this->repository->count_missing_ids();
        if ($missing_ids > 0) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: %d: count of organizations missing identifiers */
                        __('%d organization records are missing identifiers. Edit each record to generate one automatically.', 'quadica-purchasing'),
                        $missing_ids
                    )
                )
            );
        }
    }

    public function output_list_styles(): void {
        $screen = get_current_screen();

        if (!$screen || $screen->id !== 'edit-quad_organization') {
            return;
        }

        echo '<style>.column-on_hold{width:110px}.qpm-org-status{display:inline-block;padding:3px 8px;border-radius:4px;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:0.4px}.qpm-org-status.status-on-hold{background:#d63638;color:#fff}.qpm-org-status.status-active{background:#d1f1d3;color:#1d4f2d}</style>';
    }

    public function set_primary_column(string $default, string $screen): string {
        if ($screen === 'edit-quad_organization') {
            return 'organization_name';
        }

        return $default;
    }

    public function enqueue_assets(string $hook_suffix): void {
        $screen = get_current_screen();

        if (!$screen) {
            return;
        }

        if (!in_array($screen->id, ['quad_organization', 'edit-quad_organization'], true)) {
            return;
        }

        wp_enqueue_style('qpm-admin', QPM_PLUGIN_URL . 'assets/css/admin/qpm-admin.css', [], QPM_VERSION);

        wp_enqueue_script(
            'qpm-org-admin',
            QPM_PLUGIN_URL . 'assets/js/admin/organizations-autocomplete.js',
            ['jquery', 'acf-input', 'jquery-ui-autocomplete'],
            QPM_VERSION,
            true
        );

        wp_localize_script(
            'qpm-org-admin',
            'QPMOrganizationsAdmin',
            [
                'nonce' => wp_create_nonce('qpm_org_autocomplete'),
                'endpoints' => [
                    'sku' => admin_url('admin-ajax.php?action=qpm_org_search_skus'),
                    'contact' => admin_url('admin-ajax.php?action=qpm_org_search_contacts'),
                ],
                'i18n' => [
                    'noMatches' => esc_html__('No matches found', 'quadica-purchasing'),
                ],
            ]
        );
    }

    public function handle_sku_autocomplete(): void {
        $this->verify_ajax_permissions();

        $term = isset($_GET['term']) ? trim(sanitize_text_field(wp_unslash($_GET['term']))) : '';

        if ($term === '') {
            wp_send_json_success([]);
        }

        global $wpdb;

        $like = $wpdb->esc_like($term) . '%';
        $query = $wpdb->prepare(
            "SELECT DISTINCT pm.meta_value AS sku, p.post_title
            FROM {$wpdb->postmeta} pm
            INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
            WHERE pm.meta_key = '_sku'
              AND pm.meta_value <> ''
              AND pm.meta_value LIKE %s
              AND p.post_status IN ('publish', 'private')
            ORDER BY pm.meta_value ASC
            LIMIT 20",
            $like
        );

        $results = $wpdb->get_results($query);
        $response = [];

        foreach ($results as $row) {
            $sku = sanitize_text_field($row->sku);
            $title = sanitize_text_field($row->post_title);

            $response[] = [
                'label' => sprintf('%s — %s', $sku, $title),
                'value' => $sku,
                'description' => $title,
            ];
        }

        wp_send_json_success($response);
    }

    public function handle_contact_autocomplete(): void {
        $this->verify_ajax_permissions();

        $term = isset($_GET['term']) ? trim(sanitize_text_field(wp_unslash($_GET['term']))) : '';

        if ($term === '') {
            wp_send_json_success([]);
        }

        global $wpdb;

        $like = '%' . $wpdb->esc_like($term) . '%';
        $query = $wpdb->prepare(
            "SELECT ID, user_email, display_name
            FROM {$wpdb->users}
            WHERE user_email LIKE %s
               OR display_name LIKE %s
            ORDER BY user_email ASC
            LIMIT 20",
            $like,
            $like
        );

        $results = $wpdb->get_results($query);
        $response = [];

        foreach ($results as $row) {
            $email = sanitize_email($row->user_email);
            $name = sanitize_text_field($row->display_name);

            $response[] = [
                'label' => sprintf('%s — %s', $email, $name),
                'value' => $email,
                'name' => $name,
                'user_id' => (int) $row->ID,
            ];
        }

        wp_send_json_success($response);
    }

    private function verify_ajax_permissions(): void {
        check_ajax_referer('qpm_org_autocomplete', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => esc_html__('You do not have permission to perform this action.', 'quadica-purchasing')], 403);
        }
    }
}
