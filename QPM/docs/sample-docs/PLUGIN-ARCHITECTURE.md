# Plugin Architecture Document
## Drop Shipped Rail Plugin

**Version:** 1.0
**Date:** October 11, 2025
**Author:** Claude Code 4.5
**Status:** Architecture Design Phase

---

## Table of Contents

1. [Executive Summary](#executive-summary)
2. [Architectural Approach](#architectural-approach)
3. [Design Patterns](#design-patterns)
4. [Architectural Layers](#architectural-layers)
5. [Core Components](#core-components)
6. [Integration Points](#integration-points)
7. [Security Architecture](#security-architecture)
8. [Error Handling Strategy](#error-handling-strategy)
9. [Caching Strategy](#caching-strategy)
10. [Database Architecture](#database-architecture)
11. [Background Processing](#background-processing)
12. [User Interface Architecture](#user-interface-architecture)
13. [Architectural Constraints](#architectural-constraints)
14. [Technology Stack](#technology-stack)
15. [Performance Considerations](#performance-considerations)
16. [Scalability Considerations](#scalability-considerations)

---

## Executive Summary

The Drop Shipped Rail Plugin follows a **modular, layered architecture** designed for WordPress/WooCommerce environments. The plugin implements a clean separation of concerns using industry-standard design patterns while adhering to Quadica development standards.

**Core Architectural Principles:**
- **Single Responsibility:** Each class has one clear purpose
- **Dependency Injection:** Classes receive dependencies via constructor
- **Interface Segregation:** Small, focused interfaces
- **Open/Closed:** Extensible via hooks and filters
- **Don't Repeat Yourself (DRY):** Shared logic centralized in utility classes
- **Fail Safe:** Graceful degradation with comprehensive error handling

**Architecture Style:** Layered MVC-inspired architecture with repository pattern for data access.

---

## Architectural Approach

### Overall Strategy

The plugin implements a **layered architecture** with clear boundaries between data, business logic, and presentation:

```
┌─────────────────────────────────────────────────────────┐
│                   Presentation Layer                     │
│  (Dashboard UI, Admin Pages, Settings Pages)            │
└─────────────────────────────────────────────────────────┘
                            ↓
┌─────────────────────────────────────────────────────────┐
│                  Business Logic Layer                    │
│  (Order Processing, Stock Management, Email System)     │
└─────────────────────────────────────────────────────────┘
                            ↓
┌─────────────────────────────────────────────────────────┐
│                      Data Layer                          │
│  (Repositories, Models, Database Access)                │
└─────────────────────────────────────────────────────────┘
                            ↓
┌─────────────────────────────────────────────────────────┐
│                   Integration Layer                      │
│  (WooCommerce Hooks, Action Scheduler, AutomateWoo)     │
└─────────────────────────────────────────────────────────┘
```

### Key Architectural Decisions

1. **No AJAX by Default**
   - Following Quadica standards, admin interfaces use traditional page reloads
   - Simpler, more maintainable code
   - Acceptable UX for low-traffic admin interface (1-2 concurrent users)
   - Dashboard saves (tracking numbers, edits) use form POST

2. **Dashboard Edits NOT Synced to WooCommerce**
   - Dashboard operates as independent system
   - Edits to address/quantities on dashboard do NOT update WooCommerce order
   - This is an intentional design decision per PRD Section 2.4 (lines 276-278)
   - Prevents data conflicts and simplifies architecture

3. **Manual Database Schema Deployment**
   - Following Quadica standards, NO database tables created via activation hooks
   - All DDL (CREATE TABLE, ALTER TABLE, DROP TABLE) in separate SQL files
   - Manual execution via phpMyAdmin or MySQL CLI before plugin activation
   - Plugin code NEVER contains table creation logic

4. **Background Processing via Action Scheduler**
   - Stock adjustments queued for background processing
   - Email sending queued for reliability
   - Daily summary scheduled task
   - Prevents timeout issues during order completion

5. **Role-Based Access Control**
   - Custom WordPress role `me_drop_shipper` with restricted capabilities
   - FT admins use standard WordPress admin capabilities plus custom capabilities
   - Capability checks before every sensitive operation

---

## Design Patterns

### 1. Singleton Pattern
**Used For:** Main plugin class
**Purpose:** Single instance of plugin throughout WordPress lifecycle
**Implementation:** Static instance property, private constructor, public getInstance()

```php
class Drop_Shipped_Rail {
    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_dependencies();
        $this->define_hooks();
    }
}
```

### 2. Repository Pattern
**Used For:** Data access layer
**Purpose:** Abstract database operations, centralize query logic
**Implementation:** Separate repository class for each database table

Example repositories:
- `Order_Repository` - CRUD operations for quad_dsr_orders table
- `Acknowledgement_Repository` - CRUD for quad_dsr_acknowledgements table
- `Stock_Log_Repository` - CRUD for quad_dsr_stock_log table
- `Email_Log_Repository` - CRUD for quad_dsr_email_log table
- `Log_Repository` - CRUD for quad_dsr_logs table

### 3. Strategy Pattern
**Used For:** Rail product identification
**Purpose:** Allow flexible configuration of how rail products are identified
**Implementation:** Interface with multiple implementations

```php
interface Rail_Identifier_Strategy {
    public function is_rail_product( $product ): bool;
}

// Implementations:
// - SKU_Pattern_Identifier (default: starts with "17-")
// - Category_Identifier (by product category)
// - Meta_Field_Identifier (by custom field)
```

### 4. Factory Pattern
**Used For:** Email generation
**Purpose:** Create different email types with consistent interface
**Implementation:** Email factory creates appropriate email object based on type

```php
class Email_Factory {
    public function create( $type, $data ) {
        switch ($type) {
            case 'daily_summary':
                return new Daily_Summary_Email( $data );
            case 'address_change':
                return new Address_Change_Email( $data );
            case 'quantity_change':
                return new Quantity_Change_Email( $data );
            // ... other types
        }
    }
}
```

### 5. Observer Pattern
**Used For:** WordPress hooks and action triggers
**Purpose:** Decouple plugin components, enable AutomateWoo integration
**Implementation:** Custom action hooks fired at key events

Example:
```php
// Fire custom action hook
do_action( 'drop_shipped_rail_order_posted', $order_id, $rail_items );

// AutomateWoo can observe this hook and trigger workflows
```

### 6. Template Method Pattern
**Used For:** Email templates
**Purpose:** Define email structure with customizable content
**Implementation:** Abstract email base class with template methods

### 7. Dependency Injection
**Used For:** All major classes
**Purpose:** Loose coupling, testability
**Implementation:** Constructor injection of dependencies

```php
class Order_Processor {
    private $repository;
    private $logger;
    private $email_sender;

    public function __construct(
        Order_Repository $repository,
        Logger $logger,
        Email_Sender $email_sender
    ) {
        $this->repository = $repository;
        $this->logger = $logger;
        $this->email_sender = $email_sender;
    }
}
```

---

## Acknowledgement System Architecture

### Token-Based Acknowledgement Design

**URL Format (Final Design):**
- All acknowledgement links use format: `https://[site-url]/me-ack/?token={secure-token}`
- **No `order_id` or `type` parameters** in URL (token-only design as per Session 004 corrections)
- Single token can acknowledge multiple orders (batch acknowledgements for daily summary)
- Token lookup in database determines which order(s) to acknowledge

**Single vs Batch Acknowledgements:**
- **Single Order:** One acknowledgement record with unique token
- **Batch (Daily Summary):** Multiple acknowledgement records sharing same token
- Handler method `process_email_acknowledgement($token)` handles both cases automatically
- Repository method `find_all_by_token($token)` returns all orders associated with token

**Database Structure:**
- `quad_dsr_acknowledgements` table stores one record per order
- Multiple orders can share same token (for batch acknowledgements)
- Token generation delegates to `Token_Generator` utility class
- Acknowledgement processing delegates token lookup to repository

**Implementation Methods:**
- `Acknowledgement_Handler::generate_acknowledgement_link($order_id, $type)` - Single order link
- `Acknowledgement_Handler::generate_batch_acknowledgement_link($order_ids, $type)` - Batch link (NEW)
- `Acknowledgement_Handler::process_email_acknowledgement($token)` - Process any acknowledgement (single or batch)
- `Acknowledgement_Repository::find_all_by_token($token)` - Find all orders for token (NEW)
- `Acknowledgement_Repository::mark_acknowledged($ack_id, $ip)` - Update existing record (NEW)

---

## Tracking Number History Architecture

### Multi-Version Tracking Support

**Requirement:** PRD specifies preserving history of all tracking numbers entered (PRD lines 459-463)

**Database Design:**
- `tracking_history` (JSON column in `quad_dsr_orders` table)
- Stores array of tracking number objects with timestamps and user IDs
- Format: `[{"tracking_number": "ABC123", "date": "2025-10-12 10:30:00", "user_id": 5}, ...]`
- `tracking_number` field stores most recent tracking number (for backwards compatibility and quick access)
- `tracking_date` field stores timestamp of most recent tracking number

**Model Implementation:**
- `Order_Model` includes `tracking_history` property (array)
- `Order_Model::add_tracking_entry($tracking_number, $user_id)` - Append to history
- `Order_Model::get_tracking_history()` - Return full history array
- `Order_Model::get_latest_tracking()` - Return most recent entry
- Setter for `tracking_number` automatically updates `tracking_history`

**Dashboard Display:**
- Primary display shows most recent tracking number with date
- "View History" link shows expandable list of all previous tracking numbers
- History displayed in reverse chronological order (newest first)

---

## Admin UX Features Architecture

### View Toggle Feature

**Requirement:** PRD requires Admin/ME view toggle (PRD lines 621-639)

**Implementation:**
- Dashboard includes toggle button: "Switch to ME View" / "Switch to Admin View"
- Toggle state stored in user meta: `dsr_view_mode` (values: 'admin' or 'me')
- When in ME view, admin sees exactly what ME users see (no edit controls, no admin columns)
- When in Admin view, all admin controls visible
- Useful for support and testing (admin can see ME experience)

**Dashboard Components Affected:**
- Edit icons (hidden in ME view)
- Admin action dropdowns (hidden in ME view)
- WooCommerce order links (hidden in ME view)
- Manual status change controls (hidden in ME view)
- Hold/Cancel buttons (hidden in ME view)

### Email Resend Feature

**Requirement:** PRD requires per-order email resend controls (PRD line 319)

**Implementation:**
- Admin dashboard includes "Resend Email" button/dropdown per order
- Dropdown options: Daily Summary, Address Change, Quantity Change, Special Instructions, Hold Status, Cancel Status
- Clicking resend generates fresh email with new acknowledgement token
- Original acknowledgement token remains valid
- Resend action logged in acknowledgement history
- Email_Sender class includes `resend_notification($order_id, $email_type, $admin_user_id)` method

---

## Settings Page Features Architecture

### Tab 2: Test Identified Products

**Requirement:** PRD requires test button to show all identified rail products (PRD lines 672-677)

**Implementation:**
- Settings Tab 2 includes "Test Rail Identification" button
- Clicking button triggers AJAX request (exception to no-AJAX rule, justified for admin-only testing feature)
- Response shows table of all products identified as rail products
- Table columns: Product ID, SKU, Product Name, Identification Reason
- Helps admin verify rail identification configuration is correct
- No database changes, read-only operation

**Method:**
- `Rail_Identifier::test_identification()` - Returns array of all identified rail products with reasons
- Uses current settings (SKU pattern, category, meta field)

### Tab 3: Email Template Customization

**Requirement:** PRD requires preview and reset functionality for email templates (PRD lines 678-684)

**Implementation:**
- Settings Tab 3 shows all email templates (Daily Summary, Address Change, Quantity Change, Special Instructions, Hold, Cancel)
- Each template has:
  - Rich text editor (WordPress wp_editor)
  - "Preview" button - Shows modal with rendered template using sample data
  - "Reset to Default" button - Restores original template
- Templates support WooCommerce email variables: `{customer_name}`, `{order_id}`, `{shipping_address}`, `{rail_items}`, `{tracking_number}`, etc.
- Template storage in wp_options: `dsr_email_template_{type}` (e.g., `dsr_email_template_daily_summary`)

**Methods:**
- `Email_Template_Manager::get_template($type)` - Load template with fallback to default
- `Email_Template_Manager::preview_template($type, $sample_data)` - Render with sample data
- `Email_Template_Manager::reset_template($type)` - Restore default template
- `Email_Template_Manager::save_template($type, $content)` - Save customized template

---

## Manual Order Edit Detection Architecture

### Hook Implementation

- Use `woocommerce_saved_order_items` hook (official WooCommerce hook for admin order item saves)
- Fires when admin saves changes to order items via WooCommerce admin
- Parameters: `$order_id` (int), `items` (array of item data)

**Detection Logic:**
- Compare saved items against dashboard order record
- Detect: quantity changes, item additions, item removals
- Calculate stock adjustment needed (increase or decrease)
- Queue stock adjustment via Action Scheduler
- Log changes in stock adjustment log

**Implementation:**
- `Stock_Manager::on_order_items_saved($order_id, $items)` - Hook handler
- `Stock_Manager::detect_rail_item_changes($order_id, $new_items)` - Compare old vs new
- `Stock_Manager::queue_stock_adjustment($order_id, $product_id, $quantity_delta)` - Queue change

---

## Architectural Layers

### 1. Data Layer

**Responsibility:** Database interactions, data persistence, query execution

**Components:**
- **Repositories:** One per database table, encapsulate all queries
- **Models:** Plain PHP objects representing database entities
- **Database Migrations:** SQL files for schema management (manual execution)

**Key Principles:**
- All database access through repositories (no direct `$wpdb` calls in business logic)
- All queries use `$wpdb->prepare()` for security
- Repositories return model objects, not raw arrays
- Transaction support for multi-table operations

**Example:**
```php
class Order_Repository {
    private $wpdb;
    private $table_name;

    public function find_by_id( int $id ): ?Order_Model {
        // Query execution
        // Return Order_Model or null
    }

    public function save( Order_Model $order ): bool {
        // INSERT or UPDATE based on model state
    }

    public function find_by_status( string $status ): array {
        // Return array of Order_Model objects
    }
}
```

### 2. Business Logic Layer

**Responsibility:** Core plugin functionality, business rules enforcement

**Components:**
- **Order_Processor:** Captures orders from WooCommerce, posts to dashboard
- **Stock_Manager:** Manages inventory adjustments
- **Email_Sender:** Handles all email notifications
- **Acknowledgement_Handler:** Processes acknowledgements (email links, dashboard checkboxes)
- **Status_Manager:** Manages order status transitions and business rules
- **Dashboard_Manager:** Coordinates dashboard operations
- **Admin_Action_Handler:** Processes admin edits (address, quantity, instructions)

**Key Principles:**
- No direct database access (use repositories)
- No presentation logic (return data, don't echo HTML)
- Comprehensive error handling
- Logging of all operations
- Validation of all inputs

**Example:**
```php
class Order_Processor {
    public function process_completed_order( int $order_id ): bool {
        // 1. Get WooCommerce order
        // 2. Check if US shipping address
        // 3. Identify rail products
        // 4. Extract order data
        // 5. Save to dashboard via repository
        // 6. Fire action hook for AutomateWoo
        // 7. Queue email notification
        // 8. Log operation
        // 9. Return success/failure
    }
}
```

### 3. Presentation Layer

**Responsibility:** User interface rendering, form handling, user input

**Components:**
- **Dashboard_View:** Main dashboard table, filters, search
- **Admin_Pages:** Settings pages, log viewers
- **Print_Generator:** Generates print-friendly order pages
- **CSV_Exporter:** Generates CSV exports
- **Settings_Pages:** Plugin configuration UI

**Key Principles:**
- All output escaped using WordPress escaping functions
- No business logic in views
- Forms use WordPress nonces
- Capability checks before rendering admin controls
- Responsive CSS (mobile-first)

**Example:**
```php
class Dashboard_View {
    public function render( array $orders, array $filters ): void {
        // Security check
        if ( ! current_user_can( 'view_me_dashboard' ) ) {
            wp_die( 'Unauthorized' );
        }

        // Render header
        // Render filters
        // Render table
        // Escape all output
    }
}
```

### 4. Integration Layer

**Responsibility:** WooCommerce integration, external system coordination

**Components:**
- **WooCommerce_Hook_Handler:** Listens to WC hooks, triggers plugin logic
- **Action_Scheduler_Manager:** Manages background tasks
- **AutomateWoo_Integration:** Fires custom hooks for AutomateWoo
- **Order_Meta_Manager:** Manages WooCommerce order meta fields

**Key Principles:**
- Loose coupling with WooCommerce (hooks only)
- Graceful handling if WooCommerce not active
- Version compatibility checks
- No modifications to WooCommerce core

**Example:**
```php
class WooCommerce_Hook_Handler {
    public function init(): void {
        add_action( 'woocommerce_order_status_completed',
                   [ $this, 'on_order_completed' ], 10, 1 );
    }

    public function on_order_completed( int $order_id ): void {
        // Trigger Order_Processor
        // Handle errors gracefully
    }
}
```

---

## Core Components

### Component Diagram

```
Main Plugin Class (Singleton)
├── Hook_Manager (registers all WP/WC hooks)
├── Role_Manager (creates custom role, capabilities)
├── Dashboard_Manager (coordinates dashboard functionality)
├── Order_Processor (order capture and processing)
├── Stock_Manager (inventory adjustments)
├── Email_System (notification handling)
├── Admin_Action_Handler (admin edits, holds, cancels)
├── Acknowledgement_Handler (email links, dashboard checkboxes)
├── Logger (plugin activity logging)
└── Settings_Manager (plugin configuration)

Repositories (Data Access)
├── Order_Repository
├── Acknowledgement_Repository
├── Stock_Log_Repository
├── Email_Log_Repository
└── Log_Repository

Utilities
├── Rail_Identifier (strategy pattern for product identification)
├── Token_Generator (secure token generation)
├── Date_Time_Helper (timezone conversions)
└── Template_Helper (template rendering)

Views (Presentation)
├── Dashboard_View
├── Settings_View
├── Log_Viewer_View
└── Print_View

Models (Data Objects)
├── Order_Model
├── Acknowledgement_Model
├── Stock_Log_Model
├── Email_Log_Model
└── Log_Model
```

### Component Responsibilities

#### 1. Main Plugin Class (`Drop_Shipped_Rail`)
- **Singleton instance management**
- **Plugin initialization**
- **Dependency injection container (DI)**
- **Hook registration coordination**
- **Component lifecycle management**

#### 2. Hook_Manager
- **Register all WordPress/WooCommerce hooks**
- **Centralize hook definitions**
- **Manage hook priorities**
- **Document hook dependencies**

#### 3. Role_Manager
- **Create `me_drop_shipper` role on activation**
- **Define custom capabilities**
- **Manage capability assignments**
- **Role cleanup on deactivation**

#### 4. Dashboard_Manager
- **Coordinate dashboard functionality**
- **Handle ME user redirect on login**
- **Process dashboard form submissions**
- **Manage dashboard data caching**

#### 5. Order_Processor
- **Capture orders from WooCommerce**
- **Validate order eligibility (US address, contains rail)**
- **Extract order data**
- **Create dashboard entries**
- **Fire AutomateWoo action hooks**
- **Queue email notifications**

#### 6. Stock_Manager
- **Monitor WooCommerce stock changes**
- **Reverse stock reductions for drop shipped rail**
- **Handle manual order edits via `woocommerce_saved_order_items` hook**
- **Detect quantity changes, additions, and removals of rail items**
- **Log all stock adjustments**
- **Queue stock operations via Action Scheduler**

#### 7. Email_System
- **Queue email notifications**
- **Generate email content from templates**
- **Send via WordPress `wp_mail()`**
- **Log all email attempts**
- **Handle email failures and retries**
- **Manage daily summary scheduling**

#### 8. Admin_Action_Handler
- **Process admin edits (address, quantity, instructions)**
- **Handle hold/unhold operations**
- **Handle cancel/un-cancel operations**
- **Trigger email notifications for changes**
- **Log all admin actions**
- **Update acknowledgement history**

#### 9. Acknowledgement_Handler
- **Generate secure acknowledgement tokens**
- **Process email acknowledgement links (token-only, no order_id or type parameters)**
- **Process dashboard acknowledgement checkboxes**
- **Validate tokens (expiration, rate limiting)**
- **Record acknowledgement history**
- **Update order statuses**
- **Support batch acknowledgements (daily summary emails use single token for multiple orders)**
- **Generate single-order acknowledgement links (format: `/me-ack/?token={token}`)**
- **Generate batch acknowledgement links (format: `/me-ack/?token={token}` - same format, token distinguishes batch)**

#### 10. Status_Manager
- **Manage order status transitions**
- **Enforce status transition business rules**
- **Track previous status for hold/cancel restoration** (stored in `previous_status` field in database)
- **Validate manual status changes**
- **Log all status changes**
- **Restore previous status when hold/cancel is removed**

#### 11. Logger
- **Write logs to database table**
- **Support log levels (debug, info, warning, error)**
- **Structured context logging (JSON)**
- **Admin notifications for errors**
- **Log cleanup via Action Scheduler**

#### 12. Settings_Manager
- **Manage plugin settings**
- **Settings page rendering (7 tabs)**
- **Settings validation and sanitization**
- **Default settings**
- **Settings export/import**
- **Tab 2: Test button to identify all rail products**
- **Tab 3: Email template customization with preview and reset functionality**
- **Admin view/ME view toggle feature**
- **Per-order email resend functionality**

---

## Integration Points

### 1. WooCommerce Hooks (Inbound)

**Order Status Change:**
```php
add_action( 'woocommerce_order_status_completed',
           [ $order_processor, 'process_order' ], 10, 1 );
```
- **Purpose:** Capture orders when marked "Completed"
- **Parameters:** `$order_id` (int)
- **Action:** Process order, post to dashboard if eligible

**Stock Management:**
```php
add_action( 'woocommerce_reduce_order_stock',
           [ $stock_manager, 'on_stock_reduced' ], 10, 1 );
add_action( 'woocommerce_saved_order_items',
           [ $stock_manager, 'on_order_items_saved' ], 10, 2 );
```
- **Purpose:** Monitor stock reductions, reverse for drop shipped rail
- **Parameters (on_stock_reduced):** `$order` (WC_Order object)
- **Parameters (on_order_items_saved):** `$order_id` (int), `items` (array)
- **Action:** Queue stock reversal for rail items, detect manual admin edits to quantities

**Order Cancelled:**
```php
add_action( 'woocommerce_order_status_cancelled',
           [ $order_processor, 'on_order_cancelled' ], 10, 1 );
```
- **Purpose:** Update dashboard when WC order cancelled
- **Parameters:** `$order_id` (int)
- **Action:** Mark dashboard order as cancelled

### 2. Custom Action Hooks (Outbound)

**Order Posted to Dashboard:**
```php
do_action( 'drop_shipped_rail_order_posted', $order_id, $rail_items );
```
- **Purpose:** Notify AutomateWoo that order posted
- **Parameters:**
  - `$order_id` (int) - WooCommerce order ID
  - `$rail_items` (array) - Array of rail items with SKU, name, quantity
- **Usage:** AutomateWoo workflows trigger customer notification

**Tracking Number Added:**
```php
do_action( 'drop_shipped_rail_tracking_added', $order_id, $tracking_number, $rail_items );
```
- **Purpose:** Notify AutomateWoo that ME entered tracking
- **Parameters:**
  - `$order_id` (int) - WooCommerce order ID
  - `$tracking_number` (string) - ME tracking number
  - `$rail_items` (array) - Array of rail items
- **Usage:** AutomateWoo workflows send customer shipment notification

### 3. WordPress Action Scheduler

**Stock Adjustment Task:**
```php
as_enqueue_async_action( 'dsr_process_stock_adjustment', [ $order_id, $product_id, $quantity, $direction ] );
```
- **Purpose:** Process stock adjustments in background
- **Priority:** High
- **Retry:** Implemented manually in action handler (see retry strategy below)

**Email Queue Task:**
```php
as_enqueue_async_action( 'dsr_send_email', [ $email_type, $order_id, $recipient ] );
```
- **Purpose:** Send email notifications
- **Priority:** Normal
- **Retry:** Implemented manually in action handler (see retry strategy below)

**Daily Summary Task:**
```php
as_schedule_recurring_action( strtotime( 'tomorrow 08:00:00' ), DAY_IN_SECONDS, 'dsr_send_daily_summary' );
```
- **Purpose:** Send daily summary email at configured time
- **Schedule:** Daily at configured time (default 8:00 AM CST)
- **Retry:** Handled manually in action handler (see retry strategy below)

**Log Cleanup Task:**
```php
as_schedule_recurring_action( time(), WEEK_IN_SECONDS, 'dsr_cleanup_old_logs' );
```
- **Purpose:** Delete logs older than retention period
- **Schedule:** Weekly
- **Retry:** Not critical, skip if fails

### 4. WooCommerce Order Meta

**Meta Fields Stored:**
```php
update_post_meta( $order_id, '_dsr_is_drop_shipped', true );
update_post_meta( $order_id, '_dsr_tracking_number', $tracking_number );
update_post_meta( $order_id, '_dsr_tracking_date', current_time( 'timestamp' ) );
update_post_meta( $order_id, '_dsr_rail_items', $rail_items_array );
```

**Purpose:**
- Enable AutomateWoo workflows to access drop shipped order data
- Provide data for custom order displays
- Track drop shipped orders independently

**Access:**
```php
$is_drop_shipped = get_post_meta( $order_id, '_dsr_is_drop_shipped', true );
$tracking = get_post_meta( $order_id, '_dsr_tracking_number', true );
```

### 5. WordPress User Authentication

**ME User Login Redirect:**
```php
add_filter( 'login_redirect', [ $dashboard_manager, 'redirect_me_user' ], 10, 3 );
```
- **Purpose:** Redirect ME users directly to dashboard after login
- **Condition:** User has `me_drop_shipper` role
- **Target:** Full-screen dashboard URL

---

## Security Architecture

### 1. Authentication & Authorization

**Role-Based Access Control (RBAC):**
```php
// Custom role creation
add_role( 'me_drop_shipper', 'ME Drop Shipper', [
    'read' => true,
    'view_me_dashboard' => true,
    'edit_me_tracking' => true,
    'acknowledge_me_orders' => true,
] );

// Capability checks
if ( ! current_user_can( 'view_me_dashboard' ) ) {
    wp_die( 'You do not have permission to access this page.' );
}
```

**Custom Capabilities:**
- `view_me_dashboard` - View dashboard interface
- `edit_me_tracking` - Enter/update tracking numbers
- `acknowledge_me_orders` - Acknowledge orders
- `manage_drop_shipped_rail` - Admin capability for full plugin access

**Capability Matrix:**
```
Capability                   | ME User | FT Admin | Shop Manager
-----------------------------|---------|----------|-------------
view_me_dashboard            |    ✓    |    ✓     |      ✓
edit_me_tracking             |    ✓    |    ✓     |      ✓
acknowledge_me_orders        |    ✓    |    ✓     |      ✓
manage_drop_shipped_rail     |    ✗    |    ✓     |      ✗
manage_options               |    ✗    |    ✓     |      ✗
```

### 2. Input Sanitization

**All user input sanitized using WordPress functions:**

```php
// Text inputs
$customer_name = sanitize_text_field( $_POST['customer_name'] );

// Email addresses
$email = sanitize_email( $_POST['email'] );

// URLs
$url = esc_url_raw( $_POST['url'] );

// Integers
$order_id = absint( $_POST['order_id'] );

// Arrays
$items = array_map( 'sanitize_text_field', $_POST['items'] );

// JSON data
$address = json_decode( sanitize_textarea_field( $_POST['address'] ), true );
```

### 3. Output Escaping

**All output escaped based on context:**

```php
// HTML content
echo esc_html( $customer_name );

// HTML attributes
echo '<div data-order-id="' . esc_attr( $order_id ) . '">';

// URLs
echo '<a href="' . esc_url( $dashboard_url ) . '">';

// JavaScript data
echo '<script>var orderData = ' . wp_json_encode( $order_data ) . ';</script>';

// Database queries
$wpdb->prepare( "SELECT * FROM {$table_name} WHERE order_id = %d", $order_id );
```

### 4. Nonce Verification

**All form submissions protected with nonces:**

```php
// Generate nonce
wp_nonce_field( 'dsr_save_tracking', 'dsr_tracking_nonce' );

// Verify nonce
if ( ! isset( $_POST['dsr_tracking_nonce'] )
     || ! wp_verify_nonce( $_POST['dsr_tracking_nonce'], 'dsr_save_tracking' ) ) {
    wp_die( 'Security check failed' );
}
```

**Nonce Actions:**
- `dsr_save_tracking` - Save tracking number
- `dsr_acknowledge_order` - Acknowledge order
- `dsr_edit_address` - Edit shipping address
- `dsr_edit_quantity` - Edit quantities
- `dsr_hold_order` - Hold/unhold order
- `dsr_cancel_order` - Cancel order
- `dsr_save_settings` - Save plugin settings

### 5. Acknowledgement Token Security

**Cryptographically secure tokens:**

```php
class Token_Generator {
    public function generate(): string {
        // 32-character random hex string
        return bin2hex( random_bytes( 16 ) );
    }

    public function validate( string $token, int $order_id ): bool {
        // Check token exists
        // Check not expired (90 days default)
        // Check rate limit (10 clicks/hour max)
        // Return validation result
    }
}
```

**Token Properties:**
- **Length:** 32 characters (16 bytes hex-encoded)
- **Uniqueness:** One token per order per acknowledgement type
- **Expiration:** 90 days (configurable)
- **Rate Limiting:** Max 10 clicks per hour per token
- **Idempotent:** Multiple clicks allowed, all recorded

### 6. SQL Injection Prevention

**All queries use prepared statements:**

```php
// Good - prepared statement
$results = $wpdb->get_results(
    $wpdb->prepare(
        "SELECT * FROM {$table_name} WHERE status = %s AND posted_date > %s",
        $status,
        $date
    )
);

// Bad - NEVER do this
$results = $wpdb->get_results(
    "SELECT * FROM {$table_name} WHERE status = '{$status}'"
);
```

### 7. Data Privacy

**Minimal PII Storage:**
- Customer name and address only (required for shipping)
- No email addresses stored in plugin tables
- No phone numbers stored
- No payment information stored
- No order totals or pricing stored

**Compliance:**
- GDPR-friendly (minimal PII, retention policies)
- No unnecessary data collection
- Data retention configurable (default 90 days for logs)

---

## Error Handling Strategy

### 1. Error Classification

**Error Levels:**
- **DEBUG:** Verbose information for troubleshooting (only when debug mode enabled)
- **INFO:** General informational messages (order captured, email sent)
- **WARNING:** Non-critical issues (email bounce, stock adjustment retry)
- **ERROR:** Critical issues requiring admin attention (database error, integration failure)

### 2. Error Handling Approach

**Graceful Degradation:**
- If one component fails, other components continue operating
- Non-critical failures logged but don't block execution
- Critical failures logged and admin alerted

**Example:**
```php
try {
    $this->order_repository->save( $order );
    $this->logger->info( 'Order saved successfully', [ 'order_id' => $order->get_id() ] );
} catch ( \Exception $e ) {
    $this->logger->error( 'Failed to save order', [
        'order_id' => $order->get_id(),
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
    ] );

    // Admin notification for critical error
    $this->notify_admin_of_error( $e );

    // Return false to indicate failure
    return false;
}
```

### 3. Logging Strategy

**All operations logged with context:**
```php
$this->logger->log( 'info', 'Order captured from WooCommerce', [
    'order_id' => $order_id,
    'customer' => $customer_name,
    'rail_items_count' => count( $rail_items ),
    'posted_date' => current_time( 'mysql' ),
] );
```

**Log Structure:**
- **Level:** debug, info, warning, error
- **Message:** Human-readable description
- **Context:** Structured data (JSON) with relevant details
- **Timestamp:** Automatic

**Log Storage:**
- Database table: `quad_dsr_logs`
- Retention: 90 days (configurable)
- Admin viewer: Searchable, filterable UI in settings

### 4. Admin Notifications

**Critical errors trigger admin notifications:**
- Stock adjustment failed after retries
- Email sending failed after retries
- Database errors
- Integration failures

**Notification Methods:**
- Admin email (configurable recipient)
- Admin notice in WordPress admin
- Dashboard badge/counter for errors

### 5. Retry Logic

**Manual retry implementation for transient failures:**

Action Scheduler does NOT automatically retry failed actions. The plugin implements manual retry logic within action handlers.

```php
// Queue initial action
as_enqueue_async_action( 'dsr_send_email', [ $email_data ] );

// Handler implementation with retry logic
add_action( 'dsr_send_email', function( $email_data ) {
    try {
        // Attempt to send email
        $result = wp_mail( $email_data['to'], $email_data['subject'], $email_data['body'] );

        if ( ! $result ) {
            throw new \Exception( 'Email sending failed' );
        }

        // Log success
        $logger->info( 'Email sent successfully', [ 'email_data' => $email_data ] );

        // Clean up attempt counter on success
        delete_transient( 'dsr_email_attempt_' . $email_data['id'] );

    } catch ( \Exception $e ) {
        // Get current attempt count from action metadata
        $attempt = get_transient( 'dsr_email_attempt_' . $email_data['id'] ) ?: 0;
        $attempt++;

        if ( $attempt <= 3 ) {
            // Log retry
            $logger->warning( "Email failed, retry attempt {$attempt}/3", [ 'error' => $e->getMessage() ] );

            // Store attempt count
            set_transient( 'dsr_email_attempt_' . $email_data['id'], $attempt, HOUR_IN_SECONDS );

            // Requeue with exponential backoff: 1 min, 5 min, 15 min
            $backoff = [ 1 => 60, 2 => 300, 3 => 900 ];
            as_schedule_single_action( time() + $backoff[ $attempt ], 'dsr_send_email', [ $email_data ] );
        } else {
            // All retries exhausted
            $logger->error( 'Email failed after 4 attempts', [ 'error' => $e->getMessage() ] );
            delete_transient( 'dsr_email_attempt_' . $email_data['id'] );

            // Notify admin of final failure
            $this->notify_admin_of_error( $e );
        }
    }
});
```

**Retry Strategy:**
- **Attempts:** Up to 4 attempts total (1 initial + 3 retries)
- **Backoff:** Exponential delays between retry attempts
  - Attempt 1: Immediate (initial attempt)
  - Attempt 2: After 1 minute (first retry)
  - Attempt 3: After 5 minutes (second retry)
  - Attempt 4: After 15 minutes (third retry)
- **Tracking:** Attempt count stored in transients (1-hour expiry)
- **Logging:** Each attempt logged with context
- **Final Failure:** Admin notified after all retry attempts exhausted
- **Cleanup:** Transient deleted after final failure or success

---

## Caching Strategy

### 1. Dashboard Data Caching

**WordPress Transients API:**
```php
// Check cache
$orders = get_transient( 'dsr_dashboard_orders' );

if ( false === $orders ) {
    // Cache miss - fetch from database
    $orders = $this->order_repository->get_active_orders();

    // Cache for 5 minutes
    set_transient( 'dsr_dashboard_orders', $orders, 5 * MINUTE_IN_SECONDS );
}

return $orders;
```

**Cache Invalidation:**
- Any data change invalidates cache
- Tracking number saved → delete transient
- Admin edit → delete transient
- Order acknowledged → delete transient
- Status changed → delete transient

```php
// Invalidate cache
delete_transient( 'dsr_dashboard_orders' );
```

### 2. Settings Caching

**Settings cached automatically by WordPress:**
```php
// WordPress caches get_option() results automatically
$settings = get_option( 'dsr_settings', [] );
```

**No manual caching needed** for plugin settings.

### 3. No Object Caching

**Rationale:**
- Low traffic (1-2 concurrent users)
- Small data sets (< 5,000 orders)
- Kinsta provides server-level caching
- Complexity not justified for use case

**Performance sufficient** without object caching.

---

## Database Architecture

### 1. Manual Schema Deployment

**Critical Constraint:** Following Quadica standards, database tables created ONLY via manual SQL scripts.

**Prohibited:**
- NO `register_activation_hook()` for table creation
- NO WordPress `dbDelta()` function
- NO runtime table modifications
- NO programmatic schema changes

**Required Approach:**
1. SQL scripts in `docs/database/install/`
2. Sequential numbering: `01-create-tables.sql`, `02-add-indexes.sql`
3. Manual execution via phpMyAdmin or MySQL CLI
4. Deployment documentation in `docs/database/DEPLOYMENT.md`

### 2. Table Structure

**Naming Convention:** `{wp_prefix}quad_dsr_{table_name}`

**Example:** `wp_quad_dsr_orders`

**Five Tables:**

1. **`quad_dsr_orders`** - Drop shipment order records
2. **`quad_dsr_acknowledgements`** - Acknowledgement history
3. **`quad_dsr_stock_log`** - Stock adjustment log
4. **`quad_dsr_email_log`** - Email notification log
5. **`quad_dsr_logs`** - Plugin activity log (Note: uses Quadica standard naming, not `wp_drop_shipped_logs` as mentioned in early PRD drafts)

### 2.1 Table Field Specifications

**Table 1: `quad_dsr_orders`**
- **Core Fields:** id, order_id, customer_name, shipping_address (JSON), rail_items (JSON), status, posted_date, hold_status, created_at, updated_at
- **Tracking Fields:** tracking_number, tracking_date, tracking_history (JSON)
  - `tracking_history` stores array: `[{"tracking_number": "ABC123", "date": "2025-10-12 10:30:00", "user_id": 5}, ...]`
- **Status Fields:** status, previous_status
  - `previous_status` stores status before hold/cancel for restoration when hold/cancel removed
- **Admin Fields:** special_instructions

**Table 2: `quad_dsr_acknowledgements`**
- Fields: id, order_id, acknowledgement_type, acknowledgement_method, acknowledgement_date, user_id, ip_address, token, created_at
- Supports batch acknowledgements: multiple rows can share same token for daily summary emails

**Table 3: `quad_dsr_stock_log`**
- Fields: id, order_id, product_id, sku, quantity, direction, reason, user_id, created_at

**Table 4: `quad_dsr_email_log`**
- Fields: id, order_id, recipient, email_type, subject, status, sent_date, error_message, created_at

**Table 5: `quad_dsr_logs`**
- Fields: id, log_level, message, context (JSON), created_at
- **Naming Note:** Uses Quadica standard `quad_dsr_logs`, not `wp_drop_shipped_logs` as mentioned in PRD line 1256

### 3. Repository Pattern

**All database access through repositories:**

```php
class Order_Repository {
    private $wpdb;
    private $table_name;

    public function __construct() {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->table_name = $wpdb->prefix . 'quad_dsr_orders';
    }

    public function find_by_id( int $id ): ?Order_Model {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE id = %d",
            $id
        );

        $row = $this->wpdb->get_row( $sql, ARRAY_A );

        return $row ? Order_Model::from_array( $row ) : null;
    }
}
```

### 4. Transaction Support

**Multi-table operations use transactions:**

```php
$this->wpdb->query( 'START TRANSACTION' );

try {
    // Multiple operations
    $this->order_repository->save( $order );
    $this->acknowledgement_repository->create( $ack );
    $this->email_log_repository->create( $log );

    $this->wpdb->query( 'COMMIT' );
} catch ( \Exception $e ) {
    $this->wpdb->query( 'ROLLBACK' );
    throw $e;
}
```

---

## Background Processing

### WordPress Action Scheduler

**Used For:**
- Stock adjustments (immediate, queued)
- Email notifications (queued)
- Daily summary emails (scheduled)
- Log cleanup (scheduled weekly)

**Task Types:**

1. **Async Actions (Immediate Processing)**
```php
as_enqueue_async_action( 'dsr_process_stock_adjustment', [ $data ] );
```
- Process as soon as possible
- Queued for immediate execution
- Retries implemented manually in handler (see Error Handling Strategy → Retry Logic)

2. **Scheduled Actions (Future Execution)**
```php
as_schedule_single_action( time() + 3600, 'dsr_delayed_task', [ $data ] );
```
- Execute at specific time
- One-time execution

3. **Recurring Actions (Cron-style)**
```php
as_schedule_recurring_action( strtotime( 'tomorrow 08:00:00' ), DAY_IN_SECONDS, 'dsr_daily_summary' );
```
- Execute on schedule
- Automatic rescheduling after each execution
- First run at specified time, then repeats at defined interval

**Error Handling:**
- Action Scheduler does NOT automatically retry failed actions
- Plugin implements manual retry logic within action handlers
- Handler catches exceptions and requeues with exponential backoff
- See detailed retry implementation in Error Handling Strategy → Retry Logic section
- Final failures logged to plugin log
- Admin notified of critical failures after all retry attempts exhausted

---

## User Interface Architecture

### 1. No AJAX Design Decision

**Following Quadica standards:** Admin interfaces use traditional page reloads, not AJAX.

**Rationale:**
- Simpler, more maintainable code
- Fewer edge cases and error scenarios
- Acceptable UX for low-traffic admin interface (1-2 concurrent users)
- Page reloads ensure data consistency
- Form POST more reliable than AJAX for admin operations

**Implementation:**
- Dashboard table filtering → Form GET with URL parameters
- Tracking number save → Form POST with redirect
- Admin edits → Form POST with redirect
- Bulk operations → Form POST with redirect

**User Feedback:**
- WordPress admin notices for success/error messages
- Redirect to same page with success message
- No loading spinners required

### 2. Responsive Design

**Mobile-First Approach:**
- Base styles for 320px minimum width
- Progressive enhancement for larger screens
- Touch-optimized for mobile (larger tap targets)

**Breakpoints:**
- **320px:** Mobile (single column, stacked layout)
- **768px:** Tablet (optimized table, some columns hidden)
- **1024px:** Desktop (full table, all columns visible)
- **1440px:** Large desktop (maximum information density)

**Responsive Table Strategy:**
- Hide non-critical columns on mobile
- "View Details" button expands row on mobile
- Horizontal scroll for table on small screens (fallback)
- Filters collapse into dropdown menu on mobile

### 3. Print Layout

**Print-Friendly CSS:**
```css
@media print {
    .no-print { display: none; }
    .print-page { page-break-after: always; }
    body { font-size: 12pt; }
    table { width: 100%; border-collapse: collapse; }
}
```

**Print View:**
- Clean layout without dashboard chrome
- Fast Tracks logo
- Order details formatted for packing slip
- One order per page
- Bulk print: All selected orders in single print job

### 4. CSV Export

**Format:**
```csv
Order ID,Customer Name,Street,City,State,ZIP,SKU,Product Name,Qty,Special Instructions
12345,John Smith,123 Main St,Austin,TX,78701,17-001,ME Rail 3ft,2,Handle with care
12345,John Smith,123 Main St,Austin,TX,78701,17-002,ME Rail 6ft,1,Handle with care
```

**Implementation:**
- PHP generates CSV (no external library needed)
- Proper CSV escaping (quotes, commas)
- UTF-8 BOM for Excel compatibility
- Content-Disposition header for download
- One row per line item (not per order)

---

## Architectural Constraints

### 1. Quadica Standards Compliance

**From CLAUDE.md, SECURITY.md, AJAX.md, Database Standards:**

✅ **MUST:**
- Use manual SQL scripts for all schema changes
- Sanitize all inputs, escape all outputs
- Use `$wpdb->prepare()` for all queries
- Default to NO AJAX (page reloads acceptable)
- Follow WordPress Coding Standards (WPCS)
- Implement proper error logging
- Use Action Scheduler for background tasks

❌ **MUST NOT:**
- Create tables via activation hooks or `dbDelta()`
- Use AJAX without justification
- Store credentials in source control
- Modify WordPress or WooCommerce core files
- Make synchronous API calls during order processing

### 2. WordPress/WooCommerce Constraints

**Compatibility:**
- WordPress 6.8+ required
- WooCommerce 9.9+ required
- PHP 8.1+ required
- MySQL 5.7+ / MariaDB 10.2+ required

**Standards:**
- Follow WordPress Plugin Handbook
- Follow WooCommerce extension best practices
- Use WordPress APIs (not direct database access when WP function available)
- Respect WordPress security model

### 3. Performance Constraints

**Site Context:**
- Low traffic: 1-2 concurrent admin users
- Low order volume: 1-10 orders/day (bursts up to 30)
- Moderate data: Up to 5,000 orders in dashboard
- No over-optimization needed

**Performance Targets:**
- Dashboard page load: < 2 seconds for 100 orders
- Save operations: < 1 second
- Background tasks: No timeout constraints

### 4. No WooCommerce Order Sync

**Critical Design Decision:**
- Dashboard edits (address, quantities) do NOT sync back to WooCommerce order
- Dashboard operates as independent system
- Prevents data conflicts
- Simplifies architecture
- Intentional per PRD Section 2.4

---

## Technology Stack

### Core Technologies
- **PHP:** 8.1+
- **WordPress:** 6.8+
- **WooCommerce:** 9.9+
- **MySQL/MariaDB:** 5.7+ / 10.2+

### WordPress APIs
- **$wpdb:** Database access
- **Transients API:** Caching
- **Options API:** Settings storage
- **Roles & Capabilities API:** Authentication/authorization
- **Action Scheduler:** Background processing

### Dependencies
- **AutomateWoo:** Customer email workflows
- **Post SMTP Pro:** Email delivery (via `wp_mail()`)
- **PDF Invoice Builder Pro:** PDF document generation (separate config)
- **ACF Pro:** (Optional) Product meta fields

### Development Tools
- **Composer:** Dependency management, autoloading (PSR-4)
- **PHP_CodeSniffer:** Code quality, WPCS validation
- **PHPUnit:** Unit testing (optional, minimal for this project)

### No External Services
- No API dependencies
- No cloud services
- Self-contained plugin
- Email via Post SMTP Pro (already installed)

---

## Performance Considerations

### 1. Query Optimization

**Indexed Fields:**
- `order_id` - Primary lookup field
- `status` - Frequent filtering
- `posted_date` - Sorting, date range filtering
- `tracking_number` - Search functionality

**Efficient Pagination:**
```php
// Use LIMIT with OFFSET
$sql = $wpdb->prepare(
    "SELECT * FROM {$table_name}
     WHERE status IN ('new', 'acknowledged')
     ORDER BY posted_date ASC
     LIMIT %d OFFSET %d",
    $per_page,
    $offset
);
```

**Avoid N+1 Queries:**
```php
// Bad: N+1 queries
foreach ( $orders as $order ) {
    $acks = $this->ack_repository->find_by_order_id( $order->get_id() );
}

// Good: Single query with JOIN
$orders_with_acks = $this->order_repository->get_orders_with_acknowledgements( $filters );
```

### 2. Caching

- **Dashboard data:** 5-minute transient cache
- **Settings:** WordPress option cache (automatic)
- **No object caching:** Not needed for this use case

### 3. Background Processing

**Offload time-consuming operations:**
- Stock adjustments → Action Scheduler
- Email sending → Action Scheduler
- No blocking during order completion

### 4. Lazy Loading

**Load data only when needed:**
- Dashboard table: Paginated results (50 per page default)
- Acknowledgement history: Loaded on demand (expandable)
- Log viewer: Paginated, filterable

---

## Scalability Considerations

### Expected Growth
- **Current:** 1-10 orders/day
- **Future:** Up to 30 orders/day (bursts)
- **Annual:** 2,000-3,000 orders/year
- **Dashboard capacity:** 5,000 orders

**Conclusion:** Plugin designed for current and expected future volumes. No significant growth anticipated.

### Scalability Strategies

**If volumes grow beyond expectations:**

1. **Database Optimization**
   - Add covering indexes for frequent query patterns
   - Archive old orders (move to separate table)
   - Partition tables by year

2. **Caching Enhancements**
   - Increase transient cache duration
   - Add object caching (Redis/Memcached)
   - Cache acknowledgement counts

3. **Query Optimization**
   - Cursor-based pagination (instead of OFFSET)
   - Materialized views for summary stats
   - Read replicas for reporting

4. **UI Optimization**
   - Consider AJAX for dashboard table (trade-off: complexity vs UX)
   - Virtual scrolling for large tables
   - More aggressive pagination (fewer rows per page)

**Current architecture supports up to 10,000 orders** without modifications.

---

## Conclusion

This architecture provides a solid foundation for the Drop Shipped Rail Plugin, balancing:

- **Simplicity:** Clean, maintainable code following WordPress standards
- **Security:** Role-based access, input sanitization, output escaping, secure tokens
- **Reliability:** Comprehensive error handling, logging, background processing, retries
- **Performance:** Optimized for expected volumes, appropriate caching, efficient queries
- **Maintainability:** Clear separation of concerns, modular design, well-documented
- **Compliance:** Adheres to all Quadica development standards and WordPress best practices

The architecture is **right-sized** for the business requirements: powerful enough to handle the workflow reliably, simple enough to maintain easily, and flexible enough to accommodate future enhancements.

---

**Next Steps:**
1. Review and approve this architecture document
2. Create detailed file structure (FILE-STRUCTURE.md)
3. Create class diagrams (see `docs/class-diagrams/README.md` for categorized class definitions)
4. Document data flows (DATA-FLOW.md)
5. Create phased development plan (DEVELOPMENT-PLAN.md)
6. Begin implementation Phase 1
