# File Structure Document
## Drop Shipped Rail Plugin

**Version:** 1.0
**Date:** October 11, 2025
**Author:** Claude Code 4.5
**Status:** Architecture Design Phase

---

## Table of Contents

1. [Overview](#overview)
2. [Root Directory](#root-directory)
3. [Includes Directory](#includes-directory)
4. [Assets Directory](#assets-directory)
5. [Templates Directory](#templates-directory)
6. [Database Scripts](#database-scripts)
7. [Tests Directory](#tests-directory)
8. [Documentation Directory](#documentation-directory)
9. [File Dependency Graph](#file-dependency-graph)
10. [Autoloading Strategy](#autoloading-strategy)

---

## Overview

The Drop Shipped Rail plugin follows WordPress plugin conventions with a modular, organized file structure. All PHP classes use PSR-4 autoloading via Composer.

**Plugin Slug:** `drop-shipped-rail`
**Plugin Directory:** `wp-content/plugins/drop-shipped-rail/`
**Namespace Root:** `Quadica\DropShippedRail\`
**Database Table Prefix:** `{wp_prefix}quad_dsr_`

---

## Root Directory

```
wp-content/plugins/drop-shipped-rail/
├── drop-shipped-rail.php          # Main plugin file
├── composer.json                  # Composer dependencies and autoloading
├── composer.lock                  # Composer lock file
├── package.json                   # NPM dependencies (if needed)
├── README.md                      # Plugin README
├── .gitignore                     # Git ignore file
├── phpcs.xml                      # PHP CodeSniffer configuration
├── includes/                      # PHP classes
├── assets/                        # CSS, JS, images
├── templates/                     # View templates
├── languages/                     # Translation files (i18n)
├── tests/                         # Unit and integration tests
└── docs/                          # Plugin documentation
```

**Note:** No `uninstall.php` file - per PRD requirements, plugin uninstallation functionality is not required. The plugin will remain installed once activated.

### File: `drop-shipped-rail.php`

**Purpose:** Main plugin bootstrap file
**Loaded By:** WordPress plugin system
**Dependencies:** None (first file loaded)

**Responsibilities:**
- Plugin header comment (name, version, author, etc.)
- Security check (`defined('ABSPATH')`)
- Define plugin constants (VERSION, DIR, URL, etc.)
- Require Composer autoloader
- Initialize main plugin singleton
- Register activation/deactivation hooks

**Contents:**
```php
<?php
/**
 * Plugin Name: Drop Shipped Rail
 * Plugin URI: https://handlaidtrack.com
 * Description: Manages drop shipping of Micro Engineering rail products to US customers
 * Version: 1.0.0
 * Author: Fast Tracks / Quadica Developments
 * Author URI: https://handlaidtrack.com
 * Requires at least: 6.8
 * Requires PHP: 8.1
 * WC requires at least: 9.9
 * WC tested up to: 9.9
 * Text Domain: drop-shipped-rail
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly
}

// Plugin constants
define( 'DSR_VERSION', '1.0.0' );
define( 'DSR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DSR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DSR_PLUGIN_FILE', __FILE__ );
define( 'DSR_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

// Composer autoloader
require_once DSR_PLUGIN_DIR . 'vendor/autoload.php';

// Initialize plugin
function dsr_initialize_plugin() {
    return \Quadica\DropShippedRail\Plugin::get_instance();
}
add_action( 'plugins_loaded', 'dsr_initialize_plugin' );

// Activation hook
register_activation_hook( __FILE__, [ 'Quadica\DropShippedRail\Activator', 'activate' ] );

// Deactivation hook
register_deactivation_hook( __FILE__, [ 'Quadica\DropShippedRail\Deactivator', 'deactivate' ] );
```

### File: `composer.json`

**Purpose:** Composer configuration for autoloading and dependencies
**Loaded By:** Composer
**Dependencies:** None

**Contents:**
```json
{
    "name": "quadica/drop-shipped-rail",
    "description": "Manages drop shipping of Micro Engineering rail products to US customers",
    "type": "wordpress-plugin",
    "require": {
        "php": ">=8.1"
    },
    "require-dev": {
        "phpunit/phpunit": "^9.0",
        "wp-coding-standards/wpcs": "^2.3"
    },
    "autoload": {
        "psr-4": {
            "Quadica\\DropShippedRail\\": "includes/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "Quadica\\DropShippedRail\\Tests\\": "tests/"
        }
    }
}
```

### File: `README.md`

**Purpose:** Plugin documentation for developers
**Contents:**
- Plugin overview
- Installation instructions
- Database setup instructions (link to docs/database/DEPLOYMENT.md)
- Configuration guide
- Development setup
- Testing instructions

---

## Includes Directory

```
includes/
├── Plugin.php                           # Main plugin singleton class
├── Activator.php                        # Plugin activation handler
├── Deactivator.php                      # Plugin deactivation handler
│
├── Core/                                # Core functionality
│   ├── Hook_Manager.php                 # Registers all WP/WC hooks
│   ├── Role_Manager.php                 # Manages custom user roles
│   ├── Settings_Manager.php             # Plugin settings management
│   └── Logger.php                       # Logging system
│
├── Repositories/                        # Data access layer (Repository pattern)
│   ├── Abstract_Repository.php          # Base repository class
│   ├── Order_Repository.php             # quad_dsr_orders table access
│   ├── Acknowledgement_Repository.php   # quad_dsr_acknowledgements table
│   ├── Stock_Log_Repository.php         # quad_dsr_stock_log table
│   ├── Email_Log_Repository.php         # quad_dsr_email_log table
│   └── Log_Repository.php               # quad_dsr_logs table
│
├── Models/                              # Data models (Plain PHP objects)
│   ├── Order_Model.php                  # Drop shipment order entity
│   ├── Acknowledgement_Model.php        # Acknowledgement entity
│   ├── Stock_Log_Model.php              # Stock adjustment entity
│   ├── Email_Log_Model.php              # Email log entity
│   └── Log_Model.php                    # Plugin log entity
│
├── Services/                            # Business logic layer
│   ├── Order_Processor.php              # Order capture and processing
│   ├── Stock_Manager.php                # Inventory adjustment logic
│   ├── Email_Sender.php                 # Email notification system
│   ├── Acknowledgement_Handler.php      # Acknowledgement processing
│   ├── Status_Manager.php               # Order status transitions
│   └── Admin_Action_Handler.php         # Admin edit operations
│
├── Integration/                         # External system integration
│   ├── WooCommerce_Hook_Handler.php     # WC hook listener
│   ├── Action_Scheduler_Manager.php     # Background task management
│   ├── AutomateWoo_Integration.php      # AutomateWoo hook firing
│   └── Order_Meta_Manager.php           # WC order meta management
│
├── Dashboard/                           # Dashboard functionality
│   ├── Dashboard_Manager.php            # Dashboard coordinator
│   ├── Dashboard_Controller.php         # Dashboard request handling
│   ├── Acknowledgement_Endpoint.php     # Public /me-ack/ endpoint
│   ├── Table_Data_Provider.php          # Dashboard table data
│   ├── Filter_Handler.php               # Table filtering logic
│   ├── Search_Handler.php               # Search functionality
│   └── Bulk_Action_Handler.php          # Bulk operations
│
├── Admin/                               # WordPress admin integration
│   ├── Admin_Menu.php                   # Admin menu registration
│   ├── Settings_Page.php                # Settings page controller
│   ├── Log_Viewer_Page.php              # Log viewer page
│   ├── Admin_Notices.php                # Admin notification system
│   ├── Email_Template_Manager.php       # Email template preview/reset
│   └── Rail_Product_Tester.php          # Test rail identification logic
│
├── Email/                               # Email system
│   ├── Email_Factory.php                # Email object factory
│   ├── Abstract_Email.php               # Base email class
│   ├── Daily_Summary_Email.php          # Daily summary email
│   ├── Address_Change_Email.php         # Address change notification
│   ├── Quantity_Change_Email.php        # Quantity change notification
│   ├── Special_Instructions_Email.php   # Special instructions notification
│   ├── Hold_Status_Email.php            # Hold status notification
│   ├── Cancel_Status_Email.php          # Cancellation notification
│   └── Email_Queue_Processor.php        # Email queue handler
│
├── Utilities/                           # Helper classes
│   ├── Rail_Identifier/                 # Rail product identification
│   │   ├── Rail_Identifier_Interface.php
│   │   ├── SKU_Pattern_Identifier.php   # SKU-based identification (default)
│   │   ├── Category_Identifier.php      # Category-based identification
│   │   └── Meta_Field_Identifier.php    # Meta field-based identification
│   ├── Token_Generator.php              # Secure token generation
│   ├── Date_Time_Helper.php             # Timezone and date utilities
│   ├── Template_Helper.php              # Template rendering
│   └── CSV_Generator.php                # CSV export utility
│
└── Views/                               # Presentation layer (returns data for templates)
    ├── Dashboard_View.php               # Dashboard data preparation
    ├── Settings_View.php                # Settings page data
    ├── Log_Viewer_View.php              # Log viewer data
    └── Print_View.php                   # Print page data
```

### Detailed File Descriptions

#### `includes/Plugin.php`
**Purpose:** Main plugin singleton class
**Namespace:** `Quadica\DropShippedRail`
**Dependencies:** All core components
**Pattern:** Singleton

**Responsibilities:**
- Single instance management
- Initialize all components
- Dependency injection container
- Plugin lifecycle coordination

**Key Methods:**
- `get_instance()` - Get singleton instance
- `load_dependencies()` - Initialize all components
- `define_hooks()` - Register WordPress hooks
- `get_version()` - Get plugin version
- `get_logger()` - Get logger instance
- `get_settings()` - Get settings manager

**Depends On:** All other classes (instantiates them)
**Used By:** `drop-shipped-rail.php` (main plugin file)

---

#### `includes/Activator.php`
**Purpose:** Plugin activation handler
**Namespace:** `Quadica\DropShippedRail`
**Dependencies:** Role_Manager, Settings_Manager, Action_Scheduler_Manager

**Responsibilities:**
- Check WordPress/WooCommerce versions
- **DO NOT create database tables** (manual SQL only per Quadica standards)
- Create custom user role via Role_Manager
- Set default settings via Settings_Manager
- Schedule recurring Action Scheduler tasks
- Display activation notice with database setup instructions

**Key Methods:**
- `activate()` - Main activation logic
- `check_requirements()` - Verify WP/WC versions
- `setup_roles()` - Create custom role
- `setup_defaults()` - Initialize default settings
- `schedule_tasks()` - Schedule Action Scheduler jobs

**Depends On:** Role_Manager, Settings_Manager, Action_Scheduler_Manager
**Used By:** `drop-shipped-rail.php` (activation hook)

---

#### `includes/Deactivator.php`
**Purpose:** Plugin deactivation handler
**Namespace:** `Quadica\DropShippedRail`
**Dependencies:** Action_Scheduler_Manager

**Responsibilities:**
- Unschedule Action Scheduler tasks
- **DO NOT delete database tables** (preserve data)
- **DO NOT delete settings** (preserve configuration)
- Display deactivation notice

**Key Methods:**
- `deactivate()` - Main deactivation logic
- `unschedule_tasks()` - Clear Action Scheduler queue

**Depends On:** Action_Scheduler_Manager
**Used By:** `drop-shipped-rail.php` (deactivation hook)

---

#### `includes/Core/Hook_Manager.php`
**Purpose:** Centralized hook registration
**Namespace:** `Quadica\DropShippedRail\Core`
**Dependencies:** All services that need hooks

**Responsibilities:**
- Register all WordPress action hooks
- Register all WordPress filter hooks
- Register public acknowledgement endpoint (/me-ack/)
- Register ME session timeout filter (auth_cookie_expiration)
- Define hook priorities
- Document hook dependencies
- Clean, centralized hook management

**Key Methods:**
- `init()` - Register all hooks
- `register_woocommerce_hooks()` - WC-specific hooks
- `register_admin_hooks()` - Admin-specific hooks
- `register_dashboard_hooks()` - Dashboard-specific hooks
- `register_auth_hooks()` - ME session timeout via auth_cookie_expiration filter
- `register_frontend_hooks()` - Public acknowledgement endpoint

**Depends On:** WooCommerce_Hook_Handler, Dashboard_Controller, Acknowledgement_Endpoint, Admin_Menu, Dashboard_Manager, Settings_Manager
**Used By:** Plugin (main class)

---

#### `includes/Core/Role_Manager.php`
**Purpose:** Custom WordPress role management
**Namespace:** `Quadica\DropShippedRail\Core`
**Dependencies:** None (uses WP Roles API)

**Responsibilities:**
- Create `me_drop_shipper` role with custom capabilities
- Add custom capabilities to admin roles
- Remove role on uninstall (optional)

**Custom Capabilities:**
- `view_me_dashboard`
- `edit_me_tracking`
- `acknowledge_me_orders`
- `manage_drop_shipped_rail` (admin only)

**Key Methods:**
- `create_me_role()` - Create ME Drop Shipper role
- `add_admin_capabilities()` - Add capabilities to admin roles
- `remove_role()` - Remove custom role (optional)

**Depends On:** WordPress Roles & Capabilities API
**Used By:** Activator, Deactivator

---

#### `includes/Core/Settings_Manager.php`
**Purpose:** Plugin settings management
**Namespace:** `Quadica\DropShippedRail\Core`
**Dependencies:** None (uses WP Options API)

**Responsibilities:**
- Store/retrieve plugin settings
- Provide default settings
- Settings validation
- Settings sanitization

**Settings Stored:**
```php
[
    'me_email' => 'me@example.com',
    'bcc_email' => 'admin@fasttracks.com',
    'daily_summary_time' => '08:00',
    'timezone' => 'America/Chicago',
    'rail_identification_method' => 'sku_pattern',
    'sku_pattern' => '17-',
    'category_id' => 0,
    'meta_field_name' => '',
    'meta_field_value' => '',
    'acknowledgement_expiration_days' => 90,
    'log_retention_days' => 90,
    'cache_duration_minutes' => 5,
    'debug_mode' => false,
]
```

**Key Methods:**
- `get( $key, $default )` - Get setting value
- `set( $key, $value )` - Set setting value
- `get_all()` - Get all settings
- `get_defaults()` - Get default settings
- `sanitize( $settings )` - Sanitize settings array

**Depends On:** WordPress Options API
**Used By:** All components that need settings

---

#### `includes/Core/Logger.php`
**Purpose:** Plugin logging system
**Namespace:** `Quadica\DropShippedRail\Core`
**Dependencies:** Log_Repository

**Responsibilities:**
- Log messages with levels (debug, info, warning, error)
- Structured context logging (JSON)
- Admin notifications for errors
- Debug mode support

**Log Levels:**
- `debug` - Verbose (only if debug mode enabled)
- `info` - General informational
- `warning` - Non-critical issues
- `error` - Critical errors

**Key Methods:**
- `debug( $message, $context )` - Log debug message
- `info( $message, $context )` - Log info message
- `warning( $message, $context )` - Log warning message
- `error( $message, $context )` - Log error message
- `log( $level, $message, $context )` - Generic log method

**Depends On:** Log_Repository, Settings_Manager
**Used By:** All components

---

#### `includes/Repositories/Abstract_Repository.php`
**Purpose:** Base repository class with common functionality
**Namespace:** `Quadica\DropShippedRail\Repositories`
**Dependencies:** None (uses $wpdb)

**Responsibilities:**
- Provide common CRUD methods
- Handle database errors
- Transaction support
- Query helpers

**Key Methods:**
- `find_by_id( $id )` - Find single record by ID
- `find_all()` - Get all records
- `save( $model )` - Insert or update
- `delete( $id )` - Delete record
- `begin_transaction()` - Start transaction
- `commit()` - Commit transaction
- `rollback()` - Rollback transaction

**Depends On:** WordPress $wpdb
**Extended By:** All repository classes

---

#### `includes/Repositories/Order_Repository.php`
**Purpose:** Data access for `quad_dsr_orders` table
**Namespace:** `Quadica\DropShippedRail\Repositories`
**Dependencies:** Abstract_Repository, Order_Model

**Responsibilities:**
- CRUD operations for orders
- Custom queries (by status, date range, search)
- Order counting and statistics

**Key Methods:**
- `find_by_order_id( $wc_order_id )` - Find by WooCommerce order ID
- `find_by_status( $status )` - Get orders by status
- `find_active_orders()` - Get non-shipped, non-cancelled orders
- `find_by_date_range( $start, $end )` - Date range filter
- `search( $query )` - Search by order ID, customer name, tracking
- `count_by_status( $status )` - Count orders by status
- `get_orders_for_dashboard( $filters, $page, $per_page )` - Paginated dashboard query

**Depends On:** Abstract_Repository, Order_Model, $wpdb
**Used By:** Order_Processor, Dashboard_Manager, Status_Manager

---

#### `includes/Models/Order_Model.php`
**Purpose:** Represents a drop shipment order entity
**Namespace:** `Quadica\DropShippedRail\Models`
**Dependencies:** None (plain PHP object)

**Properties:**
```php
private int $id;
private int $order_id;              // WC order ID
private string $customer_name;
private array $shipping_address;    // JSON: street, city, state, zip
private array $rail_items;          // JSON: [{sku, name, quantity}]
private ?string $tracking_number;
private ?DateTime $tracking_date;
private string $status;             // new, acknowledged, shipped, on_hold, cancelled
private ?string $special_instructions;
private DateTime $posted_date;
private bool $hold_status;
private ?string $previous_status;   // For hold/cancel restoration
private DateTime $created_at;
private DateTime $updated_at;
```

**Key Methods:**
- Getters for all properties
- Setters for mutable properties
- `from_array( $data )` - Static factory from array
- `to_array()` - Convert to array for database
- `add_rail_item( $sku, $name, $qty )` - Add rail item
- `remove_rail_item( $sku )` - Remove rail item
- `update_quantity( $sku, $new_qty )` - Update item quantity

**Depends On:** None
**Used By:** Order_Repository, all services that work with orders

---

#### `includes/Services/Order_Processor.php`
**Purpose:** Order capture and processing from WooCommerce
**Namespace:** `Quadica\DropShippedRail\Services`
**Dependencies:** Order_Repository, Rail_Identifier, Logger, Email_Sender, AutomateWoo_Integration, Order_Meta_Manager

**Responsibilities:**
- Process completed WooCommerce orders
- Validate eligibility (US address, contains rail)
- Extract order data
- Create dashboard entry
- Fire AutomateWoo hooks
- Queue email notifications
- Handle duplicate prevention

**Key Methods:**
- `process_completed_order( $order_id )` - Main processing method
- `is_eligible( $order )` - Check if US + contains rail
- `extract_order_data( $order )` - Extract relevant data
- `create_dashboard_entry( $data )` - Save to database
- `is_duplicate( $order_id )` - Check for existing entry
- `notify_automate_woo( $order_id, $rail_items )` - Fire hook
- `queue_new_order_email( $order_id )` - Queue email

**Depends On:** Order_Repository, Rail_Identifier (strategy), Logger, Email_Sender, AutomateWoo_Integration, Order_Meta_Manager
**Used By:** WooCommerce_Hook_Handler

---

#### `includes/Services/Stock_Manager.php`
**Purpose:** Inventory adjustment logic
**Namespace:** `Quadica\DropShippedRail\Services`
**Dependencies:** Stock_Log_Repository, Rail_Identifier, Logger, Action_Scheduler_Manager

**Responsibilities:**
- Reverse WooCommerce stock reductions for drop shipped rail
- Handle manual order edits
- Log all stock adjustments
- Queue adjustments via Action Scheduler
- Retry failed adjustments

**Key Methods:**
- `reverse_stock_reduction( $order_id )` - Reverse stock for order
- `adjust_stock_for_product( $product_id, $quantity, $direction, $reason )` - Single adjustment
- `handle_manual_order_edit( $order_id )` - Process admin edits
- `log_adjustment( $data )` - Log to stock_log table
- `process_failed_adjustment( $adjustment_id )` - Retry logic

**Depends On:** Stock_Log_Repository, Rail_Identifier, Logger, Action_Scheduler_Manager
**Used By:** WooCommerce_Hook_Handler, Admin_Action_Handler

---

#### `includes/Services/Email_Sender.php`
**Purpose:** Email notification system
**Namespace:** `Quadica\DropShippedRail\Services`
**Dependencies:** Email_Factory, Email_Log_Repository, Settings_Manager, Logger, Action_Scheduler_Manager

**Responsibilities:**
- Queue email notifications
- Send via WordPress `wp_mail()`
- Log all email attempts
- Retry failed emails
- Generate acknowledgement tokens and links

**Key Methods:**
- `queue_email( $type, $order_id, $data )` - Queue email for sending
- `send_email( $email_object )` - Send via wp_mail()
- `send_daily_summary()` - Generate and send summary
- `generate_acknowledgement_link( $order_id, $type )` - Create secure link
- `log_email( $data )` - Log to email_log table
- `retry_failed_email( $email_log_id )` - Retry logic

**Depends On:** Email_Factory, Email_Log_Repository, Settings_Manager, Logger, Action_Scheduler_Manager
**Used By:** Order_Processor, Admin_Action_Handler, Acknowledgement_Handler

---

#### `includes/Services/Acknowledgement_Handler.php`
**Purpose:** Acknowledgement processing (email links, dashboard checkboxes)
**Namespace:** `Quadica\DropShippedRail\Services`
**Dependencies:** Acknowledgement_Repository, Token_Generator, Status_Manager, Logger

**Responsibilities:**
- Generate secure acknowledgement tokens
- Process email acknowledgement link clicks
- Process dashboard acknowledgement checkboxes
- Validate tokens (expiration, rate limiting)
- Update order statuses
- Record acknowledgement history

**Key Methods:**
- `generate_acknowledgement_link( $order_id, $type )` - Create single order acknowledgement link
- `generate_batch_acknowledgement_link( $order_ids, $type )` - Create batch acknowledgement link for daily summary
- `process_email_acknowledgement( $token )` - Handle email link clicks (token-only, no order_id)
- `process_dashboard_acknowledgement( $order_id, $user_id )` - Handle checkbox
- `validate_token( $token )` - Check validity, expiration, rate limit (token-only validation)
- `record_acknowledgement( $order_id, $type, $method, $user_id, $ip )` - Save to DB
- `check_rate_limit( $token )` - Prevent abuse (max 10/hour)

**Depends On:** Acknowledgement_Repository, Token_Generator, Status_Manager, Logger
**Used By:** Dashboard_Controller, Email link handler (separate endpoint)

---

#### `includes/Services/Status_Manager.php`
**Purpose:** Order status transition logic and business rules
**Namespace:** `Quadica\DropShippedRail\Services`
**Dependencies:** Order_Repository, Logger

**Responsibilities:**
- Manage status transitions
- Enforce business rules (e.g., New → Acknowledged → Shipped)
- Track previous status for hold/cancel restoration
- Validate manual status changes
- Log all status changes

**Status Flow:**
- New → Acknowledged (acknowledgement)
- New/Acknowledged → Shipped (tracking added)
- Any → On Hold (admin)
- Any → Cancelled (admin or WC order cancelled)
- On Hold → Previous Status (unhold)
- Cancelled → Previous Status (un-cancel)

**Key Methods:**
- `transition_to( $order, $new_status, $reason )` - Change status
- `can_transition( $order, $new_status )` - Validate transition
- `acknowledge_order( $order )` - Transition to Acknowledged
- `ship_order( $order )` - Transition to Shipped
- `hold_order( $order )` - Transition to On Hold (save previous)
- `unhold_order( $order )` - Restore previous status
- `cancel_order( $order )` - Transition to Cancelled (save previous)
- `uncancel_order( $order )` - Restore previous status

**Depends On:** Order_Repository, Logger
**Used By:** Acknowledgement_Handler, Admin_Action_Handler, Dashboard_Controller

---

#### `includes/Services/Admin_Action_Handler.php`
**Purpose:** Process admin edits and actions
**Namespace:** `Quadica\DropShippedRail\Services`
**Dependencies:** Order_Repository, Acknowledgement_Repository, Status_Manager, Email_Sender, Logger

**Responsibilities:**
- Process admin edits (address, quantities, special instructions)
- **IMPORTANT:** Persists changes in plugin tables ONLY; WooCommerce order data remains untouched
- Handle hold/unhold operations
- Handle cancel/un-cancel operations
- Trigger email notifications
- Record changes in acknowledgement history
- Validate admin permissions

**Architectural Note:**
Dashboard edits are intentionally isolated from WooCommerce. Changes made via the dashboard affect only the plugin's `quad_dsr_orders` table and do NOT sync back to WooCommerce orders. This design prevents conflicts and maintains a clear separation between the plugin's workflow and WooCommerce's core order management.

**Key Methods:**
- `update_shipping_address( $order_id, $address, $user_id )` - Edit address
- `update_quantities( $order_id, $items, $user_id )` - Edit quantities
- `update_special_instructions( $order_id, $instructions, $user_id )` - Edit instructions
- `hold_order( $order_id, $user_id, $reason )` - Place on hold
- `unhold_order( $order_id, $user_id )` - Remove hold
- `cancel_order( $order_id, $user_id, $reason )` - Cancel
- `uncancel_order( $order_id, $user_id )` - Un-cancel
- `manually_change_status( $order_id, $new_status, $user_id )` - Manual override

**Depends On:** Order_Repository, Acknowledgement_Repository, Status_Manager, Email_Sender, Logger
**Used By:** Dashboard_Controller

---

#### `includes/Dashboard/Dashboard_Manager.php`
**Purpose:** Dashboard coordinator and request router
**Namespace:** `Quadica\DropShippedRail\Dashboard`
**Dependencies:** Table_Data_Provider, Filter_Handler, Search_Handler, Bulk_Action_Handler, Settings_Manager

**Responsibilities:**
- Coordinate dashboard functionality
- Redirect ME users on login
- Handle dashboard page requests
- Cache dashboard data (5-minute transient)
- Invalidate cache on data changes

**Key Methods:**
- `redirect_me_user_on_login( $redirect_to, $request, $user )` - Login redirect
- `render_dashboard()` - Main dashboard rendering
- `get_dashboard_data( $filters )` - Get cached/fresh data
- `invalidate_cache()` - Clear dashboard cache
- `is_me_user( $user )` - Check if user has me_drop_shipper role

**Depends On:** Table_Data_Provider, Filter_Handler, Search_Handler, Bulk_Action_Handler, Settings_Manager
**Used By:** Dashboard_Controller, Hook_Manager

---

#### `includes/Dashboard/Dashboard_Controller.php`
**Purpose:** Dashboard HTTP request handler
**Namespace:** `Quadica\DropShippedRail\Dashboard`
**Dependencies:** Dashboard_Manager, Admin_Action_Handler, Acknowledgement_Handler, Dashboard_View

**Responsibilities:**
- Handle GET requests (display dashboard)
- Handle POST requests (form submissions)
- Process tracking number saves
- Process acknowledgement checkboxes
- Process admin edits
- Nonce verification
- Capability checks
- Redirect with success/error messages

**Actions Handled:**
- `save_tracking` - ME enters tracking number
- `acknowledge_order` - ME checks acknowledgement checkbox
- `edit_address` - Admin edits shipping address
- `edit_quantities` - Admin edits quantities
- `edit_instructions` - Admin edits special instructions
- `hold_order` - Admin holds order
- `cancel_order` - Admin cancels order

**Key Methods:**
- `handle_request()` - Main request router
- `handle_get_request()` - Display dashboard
- `handle_post_request()` - Process form submissions
- `process_save_tracking()` - Tracking number save
- `process_acknowledge()` - Acknowledgement checkbox
- `process_admin_edit()` - Admin edit actions
- `verify_nonce( $action )` - Security check
- `check_capability( $capability )` - Permission check

**Depends On:** Dashboard_Manager, Admin_Action_Handler, Acknowledgement_Handler, Dashboard_View
**Used By:** Hook_Manager (registered as page handler)

---

#### `includes/Dashboard/Acknowledgement_Endpoint.php`
**Purpose:** Public acknowledgement endpoint for email links
**Namespace:** `Quadica\DropShippedRail\Dashboard`
**Dependencies:** Acknowledgement_Handler, Template_Helper, Logger

**Responsibilities:**
- Register custom WordPress endpoint `/me-ack/`
- Handle acknowledgement GET requests (public, no login required)
- Parse token from query string
- Process acknowledgement via Acknowledgement_Handler
- Display confirmation/error pages
- Rate limiting via handler delegation

**Key Methods:**
- `register_endpoint()` - Register custom rewrite endpoint with WordPress
- `handle_acknowledgement_request()` - Process GET requests to /me-ack/?token=...
- `display_confirmation()` - Show success message
- `display_error( $error_type )` - Show error message (expired, invalid, rate limit)

**Workflow:**
1. ME clicks acknowledgement link in email
2. WordPress routes /me-ack/?token=... to this handler
3. Handler extracts token parameter (token-only, no order_id)
4. Calls Acknowledgement_Handler::process_email_acknowledgement($token)
5. Displays confirmation or error template

**Security:**
- No authentication required (public endpoint)
- Token validation via Acknowledgement_Handler
- Rate limiting prevents abuse (10 requests/hour per token)
- Token expiration enforced (90 days configurable)

**Depends On:** Acknowledgement_Handler, Template_Helper, Logger
**Used By:** Hook_Manager (registers endpoint), Email acknowledgement links

---

#### `includes/Dashboard/Table_Data_Provider.php`
**Purpose:** Provide data for dashboard table
**Namespace:** `Quadica\DropShippedRail\Dashboard`
**Dependencies:** Order_Repository, Acknowledgement_Repository

**Responsibilities:**
- Fetch orders for dashboard table
- Apply filters (status, date range, acknowledged)
- Apply search
- Apply sorting
- Apply pagination
- Calculate summary statistics

**Key Methods:**
- `get_orders( $filters, $page, $per_page )` - Get paginated orders
- `get_order_count( $filters )` - Count for pagination
- `get_summary_stats()` - Get header stats (new, pending, shipped)
- `apply_filters( $query, $filters )` - Apply filter conditions
- `apply_search( $query, $search_term )` - Apply search
- `apply_sorting( $query, $sort_by, $sort_order )` - Apply sort

**Depends On:** Order_Repository, Acknowledgement_Repository
**Used By:** Dashboard_Manager

---

#### `includes/Email/Email_Factory.php`
**Purpose:** Create email objects based on type
**Namespace:** `Quadica\DropShippedRail\Email`
**Dependencies:** All email classes

**Pattern:** Factory

**Responsibilities:**
- Create appropriate email object based on type
- Centralize email object instantiation

**Key Methods:**
- `create( $type, $data )` - Create email object
- `get_available_types()` - List available email types

**Email Types:**
- `daily_summary` → Daily_Summary_Email
- `address_change` → Address_Change_Email
- `quantity_change` → Quantity_Change_Email
- `special_instructions` → Special_Instructions_Email
- `hold_status` → Hold_Status_Email
- `cancel_status` → Cancel_Status_Email

**Depends On:** All email type classes
**Used By:** Email_Sender

---

#### `includes/Email/Abstract_Email.php`
**Purpose:** Base class for all email types
**Namespace:** `Quadica\DropShippedRail\Email`
**Dependencies:** Settings_Manager, Template_Helper

**Pattern:** Template Method

**Responsibilities:**
- Define email structure
- Provide template methods for subclasses
- Common email functionality

**Key Methods:**
- `get_subject()` - Abstract (must override)
- `get_body()` - Abstract (must override)
- `get_recipients()` - Get from settings
- `get_headers()` - Generate email headers
- `add_acknowledgement_link()` - Include ack link
- `render_template( $template, $data )` - Render email template

**Depends On:** Settings_Manager, Template_Helper
**Extended By:** All email type classes

---

#### `includes/Utilities/Rail_Identifier/Rail_Identifier_Interface.php`
**Purpose:** Interface for rail product identification strategies
**Namespace:** `Quadica\DropShippedRail\Utilities\Rail_Identifier`
**Dependencies:** None

**Pattern:** Strategy

**Methods:**
- `is_rail_product( $product )` - Return true if product is rail

**Implemented By:**
- SKU_Pattern_Identifier
- Category_Identifier
- Meta_Field_Identifier

---

#### `includes/Utilities/Rail_Identifier/SKU_Pattern_Identifier.php`
**Purpose:** Identify rail by SKU pattern (default: starts with "17-")
**Namespace:** `Quadica\DropShippedRail\Utilities\Rail_Identifier`
**Dependencies:** Rail_Identifier_Interface, Settings_Manager

**Responsibilities:**
- Check if product SKU matches pattern
- Pattern configurable via settings

**Key Methods:**
- `is_rail_product( $product )` - Check SKU pattern
- `get_pattern()` - Get pattern from settings (default: "17-")

**Depends On:** Rail_Identifier_Interface, Settings_Manager
**Used By:** Order_Processor, Stock_Manager

---

#### `includes/Utilities/Token_Generator.php`
**Purpose:** Generate secure cryptographic tokens
**Namespace:** `Quadica\DropShippedRail\Utilities`
**Dependencies:** None

**Responsibilities:**
- Generate 32-character secure tokens
- Validate token format

**Key Methods:**
- `generate()` - Generate new token (32 chars, hex)
- `is_valid_format( $token )` - Validate token format

**Implementation:**
```php
public function generate(): string {
    return bin2hex( random_bytes( 16 ) ); // 32-char hex string
}
```

**Depends On:** PHP random_bytes()
**Used By:** Acknowledgement_Handler

---

#### `includes/Utilities/Date_Time_Helper.php`
**Purpose:** Timezone and date formatting utilities
**Namespace:** `Quadica\DropShippedRail\Utilities`
**Dependencies:** Settings_Manager

**Responsibilities:**
- Convert dates to configured timezone
- Format dates for display
- Parse date inputs

**Key Methods:**
- `to_site_timezone( $datetime )` - Convert to site timezone
- `to_utc( $datetime )` - Convert to UTC
- `format_for_display( $datetime, $format )` - Format for UI
- `format_for_database( $datetime )` - Format for DB (MySQL format)
- `get_current_site_time()` - Current time in site timezone

**Depends On:** Settings_Manager
**Used By:** All components that work with dates

---

#### `includes/Utilities/CSV_Generator.php`
**Purpose:** Generate CSV exports
**Namespace:** `Quadica\DropShippedRail\Utilities`
**Dependencies:** None

**Responsibilities:**
- Generate CSV from order data
- Proper CSV escaping
- UTF-8 BOM for Excel compatibility
- HTTP headers for download

**CSV Format:**
```csv
Order ID,Customer Name,Street,City,State,ZIP,SKU,Product Name,Qty,Special Instructions
12345,John Smith,123 Main St,Austin,TX,78701,17-001,ME Rail 3ft,2,Handle with care
```

**Key Methods:**
- `generate( $orders )` - Generate CSV content
- `send_download( $csv, $filename )` - Trigger download
- `escape_value( $value )` - Proper CSV escaping

**Depends On:** None
**Used By:** Bulk_Action_Handler

---

#### `includes/Views/Dashboard_View.php`
**Purpose:** Prepare dashboard data for template rendering
**Namespace:** `Quadica\DropShippedRail\Views`
**Dependencies:** Template_Helper, Date_Time_Helper

**Responsibilities:**
- Prepare dashboard data for template
- Format dates for display
- Add UI-specific flags (can_edit, is_admin)
- Calculate pagination data

**Key Methods:**
- `prepare_data( $orders, $stats, $filters )` - Prepare all data
- `format_order( $order, $is_admin )` - Format single order
- `format_date( $datetime )` - Format for display
- `get_pagination_data( $total, $page, $per_page )` - Pagination vars

**Depends On:** Template_Helper, Date_Time_Helper
**Used By:** Dashboard_Controller

---

## Assets Directory

```
assets/
├── css/
│   ├── dashboard.css              # Dashboard styles
│   ├── admin.css                  # Admin page styles
│   ├── print.css                  # Print-specific styles
│   └── responsive.css             # Mobile/responsive styles
│
├── js/
│   ├── dashboard.js               # Dashboard interactions (minimal, no AJAX)
│   ├── admin.js                   # Admin page interactions
│   └── print.js                   # Print functionality
│
└── images/
    ├── fasttracks-logo.png        # FT logo for print pages
    └── icons/                     # UI icons
        ├── print.svg
        ├── export.svg
        └── ...
```

### CSS Files

#### `assets/css/dashboard.css`
**Purpose:** Dashboard table and layout styles
**Loaded On:** Dashboard page only
**Responsive:** Yes (mobile-first)

**Styles:**
- Dashboard header
- Summary statistics
- Filters and search bar
- Orders table (responsive)
- Status badges (color-coded)
- Action buttons
- Expandable acknowledgement history
- Mobile-optimized layouts

**Breakpoints:**
- 320px: Mobile (stacked layout)
- 768px: Tablet (optimized table)
- 1024px: Desktop (full table)
- 1440px: Large desktop (maximum density)

---

#### `assets/css/print.css`
**Purpose:** Print-friendly styles
**Loaded On:** Print view and `@media print`

**Styles:**
- Remove dashboard chrome
- Page breaks between orders
- Print-optimized fonts and sizes
- Logo placement
- Clean order details layout

---

### JavaScript Files

#### `assets/js/dashboard.js`
**Purpose:** Dashboard interactions (NO AJAX per Quadica standards)
**Loaded On:** Dashboard page only
**Dependencies:** None (vanilla JS)

**Functionality:**
- Form validation
- Confirm dialogs for destructive actions (cancel, hold)
- Bulk selection checkboxes
- "Expand All" acknowledgement histories
- Print preview
- NO AJAX requests (all form submissions use POST)

**Example:**
```javascript
// Confirm cancel action
document.querySelector('.cancel-order-btn').addEventListener('click', function(e) {
    if (!confirm('Are you sure you want to cancel this order?')) {
        e.preventDefault();
    }
});
```

---

## Templates Directory

```
templates/
├── dashboard/
│   ├── dashboard.php              # Main dashboard template
│   ├── header.php                 # Dashboard header with stats
│   ├── filters.php                # Filters and search bar
│   ├── table.php                  # Orders table
│   ├── table-row.php              # Single table row
│   ├── pagination.php             # Pagination controls
│   └── empty-state.php            # No orders message
│
├── admin/
│   ├── settings-page.php          # Main settings page
│   ├── settings-tabs.php          # Settings tab navigation
│   ├── settings-general.php       # General settings tab
│   ├── settings-email.php         # Email settings tab
│   ├── settings-stock.php         # Stock management tab
│   ├── log-viewer.php             # Log viewer page
│   └── notices.php                # Admin notices template
│
├── email/
│   ├── email-wrapper.php          # Email HTML wrapper
│   ├── daily-summary.php          # Daily summary email
│   ├── address-change.php         # Address change notification
│   ├── quantity-change.php        # Quantity change notification
│   ├── special-instructions.php   # Special instructions notification
│   ├── hold-status.php            # Hold status notification
│   └── cancel-status.php          # Cancel status notification
│
├── acknowledgement/
│   ├── confirmation.php           # Acknowledgement success page
│   └── error.php                  # Acknowledgement error page
│
└── print/
    ├── print-order.php            # Single order print view
    └── print-multiple.php         # Bulk print view
```

### Template Files

**All templates:**
- Use WordPress template conventions
- Receive data via `$data` variable
- All output escaped via `esc_html()`, `esc_attr()`, etc.
- No business logic (display only)
- Rendered via Template_Helper

---

## Database Scripts

**IMPORTANT:** Per Quadica standards, all database schema SQL scripts are stored at the repository level under `docs/database/`, NOT within the plugin directory.

**Location:** `docs/database/` (repo root, not in plugin)

**Why:** Prevents confusion about activation hooks running scripts. All database changes are deployed manually via SQL execution, never via plugin activation.

**See Documentation Directory section below for the actual SQL script structure.**

---

## Tests Directory

```
tests/
├── bootstrap.php                  # PHPUnit bootstrap file
├── unit/                          # Unit tests
│   ├── Models/
│   │   ├── Order_Model_Test.php
│   │   └── ...
│   ├── Utilities/
│   │   ├── Token_Generator_Test.php
│   │   └── ...
│   └── Services/
│       └── ...
│
└── integration/                   # Integration tests (minimal)
    └── Order_Processing_Test.php
```

**Testing Approach:**
- Right-sized for internal plugins
- Unit tests for non-trivial business logic
- Minimal integration tests
- Primary testing: Manual acceptance testing

---

## Documentation Directory

```
docs/
├── PLUGIN-ARCHITECTURE.md         # This file
├── FILE-STRUCTURE.md              # File structure (this document)
├── DATA-FLOW.md                   # Data flow diagrams
│
├── class-diagrams/                # Class architecture (split by category)
│   ├── README.md                  # Index of all class categories
│   ├── 00-overview.md             # Architecture overview & patterns
│   ├── 01-core-classes.md         # Core plugin infrastructure
│   ├── 02-workflow-classes.md     # Service & integration classes
│   ├── 03-dashboard-classes.md    # Dashboard interface
│   ├── 04-admin-classes.md        # Admin pages
│   ├── 05-email-classes.md        # Email system
│   ├── 06-database-classes.md     # Repositories & models
│   └── 07-utility-classes.md      # Utilities & views
│
├── archive/
│   └── CLASS-DIAGRAM.md           # Original monolithic class diagram (archived)
│
├── database/
│   ├── install/
│   │   ├── 01-create-tables.sql
│   │   └── 02-add-indexes.sql
│   ├── rollback/
│   │   ├── rollback-01.sql
│   │   └── rollback-02.sql
│   └── DEPLOYMENT.md              # Manual deployment instructions
│
├── screenshots/
│   └── dev/                       # Development screenshots
│
└── project-history/
    └── session-*.md               # Development session logs
```

---

## File Dependency Graph

### Core Initialization Flow

```
drop-shipped-rail.php (main plugin file)
    ↓
Plugin.php (singleton)
    ↓
├── Hook_Manager.php (registers all hooks)
│   ↓
│   ├── WooCommerce_Hook_Handler.php
│   ├── Dashboard_Controller.php
│   └── Admin_Menu.php
│
├── Role_Manager.php (creates custom role)
├── Settings_Manager.php (loads settings)
└── Logger.php (logging system)
```

### Order Processing Flow

```
WooCommerce order completed
    ↓
WooCommerce_Hook_Handler.php
    ↓
Order_Processor.php
    ↓
├── Order_Repository.php → Order_Model.php
├── Rail_Identifier (Strategy) → SKU_Pattern_Identifier.php
├── Email_Sender.php → Email_Factory.php → Daily_Summary_Email.php
├── AutomateWoo_Integration.php (fire hooks)
├── Order_Meta_Manager.php (store WC meta)
└── Logger.php
```

### Dashboard Request Flow

```
User visits dashboard
    ↓
Dashboard_Controller.php
    ↓
Dashboard_Manager.php
    ↓
├── Table_Data_Provider.php → Order_Repository.php
├── Filter_Handler.php
├── Search_Handler.php
└── Dashboard_View.php → Template_Helper.php → templates/dashboard/
```

### Admin Edit Flow

```
Admin edits order
    ↓
Dashboard_Controller.php (form POST)
    ↓
Admin_Action_Handler.php
    ↓
├── Order_Repository.php (save changes)
├── Acknowledgement_Repository.php (log change)
├── Status_Manager.php (update status if needed)
├── Email_Sender.php (notify ME)
└── Logger.php
```

---

## Autoloading Strategy

### Composer PSR-4 Autoloading

**Configuration in `composer.json`:**
```json
{
    "autoload": {
        "psr-4": {
            "Quadica\\DropShippedRail\\": "includes/"
        }
    }
}
```

### Namespace to File Mapping

**Pattern:** `Namespace\Class_Name` → `includes/Path/Class_Name.php`

**Examples:**
```
Quadica\DropShippedRail\Plugin
    → includes/Plugin.php

Quadica\DropShippedRail\Core\Logger
    → includes/Core/Logger.php

Quadica\DropShippedRail\Repositories\Order_Repository
    → includes/Repositories/Order_Repository.php

Quadica\DropShippedRail\Services\Order_Processor
    → includes/Services/Order_Processor.php

Quadica\DropShippedRail\Dashboard\Dashboard_Controller
    → includes/Dashboard/Dashboard_Controller.php
```

### Class Naming Convention

- **WordPress convention:** Underscores in class names (`Order_Repository`)
- **PSR-4 convention:** Class name matches filename
- **Namespace:** `Quadica\DropShippedRail\{Subdirectory}`

---

## File Count Summary

**Total Files:** ~80 files

**Breakdown:**
- **Root:** 6 files (main, composer, package, README, etc.)
- **Includes/Core:** 4 files
- **Includes/Repositories:** 6 files
- **Includes/Models:** 5 files
- **Includes/Services:** 6 files
- **Includes/Integration:** 4 files
- **Includes/Dashboard:** 7 files
- **Includes/Admin:** 4 files
- **Includes/Email:** 9 files
- **Includes/Utilities:** 7 files
- **Includes/Views:** 4 files
- **Assets:** 8 files (CSS, JS, images)
- **Templates:** 22 files
- **Database:** 5 files
- **Tests:** 5+ files
- **Documentation:** 5+ files

---

## Conclusion

This file structure provides:

- **Clear organization** by responsibility (repositories, services, views, etc.)
- **PSR-4 autoloading** for clean dependency management
- **WordPress conventions** (file naming, directory structure)
- **Quadica standards compliance** (manual SQL, no AJAX default, security practices)
- **Maintainability** (small, focused files with single responsibilities)
- **Testability** (dependency injection, separation of concerns)
- **Scalability** (modular architecture allows easy extension)

---

**Next Steps:**
1. Create class diagram (CLASS-DIAGRAM.md) with method signatures
2. Document data flows (DATA-FLOW.md) for key workflows
3. Create phased development plan (DEVELOPMENT-PLAN.md)
4. Begin implementation Phase 1: Database setup
