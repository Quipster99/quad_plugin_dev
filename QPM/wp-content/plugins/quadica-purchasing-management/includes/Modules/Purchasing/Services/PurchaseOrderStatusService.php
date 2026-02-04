<?php
/**
 * Purchase Order Status Service
 *
 * Automatically tracks PO status based on qty_received vs order_qty:
 * - Outstanding: No items received (all qty_received = 0)
 * - Partially Received: Some items received but not all
 * - Received: All items fully received (qty_received >= order_qty)
 *
 * Status is calculated automatically and stored in post meta for efficient querying.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class PurchaseOrderStatusService {
	/**
	 * Status constants
	 */
	const STATUS_OUTSTANDING = 'outstanding';
	const STATUS_PARTIALLY_RECEIVED = 'partially_received';
	const STATUS_RECEIVED = 'received';

	/**
	 * @var LoggingService|null
	 */
	private $logger;

	public function __construct( ?LoggingService $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * Register hooks for automatic status calculation.
	 */
	public function register_hooks(): void {
		// Calculate status when PO is saved
		add_action( 'acf/save_post', [ $this, 'update_po_status_on_save' ], 30 );
	}

	/**
	 * Update PO status when post is saved.
	 *
	 * Priority 30 ensures this runs after PurchaseOrderValidationService (priority 20).
	 *
	 * @param int $post_id Post ID.
	 */
	public function update_po_status_on_save( $post_id ): void {
		$post_id = $this->normalize_post_id( $post_id );
		if ( $post_id <= 0 ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== 'quad_purchase_order' ) {
			return;
		}

		// Check if all SKUs have been removed - if so, delete the PO
		if ( $this->should_delete_empty_po( $post_id ) ) {
			error_log( sprintf( '[QPM Status] PO %d: All SKUs removed, deleting PO', $post_id ) );
			wp_trash_post( $post_id );
			return;
		}

		$this->update_status( $post_id );
	}

	/**
	 * Check if a PO should be deleted because all SKUs have been removed.
	 *
	 * @param int $post_id PO post ID.
	 * @return bool True if PO should be deleted.
	 */
	private function should_delete_empty_po( int $post_id ): bool {
		// Get submitted SKU rows (from $_POST if available, otherwise from database)
		$submitted_rows = $this->get_submitted_sku_rows( $post_id );

		// If there are no submitted rows, check if there are any stored rows
		if ( empty( $submitted_rows ) ) {
			// Fall back to get_field to check stored data
			if ( ! function_exists( 'get_field' ) ) {
				return false;
			}

			$stored_skus = get_field( 'skus', $post_id );

			// If both submitted and stored are empty, PO should be deleted
			return empty( $stored_skus );
		}

		return false;
	}

	/**
	 * Calculate and update the status for a purchase order.
	 *
	 * @param int $post_id PO post ID.
	 */
	public function update_status( int $post_id ): void {
		$old_status = $this->get_status( $post_id );
		$submitted_rows = $this->get_submitted_sku_rows( $post_id );
		$new_status     = $this->calculate_status( $post_id, $submitted_rows );

		// Always log status calculation for debugging
		error_log( sprintf( '[QPM Status] PO %d: old=%s, new=%s', $post_id, $old_status ?: 'none', $new_status ) );

		if ( $new_status !== $old_status ) {
			update_post_meta( $post_id, '_qpm_po_status', $new_status );

			if ( $this->logger ) {
				$this->logger->info( sprintf(
					'PO %d status changed: %s → %s',
					$post_id,
					$old_status ?: 'none',
					$new_status
				) );
			}
		}
	}

	/**
	 * Calculate status for a purchase order.
	 *
	 * Logic:
	 * - Outstanding: All items have qty_received = 0
	 * - Received: All items have qty_received >= order_qty
	 * - Partially Received: Everything else (some items received, but not all fully received)
	 *
	 * @param int $post_id PO post ID.
	 * @return string Status constant.
	 */
	public function calculate_status( int $post_id, ?array $skus = null ): string {
		if ( null === $skus ) {
			if ( ! function_exists( 'get_field' ) ) {
				return self::STATUS_OUTSTANDING;
			}

			$skus = get_field( 'skus', $post_id, false );
		}
		if ( ! is_array( $skus ) || empty( $skus ) ) {
			return self::STATUS_OUTSTANDING;
		}

		$total_items = 0;
		$items_with_received = 0;
		$items_fully_received = 0;

		foreach ( $skus as $sku_row ) {
			if ( ! is_array( $sku_row ) ) {
				continue;
			}

			// ACF returns subfield data with field keys, not field names
			// Try both field name and field key for compatibility
			$order_qty = 0.0;
			if ( isset( $sku_row['order_qty'] ) ) {
				$order_qty = (float) $sku_row['order_qty'];
			} elseif ( isset( $sku_row['field_po_details_order_qty'] ) ) {
				$order_qty = (float) $sku_row['field_po_details_order_qty'];
			}

			$qty_received = 0.0;
			if ( isset( $sku_row['qty_received'] ) ) {
				$qty_received = (float) $sku_row['qty_received'];
			} elseif ( isset( $sku_row['field_po_details_qty_received'] ) ) {
				$qty_received = (float) $sku_row['field_po_details_qty_received'];
			}

			// Skip rows with no order quantity (invalid/empty rows)
			if ( $order_qty <= 0 ) {
				continue;
			}

			$total_items++;

			if ( $qty_received > 0 ) {
				$items_with_received++;
			}

			if ( $qty_received >= $order_qty ) {
				$items_fully_received++;
			}
		}

		// No valid items = Outstanding
		if ( $total_items === 0 ) {
			return self::STATUS_OUTSTANDING;
		}

		// All items fully received = Received
		if ( $items_fully_received === $total_items ) {
			return self::STATUS_RECEIVED;
		}

		// No items have any received quantity = Outstanding
		if ( $items_with_received === 0 ) {
			return self::STATUS_OUTSTANDING;
		}

		// Some items received, but not all fully received = Partially Received
		return self::STATUS_PARTIALLY_RECEIVED;
	}

	/**
	 * Get current status for a purchase order.
	 *
	 * @param int $post_id PO post ID.
	 * @return string Status constant.
	 */
	public function get_status( int $post_id ): string {
		$status = get_post_meta( $post_id, '_qpm_po_status', true );

		if ( ! in_array( $status, [ self::STATUS_OUTSTANDING, self::STATUS_PARTIALLY_RECEIVED, self::STATUS_RECEIVED ], true ) ) {
			return self::STATUS_OUTSTANDING;
		}

		return $status;
	}

	/**
	 * Get human-readable status label.
	 *
	 * @param string $status Status constant.
	 * @return string Translated label.
	 */
	public function get_status_label( string $status ): string {
		$labels = [
			self::STATUS_OUTSTANDING        => __( 'Outstanding', 'quadica-purchasing' ),
			self::STATUS_PARTIALLY_RECEIVED => __( 'Partially Received', 'quadica-purchasing' ),
			self::STATUS_RECEIVED           => __( 'Received', 'quadica-purchasing' ),
		];

		return $labels[ $status ] ?? __( 'Unknown', 'quadica-purchasing' );
	}

	/**
	 * Get status badge HTML for admin display.
	 *
	 * @param int $post_id PO post ID.
	 * @return string HTML badge markup.
	 */
	public function get_status_badge( int $post_id ): string {
		$status = $this->get_status( $post_id );
		$label = $this->get_status_label( $status );

		$class_map = [
			self::STATUS_OUTSTANDING        => 'qpm-status-outstanding',
			self::STATUS_PARTIALLY_RECEIVED => 'qpm-status-partially-received',
			self::STATUS_RECEIVED           => 'qpm-status-received',
		];

		$class = $class_map[ $status ] ?? 'qpm-status-outstanding';

		return sprintf(
			'<span class="qpm-status-badge %s">%s</span>',
			esc_attr( $class ),
			esc_html( $label )
		);
	}

	/**
	 * Normalise the incoming post ID from ACF contexts.
	 *
	 * @param mixed $post_id Raw post identifier from acf/save_post.
	 * @return int Normalised numeric post ID or 0 if unavailable.
	 */
	private function normalize_post_id( $post_id ): int {
		if ( is_int( $post_id ) ) {
			return $post_id;
		}

		if ( is_numeric( $post_id ) ) {
			return (int) $post_id;
		}

		if ( is_string( $post_id ) && str_starts_with( $post_id, 'post_' ) ) {
			$maybe_id = substr( $post_id, 5 );
			if ( is_numeric( $maybe_id ) ) {
				return (int) $maybe_id;
			}
		}

		return 0;
	}

	/**
	 * Attempt to retrieve the target post ID from the current ACF submission.
	 *
	 * @return int Target post ID or 0 if it cannot be resolved.
	 */
	private function resolve_submitted_post_id(): int {
		$post_id = 0;

		if ( function_exists( 'acf_get_form_data' ) ) {
			$form_post_id = acf_get_form_data( 'post_id' );
			if ( $form_post_id ) {
				$post_id = $this->normalize_post_id( $form_post_id );
			}
		}

		if ( $post_id <= 0 && isset( $_POST['_acf_post_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs within ACF save context.
			$post_id = (int) $_POST['_acf_post_id'];
		}

		if ( $post_id <= 0 && isset( $_POST['post_ID'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs within ACF save context.
			$post_id = (int) $_POST['post_ID'];
		}

		return $post_id;
	}

	/**
	 * Extract submitted SKU rows from the current POST payload if available.
	 *
	 * @param int $post_id Target purchase order ID.
	 * @return array<int, array<string, float>> Parsed SKU data or empty array if unavailable.
	 */
	private function get_submitted_sku_rows( int $post_id ): array {
		if ( empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs within ACF save context.
			return [];
		}

		$submitted_post_id = $this->resolve_submitted_post_id();
		if ( $submitted_post_id !== $post_id ) {
			return [];
		}

		if ( ! isset( $_POST['acf'] ) || ! is_array( $_POST['acf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs within ACF save context.
			return [];
		}

		if ( ! isset( $_POST['acf']['field_po_details_skus'] ) || ! is_array( $_POST['acf']['field_po_details_skus'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs within ACF save context.
			return [];
		}

		$rows = [];

		foreach ( $_POST['acf']['field_po_details_skus'] as $index => $row ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Runs within ACF save context.
			if ( 'acfcloneindex' === $index || ! is_array( $row ) ) {
				continue;
			}

			$order_qty = 0.0;
			if ( isset( $row['field_po_details_order_qty'] ) ) {
				$order_qty = (float) $row['field_po_details_order_qty'];
			} elseif ( isset( $row['order_qty'] ) ) {
				$order_qty = (float) $row['order_qty'];
			}

			$qty_received = 0.0;
			if ( isset( $row['field_po_details_qty_received'] ) ) {
				$qty_received = (float) $row['field_po_details_qty_received'];
			} elseif ( isset( $row['qty_received'] ) ) {
				$qty_received = (float) $row['qty_received'];
			}

			$rows[] = [
				'order_qty'    => $order_qty,
				'qty_received' => $qty_received,
			];
		}

		return $rows;
	}
}
