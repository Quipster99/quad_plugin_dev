<?php
/**
 * Contract for individual BOM generation strategies.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Strategies;

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationContext;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationResult;

interface BOMGenerationStrategyInterface {
    /**
     * Determine if the strategy supports the provided context.
     */
    public function supports(BOMGenerationContext $context): bool;

    /**
     * Execute generation logic.
     */
    public function generate(BOMGenerationContext $context): BOMGenerationResult;

    /**
     * Strategies can expose a stable name for logging and telemetry.
     */
    public function get_name(): string;
}
