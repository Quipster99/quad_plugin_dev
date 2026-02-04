<?php
/**
 * Main plugin class (Singleton)
 *
 * @package QuadicaPurchasingManagement
 * @since 1.0.0
 */

namespace QuadicaPurchasingManagement\Core;

use QuadicaPurchasingManagement\Admin\AdminManager;
use QuadicaPurchasingManagement\Modules\ModuleManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\Vendors\VendorServiceProvider;
use QuadicaPurchasingManagement\Services\CacheService;
use QuadicaPurchasingManagement\Services\CPTService;
use QuadicaPurchasingManagement\Services\DatabaseService;
use QuadicaPurchasingManagement\Services\LoggingService;
use QuadicaPurchasingManagement\Services\ValidationService;

/**
 * Basic plugin bootstrap for admin-only scaffold.
 */
class Plugin {
    /**
     * Singleton instance.
     */
    private static ?Plugin $instance = null;

    /**
     * Track whether init ran.
     */
    private bool $initialized = false;

    /**
     * Admin manager placeholder.
     */
    private ?AdminManager $admin_manager = null;

    /**
     * Module manager placeholder.
     */
    private ?ModuleManager $module_manager = null;

    /**
     * Simple service container.
     *
     * @var array<string, object>
     */
    private array $services = [];

    /**
     * Retrieve the singleton instance.
     */
    public static function get_instance(): Plugin {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Kick off plugin hooks.
     */
    public function init(): void {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        if (is_admin()) {
            $this->ensure_post_type_migration();
        }

        $this->register_services();

        $this->module_manager = new ModuleManager();
        $this->module_manager->init_modules();

        if (is_admin()) {
            $this->admin_manager = new AdminManager($this->module_manager);
            $this->admin_manager->init();

            // Make AdminManager globally accessible for cache invalidation
            global $qpm_admin_manager;
            $qpm_admin_manager = $this->admin_manager;
        }
    }

    private function __construct() {}

    /**
     * Prevent cloning.
     */
    private function __clone() {}

    /**
     * Prevent unserialising the singleton.
     */
    public function __wakeup() {
        throw new \RuntimeException('Cannot unserialize singleton');
    }

    /**
     * Expose registered services.
     */
    public function get_services(): array {
        return $this->services;
    }

    /**
     * Fetch a service by key.
     */
    public function get_service(string $key): ?object {
        return $this->services[$key] ?? null;
    }

    /**
     * Instantiate the core services for the scaffold.
     */
    private function register_services(): void {
        if (!empty($this->services)) {
            return;
        }

        $cache = new CacheService();
        $logging = new LoggingService();

        $this->services = [
            'validation' => new ValidationService(),
            'logging' => $logging,
            'cache' => $cache,
            'cpt' => new CPTService(),
            'database' => new DatabaseService(),
        ];

        $vendor_provider = new VendorServiceProvider($logging);
        $vendor_provider->register_hooks();
        $this->services['vendor_provider'] = $vendor_provider;
        $this->services['vendor_availability'] = $vendor_provider->get_availability_service();
        $this->services['vendor_credentials'] = $vendor_provider->get_credentials_manager();
    }

    /**
     * Ensure legacy CPT slugs are migrated even on plugin updates.
     */
    private function ensure_post_type_migration(): void {
        if ((bool) get_option('qpm_quad_slug_migration_complete', false)) {
            return;
        }

        ActivationHelper::migrate_post_types(ActivationHelper::get_legacy_post_type_migrations());

        global $wpdb;
        $legacy_map = ActivationHelper::get_legacy_post_type_migrations();

        if (empty($legacy_map)) {
            update_option('qpm_quad_slug_migration_complete', 1);
            return;
        }

        $placeholders = implode(',', array_fill(0, count($legacy_map), '%s'));
        $sql = "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ($placeholders)";
        $remaining = (int) $wpdb->get_var($wpdb->prepare($sql, ...array_keys($legacy_map)));

        if ($remaining === 0) {
            update_option('qpm_quad_slug_migration_complete', 1);
            return;
        }

        ActivationHelper::log_activation_step(
            'cpt_migration_runtime',
            false,
            sprintf('Legacy CPT posts remaining: %d', $remaining)
        );
    }
}
