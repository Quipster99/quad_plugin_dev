<?php
/**
 * Immutable value object describing reorder evaluation results.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

class ReorderAssessment {
    private bool $needs_reorder;

    private int $recommended_quantity;

    /**
     * Normalised metric values used during the assessment.
     *
     * @var array<string, int>
     */
    private array $metrics;

    /**
     * Truth table for gating conditions.
     *
     * @var array<string, bool>
     */
    private array $conditions;

    /**
     * Contextual information about the evaluated SKU.
     *
     * @var array<string, mixed>
     */
    private array $context;

    /**
     * Additional diagnostic notes captured during evaluation.
     *
     * @var array<int, string>
     */
    private array $notes;

    /**
     * @param array<string, int>   $metrics
     * @param array<string, bool>  $conditions
     * @param array<string, mixed> $context
     * @param array<int, string>   $notes
     */
    public function __construct(
        bool $needs_reorder,
        int $recommended_quantity,
        array $metrics,
        array $conditions,
        array $context,
        array $notes = []
    ) {
        $this->needs_reorder = $needs_reorder;
        $this->recommended_quantity = max(0, $recommended_quantity);
        $this->metrics = $metrics;
        $this->conditions = $conditions;
        $this->context = $context;
        $this->notes = $notes;
    }

    public function needs_reorder(): bool {
        return $this->needs_reorder;
    }

    public function get_recommended_quantity(): int {
        return $this->recommended_quantity;
    }

    /**
     * @return array<string, int>
     */
    public function get_metrics(): array {
        return $this->metrics;
    }

    /**
     * @return array<string, bool>
     */
    public function get_conditions(): array {
        return $this->conditions;
    }

    /**
     * @return array<string, mixed>
     */
    public function get_context(): array {
        return $this->context;
    }

    /**
     * @return array<int, string>
     */
    public function get_notes(): array {
        return $this->notes;
    }

    public function get_vendor(): string {
        return isset($this->context['vendor']) ? (string) $this->context['vendor'] : '';
    }

    public function should_include_on_po(): bool {
        return !empty($this->context['include_on_po']);
    }

    public function get_product_description(): string {
        return isset($this->context['product_description']) ? (string) $this->context['product_description'] : '';
    }

    public function get_vendor_sku(): string {
        return isset($this->context['vendor_sku']) ? (string) $this->context['vendor_sku'] : '';
    }

    public function get_vendor_price(): ?float {
        if (!isset($this->context['vendor_price'])) {
            return null;
        }

        $price = $this->context['vendor_price'];
        if ($price === '' || $price === null) {
            return null;
        }

        if (!is_numeric($price)) {
            return null;
        }

        return (float) $price;
    }

    /**
     * Convert the assessment into an array that can be serialised or persisted.
     *
     * @return array<string, mixed>
     */
    public function to_array(): array {
        return [
            'needs_reorder' => $this->needs_reorder,
            'recommended_quantity' => $this->recommended_quantity,
            'metrics' => $this->metrics,
            'conditions' => $this->conditions,
            'context' => $this->context,
            'notes' => $this->notes,
        ];
    }
}
