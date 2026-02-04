(function($) {
    'use strict';

    const selectors = {
        repeater: '.acf-field[data-name="skus"]',
        row: '.acf-row',
        sku: 'input[name*="[field_po_details_sku]"]',
        orderQty: 'input[name*="[field_po_details_order_qty]"]',
        qtyReceived: 'input[name*="[field_po_details_qty_received]"]',
        form: 'form.acf-form',
        submitButton: '.acf-form-submit input[type="submit"]'
    };

    const state = {
        initialData: {},
        duplicateValidationTimer: null
    };

    /**
     * Store initial PO data for validation comparison.
     */
    const captureInitialState = () => {
        const $repeater = $(selectors.repeater);
        if (!$repeater.length) {
            return;
        }

        $repeater.find(selectors.row).each((index, element) => {
            const $row = $(element);

            // Skip clone template row
            if ($row.hasClass('acf-clone')) {
                return;
            }

            const sku = $row.find(selectors.sku).val();
            const orderQty = parseFloat($row.find(selectors.orderQty).val()) || 0;
            const qtyReceived = parseFloat($row.find(selectors.qtyReceived).val()) || 0;

            if (sku) {
                state.initialData[sku] = {
                    orderQty: orderQty,
                    qtyReceived: qtyReceived,
                    index: index
                };
            }
        });

        console.log('[QPM Validation] Initial state captured:', state.initialData);
    };

    /**
     * Validate quantity reduction.
     *
     * Rule: Cannot reduce order_qty below qty_received
     */
    const validateQuantityReduction = ($row) => {
        const sku = $row.find(selectors.sku).val();
        const $orderQty = $row.find(selectors.orderQty);
        const qtyReceived = parseFloat($row.find(selectors.qtyReceived).val()) || 0;
        const newOrderQty = parseFloat($orderQty.val()) || 0;

        // No validation needed if SKU not in initial state (new row)
        if (!sku || !state.initialData[sku]) {
            removeFieldError($orderQty);
            return true;
        }

        const initialOrderQty = state.initialData[sku].orderQty;

        // Check if quantity is being reduced below qty_received
        if (newOrderQty < initialOrderQty && newOrderQty < qtyReceived) {
            const message = 'Cannot reduce Order Qty below Qty Received (' + Math.floor(qtyReceived) + ' units already received)';
            addFieldError($orderQty, message);
            return false;
        }

        removeFieldError($orderQty);
        return true;
    };

    /**
     * Validate quantity increase on fully received PO.
     *
     * Rule: Cannot increase order_qty if PO is fully received
     */
    const validateQuantityIncreaseOnReceived = () => {
        const isFullyReceived = checkIfFullyReceived();
        if (!isFullyReceived) {
            return true;
        }

        let hasErrors = false;

        $(selectors.repeater).find(selectors.row).each((index, element) => {
            const $row = $(element);

            // Skip clone template row
            if ($row.hasClass('acf-clone')) {
                return;
            }

            const sku = $row.find(selectors.sku).val();
            const $orderQty = $row.find(selectors.orderQty);
            const newOrderQty = parseFloat($orderQty.val()) || 0;

            // Check if this is a new SKU being added
            if (!state.initialData[sku]) {
                addFieldError($row.find(selectors.sku), 'Cannot add new SKU to a fully received purchase order');
                hasErrors = true;
                return;
            }

            const initialOrderQty = state.initialData[sku].orderQty;

            // Check if quantity is being increased
            if (newOrderQty > initialOrderQty) {
                addFieldError($orderQty, 'Cannot increase Order Qty on a fully received purchase order');
                hasErrors = true;
            } else {
                removeFieldError($orderQty);
            }
        });

        return !hasErrors;
    };

    /**
     * Validate duplicate SKUs.
     *
     * Rule: Cannot have duplicate SKUs on same PO
     */
    const validateDuplicateSKUs = () => {
        const seenSKUs = {};
        let hasErrors = false;

        $(selectors.repeater).find(selectors.row).each((index, element) => {
            const $row = $(element);

            // Skip clone template row
            if ($row.hasClass('acf-clone')) {
                return;
            }

            const $skuField = $row.find(selectors.sku);
            const sku = $skuField.val();

            if (!sku) {
                return;
            }

            const skuNormalized = sku.toLowerCase().trim();

            if (seenSKUs[skuNormalized]) {
                addFieldError($skuField, 'SKU "' + sku + '" is already on this purchase order');
                hasErrors = true;
            } else {
                seenSKUs[skuNormalized] = true;
                removeFieldError($skuField);
            }
        });

        return !hasErrors;
    };

    /**
     * Check if PO is fully received (all items have qty_received >= order_qty).
     */
    const checkIfFullyReceived = () => {
        let fullyReceived = true;

        for (const sku in state.initialData) {
            const data = state.initialData[sku];
            if (data.qtyReceived < data.orderQty) {
                fullyReceived = false;
                break;
            }
        }

        return fullyReceived && Object.keys(state.initialData).length > 0;
    };

    /**
     * Add validation error styling to field.
     */
    const addFieldError = ($field, message) => {
        if (!$field || !$field.length) {
            return;
        }

        // Add error class
        $field.addClass('qpm-validation-error');

        // Add error message tooltip
        const errorId = 'qpm-error-' + $field.attr('name').replace(/\[|\]/g, '_');
        let $errorMessage = $('#' + errorId);

        if (!$errorMessage.length) {
            $errorMessage = $('<span>', {
                id: errorId,
                class: 'qpm-validation-message',
                text: message
            });
            $field.after($errorMessage);
        } else {
            $errorMessage.text(message);
        }
    };

    /**
     * Remove validation error styling from field.
     */
    const removeFieldError = ($field) => {
        if (!$field || !$field.length) {
            return;
        }

        $field.removeClass('qpm-validation-error');

        const errorId = 'qpm-error-' + $field.attr('name').replace(/\[|\]/g, '_');
        $('#' + errorId).remove();
    };

    /**
     * Run all validation rules.
     */
    const runAllValidations = () => {
        let isValid = true;

        // Validate each row for quantity reduction
        $(selectors.repeater).find(selectors.row).each((index, element) => {
            const $row = $(element);

            // Skip clone template row
            if ($row.hasClass('acf-clone')) {
                return;
            }

            if (!validateQuantityReduction($row)) {
                isValid = false;
            }
        });

        // Validate quantity increase on received PO
        if (!validateQuantityIncreaseOnReceived()) {
            isValid = false;
        }

        // Validate duplicate SKUs
        if (!validateDuplicateSKUs()) {
            isValid = false;
        }

        return isValid;
    };

    /**
     * Attach validation to form submission.
     */
    const attachFormValidation = () => {
        const $form = $(selectors.form);
        if (!$form.length) {
            return;
        }

        // Intercept ACF form validation
        if (window.acf && typeof window.acf.addAction === 'function') {
            window.acf.addAction('validation_begin', () => {
                console.log('[QPM Validation] Running client-side validation');
                runAllValidations();
            });
        }

        // Also attach to form submit as fallback
        $form.on('submit.qpm-validation', (e) => {
            if (!runAllValidations()) {
                console.log('[QPM Validation] Validation failed, preventing form submission');
                // Don't prevent default - let ACF handle validation display
                // ACF will show errors via acf_add_validation_error() on server side
            }
        });
    };

    /**
     * Attach real-time validation to fields.
     */
    const attachRealtimeValidation = () => {
        // Validate quantity reduction on blur
        $(document).on('blur.qpm-validation', selectors.orderQty, function() {
            const $row = $(this).closest(selectors.row);
            validateQuantityReduction($row);
        });

        // Validate duplicate SKUs on SKU field change (debounced)
        $(document).on('input.qpm-validation change.qpm-validation', selectors.sku, function() {
            clearTimeout(state.duplicateValidationTimer);
            state.duplicateValidationTimer = setTimeout(() => {
                validateDuplicateSKUs();
            }, 500);
        });
    };

    /**
     * Initialize validation system.
     */
    const init = () => {
        // Only run on quad_purchase_order edit screens
        if (!$('body').hasClass('post-type-quad_purchase_order')) {
            return;
        }

        console.log('[QPM Validation] Initializing purchase order validation');

        captureInitialState();
        attachFormValidation();
        attachRealtimeValidation();
    };

    // Initialize when DOM ready
    $(document).ready(init);

    // Re-initialize when ACF is ready
    if (window.acf && typeof window.acf.addAction === 'function') {
        window.acf.addAction('ready', init);
    }

})(jQuery);
