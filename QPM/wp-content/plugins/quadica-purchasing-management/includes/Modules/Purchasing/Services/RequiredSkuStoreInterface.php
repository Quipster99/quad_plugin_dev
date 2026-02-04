<?php
/**
 * Persistence abstraction for required SKU records.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

interface RequiredSkuStoreInterface {
    /**
     * Locate an existing required SKU record.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $sku): ?array;

    /**
     * Persist the record and return the database identifier.
     *
     * @param array<string, mixed> $payload
     */
    public function save(array $payload): int;

    /**
     * @deprecated Use zero_quantity() instead for persistence model.
     */
    public function delete(string $sku): void;

    /**
     * Set the required quantity to zero without deleting the record.
     *
     * This preserves the Required SKU post for reorder assessment and audit trail.
     */
    public function zero_quantity(string $sku): void;

    /**
     * Retrieve all records indexed by SKU.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array;
}
