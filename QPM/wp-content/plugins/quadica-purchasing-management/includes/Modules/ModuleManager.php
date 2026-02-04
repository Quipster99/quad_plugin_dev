<?php
/**
 * Minimal module manager for the scaffold.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules;

use QuadicaPurchasingManagement\Interfaces\ModuleInterface;
use QuadicaPurchasingManagement\Modules\BOM\BOMModule;
use QuadicaPurchasingManagement\Modules\Organizations\OrganizationsModule;
use QuadicaPurchasingManagement\Modules\Purchasing\PurchasingModule;

class ModuleManager {
    /** @var ModuleInterface[] */
    private array $modules = [];

    public function __construct() {
        $this->register_module(new BOMModule());
        $this->register_module(new OrganizationsModule());
        $this->register_module(new PurchasingModule());
    }

    public function register_module(ModuleInterface $module): void {
        $this->modules[$module->get_id()] = $module;
        do_action('qpm_module_registered', $module);
    }

    public function init_modules(): void {
        $modules = $this->get_modules();

        do_action('qpm_before_modules_init', $modules);

        foreach ($modules as $module) {
            $module->init();
            do_action('qpm_module_initialized', $module);
        }

        do_action('qpm_after_modules_init', $modules);
    }

    /**
     * Simple accessor useful for diagnostics later on.
     */
    public function get_modules(): array {
        /** @var ModuleInterface[] $filtered */
        $filtered = apply_filters('qpm_modules', $this->modules);

        return $filtered;
    }
}
