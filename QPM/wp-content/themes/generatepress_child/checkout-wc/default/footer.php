<?php

use Objectiv\Plugins\Checkout\Managers\SettingsManager;


if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}
?>
<footer id="cfw-footer" class="container">
	<div class="row">
		<div class="col-12">
			<div class="cfw-footer-inner entry-footer">
				<?php
				/**
				 * Fires at the top of footer
				 *
				 * @since 3.0.0
				 */
				do_action( 'cfw_before_footer' );

				/**
				 * Hook to output footer content
				 *
				 * @since 8.0.0
				 */
				do_action(  'cfw_footer_content' );

				/**
				 * Fires at the bottom of footer
				 *
				 * @since 3.0.0
				 */
				do_action( 'cfw_after_footer' );
				?>
			</div>
		</div>
	</div>
</footer>

<script type="text/javascript">
jQuery(document).ready(function($) {
    // DTM Customer Messaging System
    var dtmCheckoutData = {
        ajax_url: '<?php echo esc_url(admin_url('admin-ajax.php')); ?>',
        nonce: '<?php echo esc_attr(wp_create_nonce('dtm_checkout_nonce')); ?>'
    };

    // Monitor country dropdown changes directly (immediate trigger)
    $(document.body).on('change', 'select[name="billing_country"], select[name="shipping_country"]', function() {
        // Small delay to allow WooCommerce to process the change
        setTimeout(function() {
            checkForPricingMessage();
        }, 100);
    });
    
    // Also monitor checkout updates as fallback
    $(document.body).on('updated_checkout', function() {
        checkForPricingMessage();
    });
    
    function checkForPricingMessage() {
        $.ajax({
            url: dtmCheckoutData.ajax_url,
            method: 'POST',
            data: {
                action: 'dtm_get_pricing_message',
                nonce: dtmCheckoutData.nonce
            },
            success: function(response) {
                if (response.success && response.data && response.data.message) {
                    showPricingMessage(response.data.message, response.data.type);
                }
            },
            error: function(xhr, status, error) {
                // Silent error handling - could add user-friendly notification if needed
            }
        });
    }
    
    function showPricingMessage(message, type) {
        var messageDiv = $('#dtm-checkout-message');
        messageDiv
            .removeClass('dtm-price-increased dtm-price-decreased')
            .addClass('dtm-show dtm-price-' + type)
            .html(message);
    }
});
</script>
