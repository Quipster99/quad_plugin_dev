<?php
/**
 * Primary orchestrator for generating order Bill of Materials posts.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use QuadicaPurchasingManagement\Modules\BOM\Strategies\BOMGenerationStrategyInterface;
use QuadicaPurchasingManagement\Services\LoggingService;

class BOMGenerator {
    /**
     * @var array<int, array{priority:int, strategy:BOMGenerationStrategyInterface}>
     */
    private array $strategies = [];

    private ?LoggingService $logger;

    public function __construct(
        array $strategies = [],
        ?LoggingService $logger = null
    ) {
        $this->logger = $logger;

        foreach ($strategies as $entry) {
            if ($entry instanceof BOMGenerationStrategyInterface) {
                $this->add_strategy($entry);
                continue;
            }

            if (is_array($entry) && isset($entry['strategy']) && $entry['strategy'] instanceof BOMGenerationStrategyInterface) {
                $priority = isset($entry['priority']) ? (int) $entry['priority'] : 10;
                $this->add_strategy($entry['strategy'], $priority);
            }
        }
    }

    public function add_strategy(BOMGenerationStrategyInterface $strategy, int $priority = 10): void {
        $this->strategies[] = [
            'priority' => $priority,
            'strategy' => $strategy,
        ];

        usort($this->strategies, static function (array $a, array $b): int {
            return $a['priority'] <=> $b['priority'];
        });
    }

    public function build_context(
        \WC_Order $order,
        int $order_item_id,
        array $order_item_data = [],
        ?int $existing_bom_id = null,
        bool $force_regeneration = false
    ): BOMGenerationContext {
        return new BOMGenerationContext(
            $order,
            $order_item_id,
            $order_item_data,
            $existing_bom_id,
            $force_regeneration
        );
    }

    public function generate(BOMGenerationContext $context): BOMGenerationResult {
        foreach ($this->strategies as $entry) {
            $strategy = $entry['strategy'];

            if (!$strategy->supports($context)) {
                continue;
            }

            $result = $strategy->generate($context);

            if ($this->logger instanceof LoggingService) {
                $message = sprintf(
                    'BOM generation via strategy "%s" for order %d (item %d). Placeholder: %s',
                    $strategy->get_name(),
                    $context->get_order()->get_id(),
                    $context->get_order_item_id(),
                    $result->is_placeholder() ? 'yes' : 'no'
                );

                $meta = $result->get_meta();
                if (!empty($meta)) {
                    $message .= ' | meta=' . wp_json_encode($meta);
                }

                $this->logger->info($message);
            }

            return $result;
        }

        if ($this->logger instanceof LoggingService) {
            $this->logger->warn(
                sprintf(
                    'No BOM generation strategies were able to handle order %d (item %d).',
                    $context->get_order()->get_id(),
                    $context->get_order_item_id()
                )
            );
        }

        return new BOMGenerationResult(null, false, true, ['No available strategy could build the BOM.']);
    }
}
