/**
 * PO Receiving - Balance Calculator
 *
 * Automatically calculates outstanding_balance = order_qty - qty_received
 * Runs on page load and whenever qty_received changes
 */

(function($) {
    'use strict';

    if (window.qpmBalanceCalculatorInitialized) {
        return;
    }
    window.qpmBalanceCalculatorInitialized = true;

    /**
     * Calculate outstanding balance for a single row
     * @param {jQuery} $row The ACF repeater row
     */
    function calculateRowBalance($row) {
        const $orderQty = $row.find('input[name*="[field_po_details_order_qty]"]');
        const $qtyReceived = $row.find('input[name*="[field_po_details_qty_received]"]');
        const $balance = $row.find('input[name*="[field_po_details_outstanding_balance]"]');

        if ($orderQty.length && $balance.length) {
            const orderVal = parseFloat($orderQty.val()) || 0;
            const receivedVal = parseFloat($qtyReceived.val()) || 0;
            const balanceVal = orderVal - receivedVal;

            console.log('[QPM] Balance calc:', {
                order_qty: orderVal,
                qty_received: receivedVal,
                outstanding_balance: balanceVal
            });

            $balance.val(balanceVal);
        }
    }

    /**
     * Initialize balance calculator on all existing rows
     */
    function initBalanceCalculator() {
        console.log('[QPM] Initializing balance calculator');

        // Calculate for all existing rows
        const $rows = $('.acf-row');
        console.log('[QPM] Found rows for calculation:', $rows.length);

        $rows.each(function() {
            calculateRowBalance($(this));
        });

        // Watch for changes to qty_received and order_qty fields
        $(document).off('input.balanceCalc change.balanceCalc');
        $(document).on('input.balanceCalc change.balanceCalc',
            'input[name*="qty_received"], input[name*="order_qty"]',
            function() {
                const $row = $(this).closest('tr');
                calculateRowBalance($row);
            }
        );

        // Handle new rows added to repeater
        if (typeof acf !== 'undefined') {
            acf.addAction('append', function($el) {
                if ($el.closest('[data-name="skus"]').length) {
                    calculateRowBalance($el);
                }
            });
        }
    }

    // Initialize when DOM is ready
    $(document).ready(function() {
        initBalanceCalculator();
    });

    // Re-initialize on ACF ready (for AJAX-loaded content)
    if (typeof acf !== 'undefined') {
        acf.addAction('ready', initBalanceCalculator);
    }

})(jQuery);
