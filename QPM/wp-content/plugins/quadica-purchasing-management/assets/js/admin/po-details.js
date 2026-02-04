(function($) {
    'use strict';

    const selectors = {
        repeater: '.acf-field[data-name="skus"]',
        row: '.acf-row',
        // Use name attribute (guaranteed by ACF) instead of data-name
        orderQty: 'input[name*="[field_po_details_order_qty]"]',
        qtyReceived: 'input[name*="[field_po_details_qty_received]"]',
        outstanding: 'input[name*="[field_po_details_outstanding_balance]"]',
        sku: 'input[name*="[field_po_details_sku]"]',
        warehouseBin: 'input[name*="[field_po_details_warehouse_bin]"]',
        vendorPrice: 'input[name*="[field_po_details_vendor_price]"]',
        lineTotal: 'input[name*="[field_po_details_line_total]"]'
    };

    const binCache = {};

    const hasAjaxSupport = () => typeof window.qpmPoDetails === 'object' && window.qpmPoDetails !== null;

    const parseQuantity = (value) => {
        const number = parseFloat(value);
        return Number.isFinite(number) ? number : 0;
    };

    const formatQuantity = (value) => {
        if (!Number.isFinite(value)) {
            return '';
        }

        if (Number.isInteger(value)) {
            return String(value);
        }

        return value.toFixed(4).replace(/\.0+$/, '').replace(/0+$/, '').replace(/\.$/, '');
    };

    const updateOutstanding = ($row) => {
        // Guard against empty selectors
        const $orderQtyInput = $row.find(selectors.orderQty);
        const $receivedQtyInput = $row.find(selectors.qtyReceived);
        const $outstanding = $row.find(selectors.outstanding);

        if (!$orderQtyInput.length || !$receivedQtyInput.length || !$outstanding.length) {
            console.warn('[QPM] Could not find required fields for balance calculation', {
                orderQtyFound: $orderQtyInput.length,
                receivedQtyFound: $receivedQtyInput.length,
                outstandingFound: $outstanding.length
            });
            return;
        }

        const orderQty = parseQuantity($orderQtyInput.val());
        const receivedQty = parseQuantity($receivedQtyInput.val());
        const outstandingQty = Math.max(orderQty - receivedQty, 0);

        $outstanding.val(formatQuantity(outstandingQty));
    };

    const updateLineTotal = ($row) => {
        const $orderQty = $row.find(selectors.orderQty);
        const $vendorPrice = $row.find(selectors.vendorPrice);
        const $lineTotal = $row.find(selectors.lineTotal);

        if (!$orderQty.length || !$vendorPrice.length || !$lineTotal.length) {
            return;
        }

        const orderQty = parseQuantity($orderQty.val());
        const vendorPrice = parseQuantity($vendorPrice.val());
        const lineTotal = orderQty * vendorPrice;

        // Format with 4 decimal places
        $lineTotal.val(lineTotal.toFixed(4));
    };

    const requestWarehouseBin = (sku, callback) => {
        if (!hasAjaxSupport()) {
            callback('');
            return;
        }

        const trimmedSku = sku.trim();
        if (trimmedSku === '') {
            callback('');
            return;
        }

        if (Object.prototype.hasOwnProperty.call(binCache, trimmedSku)) {
            callback(binCache[trimmedSku]);
            return;
        }

        $.ajax({
            url: window.qpmPoDetails.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'qpm_get_warehouse_bin',
                nonce: window.qpmPoDetails.nonce,
                sku: trimmedSku
            }
        }).done((response) => {
            if (response && response.success && response.data) {
                const binValue = response.data.warehouse_bin ? String(response.data.warehouse_bin) : '';
                binCache[trimmedSku] = binValue;
                callback(binValue);
                return;
            }

            callback('');
        }).fail(() => {
            callback('');
        });
    };

    const handleWarehouseBin = ($row) => {
        const $sku = $row.find(selectors.sku);
        const $bin = $row.find(selectors.warehouseBin);

        // Warehouse bin field may not exist yet - only process if both fields are present
        if (!$sku.length) {
            return;
        }

        // If warehouse_bin field doesn't exist, skip silently
        if (!$bin.length) {
            return;
        }

        const applyBin = () => {
            const sku = $sku.val();
            if (!sku) {
                $bin.val('');
                return;
            }

            requestWarehouseBin(sku, (value) => {
                if ($sku.val() === sku) {
                    $bin.val(value);
                }
            });
        };

        $sku.on('change.qpm blur.qpm', applyBin);

        if ($sku.val()) {
            applyBin();
        }
    };

    const lockRowIfReceived = ($row) => {
        const $received = $row.find(selectors.qtyReceived);
        if (!$received.length) {
            return;
        }

        const qtyReceived = parseQuantity($received.val());
        const $deleteButton = $row.find('.acf-icon.-minus');

        if (qtyReceived !== 0) {
            // Disable delete button
            $deleteButton.addClass('disabled').css({
                'opacity': '0.3',
                'pointer-events': 'none',
                'cursor': 'not-allowed'
            }).attr('title', 'Cannot delete row with received quantity');
        } else {
            // Enable delete button
            $deleteButton.removeClass('disabled').css({
                'opacity': '',
                'pointer-events': '',
                'cursor': ''
            }).attr('title', '');
        }
    };

    const enhanceRow = ($row) => {
        if (!$row || !$row.length) {
            return;
        }

        const $order = $row.find(selectors.orderQty);
        const $received = $row.find(selectors.qtyReceived);
        const $outstanding = $row.find(selectors.outstanding);
        const $vendorPrice = $row.find(selectors.vendorPrice);

        if ($order.length && $received.length) {
            const recalc = () => updateOutstanding($row);
            $order.on('input.qpm change.qpm', recalc);
            $received.on('input.qpm change.qpm', recalc);
            recalc();
        }

        // Calculate line total when order qty or vendor price changes
        if ($order.length && $vendorPrice.length) {
            const recalcTotal = () => updateLineTotal($row);
            $order.on('input change keyup', recalcTotal);
            $vendorPrice.on('input change keyup', recalcTotal);
            recalcTotal();
        }

        // Add click handler to Qty Received field
        if ($received.length && $outstanding.length) {
            $received.on('click.qpm', function() {
                const outstandingValue = parseQuantity($outstanding.val());
                const receivedValue = parseQuantity($(this).val());
                const calculation = outstandingValue - receivedValue;
                console.log('Outstanding Balance - Qty Received:', calculation);
            });
        }

        // Lock/unlock row based on qty_received value
        if ($received.length) {
            $received.on('input.qpm change.qpm', () => lockRowIfReceived($row));
            lockRowIfReceived($row);
        }

        handleWarehouseBin($row);
    };

    const moveSubmitButton = () => {
        const $repeater = $(selectors.repeater);
        const $submit = $('.acf-form-submit');
        if (!$repeater.length || !$submit.length) {
            return;
        }

        const wrapperId = 'qpm-po-submit-wrapper';
        let $wrapper = $('#' + wrapperId);
        if (!$wrapper.length) {
            $wrapper = $('<div>', { id: wrapperId, class: 'qpm-po-submit-wrapper' });
            $wrapper.insertAfter($repeater);
        }

        if (!$wrapper.find('.acf-form-submit').length) {
            $wrapper.append($submit);
        }
    };

    const bootstrapRows = (context) => {
        const $context = context ? $(context) : $(document);
        $context.find(selectors.row).each((_, element) => {
            enhanceRow($(element));
        });
        moveSubmitButton();
    };

    $(document).ready(() => {
        bootstrapRows(document);
    });

    if (window.acf && typeof window.acf.addAction === 'function') {
        window.acf.addAction('ready', () => {
            bootstrapRows(document);
        });

        window.acf.addAction('append', ($el) => {
            bootstrapRows($el);
        });
    }
})(jQuery);
