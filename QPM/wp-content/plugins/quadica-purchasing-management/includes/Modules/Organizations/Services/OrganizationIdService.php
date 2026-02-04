<?php
/**
 * Organization ID service.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Organizations\Services;

use QuadicaPurchasingManagement\Core\Plugin;
use QuadicaPurchasingManagement\Services\LoggingService;

use function maybe_unserialize;
use function get_field;

class OrganizationIdService {
    private const ID_LENGTH = 4;

    /**
     * Character set used when resolving collisions.
     */
    private const COLLISION_CHARSET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private ?LoggingService $logger;

    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger instanceof LoggingService ? $logger : $this->resolve_logger();
    }

    /**
     * Ensure an organisation has an ID. Generates a deterministic base ID and
     * retries with collision handling until a unique value is found.
     */
    public function ensure_id(int $post_id, string $raw_name, ?string $current_id = null): ?string {
        $raw_name = trim($raw_name);

        if ($raw_name === '') {
            return $current_id !== null ? $this->sanitise_id($current_id) : null;
        }

        $current_id = $this->sanitise_id($current_id ?? '');

        if ($current_id !== '' && $this->is_unique($current_id, $post_id)) {
            return $current_id;
        }

        $base_id = $this->build_candidate($raw_name);
        $candidate = $base_id;
        $attempt = 0;

        while (!$this->is_unique($candidate, $post_id)) {
            $attempt++;
            $candidate = $this->generate_collision_candidate($base_id, $attempt);

            if ($attempt > 1024) {
                $candidate = $this->fallback_id($post_id);
                break;
            }
        }

        $candidate = $this->sanitise_id($candidate);

        if ($candidate === '') {
            return $current_id !== '' ? $current_id : null;
        }

        $this->persist_id($post_id, $candidate, $current_id);

        return $candidate;
    }

    /**
     * Guard against manual edits when users are assigned.
     */
    public function enforce_existing_id(int $post_id, ?string $incoming): ?string {
        $incoming = $this->sanitise_id($incoming ?? '');
        $stored = $this->sanitise_id((string) get_post_meta($post_id, 'organization_id', true));

        // If no change, allow save to continue.
        if ($incoming === $stored || $stored === '') {
            return $incoming !== '' ? $incoming : null;
        }

        if ($this->has_assigned_users($post_id)) {
            $this->log(sprintf('Blocked organization ID change for post %d; users assigned.', $post_id));
            return $stored;
        }

        return $incoming !== '' ? $incoming : null;
    }

    /**
     * Determine if the organization has linked users.
     */
    public function has_assigned_users(int $post_id): bool {
        $count = (int) get_post_meta($post_id, 'assigned_users', true);

        if ($count > 0) {
            return true;
        }

        $assigned = get_post_meta($post_id, 'assigned_wp_users', true);

        if (is_string($assigned) && $assigned !== '') {
            $assigned = maybe_unserialize($assigned);
        }

        if (is_array($assigned) && !empty($assigned)) {
            return true;
        }

        // Fallback in case meta count is missing but repeater rows exist.
        if (function_exists('get_field')) {
            $rows = get_field('assigned_users', $post_id, false);
            return is_array($rows) && !empty($rows);
        }

        return false;
    }

    private function resolve_logger(): ?LoggingService {
        $service = Plugin::get_instance()->get_service('logging');

        return $service instanceof LoggingService ? $service : null;
    }

    private function build_candidate(string $raw_name): string {
        $normalised = $this->normalise_name($raw_name);

        if ($normalised === '') {
            return 'QORG';
        }

        $words = preg_split('/\s+/', $normalised, -1, PREG_SPLIT_NO_EMPTY);

        if (empty($words)) {
            return 'QORG';
        }

        if (count($words) === 1) {
            return $this->build_single_word_candidate($words[0]);
        }

        return $this->build_multi_word_candidate($words);
    }

    private function build_single_word_candidate(string $word): string {
        $word = preg_replace('/[^A-Z0-9]/', '', $word);

        if ($word === '') {
            return 'QORG';
        }

        if (strlen($word) >= self::ID_LENGTH) {
            return substr($word, 0, self::ID_LENGTH);
        }

        $result = '';
        $length = strlen($word);

        for ($i = 0; $i < self::ID_LENGTH; $i++) {
            $result .= $word[$i % $length];
        }

        return $result;
    }

    private function build_multi_word_candidate(array $words): string {
        $letters = '';
        $word_index = 0;

        foreach ($words as $word) {
            $clean = preg_replace('/[^A-Z0-9]/', '', $word);
            if ($clean === '') {
                continue;
            }

            if ($word_index === 0) {
                $letters .= substr($clean, 0, 2);
            } elseif ($word_index === 1) {
                $letters .= substr($clean, 0, 2);
            } else {
                $letters .= substr($clean, 0, 1);
            }

            if (strlen($letters) >= self::ID_LENGTH) {
                break;
            }

            $word_index++;
        }

        if (strlen($letters) < self::ID_LENGTH) {
            $letters = str_pad($letters, self::ID_LENGTH, 'X');
        }

        return substr($letters, 0, self::ID_LENGTH);
    }

    private function generate_collision_candidate(string $base_id, int $attempt): string {
        $charset = self::COLLISION_CHARSET;
        $charset_length = strlen($charset);
        $base = substr($base_id, 0, self::ID_LENGTH - 1);

        $index = ($attempt - 1) % $charset_length;
        $suffix = $charset[$index];

        if ($attempt > $charset_length) {
            $prefix_index = (int) floor(($attempt - 1) / $charset_length) % $charset_length;
            $base = substr($base_id, 0, self::ID_LENGTH - 2) . $charset[$prefix_index];
        }

        return substr($base . $suffix, 0, self::ID_LENGTH);
    }

    private function fallback_id(int $post_id): string {
        return 'Q' . str_pad((string) ($post_id % 1000), self::ID_LENGTH - 1, '0', STR_PAD_LEFT);
    }

    private function is_unique(string $candidate, int $post_id): bool {
        $candidate = $this->sanitise_id($candidate);
        if ($candidate === '') {
            return false;
        }

        $existing = get_posts([
            'post_type' => 'quad_organization',
            'post_status' => 'any',
            'numberposts' => 1,
            'meta_key' => 'organization_id',
            'meta_value' => $candidate,
            'fields' => 'ids',
            'suppress_filters' => true,
            'exclude' => [$post_id],
        ]);

        return empty($existing);
    }

    private function persist_id(int $post_id, string $candidate, string $previous): void {
        if ($candidate === $previous) {
            return;
        }

        update_post_meta($post_id, 'organization_id', $candidate);

        $message = sprintf('Organization %d assigned ID %s', $post_id, $candidate);

        if ($previous !== '') {
            $message .= sprintf(' (replaced %s)', $previous);
        }

        $this->log($message);
    }

    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info($message);
        }
    }

    private function normalise_name(string $name): string {
        $upper = strtoupper($name);
        $clean = preg_replace('/[^A-Z0-9\s]/', ' ', $upper);

        $suffixes = [
            'INCORPORATED', 'INC', 'CORPORATION', 'CORP', 'LLC', 'LTD', 'LIMITED',
            'COMPANY', 'CO', 'PLC', 'GMBH', 'LP', 'LLP', 'PC', 'SAS', 'SRL', 'SA', 'BV',
        ];

        $pattern = '/\b(' . implode('|', array_map('preg_quote', $suffixes)) . ')\b\.*/';
        $clean = preg_replace($pattern, '', $clean);

        $clean = preg_replace('/\s+/', ' ', $clean);

        return trim($clean);
    }

    private function sanitise_id(string $value): string {
        $value = strtoupper($value);
        $value = preg_replace('/[^A-Z0-9]/', '', $value);

        if ($value === '') {
            return '';
        }

        if (strlen($value) > self::ID_LENGTH) {
            $value = substr($value, 0, self::ID_LENGTH);
        }

        return $value;
    }
}
