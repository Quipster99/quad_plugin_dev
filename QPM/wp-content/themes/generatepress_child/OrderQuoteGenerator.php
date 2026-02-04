<?php
/*
Template Name: Order Quote Generator
*/

get_header();

if (WC()->cart->is_empty()) {
    echo '<div class="empty-cart"></div>';
    return;
}

if (isset($_POST['create_order'])) {

    $name = sanitize_text_field($_POST['customer_name']);
    $last_name = sanitize_text_field($_POST['customer_last_name']);
    $email = sanitize_email($_POST['customer_email']);
    $country = sanitize_text_field($_POST['billing_country']);
    $company = sanitize_text_field($_POST['customer_company']);
    $address_1 = sanitize_text_field($_POST['customer_address_1']);
    $address_2 = sanitize_text_field($_POST['customer_address_2']);
    $city = sanitize_text_field($_POST['customer_city']);
    $postcode = sanitize_text_field($_POST['customer_postcode']);
    $state = sanitize_text_field($_POST['customer_state']);

    $order = wc_create_order();
    $order->set_currency('USD'); // Set the order currency to USD
    $order->set_billing_email($email);
    $order->set_billing_first_name($name);
    $order->set_billing_last_name($last_name);
    $order->set_billing_company($company);
    $order->set_billing_address_1($address_1);
    $order->set_billing_address_2($address_2);
    $order->set_billing_city($city);
    $order->set_billing_postcode($postcode);
    $order->set_billing_state($state);
    $order->set_billing_country($country);

    // Additional fields if user is logged in
    if (is_user_logged_in()) {
        $user_id = get_current_user_id();
        $order->set_customer_id($user_id); // Assign the order to the logged-in user
    }

    // Add all cart items to the order
    foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
        $product = $cart_item['data'];
        $item_id = $order->add_product(
            $product,
            $cart_item['quantity'],
            array(
                'variation' => $cart_item['variation'],
                'totals'    => array(
                    'subtotal'     => $cart_item['line_subtotal'],
                    'subtotal_tax' => $cart_item['line_subtotal_tax'],
                    'total'        => $cart_item['line_total'],
                    'tax'          => $cart_item['line_tax'],
                    'tax_data'     => $cart_item['line_tax_data'],
                ),
            )
        );

        // Check if custom fields exist in cart item
        // Iterate through 'wapf' array and add custom fields to order item meta
        if (isset($cart_item['wapf'])) {
            foreach ($cart_item['wapf'] as $custom_field) {
                $field_label = $custom_field['label'];
                $field_value = '';
                if (isset($custom_field['values']) && is_array($custom_field['values'])) {
                    $labels = array_column($custom_field['values'], 'label');
                    $field_value = implode(", ", $labels);
                }
                if ($field_value !== '') {
                    wc_add_order_item_meta($item_id, $field_label, $field_value);
                }
            }
        }
    }

    $order->calculate_totals();
    $order->set_status('pending'); // Set status to 'quote'
    $order->save();
    update_post_meta($order->get_id(), 'quoted', true);

    echo '<div class="quote-container">';
    echo '<h2>Quote Request</h2>';
    echo '<p style="font-weight:500;">Your quote request has been received.</p>';
    echo '<p style="font-weight:500;">Your quote will be emailed to ' . esc_html($email) . ' shortly.</p>';
    echo '</div>';
    return;  // Return to prevent the rest of the page from loading
}

?>

<div class="quote-container">
    <div class="quote-top-content">
        <div class="quote-description">
            <h2>Quote Request</h2>
            <p style="margin-bottom:10px;">Provide your name, email address, and destination country, and we will immediately email a formal quote for the products in your cart as a PDF document.</p>
            <p style="margin-bottom:10px;">Your quote will include the following information for each product in your cart:</p>
            <ul class="quote-contents">
                <li>The part number, description, and pricing, including quantity discounts</li>
                <li>Your part number (if you provided one)</li>
                <li>Projected lead time</li>
                <li>Weight</li>
                <li>Harmonized code</li>
                <li>Country of Origin</li>
                <li>Environmental statements</li>
                <li>A list of shipping options and costs for your destination</li>
            </ul>
            <p>Here is <a href="/wp-content/uploads/documentation/sample-quote.pdf">an example</a> of what the quote document will look like.</p>
            <?php if (!is_user_logged_in()) : ?>
                <p class="quote-information-use">The information you provide here will only be used to create and email a quote to you. An account will not be created and your email address will not be added to any mailing lists.</p>
            <?php endif; ?>
        </div>
        <form method="post">
            <div class="quote-address">
                <?php if (is_user_logged_in()) : ?>
                    <?php
                    $user_id = get_current_user_id();
                    $customer = new WC_Customer($user_id);
                    ?>
                    <input type="text" name="customer_name" placeholder="First Name" required value="<?php echo esc_attr($customer->get_billing_first_name()); ?>">
                    <input type="text" name="customer_last_name" placeholder="Last Name" required value="<?php echo esc_attr($customer->get_billing_last_name()); ?>">
                    <input type="email" name="customer_email" placeholder="Email" required value="<?php echo esc_attr($customer->get_billing_email()); ?>">
                    <input type="text" name="customer_company" placeholder="Company (Optional)" value="<?php echo esc_attr($customer->get_billing_company()); ?>">
                    <input type="text" name="customer_address_1" placeholder="Address Line 1 (Optional)" value="<?php echo esc_attr($customer->get_billing_address_1()); ?>">
                    <input type="text" name="customer_address_2" placeholder="Address Line 2 (Optional)" value="<?php echo esc_attr($customer->get_billing_address_2()); ?>">
                    <input type="text" name="customer_city" placeholder="City (Optional)" value="<?php echo esc_attr($customer->get_billing_city()); ?>">
                    <input type="text" name="customer_postcode" placeholder="Postcode (Optional)" value="<?php echo esc_attr($customer->get_billing_postcode()); ?>">
                    <?php
                    woocommerce_form_field('billing_country', array(
                        'type' => 'country',
                        'required' => true,
                        'class' => array('form-row-wide quote-country'),
                        'placeholder' => __('Choose a country'),
                        'default' => $customer->get_billing_country(),
                    ));
                    ?>
                    <input type="text" name="customer_state" placeholder="State" value="<?php echo esc_attr($customer->get_billing_state()); ?>">
                <?php else : ?>
                    <!-- Fields for non-logged-in users -->
                    <input type="text" name="customer_name" placeholder="First Name" required>
                    <input type="text" name="customer_last_name" placeholder="Last Name" required>
                    <input type="email" name="customer_email" placeholder="Email" required>
                    <?php
                    woocommerce_form_field('billing_country', array(
                        'type' => 'country',
                        'required' => true,
                        'class' => array('form-row-wide quote-country'),
                        'placeholder' => __('Choose a country'),
                    ));
                    ?>
                    <input type="text" name="customer_company" placeholder="Company (Optional)">
                    <input type="text" name="customer_address_1" placeholder="Address Line 1 (Optional)">
                    <input type="text" name="customer_address_2" placeholder="Address Line 2 (Optional)">
                    <input type="text" name="customer_city" placeholder="City (Optional)">
                    <input type="text" name="customer_postcode" placeholder="Postal Code (Optional)">
                    <input type="text" name="customer_state" placeholder="State/Region (Optional)">

                <?php endif; ?>
            </div>
            <button class="quote-button" type="submit" name="create_order">Request Quote</button>
        </form>
    </div>
    <div class="quote-table-container">
        <h3>Current Cart Content</h3>
        <table class="quote-cart">
            <thead>
                <tr>
                    <th class="quote-image-column"></th>
                    <th class="quote-quantity-column">Qty</th>
                    <th class="quote-sku-column">SKU</th>
                    <th>Description</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) : ?>
                    <tr>
                        <td class="quote-image-column">
                            <?php
                            $thumbnail = $cart_item['data']->get_image(); // Get product thumbnail
                            echo $thumbnail;
                            ?>
                        </td>
                        <td class="quote-quantity-column">
                            <?php echo $cart_item['quantity']; ?>
                        </td>
                        <td class="quote-sku-column">
                            <?php
                            $sku = $cart_item['data']->get_sku(); // Get product SKU
                            echo $sku;
                            ?>
                        </td>
                        <td>
                            <?php
                            echo $cart_item['data']->get_name();
                            // Display custom fields below product name
                            if (isset($cart_item['wapf'])) {
                                echo '<br><small>';
                                foreach ($cart_item['wapf'] as $custom_field) {
                                    $field_label = $custom_field['label'];
                                    $field_value = '';
                                    if (isset($custom_field['values']) && is_array($custom_field['values'])) {
                                        $labels = array_column($custom_field['values'], 'label');
                                        $field_value = implode(", ", $labels);
                                    }
                                    if ($field_value !== '') {
                                        echo '<strong>' . esc_html($field_label) . ':</strong> ' . esc_html($field_value) . '<br>';
                                    }
                                }
                                echo '</small>';
                            }
                            ?>
                        </td>

                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

</div>

<?php get_footer(); ?>