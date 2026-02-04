<?php
/**
 * Database utilities for Quadica Purchasing Management.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Services;

use wpdb;

/**
 * Centralises access to custom database tables used by the plugin.
 */
class DatabaseService {
    /**
     * Cached purchasing log table name.
     */
    private string $purchasing_log_table;

    /**
     * Cached column list for purchasing log table.
     *
     * @var array<int, string>|null
     */
    private ?array $purchasing_log_columns = null;

    public function __construct() {
        global $wpdb;
        $this->purchasing_log_table = $wpdb->prefix . 'quad_purchasing_log';
    }

    /**
     * Return the purchasing log table name (with runtime prefix).
     */
    public function get_purchasing_log_table(): string {
        return $this->purchasing_log_table;
    }

    /**
     * Check if the purchasing log table exists in the current database.
     */
    public function purchasing_log_table_exists(): bool {
        global $wpdb;

        $table = $this->get_purchasing_log_table();
        $like = $wpdb->prepare('SHOW TABLES LIKE %s', $table);
        $result = $wpdb->get_var($like);

        return $result === $table;
    }

    /**
     * Gather metadata about the purchasing log table.
     *
     * @return array{table:string,exists:bool,has_primary_key:bool,indices:array<int,array<string,mixed>>}
     */
    public function verify_purchasing_log_table(): array {
        global $wpdb;

        $table = $this->get_purchasing_log_table();
        $exists = $this->purchasing_log_table_exists();
        $indices = [];
        $has_primary = false;

        if ($exists) {
            // Use backticks to safely quote the table name
            $safe_table = '`' . esc_sql($table) . '`';
            $indices = $wpdb->get_results("SHOW INDEX FROM {$safe_table}", ARRAY_A) ?: [];
            $has_primary = $this->has_primary_key($indices);
        }

        return [
            'table' => $table,
            'exists' => $exists,
            'has_primary_key' => $has_primary,
            'indices' => $indices,
        ];
    }

    /**
     * Insert an event row into the purchasing log table when available.
     *
     * @param array<string, mixed> $payload
     */
    public function log_purchasing_event(string $event, array $payload): void {
        if (!$this->purchasing_log_table_exists()) {
            return;
        }

        global $wpdb;

        $columns = $this->get_purchasing_log_columns();
        $table = $this->get_purchasing_log_table();
        $encoded = wp_json_encode($payload);
        $timestamp = current_time('mysql', true);

        $data = [];

        if (in_array('event_type', $columns, true)) {
            $data['event_type'] = $event;
        } elseif (in_array('event', $columns, true)) {
            $data['event'] = $event;
        }

        if (in_array('payload', $columns, true)) {
            $data['payload'] = $encoded;
        } elseif (in_array('details', $columns, true)) {
            $data['details'] = $encoded;
        }

        if (in_array('created_at', $columns, true)) {
            $data['created_at'] = $timestamp;
        } elseif (in_array('logged_at', $columns, true)) {
            $data['logged_at'] = $timestamp;
        }

        if (empty($data)) {
            return;
        }

        $formats = array_fill(0, count($data), '%s');
        $wpdb->insert($table, $data, $formats);
    }

    /**
     * Determine if the result set contains a primary key entry.
     */
    private function has_primary_key(array $indices): bool {
        foreach ($indices as $index) {
            if (!empty($index['Key_name']) && $index['Key_name'] === 'PRIMARY') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function get_purchasing_log_columns(): array {
        if (is_array($this->purchasing_log_columns)) {
            return $this->purchasing_log_columns;
        }

        global $wpdb;
        $table = $this->get_purchasing_log_table();
        $columns = [];

        // Use backticks to safely quote the table name
        $safe_table = '`' . esc_sql($table) . '`';
        $results = $wpdb->get_results("SHOW COLUMNS FROM {$safe_table}", ARRAY_A);
        if (is_array($results)) {
            foreach ($results as $column) {
                if (!empty($column['Field'])) {
                    $columns[] = (string) $column['Field'];
                }
            }
        }

        $this->purchasing_log_columns = $columns;

        return $columns;
    }
}
