<?php
/**
 * Admin customizations for Vendor SKU Mapping CPT.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Admin;

use QuadicaPurchasingManagement\Modules\Purchasing\Services\VendorHelper;
use QuadicaPurchasingManagement\Services\LoggingService;

class VendorSkuMappingAdmin {
	private ?LoggingService $logger;

	public function __construct( ?LoggingService $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * Register WordPress hooks.
	 */
	public function register_hooks(): void {
		// Customize admin list table columns
		add_filter( 'manage_quad_vendor_sku_posts_columns', [ $this, 'customize_columns' ] );
		add_action( 'manage_quad_vendor_sku_posts_custom_column', [ $this, 'render_column_content' ], 10, 2 );
		add_filter( 'manage_edit-quad_vendor_sku_sortable_columns', [ $this, 'make_columns_sortable' ] );

		// Add vendor filter dropdown
		add_action( 'restrict_manage_posts', [ $this, 'add_vendor_filter' ] );
		add_filter( 'parse_query', [ $this, 'filter_by_vendor' ] );

		// Auto-generate post title on save
		add_filter( 'wp_insert_post_data', [ $this, 'auto_generate_title' ], 10, 2 );

		// Custom column sorting
		add_action( 'pre_get_posts', [ $this, 'handle_column_sorting' ] );
	}

	/**
	 * Customize admin list table columns.
	 *
	 * @param array<string, string> $columns Existing columns
	 *
	 * @return array<string, string> Modified columns
	 */
	public function customize_columns( array $columns ): array {
		// Remove default title column
		unset( $columns['title'] );

		// Add custom columns in desired order
		$custom_columns = [
			'cb'         => $columns['cb'] ?? '',
			'our_sku'    => __( 'Our SKU', 'quadica-purchasing' ),
			'vendor'     => __( 'Vendor', 'quadica-purchasing' ),
			'vendor_sku' => __( 'Vendor SKU', 'quadica-purchasing' ),
			'date'       => $columns['date'] ?? __( 'Date', 'quadica-purchasing' ),
		];

		return $custom_columns;
	}

	/**
	 * Render custom column content.
	 *
	 * @param string $column Column name
	 * @param int $post_id Post ID
	 */
	public function render_column_content( string $column, int $post_id ): void {
		switch ( $column ) {
			case 'our_sku':
				$our_sku = get_field( 'our_sku', $post_id );
				echo esc_html( $our_sku ?? '—' );
				break;

			case 'vendor':
				$vendor = get_field( 'vendor', $post_id );
				echo esc_html( $this->format_vendor_name( $vendor ) );
				break;

			case 'vendor_sku':
				$vendor_sku = get_field( 'vendor_sku', $post_id );
				echo esc_html( $vendor_sku ?? '—' );
				break;
		}
	}

	/**
	 * Make columns sortable.
	 *
	 * @param array<string, string> $columns Sortable columns
	 *
	 * @return array<string, string> Modified sortable columns
	 */
	public function make_columns_sortable( array $columns ): array {
		$columns['our_sku']    = 'our_sku';
		$columns['vendor']     = 'vendor';
		$columns['vendor_sku'] = 'vendor_sku';

		return $columns;
	}

	/**
	 * Handle custom column sorting.
	 *
	 * @param \WP_Query $query Current query
	 */
	public function handle_column_sorting( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		if ( $query->get( 'post_type' ) !== 'quad_vendor_sku' ) {
			return;
		}

		$orderby = $query->get( 'orderby' );

		if ( in_array( $orderby, [ 'our_sku', 'vendor', 'vendor_sku' ], true ) ) {
			$query->set( 'meta_key', $orderby );
			$query->set( 'orderby', 'meta_value' );
		}
	}

	/**
	 * Add vendor filter dropdown to admin list.
	 *
	 * @param string $post_type Current post type
	 */
	public function add_vendor_filter( string $post_type ): void {
		if ( $post_type !== 'quad_vendor_sku' ) {
			return;
		}

		// Get vendors dynamically from CPT
		$vendors = [ '' => __( 'All Vendors', 'quadica-purchasing' ) ] + VendorHelper::get_vendor_choices();

		$selected = isset( $_GET['vendor_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['vendor_filter'] ) ) : '';

		echo '<select name="vendor_filter">';
		foreach ( $vendors as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $selected, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	/**
	 * Filter posts by vendor selection.
	 *
	 * @param \WP_Query $query Current query
	 */
	public function filter_by_vendor( \WP_Query $query ): void {
		global $pagenow;

		if ( ! is_admin() || $pagenow !== 'edit.php' ) {
			return;
		}

		if ( ! isset( $_GET['post_type'] ) || $_GET['post_type'] !== 'quad_vendor_sku' ) {
			return;
		}

		if ( empty( $_GET['vendor_filter'] ) ) {
			return;
		}

		$vendor = sanitize_text_field( wp_unslash( $_GET['vendor_filter'] ) );

		$meta_query = [
			[
				'key'     => 'vendor',
				'value'   => $vendor,
				'compare' => '=',
			],
		];

		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * Auto-generate post title from ACF fields.
	 *
	 * Format: "[Our SKU] → [Vendor] ([Vendor SKU])"
	 * Example: "LED-5050-RGB → Digikey (LED-5050-RGB-ND)"
	 *
	 * @param array<string, mixed> $data Post data
	 * @param array<string, mixed> $postarr Post array from update
	 *
	 * @return array<string, mixed> Modified post data
	 */
	public function auto_generate_title( array $data, array $postarr ): array {
		// Only process quad_vendor_sku posts
		if ( $data['post_type'] !== 'quad_vendor_sku' ) {
			return $data;
		}

		// Skip if post is being trashed or deleted
		if ( in_array( $data['post_status'], [ 'trash', 'auto-draft' ], true ) ) {
			return $data;
		}

		// Get ACF field values from $_POST (available during save)
		$post_id = $postarr['ID'] ?? 0;

		// ACF fields are available via $_POST['acf'] during save
		$our_sku    = '';
		$vendor     = '';
		$vendor_sku = '';

		if ( isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ) {
			// Find field values by key
			foreach ( $_POST['acf'] as $field_key => $field_value ) {
				if ( $field_key === 'field_vendor_sku_our_sku' ) {
					$our_sku = sanitize_text_field( $field_value );
				} elseif ( $field_key === 'field_vendor_sku_vendor' ) {
					$vendor = sanitize_text_field( $field_value );
				} elseif ( $field_key === 'field_vendor_sku_vendor_sku' ) {
					$vendor_sku = sanitize_text_field( $field_value );
				}
			}
		}

		// If fields not in $_POST, try getting from existing post (for updates)
		if ( $post_id > 0 && ( empty( $our_sku ) || empty( $vendor ) || empty( $vendor_sku ) ) ) {
			$our_sku    = $our_sku ?: (string) get_field( 'our_sku', $post_id );
			$vendor     = $vendor ?: (string) get_field( 'vendor', $post_id );
			$vendor_sku = $vendor_sku ?: (string) get_field( 'vendor_sku', $post_id );
		}

		// Only generate title if all fields present
		if ( ! empty( $our_sku ) && ! empty( $vendor ) && ! empty( $vendor_sku ) ) {
			$vendor_name          = $this->format_vendor_name( $vendor );
			$data['post_title']   = sprintf( '%s → %s (%s)', $our_sku, $vendor_name, $vendor_sku );
			$data['post_name']    = sanitize_title( $data['post_title'] );
		}

		return $data;
	}

	/**
	 * Format vendor ID to display name.
	 *
	 * @param string|null $vendor_id Vendor identifier (slug)
	 *
	 * @return string Formatted vendor name
	 */
	private function format_vendor_name( ?string $vendor_id ): string {
		return VendorHelper::get_vendor_name( $vendor_id );
	}

	/**
	 * Log message via LoggingService.
	 *
	 * @param string $message Log message
	 * @param string $level Log level (info, warn, error)
	 */
	private function log( string $message, string $level = 'info' ): void {
		if ( ! $this->logger instanceof LoggingService ) {
			return;
		}

		switch ( $level ) {
			case 'error':
				$this->logger->error( $message );
				break;
			case 'warn':
				$this->logger->warn( $message );
				break;
			default:
				$this->logger->info( $message );
		}
	}
}
