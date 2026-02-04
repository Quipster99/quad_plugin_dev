/**
 * PO Receiving - History Popup
 *
 * Shows recent receiving history when qty_received field is focused
 * Displays last 6 entries from receiving log for the SKU
 */

(function($) {
    'use strict';

    if (window.qpmReceivingPopupInitialized) {
        return;
    }
    window.qpmReceivingPopupInitialized = true;

    let timeoutId = null;
    let currentRequest = null;
    let hasTriggered = false;

    /**
     * Fetch and display log entries for a SKU
     */
    function showLogPopup($input, sku) {
        // Create popup if it doesn't exist
        if ($('#qpm-receiving-popup').length === 0) {
            $('body').append(
                '<div id="qpm-receiving-popup" style="' +
                'position:absolute; display:none; background:#fff; ' +
                'padding:12px; border:1px solid #ddd; border-radius:4px; ' +
                'box-shadow:0 2px 8px rgba(0,0,0,0.15); z-index:9999; ' +
                'min-width:280px; font-size:13px;">' +
                '</div>'
            );
        }

        const $popup = $('#qpm-receiving-popup');
        $popup.html('<p style="margin:0;">Loading...</p>').show();

        // Position popup below the input field
        const offset = $input.offset();
        $popup.css({
            top: offset.top + $input.outerHeight() + 5,
            left: offset.left
        });

        console.log('[QPM] Fetching receiving logs for SKU:', sku);

        // Fetch log entries via AJAX
        currentRequest = $.ajax({
            url: qpmReceivingLog.ajaxUrl,
            method: 'POST',
            data: {
                action: 'qpm_fetch_sku_logs',
                nonce: qpmReceivingLog.fetchNonce,
                sku: sku
            },
            success: function(response) {
                console.log('[QPM] Receiving logs response:', response);

                if (response.success && response.data) {
                    const entries = response.data.data;
                    let html = '<strong style="display:block; margin-bottom:8px;">Recent Receipts</strong>';

                    if (!entries || entries.length === 0) {
                        html += '<p style="margin:0; color:#666;">No recent entries</p>';
                    } else {
                        html += '<table style="width:100%; border-collapse:collapse;">';
                        html += '<tr style="border-bottom:1px solid #ddd;">';
                        html += '<th style="text-align:left; padding:4px 8px 4px 0;">Date</th>';
                        html += '<th style="text-align:right; padding:4px 0;">Qty</th>';
                        html += '</tr>';

                        entries.forEach(entry => {
                            html += '<tr>';
                            html += '<td style="padding:4px 8px 4px 0;">' + entry.receive_date + '</td>';
                            html += '<td style="text-align:right; padding:4px 0;">' + entry.qty_received + '</td>';
                            html += '</tr>';
                        });

                        html += '</table>';
                    }

                    $popup.html(html);
                } else {
                    console.error('[QPM] Error response:', response);
                    $popup.html('<p style="margin:0; color:#d63638;">Error loading data</p>');
                }
            },
            error: function(xhr, status, error) {
                if (status !== 'abort') {
                    console.error('[QPM] AJAX error:', status, error);
                    $popup.html('<p style="margin:0; color:#d63638;">Error loading data</p>');
                }
            }
        });
    }

    // Initialize
    $(document).ready(function() {
        // Show popup on focus (with delay)
        $(document).on('focus', 'input[name*="qty_received"]', function() {
            if (hasTriggered) {
                return;
            }
            hasTriggered = true;

            const $input = $(this);
            const $row = $input.closest('tr');
            const sku = $row.find('input[name*="[field_po_details_sku]"]').val();

            if (!sku) {
                console.log('[QPM] No SKU found, skipping popup');
                hasTriggered = false;
                return;
            }

            // Delay before showing popup
            timeoutId = setTimeout(function() {
                showLogPopup($input, sku);
            }, 500);
        });

        // Hide popup on blur
        $(document).on('blur', 'input[name*="qty_received"]', function() {
            hasTriggered = false;

            if (timeoutId) {
                clearTimeout(timeoutId);
                timeoutId = null;
            }

            if (currentRequest) {
                currentRequest.abort();
                currentRequest = null;
            }

            $('#qpm-receiving-popup').hide();
        });

        // Hide popup when clicking outside
        $(document).on('click', function(e) {
            if (!$(e.target).closest('input[name*="qty_received"], #qpm-receiving-popup').length) {
                $('#qpm-receiving-popup').hide();
                hasTriggered = false;
            }
        });
    });

})(jQuery);
