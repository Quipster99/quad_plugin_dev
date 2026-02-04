<?php
/**
 * Purchase Order Validation Service
 *
 * Validates purchase order edits to enforce business rules:
 * - Cannot reduce order_qty below qty_received
 * - Cannot increase order_qty on fully received POs
 * - Cannot add duplicate SKUs to same PO
 * - Auto-delete PO when all items removed
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class PurchaseOrderValidationService {
	/**
	 * @var LoggingService|null
	 */
	private $logger;

	/**
	 * @var array<string, string> Validation errors accumulated during save
	 */
	private $errors = [];

	/**
	 * @var bool Flag to track if we're in the middle of validation
	 */
	private $validating = false;

	public function __construct( ?LoggingService $logger = null ) {
		$this->logger = $logger;
	}

	/**
	 * Register validation hooks.
	 */
	public function register(): void {
		// Validate before ACF saves the post
		add_filter( 'acf/validate_save_post', [ $this, 'validate_purchase_order' ], 10, 0 );

		// Handle auto-deletion after ACF save completes
		add_action( 'acf/save_post', [ $this, 'handle_auto_deletion' ], 20 );
	}

	/**
	 * Validate purchase order on save.
	 *
	 * This runs before ACF saves data. If validation fails, we add errors
	 * which ACF will display to the user.
	 *
	 * @return void
	 */
	public function validate_purchase_order(): void {
		// Get post ID from ACF's various submission methods
		// ACF uses different field names depending on context:
		// - acf_get_form_data('post_id') - ACF's preferred method
		// - $_POST['_acf_post_id'] - ACF form submissions
		// - $_POST['post_ID'] - WordPress native field
		$post_id = 0;

		if ( function_exists( 'acf_get_form_data' ) ) {
			$form_post_id = acf_get_form_data( 'post_id' );
			if ( $form_post_id ) {
				$post_id = (int) $form_post_id;
			}
		}

		if ( $post_id <= 0 && isset( $_POST['_acf_post_id'] ) ) {
			$post_id = (int) $_POST['_acf_post_id'];
		}

		if ( $post_id <= 0 && isset( $_POST['post_ID'] ) ) {
			$post_id = (int) $_POST['post_ID'];
		}

		if ( $post_id <= 0 ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== 'quad_purchase_order' ) {
			return;
		}

		// Prevent recursive validation
		if ( $this->validating ) {
			return;
		}

		$this->validating = true;
		$this->errors     = [];

		// Log validation start for debugging
		$this->log(
			'po_validation_started',
			[
				'post_id' => $post_id,
				'post_title' => $post->post_title,
			]
		);

		// Get submitted SKU data from ACF repeater field
		$submitted_skus = $this->get_submitted_sku_data();

		if ( empty( $submitted_skus ) ) {
			$this->validating = false;
			return;
		}

		// Get existing SKU data from database
		$existing_skus = $this->get_existing_sku_data( $post_id );

		// Run validation rules
		$this->validate_quantity_reduction( $submitted_skus, $existing_skus );
		$this->validate_quantity_increase_on_received( $submitted_skus, $existing_skus, $post_id );
		$this->validate_duplicate_skus( $submitted_skus );

		// Add errors to ACF
		if ( ! empty( $this->errors ) ) {
			foreach ( $this->errors as $field_key => $message ) {
				acf_add_validation_error( $field_key, $message );
			}

			$this->log_validation_failure( $post_id, $this->errors );
		} else {
			// Log successful validation
			$this->log(
				'po_validation_passed',
				[
					'post_id'     => $post_id,
					'sku_count'   => count( $submitted_skus ),
				]
			);
		}

		$this->validating = false;
	}

	/**
	 * Handle auto-deletion of PO when all items have zero quantity.
	 *
	 * Runs after ACF saves the post, so we have access to updated field values.
	 *
	 * SAFETY: Only triggers on manual form submissions (when $_POST['acf'] exists).
	 * Programmatic updates (like receive_items() workflow) are intentionally skipped
	 * to prevent premature deletion during partial receiving operations.
	 *
	 * @param int|string $post_id Post ID being saved
	 */
	public function handle_auto_deletion( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== 'quad_purchase_order' ) {
			return;
		}

		// CRITICAL SAFETY CHECK: Only auto-delete during manual form submissions
		// Programmatic updates (receive_items, CLI operations, etc.) should NOT trigger
		// auto-deletion. This prevents POs from being deleted during partial receiving
		// when order_qty might be temporarily inconsistent.
		if ( ! isset( $_POST['acf'] ) || ! is_array( $_POST['acf'] ) ) {
			return;
		}

		// Get saved SKU data
		$skus = function_exists( 'get_field' ) ? get_field( 'skus', $post_id, false ) : null;
		if ( ! is_array( $skus ) ) {
			return;
		}

		// Check if all items have zero or empty order_qty
		// CRITICAL: Check both field name AND field key since ACF may return either depending on context
		$has_items = false;
		foreach ( $skus as $sku_row ) {
			if ( ! is_array( $sku_row ) ) {
				continue;
			}

			// Try field name first, then field key as fallback
			$order_qty = 0.0;
			if ( isset( $sku_row['order_qty'] ) ) {
				$order_qty = (float) $sku_row['order_qty'];
			} elseif ( isset( $sku_row['field_po_details_order_qty'] ) ) {
				$order_qty = (float) $sku_row['field_po_details_order_qty'];
			}

			if ( $order_qty > 0 ) {
				$has_items = true;
				break;
			}
		}

		// If no items remain, delete the PO
		if ( ! $has_items && count( $skus ) > 0 ) {
			$this->log_auto_deletion( $post_id );

			// Remove from Required SKUs backlog
			$this->restore_purchase_order_requirements( $post_id, $skus );

			// Delete the post
			wp_delete_post( $post_id, true );

			// Redirect to PO list with notice
			$redirect_url = add_query_arg(
				[
					'post_type'      => 'quad_purchase_order',
					'qpm_po_notice'  => 'po_auto_deleted',
				],
				admin_url( 'edit.php' )
			);

			wp_safe_redirect( $redirect_url );
			exit;
		}
	}

	/**
	 * Validate that order quantities are not reduced below qty_received.
	 *
	 * @param array<int, array<string, mixed>> $submitted_skus Submitted SKU data
	 * @param array<int, array<string, mixed>> $existing_skus  Existing SKU data from database
	 */
	private function validate_quantity_reduction( array $submitted_skus, array $existing_skus ): void {
		foreach ( $submitted_skus as $index => $submitted ) {
			$sku = $submitted['sku'] ?? '';
			if ( $sku === '' ) {
				continue;
			}

			// Find matching existing row by SKU
			$existing = $this->find_existing_sku( $sku, $existing_skus );
			if ( ! $existing ) {
				continue; // New SKU, no validation needed
			}

			$new_order_qty      = (float) ( $submitted['order_qty'] ?? 0 );
			$existing_order_qty = (float) ( $existing['order_qty'] ?? 0 );
			$qty_received       = (float) ( $existing['qty_received'] ?? 0 );

			// Check if order quantity is being reduced
			if ( $new_order_qty < $existing_order_qty && $new_order_qty < $qty_received ) {
				$field_key          = 'acf[field_po_details_skus][' . $index . '][field_po_details_order_qty]';
				$this->errors[ $field_key ] = sprintf(
					__( 'Cannot reduce Order Qty below Qty Received (%d units already received)', 'quadica-purchasing' ),
					(int) $qty_received
				);
			}
		}
	}

	/**
	 * Validate that order quantities cannot be increased on fully received POs.
	 *
	 * @param array<int, array<string, mixed>> $submitted_skus Submitted SKU data
	 * @param array<int, array<string, mixed>> $existing_skus  Existing SKU data from database
	 * @param int                              $post_id        Purchase order post ID
	 */
	private function validate_quantity_increase_on_received( array $submitted_skus, array $existing_skus, int $post_id ): void {
		// Check if PO is fully received
		$is_fully_received = $this->is_purchase_order_fully_received( $existing_skus );
		if ( ! $is_fully_received ) {
			return; // Not fully received, allow increases
		}

		foreach ( $submitted_skus as $index => $submitted ) {
			$sku = $submitted['sku'] ?? '';
			if ( $sku === '' ) {
				continue;
			}

			// Find matching existing row
			$existing = $this->find_existing_sku( $sku, $existing_skus );
			if ( ! $existing ) {
				// Adding new SKU to fully received PO
				if ( $this->logger ) {
					$this->log(
						'po_validation_missing_existing_sku',
						[
							'po_id'                    => $post_id,
							'submitted_index'          => $index,
							'submitted_sku'            => $sku,
							'submitted_row'            => $submitted,
							'existing_sku_count'       => count( $existing_skus ),
							'existing_sku_snapshot'    => $this->get_sku_debug_snapshot( $existing_skus ),
							'submitted_sku_snapshot'   => array_slice( $submitted_skus, 0, 10 ),
						]
					);
				}

				$field_key                  = 'acf[field_po_details_skus][' . $index . '][field_po_details_sku]';
				$this->errors[ $field_key ] = __( 'Cannot add new SKU to a fully received purchase order', 'quadica-purchasing' );
				continue;
			}

			$new_order_qty      = (float) ( $submitted['order_qty'] ?? 0 );
			$existing_order_qty = (float) ( $existing['order_qty'] ?? 0 );

			// Check if order quantity is being increased
			if ( $new_order_qty > $existing_order_qty ) {
				$field_key                  = 'acf[field_po_details_skus][' . $index . '][field_po_details_order_qty]';
				$this->errors[ $field_key ] = __( 'Cannot increase Order Qty on a fully received purchase order', 'quadica-purchasing' );
			}
		}
	}

	/**
	 * Validate that no duplicate SKUs are being added.
	 *
	 * @param array<int, array<string, mixed>> $submitted_skus Submitted SKU data
	 */
	private function validate_duplicate_skus( array $submitted_skus ): void {
		$seen_skus = [];

		foreach ( $submitted_skus as $index => $submitted ) {
			$sku = $submitted['sku'] ?? '';
			if ( $sku === '' ) {
				continue;
			}

			$sku_normalized = strtolower( trim( $sku ) );

			if ( isset( $seen_skus[ $sku_normalized ] ) ) {
				$field_key                  = 'acf[field_po_details_skus][' . $index . '][field_po_details_sku]';
				$this->errors[ $field_key ] = sprintf(
					__( 'SKU "%s" is already on this purchase order', 'quadica-purchasing' ),
					esc_html( $sku )
				);
			} else {
				$seen_skus[ $sku_normalized ] = true;
			}
		}
	}

	/**
	 * Get submitted SKU data from $_POST ACF repeater field.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_submitted_sku_data(): array {
		if ( ! isset( $_POST['acf']['field_po_details_skus'] ) ) {
			return [];
		}

		$raw_skus = $_POST['acf']['field_po_details_skus'];
		if ( ! is_array( $raw_skus ) ) {
			return [];
		}

		$skus = [];
		foreach ( $raw_skus as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			// Skip acfcloneindex placeholder row
			if ( $index === 'acfcloneindex' ) {
				continue;
			}

			$skus[] = [
				'sku'       => isset( $row['field_po_details_sku'] ) ? sanitize_text_field( wp_unslash( $row['field_po_details_sku'] ) ) : '',
				'order_qty' => isset( $row['field_po_details_order_qty'] ) ? (float) $row['field_po_details_order_qty'] : 0.0,
				'qty_received' => isset( $row['field_po_details_qty_received'] ) ? (float) $row['field_po_details_qty_received'] : 0.0,
			];
		}

		return $skus;
	}

	/**
	 * Get existing SKU data from database for comparison.
	 *
	 * @param int $post_id Purchase order post ID
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_existing_sku_data( int $post_id ): array {
		$skus = function_exists( 'get_field' ) ? get_field( 'skus', $post_id, false ) : null;
		if ( ! is_array( $skus ) ) {
			return [];
		}

		$result = [];
		foreach ( $skus as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$sku_value = '';
			if ( isset( $row['sku'] ) ) {
				$sku_value = sanitize_text_field( $row['sku'] );
			} elseif ( isset( $row['field_po_details_sku'] ) ) {
				$sku_value = sanitize_text_field( $row['field_po_details_sku'] );
			}

			// Skip rows that don't have a SKU stored yet.
			if ( $sku_value === '' ) {
				continue;
			}

			$order_qty = 0.0;
			if ( isset( $row['order_qty'] ) ) {
				$order_qty = (float) $row['order_qty'];
			} elseif ( isset( $row['field_po_details_order_qty'] ) ) {
				$order_qty = (float) $row['field_po_details_order_qty'];
			}

			$qty_received = 0.0;
			if ( isset( $row['qty_received'] ) ) {
				$qty_received = (float) $row['qty_received'];
			} elseif ( isset( $row['field_po_details_qty_received'] ) ) {
				$qty_received = (float) $row['field_po_details_qty_received'];
			}

			$result[] = [
				'sku'          => $sku_value,
				'order_qty'    => $order_qty,
				'qty_received' => $qty_received,
			];
		}

		return $result;
	}

	/**
	 * Find existing SKU row by SKU value.
	 *
	 * @param string                           $sku           SKU to find
	 * @param array<int, array<string, mixed>> $existing_skus Existing SKU data
	 *
	 * @return array<string, mixed>|null
	 */
	private function find_existing_sku( string $sku, array $existing_skus ): ?array {
		$sku_normalized = strtolower( trim( $sku ) );

		foreach ( $existing_skus as $existing ) {
			$existing_sku = isset( $existing['sku'] ) ? strtolower( trim( $existing['sku'] ) ) : '';
			if ( $existing_sku === $sku_normalized ) {
				return $existing;
			}
		}

		return null;
	}

	/**
	 * Check if purchase order is fully received (all items have qty_received >= order_qty).
	 *
	 * @param array<int, array<string, mixed>> $existing_skus Existing SKU data
	 *
	 * @return bool
	 */
	private function is_purchase_order_fully_received( array $existing_skus ): bool {
		if ( empty( $existing_skus ) ) {
			return false;
		}

		foreach ( $existing_skus as $sku ) {
			$order_qty    = (float) ( $sku['order_qty'] ?? 0 );
			$qty_received = (float) ( $sku['qty_received'] ?? 0 );

			// If any item is not fully received, PO is not fully received
			if ( $qty_received < $order_qty ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Restore purchase order requirements to backlog when PO is auto-deleted.
	 *
	 * @param int                              $post_id Purchase order post ID
	 * @param array<int, array<string, mixed>> $skus    SKU data
	 */
	private function restore_purchase_order_requirements( int $post_id, array $skus ): void {
		// This would integrate with PurchaseOrderManager::add_requirement()
		// For now, we'll fire an action hook for other services to handle
		do_action( 'quadica_po_auto_deleted', $post_id, $skus );

		$this->log(
			'po_requirements_restored',
			[
				'po_id'      => $post_id,
				'sku_count'  => count( $skus ),
			]
		);
	}

	/**
	 * Log validation failure for debugging.
	 *
	 * @param int                  $post_id Post ID
	 * @param array<string, string> $errors  Validation errors
	 */
	private function log_validation_failure( int $post_id, array $errors ): void {
		$this->log(
			'po_validation_failed',
			[
				'po_id'       => $post_id,
				'error_count' => count( $errors ),
				'errors'      => array_values( $errors ),
			]
		);
	}

	/**
	 * Log auto-deletion event.
	 *
	 * @param int $post_id Post ID
	 */
	private function log_auto_deletion( int $post_id ): void {
		$this->log(
			'po_auto_deleted',
			[
				'po_id'  => $post_id,
				'reason' => 'all_items_zero_quantity',
			]
		);
	}

	/**
	 * Helper to log messages via LoggingService.
	 *
	 * @param string               $message Log message
	 * @param array<string, mixed> $context Log context
	 */
	private function log( string $message, array $context = [] ): void {
		if ( $this->logger ) {
			// LoggingService::info() only accepts string $message parameter
			// Encode context as JSON suffix if provided
			$log_message = $message;
			if ( ! empty( $context ) ) {
				$log_message .= ' ' . wp_json_encode( $context );
			}
			$this->logger->info( $log_message );
		}
	}

	/**
	 * Build concise snapshot of SKU rows for debugging.
	 *
	 * @param array<int, array<string, mixed>> $skus SKU rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function get_sku_debug_snapshot( array $skus ): array {
		$snapshot = [];

		foreach ( $skus as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$sku_value = '';
			if ( isset( $row['sku'] ) ) {
				$sku_value = sanitize_text_field( (string) $row['sku'] );
			} elseif ( isset( $row['field_po_details_sku'] ) ) {
				$sku_value = sanitize_text_field( (string) $row['field_po_details_sku'] );
			}

			$order_qty = null;
			if ( isset( $row['order_qty'] ) ) {
				$order_qty = (float) $row['order_qty'];
			} elseif ( isset( $row['field_po_details_order_qty'] ) ) {
				$order_qty = (float) $row['field_po_details_order_qty'];
			}

			$qty_received = null;
			if ( isset( $row['qty_received'] ) ) {
				$qty_received = (float) $row['qty_received'];
			} elseif ( isset( $row['field_po_details_qty_received'] ) ) {
				$qty_received = (float) $row['field_po_details_qty_received'];
			}

			$snapshot[] = [
				'sku'          => $sku_value,
				'order_qty'    => $order_qty,
				'qty_received' => $qty_received,
			];

			if ( count( $snapshot ) >= 10 ) {
				break;
			}
		}

		return $snapshot;
	}
}
