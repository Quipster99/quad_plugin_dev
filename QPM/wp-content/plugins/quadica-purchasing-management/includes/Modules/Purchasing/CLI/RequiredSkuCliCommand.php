<?php
/**
 * WP-CLI command for managing required SKUs.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\CLI;

use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuRebuildService;
use WP_CLI;
use WP_CLI_Command;

class RequiredSkuCliCommand extends WP_CLI_Command {
    private RequiredSkuManager $manager;

    private ?RequiredSkuRebuildService $rebuild_service = null;

    public function __construct(RequiredSkuManager $manager, ?RequiredSkuRebuildService $rebuild_service = null) {
        $this->manager = $manager;
        $this->rebuild_service = $rebuild_service;
    }

    /**
     * Rebroadcast the current required SKU backlog to downstream consumers.
     *
     * ## EXAMPLES
     *
     *     wp quadica purchasing required-skus recompute
     */
    public function recompute(): void {
        $this->manager->recompute();
        WP_CLI::success(__('Required SKU backlog refreshed.', 'quadica-purchasing'));
    }

    /**
     * Rebuild Required SKUs from source orders and BOMs.
     *
     * Scans all orders in contributing statuses within the 180-day rolling window,
     * aggregates BOM component quantities, and syncs the Required SKU backlog.
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Compute but don't apply changes.
     *
     * [--format=<format>]
     * : Output format. Default: table.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - yaml
     * ---
     *
     * ## EXAMPLES
     *
     *     # Run rebuild
     *     wp quadica purchasing required-skus rebuild
     *
     *     # Dry run to preview changes
     *     wp quadica purchasing required-skus rebuild --dry-run
     *
     *     # Output as JSON
     *     wp quadica purchasing required-skus rebuild --format=json
     *
     * @param array $args       Positional arguments.
     * @param array $assoc_args Named arguments.
     */
    public function rebuild(array $args, array $assoc_args): void {
        if (!$this->rebuild_service instanceof RequiredSkuRebuildService) {
            WP_CLI::error(__('Rebuild service not available.', 'quadica-purchasing'));
            return;
        }

        $dry_run = isset($assoc_args['dry-run']);
        $format = $assoc_args['format'] ?? 'table';

        if ($dry_run) {
            WP_CLI::log(__('Running in dry-run mode - no changes will be applied.', 'quadica-purchasing'));
        }

        WP_CLI::log(__('Starting Required SKU rebuild from orders/BOMs...', 'quadica-purchasing'));

        $result = $this->rebuild_service->run_rebuild($dry_run);

        if (!$result['success']) {
            WP_CLI::error(sprintf(__('Rebuild failed: %s', 'quadica-purchasing'), $result['error']));
            return;
        }

        // Show anomalies if any
        if (!empty($result['anomaly_orders'])) {
            WP_CLI::warning(sprintf(
                __('%d orders found in contributing status older than 180 days (logged as anomalies).', 'quadica-purchasing'),
                count($result['anomaly_orders'])
            ));

            if ($format === 'table') {
                WP_CLI\Utils\format_items(
                    'table',
                    $result['anomaly_orders'],
                    ['order_id', 'status', 'date']
                );
            }
        }

        // Output results
        $summary = [
            [
                'Metric' => 'Orders Scanned',
                'Value' => $result['orders_scanned'],
            ],
            [
                'Metric' => 'Orders with BOMs',
                'Value' => $result['orders_with_boms'],
            ],
            [
                'Metric' => 'SKUs Updated',
                'Value' => $result['skus_updated'],
            ],
            [
                'Metric' => 'SKUs Zeroed',
                'Value' => $result['skus_zeroed'],
            ],
            [
                'Metric' => 'SKUs Created',
                'Value' => $result['skus_created'],
            ],
            [
                'Metric' => 'Duration (ms)',
                'Value' => $result['duration_ms'],
            ],
        ];

        if ($format === 'json') {
            WP_CLI::line(wp_json_encode($result, JSON_PRETTY_PRINT));
        } elseif ($format === 'yaml') {
            WP_CLI\Utils\format_items('yaml', $summary, ['Metric', 'Value']);
        } else {
            WP_CLI\Utils\format_items('table', $summary, ['Metric', 'Value']);
        }

        $mode = $dry_run ? '(dry run)' : '';
        WP_CLI::success(sprintf(
            __('Required SKU rebuild completed %s. Processed %d orders, updated %d SKUs.', 'quadica-purchasing'),
            $mode,
            $result['orders_scanned'],
            $result['skus_updated'] + $result['skus_zeroed'] + $result['skus_created']
        ));
    }

    /**
     * Show the last rebuild timestamp.
     *
     * ## EXAMPLES
     *
     *     wp quadica purchasing required-skus last-rebuild
     */
    public function last_rebuild(): void {
        if (!$this->rebuild_service instanceof RequiredSkuRebuildService) {
            WP_CLI::error(__('Rebuild service not available.', 'quadica-purchasing'));
            return;
        }

        $timestamp = $this->rebuild_service->get_last_rebuild_time();

        if ($timestamp === 0) {
            WP_CLI::log(__('Required SKU rebuild has never been run.', 'quadica-purchasing'));
        } else {
            $date = wp_date('Y-m-d H:i:s', $timestamp);
            $ago = human_time_diff($timestamp, time());
            WP_CLI::log(sprintf(__('Last rebuild: %s (%s ago)', 'quadica-purchasing'), $date, $ago));
        }
    }
}
