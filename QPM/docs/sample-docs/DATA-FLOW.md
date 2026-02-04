# Data Flow Document
## Drop Shipped Rail Plugin

**Version:** 1.0
**Date:** October 11, 2025
**Status:** Architecture Design Phase

---

## Major Workflows

### 1. Order Capture & Dashboard Posting Flow

```
WooCommerce Order Status → "Completed"
    ↓
WC Hook: woocommerce_order_status_completed
    ↓
WooCommerce_Hook_Handler::on_order_completed($order_id)
    ↓
Order_Processor::process_completed_order($order_id)
    ↓
├─→ Get WC_Order object
├─→ Check is_eligible()
│   ├─→ is_us_order()? → Check shipping_country == 'US'
│   └─→ contains_rail()? → Check items with Rail_Identifier
│       └─→ SKU_Pattern_Identifier::is_rail_product()
│           └─→ SKU starts with "17-"?
│
├─→ is_duplicate()? → Order_Repository::order_exists()
│   └─→ If yes: Skip (return early)
│
├─→ extract_order_data()
│   ├─→ order_id
│   ├─→ customer_name
│   ├─→ shipping_address (array)
│   └─→ rail_items (array of SKU, name, qty)
│
├─→ create_dashboard_entry()
│   ├─→ Create Order_Model
│   ├─→ Order_Repository::save()
│   └─→ Insert into quad_dsr_orders table
│
├─→ store_order_meta()
│   ├─→ update_post_meta(_dsr_is_drop_shipped, true)
│   ├─→ update_post_meta(_dsr_rail_items, $rail_items)
│   └─→ update_post_meta(_dsr_tracking_number, '')
│
├─→ notify_automate_woo()
│   └─→ do_action('drop_shipped_rail_order_posted', $order_id, $rail_items)
│
└─→ Logger::info('Order captured', $context)
```

### 2. Dashboard Display Flow

```
User navigates to Dashboard URL
    ↓
Dashboard_Controller::handle_request()
    ↓
├─→ Security: check_capability('view_me_dashboard')
│   └─→ If fails: wp_die('Unauthorized')
│
├─→ Check current view mode (if admin user)
│   └─→ Dashboard_Manager::get_view_mode($user_id)
│       └─→ Returns 'admin' or 'me' (stored in user meta)
│       └─→ Default: 'admin' for admins, always 'me' for ME users
│
├─→ is_me_user()? → Check user role OR view mode
│   └─→ Yes: Simplified view (no admin controls)
│   └─→ No: Full admin view
│
├─→ Parse $_GET parameters
│   ├─→ filters[status]
│   ├─→ filters[date_range]
│   ├─→ search_term
│   ├─→ page
│   └─→ per_page
│
├─→ Dashboard_Manager::get_dashboard_data($filters)
    ↓
    ├─→ Check transient cache: get_transient('dsr_dashboard_orders_' . $cache_key)
    │   └─→ If found: Return cached data (skip query)
    │
    ├─→ Table_Data_Provider::get_orders($filters, $page, $per_page)
    │   ↓
    │   ├─→ Order_Repository::get_orders_for_dashboard()
    │   │   ├─→ Build SQL query with filters
    │   │   ├─→ Apply WHERE conditions
    │   │   ├─→ Apply pagination (LIMIT/OFFSET)
    │   │   ├─→ Apply sorting (ORDER BY posted_date ASC)
    │   │   └─→ Return Order_Model objects
    │   │
    │   └─→ For each order: Get acknowledgements
    │       └─→ Acknowledgement_Repository::find_by_order($order_id)
    │
    ├─→ Table_Data_Provider::get_summary_stats()
    │   ├─→ Count new orders
    │   ├─→ Count pending (new + acknowledged)
    │   └─→ Count shipped
    │
    ├─→ Cache data: set_transient('dsr_dashboard_orders_' . $cache_key, $data, 5 * MINUTE_IN_SECONDS)
    │
    └─→ Return $data
    
├─→ Dashboard_View::prepare_data($orders, $stats, $filters)
│   ├─→ Format dates for display
│   ├─→ Add UI flags (can_edit, is_admin)
│   └─→ Calculate pagination data
│
└─→ Template_Helper::render('dashboard/dashboard', $data)
    └─→ include templates/dashboard/dashboard.php
```

### 3. Tracking Number Entry Flow

```
ME user enters tracking number → Submits form
    ↓
POST to Dashboard_Controller
    ↓
├─→ verify_nonce('dsr_save_tracking')
│   └─→ If fails: wp_die('Security check failed')
│
├─→ check_capability('edit_me_tracking')
│   └─→ If fails: wp_die('Unauthorized')
│
├─→ Sanitize inputs
│   ├─→ $order_id = absint($_POST['order_id'])
│   ├─→ $tracking = sanitize_text_field($_POST['tracking_number'])
│   └─→ $user_id = get_current_user_id()
│
├─→ Order_Repository::find_by_id($order_id)
│   └─→ Load Order_Model
│
├─→ Update order
│   ├─→ $order->set_tracking_number($tracking)
│   ├─→ $order->set_tracking_date(new DateTime())
│   ├─→ $order->add_tracking_entry($tracking, $user_id)
│   │   └─→ Append to tracking_history JSON array
│   └─→ Order_Repository::save($order)
│
├─→ Status_Manager::transition_to($order_id, 'shipped', $user_id)
│   ├─→ Load order: Order_Repository::find_by_id($order_id)
│   ├─→ Check current status (new or acknowledged)
│   ├─→ $order->set_status('shipped')
│   ├─→ Order_Repository::save($order)
│   └─→ Logger::info('Status changed to shipped')
│
├─→ Update WooCommerce order meta
│   ├─→ update_post_meta($wc_order_id, '_dsr_tracking_number', $tracking)
│   └─→ update_post_meta($wc_order_id, '_dsr_tracking_date', time())
│
├─→ AutomateWoo_Integration::fire_tracking_added_hook()
│   └─→ do_action('drop_shipped_rail_tracking_added', $wc_order_id, $tracking, $rail_items)
│       └─→ AutomateWoo listens → Triggers customer email workflow
│
├─→ Dashboard_Manager::invalidate_cache()
│   └─→ delete_transient('dsr_dashboard_orders_*')
│
└─→ Redirect with success message
    └─→ wp_redirect(add_query_arg('message', 'tracking_saved'))
```

### 4. Admin Edit Address Flow

```
Admin clicks edit → Changes address → Saves
    ↓
POST to Dashboard_Controller
    ↓
├─→ verify_nonce('dsr_edit_address')
├─→ check_capability('manage_drop_shipped_rail')
│
├─→ Sanitize new address array
│   ├─→ $street = sanitize_text_field($_POST['street'])
│   ├─→ $city = sanitize_text_field($_POST['city'])
│   └─→ ... etc
│
├─→ Admin_Action_Handler::update_shipping_address($order_id, $new_address, $user_id)
    ↓
    ├─→ Order_Repository::find_by_id($order_id)
    │   └─→ Load current Order_Model
    │
    ├─→ Store old address for logging
    │   └─→ $old_address = $order->get_shipping_address()
    │
    ├─→ Update order
    │   ├─→ $order->set_shipping_address($new_address)
    │   └─→ Order_Repository::save($order)
    │
    ├─→ Record acknowledgement history
    │   └─→ Acknowledgement_Repository::create_acknowledgement(
    │           $order_id,
    │           'address_change',
    │           'admin_edit',
    │           $user_id,
    │           $ip_address,
    │           null
    │       )
    │
    ├─→ Queue email notification
    │   └─→ Email_Sender::queue_email('address_change', $order_id, [
    │           'old_address' => $old_address,
    │           'new_address' => $new_address
    │       ])
    │       └─→ Action Scheduler queues dsr_send_email task
    │
    ├─→ Dashboard_Manager::invalidate_cache()
    │
    └─→ Logger::info('Address updated', [
            'order_id' => $order_id,
            'user_id' => $user_id,
            'old_address' => $old_address,
            'new_address' => $new_address
        ])
```

### 5. Email Sending Flow

```
Action Scheduler runs: dsr_send_email task
    ↓
Email_Sender::send_email($type, $order_id, $data)
    ↓
├─→ Email_Factory::create($type, $data)
│   └─→ Returns specific Email object (Address_Change_Email, etc.)
│
├─→ Email object methods
│   ├─→ $email->get_recipients() → From settings
│   ├─→ $email->get_subject() → Email-specific subject
│   └─→ $email->get_body() → Render email template
│       └─→ Template_Helper::render('email/address-change', $data)
│
├─→ Generate acknowledgement link
│   └─→ Acknowledgement_Handler::generate_acknowledgement_link($order_id, 'address_change')
│       ├─→ Token_Generator::generate() → 32-char hex token
│       ├─→ Acknowledgement_Repository::create_acknowledgement(
│       │       $order_id,
│       │       'address_change',
│       │       'email_link',
│       │       null,
│       │       null,
│       │       $token
│       │   )
│       └─→ Build URL: site_url('/me-ack/?token=' . $token)
│
├─→ Add ack link to email body
│
├─→ Build headers
│   ├─→ Content-Type: text/html
│   ├─→ From: settings email
│   └─→ BCC: settings bcc_email
│
├─→ Send via wp_mail()
│   └─→ wp_mail($recipients, $subject, $body, $headers)
│       └─→ Post SMTP Pro handles actual SMTP delivery
│
├─→ Log email attempt
│   └─→ Email_Log_Repository::create([
│           'order_id' => $order_id,
│           'recipient' => implode(',', $recipients),
│           'email_type' => $type,
│           'subject' => $subject,
│           'status' => $success ? 'sent' : 'failed',
│           'error_message' => $error,
│           'sent_date' => current_time('mysql')
│       ])
│
└─→ If failed: Reschedule retry (up to 3 attempts)
    └─→ Action Scheduler: Reschedule dsr_send_email with exponential backoff
        ├─→ Attempt 1: +60 seconds
        ├─→ Attempt 2: +5 minutes (300s)
        └─→ Attempt 3: +15 minutes (900s)
```

### 6. Email Acknowledgement Flow

```
ME clicks acknowledgement link in email
    ↓
GET request: /me-ack/?token=abc123
    ↓
Acknowledgement endpoint handler
    ↓
├─→ Parse query parameter
│   └─→ $token = sanitize_text_field($_GET['token'])
│
├─→ Acknowledgement_Handler::process_email_acknowledgement($token)
    ↓
    ├─→ validate_token($token)
    │   ↓
    │   ├─→ Acknowledgement_Repository::find_by_token($token)
    │   │   └─→ Returns first Acknowledgement_Model (to check expiration/existence)
    │   │   └─→ If not found: return false (invalid token)
    │   │
    │   ├─→ Check expiration
    │   │   └─→ token_age < 90 days?
    │   │   └─→ If expired: return false
    │   │
    │   └─→ Check rate limit
    │       └─→ Acknowledgement_Repository::count_recent_acknowledgements($token, 1)
    │           └─→ count < 10 in last hour?
    │           └─→ If exceeded: return false
    │
    ├─→ Get all orders associated with token
    │   └─→ Acknowledgement_Repository::find_all_by_token($token)
    │       └─→ Returns array of Acknowledgement_Model objects (one per order)
    │
    ├─→ For each order linked to token:
    │   ↓
    │   ├─→ Extract order_id and type from acknowledgement record
    │   │   └─→ $order_id = $ack_record->get_order_id()
    │   │   └─→ $type = $ack_record->get_type()
    │   │
    │   ├─→ Update existing acknowledgement record
    │   │   └─→ Acknowledgement_Repository::mark_acknowledged($ack_record->get_id(), $ip_address)
    │   │       └─→ Sets acknowledgement_date and ip_address
    │   │
    │   └─→ Update order status if appropriate
    │       └─→ If status='new': Status_Manager::transition_to($order_id, 'acknowledged', 0)
    │           └─→ Loads order, validates transition, updates status
    │
    ├─→ Dashboard_Manager::invalidate_cache()
    │
    └─→ Display confirmation page
        └─→ "Thank you! [N] order(s) acknowledged successfully."
```

### 7. Stock Adjustment Flow

```
WC order completed with rail items (US order)
    ↓
WooCommerce automatically reduces stock
    ↓
Plugin: Stock_Manager::reverse_stock_reduction($order_id)
    ↓
├─→ Get WC_Order object
│
├─→ Extract rail items from order
│
├─→ For each rail item:
│   ↓
│   ├─→ queue_stock_adjustment($product_id, $quantity, 'increase', 'drop_ship_reversal', $order_id)
│       └─→ Action Scheduler: as_enqueue_async_action('dsr_process_stock_adjustment', [...])
│
└─→ Action Scheduler processes task (background)
    ↓
    Stock_Manager::adjust_stock_for_product($product_id, $quantity, 'increase', $reason, $order_id)
    ↓
    ├─→ get_product($product_id)
    │   └─→ wc_get_product($product_id)
    │
    ├─→ Current stock = $product->get_stock_quantity()
    │
    ├─→ Calculate new stock
    │   └─→ $new_stock = $current_stock + $quantity
    │
    ├─→ Update product stock
    │   └─→ $product->set_stock_quantity($new_stock)
    │   └─→ $product->save()
    │
    ├─→ Log adjustment
    │   └─→ Stock_Log_Repository::create([
    │           'order_id' => $order_id,
    │           'product_id' => $product_id,
    │           'sku' => $product->get_sku(),
    │           'quantity' => $quantity,
    │           'direction' => 'increase',
    │           'reason' => $reason,
    │           'user_id' => 0, // System
    │           'created_at' => current_time('mysql')
    │       ])
    │
    └─→ If failed:
        ├─→ Logger::error('Stock adjustment failed', $context)
        ├─→ Action Scheduler: Retry (up to 3 times)
        └─→ If all retries fail: Notify admin
```

### 8. Daily Summary Email Flow

```
Action Scheduler: Scheduled task at 8:00 AM CST
    ↓
Email_Sender::send_daily_summary()
    ↓
├─→ Get all orders posted since last summary
│   └─→ Order_Repository::find_by_date_range(yesterday, today)
│       └─→ Filter status='new' (not yet acknowledged)
│
├─→ If no new orders: Skip (return early)
│
├─→ Email_Factory::create('daily_summary', ['orders' => $new_orders])
│   └─→ Returns Daily_Summary_Email object
│
├─→ Build email content
│   ├─→ get_subject() → "Fast Tracks - New Rail Drop Shipment Orders for [Date]"
│   └─→ get_body() → Render template with all orders
│       └─→ For each order: Order ID, customer, address, rail items
│
├─→ Generate single acknowledgement link for all orders
│   └─→ Acknowledgement_Handler::generate_batch_acknowledgement_link($order_ids, 'daily_summary_' . date('Y-m-d'))
│       ├─→ Token_Generator::generate() → 32-char hex token
│       ├─→ For each order_id in $order_ids:
│       │   └─→ Acknowledgement_Repository::create_acknowledgement(
│       │           $order_id,
│       │           'daily_summary_' . date('Y-m-d'),
│       │           'email_link',
│       │           null,
│       │           null,
│       │           $token
│       │       )
│       └─→ Build URL: site_url('/me-ack/?token=' . $token)
│       └─→ Return URL string
│
├─→ Send email
│   └─→ wp_mail($recipients, $subject, $body, $headers)
│
├─→ Log email
│   └─→ For each order: Email_Log_Repository::create(...)
│
└─→ If failed: Retry up to 3 times
```

## Data Transformations

### WooCommerce Order → Dashboard Order

```
WC_Order object
  ├── order_id → dashboard order_id (FK)
  ├── billing_first_name + billing_last_name → customer_name
  ├── shipping_address_1, city, state, postcode → shipping_address (JSON)
  ├── order_items (filtered by rail) → rail_items (JSON)
  │     ├── SKU
  │     ├── product_name
  │     └── quantity
  ├── order_date → posted_date
  └── status='completed' → dashboard status='new'
```

### Dashboard Order → Print View

```
Order_Model
  ├── order_id → Print: "Order #12345"
  ├── customer_name → Print: Large heading
  ├── shipping_address → Print: Formatted multi-line address
  ├── rail_items → Print: Table (SKU, Product, Qty)
  ├── special_instructions → Print: Bold callout box
  └── posted_date → Print: Footer timestamp
```

### Orders → CSV Export

```
Multiple Order_Models
  ↓
For each order:
  For each rail_item:
    Create CSV row:
      [order_id, customer_name, street, city, state, zip, sku, product_name, qty, special_instructions]
  ↓
CSV string with headers
  ↓
Content-Disposition: attachment; filename="drop-shipped-orders-[date].csv"
```

## Error Handling Paths

### Order Processing Error

```
Order_Processor::process_completed_order() → Exception thrown
  ↓
├─→ Catch exception in try/catch
├─→ Logger::error('Order processing failed', [
│       'order_id' => $order_id,
│       'error' => $e->getMessage(),
│       'trace' => $e->getTraceAsString()
│   ])
├─→ Admin notification email (if critical)
└─→ Return false (graceful degradation)
```

### Stock Adjustment Failure

```
Stock_Manager::adjust_stock_for_product() → Returns false
  ↓
├─→ Logger::error('Stock adjustment failed', $context)
├─→ Stock_Log_Repository::create([...status='failed'...])
├─→ Action Scheduler: Retry task (up to 3 times with exponential backoff)
│   └─→ Attempt 1: Immediate
│   └─→ Attempt 2: +5 minutes
│   └─→ Attempt 3: +15 minutes
└─→ If all retries fail:
    ├─→ Logger::error('Stock adjustment failed after retries')
    └─→ Admin notification email
```

### Email Sending Failure

```
wp_mail() → Returns false
  ↓
├─→ Email_Log_Repository::create([...status='failed', error_message=...])
├─→ Logger::warning('Email send failed', $context)
├─→ Action Scheduler: Retry task
└─→ If all retries fail:
    ├─→ Logger::error('Email failed after retries')
    └─→ Admin notification (dashboard notice)
```

---

### 9. Admin View Toggle Flow

```
Admin clicks "View as ME User" button
    ↓
POST to Dashboard_Controller
    ↓
├─→ verify_nonce('dsr_toggle_view')
├─→ check_capability('manage_drop_shipped_rail')
│
├─→ Get current view mode
│   └─→ Dashboard_Manager::get_view_mode($user_id)
│       └─→ get_user_meta($user_id, 'dsr_view_mode', true)
│
├─→ Toggle mode
│   └─→ $new_mode = ($current_mode === 'admin') ? 'me' : 'admin'
│
├─→ Dashboard_Manager::set_view_mode($user_id, $new_mode)
│   └─→ update_user_meta($user_id, 'dsr_view_mode', $new_mode)
│
└─→ Redirect back to dashboard
    └─→ Dashboard renders with new view mode
        ├─→ If 'me' mode: Hide admin controls, show ME-only interface
        └─→ If 'admin' mode: Show all admin controls
```

### 10. Resend Email Notification Flow

```
Admin clicks "Resend Email" button for specific notification
    ↓
POST to Dashboard_Controller
    ↓
├─→ verify_nonce('dsr_resend_email')
├─→ check_capability('manage_drop_shipped_rail')
│
├─→ $order_id = absint($_POST['order_id'])
├─→ $notification_type = sanitize_text_field($_POST['notification_type'])
│
├─→ Email_Sender::resend_notification($order_id, $notification_type)
    ↓
    ├─→ Order_Repository::find_by_id($order_id)
    │   └─→ Load Order_Model
    │
    ├─→ Build email data based on notification type
    │   └─→ For 'address_change': Load old/new address from ack history
    │   └─→ For 'quantity_change': Load old/new items from ack history
    │   └─→ For 'special_instructions': Load current instructions
    │   └─→ For 'hold_status': Load hold reason
    │   └─→ For 'cancel_status': Load cancel reason
    │
    ├─→ Email_Sender::send_email($notification_type, $order_id, $data)
    │   └─→ (Normal email sending flow)
    │
    ├─→ Log resend attempt
    │   └─→ Logger::info('Email manually resent', [
    │           'order_id' => $order_id,
    │           'notification_type' => $notification_type,
    │           'user_id' => get_current_user_id()
    │       ])
    │
    └─→ Return success/failure status
│
└─→ Redirect with success/error message
    └─→ wp_redirect(add_query_arg('message', 'email_resent'))
```

### 11. Email Template Preview Flow

```
Admin clicks "Preview" button on Email Templates tab
    ↓
AJAX POST to admin-ajax.php (action: dsr_preview_email_template)
    ↓
Email_Template_Manager::preview_template($type)
    ↓
    ├─→ check_ajax_referer('dsr_email_preview')
    ├─→ check_capability('manage_drop_shipped_rail')
    │
    ├─→ $type = sanitize_text_field($_POST['template_type'])
    │   └─→ One of: daily_summary, address_change, quantity_change, etc.
    │
    ├─→ Create sample order data
    │   └─→ $sample_order = [sample customer, address, rail items]
    │
    ├─→ Email_Factory::create($type, $sample_order, $sample_data)
    │   └─→ Returns appropriate Email object with sample data
    │
    ├─→ Get rendered email HTML
    │   ├─→ $subject = $email->get_subject()
    │   └─→ $body = $email->get_body()
    │
    └─→ wp_send_json_success([
            'subject' => $subject,
            'body' => $body
        ])
│
Client receives response
    ↓
Display in modal popup with subject and body preview
```

### 12. Test Rail Identification Flow

```
Admin clicks "Test Rail Identification" button on Product Configuration tab
    ↓
POST to Settings_Page
    ↓
Rail_Product_Tester::test_rail_identification()
    ↓
    ├─→ check_nonce('dsr_test_rail')
    ├─→ check_capability('manage_drop_shipped_rail')
    │
    ├─→ Get current Rail_Identifier strategy from settings
    │   └─→ Settings_Manager::get('rail_identification_method')
    │       └─→ 'sku_pattern', 'category', or 'meta_field'
    │
    ├─→ Instantiate appropriate identifier
    │   ├─→ SKU_Pattern_Identifier (default: SKU starts with "17-")
    │   ├─→ Category_Identifier (specific WC category)
    │   └─→ Meta_Field_Identifier (product meta field/value)
    │
    ├─→ Query ALL products via WC API
    │   └─→ $args = ['limit' => -1, 'status' => 'publish']
    │   └─→ $products = wc_get_products($args)
    │
    ├─→ Filter products using identifier
    │   └─→ foreach ($products as $product) {
    │           if ($identifier->is_rail_product($product)) {
    │               $rail_products[] = $product;
    │           }
    │       }
    │
    └─→ Display results table
        ├─→ Count: X products identified
        └─→ Table: SKU | Product Name | Category | Price
            └─→ (List all identified products)
```

---

## Conclusion

This data flow document maps all major workflows showing:
- Entry points and triggers
- Decision points and conditions
- Data transformations
- Error handling paths
- Background processing via Action Scheduler
- Integration with WooCommerce and AutomateWoo
- Admin UX features (view toggle, email resend, template preview, rail testing)

These flows ensure:
- Proper data validation and sanitization at each step
- Comprehensive error handling and logging
- Graceful degradation when components fail
- Reliable background processing for async operations
- Audit trail via acknowledgement and log tables
- Complete admin tooling for template management and testing

---

**Next:** DEVELOPMENT-PLAN.md with 20-30 phased implementation plan
