<?php
/**
 * Validation service for Vendor SKU mappings.
 *
 * Prevents duplicate Our SKU + Vendor combinations.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class VendorSkuValidationService {
	private ?LoggingService $logger;

	public function __construct( ?LoggingService $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * Register WordPress hooks.
	 */
	public function register_hooks(): void {
		// Validate on save
		add_action( 'acf/validate_save_post', [ $this, 'validate_unique_mapping' ], 10, 0 );
	}

	/**
	 * Validate that Our SKU + Vendor combination is unique.
	 *
	 * Runs during ACF save validation to prevent duplicate mappings.
	 * Displays ACF error if duplicate detected.
	 */
	public function validate_unique_mapping(): void {
		// Only validate quad_vendor_sku posts
		if ( ! isset( $_POST['post_type'] ) || $_POST['post_type'] !== 'quad_vendor_sku' ) {
			return;
		}

		// Skip validation for auto-drafts
		if ( ! empty( $_POST['post_status'] ) && $_POST['post_status'] === 'auto-draft' ) {
			return;
		}

		// Get field values from $_POST['acf']
		$our_sku = '';
		$vendor  = '';

		if ( isset( $_POST['acf'] ) && is_array( $_POST['acf'] ) ) {
			foreach ( $_POST['acf'] as $field_key => $field_value ) {
				if ( $field_key === 'field_vendor_sku_our_sku' ) {
					$our_sku = sanitize_text_field( $field_value );
				} elseif ( $field_key === 'field_vendor_sku_vendor' ) {
					$vendor = sanitize_text_field( $field_value );
				}
			}
		}

		// Validate required fields present
		if ( empty( $our_sku ) ) {
			acf_add_validation_error( 'acf[field_vendor_sku_our_sku]', __( 'Our SKU is required.', 'quadica-purchasing' ) );
			return;
		}

		if ( empty( $vendor ) ) {
			acf_add_validation_error( 'acf[field_vendor_sku_vendor]', __( 'Vendor is required.', 'quadica-purchasing' ) );
			return;
		}

		// Check for duplicates
		$post_id         = isset( $_POST['post_ID'] ) ? (int) $_POST['post_ID'] : 0;
		$existing_mapping = $this->find_existing_mapping( $our_sku, $vendor, $post_id );

		if ( $existing_mapping ) {
			$vendor_name = $this->format_vendor_name( $vendor );
			$message     = sprintf(
				/* translators: %1$s: Our SKU, %2$s: Vendor name */
				__( 'A mapping for %1$s → %2$s already exists. Please edit the existing mapping instead.', 'quadica-purchasing' ),
				$our_sku,
				$vendor_name
			);

			acf_add_validation_error( 'acf[field_vendor_sku_our_sku]', $message );
			acf_add_validation_error( 'acf[field_vendor_sku_vendor]', '' );

			$this->log(
				sprintf(
					'Duplicate mapping prevented: %s → %s (existing ID: %d)',
					$our_sku,
					$vendor,
					$existing_mapping
				),
				'warn'
			);
		}
	}

	/**
	 * Find existing mapping for Our SKU + Vendor combination.
	 *
	 * @param string $our_sku Internal SKU
	 * @param string $vendor Vendor identifier
	 * @param int $exclude_post_id Post ID to exclude from search (current post being edited)
	 *
	 * @return int|null Post ID of existing mapping, or null if not found
	 */
	private function find_existing_mapping( string $our_sku, string $vendor, int $exclude_post_id = 0 ): ?int {
		$args = [
			'post_type'      => 'quad_vendor_sku',
			'post_status'    => [ 'publish', 'draft', 'pending' ],
			'posts_per_page' => 1,
			'meta_query'     => [
				'relation' => 'AND',
				[
					'key'     => 'our_sku',
					'value'   => $our_sku,
					'compare' => '=',
				],
				[
					'key'     => 'vendor',
					'value'   => $vendor,
					'compare' => '=',
				],
			],
			'fields'         => 'ids',
			'no_found_rows'  => true,
		];

		// Exclude current post being edited
		if ( $exclude_post_id > 0 ) {
			$args['post__not_in'] = [ $exclude_post_id ];
		}

		$query = new \WP_Query( $args );

		if ( empty( $query->posts ) ) {
			return null;
		}

		return (int) $query->posts[0];
	}

	/**
	 * Format vendor ID to display name.
	 *
	 * @param string $vendor_id Vendor identifier
	 *
	 * @return string Formatted vendor name
	 */
	private function format_vendor_name( string $vendor_id ): string {
		$names = [
			'digikey' => 'Digikey',
			'mouser'  => 'Mouser',
			'future'  => 'Future Electronics',
		];

		return $names[ $vendor_id ] ?? ucfirst( $vendor_id );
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
