document.addEventListener('DOMContentLoaded', function(){
    var own_carrier_shipping_method_id = 'flexible_shipping_single:14';

    function handle_custom_fields() {
        var customFields = document.querySelector('.custom-shipping-fields');

        if (customFields) {
            customFields.style.display = 'none';

            var inputs = customFields.querySelectorAll('input');
            inputs.forEach(function(input) {
                input.required = false;
            });

            if (document.querySelector('input[name="shipping_method[0]"]:checked').value == own_carrier_shipping_method_id) {
                customFields.style.display = 'block';

                inputs.forEach(function(input) {
                    input.required = true;
                });
            }
        }
    }

    // Check on page load
    handle_custom_fields();

    // Check when shipping method changes
    document.body.addEventListener('change', function(event) {
        if (event.target && event.target.name === "shipping_method[0]") {
            handle_custom_fields();
        }
    });
});

