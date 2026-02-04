<?php
/**
 * Minimal module base class.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Core;

use QuadicaPurchasingManagement\Interfaces\ModuleInterface;
use QuadicaPurchasingManagement\Core\Plugin;
use Throwable;

abstract class ModuleBase implements ModuleInterface {
    protected string $id = '';
    protected string $name = '';
    protected string $description = '';
    protected bool $initialized = false;

    public function __construct() {
        $this->set_properties();
    }

    abstract protected function set_properties(): void;

    public function init(): void {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;

        if (method_exists($this, 'register_post_types')) {
            add_action('init', function () {
                try {
                    $this->register_post_types();
                } catch (Throwable $exception) {
                    $logger = Plugin::get_instance()->get_service('logging');
                    if ($logger instanceof \QuadicaPurchasingManagement\Services\LoggingService) {
                        $logger->error(
                            sprintf(
                                'Failed to register post types for module "%s": %s',
                                $this->get_id(),
                                $exception->getMessage()
                            )
                        );
                    }
                }
            });
        }
    }

    public function get_id(): string {
        return $this->id;
    }

    public function get_name(): string {
        return $this->name;
    }

    public function get_description(): string {
        return $this->description;
    }

    public function is_enabled(): bool {
        return true;
    }

    public function get_dependencies(): array {
        return [];
    }

    public function get_version(): string {
        return '1.0.0';
    }

    protected function make_labels(string $singular, string $plural): array {
        return [
            'name' => $plural,
            'singular_name' => $singular,
            'menu_name' => $plural,
            'name_admin_bar' => $singular,
            'add_new' => sprintf(__('Add New %s', 'quadica-purchasing'), $singular),
            'add_new_item' => sprintf(__('Add New %s', 'quadica-purchasing'), $singular),
            'edit_item' => sprintf(__('Edit %s', 'quadica-purchasing'), $singular),
            'new_item' => sprintf(__('New %s', 'quadica-purchasing'), $singular),
            'view_item' => sprintf(__('View %s', 'quadica-purchasing'), $singular),
            'search_items' => sprintf(__('Search %s', 'quadica-purchasing'), $plural),
            'not_found' => sprintf(__('No %s found', 'quadica-purchasing'), strtolower($plural)),
            'not_found_in_trash' => sprintf(__('No %s found in Trash', 'quadica-purchasing'), strtolower($plural)),
            'all_items' => sprintf(__('All %s', 'quadica-purchasing'), $plural),
        ];
    }

    /**
     * Use standard post capabilities - no custom restrictions.
     */
    protected function admin_capabilities(): array {
        return [
            'edit_post' => 'edit_posts',
            'read_post' => 'read',
            'delete_post' => 'delete_posts',
            'edit_posts' => 'edit_posts',
            'edit_others_posts' => 'edit_others_posts',
            'publish_posts' => 'publish_posts',
            'read_private_posts' => 'read_private_posts',
        ];
    }
}
