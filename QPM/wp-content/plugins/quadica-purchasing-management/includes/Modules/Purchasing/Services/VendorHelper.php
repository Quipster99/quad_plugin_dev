<?php
/**
 * Vendor helper utilities.
 *
 * Provides methods for retrieving vendor data from the quad_vendor CPT
 * for use in dropdowns, filters, and display formatting.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

class VendorHelper {

    /**
     * Legacy vendor mappings for backward compatibility.
     *
     * @var array<string, string>
     */
    private const LEGACY_VENDORS = [
        'digikey' => 'DigiKey',
        'mouser'  => 'Mouser',
        'future'  => 'Future Electronics',
    ];

    /**
     * Cache key for vendor choices.
     *
     * @var string
     */
    private const CACHE_KEY = 'qpm_vendor_choices';

    /**
     * Cache expiration in seconds (1 hour).
     *
     * @var int
     */
    private const CACHE_EXPIRATION = 3600;

    /**
     * Get vendor choices for dropdowns.
     *
     * Returns an array of [vendor_slug => vendor_name] from published quad_vendor posts.
     * Falls back to legacy hardcoded vendors if no vendors are found.
     *
     * @param bool $use_cache Whether to use cached results. Default true.
     *
     * @return array<string, string> Vendor choices keyed by slug.
     */
    public static function get_vendor_choices( bool $use_cache = true ): array {
        if ( $use_cache ) {
            $cached = wp_cache_get( self::CACHE_KEY, 'qpm' );
            if ( is_array( $cached ) && ! empty( $cached ) ) {
                return $cached;
            }
        }

        $vendors = self::fetch_vendors_from_cpt();

        // Fallback to legacy vendors if CPT returns nothing
        if ( empty( $vendors ) ) {
            return self::LEGACY_VENDORS;
        }

        if ( $use_cache ) {
            wp_cache_set( self::CACHE_KEY, $vendors, 'qpm', self::CACHE_EXPIRATION );
        }

        return $vendors;
    }

    /**
     * Get vendor name by slug.
     *
     * @param string|null $vendor_slug Vendor slug to look up.
     *
     * @return string Vendor name or formatted fallback.
     */
    public static function get_vendor_name( ?string $vendor_slug ): string {
        if ( empty( $vendor_slug ) ) {
            return '—';
        }

        $choices = self::get_vendor_choices();

        if ( isset( $choices[ $vendor_slug ] ) ) {
            return $choices[ $vendor_slug ];
        }

        // Fallback: capitalize the slug
        return ucfirst( str_replace( [ '-', '_' ], ' ', $vendor_slug ) );
    }

    /**
     * Invalidate the vendor choices cache.
     *
     * Call this when vendors are created, updated, or deleted.
     */
    public static function invalidate_cache(): void {
        wp_cache_delete( self::CACHE_KEY, 'qpm' );
    }

    /**
     * Fetch vendors from the quad_vendor CPT.
     *
     * @return array<string, string> Vendor choices keyed by slug.
     */
    private static function fetch_vendors_from_cpt(): array {
        $vendors = [];

        $posts = get_posts( [
            'post_type'      => 'quad_vendor',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ] );

        if ( ! is_array( $posts ) ) {
            return $vendors;
        }

        foreach ( $posts as $post ) {
            $slug = '';
            $name = '';

            if ( function_exists( 'get_field' ) ) {
                $slug = (string) get_field( 'vendor_slug', $post->ID );
                $name = (string) get_field( 'vendor_name', $post->ID );
            }

            // Skip vendors without a slug
            if ( $slug === '' ) {
                continue;
            }

            // Use vendor_name, fallback to post title
            if ( $name === '' ) {
                $name = $post->post_title;
            }

            // Skip if still no name
            if ( $name === '' ) {
                continue;
            }

            $vendors[ $slug ] = $name;
        }

        // Sort alphabetically by name
        asort( $vendors );

        return $vendors;
    }

    /**
     * Generate a slug from a vendor name.
     *
     * @param string $name Vendor name.
     *
     * @return string Generated slug.
     */
    public static function generate_slug_from_name( string $name ): string {
        // Use WordPress sanitize_title for consistent slug generation
        return sanitize_title( $name );
    }

    /**
     * Check if a vendor slug exists.
     *
     * @param string $slug Vendor slug to check.
     * @param int    $exclude_post_id Post ID to exclude from check (for updates).
     *
     * @return bool True if slug exists.
     */
    public static function slug_exists( string $slug, int $exclude_post_id = 0 ): bool {
        $posts = get_posts( [
            'post_type'      => 'quad_vendor',
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_query'     => [
                [
                    'key'     => 'vendor_slug',
                    'value'   => $slug,
                    'compare' => '=',
                ],
            ],
            'post__not_in'   => $exclude_post_id > 0 ? [ $exclude_post_id ] : [],
        ] );

        return ! empty( $posts );
    }

    /**
     * Search vendors by name.
     *
     * @param string $search_term Search term to match against vendor names.
     * @param int    $limit Maximum number of results.
     *
     * @return array<int, array{name: string, slug: string, post_id: int}> Matching vendors.
     */
    public static function search_vendors( string $search_term, int $limit = 10 ): array {
        $results = [];

        // Search the vendor_name ACF field (stored as post meta)
        $posts = get_posts( [
            'post_type'      => 'quad_vendor',
            'post_status'    => 'publish',
            'posts_per_page' => $limit,
            'meta_query'     => [
                [
                    'key'     => 'vendor_name',
                    'value'   => $search_term,
                    'compare' => 'LIKE',
                ],
            ],
            'orderby'        => 'meta_value',
            'meta_key'       => 'vendor_name',
            'order'          => 'ASC',
        ] );

        if ( ! is_array( $posts ) ) {
            return $results;
        }

        foreach ( $posts as $post ) {
            $name = '';
            $slug = '';

            if ( function_exists( 'get_field' ) ) {
                $name = (string) get_field( 'vendor_name', $post->ID );
                $slug = (string) get_field( 'vendor_slug', $post->ID );
            }

            if ( $name === '' ) {
                $name = $post->post_title;
            }

            if ( $name === '' ) {
                continue;
            }

            $results[] = [
                'name'    => $name,
                'slug'    => $slug,
                'post_id' => $post->ID,
            ];
        }

        return $results;
    }

    /**
     * Get full vendor details by name.
     *
     * @param string $vendor_name Vendor name to look up.
     *
     * @return array<string, mixed>|null Vendor details or null if not found.
     */
    public static function get_vendor_details_by_name( string $vendor_name ): ?array {
        $posts = get_posts( [
            'post_type'      => 'quad_vendor',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'meta_query'     => [
                [
                    'key'     => 'vendor_name',
                    'value'   => $vendor_name,
                    'compare' => '=',
                ],
            ],
        ] );

        if ( empty( $posts ) ) {
            // Try matching by post title as fallback
            $posts = get_posts( [
                'post_type'      => 'quad_vendor',
                'post_status'    => 'publish',
                'posts_per_page' => 1,
                'title'          => $vendor_name,
            ] );
        }

        if ( empty( $posts ) ) {
            return null;
        }

        $post_id = $posts[0]->ID;

        return self::get_vendor_details_by_id( $post_id );
    }

    /**
     * Get full vendor details by post ID.
     *
     * @param int $post_id Vendor post ID.
     *
     * @return array<string, mixed>|null Vendor details or null if not found.
     */
    public static function get_vendor_details_by_id( int $post_id ): ?array {
        $post = get_post( $post_id );
        if ( ! $post || $post->post_type !== 'quad_vendor' ) {
            return null;
        }

        $details = [
            'post_id' => $post_id,
            'name'    => $post->post_title,
        ];

        if ( ! function_exists( 'get_field' ) ) {
            return $details;
        }

        // Get all vendor fields
        $details['vendor_name']    = (string) get_field( 'vendor_name', $post_id );
        $details['vendor_slug']    = (string) get_field( 'vendor_slug', $post_id );
        $details['address']        = (string) get_field( 'address', $post_id );
        $details['city']           = (string) get_field( 'city', $post_id );
        $details['state']          = (string) get_field( 'state', $post_id );
        $details['postal_code']    = (string) get_field( 'postal_code', $post_id );
        $details['country']        = (string) get_field( 'country', $post_id );
        $details['po_contact_name']= (string) get_field( 'po_contact_name', $post_id );
        $details['po_email']       = (string) get_field( 'po_email', $post_id );
        $details['terms']          = (string) get_field( 'terms', $post_id );
        $details['default_shipping_method'] = (string) get_field( 'default_shipping_method', $post_id );

        // Build formatted address for PO
        $address_parts = array_filter( [
            $details['address'],
            $details['city'],
            $details['state'],
            $details['postal_code'],
            $details['country'],
        ] );
        $details['formatted_address'] = implode( ', ', $address_parts );

        // Use vendor_name if available, fallback to title
        if ( $details['vendor_name'] !== '' ) {
            $details['name'] = $details['vendor_name'];
        }

        return $details;
    }
}
