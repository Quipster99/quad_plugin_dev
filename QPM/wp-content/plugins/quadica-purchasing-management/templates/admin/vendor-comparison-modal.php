<?php
/**
 * Vendor Comparison Modal Template
 *
 * Displays a modal showing all vendor offers for a PO candidate,
 * allowing manual vendor selection.
 *
 * @package QuadicaPurchasingManagement
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>

<div id="qpm-vendor-comparison-modal" class="qpm-modal" style="display: none;">
	<div class="qpm-modal-overlay"></div>
	<div class="qpm-modal-content">
		<div class="qpm-modal-header">
			<h2><?php esc_html_e( 'Compare Vendor Offers', 'quadica-purchasing' ); ?></h2>
			<button type="button" class="qpm-modal-close" aria-label="<?php esc_attr_e( 'Close modal', 'quadica-purchasing' ); ?>">
				<span class="dashicons dashicons-no-alt"></span>
			</button>
		</div>

		<div class="qpm-modal-body">
			<!-- Loading state -->
			<div class="qpm-modal-loading" style="display: none;">
				<span class="spinner is-active"></span>
				<p><?php esc_html_e( 'Loading vendor offers...', 'quadica-purchasing' ); ?></p>
			</div>

			<!-- Error state -->
			<div class="qpm-modal-error" style="display: none;">
				<div class="notice notice-error inline">
					<p class="qpm-modal-error-message"></p>
				</div>
			</div>

			<!-- Empty state -->
			<div class="qpm-modal-empty" style="display: none;">
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'No vendor offers found for this candidate.', 'quadica-purchasing' ); ?></p>
				</div>
			</div>

			<!-- Offers table -->
			<div class="qpm-modal-offers" style="display: none;">
				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th class="qpm-col-select"><?php esc_html_e( 'Select', 'quadica-purchasing' ); ?></th>
							<th class="qpm-col-vendor"><?php esc_html_e( 'Vendor', 'quadica-purchasing' ); ?></th>
							<th class="qpm-col-part"><?php esc_html_e( 'Part Number', 'quadica-purchasing' ); ?></th>
							<th class="qpm-col-price"><?php esc_html_e( 'Unit Price', 'quadica-purchasing' ); ?></th>
							<th class="qpm-col-stock"><?php esc_html_e( 'Stock Available', 'quadica-purchasing' ); ?></th>
							<th class="qpm-col-lead-time"><?php esc_html_e( 'Lead Time (days)', 'quadica-purchasing' ); ?></th>
						</tr>
					</thead>
					<tbody id="qpm-offers-tbody">
						<!-- Rows will be inserted here by JavaScript -->
					</tbody>
				</table>
			</div>
		</div>

		<div class="qpm-modal-footer">
			<button type="button" class="button qpm-modal-cancel"><?php esc_html_e( 'Cancel', 'quadica-purchasing' ); ?></button>
			<button type="button" class="button button-primary qpm-modal-save" disabled><?php esc_html_e( 'Update Selection', 'quadica-purchasing' ); ?></button>
		</div>
	</div>
</div>
