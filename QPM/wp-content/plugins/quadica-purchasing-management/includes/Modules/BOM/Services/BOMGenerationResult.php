<?php
/**
 * Result container returned by BOM generation strategies.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

class BOMGenerationResult {
    private ?int $bom_post_id;

    private bool $is_new_record;

    private bool $is_placeholder;

    /**
     * Collection of warnings that should surface in admin notices or logs.
     *
     * @var array<int, string>
     */
    private array $warnings;

    /**
     * Structured metadata describing actions performed during generation.
     *
     * @var array<string, mixed>
     */
    private array $meta;

    public function __construct(
        ?int $bom_post_id,
        bool $is_new_record,
        bool $is_placeholder = false,
        array $warnings = [],
        array $meta = []
    ) {
        $this->bom_post_id = $bom_post_id;
        $this->is_new_record = $is_new_record;
        $this->is_placeholder = $is_placeholder;
        $this->warnings = $warnings;
        $this->meta = $meta;
    }

    public function get_bom_post_id(): ?int {
        return $this->bom_post_id;
    }

    public function is_new_record(): bool {
        return $this->is_new_record;
    }

    public function is_placeholder(): bool {
        return $this->is_placeholder;
    }

    /**
     * @return array<int, string>
     */
    public function get_warnings(): array {
        return $this->warnings;
    }

    /**
     * @return array<string, mixed>
     */
    public function get_meta(): array {
        return $this->meta;
    }
}
