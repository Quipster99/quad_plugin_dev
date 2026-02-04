<?php
/**
 * Module Interface
 *
 * @package QuadicaPurchasingManagement
 * @subpackage Interfaces
 * @since 1.0.0
 */

namespace QuadicaPurchasingManagement\Interfaces;

/**
 * Interface for plugin modules
 */
interface ModuleInterface {
    /**
     * Initialize the module
     *
     * @return void
     */
    public function init(): void;

    /**
     * Get module identifier
     *
     * @return string
     */
    public function get_id(): string;

    /**
     * Get module name
     *
     * @return string
     */
    public function get_name(): string;

    /**
     * Get module description
     *
     * @return string
     */
    public function get_description(): string;

    /**
     * Check if module is enabled
     *
     * @return bool
     */
    public function is_enabled(): bool;

    /**
     * Get module dependencies
     *
     * @return array
     */
    public function get_dependencies(): array;

    /**
     * Get module version
     *
     * @return string
     */
    public function get_version(): string;
}