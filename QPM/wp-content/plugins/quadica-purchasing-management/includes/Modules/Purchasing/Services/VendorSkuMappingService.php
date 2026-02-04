<?php
/**
 * Vendor SKU mapping service.
 *
 * Translates internal SKUs to vendor-specific part numbers before
 * querying vendor APIs for pricing and availability.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class VendorSkuMappingService {
	private ?LoggingService $logger;

	/**
	 * In-memory cache for SKU mappings during request lifecycle.
	 *
	 * @var array<string, string>
	 */
	private array $mapping_cache = [];

	public function __construct( ?LoggingService $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * Translate internal SKU to vendor-specific SKU.
	 *
	 * Queries quad_vendor_sku CPT for matching our_sku + vendor combination.
	 * Falls back to internal SKU if no mapping exists.
	 *
	 * @param string $internal_sku Internal SKU (e.g., "LED-5050-RGB")
	 * @param string $vendor_id Vendor identifier (e.g., "digikey", "mouser", "future")
	 *
	 * @return string Vendor SKU if mapping exists, otherwise internal SKU
	 */
	public function translate_sku( string $internal_sku, string $vendor_id ): string {
		$internal_sku = sanitize_text_field( $internal_sku );
		$vendor_id    = sanitize_text_field( $vendor_id );

		if ( empty( $internal_sku ) || empty( $vendor_id ) ) {
			return $internal_sku;
		}

		// Check in-memory cache first
		$cache_key = $this->get_cache_key( $internal_sku, $vendor_id );
		if ( isset( $this->mapping_cache[ $cache_key ] ) ) {
			return $this->mapping_cache[ $cache_key ];
		}

		// Query for mapping
		$vendor_sku = $this->lookup_mapping( $internal_sku, $vendor_id );

		// Cache result (both hits and misses)
		$this->mapping_cache[ $cache_key ] = $vendor_sku;

		if ( $vendor_sku !== $internal_sku ) {
			$this->log(
				sprintf(
					'Translated SKU: %s → %s (%s)',
					$internal_sku,
					$vendor_sku,
					$vendor_id
				)
			);
		}

		return $vendor_sku;
	}

	/**
	 * Translate multiple internal SKUs to vendor-specific SKUs.
	 *
	 * @param array<int, string> $internal_skus Array of internal SKUs
	 * @param string $vendor_id Vendor identifier
	 *
	 * @return array<int, string> Array of translated SKUs (preserves order)
	 */
	public function translate_skus( array $internal_skus, string $vendor_id ): array {
		$translated = [];

		foreach ( $internal_skus as $sku ) {
			$translated[] = $this->translate_sku( $sku, $vendor_id );
		}

		return $translated;
	}

	/**
	 * Check if vendor SKU mapping exists.
	 *
	 * @param string $internal_sku Internal SKU
	 * @param string $vendor_id Vendor identifier
	 *
	 * @return bool True if mapping exists, false otherwise
	 */
	public function has_mapping( string $internal_sku, string $vendor_id ): bool {
		$vendor_sku = $this->translate_sku( $internal_sku, $vendor_id );
		return $vendor_sku !== $internal_sku;
	}

	/**
	 * Lookup vendor SKU mapping from database.
	 *
	 * @param string $internal_sku Internal SKU
	 * @param string $vendor_id Vendor identifier
	 *
	 * @return string Vendor SKU if found, otherwise internal SKU (fallback)
	 */
	private function lookup_mapping( string $internal_sku, string $vendor_id ): string {
		$args = [
			'post_type'      => 'quad_vendor_sku',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'meta_query'     => [
				'relation' => 'AND',
				[
					'key'     => 'our_sku',
					'value'   => $internal_sku,
					'compare' => '=',
				],
				[
					'key'     => 'vendor',
					'value'   => $vendor_id,
					'compare' => '=',
				],
			],
			'fields'         => 'ids',
			'no_found_rows'  => true,
		];

		$query = new \WP_Query( $args );

		if ( empty( $query->posts ) ) {
			// No mapping found - return internal SKU as fallback
			return $internal_sku;
		}

		$mapping_id = (int) $query->posts[0];
		$vendor_sku = (string) get_field( 'vendor_sku', $mapping_id );

		if ( empty( $vendor_sku ) ) {
			$this->log(
				sprintf(
					'Mapping found but vendor_sku field empty for %s + %s (ID: %d)',
					$internal_sku,
					$vendor_id,
					$mapping_id
				),
				'warn'
			);
			return $internal_sku;
		}

		return $vendor_sku;
	}

	/**
	 * Get cache key for SKU + vendor combination.
	 *
	 * @param string $internal_sku Internal SKU
	 * @param string $vendor_id Vendor identifier
	 *
	 * @return string Cache key
	 */
	private function get_cache_key( string $internal_sku, string $vendor_id ): string {
		return sprintf( '%s|%s', $internal_sku, $vendor_id );
	}

	/**
	 * Clear in-memory mapping cache.
	 *
	 * Useful for testing or when mappings are modified during request.
	 */
	public function clear_cache(): void {
		$this->mapping_cache = [];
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
