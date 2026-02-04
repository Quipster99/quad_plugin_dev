<?php
/**
 * WP-CLI commands for purchase order workflows.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\CLI;

use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\PurchaseOrderWorkflow;
use WP_CLI;
use WP_CLI_Command;

class PurchaseOrderCliCommand extends WP_CLI_Command {
    private PurchaseOrderManager $manager;

    private PurchaseOrderWorkflow $workflow;

    public function __construct(PurchaseOrderManager $manager, PurchaseOrderWorkflow $workflow) {
        $this->manager = $manager;
        $this->workflow = $workflow;
    }

    /**
     * Rebuild purchase order candidates immediately.
     *
     * ## EXAMPLES
     *
     *     wp quadica purchasing po rebuild
     */
    public function rebuild(): void {
        $this->manager->rebuild_from_backlog('cli');
        WP_CLI::success(__('Purchase order candidates rebuilt.', 'quadica-purchasing'));
    }

    /**
     * Generate a purchase order from a candidate group.
     *
     * ## OPTIONS
     *
     * <candidate>
     * : Candidate post ID (quad_po_candidate).
     */
    public function generate(array $args): void {
        $candidate_id = (int) ($args[0] ?? 0);
        if ($candidate_id <= 0) {
            WP_CLI::error(__('Candidate ID is required.', 'quadica-purchasing'));
        }

        $po_id = $this->workflow->generate_from_candidate($candidate_id);
        if ($po_id <= 0) {
            WP_CLI::error(__('Failed to generate purchase order.', 'quadica-purchasing'));
        }

        WP_CLI::success(sprintf(__('Purchase order %d created.', 'quadica-purchasing'), $po_id));
    }

    /**
     * Record received quantities against a purchase order.
     *
     * ## OPTIONS
     *
     * --po=<id>
     * : Purchase order post ID.
     *
     * --items=<json>
     * : JSON array of receipt data, e.g. '[{"sku":"ABC-123","quantity":5}]'
     */
    public function receive(array $args, array $assoc_args): void {
        $po_id = isset($assoc_args['po']) ? (int) $assoc_args['po'] : 0;
        if ($po_id <= 0) {
            WP_CLI::error(__('Purchase order ID is required.', 'quadica-purchasing'));
        }

        $items = [];
        if (!empty($assoc_args['items'])) {
            $decoded = json_decode((string) $assoc_args['items'], true);
            if (is_array($decoded)) {
                $items = $decoded;
            }
        }

        if (empty($items)) {
            WP_CLI::error(__('Items payload is required.', 'quadica-purchasing'));
        }

        $this->workflow->receive_items($po_id, $items);
        WP_CLI::success(__('Purchase order receipt recorded.', 'quadica-purchasing'));
    }
}
