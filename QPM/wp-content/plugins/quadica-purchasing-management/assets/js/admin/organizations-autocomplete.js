(function($, acf) {
    'use strict';

    if (typeof acf === 'undefined') {
        return;
    }

    const config = window.QPMOrganizationsAdmin || {};
    const ajaxRequest = function(endpointKey, term, callback) {
        const endpoint = config.endpoints && config.endpoints[endpointKey] ? config.endpoints[endpointKey] : null;
        if (!endpoint) {
            callback([]);
            return;
        }

        $.ajax({
            url: endpoint,
            method: 'GET',
            dataType: 'json',
            data: {
                nonce: config.nonce || '',
                term: term
            }
        }).done(function(response) {
            if (response && response.success && Array.isArray(response.data)) {
                callback(response.data);
            } else {
                callback([]);
            }
        }).fail(function() {
            callback([]);
        });
    };

    const initSkuField = function(field) {
        const $input = field.$el.find('input[type="text"]');
        if (!$input.length || $input.data('qpmAutocomplete')) {
            return;
        }

        $input.attr('autocomplete', 'off');

        $input.autocomplete({
            minLength: 2,
            delay: 150,
            source: function(request, response) {
                ajaxRequest('sku', request.term, response);
            },
            select: function(event, ui) {
                if (ui && ui.item) {
                    $input.val(ui.item.value);
                    const $description = field.$el.closest('.acf-row').find('textarea[data-name="description"]');
                    if ($description.length && !$description.val() && ui.item.description) {
                        $description.val(ui.item.description);
                    }
                }
                return false;
            }
        }).data('ui-autocomplete')._renderItem = function(ul, item) {
            const label = item && item.label ? item.label : item.value;
            return $('<li>').append($('<div>').text(label)).appendTo(ul);
        };

        $input.data('qpmAutocomplete', true);
    };

    const initContactField = function(field) {
        const $input = field.$el.find('input[type="email"], input[type="text"]');
        if (!$input.length || $input.data('qpmAutocomplete')) {
            return;
        }

        $input.attr('autocomplete', 'off');

        $input.autocomplete({
            minLength: 2,
            delay: 150,
            source: function(request, response) {
                ajaxRequest('contact', request.term, response);
            },
            select: function(event, ui) {
                if (ui && ui.item) {
                    $input.val(ui.item.value);
                    const $row = field.$el.closest('.acf-row');
                    const $name = $row.find('input[data-name="customer_name"]');
                    if ($name.length && !$name.val() && ui.item.name) {
                        $name.val(ui.item.name);
                    }
                }
                return false;
            }
        }).data('ui-autocomplete')._renderItem = function(ul, item) {
            const label = item && item.label ? item.label : item.value;
            return $('<li>').append($('<div>').text(label)).appendTo(ul);
        };

        $input.data('qpmAutocomplete', true);
    };

    const bindSku = function(field) {
        initSkuField(field);
    };

    const bindContact = function(field) {
        initContactField(field);
    };

    acf.addAction('ready_field/key=field_qpm_special_pricing_sku', bindSku);
    acf.addAction('append_field/key=field_qpm_special_pricing_sku', bindSku);

    acf.addAction('ready_field/key=field_qpm_customer_email', bindContact);
    acf.addAction('append_field/key=field_qpm_customer_email', bindContact);

})(window.jQuery, window.acf);
