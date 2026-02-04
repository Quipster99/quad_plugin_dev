/**
 * Credential Settings JavaScript
 *
 * Handles tab switching and password field behavior on the settings page.
 *
 * @package QuadicaPurchasingManagement
 */

(function($) {
    'use strict';

    var MASK_VALUE = '**********';

    /**
     * Initialize settings page functionality.
     */
    function initSettings() {
        initTabSwitching();
        initPasswordFields();
        initTestConnectionButtons();
        initSlackTestButton();
    }

    /**
     * Handle tab switching between settings sections.
     */
    function initTabSwitching() {
        $('.nav-tab').on('click', function(e) {
            e.preventDefault();

            // Update active tab
            $('.nav-tab').removeClass('nav-tab-active');
            $(this).addClass('nav-tab-active');

            // Show corresponding tab content
            var target = $(this).attr('href');
            $('.qpm-settings-tab').hide();
            $(target).show();
        });
    }

    /**
     * Handle password field behavior.
     *
     * - Clear placeholder on focus
     * - Restore placeholder on blur if empty
     */
    function initPasswordFields() {
        $('.qpm-credential-field').on('focus', function() {
            var $field = $(this);
            $field.data('user-input', false);

            if ($field.val() === MASK_VALUE) {
                $field.data('was-masked', true);
                $field.val('');
                $field.attr('placeholder', $field.data('original-placeholder') || 'Enter new value to update');
            } else {
                $field.removeData('was-masked');
            }
        });

        $('.qpm-credential-field').on('input', function() {
            var $field = $(this);
            $field.data('user-input', true);
        });

        $('.qpm-credential-field').on('blur', function() {
            var $field = $(this);
            var value = $field.val();
            var hasExistingValue = $field.data('has-value') === true;
            var wasMasked = $field.data('was-masked') === true;
            var hadUserInput = $field.data('user-input') === true;

            if (value === '') {
                if (hasExistingValue && wasMasked && !hadUserInput) {
                    $field.val(MASK_VALUE);
                } else {
                    $field.removeData('has-value');
                    $field.attr('placeholder', $field.data('original-placeholder') || 'Enter value');
                }
            } else {
                $field.data('has-value', true);
            }

            $field.removeData('user-input');
            $field.removeData('was-masked');
        });

        // Store original state on page load
        $('.qpm-credential-field').each(function() {
            var $field = $(this);
            if ($field.val() === MASK_VALUE) {
                $field.data('has-value', true);
                $field.data('original-placeholder', $field.attr('placeholder'));
            }
        });
    }

    /**
     * Handle test connection button clicks.
     *
     * Makes AJAX request to test vendor API connection
     * and displays success/error message to user.
     */
    function initTestConnectionButtons() {
        $('.qpm-test-connection').on('click', function(e) {
            e.preventDefault();

            var $button = $(this);
            var vendor = $button.data('vendor');
            var $result = $('.qpm-test-result[data-vendor="' + vendor + '"]');
            var $spinner = $('.qpm-test-spinner[data-vendor="' + vendor + '"]');
            var ajaxConfig = (typeof window.qpmAjax === 'object' && window.qpmAjax !== null) ? window.qpmAjax : {};
            var ajaxUrl = ajaxConfig.ajaxUrl || window.ajaxurl || '';
            var nonce = ajaxConfig.nonce || ajaxConfig._ajax_nonce || '';
            if (window.console && typeof window.console.groupCollapsed === 'function') {
                console.groupCollapsed('QPM Test Connection Click');
                console.log('Vendor ID:', vendor);
                console.log('Result Element Found:', $result.length > 0);
                console.log('Spinner Element Found:', $spinner.length > 0);
                console.log('AJAX Config Available:', !!ajaxConfig && Object.keys(ajaxConfig).length > 0);
                console.log('AJAX URL:', ajaxUrl || '(empty)');
                console.log('Nonce Present:', nonce ? 'yes' : 'no');
                console.groupEnd();
            } else if (window.console && typeof window.console.log === 'function') {
                console.log('QPM Test Connection Click', {
                    vendor: vendor,
                    hasResultElement: $result.length > 0,
                    hasSpinnerElement: $spinner.length > 0,
                    ajaxUrl: ajaxUrl,
                    noncePresent: !!nonce
                });
            }

            // Disable button and show spinner
            $button.prop('disabled', true);
            $spinner.addClass('is-active');
            $result.html('').removeClass('qpm-test-success qpm-test-error');

            if (!ajaxUrl) {
                console.error('QPM: AJAX endpoint unavailable for vendor connection test.');
                $spinner.removeClass('is-active');
                $button.prop('disabled', false);
                $result.html('Connection test cannot run: missing AJAX configuration.')
                       .addClass('qpm-test-error')
                       .show();
                return;
            }

            // Determine the correct AJAX action based on vendor type
            var ajaxAction = 'qpm_test_vendor_connection';
            if (vendor === 'sevalla_pdf') {
                ajaxAction = 'qpm_test_sevalla_pdf_connection';
            }

            // Make AJAX request
            $.ajax({
                url: ajaxUrl,
                type: 'POST',
                data: {
                    action: ajaxAction,
                    vendor_id: vendor,
                    nonce: nonce
                },
                success: function(response) {
                    $spinner.removeClass('is-active');
                    $button.prop('disabled', false);

                    var isSuccess = false;
                    var message = '';

                    if (response && typeof response === 'object') {
                        isSuccess = response.success === true;
                        if (response.data && response.data.message) {
                            message = response.data.message;
                        }
                    }

                    if (!message) {
                        message = isSuccess
                            ? 'Connection test completed successfully.'
                            : 'Connection test failed. Please try again.';
                    }

                    $result.html(message)
                           .addClass(isSuccess ? 'qpm-test-success' : 'qpm-test-error')
                           .show();

                    // Auto-hide success messages after 5 seconds
                    if (isSuccess) {
                        setTimeout(function() {
                            $result.fadeOut();
                        }, 5000);
                    }
                },
                error: function(xhr, status, error) {
                    $spinner.removeClass('is-active');
                    $button.prop('disabled', false);
                    $result.html('Connection test failed. Please try again.')
                           .addClass('qpm-test-error')
                           .show();
                    if (window.console && typeof window.console.error === 'function') {
                        console.error('QPM: AJAX error (' + status + '):', error);
                    }
                }
            });
        });
    }

    /**
     * Handle Slack test notification button click.
     *
     * Makes AJAX request to send a test Slack notification
     * and displays success/error message to user.
     */
    function initSlackTestButton() {
        $('#qpm-test-slack-notification').on('click', function(e) {
            e.preventDefault();

            var $button = $(this);
            var $result = $('#qpm-slack-test-result');
            var $spinner = $('#qpm-slack-test-spinner');
            var ajaxConfig = (typeof window.qpmAjax === 'object' && window.qpmAjax !== null) ? window.qpmAjax : {};
            var ajaxUrl = ajaxConfig.ajaxUrl || window.ajaxurl || '';
            var nonce = ajaxConfig.nonce || ajaxConfig._ajax_nonce || '';

            // Disable button and show spinner
            $button.prop('disabled', true);
            $spinner.addClass('is-active');
            $result.html('').removeClass('qpm-test-success qpm-test-error');

            if (!ajaxUrl) {
                console.error('QPM: AJAX endpoint unavailable for Slack test.');
                $spinner.removeClass('is-active');
                $button.prop('disabled', false);
                $result.html('Test cannot run: missing AJAX configuration.')
                       .addClass('qpm-test-error')
                       .css('color', '#dc3545');
                return;
            }

            // Make AJAX request
            $.ajax({
                url: ajaxUrl,
                type: 'POST',
                data: {
                    action: 'qpm_test_slack_notification',
                    nonce: nonce
                },
                success: function(response) {
                    $spinner.removeClass('is-active');
                    $button.prop('disabled', false);

                    var isSuccess = false;
                    var message = '';

                    if (response && typeof response === 'object') {
                        isSuccess = response.success === true;
                        if (response.data && response.data.message) {
                            message = response.data.message;
                        }
                    }

                    if (!message) {
                        message = isSuccess
                            ? 'Test notification sent successfully!'
                            : 'Failed to send test notification.';
                    }

                    $result.html(message)
                           .addClass(isSuccess ? 'qpm-test-success' : 'qpm-test-error')
                           .css('color', isSuccess ? '#155724' : '#dc3545');

                    // Auto-hide success messages after 5 seconds
                    if (isSuccess) {
                        setTimeout(function() {
                            $result.fadeOut(function() {
                                $(this).html('').show();
                            });
                        }, 5000);
                    }
                },
                error: function(xhr, status, error) {
                    $spinner.removeClass('is-active');
                    $button.prop('disabled', false);
                    $result.html('Failed to send test notification. Please try again.')
                           .addClass('qpm-test-error')
                           .css('color', '#dc3545');
                    if (window.console && typeof window.console.error === 'function') {
                        console.error('QPM: AJAX error (' + status + '):', error);
                    }
                }
            });
        });
    }

    // Initialize on document ready
    $(document).ready(function() {
        initSettings();
    });

})(jQuery);
