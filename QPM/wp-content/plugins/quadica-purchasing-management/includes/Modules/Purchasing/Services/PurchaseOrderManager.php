<?php
/**
 * Coordinates purchase order candidate generation.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Modules\Purchasing\Services\CandidateRepository;
use QuadicaPurchasingManagement\Services\LoggingService;

class PurchaseOrderManager {
    private const OPTION_KEY = 'qpm_po_candidates_cache';

    private const REBUILD_HOOK = 'qpm_po_rebuild_candidates';

    /**
     * Service that keeps track of SKUs requiring replenishment.
     */
    private RequiredSkuManager $required_sku_manager;

    /**
     * Persists candidate summary posts so buyers can review demand.
     */
    private CandidateRepository $candidate_repository;

    /**
     * Optional logger for observability.
     */
    private ?LoggingService $logger;

    /**
     * Reorder assessment engine used to gate candidate creation.
     */
    private ReorderAssessmentService $assessment_service;

    /**
     * Compose the purchase order manager with its dependencies.
     */
    public function __construct(
        RequiredSkuManager $required_sku_manager,
        CandidateRepository $candidate_repository,
        ?LoggingService $logger = null,
        ?ReorderAssessmentService $assessment_service = null
    ) {
        $this->required_sku_manager = $required_sku_manager;
        $this->candidate_repository = $candidate_repository;
        $this->logger = $logger;
        $this->assessment_service = $assessment_service instanceof ReorderAssessmentService ? $assessment_service : new ReorderAssessmentService();
    }

    /**
     * Delegate to RequiredSkuManager to add a requirement back to the backlog.
     *
     * Used when restoring SKUs from deleted purchase orders.
     *
     * @param string $sku      The SKU to add.
     * @param int    $quantity The quantity required.
     * @param array  $context  Optional context for logging/tracking.
     */
    public function add_requirement(string $sku, int $quantity, array $context = []): void {
        $this->required_sku_manager->add_requirement($sku, $quantity, $context);
    }

    /**
     * Batch add requirements for multiple SKUs.
     *
     * More efficient than calling add_requirement() in a loop - dispatches
     * a single backlog update event for all SKUs at the end.
     *
     * @param array<int, array{sku: string, quantity: int}> $items Array of SKU/quantity pairs.
     * @param array $context Optional context for logging/tracking.
     */
    public function add_requirements_batch(array $items, array $context = []): void {
        $this->required_sku_manager->add_requirements_batch($items, $context);
    }

    /**
     * Register hooks that keep the candidate cache in sync with backlog changes.
     *
     * @see https://developer.woocommerce.com/docs/action-scheduler/
     * @see https://developer.wordpress.org/reference/hooks/init/
     */
    public function register_hooks(): void {
        add_action('qpm_required_sku_backlog_updated', [$this, 'handle_backlog_updated'], 10, 2);
        add_action('init', [$this, 'ensure_rebuild_schedule']);
        add_action(self::REBUILD_HOOK, [$this, 'rebuild_from_backlog']);
    }

    /**
     * Rebuild the candidate list whenever the required SKU backlog changes.
     *
     * @param mixed $backlog      Backlog data provided by the triggering hook.
     * @param array $changed_skus Optional list of specific SKUs that changed. Empty triggers full rebuild.
     */
    public function handle_backlog_updated($backlog, array $changed_skus = []): void {
        if (!is_array($backlog)) {
            $backlog = $this->required_sku_manager->get_backlog();
        }

        // If specific SKUs changed, only rebuild those candidates (targeted rebuild)
        if (!empty($changed_skus)) {
            $this->rebuild_candidates_for_skus($backlog, $changed_skus);
            return;
        }

        // Full rebuild when no specific SKUs provided
        $this->rebuild_candidates($backlog, 'event');
    }

    /**
     * Ensure a recurring job exists to refresh candidates.
     *
     * @see https://developer.wordpress.org/reference/functions/wp_schedule_event/
     */
    public function ensure_rebuild_schedule(): void {
        if (function_exists('as_has_scheduled_action') && function_exists('as_schedule_recurring_action')) {
            if (!as_has_scheduled_action(self::REBUILD_HOOK)) {
                as_schedule_recurring_action(time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::REBUILD_HOOK);
            }
            return;
        }

        if (!wp_next_scheduled(self::REBUILD_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::REBUILD_HOOK);
        }
    }

    /**
     * Trigger a rebuild using the latest backlog snapshot.
     */
    public function rebuild_from_backlog(string $trigger = 'scheduled'): void {
        $this->rebuild_candidates($this->required_sku_manager->get_backlog(), $trigger);
    }

    /**
     * Rebuild candidates for specific SKUs only (targeted rebuild).
     *
     * This is much faster than a full rebuild when only a few SKUs changed.
     * It does NOT purge missing candidates since we're not doing a full scan.
     *
     * @param array<string, array<string, mixed>> $backlog      Full backlog data.
     * @param array<string>                       $changed_skus SKUs to rebuild.
     */
    private function rebuild_candidates_for_skus(array $backlog, array $changed_skus): void {
        $timestamp = $this->timestamp();

        // Normalise the changed SKUs for comparison
        $target_skus = [];
        foreach ($changed_skus as $sku) {
            $normalised = $this->normalise_sku((string) $sku);
            if ($normalised !== '') {
                $target_skus[strtolower($normalised)] = $normalised;
            }
        }

        if (empty($target_skus)) {
            return;
        }

        $processed = 0;
        $updated = 0;
        $assignments = [];

        foreach ($backlog as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $sku = $this->normalise_sku($entry['sku'] ?? '');
            if ($sku === '') {
                continue;
            }

            // Skip SKUs that aren't in our target list
            if (!isset($target_skus[strtolower($sku)])) {
                continue;
            }

            $processed++;
            $required = max(0, (int) ($entry['required_quantity'] ?? 0));

            $assessment = $this->assessment_service->assess(array_merge($entry, [
                'sku' => $sku,
                'required_quantity' => $required,
            ]));

            $this->debug_reorder_assessment($sku, $assessment);

            if (!$assessment->needs_reorder()) {
                // SKU no longer needs reorder - delete existing candidate if any
                $this->candidate_repository->delete_candidate_by_sku($sku);
                continue;
            }

            $recommended = $assessment->get_recommended_quantity();
            if ($recommended <= 0) {
                $this->candidate_repository->delete_candidate_by_sku($sku);
                continue;
            }

            $priority = $this->calculate_priority($recommended);
            $vendor = $assessment->get_vendor();

            $candidate = [
                'sku' => $sku,
                'required_quantity' => $recommended,
                'priority' => $priority,
                'po_candidate_id' => $entry['po_candidate_id'] ?? null,
                'vendor' => $vendor !== '' ? $vendor : 'manual',
                'vendor_sku' => $assessment->get_vendor_sku(),
                'product_description' => $assessment->get_product_description(),
                'include_on_po' => $assessment->should_include_on_po(),
                'assessment' => $assessment->to_array(),
            ];

            $vendor_price = $assessment->get_vendor_price();
            if ($vendor_price !== null) {
                $candidate['vendor_price'] = round((float) $vendor_price, 4);
                $candidate['line_total'] = round((float) $candidate['vendor_price'] * $recommended, 4);
            }

            $summary = [
                'generated_at' => $timestamp,
                'priority' => $priority,
                'required_qty' => $recommended,
            ];

            $history = $this->find_last_purchase_order_stats($sku);
            if ($history['last_po_qty'] !== null) {
                $summary['last_po_qty'] = $history['last_po_qty'];
            }
            if ($history['last_po_date'] !== null) {
                $summary['last_po_date'] = $history['last_po_date'];
            }

            $post_id = $this->candidate_repository->upsert_candidate($candidate, $summary);
            if ($post_id > 0) {
                $assignments[strtolower($sku)] = $post_id;
                $updated++;
            }
        }

        // Update candidate links for the affected SKUs only
        if (!empty($assignments)) {
            $this->required_sku_manager->refresh_candidate_links($assignments);
        }

        $this->log_event('candidates_updated_targeted', [
            'generated_at' => $timestamp,
            'target_skus' => array_values($target_skus),
            'processed' => $processed,
            'updated' => $updated,
        ]);
    }

    /**
     * Rebuild candidate cache and emit structured events for downstream automation.
     *
     * @param array<string, array<string, mixed>> $backlog
     */
    public function rebuild_candidates(array $backlog, string $trigger = 'automatic'): void {
        $timestamp = $this->timestamp();
        $candidates = [];

        $processed = 0;
        $created = 0;

        $linked_skus = [];

        foreach ($backlog as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $sku = $this->normalise_sku($entry['sku'] ?? '');
            if ($sku === '') {
                continue;
            }

            $required = max(0, (int) ($entry['required_quantity'] ?? 0));
            $processed++;

            $assessment = $this->assessment_service->assess(array_merge($entry, [
                'sku' => $sku,
                'required_quantity' => $required,
            ]));

            $this->debug_reorder_assessment($sku, $assessment);

            if (!$assessment->needs_reorder()) {
                continue;
            }

            $recommended = $assessment->get_recommended_quantity();
            if ($recommended <= 0) {
                continue;
            }

            $priority = $this->calculate_priority($recommended);

            $vendor = $assessment->get_vendor();
            $candidate = [
                'sku' => $sku,
                'required_quantity' => $recommended,
                'priority' => $priority,
                'po_candidate_id' => $entry['po_candidate_id'] ?? null,
                'vendor' => $vendor !== '' ? $vendor : 'manual',
                'vendor_sku' => $assessment->get_vendor_sku(),
                'product_description' => $assessment->get_product_description(),
                'include_on_po' => $assessment->should_include_on_po(),
                'assessment' => $assessment->to_array(),
            ];

            $vendor_price = $assessment->get_vendor_price();
            if ($vendor_price !== null) {
                $candidate['vendor_price'] = round((float) $vendor_price, 4);
                $candidate['line_total'] = round((float) $candidate['vendor_price'] * $recommended, 4);
            }

            $candidates[$sku] = $candidate;
            $created++;
        }

        if (!empty($candidates)) {
            uasort($candidates, static function (array $a, array $b): int {
                return ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0);
            });
        }

        $payload = [
            'generated_at' => $timestamp,
            'items' => array_values($candidates),
            'processed' => $processed,
            'created' => count($candidates),
            'skipped' => max(0, $processed - count($candidates)),
        ];

        update_option(self::OPTION_KEY, $payload, false);
        $persisted = $this->persist_candidates($candidates, $timestamp);

        $summary = [
            'generated_at' => $timestamp,
            'processed' => $processed,
            'created' => count($persisted),
            'trigger' => $trigger,
            'skus' => array_keys($persisted),
        ];

        update_option('qpm_po_candidates_last_run', $summary, false);

        $this->log_event('candidates_rebuilt', [
            'generated_at' => $timestamp,
            'count' => count($candidates),
            'skus' => array_keys($persisted),
            'processed' => $processed,
        ]);

        do_action('qpm_po_candidates_rebuilt', $persisted, $payload);

        if ($processed > 0 && empty($candidates)) {
            do_action('qpm_po_candidates_empty', $timestamp, $processed);
        }
    }

    /**
     * Fetch the flattened candidate cache for display.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_cached_candidates(): array {
        $cache = get_option(self::OPTION_KEY, []);
        if (!is_array($cache)) {
            return [];
        }

        return isset($cache['items']) && is_array($cache['items']) ? $cache['items'] : [];
    }

    /**
     * Mark a candidate as generated and emit an automation event.
     *
     * Reduces the Required SKU backlog by the generated quantity (not clears entirely).
     * This allows partial generation - if backlog is 30 and you generate 15,
     * the remaining 15 stays in the backlog for future candidates.
     *
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $context
     */
    public function mark_candidate_generated(array $candidate, array $context = []): void {
        $sku = $this->normalise_sku($candidate['sku'] ?? '');
        if ($sku === '') {
            return;
        }

        // Get the quantity that was actually generated/put on PO
        $generated_qty = max(0, (int) ($candidate['order_qty'] ?? $candidate['required_quantity'] ?? 0));

        $payload = [
            'sku' => $sku,
            'generated_at' => $this->timestamp(),
            'required_quantity' => $generated_qty,
            'po_number' => sanitize_text_field($context['po_number'] ?? ''),
            'notes' => isset($context['notes']) ? sanitize_text_field((string) $context['notes']) : '',
        ];

        $this->log_event('po_generated', $payload);
        do_action('qpm_po_generated', $payload, $candidate, $context);

        $this->remove_candidate_from_cache($sku);

        // Reduce backlog by generated quantity (don't clear entirely)
        // This preserves any remaining requirement for future candidates
        if ($generated_qty > 0) {
            $this->required_sku_manager->reduce_requirement($sku, $generated_qty, [
                'reason' => 'po_generated',
                'po_number' => $payload['po_number'],
            ]);
        }
    }

    /**
     * Clear the required quantity for a SKU (sets to zero, preserves post).
     */
    public function clear_requirement_for_sku(string $sku): void {
        $sku = $this->normalise_sku($sku);
        if ($sku === '') {
            return;
        }

        $this->required_sku_manager->clear_requirement($sku);
    }

    /**
     * Remove a SKU from the cached candidate store once a PO is generated.
     */
    private function remove_candidate_from_cache(string $sku): void {
        $cache = get_option(self::OPTION_KEY, []);
        if (!is_array($cache) || empty($cache['items']) || !is_array($cache['items'])) {
            return;
        }

        $updated = [];
        foreach ($cache['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }

            if ($this->normalise_sku($item['sku'] ?? '') === $sku) {
                continue;
            }

            $updated[] = $item;
        }

        $cache['items'] = $updated;
        update_option(self::OPTION_KEY, $cache, false);
    }

    /**
     * Derive a priority score so purchasing can sort candidates by urgency.
     */
    private function calculate_priority(int $required): int {
        return $required;
    }

    /**
     * Normalise and sanitise SKU strings.
     */
    private function normalise_sku(string $sku): string {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return sanitize_text_field($sku);
    }

    /**
     * Provide consistent UTC timestamps for persistence and logging.
     */
    private function timestamp(): int {
        return (int) current_time('timestamp', true);
    }

    /**
     * Emit structured logs for observability while also exposing WP hooks.
     */
    private function log_event(string $event, array $payload): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info(sprintf('PO[%s] %s', $event, (string) \wp_json_encode($payload)));
        }

        do_action('qpm_po_event', $event, $payload);
    }

    private function debug_reorder_assessment(string $sku, ReorderAssessment $assessment): void {
        if (!$this->logger instanceof LoggingService) {
            return;
        }

        $payload = [
            'sku' => $sku,
            'needs_reorder' => $assessment->needs_reorder(),
            'recommended' => $assessment->get_recommended_quantity(),
            'metrics' => $assessment->get_metrics(),
            'conditions' => $assessment->get_conditions(),
            'notes' => $assessment->get_notes(),
        ];

        $context = $assessment->get_context();
        if (!empty($context)) {
            $payload['context'] = [
                'vendor' => $assessment->get_vendor(),
                'include_on_po' => $assessment->should_include_on_po(),
                'product_description' => $assessment->get_product_description(),
                'missing_meta' => isset($context['missing_meta']) ? $context['missing_meta'] : [],
            ];
        }

        $this->logger->info(sprintf('PO[reorder_assessment] %s', (string) \wp_json_encode($payload)));
    }

    /**
     * Persist each candidate as a standalone CPT entry and maintain SKU links.
     *
     * @param array<string, array<string, mixed>> $candidates
     *
     * @return array<string, array<string, mixed>>
     */
    private function persist_candidates(array $candidates, int $timestamp): array {
        $persisted = [];
        $assignments = [];
        $active_skus = [];

        foreach ($candidates as $candidate) {
            $include = apply_filters('qpm_po_candidate_include', true, $candidate);
            if (!$include) {
                continue;
            }

            $sku = $this->normalise_sku($candidate['sku'] ?? '');
            if ($sku === '') {
                continue;
            }

            $summary = [
                'generated_at' => $timestamp,
                'priority' => (int) ($candidate['priority'] ?? 0),
                'required_qty' => (int) ($candidate['required_quantity'] ?? 0),
            ];

            $history = $this->find_last_purchase_order_stats($sku);
            if ($history['last_po_qty'] !== null) {
                $summary['last_po_qty'] = $history['last_po_qty'];
            }
            if ($history['last_po_date'] !== null) {
                $summary['last_po_date'] = $history['last_po_date'];
            }

            $post_id = $this->candidate_repository->upsert_candidate($candidate, $summary);
            if ($post_id <= 0) {
                continue;
            }

            $persisted[$sku] = [
                'post_id' => $post_id,
                'candidate' => $candidate,
                'summary' => $summary,
            ];

            $assignments[strtolower($sku)] = $post_id;
            $active_skus[] = $sku;
        }

        $this->candidate_repository->purge_missing($active_skus);
        $this->required_sku_manager->refresh_candidate_links($assignments);

        return $persisted;
    }

    /**
     * Locate the most recent purchase order quantity/date for the provided SKU.
     *
     * @return array{last_po_qty: int|null, last_po_date: string|null}
     */
    private function find_last_purchase_order_stats(string $sku): array {
        $sku = $this->normalise_sku($sku);
        if ($sku === '') {
            return ['last_po_qty' => null, 'last_po_date' => null];
        }

        $posts = get_posts([
            'post_type'      => 'quad_purchase_order',
            'post_status'    => ['publish'],
            'numberposts'    => 20,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'fields'         => 'ids',
        ]);

        foreach ($posts as $post_id) {
            $items = get_post_meta($post_id, '_qpm_po_items', true);
            if (!is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $item_sku = $this->normalise_sku((string) ($item['sku'] ?? ''));
                if ($item_sku === '' || strcasecmp($item_sku, $sku) !== 0) {
                    continue;
                }

                $quantity = (int) ($item['order_qty'] ?? $item['quantity'] ?? $item['required_quantity'] ?? 0);
                $date = get_the_date('Y-m-d', $post_id);

                return [
                    'last_po_qty' => $quantity,
                    'last_po_date' => $date ?: null,
                ];
            }
        }

        return ['last_po_qty' => null, 'last_po_date' => null];
    }
}
