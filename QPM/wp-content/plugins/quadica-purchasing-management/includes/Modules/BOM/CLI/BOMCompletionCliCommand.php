<?php
/**
 * WP-CLI command for managing BOM completion status.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\CLI;

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMCompletionHelper;
use WP_CLI;
use WP_CLI_Command;

class BOMCompletionCliCommand extends WP_CLI_Command {
    private BOMCompletionHelper $helper;

    public function __construct(BOMCompletionHelper $helper) {
        $this->helper = $helper;
    }

    /**
     * Backfill _qpm_bom_incomplete meta for existing BOMs.
     *
     * Syncs the _qpm_bom_incomplete meta with the canonical computed value based on:
     * - ACF is_incomplete field
     * - Component/LED counts (0 both = incomplete)
     * - Missing parts meta
     *
     * ## OPTIONS
     *
     * [--dry-run]
     * : Preview changes without modifying any data.
     *
     * [--batch-size=<size>]
     * : Number of BOMs to process per batch. Default: 200.
     *
     * ## EXAMPLES
     *
     *     # Preview changes without modifying data
     *     wp quadica bom backfill-completion --dry-run
     *
     *     # Run backfill with default batch size
     *     wp quadica bom backfill-completion
     *
     *     # Run with smaller batch size
     *     wp quadica bom backfill-completion --batch-size=50
     *
     * @subcommand backfill-completion
     */
    public function backfill_completion(array $args, array $assoc_args): void {
        $dry_run = WP_CLI\Utils\get_flag_value($assoc_args, 'dry-run', false);
        $batch_size = (int) ($assoc_args['batch-size'] ?? 200);

        if ($batch_size < 1) {
            $batch_size = 200;
        }

        $start_time = microtime(true);

        WP_CLI::log(sprintf(
            'Starting BOM completion backfill%s (batch size: %d)',
            $dry_run ? ' [DRY RUN]' : '',
            $batch_size
        ));

        // Get total count
        $total = $this->get_total_bom_count();
        WP_CLI::log(sprintf('Found %d order BOMs to process.', $total));

        if ($total === 0) {
            WP_CLI::success('No BOMs to process.');
            return;
        }

        $offset = 0;
        $processed = 0;
        $changed = 0;
        $to_complete = 0;
        $to_incomplete = 0;
        $errors = 0;

        // Create progress bar
        $progress = WP_CLI\Utils\make_progress_bar('Processing BOMs', $total);

        while ($offset < $total) {
            $bom_ids = $this->get_bom_batch($batch_size, $offset);

            if (empty($bom_ids)) {
                break;
            }

            foreach ($bom_ids as $bom_id) {
                $result = $this->process_bom($bom_id, $dry_run);

                if ($result === null) {
                    $errors++;
                } elseif ($result['changed']) {
                    $changed++;
                    if ($result['current'] === 0) {
                        $to_complete++;
                    } else {
                        $to_incomplete++;
                    }
                }

                $processed++;
                $progress->tick();
            }

            $offset += $batch_size;

            // Clear object cache between batches to avoid memory buildup
            wp_cache_flush();
        }

        $progress->finish();

        $elapsed = round(microtime(true) - $start_time, 2);

        WP_CLI::log('');
        WP_CLI::log('--- Summary ---');
        WP_CLI::log(sprintf('Total BOMs processed: %d', $processed));
        WP_CLI::log(sprintf('Status changes: %d', $changed));
        WP_CLI::log(sprintf('  → Marked complete: %d', $to_complete));
        WP_CLI::log(sprintf('  → Marked incomplete: %d', $to_incomplete));
        WP_CLI::log(sprintf('Errors: %d', $errors));
        WP_CLI::log(sprintf('Runtime: %s seconds', $elapsed));

        if ($dry_run) {
            WP_CLI::warning('Dry run complete. No changes were made. Run without --dry-run to apply changes.');
        } else {
            WP_CLI::success('Backfill complete.');
        }
    }

    /**
     * Show completion status for a specific BOM.
     *
     * ## OPTIONS
     *
     * <bom_id>
     * : The BOM post ID to inspect.
     *
     * ## EXAMPLES
     *
     *     wp quadica bom status 12345
     *
     * @subcommand status
     */
    public function status(array $args, array $assoc_args): void {
        $bom_id = (int) ($args[0] ?? 0);

        if ($bom_id <= 0) {
            WP_CLI::error('Please provide a valid BOM ID.');
            return;
        }

        $post = get_post($bom_id);
        if (!$post || $post->post_type !== 'quad_order_bom') {
            WP_CLI::error(sprintf('BOM %d not found or is not a quad_order_bom.', $bom_id));
            return;
        }

        // Get current values
        $acf_value = function_exists('get_field') ? get_field('is_incomplete', $bom_id) : null;
        $meta_value = get_post_meta($bom_id, '_qpm_bom_incomplete', true);
        $previous_value = get_post_meta($bom_id, '_qpm_bom_incomplete_prev', true);
        $missing_parts = get_post_meta($bom_id, '_missing_parts', true);
        $computed = $this->helper->compute_is_incomplete($bom_id);

        // Get component/LED counts
        $components = function_exists('get_field') ? get_field('non_led_components', $bom_id) : [];
        $leds = function_exists('get_field') ? get_field('leds_and_positions', $bom_id) : [];
        $component_count = is_array($components) ? count($components) : 0;
        $led_count = is_array($leds) ? count($leds) : 0;

        WP_CLI::log('');
        WP_CLI::log(sprintf('--- BOM #%d Status ---', $bom_id));
        WP_CLI::log(sprintf('Title: %s', $post->post_title));
        WP_CLI::log('');
        WP_CLI::log('ACF is_incomplete field: ' . var_export($acf_value, true));
        WP_CLI::log('_qpm_bom_incomplete meta: ' . var_export($meta_value, true));
        WP_CLI::log('_qpm_bom_incomplete_prev meta: ' . var_export($previous_value, true));
        WP_CLI::log('_missing_parts meta: ' . (is_array($missing_parts) && !empty($missing_parts) ? implode(', ', $missing_parts) : '(none)'));
        WP_CLI::log('');
        WP_CLI::log(sprintf('Component rows: %d', $component_count));
        WP_CLI::log(sprintf('LED rows: %d', $led_count));
        WP_CLI::log('');
        WP_CLI::log(sprintf('Computed incomplete status: %s', $computed ? 'INCOMPLETE' : 'COMPLETE'));
        WP_CLI::log(sprintf('Current _qpm_bom_incomplete matches computed: %s', ((bool) $meta_value === $computed) ? 'YES' : 'NO'));
    }

    /**
     * Get total count of order BOMs.
     *
     * @return int
     */
    private function get_total_bom_count(): int {
        $query = new \WP_Query([
            'post_type'      => 'quad_order_bom',
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ]);

        return (int) $query->found_posts;
    }

    /**
     * Get a batch of BOM IDs.
     *
     * @param int $batch_size Number of BOMs per batch.
     * @param int $offset Offset for pagination.
     *
     * @return int[]
     */
    private function get_bom_batch(int $batch_size, int $offset): array {
        $query = new \WP_Query([
            'post_type'      => 'quad_order_bom',
            'post_status'    => 'any',
            'posts_per_page' => $batch_size,
            'offset'         => $offset,
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'fields'         => 'ids',
        ]);

        return array_map('intval', $query->posts);
    }

    /**
     * Process a single BOM for backfill.
     *
     * @param int  $bom_id  BOM post ID.
     * @param bool $dry_run Whether to skip actual updates.
     *
     * @return array{changed: bool, previous: int, current: int}|null Null on error.
     */
    private function process_bom(int $bom_id, bool $dry_run): ?array {
        if ($dry_run) {
            // Compute what would change without modifying
            $previous = (int) get_post_meta($bom_id, '_qpm_bom_incomplete', true);
            $computed = $this->helper->compute_is_incomplete($bom_id);
            $current = $computed ? 1 : 0;

            return [
                'changed'  => $previous !== $current,
                'previous' => $previous,
                'current'  => $current,
            ];
        }

        return $this->helper->sync_completion_meta($bom_id);
    }
}
