<?php
/**
 * Placeholder CPT service.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Services;

/**
 * Lightweight wrapper around WordPress post type registration.
 */
class CPTService {
    /**
     * Track post types registered through this service.
     *
     * @var array<int, string>
     */
    private array $registered = [];

    /**
     * Register a custom post type with sensible admin defaults.
     */
    public function register_post_type(string $post_type, array $args = []): void {
        if (post_type_exists($post_type)) {
            return;
        }

        $defaults = [
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => false,
            'has_archive' => false,
            'rewrite' => false,
            'supports' => ['title'],
            'capability_type' => 'post',
            'map_meta_cap' => true,
            'show_in_rest' => false,
        ];

        register_post_type($post_type, array_merge($defaults, $args));

        $this->registered[] = $post_type;
    }

    /**
     * Return post types registered via this instance.
     */
    public function get_registered(): array {
        return $this->registered;
    }
}
