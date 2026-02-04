<?php
/**
 * WordPress-backed required SKU store.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use WP_Post;

class WordPressRequiredSkuStore implements RequiredSkuStoreInterface {
    private const POST_TYPE = 'quad_required_sku';

    private const SKU_META_KEY = '_qpm_sku';

    private const ACF_FIELD_SKU_KEY = 'field_required_sku';

    private const ACF_FIELD_QUANTITY_KEY = 'field_required_quantity';

    private const ACF_FIELD_PO_CANDIDATE_KEY = 'field_required_po_candidate_id';


    public function find(string $sku): ?array {
        $sku = $this->normalise_sku($sku);
        if ($sku === '') {
            return null;
        }

        $posts = get_posts([
            'post_type'      => self::POST_TYPE,
            'post_status'    => ['publish', 'draft'],
            'posts_per_page' => 1,
            'meta_query'     => [
                [
                    'key'   => self::SKU_META_KEY,
                    'value' => $sku,
                ],
            ],
            'orderby'        => 'ID',
            'order'          => 'ASC',
        ]);

        if (empty($posts)) {
            return null;
        }

        $post = $posts[0];
        if ($post instanceof WP_Post) {
            return $this->serialise_post($post->ID);
        }

        return null;
    }

    public function save(array $payload): int {
        $sku = $this->normalise_sku($payload['sku'] ?? '');
        if ($sku === '') {
            return 0;
        }

        $post_id = isset($payload['post_id']) ? (int) $payload['post_id'] : 0;
        $data = [
            'post_title'  => $sku,
            'post_status' => 'publish',
            'post_type'   => self::POST_TYPE,
        ];

        if ($post_id > 0 && get_post_type($post_id) === self::POST_TYPE) {
            $data['ID'] = $post_id;
            $post_id = wp_update_post($data, true);
        } else {
            $post_id = wp_insert_post($data, true);
        }

        if (!is_int($post_id) || $post_id <= 0) {
            return 0;
        }

        $this->update_meta($post_id, $sku, $payload);

        return $post_id;
    }

    /**
     * @deprecated Use zero_quantity() instead for persistence model.
     */
    public function delete(string $sku): void {
        $record = $this->find($sku);
        if (!$record) {
            return;
        }

        wp_delete_post((int) $record['post_id'], true);
    }

    /**
     * Set the required quantity to zero without deleting the record.
     *
     * Preserves the Required SKU post for reorder assessment and audit trail.
     * Also clears the PO candidate link since the requirement has been fulfilled.
     *
     * @param string $sku The SKU to zero out.
     */
    public function zero_quantity(string $sku): void {
        $record = $this->find($sku);
        if (!$record) {
            return;
        }

        $payload = [
            'sku'               => $record['sku'],
            'post_id'           => $record['post_id'],
            'required_quantity' => 0,
            'po_candidate_id'   => null, // Clear candidate link when zeroing.
        ];

        $this->save($payload);
    }

    public function all(): array {
        $posts = get_posts([
            'post_type'      => self::POST_TYPE,
            'post_status'    => ['publish', 'draft'],
            'numberposts'    => -1,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'fields'         => 'ids',
        ]);

        if (empty($posts)) {
            return [];
        }

        $records = [];
        foreach ($posts as $post_id) {
            $record = $this->serialise_post((int) $post_id);
            if (!empty($record)) {
                $records[$this->normalise_sku($record['sku'] ?? '')] = $record;
            }
        }

        return $records;
    }

    private function update_meta(int $post_id, string $sku, array $payload): void {
        update_post_meta($post_id, self::SKU_META_KEY, $sku);
        $quantity = max(0, (int) ($payload['required_quantity'] ?? 0));

        update_post_meta($post_id, '_qpm_required_quantity', $quantity);

        if (array_key_exists('po_candidate_id', $payload)) {
            $po_candidate_id = $payload['po_candidate_id'];
            if ($po_candidate_id === null || $po_candidate_id === '') {
                delete_post_meta($post_id, '_qpm_po_candidate_id');
            } else {
                update_post_meta($post_id, '_qpm_po_candidate_id', (int) $po_candidate_id);
            }
        }

        update_post_meta($post_id, 'sku', $sku);
        update_post_meta($post_id, 'quantity', $quantity);

        $this->sync_acf_fields($post_id, $sku, $quantity, isset($payload['po_candidate_id']) ? $payload['po_candidate_id'] : null);
    }

    private function serialise_post(int $post_id): array {
        $sku = (string) get_post_meta($post_id, self::SKU_META_KEY, true);
        if ($sku === '') {
            $post = get_post($post_id);
            $sku = $post instanceof WP_Post ? $post->post_title : '';
        }

        $required = (int) get_post_meta($post_id, '_qpm_required_quantity', true);
        $po_candidate_id = get_post_meta($post_id, '_qpm_po_candidate_id', true);

        return [
            'post_id'           => $post_id,
            'sku'               => $sku,
            'required_quantity' => $required,
            'po_candidate_id'   => $po_candidate_id !== '' ? (int) $po_candidate_id : null,
        ];
    }

    private function normalise_sku(string $sku): string {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return sanitize_text_field($sku);
    }

    private function sync_acf_fields(int $post_id, string $sku, int $required_quantity, $po_candidate_id): void {
        if (!function_exists('update_field')) {
            return;
        }

        $this->update_acf_field(self::ACF_FIELD_SKU_KEY, $sku, $post_id);
        $this->update_acf_field(self::ACF_FIELD_QUANTITY_KEY, $required_quantity, $post_id);
        if ($po_candidate_id === null || $po_candidate_id === '') {
            $this->update_acf_field(self::ACF_FIELD_PO_CANDIDATE_KEY, null, $post_id);
        } else {
            $this->update_acf_field(self::ACF_FIELD_PO_CANDIDATE_KEY, (int) $po_candidate_id, $post_id);
        }
    }

    private function update_acf_field(string $field_key, $value, int $post_id): void {
        if (!function_exists('update_field')) {
            return;
        }

        update_field($field_key, $value, $post_id);
    }
}
