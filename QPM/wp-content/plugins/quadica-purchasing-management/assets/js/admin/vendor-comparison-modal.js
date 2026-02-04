/**
 * Vendor Comparison Modal
 *
 * Handles display and interaction for the vendor comparison modal.
 *
 * @package QuadicaPurchasingManagement
 */

(function($) {
	'use strict';

	/**
	 * Vendor Comparison Modal Class
		 */
		class VendorComparisonModal {
			constructor() {
				this.isListView = $('body').hasClass('post-type-quad_po_candidate') && $('body').hasClass('edit-php');
				this.$modal = $('#qpm-vendor-comparison-modal');
				this.$overlay = this.$modal.find('.qpm-modal-overlay');
			this.$closeBtn = this.$modal.find('.qpm-modal-close, .qpm-modal-cancel');
			this.$saveBtn = this.$modal.find('.qpm-modal-save');
			this.$tbody = this.$modal.find('#qpm-offers-tbody');

			this.$loading = this.$modal.find('.qpm-modal-loading');
			this.$error = this.$modal.find('.qpm-modal-error');
			this.$empty = this.$modal.find('.qpm-modal-empty');
			this.$offersTable = this.$modal.find('.qpm-modal-offers');

			// Ensure empty/error containers have fallback markup
			const errorIsEmpty = this.$error.length && this.$error.children().length === 0 && this.$error.text().trim() === '';
			if (errorIsEmpty) {
				this.$error.append(
					$('<div>').addClass('notice notice-error inline').append(
						$('<p>').addClass('qpm-modal-error-message')
					)
				);
			}

			const emptyIsEmpty = this.$empty.length && this.$empty.children().length === 0 && this.$empty.text().trim() === '';
			if (emptyIsEmpty) {
				this.$empty.append(
					$('<div>').addClass('notice notice-warning inline').append(
						$('<p>').addClass('qpm-modal-empty-message').text(
							(window.qpmVendorComparison && window.qpmVendorComparison.messages && window.qpmVendorComparison.messages.empty) ||
							'No vendor offers found for this candidate.'
						)
					)
				);
			}

			this.candidateId = 0;
			this.currentVendor = '';
			this.selectedVendor = '';
			this.requiredQty = 0;

			this.init();
		}

		/**
		 * Initialize event listeners
		 */
		init() {
			// Close modal events
			this.$closeBtn.on('click', () => this.close());
			this.$overlay.on('click', () => this.close());

			// ESC key to close
			$(document).on('keydown', (e) => {
				if (e.key === 'Escape' && this.$modal.is(':visible')) {
					this.close();
				}
			});

			// Save button click
			this.$saveBtn.on('click', () => this.saveSelection());

			// Radio button change
			this.$modal.on('change', 'input[name="vendor_selection"]', (e) => {
				const $radio = $(e.target);
				this.selectedVendor = $radio.val();
				this.$saveBtn.prop('disabled', false);
			});
		}

		/**
		 * Open modal and load vendor offers
		 *
		 * @param {number} candidateId - The PO candidate post ID
		 */
		open(candidateId) {
			this.candidateId = candidateId;
			this.selectedVendor = '';

			// Show modal
			this.$modal.fadeIn(200);

			// Reset state
			this.showLoading();
			this.$saveBtn.prop('disabled', true);

			// Load offers via AJAX
			this.loadOffers();
		}

		/**
		 * Close the modal
		 */
		close() {
			this.$modal.fadeOut(200);
			this.candidateId = 0;
			this.selectedVendor = '';
			this.currentVendor = '';
		}

		/**
		 * Show loading state
		 */
		showLoading() {
			this.$loading.show();
			this.$error.hide();
			this.$empty.hide();
			this.$offersTable.hide();
		}

		/**
		 * Show error state
		 *
		 * @param {string} message - Error message to display
		 */
		showError(message) {
			this.$loading.hide();
			this.$error.find('.qpm-modal-error-message').text(message);
			this.$error.show();
			this.$empty.hide();
			this.$offersTable.hide();
		}

		/**
		 * Show empty state
		 */
		showEmpty() {
			this.$loading.hide();
			this.$error.hide();
			this.$empty.show();
			this.$offersTable.hide();
		}

		/**
		 * Show offers table
		 */
		showOffers() {
			this.$loading.hide();
			this.$error.hide();
			this.$empty.hide();
			this.$offersTable.show();
		}

		/**
		 * Load vendor offers via AJAX
		 */
		loadOffers() {
			console.log('[QPM] Vendor comparison loadOffers triggered for candidate', this.candidateId);

			if (typeof window.qpmVendorComparison === 'undefined' || typeof qpmVendorComparison.ajaxUrl === 'undefined') {
				this.showError('Vendor comparison configuration is missing. Please reload the page and try again.');
				console.error('[QPM] qpmVendorComparison config missing or undefined.', window.qpmVendorComparison);
				return;
			}

			$.ajax({
				url: qpmVendorComparison.ajaxUrl,
				type: 'POST',
				data: {
					action: 'qpm_get_vendor_offers',
					nonce: qpmVendorComparison.nonce,
					candidate_id: this.candidateId
				},
				success: (response) => {
					if (typeof response !== 'object' || response === null) {
						this.showError('Unexpected response format received while loading vendor offers.');
						console.error('[QPM] Vendor comparison AJAX returned non-object response:', response);
						return;
					}

					console.log('[QPM] Vendor comparison AJAX response:', response);

					if (response.success) {
						this.renderOffers(response.data);
					} else {
						this.showError(response.data?.message || 'Failed to load vendor offers.');
						console.error('[QPM] Vendor comparison AJAX error response:', response);
					}
				},
				error: (xhr, status, error) => {
					this.showError('An error occurred while loading vendor offers. Please try again.');
					console.error('[QPM] Vendor comparison AJAX request failed:', status, error, xhr?.responseText);
				}
			});
		}

		/**
		 * Render vendor offers in the table
		 *
		 * @param {Object} data - Response data containing offers and metadata
		 */
			renderOffers(data) {
				if (typeof data !== 'object' || data === null) {
					this.showError('Unexpected data format received while loading vendor offers.');
					console.error('[QPM] Vendor comparison renderOffers received invalid data:', data);
					return;
			}

			console.log('[QPM] Vendor comparison renderOffers payload:', data);

			const { offers, current_vendor, required_qty } = data;

			this.currentVendor = current_vendor || '';
			this.requiredQty = parseInt(required_qty, 10) || 0;

			// Check if offers array is empty
			if (!offers || offers.length === 0) {
				this.showEmpty();
				console.warn('[QPM] Vendor comparison returned no offers for candidate', this.candidateId);
				return;
			}

			// Clear existing rows
			this.$tbody.empty();

			// Render each offer as a table row
			if (!Array.isArray(offers)) {
				console.error('[QPM] Vendor comparison offers payload is not an array:', offers);
				this.showError('Vendor offers response was invalid. Please refresh the candidate and try again.');
				return;
			}

			offers.forEach((offer) => {
				this.$tbody.append(this.createOfferRow(offer));
			});

			// Show the table
			this.showOffers();
		}

		/**
		 * Create a table row for a single offer
		 *
		 * @param {Object} offer - Offer data
		 * @returns {jQuery} Table row element
		 */
		createOfferRow(offer) {
			const vendor = offer.vendor || '';
			const partNumber = offer.sku || offer.part_number || '—';
			const unitPrice = parseFloat(offer.unit_price) || 0;
			const stockAvailable = parseInt(offer.quantity_available, 10) || 0;
			const leadTimeDays = parseInt(offer.lead_time_days, 10) || 0;

			const isAutoSelected = vendor === this.currentVendor;
			const isStockSufficient = stockAvailable >= this.requiredQty;

			const $row = $('<tr>').addClass('qpm-offer-row');

			if (isAutoSelected) {
				$row.addClass('qpm-auto-selected');
			}

			// Select radio button
			const $selectCell = $('<td>').addClass('qpm-col-select').css('text-align', 'center');
			const $radio = $('<input>')
				.attr('type', 'radio')
				.attr('name', 'vendor_selection')
				.attr('value', vendor)
				.prop('checked', isAutoSelected);
			$selectCell.append($radio);

			// Vendor name with badge
			const $vendorCell = $('<td>').addClass('qpm-col-vendor');
			const $vendorName = $('<span>').addClass('qpm-vendor-name').text(this.formatVendorName(vendor));
			if (isAutoSelected) {
				$vendorName.append($('<span>').addClass('qpm-auto-badge').text('Auto'));
			}
			$vendorCell.append($vendorName);

			// Part number
			const $partCell = $('<td>').addClass('qpm-col-part').text(partNumber);

			// Unit price
			const $priceCell = $('<td>').addClass('qpm-col-price').css('text-align', 'right');
			const $price = $('<span>').addClass('qpm-price').text(unitPrice.toFixed(2));
			$priceCell.append($price);

			// Stock available
			const $stockCell = $('<td>').addClass('qpm-col-stock').css('text-align', 'right');
			const $stock = $('<span>')
				.addClass('qpm-stock')
				.addClass(isStockSufficient ? 'qpm-stock-sufficient' : 'qpm-stock-insufficient')
				.text(stockAvailable);
			$stockCell.append($stock);

			// Lead time
			const $leadTimeCell = $('<td>').addClass('qpm-col-lead-time').css('text-align', 'right');
			const $leadTime = $('<span>').addClass('qpm-lead-time').text(leadTimeDays);
			$leadTimeCell.append($leadTime);

			// Append all cells (score column removed)
			$row.append($selectCell, $vendorCell, $partCell, $priceCell, $stockCell, $leadTimeCell);

			return $row;
		}

		/**
		 * Format vendor name for display
		 *
		 * @param {string} vendor - Vendor identifier
		 * @returns {string} Formatted vendor name
		 */
		formatVendorName(vendor) {
			const vendorNames = {
				'digikey': 'DigiKey',
				'mouser': 'Mouser',
				'future': 'Future Electronics',
				'manual': 'Manual'
			};

			return vendorNames[vendor] || vendor.charAt(0).toUpperCase() + vendor.slice(1);
		}

		/**
		 * Save vendor selection via AJAX
		 */
		saveSelection() {
			// Validate selection
			if (!this.selectedVendor) {
				// No selection made
				return;
			}

			// Disable save button during request
			this.$saveBtn.prop('disabled', true).text('Saving...');

			$.ajax({
				url: qpmVendorComparison.ajaxUrl,
				type: 'POST',
				data: {
					action: 'qpm_update_vendor_selection',
					nonce: qpmVendorComparison.nonce,
					candidate_id: this.candidateId,
					vendor: this.selectedVendor
				},
				success: (response) => {
					if (response.success) {
						// Update button text immediately before reload - show just vendor name
						const formattedVendor = this.formatVendorName(this.selectedVendor);

						// Update all Compare Vendors buttons for this candidate
						const $buttons = $('.qpm-compare-vendors-button[data-candidate-id="' + this.candidateId + '"]');
						$buttons.each(function() {
							const $btn = $(this);
							const $icon = $btn.find('.dashicons');
							// Preserve icon, update text to just vendor name
							$btn.text(' ' + formattedVendor);
							if ($icon.length) {
								$btn.prepend($icon);
							}
						});

						// Close modal
						this.close();

						// Reload the page to reflect changes
						if (typeof acf !== 'undefined' && acf.unload) {
							// Prevent ACF unsaved changes warning
							acf.unload.active = false;
						}
						window.location.reload();
					} else {
						this.showError(response.data?.message || 'Failed to save vendor selection.');
						this.$saveBtn.prop('disabled', false).text('Update Selection');
					}
				},
				error: (xhr, status, error) => {
					this.showError('An error occurred while saving. Please try again.');
					this.$saveBtn.prop('disabled', false).text('Update Selection');
					console.error('AJAX error:', status, error);
				}
			});
		}
	}

	// Initialize on document ready
	$(document).ready(function() {
		// Only initialize if modal element exists
		if ($('#qpm-vendor-comparison-modal').length === 0) {
			return;
		}

		const modal = new VendorComparisonModal();

		// Expose modal instance globally for the Compare Vendors button
		window.qpmVendorModal = modal;

		const isListView = $('body').hasClass('post-type-quad_po_candidate') && $('body').hasClass('edit-php');

		const injectListViewButtons = () => {
			const $rows = $('.wp-list-table tbody tr');
			if (!$rows.length) {
				return;
			}

			const vendorConfig = (window.qpmVendorComparison && Array.isArray(window.qpmVendorComparison.apiVendors))
				? window.qpmVendorComparison.apiVendors
				: [
					{ value: 'digikey', aliases: ['digikey'] },
					{ value: 'mouser', aliases: ['mouser'] },
					{ value: 'future', aliases: ['future', 'future electronics'] },
				];
			const selectionNeededLabel = (window.qpmVendorComparison && typeof window.qpmVendorComparison.selectionNeededLabel === 'string')
				? window.qpmVendorComparison.selectionNeededLabel.trim().toLowerCase()
				: 'selection needed';

			$rows.each(function() {
				const $row = $(this);
				const rowId = $row.attr('id') || '';
				const match = rowId.match(/post-(\d+)/);
				if (!match) {
					return;
				}

				const candidateId = parseInt(match[1], 10);
				if (!candidateId || Number.isNaN(candidateId)) {
					return;
				}

				const $vendorCell = $row.find('td[data-colname="Vendor"]');
				if (!$vendorCell.length) {
					return;
				}

				const vendorDisplayEl = $vendorCell.find('.qpm-vendor-display');
				let hasSupportedVendor = false;
				const vendorAttr = vendorDisplayEl.data('qpmApiVendor');
				if (vendorAttr) {
					hasSupportedVendor = vendorConfig.some((vendorEntry) => String(vendorEntry.value).toLowerCase() === String(vendorAttr).toLowerCase());
				}

				const vendorTextRaw = vendorDisplayEl.length ? vendorDisplayEl.text().trim() : '';
				const vendorTextLower = vendorTextRaw.toLowerCase();
				if (!hasSupportedVendor) {
					hasSupportedVendor = vendorConfig.some((vendorEntry) => {
						if (!vendorEntry || !Array.isArray(vendorEntry.aliases)) {
							return false;
						}

						return vendorEntry.aliases.some((alias) => vendorTextLower.indexOf(String(alias).toLowerCase()) !== -1);
					});
				}

				const matchesSelectionNeeded = selectionNeededLabel !== '' && vendorTextLower === selectionNeededLabel;
				if (!hasSupportedVendor && matchesSelectionNeeded && vendorAttr) {
					hasSupportedVendor = true;
				}

				if (!hasSupportedVendor) {
					return;
				}

				if ($vendorCell.find('.qpm-compare-vendors-button').length) {
					return;
				}

				// Get vendor display text and format for button label
				let vendorDisplayText = '';
				if (vendorDisplayEl.length) {
					const displayText = vendorDisplayEl.text().trim();
					// Only use vendor name if it's not "Selection Needed"
					if (displayText && displayText.toLowerCase() !== selectionNeededLabel) {
						vendorDisplayText = displayText;
					}
				}

				// Show just vendor name if selected, otherwise "Compare Vendors"
				let buttonLabel = (window.qpmVendorComparison && window.qpmVendorComparison.listButtonLabel) || 'Compare Vendors';
				if (vendorDisplayText) {
					// Capitalize vendor name using formatVendorName
					buttonLabel = modal.formatVendorName(vendorDisplayText);
				}

				const buttonTitle = (window.qpmVendorComparison && window.qpmVendorComparison.listButtonTitle) || buttonLabel;

				const $button = $('<button type="button" class="button button-small button-secondary qpm-compare-vendors-button qpm-vendor-list-button"></button>')
					.attr('data-candidate-id', candidateId)
					.attr('title', buttonTitle);

				$button.append('<span class="dashicons dashicons-chart-bar" aria-hidden="true"></span>');
				$button.append(document.createTextNode(' ' + buttonLabel));

				const $wrapper = $('<div class="qpm-vendor-actions-inline"></div>');
				$wrapper.append($button);

				$vendorCell.append($wrapper);
			});
		};

		if (isListView) {
			injectListViewButtons();

			const tableBody = document.querySelector('.wp-list-table tbody');
			if (tableBody) {
				const observer = new MutationObserver(() => {
					injectListViewButtons();
				});

				observer.observe(tableBody, { childList: true });
			}

			$(document).ajaxComplete(function() {
				injectListViewButtons();
			});
		}

		// Handle Compare Vendors button click
		$(document).on('click', '.qpm-compare-vendors-button', function(e) {
			e.preventDefault();
			const candidateId = $(this).data('candidate-id');
			if (candidateId) {
				modal.open(candidateId);
			}
		});

		// Handle Include on PO checkbox toggle
		$(document).on('change', '.qpm-include-on-po-checkbox', function() {
			const $checkbox = $(this);
			const candidateId = $checkbox.data('candidate-id');
			const checked = $checkbox.is(':checked');

			// Disable checkbox during request
			$checkbox.prop('disabled', true);

			$.ajax({
				url: qpmVendorComparison.ajaxUrl,
				type: 'POST',
				data: {
					action: 'qpm_toggle_include_on_po',
					nonce: qpmVendorComparison.includeOnPoNonce,
					candidate_id: candidateId,
					checked: checked
				},
				success: function(response) {
					if (!response.success) {
						// Revert checkbox on error
						$checkbox.prop('checked', !checked);
						console.error('[QPM] Include on PO toggle failed:', response.data?.message);
					}
				},
				error: function(xhr, status, error) {
					// Revert checkbox on error
					$checkbox.prop('checked', !checked);
					console.error('[QPM] Include on PO toggle AJAX error:', status, error);
				},
				complete: function() {
					$checkbox.prop('disabled', false);
				}
			});
		});
	});

})(jQuery);
