(function($) {
    'use strict';

    console.log('QPM po-sku-autocomplete.js loaded, qpmPoSkuAutocomplete=', window.qpmPoSkuAutocomplete);

    if (!window.qpmPoSkuAutocomplete) {
        console.log('QPM: qpmPoSkuAutocomplete not defined, exiting');
        return;
    }

    const config = {
        minChars: 3,
        maxResults: 10,
        debounceDelay: 300
    };

    let debounceTimer = null;
    let currentRequest = null;
    let $activeInput = null;

    /**
     * Search for products by SKU
     */
    const searchProducts = (query, callback) => {
        if (currentRequest) {
            currentRequest.abort();
        }

        currentRequest = $.ajax({
            url: qpmPoSkuAutocomplete.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'qpm_search_po_products',
                nonce: qpmPoSkuAutocomplete.nonce,
                query: query,
                limit: config.maxResults
            },
            success: (response) => {
                if (response.success && response.data) {
                    callback(response.data);
                } else {
                    callback([]);
                }
            },
            error: () => {
                callback([]);
            },
            complete: () => {
                currentRequest = null;
            }
        });
    };

    /**
     * Show autocomplete dropdown
     */
    const showAutocomplete = ($input, results) => {
        hideAutocomplete();

        if (!results || results.length === 0) {
            return;
        }

        const $dropdown = $('<div>', {
            class: 'qpm-po-autocomplete-dropdown',
            css: {
                position: 'absolute',
                background: '#fff',
                border: '1px solid #ddd',
                borderRadius: '4px',
                boxShadow: '0 2px 8px rgba(0,0,0,0.15)',
                zIndex: 9999,
                minWidth: '400px',
                maxHeight: '300px',
                overflowY: 'auto'
            }
        });

        results.forEach(item => {
            const $item = $('<div>', {
                class: 'qpm-po-autocomplete-item',
                css: {
                    padding: '10px 12px',
                    cursor: 'pointer',
                    borderBottom: '1px solid #f0f0f0'
                },
                html: `
                    <div style="font-weight: bold; margin-bottom: 4px;">${item.sku}</div>
                    <div style="font-size: 12px; color: #666;">${item.description || ''}</div>
                    ${item.vendor_price ? '<div style="font-size: 11px; color: #2271b1; margin-top: 2px;">Price: $' + item.vendor_price + '</div>' : ''}
                `
            });

            $item.on('mouseenter', function() {
                $(this).css('background', '#f5f5f5');
            });

            $item.on('mouseleave', function() {
                $(this).css('background', '#fff');
            });

            $item.on('click', function() {
                selectItem($input, item);
            });

            $dropdown.append($item);
        });

        const offset = $input.offset();
        $dropdown.css({
            top: offset.top + $input.outerHeight() + 2,
            left: offset.left
        });

        $('body').append($dropdown);
        $activeInput = $input;
    };

    /**
     * Hide autocomplete dropdown
     */
    const hideAutocomplete = () => {
        $('.qpm-po-autocomplete-dropdown').remove();
        $activeInput = null;
    };

    /**
     * Lookup a SKU and fill product details if found
     */
    const lookupAndFillProduct = ($input, sku) => {
        console.log('QPM lookupAndFillProduct: looking up SKU=' + sku);
        $.ajax({
            url: qpmPoSkuAutocomplete.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'qpm_search_po_products',
                nonce: qpmPoSkuAutocomplete.nonce,
                query: sku,
                limit: 5
            },
            success: (response) => {
                console.log('QPM lookupAndFillProduct: response', response);
                if (response.success && response.data && response.data.length > 0) {
                    // Find exact SKU match (case-insensitive)
                    const exactMatch = response.data.find(item =>
                        item.sku.toLowerCase() === sku.toLowerCase()
                    );
                    console.log('QPM lookupAndFillProduct: exactMatch', exactMatch);
                    if (exactMatch) {
                        fillProductDetails($input, exactMatch);
                    }
                }
            },
            error: (xhr, status, error) => {
                console.log('QPM lookupAndFillProduct: error', status, error);
            }
        });
    };

    /**
     * Fill product details into the row fields
     */
    const fillProductDetails = ($input, item) => {
        const $row = $input.closest('.acf-row');
        console.log('QPM fillProductDetails: row found=' + $row.length + ', item=', item);

        // Populate product description
        const $descField = $row.find('input[name*="product_description"]');
        console.log('QPM fillProductDetails: descField found=' + $descField.length, $descField.attr('name'));
        if ($descField.length && item.description) {
            $descField.val(item.description).trigger('change');
            console.log('QPM fillProductDetails: set description to', item.description);
        }

        // Populate warehouse bin
        const $binField = $row.find('input[name*="warehouse_bin"]');
        if ($binField.length && item.warehouse_bin && !$binField.val().trim()) {
            $binField.val(item.warehouse_bin).trigger('change');
        }

        // Populate vendor price
        const $priceField = $row.find('input[name*="vendor_price"]');
        if ($priceField.length && item.vendor_price && !$priceField.val()) {
            $priceField.val(item.vendor_price);
            $priceField.trigger('change');
            $priceField.trigger('input');
        }
    };

    /**
     * Handle item selection
     */
    const selectItem = ($input, item) => {
        $input.val(item.sku).trigger('change');

        const $row = $input.closest('.acf-row');

        // Populate product description
        const $descField = $row.find('input[name*="product_description"]');
        if ($descField.length && item.description) {
            $descField.val(item.description).trigger('change');
        }

        // Populate warehouse bin
        const $binField = $row.find('input[name*="warehouse_bin"]');
        if ($binField.length && item.warehouse_bin) {
            $binField.val(item.warehouse_bin).trigger('change');
        }

        // Populate vendor price
        const $priceField = $row.find('input[name*="vendor_price"]');
        if ($priceField.length && item.vendor_price) {
            $priceField.val(item.vendor_price);
            $priceField.trigger('change');
            $priceField.trigger('input');
            $priceField[0].dispatchEvent(new Event('change', { bubbles: true }));
            $priceField[0].dispatchEvent(new Event('input', { bubbles: true }));
        }

        hideAutocomplete();
        $input.blur();
    };

    /**
     * Initialize autocomplete on an input field
     */
    const initAutocomplete = ($input) => {
        $input.on('input.qpm-po-autocomplete', function() {
            const query = $(this).val().trim();

            clearTimeout(debounceTimer);

            if (query.length < config.minChars) {
                hideAutocomplete();
                return;
            }

            debounceTimer = setTimeout(() => {
                searchProducts(query, (results) => {
                    showAutocomplete($input, results);
                });
            }, config.debounceDelay);
        });

        $input.on('blur.qpm-po-autocomplete', function() {
            const $this = $(this);
            const sku = $this.val().trim();

            // Delay to allow click events to fire first
            setTimeout(() => {
                if ($activeInput && $activeInput[0] === this) {
                    hideAutocomplete();
                }

                // If SKU was entered but description is empty, lookup the product
                if (sku.length >= config.minChars) {
                    const $row = $this.closest('.acf-row');
                    const $descField = $row.find('input[name*="product_description"]');

                    console.log('QPM SKU blur: SKU=' + sku + ', row found=' + $row.length + ', desc field found=' + $descField.length);

                    // Auto-lookup if description field is empty or not found
                    if (!$descField.length || !$descField.val().trim()) {
                        lookupAndFillProduct($this, sku);
                    }
                }
            }, 250);
        });

        $input.on('keydown.qpm-po-autocomplete', function(e) {
            if (e.key === 'Escape') {
                hideAutocomplete();
            }
        });
    };

    /**
     * Setup autocomplete for PO SKU fields
     */
    const setupPoAutocomplete = (context) => {
        const $context = context ? $(context) : $(document);

        // SKU fields in the repeater - look for [field_po_details_sku] (with brackets)
        // This excludes the repeater field itself which is [field_po_details_skus]
        const $skuFields = $context.find('input[name*="[field_po_details_sku]"]');

        console.log('QPM setupPoAutocomplete: found ' + $skuFields.length + ' SKU fields');

        $skuFields.each(function() {
            console.log('QPM setupPoAutocomplete: field name=' + $(this).attr('name'));
            if (!$(this).data('qpm-po-autocomplete-init')) {
                initAutocomplete($(this));
                $(this).data('qpm-po-autocomplete-init', true);
                console.log('QPM setupPoAutocomplete: initialized autocomplete on field');
            }
        });
    };

    // Initialize on page load
    $(document).ready(() => {
        setupPoAutocomplete(document);
    });

    // Initialize when ACF adds new rows
    if (window.acf && typeof window.acf.addAction === 'function') {
        window.acf.addAction('ready', () => {
            setupPoAutocomplete(document);
        });

        // Use delay after append to ensure ACF has finished setting up field names
        window.acf.addAction('append', ($el) => {
            // Immediate attempt
            setupPoAutocomplete($el);

            // Delayed attempt - ACF may still be setting up field names
            setTimeout(() => {
                setupPoAutocomplete($el);
            }, 100);

            // Final fallback attempt
            setTimeout(() => {
                setupPoAutocomplete($el);
            }, 500);
        });
    }

    // Event delegation fallback - catches any SKU fields that weren't initialized
    // This ensures autocomplete works even if ACF hooks didn't fire properly
    $(document).on('focus', 'input[name*="[field_po_details_sku]"]', function() {
        const $input = $(this);
        if (!$input.data('qpm-po-autocomplete-init')) {
            console.log('QPM: Late initialization via focus delegation for field', $input.attr('name'));
            initAutocomplete($input);
            $input.data('qpm-po-autocomplete-init', true);
        }
    });

    // Close dropdown when clicking outside
    $(document).on('click', (e) => {
        if (!$(e.target).closest('.qpm-po-autocomplete-dropdown, input').length) {
            hideAutocomplete();
        }
    });

})(jQuery);
