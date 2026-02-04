/**
 * Live Adjustment Columns JavaScript
 *
 * Handles inline editing of product thresholds (stock_alert, preferred_stock, order_increment)
 * on the PO Candidates list table with debounced recalculation.
 *
 * @package QuadicaPurchasingManagement
 */

(function($) {
	'use strict';

	// Abort if config not available
	if (typeof qpmLiveAdjustment === 'undefined') {
		console.warn('[QPM] Live adjustment config not found');
		return;
	}

	var config = qpmLiveAdjustment;

	/**
	 * Track pending saves and recalculations per candidate
	 */
	var pendingSaves = {};
	var recalcTimers = {};
	var modifiedCandidates = {};

	/**
	 * Set cell state for visual feedback
	 * @param {jQuery} $cell The .qpm-threshold-cell element
	 * @param {string} state One of: '', 'saving', 'saved', 'error', 'recalculating'
	 */
	function setCellState($cell, state) {
		var $status = $cell.find('.qpm-threshold-status');

		$cell.removeClass('saving saved error recalculating');

		if (state) {
			$cell.addClass(state);
			$status.addClass('visible');
		} else {
			$status.removeClass('visible');
		}
	}

	/**
	 * Clear cell state after delay
	 * @param {jQuery} $cell The .qpm-threshold-cell element
	 * @param {number} delay Milliseconds to wait
	 */
	function clearCellStateAfterDelay($cell, delay) {
		setTimeout(function() {
			setCellState($cell, '');
		}, delay || 2000);
	}

	/**
	 * Save a threshold value via AJAX
	 * @param {jQuery} $input The input element
	 */
	function saveThreshold($input) {
		var $cell = $input.closest('.qpm-threshold-cell');
		var productId = $input.data('product-id');
		var metaKey = $input.data('meta-key');
		var candidateId = $input.data('candidate-id');
		var sku = $input.data('sku');
		var value = $input.val().trim();

		// Validate value
		var minValue = metaKey === 'order_increment' ? 1 : 0;
		if (value !== '' && (isNaN(parseInt(value, 10)) || parseInt(value, 10) < minValue)) {
			setCellState($cell, 'error');
			clearCellStateAfterDelay($cell, 3000);
			return;
		}

		// Track this save
		var saveKey = productId + '_' + metaKey;
		if (pendingSaves[saveKey]) {
			pendingSaves[saveKey].abort();
		}

		setCellState($cell, 'saving');

		pendingSaves[saveKey] = $.ajax({
			url: config.ajaxUrl,
			type: 'POST',
			data: {
				action: 'qpm_save_product_threshold',
				nonce: config.saveNonce,
				product_id: productId,
				meta_key: metaKey,
				value: value
			},
			success: function(response) {
				if (response.success) {
					// Update input with normalized value
					if (response.data.value !== '') {
						$input.val(response.data.value);
					}

					setCellState($cell, 'saved');
					clearCellStateAfterDelay($cell, 2000);

					// Mark candidate for recalculation
					if (!modifiedCandidates[candidateId]) {
						modifiedCandidates[candidateId] = {
							sku: sku,
							fields: []
						};
					}
					modifiedCandidates[candidateId].fields.push(metaKey);

					// Schedule debounced recalculation
					scheduleRecalculation(candidateId, sku);
				} else {
					console.error('[QPM] Save failed:', response.data?.message);
					setCellState($cell, 'error');
					clearCellStateAfterDelay($cell, 3000);
				}
			},
			error: function(xhr, status, error) {
				if (status !== 'abort') {
					console.error('[QPM] Save AJAX error:', status, error);
					setCellState($cell, 'error');
					clearCellStateAfterDelay($cell, 3000);
				}
			},
			complete: function() {
				delete pendingSaves[saveKey];
			}
		});
	}

	/**
	 * Schedule a debounced recalculation for a candidate
	 * @param {number} candidateId
	 * @param {string} sku
	 */
	function scheduleRecalculation(candidateId, sku) {
		// Clear any existing timer
		if (recalcTimers[candidateId]) {
			clearTimeout(recalcTimers[candidateId]);
		}

		// Set new timer
		recalcTimers[candidateId] = setTimeout(function() {
			runRecalculation(candidateId, sku);
		}, config.debounceDelay);
	}

	/**
	 * Run recalculation for a candidate
	 * @param {number} candidateId
	 * @param {string} sku
	 */
	function runRecalculation(candidateId, sku) {
		delete recalcTimers[candidateId];
		delete modifiedCandidates[candidateId];

		// Find the row
		var $row = $('#post-' + candidateId);
		if (!$row.length) {
			return;
		}

		// Set recalculating state on all threshold cells in this row
		$row.addClass('qpm-recalculating');
		$row.find('.qpm-threshold-cell').each(function() {
			setCellState($(this), 'recalculating');
		});

		$.ajax({
			url: config.ajaxUrl,
			type: 'POST',
			data: {
				action: 'qpm_recalculate_candidate',
				nonce: config.recalcNonce,
				candidate_id: candidateId,
				sku: sku
			},
			success: function(response) {
				if (response.success) {
					var data = response.data;

					// Update reorder_qty column if visible
					var $reorderCell = $row.find('td.column-acf-field_candidates_reorder_qty');
					if ($reorderCell.length && data.reorder_qty !== undefined) {
						// ACP renders this differently, try to update the value
						var $reorderValue = $reorderCell.find('.acf-field-candidates-reorder-qty, .value');
						if ($reorderValue.length) {
							$reorderValue.text(data.reorder_qty);
						} else {
							// Fallback: update cell text directly
							$reorderCell.text(data.reorder_qty);
						}
					}

					// Update line_total column if visible and value provided
					if (data.line_total !== null) {
						var $lineTotalCell = $row.find('td.column-acf-field_candidate_line_total');
						if ($lineTotalCell.length) {
							var formattedTotal = '$' + parseFloat(data.line_total).toFixed(4);
							var $lineTotalValue = $lineTotalCell.find('.acf-field-candidate-line-total, .value');
							if ($lineTotalValue.length) {
								$lineTotalValue.text(formattedTotal);
							} else {
								$lineTotalCell.text(formattedTotal);
							}
						}
					}

					// Update the threshold inputs with fresh values from metrics
					if (data.metrics) {
						updateThresholdInputs($row, data.metrics);
					}

					// Clear recalculating state
					$row.removeClass('qpm-recalculating');
					$row.find('.qpm-threshold-cell').each(function() {
						setCellState($(this), 'saved');
						clearCellStateAfterDelay($(this), 2000);
					});
				} else {
					console.error('[QPM] Recalculation failed:', response.data?.message);
					$row.removeClass('qpm-recalculating');
					$row.find('.qpm-threshold-cell').each(function() {
						setCellState($(this), 'error');
						clearCellStateAfterDelay($(this), 3000);
					});
				}
			},
			error: function(xhr, status, error) {
				console.error('[QPM] Recalculation AJAX error:', status, error);
				$row.removeClass('qpm-recalculating');
				$row.find('.qpm-threshold-cell').each(function() {
					setCellState($(this), 'error');
					clearCellStateAfterDelay($(this), 3000);
				});
			}
		});
	}

	/**
	 * Update threshold inputs with values from metrics
	 * @param {jQuery} $row The table row
	 * @param {Object} metrics The metrics object from recalculation
	 */
	function updateThresholdInputs($row, metrics) {
		var mapping = {
			'stock_alert': metrics.stock_alert,
			'preferred_stock': metrics.preferred_stock,
			'order_increment': metrics.order_increment
		};

		$row.find('.qpm-threshold-input').each(function() {
			var $input = $(this);
			var metaKey = $input.data('meta-key');
			if (mapping[metaKey] !== undefined) {
				$input.val(mapping[metaKey]);
			}
		});
	}

	/**
	 * Handle input change with debounce
	 */
	var inputTimers = {};

	function handleInputChange($input) {
		var inputKey = $input.data('product-id') + '_' + $input.data('meta-key');

		// Clear existing timer for this input
		if (inputTimers[inputKey]) {
			clearTimeout(inputTimers[inputKey]);
		}

		// Debounce the save (300ms)
		inputTimers[inputKey] = setTimeout(function() {
			saveThreshold($input);
			delete inputTimers[inputKey];
		}, 300);
	}

	/**
	 * Initialize event handlers
	 */
	$(document).ready(function() {
		// Handle input changes (covers typing and paste)
		$(document).on('input', '.qpm-threshold-input', function() {
			handleInputChange($(this));
		});

		// Handle blur (immediate save if value changed)
		$(document).on('blur', '.qpm-threshold-input', function() {
			var $input = $(this);
			var inputKey = $input.data('product-id') + '_' + $input.data('meta-key');

			// If there's a pending timer, trigger save immediately
			if (inputTimers[inputKey]) {
				clearTimeout(inputTimers[inputKey]);
				delete inputTimers[inputKey];
				saveThreshold($input);
			}
		});

		// Prevent form submission on Enter key
		$(document).on('keydown', '.qpm-threshold-input', function(e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				$(this).blur();
			}
		});

		// Handle keyboard navigation between cells
		$(document).on('keydown', '.qpm-threshold-input', function(e) {
			var $input = $(this);
			var $cell = $input.closest('td');
			var $row = $cell.closest('tr');
			var $targetInput;

			if (e.key === 'Tab') {
				// Let default Tab behavior work
				return;
			}

			if (e.key === 'ArrowDown') {
				// Move to same column in next row
				var colIndex = $cell.index();
				var $nextRow = $row.next('tr');
				if ($nextRow.length) {
					$targetInput = $nextRow.find('td').eq(colIndex).find('.qpm-threshold-input');
					if ($targetInput.length) {
						e.preventDefault();
						$targetInput.focus().select();
					}
				}
			} else if (e.key === 'ArrowUp') {
				// Move to same column in previous row
				var colIndex = $cell.index();
				var $prevRow = $row.prev('tr');
				if ($prevRow.length) {
					$targetInput = $prevRow.find('td').eq(colIndex).find('.qpm-threshold-input');
					if ($targetInput.length) {
						e.preventDefault();
						$targetInput.focus().select();
					}
				}
			}
		});
	});

})(jQuery);
