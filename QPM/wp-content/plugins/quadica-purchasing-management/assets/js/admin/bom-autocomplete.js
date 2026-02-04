(function($) {
    'use strict';

    if (!window.qpmBomAutocomplete) {
        return;
    }

    const config = {
        minChars: 3,
        maxResults: 5,
        debounceDelay: 300
    };

    let debounceTimer = null;
    let currentRequest = null;
    let $activeInput = null;

    /**
     * Search for products by SKU and product type
     */
    const searchProducts = (query, productType, callback) => {
        if (currentRequest) {
            currentRequest.abort();
        }

        currentRequest = $.ajax({
            url: qpmBomAutocomplete.ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: {
                action: 'qpm_search_products',
                nonce: qpmBomAutocomplete.nonce,
                query: query,
                product_type: productType,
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
            class: 'qpm-autocomplete-dropdown',
            css: {
                position: 'absolute',
                background: '#fff',
                border: '1px solid #ddd',
                borderRadius: '4px',
                boxShadow: '0 2px 8px rgba(0,0,0,0.15)',
                zIndex: 9999,
                minWidth: '300px',
                maxHeight: '200px',
                overflowY: 'auto'
            }
        });

        results.forEach(item => {
            const $item = $('<div>', {
                class: 'qpm-autocomplete-item',
                css: {
                    padding: '8px 12px',
                    cursor: 'pointer',
                    borderBottom: '1px solid #f0f0f0'
                },
                html: `<strong>${item.sku}</strong><br><small>${item.description || ''}</small>`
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
        $('.qpm-autocomplete-dropdown').remove();
        $activeInput = null;
    };

    /**
     * Handle item selection
     */
    const selectItem = ($input, item) => {
        $input.val(item.sku).trigger('change');

        // Check if this is the top-level SKU field (not inside a repeater row)
        const $row = $input.closest('.acf-row');
        const isTopLevelSku = $row.length === 0 && $input.attr('name') && $input.attr('name').includes('[sku]');

        if (isTopLevelSku) {
            // Top-level SKU field - find the product_description textarea
            const $descField = $('textarea[name*="[product_description]"]');
            if ($descField.length && item.description) {
                $descField.val(item.description).trigger('change');
            }
        } else if ($row.length) {
            // Repeater row - find the description field in the same row
            // Try both _desc and [description] patterns
            let $descField = $row.find('input[name*="_desc]"]');
            if ($descField.length === 0) {
                $descField = $row.find('input[name*="[description]"]');
            }

            if ($descField.length && item.description) {
                $descField.val(item.description).trigger('change');
            }
        }

        hideAutocomplete();
        $input.blur();
    };

    /**
     * Auto-increment position field for LED rows
     */
    const autoIncrementPosition = ($row) => {
        // Try both _position and [position] patterns
        let $positionField = $row.find('input[name*="_position"]');
        if ($positionField.length === 0) {
            $positionField = $row.find('input[name*="[position]"]');
        }

        if (!$positionField.length) {
            return;
        }

        // Find all position fields in this repeater
        const $repeater = $row.closest('.acf-repeater');
        const $allRows = $repeater.find('.acf-row:not(.acf-clone)');
        const rowIndex = $allRows.index($row);

        // Get the highest position number
        let maxPosition = 0;
        $allRows.each(function(index) {
            if (index < rowIndex) {
                let $pos = $(this).find('input[name*="_position"]');
                if ($pos.length === 0) {
                    $pos = $(this).find('input[name*="[position]"]');
                }
                const val = parseInt($pos.val()) || 0;
                if (val > maxPosition) {
                    maxPosition = val;
                }
            }
        });

        // Set new position
        $positionField.val(maxPosition + 1).trigger('change');
    };

    /**
     * Initialize autocomplete on an input field
     */
    const initAutocomplete = ($input, productType) => {
        $input.on('input.qpm-autocomplete', function() {
            const query = $(this).val().trim();

            clearTimeout(debounceTimer);

            if (query.length < config.minChars) {
                hideAutocomplete();
                return;
            }

            debounceTimer = setTimeout(() => {
                searchProducts(query, productType, (results) => {
                    showAutocomplete($input, results);
                });
            }, config.debounceDelay);
        });

        $input.on('blur.qpm-autocomplete', function() {
            // Delay to allow click events to fire
            setTimeout(() => {
                if ($activeInput && $activeInput[0] === this) {
                    hideAutocomplete();
                }
            }, 200);
        });

        $input.on('keydown.qpm-autocomplete', function(e) {
            if (e.key === 'Escape') {
                hideAutocomplete();
            }
        });
    };

    /**
     * Setup autocomplete for BOM fields
     */
    const setupBomAutocomplete = (context) => {
        const $context = context ? $(context) : $(document);

        // Top-level SKU field (Product Type: Module - the main BOM product)
        // Only on Order BOM and Template edit screens
        const $topLevelSkuField = $context.find('input[name*="[sku]"]').not('[name*="component_sku"]').not('[name*="led_sku"]');
        $topLevelSkuField.each(function() {
            // Skip if inside a repeater row (component/LED fields)
            if ($(this).closest('.acf-row').length > 0) {
                return;
            }
            if (!$(this).data('qpm-autocomplete-init')) {
                initAutocomplete($(this), 'module');
                $(this).data('qpm-autocomplete-init', true);
            }
        });

        // Component SKU fields (Product Type: Component)
        const $componentFields = $context.find('input[name*="component_sku"]');
        $componentFields.each(function() {
            if (!$(this).data('qpm-autocomplete-init')) {
                initAutocomplete($(this), 'component');
                $(this).data('qpm-autocomplete-init', true);
            }
        });

        // LED SKU fields (Product Type: LED)
        const $ledFields = $context.find('input[name*="led_sku"]');
        $ledFields.each(function() {
            if (!$(this).data('qpm-autocomplete-init')) {
                initAutocomplete($(this), 'led');
                $(this).data('qpm-autocomplete-init', true);
            }
        });
    };

    /**
     * Setup auto-increment for LED position fields
     */
    const setupPositionAutoIncrement = (context) => {
        const $context = context ? $(context) : $(document);

        // Find LED repeater rows
        $context.find('.acf-field[data-name="leds_and_positions"] .acf-row').each(function() {
            const $row = $(this);
            if (!$row.hasClass('acf-clone') && !$row.data('qpm-position-init')) {
                autoIncrementPosition($row);
                $row.data('qpm-position-init', true);
            }
        });
    };

    // Initialize on page load
    $(document).ready(() => {
        setupBomAutocomplete(document);
        setupPositionAutoIncrement(document);
    });

    // Initialize when ACF adds new rows
    if (window.acf && typeof window.acf.addAction === 'function') {
        window.acf.addAction('ready', () => {
            setupBomAutocomplete(document);
            setupPositionAutoIncrement(document);
        });

        window.acf.addAction('append', ($el) => {
            setupBomAutocomplete($el);

            // Check if this is an LED row
            if ($el.closest('[data-name="leds_and_positions"]').length) {
                autoIncrementPosition($el);
            }
        });
    }

    // Close dropdown when clicking outside
    $(document).on('click', (e) => {
        if (!$(e.target).closest('.qpm-autocomplete-dropdown, input').length) {
            hideAutocomplete();
        }
    });

})(jQuery);
