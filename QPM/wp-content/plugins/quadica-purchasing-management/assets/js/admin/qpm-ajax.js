/**
 * Centralised AJAX utilities with lightweight retry support.
 */
(function(window, $) {
    'use strict';

    if (!window.qpm) {
        window.qpm = {};
    }

    var ajaxConfig = window.qpmAjax || {};
    var retryLimit = parseInt(ajaxConfig.retryLimit, 10);

    if (Number.isNaN(retryLimit) || retryLimit < 0) {
        retryLimit = 3;
    }

    var defaults = {
        ajaxUrl: ajaxConfig.ajaxUrl || window.ajaxurl || '',
        nonce: ajaxConfig.nonce || '',
        retryLimit: retryLimit,
    };

    /**
     * Perform an AJAX request with retry logic.
     *
     * @param {string} action WordPress AJAX action hook.
     * @param {Object} data   Data payload to send.
     * @param {Object} opts   Optional overrides.
     *
     * @returns {Promise<any>} Resolves with the response payload.
     */
    function request(action, data, opts) {
        data = data || {};
        opts = opts || {};

        if (!defaults.ajaxUrl) {
            return Promise.reject(new Error('Missing AJAX endpoint.'));
        }

        var attempt = opts.attempt || 0;
        var maxAttempts = defaults.retryLimit + 1;

        var payload = $.extend({}, data, {
            action: action,
            _ajax_nonce: defaults.nonce,
        });

        return new Promise(function(resolve, reject) {
            $.ajax({
                url: defaults.ajaxUrl,
                method: opts.method || 'POST',
                dataType: opts.dataType || 'json',
                data: payload,
                timeout: opts.timeout || 15000,
            })
                .done(function(response) {
                    if (response && response.success === false && attempt + 1 < maxAttempts) {
                        retry(resolve, reject, action, data, opts, attempt + 1);
                        return;
                    }

                    resolve(response);
                })
                .fail(function(jqXHR) {
                    if (attempt + 1 < maxAttempts) {
                        retry(resolve, reject, action, data, opts, attempt + 1);
                        return;
                    }

                    var error = new Error('AJAX request failed');
                    error.status = jqXHR.status;
                    error.responseText = jqXHR.responseText;
                    reject(error);
                });
        });
    }

    function retry(resolve, reject, action, data, opts, nextAttempt) {
        var delay = Math.min(1500 * nextAttempt, 5000);

        window.setTimeout(function() {
            request(action, data, $.extend({}, opts, { attempt: nextAttempt }))
                .then(resolve)
                .catch(reject);
        }, delay);
    }

    window.qpm.ajax = {
        request: request,
        post: function(action, data, opts) {
            return request(action, data, $.extend({}, opts, { method: 'POST' }));
        },
        get: function(action, data, opts) {
            return request(action, data, $.extend({}, opts, { method: 'GET' }));
        },
    };
})(window, window.jQuery);
