<?php
/**
 * Synchronise organization user assignments.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Organizations\Services;

use QuadicaPurchasingManagement\Core\Plugin;
use QuadicaPurchasingManagement\Services\LoggingService;
use WP_User;

use function array_diff;
use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function delete_user_meta;
use function get_field;
use function get_post_meta;
use function get_user_meta;
use function get_userdata;
use function sanitize_text_field;
use function strtolower;
use function trim;
use function update_field;
use function update_user_meta;
use function maybe_unserialize;
use function sprintf;

class OrganizationUserSyncService {
    private const ASSIGNED_USERS_FIELD_KEY = 'field_qpm_assigned_users';
    private const ASSIGNED_WP_USERS_FIELD_KEY = 'field_qpm_assigned_wp_users';
    private const USER_META_KEY = 'quadica_organization_id';

    private ?LoggingService $logger;

    /** @var array<int, bool> */
    private array $in_progress = [];

    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger instanceof LoggingService ? $logger : $this->resolve_logger();
    }

    /**
     * Mirror the selected WordPress users into the repeater summary and user meta.
     *
     * @param int   $post_id  Organization post ID.
     * @param array $user_ids Selected WordPress user IDs from the ACF user field.
     */
    public function sync(int $post_id, array $user_ids): void {
        if ($post_id <= 0 || $this->is_in_progress($post_id)) {
            return;
        }

        $user_ids = $this->normalise_user_ids($user_ids);

        $this->in_progress[$post_id] = true;

        try {
            $existing_ids = $this->normalise_user_ids($this->get_assigned_user_ids($post_id));
            $removed_ids = array_diff($existing_ids, $user_ids);

            foreach ($user_ids as $user_id) {
                $this->move_user_to_org($user_id, $post_id);
            }

            foreach ($removed_ids as $user_id) {
                $this->clear_user_meta($user_id, $post_id);
            }

            $rows = $this->build_repeater_rows($post_id, $user_ids);
            $this->persist_repeater($post_id, $rows);

            if ($existing_ids !== $user_ids) {
                update_field(self::ASSIGNED_WP_USERS_FIELD_KEY, $user_ids, $post_id);
            }

            $this->log(sprintf('Synced %d user assignments for organization %d', count($rows), $post_id));
        } finally {
            unset($this->in_progress[$post_id]);
        }
    }

    /**
     * Remove a user from their previous organization when moved.
     */
    private function move_user_to_org(int $user_id, int $target_org_id): void {
        $current_org = (int) get_user_meta($user_id, self::USER_META_KEY, true);

        if ($current_org === $target_org_id) {
            return;
        }

        if ($current_org > 0) {
            $this->detach_user_from_org($user_id, $current_org);
        }

        update_user_meta($user_id, self::USER_META_KEY, $target_org_id);
    }

    private function clear_user_meta(int $user_id, int $origin_org_id): void {
        $current_org = (int) get_user_meta($user_id, self::USER_META_KEY, true);

        if ($current_org === $origin_org_id) {
            delete_user_meta($user_id, self::USER_META_KEY);
        }
    }

    private function detach_user_from_org(int $user_id, int $post_id): void {
        if ($post_id <= 0) {
            return;
        }

        $selected = $this->normalise_user_ids($this->get_assigned_user_ids($post_id));
        $filtered = array_values(array_filter($selected, static fn(int $id): bool => $id !== $user_id));

        if ($filtered === $selected) {
            return;
        }

        $this->in_progress[$post_id] = true;

        try {
            update_field(self::ASSIGNED_WP_USERS_FIELD_KEY, $filtered, $post_id);
            $rows = $this->build_repeater_rows($post_id, $filtered);
            $this->persist_repeater($post_id, $rows, true);
            $this->log(sprintf('Detached user %d from organization %d', $user_id, $post_id));
        } finally {
            unset($this->in_progress[$post_id]);
        }
    }

    private function build_repeater_rows(int $post_id, array $user_ids): array {
        $existing_rows = $this->get_existing_repeater_rows($post_id);
        $existing_map = [];

        foreach ($existing_rows as $row) {
            $email_key = strtolower(trim((string) ($row['customer_email'] ?? '')));
            if ($email_key === '') {
                continue;
            }

            $existing_map[$email_key] = $row;
        }

        $rows = [];

        foreach ($user_ids as $user_id) {
            $user = get_userdata($user_id);

            if (!$user instanceof WP_User) {
                continue;
            }

            $email_key = strtolower(trim($user->user_email));

            if ($email_key === '' || isset($rows[$email_key])) {
                continue;
            }

            $existing = $existing_map[$email_key] ?? [];

            $rows[$email_key] = [
                'customer_email' => $user->user_email,
                'customer_name' => $this->resolve_user_display_name($user),
                'ai_score' => $existing['ai_score'] ?? '',
                'ai_reasoning' => $existing['ai_reasoning'] ?? '',
            ];
        }

        return array_values($rows);
    }

    private function persist_repeater(int $post_id, array $rows, bool $force = false): void {
        $current = $this->get_existing_repeater_rows($post_id);

        if (!$force && $this->rows_match($current, $rows)) {
            return;
        }

        update_field(self::ASSIGNED_USERS_FIELD_KEY, $rows, $post_id);
    }

    private function rows_match(array $current, array $rows): bool {
        if (count($current) !== count($rows)) {
            return false;
        }

        foreach ($current as $index => $row) {
            $compare = $rows[$index] ?? null;
            if ($compare === null) {
                return false;
            }

            if (
                ($row['customer_email'] ?? '') !== ($compare['customer_email'] ?? '') ||
                ($row['customer_name'] ?? '') !== ($compare['customer_name'] ?? '') ||
                ($row['ai_score'] ?? '') !== ($compare['ai_score'] ?? '') ||
                ($row['ai_reasoning'] ?? '') !== ($compare['ai_reasoning'] ?? '')
            ) {
                return false;
            }
        }

        return true;
    }

    private function get_existing_repeater_rows(int $post_id): array {
        $rows = function_exists('get_field') ? get_field('assigned_users', $post_id) : false;

        if (!is_array($rows)) {
            return [];
        }

        return array_values($rows);
    }

    private function get_assigned_user_ids(int $post_id): array {
        $value = function_exists('get_field') ? get_field('assigned_wp_users', $post_id, false) : get_post_meta($post_id, 'assigned_wp_users', true);

        if (is_array($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            $decoded = maybe_unserialize($value);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function resolve_user_display_name(WP_User $user): string {
        $first = sanitize_text_field((string) $user->first_name);
        $last = sanitize_text_field((string) $user->last_name);

        if ($first !== '' || $last !== '') {
            return trim($first . ' ' . $last);
        }

        return sanitize_text_field((string) $user->display_name);
    }

    private function normalise_user_ids(array $user_ids): array {
        $user_ids = array_map('intval', $user_ids);
        $user_ids = array_filter($user_ids, static fn(int $id): bool => $id > 0);
        $user_ids = array_values(array_unique($user_ids));

        return $user_ids;
    }

    private function is_in_progress(int $post_id): bool {
        return isset($this->in_progress[$post_id]);
    }

    private function resolve_logger(): ?LoggingService {
        $service = Plugin::get_instance()->get_service('logging');

        return $service instanceof LoggingService ? $service : null;
    }

    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }
}
