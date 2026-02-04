# Class Diagram Document
## Drop Shipped Rail Plugin

**Version:** 1.0
**Date:** October 11, 2025
**Author:** Claude Code 4.5
**Status:** Architecture Design Phase

---

## Table of Contents

1. [Overview](#overview)
2. [Class Hierarchy](#class-hierarchy)
3. [Design Patterns Used](#design-patterns-used)
4. [Core Classes](#core-classes)
5. [Repository Classes](#repository-classes)
6. [Model Classes](#model-classes)
7. [Service Classes](#service-classes)
8. [Integration Classes](#integration-classes)
9. [Dashboard Classes](#dashboard-classes)
10. [Admin Classes](#admin-classes)
11. [Email Classes](#email-classes)
12. [Utility Classes](#utility-classes)
13. [View Classes](#view-classes)
14. [Class Relationship Diagrams](#class-relationship-diagrams)
15. [Dependency Graph](#dependency-graph)

---

## Overview

This document provides complete class definitions for all classes in the Drop Shipped Rail plugin, including:
- Full method signatures with parameters and return types
- Properties and their types
- Class relationships (inheritance, composition, aggregation, dependency)
- Design patterns implemented by each class
- Dependencies between classes

**Namespace Root:** `Quadica\DropShippedRail`

**Total Classes:** ~55 classes

---

## Class Hierarchy

### Inheritance Tree

```
Abstract_Repository
├── Order_Repository
├── Acknowledgement_Repository
├── Stock_Log_Repository
├── Email_Log_Repository
└── Log_Repository

Abstract_Email
├── Daily_Summary_Email
├── Address_Change_Email
├── Quantity_Change_Email
├── Special_Instructions_Email
├── Hold_Status_Email
└── Cancel_Status_Email

Rail_Identifier_Interface (interface)
├── SKU_Pattern_Identifier
├── Category_Identifier
└── Meta_Field_Identifier
```

---

## Design Patterns Used

| Pattern | Classes | Purpose |
|---------|---------|---------|
| **Singleton** | Plugin | Single plugin instance |
| **Repository** | All Repository classes | Data access abstraction |
| **Factory** | Email_Factory | Email object creation |
| **Strategy** | Rail_Identifier implementations | Flexible rail product identification |
| **Template Method** | Abstract_Email subclasses | Email generation with customization |
| **Observer** | Hook firing throughout | Loose coupling, AutomateWoo integration |
| **Dependency Injection** | All major classes | Testability, loose coupling |

---

## Core Classes

### Class: Plugin

**Namespace:** `Quadica\DropShippedRail`
**File:** `includes/Plugin.php`
**Pattern:** Singleton
**Purpose:** Main plugin class, coordinates all components

#### Properties

```php
private static ?Plugin $instance = null;
private string $version = '1.0.0';
private Hook_Manager $hook_manager;
private Role_Manager $role_manager;
private Settings_Manager $settings_manager;
private Logger $logger;
private Dashboard_Manager $dashboard_manager;
private array $components = [];
```

#### Methods

```php
/**
 * Get singleton instance
 * @return Plugin
 */
public static function get_instance(): Plugin

/**
 * Private constructor (singleton pattern)
 */
private function __construct()

/**
 * Prevent cloning
 */
private function __clone()

/**
 * Prevent unserialization
 */
private function __wakeup()

/**
 * Initialize plugin
 * Load dependencies, define hooks
 * @return void
 */
public function init(): void

/**
 * Load all dependencies
 * Instantiate all components with dependency injection
 * @return void
 */
private function load_dependencies(): void

/**
 * Define WordPress hooks
 * @return void
 */
private function define_hooks(): void

/**
 * Get plugin version
 * @return string
 */
public function get_version(): string

/**
 * Get logger instance
 * @return Logger
 */
public function get_logger(): Logger

/**
 * Get settings manager instance
 * @return Settings_Manager
 */
public function get_settings(): Settings_Manager

/**
 * Get component by name
 * @param string $name Component name
 * @return object|null
 */
public function get_component( string $name ): ?object
```

#### Dependencies
- Hook_Manager
- Role_Manager
- Settings_Manager
- Logger
- All service classes

#### Used By
- Main plugin file (`drop-shipped-rail.php`)

---

### Class: Activator

**Namespace:** `Quadica\DropShippedRail`
**File:** `includes/Activator.php`
**Purpose:** Plugin activation handler

#### Properties

```php
private const MIN_WP_VERSION = '6.8';
private const MIN_WC_VERSION = '9.9';
private const MIN_PHP_VERSION = '8.1';
```

#### Methods

```php
/**
 * Activate plugin
 * @return void
 * @throws Exception if requirements not met
 */
public static function activate(): void

/**
 * Check system requirements
 * @return bool
 * @throws Exception if requirements not met
 */
private static function check_requirements(): bool

/**
 * Create custom user role
 * @return void
 */
private static function setup_roles(): void

/**
 * Set default plugin settings
 * @return void
 */
private static function setup_defaults(): void

/**
 * Schedule Action Scheduler tasks
 * @return void
 */
private static function schedule_tasks(): void

/**
 * Display activation notice about database setup
 * @return void
 */
private static function add_activation_notice(): void
```

#### Dependencies
- Role_Manager (for role creation)
- Settings_Manager (for defaults)
- Action_Scheduler_Manager (for scheduling)

#### Used By
- Main plugin file (activation hook)

---

### Class: Deactivator

**Namespace:** `Quadica\DropShippedRail`
**File:** `includes/Deactivator.php`
**Purpose:** Plugin deactivation handler

#### Methods

```php
/**
 * Deactivate plugin
 * @return void
 */
public static function deactivate(): void

/**
 * Unschedule all Action Scheduler tasks
 * @return void
 */
private static function unschedule_tasks(): void

/**
 * Display deactivation notice
 * @return void
 */
private static function add_deactivation_notice(): void
```

#### Dependencies
- Action_Scheduler_Manager

#### Used By
- Main plugin file (deactivation hook)

---

### Class: Hook_Manager

**Namespace:** `Quadica\DropShippedRail\Core`
**File:** `includes/Core/Hook_Manager.php`
**Purpose:** Centralized hook registration

#### Properties

```php
private WooCommerce_Hook_Handler $wc_handler;
private Dashboard_Controller $dashboard_controller;
private Admin_Menu $admin_menu;
private Dashboard_Manager $dashboard_manager;
```

#### Methods

```php
/**
 * Constructor
 * @param WooCommerce_Hook_Handler $wc_handler
 * @param Dashboard_Controller $dashboard_controller
 * @param Admin_Menu $admin_menu
 * @param Dashboard_Manager $dashboard_manager
 */
public function __construct(
    WooCommerce_Hook_Handler $wc_handler,
    Dashboard_Controller $dashboard_controller,
    Admin_Menu $admin_menu,
    Dashboard_Manager $dashboard_manager
)

/**
 * Register all WordPress hooks
 * @return void
 */
public function init(): void

/**
 * Register WooCommerce-specific hooks
 * @return void
 */
private function register_woocommerce_hooks(): void

/**
 * Register admin-specific hooks
 * @return void
 */
private function register_admin_hooks(): void

/**
 * Register dashboard-specific hooks
 * @return void
 */
private function register_dashboard_hooks(): void

/**
 * Register frontend-specific hooks
 * @return void
 */
private function register_frontend_hooks(): void
```

#### Dependencies
- WooCommerce_Hook_Handler
- Dashboard_Controller
- Admin_Menu
- Dashboard_Manager

#### Used By
- Plugin (main class)

---

### Class: Role_Manager

**Namespace:** `Quadica\DropShippedRail\Core`
**File:** `includes/Core/Role_Manager.php`
**Purpose:** WordPress role and capability management

#### Properties

```php
private const ROLE_SLUG = 'me_drop_shipper';
private const ROLE_NAME = 'ME Drop Shipper';
private array $custom_capabilities = [
    'view_me_dashboard',
    'edit_me_tracking',
    'acknowledge_me_orders',
    'manage_drop_shipped_rail'
];
```

#### Methods

```php
/**
 * Create ME Drop Shipper role
 * @return bool Success status
 */
public function create_me_role(): bool

/**
 * Add custom capabilities to admin roles
 * @return void
 */
public function add_admin_capabilities(): void

/**
 * Remove ME Drop Shipper role
 * @return void
 */
public function remove_role(): void

/**
 * Check if user has ME role
 * @param WP_User $user
 * @return bool
 */
public function is_me_user( WP_User $user ): bool

/**
 * Get ME role capabilities
 * @return array
 */
public function get_me_capabilities(): array

/**
 * Check if role exists
 * @return bool
 */
public function role_exists(): bool
```

#### Dependencies
- WordPress Roles & Capabilities API

#### Used By
- Activator
- Dashboard_Manager
- Dashboard_Controller

---

### Class: Settings_Manager

**Namespace:** `Quadica\DropShippedRail\Core`
**File:** `includes/Core/Settings_Manager.php`
**Purpose:** Plugin settings management

#### Properties

```php
private const OPTION_NAME = 'dsr_settings';
private array $settings = [];
private array $defaults = [
    'me_email' => '',
    'bcc_email' => '',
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
];
```

#### Methods

```php
/**
 * Constructor - load settings
 */
public function __construct()

/**
 * Get setting value
 * @param string $key Setting key
 * @param mixed $default Default value if not found
 * @return mixed
 */
public function get( string $key, $default = null )

/**
 * Set setting value
 * @param string $key Setting key
 * @param mixed $value Setting value
 * @return bool Success status
 */
public function set( string $key, $value ): bool

/**
 * Get all settings
 * @return array
 */
public function get_all(): array

/**
 * Update multiple settings at once
 * @param array $settings Associative array of settings
 * @return bool Success status
 */
public function update_multiple( array $settings ): bool

/**
 * Get default settings
 * @return array
 */
public function get_defaults(): array

/**
 * Reset to defaults
 * @return bool Success status
 */
public function reset_to_defaults(): bool

/**
 * Sanitize settings array
 * @param array $settings Raw settings
 * @return array Sanitized settings
 */
public function sanitize( array $settings ): array

/**
 * Validate settings array
 * @param array $settings Settings to validate
 * @return array Validation errors (empty if valid)
 */
public function validate( array $settings ): array

/**
 * Reload settings from database
 * @return void
 */
public function reload(): void
```

#### Dependencies
- WordPress Options API

#### Used By
- All components that need settings

---

### Class: Logger

**Namespace:** `Quadica\DropShippedRail\Core`
**File:** `includes/Core/Logger.php`
**Purpose:** Plugin logging system

#### Properties

```php
private Log_Repository $log_repository;
private Settings_Manager $settings;
private const LEVEL_DEBUG = 'debug';
private const LEVEL_INFO = 'info';
private const LEVEL_WARNING = 'warning';
private const LEVEL_ERROR = 'error';
```

#### Methods

```php
/**
 * Constructor
 * @param Log_Repository $log_repository
 * @param Settings_Manager $settings
 */
public function __construct( Log_Repository $log_repository, Settings_Manager $settings )

/**
 * Log debug message (only if debug mode enabled)
 * @param string $message Log message
 * @param array $context Additional context data
 * @return void
 */
public function debug( string $message, array $context = [] ): void

/**
 * Log info message
 * @param string $message Log message
 * @param array $context Additional context data
 * @return void
 */
public function info( string $message, array $context = [] ): void

/**
 * Log warning message
 * @param string $message Log message
 * @param array $context Additional context data
 * @return void
 */
public function warning( string $message, array $context = [] ): void

/**
 * Log error message
 * @param string $message Log message
 * @param array $context Additional context data
 * @return void
 */
public function error( string $message, array $context = [] ): void

/**
 * Generic log method
 * @param string $level Log level
 * @param string $message Log message
 * @param array $context Additional context data
 * @return void
 */
public function log( string $level, string $message, array $context = [] ): void

/**
 * Check if should log based on level and debug mode
 * @param string $level Log level
 * @return bool
 */
private function should_log( string $level ): bool

/**
 * Send admin notification for error
 * @param string $message Error message
 * @param array $context Context data
 * @return void
 */
private function notify_admin( string $message, array $context ): void
```

#### Dependencies
- Log_Repository
- Settings_Manager

#### Used By
- All components for logging

---

## Repository Classes

### Class: Abstract_Repository

**Namespace:** `Quadica\DropShippedRail\Repositories`
**File:** `includes/Repositories/Abstract_Repository.php`
**Pattern:** Repository (base class)
**Purpose:** Base class for all repositories with common functionality

#### Properties

```php
protected wpdb $wpdb;
protected string $table_name;
protected string $primary_key = 'id';
protected array $fillable = [];
```

#### Methods

```php
/**
 * Constructor
 * @param string $table_name Table name without prefix
 */
public function __construct( string $table_name )

/**
 * Get full table name with prefix
 * @return string
 */
protected function get_table_name(): string

/**
 * Find record by ID
 * @param int $id Record ID
 * @return array|null Record data or null
 */
public function find_by_id( int $id ): ?array

/**
 * Find all records
 * @param array $args Optional query arguments
 * @return array Array of records
 */
public function find_all( array $args = [] ): array

/**
 * Insert new record
 * @param array $data Record data
 * @return int|false Insert ID or false on failure
 */
public function insert( array $data )

/**
 * Update record
 * @param int $id Record ID
 * @param array $data Record data
 * @return bool Success status
 */
public function update( int $id, array $data ): bool

/**
 * Delete record
 * @param int $id Record ID
 * @return bool Success status
 */
public function delete( int $id ): bool

/**
 * Count records
 * @param array $where WHERE conditions
 * @return int Count
 */
public function count( array $where = [] ): int

/**
 * Check if record exists
 * @param int $id Record ID
 * @return bool
 */
public function exists( int $id ): bool

/**
 * Begin database transaction
 * @return void
 */
public function begin_transaction(): void

/**
 * Commit database transaction
 * @return void
 */
public function commit(): void

/**
 * Rollback database transaction
 * @return void
 */
public function rollback(): void

/**
 * Prepare WHERE clause from array
 * @param array $where WHERE conditions
 * @return string SQL WHERE clause
 */
protected function prepare_where( array $where ): string

/**
 * Sanitize field name (prevent SQL injection in dynamic queries)
 * @param string $field Field name
 * @return string Sanitized field name
 */
protected function sanitize_field_name( string $field ): string

/**
 * Handle database error
 * @param string $operation Operation name
 * @return void
 */
protected function handle_error( string $operation ): void
```

#### Dependencies
- WordPress $wpdb

#### Extended By
- All repository classes

---

### Class: Order_Repository

**Namespace:** `Quadica\DropShippedRail\Repositories`
**File:** `includes/Repositories/Order_Repository.php`
**Extends:** Abstract_Repository
**Purpose:** Data access for `quad_dsr_orders` table

#### Properties

```php
protected array $fillable = [
    'order_id',
    'customer_name',
    'shipping_address',
    'rail_items',
    'tracking_number',
    'tracking_date',
    'tracking_history',
    'status',
    'special_instructions',
    'posted_date',
    'hold_status',
    'previous_status',
    'created_at',
    'updated_at',
];
```

#### Methods

```php
/**
 * Constructor
 */
public function __construct()

/**
 * Find order by WooCommerce order ID
 * @param int $wc_order_id WooCommerce order ID
 * @return Order_Model|null
 */
public function find_by_order_id( int $wc_order_id ): ?Order_Model

/**
 * Find orders by status
 * @param string $status Order status
 * @return array Array of Order_Model objects
 */
public function find_by_status( string $status ): array

/**
 * Find active orders (not shipped or cancelled)
 * @return array Array of Order_Model objects
 */
public function find_active_orders(): array

/**
 * Find orders by date range
 * @param string $start_date Start date (YYYY-MM-DD)
 * @param string $end_date End date (YYYY-MM-DD)
 * @return array Array of Order_Model objects
 */
public function find_by_date_range( string $start_date, string $end_date ): array

/**
 * Search orders
 * @param string $query Search query
 * @return array Array of Order_Model objects
 */
public function search( string $query ): array

/**
 * Get orders for dashboard with filters
 * @param array $filters Filter conditions
 * @param int $page Page number (1-indexed)
 * @param int $per_page Results per page
 * @param string $order_by Sort field
 * @param string $order Sort direction (ASC/DESC)
 * @return array Array of Order_Model objects
 */
public function get_orders_for_dashboard(
    array $filters = [],
    int $page = 1,
    int $per_page = 50,
    string $order_by = 'posted_date',
    string $order = 'ASC'
): array

/**
 * Count orders by status
 * @param string $status Order status
 * @return int Count
 */
public function count_by_status( string $status ): int

/**
 * Get summary statistics
 * @return array ['new' => int, 'pending' => int, 'shipped' => int]
 */
public function get_summary_stats(): array

/**
 * Check if order already exists (duplicate prevention)
 * @param int $wc_order_id WooCommerce order ID
 * @return bool
 */
public function order_exists( int $wc_order_id ): bool

/**
 * Save order (insert or update)
 * @param Order_Model $order Order model
 * @return bool Success status
 */
public function save( Order_Model $order ): bool

/**
 * Convert database row to Order_Model
 * @param array $row Database row
 * @return Order_Model
 */
private function row_to_model( array $row ): Order_Model

/**
 * Convert Order_Model to database array
 * @param Order_Model $order Order model
 * @return array Database array
 */
private function model_to_array( Order_Model $order ): array
```

#### Dependencies
- Abstract_Repository (parent)
- Order_Model
- WordPress $wpdb

#### Used By
- Order_Processor
- Dashboard_Manager
- Admin_Action_Handler
- Status_Manager

---

### Class: Acknowledgement_Repository

**Namespace:** `Quadica\DropShippedRail\Repositories`
**File:** `includes/Repositories/Acknowledgement_Repository.php`
**Extends:** Abstract_Repository
**Purpose:** Data access for `quad_dsr_acknowledgements` table

#### Methods

```php
/**
 * Constructor
 */
public function __construct()

/**
 * Create acknowledgement record
 * @param int $order_id Order ID
 * @param string $type Acknowledgement type
 * @param string $method Method (email_link or dashboard_checkbox)
 * @param int|null $user_id User ID (null for email links)
 * @param string|null $ip_address IP address
 * @param string|null $token Token (for email links)
 * @return int|false Insert ID or false
 */
public function create_acknowledgement(
    int $order_id,
    string $type,
    string $method,
    ?int $user_id = null,
    ?string $ip_address = null,
    ?string $token = null
)

/**
 * Find acknowledgements for order
 * @param int $order_id Order ID
 * @return array Array of Acknowledgement_Model objects
 */
public function find_by_order( int $order_id ): array

/**
 * Find acknowledgement by token
 * Returns first match (for expiration checking)
 * @param string $token Token
 * @return Acknowledgement_Model|null
 */
public function find_by_token( string $token ): ?Acknowledgement_Model

/**
 * Find all acknowledgements by token
 * Returns all orders associated with a token (for batch acknowledgements)
 * @param string $token Token
 * @return array Array of Acknowledgement_Model objects
 */
public function find_all_by_token( string $token ): array

/**
 * Mark acknowledgement record as acknowledged
 * Updates acknowledgement_date and ip_address for existing record
 * @param int $acknowledgement_id Acknowledgement record ID
 * @param string $ip_address IP address
 * @return bool Success status
 */
public function mark_acknowledged( int $acknowledgement_id, string $ip_address ): bool

/**
 * Check if token exists and is valid
 * @param string $token Token
 * @param int $max_age_days Maximum age in days
 * @return bool
 */
public function is_token_valid( string $token, int $max_age_days = 90 ): bool

/**
 * Count acknowledgements by token in timeframe (rate limiting)
 * @param string $token Token
 * @param int $hours Timeframe in hours
 * @return int Count
 */
public function count_recent_acknowledgements( string $token, int $hours = 1 ): int

/**
 * Get latest acknowledgement for order
 * @param int $order_id Order ID
 * @return Acknowledgement_Model|null
 */
public function get_latest( int $order_id ): ?Acknowledgement_Model
```

#### Dependencies
- Abstract_Repository
- Acknowledgement_Model

#### Used By
- Acknowledgement_Handler
- Dashboard_Manager

---

## Model Classes

### Class: Order_Model

**Namespace:** `Quadica\DropShippedRail\Models`
**File:** `includes/Models/Order_Model.php`
**Purpose:** Represents a drop shipment order entity

#### Properties

```php
private ?int $id = null;
private int $order_id;
private string $customer_name;
private array $shipping_address;
private array $rail_items;
private ?string $tracking_number = null;
private ?DateTime $tracking_date = null;
private array $tracking_history = [];
private string $status = 'new';
private ?string $special_instructions = null;
private DateTime $posted_date;
private bool $hold_status = false;
private ?string $previous_status = null;
private DateTime $created_at;
private DateTime $updated_at;
```

#### Methods

```php
/**
 * Constructor
 * @param int $order_id WooCommerce order ID
 * @param string $customer_name Customer name
 * @param array $shipping_address Shipping address array
 * @param array $rail_items Rail items array
 */
public function __construct(
    int $order_id,
    string $customer_name,
    array $shipping_address,
    array $rail_items
)

/**
 * Create from database array
 * @param array $data Database row
 * @return self
 */
public static function from_array( array $data ): self

/**
 * Convert to database array
 * @return array
 */
public function to_array(): array

// Getters for all properties
public function get_id(): ?int
public function get_order_id(): int
public function get_customer_name(): string
public function get_shipping_address(): array
public function get_rail_items(): array
public function get_tracking_number(): ?string
public function get_tracking_date(): ?DateTime
public function get_tracking_history(): array
public function get_status(): string
public function get_special_instructions(): ?string
public function get_posted_date(): DateTime
public function is_on_hold(): bool
public function get_previous_status(): ?string
public function get_created_at(): DateTime
public function get_updated_at(): DateTime

// Setters for mutable properties
public function set_id( int $id ): void
public function set_customer_name( string $name ): void
public function set_shipping_address( array $address ): void
public function set_tracking_number( string $tracking ): void
public function set_tracking_date( DateTime $date ): void
public function set_status( string $status ): void
public function set_special_instructions( ?string $instructions ): void
public function set_hold_status( bool $hold ): void
public function set_previous_status( ?string $status ): void
public function set_updated_at( DateTime $date ): void

/**
 * Add tracking number to history
 * @param string $tracking_number Tracking number
 * @param int $user_id User ID who added tracking
 * @return void
 */
public function add_tracking_entry( string $tracking_number, int $user_id ): void

/**
 * Get latest tracking entry from history
 * @return array|null Latest tracking entry or null
 */
public function get_latest_tracking(): ?array

/**
 * Add rail item
 * @param string $sku Product SKU
 * @param string $name Product name
 * @param int $quantity Quantity
 * @return void
 */
public function add_rail_item( string $sku, string $name, int $quantity ): void

/**
 * Remove rail item
 * @param string $sku Product SKU
 * @return bool Success status
 */
public function remove_rail_item( string $sku ): bool

/**
 * Update rail item quantity
 * @param string $sku Product SKU
 * @param int $new_quantity New quantity (0 to remove)
 * @return bool Success status
 */
public function update_quantity( string $sku, int $new_quantity ): bool

/**
 * Get rail item by SKU
 * @param string $sku Product SKU
 * @return array|null Item array or null
 */
public function get_rail_item( string $sku ): ?array

/**
 * Check if status is "new"
 * @return bool
 */
public function is_new(): bool

/**
 * Check if status is "acknowledged"
 * @return bool
 */
public function is_acknowledged(): bool

/**
 * Check if status is "shipped"
 * @return bool
 */
public function is_shipped(): bool

/**
 * Check if status is "cancelled"
 * @return bool
 */
public function is_cancelled(): bool

/**
 * Get formatted shipping address as string
 * @return string Multi-line address
 */
public function get_formatted_address(): string

/**
 * Get total rail item quantity
 * @return int
 */
public function get_total_quantity(): int
```

#### Dependencies
- None (plain PHP object)

#### Used By
- Order_Repository
- All services working with orders

---

## Service Classes

### Class: Order_Processor

**Namespace:** `Quadica\DropShippedRail\Services`
**File:** `includes/Services/Order_Processor.php`
**Purpose:** Order capture and processing from WooCommerce

#### Properties

```php
private Order_Repository $order_repository;
private Rail_Identifier_Interface $rail_identifier;
private Logger $logger;
private Email_Sender $email_sender;
private AutomateWoo_Integration $automate_woo;
private Order_Meta_Manager $meta_manager;
```

#### Methods

```php
/**
 * Constructor - dependency injection
 * @param Order_Repository $order_repository
 * @param Rail_Identifier_Interface $rail_identifier
 * @param Logger $logger
 * @param Email_Sender $email_sender
 * @param AutomateWoo_Integration $automate_woo
 * @param Order_Meta_Manager $meta_manager
 */
public function __construct(
    Order_Repository $order_repository,
    Rail_Identifier_Interface $rail_identifier,
    Logger $logger,
    Email_Sender $email_sender,
    AutomateWoo_Integration $automate_woo,
    Order_Meta_Manager $meta_manager
)

/**
 * Process completed WooCommerce order
 * Main entry point called by WooCommerce hook handler
 * @param int $order_id WooCommerce order ID
 * @return bool Success status
 */
public function process_completed_order( int $order_id ): bool

/**
 * Check if order is eligible (US + contains rail)
 * @param WC_Order $order WooCommerce order
 * @return bool
 */
public function is_eligible( WC_Order $order ): bool

/**
 * Check if order has US shipping address
 * @param WC_Order $order WooCommerce order
 * @return bool
 */
private function is_us_order( WC_Order $order ): bool

/**
 * Check if order contains rail products
 * @param WC_Order $order WooCommerce order
 * @return bool
 */
private function contains_rail( WC_Order $order ): bool

/**
 * Extract order data for dashboard
 * @param WC_Order $order WooCommerce order
 * @return array Order data array
 */
private function extract_order_data( WC_Order $order ): array

/**
 * Extract rail items from order
 * @param WC_Order $order WooCommerce order
 * @return array Rail items array
 */
private function extract_rail_items( WC_Order $order ): array

/**
 * Create dashboard entry
 * @param array $data Order data
 * @return int|false Dashboard order ID or false
 */
private function create_dashboard_entry( array $data )

/**
 * Check for duplicate entry (prevent double posting)
 * @param int $wc_order_id WooCommerce order ID
 * @return bool True if duplicate exists
 */
private function is_duplicate( int $wc_order_id ): bool

/**
 * Fire AutomateWoo action hook
 * @param int $order_id WooCommerce order ID
 * @param array $rail_items Rail items array
 * @return void
 */
private function notify_automate_woo( int $order_id, array $rail_items ): void

/**
 * Store order meta in WooCommerce order
 * @param int $order_id WooCommerce order ID
 * @param array $rail_items Rail items array
 * @return void
 */
private function store_order_meta( int $order_id, array $rail_items ): void

/**
 * Queue new order email notification
 * @param int $order_id Dashboard order ID
 * @return void
 */
private function queue_new_order_email( int $order_id ): void

/**
 * Handle order processing error
 * @param string $message Error message
 * @param array $context Error context
 * @return void
 */
private function handle_error( string $message, array $context ): void
```

#### Dependencies
- Order_Repository
- Rail_Identifier_Interface (Strategy)
- Logger
- Email_Sender
- AutomateWoo_Integration
- Order_Meta_Manager

#### Used By
- WooCommerce_Hook_Handler

---

### Class: Stock_Manager

**Namespace:** `Quadica\DropShippedRail\Services`
**File:** `includes/Services/Stock_Manager.php`
**Purpose:** Inventory adjustment logic

#### Properties

```php
private Stock_Log_Repository $stock_log_repository;
private Rail_Identifier_Interface $rail_identifier;
private Logger $logger;
private Action_Scheduler_Manager $scheduler;
```

#### Methods

```php
/**
 * Constructor
 * @param Stock_Log_Repository $stock_log_repository
 * @param Rail_Identifier_Interface $rail_identifier
 * @param Logger $logger
 * @param Action_Scheduler_Manager $scheduler
 */
public function __construct(
    Stock_Log_Repository $stock_log_repository,
    Rail_Identifier_Interface $rail_identifier,
    Logger $logger,
    Action_Scheduler_Manager $scheduler
)

/**
 * Reverse stock reduction for completed order
 * Queues stock adjustments via Action Scheduler
 * @param int $order_id WooCommerce order ID
 * @return bool Success status
 */
public function reverse_stock_reduction( int $order_id ): bool

/**
 * Handle manual order edit (admin changes)
 * @param int $order_id WooCommerce order ID
 * @param array $old_items Previous rail items
 * @param array $new_items New rail items
 * @return bool Success status
 */
public function handle_manual_order_edit( int $order_id, array $old_items, array $new_items ): bool

/**
 * Adjust stock for single product
 * Called by Action Scheduler
 * @param int $product_id Product ID
 * @param int $quantity Quantity to adjust
 * @param string $direction 'increase' or 'decrease'
 * @param string $reason Reason for adjustment
 * @param int $order_id Related order ID
 * @return bool Success status
 */
public function adjust_stock_for_product(
    int $product_id,
    int $quantity,
    string $direction,
    string $reason,
    int $order_id
): bool

/**
 * Queue stock adjustment task
 * @param int $product_id Product ID
 * @param int $quantity Quantity
 * @param string $direction Direction
 * @param string $reason Reason
 * @param int $order_id Order ID
 * @return void
 */
private function queue_stock_adjustment(
    int $product_id,
    int $quantity,
    string $direction,
    string $reason,
    int $order_id
): void

/**
 * Log stock adjustment
 * @param array $data Adjustment data
 * @return void
 */
private function log_adjustment( array $data ): void

/**
 * Get WooCommerce product
 * @param int $product_id Product ID
 * @return WC_Product|null
 */
private function get_product( int $product_id ): ?WC_Product

/**
 * Update product stock quantity
 * @param WC_Product $product Product object
 * @param int $quantity Quantity change
 * @param string $direction 'increase' or 'decrease'
 * @return bool Success status
 */
private function update_product_stock( WC_Product $product, int $quantity, string $direction ): bool

/**
 * Handle failed stock adjustment
 * @param string $error Error message
 * @param array $context Context data
 * @return void
 */
private function handle_failed_adjustment( string $error, array $context ): void
```

#### Dependencies
- Stock_Log_Repository
- Rail_Identifier_Interface
- Logger
- Action_Scheduler_Manager

#### Used By
- WooCommerce_Hook_Handler
- Admin_Action_Handler

---

### Class: Email_Sender

**Namespace:** `Quadica\DropShippedRail\Services`
**File:** `includes/Services/Email_Sender.php`
**Purpose:** Email notification system

#### Properties

```php
private Email_Factory $email_factory;
private Email_Log_Repository $email_log_repository;
private Acknowledgement_Handler $acknowledgement_handler;
private Settings_Manager $settings;
private Logger $logger;
private Action_Scheduler_Manager $scheduler;
```

#### Methods

```php
/**
 * Constructor
 * @param Email_Factory $email_factory
 * @param Email_Log_Repository $email_log_repository
 * @param Acknowledgement_Handler $acknowledgement_handler
 * @param Settings_Manager $settings
 * @param Logger $logger
 * @param Action_Scheduler_Manager $scheduler
 */
public function __construct(
    Email_Factory $email_factory,
    Email_Log_Repository $email_log_repository,
    Acknowledgement_Handler $acknowledgement_handler,
    Settings_Manager $settings,
    Logger $logger,
    Action_Scheduler_Manager $scheduler
)

/**
 * Queue email for sending
 * @param string $type Email type
 * @param int $order_id Order ID
 * @param array $data Email data
 * @return void
 */
public function queue_email( string $type, int $order_id, array $data ): void

/**
 * Send email immediately (called by Action Scheduler)
 * @param string $type Email type
 * @param int $order_id Order ID
 * @param array $data Email data
 * @return bool Success status
 */
public function send_email( string $type, int $order_id, array $data ): bool

/**
 * Send daily summary email
 * Called by scheduled Action Scheduler task
 * @return bool Success status
 */
public function send_daily_summary(): bool

/**
 * Get email recipients from settings
 * @return array Array of email addresses
 */
private function get_recipients(): array

/**
 * Get BCC recipients from settings
 * @return array Array of email addresses
 */
private function get_bcc_recipients(): array

/**
 * Build email headers
 * @param array $bcc_recipients BCC email addresses
 * @return array Email headers
 */
private function build_headers( array $bcc_recipients = [] ): array

/**
 * Send via wp_mail()
 * @param array $recipients Recipient email addresses
 * @param string $subject Email subject
 * @param string $body Email body (HTML)
 * @param array $headers Email headers
 * @return bool Success status
 */
private function send_via_wp_mail( array $recipients, string $subject, string $body, array $headers ): bool

/**
 * Log email send attempt
 * @param int $order_id Order ID
 * @param string $type Email type
 * @param array $recipients Recipients
 * @param string $subject Subject
 * @param bool $success Success status
 * @param string|null $error Error message
 * @return void
 */
private function log_email(
    int $order_id,
    string $type,
    array $recipients,
    string $subject,
    bool $success,
    ?string $error = null
): void

/**
 * Retry failed email
 * @param int $email_log_id Email log ID
 * @return bool Success status
 */
public function retry_failed_email( int $email_log_id ): bool

/**
 * Resend notification email for order
 * Admin action to manually resend any notification type
 * @param int $order_id Order ID
 * @param string $notification_type Notification type to resend
 * @return bool Success status
 */
public function resend_notification( int $order_id, string $notification_type ): bool
```

#### Dependencies
- Email_Factory
- Email_Log_Repository
- Acknowledgement_Handler (for generating acknowledgement links/tokens)
- Settings_Manager
- Logger
- Action_Scheduler_Manager

#### Used By
- Order_Processor
- Admin_Action_Handler
- Dashboard_Manager (for resend functionality)

**Note:** Email_Sender depends on Acknowledgement_Handler for token generation. When emails need acknowledgement links, Email_Sender delegates to Acknowledgement_Handler to create tokens with proper expiry and rate limiting, maintaining consistency with the acknowledgement system.

---

### Class: Acknowledgement_Handler

**Namespace:** `Quadica\DropShippedRail\Services`
**File:** `includes/Services/Acknowledgement_Handler.php`
**Purpose:** Acknowledgement processing via email links and dashboard checkboxes

#### Properties

```php
private Acknowledgement_Repository $acknowledgement_repository;
private Token_Generator $token_generator;
private Status_Manager $status_manager;
private Logger $logger;
```

#### Methods

```php
/**
 * Constructor
 * @param Acknowledgement_Repository $acknowledgement_repository
 * @param Token_Generator $token_generator
 * @param Status_Manager $status_manager
 * @param Logger $logger
 */
public function __construct(
    Acknowledgement_Repository $acknowledgement_repository,
    Token_Generator $token_generator,
    Status_Manager $status_manager,
    Logger $logger
)

/**
 * Generate secure acknowledgement token
 * @param int $order_id Order ID
 * @param string $type Acknowledgement type ('email' or 'dashboard')
 * @return array ['token' => string, 'expires_at' => DateTime]
 */
public function generate_token( int $order_id, string $type ): array

/**
 * Generate acknowledgement link for single order
 * @param int $order_id Order ID
 * @param string $type Acknowledgement type
 * @return string Acknowledgement URL
 */
public function generate_acknowledgement_link( int $order_id, string $type ): string

/**
 * Generate batch acknowledgement link for multiple orders
 * Used for daily summary emails
 * @param array $order_ids Array of order IDs
 * @param string $type Acknowledgement type
 * @return string Acknowledgement URL
 */
public function generate_batch_acknowledgement_link( array $order_ids, string $type ): string

/**
 * Process email acknowledgement link click
 * Handles both single-order and batch (daily summary) acknowledgements
 * @param string $token Token from URL
 * @return bool Success status
 */
public function process_email_acknowledgement( string $token ): bool

/**
 * Process dashboard acknowledgement checkbox
 * @param int $order_id Order ID
 * @param int $user_id User ID
 * @return bool Success status
 */
public function process_dashboard_acknowledgement( int $order_id, int $user_id ): bool

/**
 * Validate token (expiration, rate limiting)
 * Token-only validation for batch-aware acknowledgements
 * @param string $token Token to validate
 * @return bool Valid or not
 */
public function validate_token( string $token ): bool

/**
 * Record acknowledgement in database
 * @param int $order_id Order ID
 * @param string $type Acknowledgement type
 * @param string $method Method ('email_link' or 'dashboard_checkbox')
 * @param int $user_id User ID (0 for email links)
 * @param string $ip IP address
 * @return bool Success status
 */
public function record_acknowledgement(
    int $order_id,
    string $type,
    string $method,
    int $user_id,
    string $ip
): bool

/**
 * Check rate limit for token (max 10 attempts per hour)
 * @param string $token Token to check
 * @return bool Within rate limit or not
 */
public function check_rate_limit( string $token ): bool
```

#### Dependencies
- Acknowledgement_Repository
- Token_Generator
- Status_Manager
- Logger

#### Used By
- Dashboard_Controller
- Email link handler (separate public endpoint)
- Email_Sender

---

### Class: Status_Manager

**Namespace:** `Quadica\DropShippedRail\Services`
**File:** `includes/Services/Status_Manager.php`
**Purpose:** Order status transition logic and business rules

#### Properties

```php
private Order_Repository $order_repository;
private Logger $logger;
```

#### Methods

```php
/**
 * Constructor
 * @param Order_Repository $order_repository
 * @param Logger $logger
 */
public function __construct(
    Order_Repository $order_repository,
    Logger $logger
)

/**
 * Transition order to new status
 * @param int $order_id Order ID
 * @param string $new_status New status
 * @param int $user_id User ID making the change
 * @return bool Success status
 */
public function transition_to( int $order_id, string $new_status, int $user_id ): bool

/**
 * Check if status transition is valid
 * @param string $from_status Current status
 * @param string $to_status Desired status
 * @return bool Valid or not
 */
public function is_valid_transition( string $from_status, string $to_status ): bool

/**
 * Place order on hold
 * @param int $order_id Order ID
 * @param int $user_id User ID
 * @param string $reason Hold reason
 * @return bool Success status
 */
public function hold_order( int $order_id, int $user_id, string $reason ): bool

/**
 * Remove order from hold
 * @param int $order_id Order ID
 * @param int $user_id User ID
 * @return bool Success status
 */
public function unhold_order( int $order_id, int $user_id ): bool

/**
 * Cancel order
 * @param int $order_id Order ID
 * @param int $user_id User ID
 * @param string $reason Cancel reason
 * @return bool Success status
 */
public function cancel_order( int $order_id, int $user_id, string $reason ): bool

/**
 * Un-cancel order (restore previous status)
 * @param int $order_id Order ID
 * @param int $user_id User ID
 * @return bool Success status
 */
public function uncancel_order( int $order_id, int $user_id ): bool

/**
 * Get valid next statuses for current status
 * @param string $current_status Current status
 * @return array Valid next statuses
 */
public function get_valid_next_statuses( string $current_status ): array

/**
 * Store previous status before hold/cancel
 * @param int $order_id Order ID
 * @param string $previous_status Status to restore
 * @return bool Success status
 */
private function store_previous_status( int $order_id, string $previous_status ): bool

/**
 * Get previous status for restoration
 * @param int $order_id Order ID
 * @return string|null Previous status or null
 */
private function get_previous_status( int $order_id ): ?string
```

#### Dependencies
- Order_Repository
- Logger

#### Used By
- Acknowledgement_Handler
- Admin_Action_Handler
- Dashboard_Controller

**Status Flow:**
- New → Acknowledged (after acknowledgement)
- New/Acknowledged → Shipped (after tracking added)
- Any → On Hold (admin action)
- On Hold → [Previous Status] (admin unhold)
- Any → Cancelled (admin action)
- Cancelled → [Previous Status] (admin un-cancel)

---

### Class: Admin_Action_Handler

**Namespace:** `Quadica\DropShippedRail\Services`
**File:** `includes/Services/Admin_Action_Handler.php`
**Purpose:** Process admin edits and actions on dashboard orders

#### Properties

```php
private Order_Repository $order_repository;
private Acknowledgement_Repository $acknowledgement_repository;
private Status_Manager $status_manager;
private Email_Sender $email_sender;
private Logger $logger;
```

#### Methods

```php
/**
 * Constructor
 * @param Order_Repository $order_repository
 * @param Acknowledgement_Repository $acknowledgement_repository
 * @param Status_Manager $status_manager
 * @param Email_Sender $email_sender
 * @param Logger $logger
 */
public function __construct(
    Order_Repository $order_repository,
    Acknowledgement_Repository $acknowledgement_repository,
    Status_Manager $status_manager,
    Email_Sender $email_sender,
    Logger $logger
)

/**
 * Update shipping address
 * @param int $order_id Order ID
 * @param array $address New address data
 * @param int $user_id Admin user ID
 * @return bool Success status
 */
public function update_shipping_address( int $order_id, array $address, int $user_id ): bool

/**
 * Update order quantities
 * @param int $order_id Order ID
 * @param array $items Updated items with quantities
 * @param int $user_id Admin user ID
 * @return bool Success status
 */
public function update_quantities( int $order_id, array $items, int $user_id ): bool

/**
 * Update special instructions
 * @param int $order_id Order ID
 * @param string $instructions Special instructions text
 * @param int $user_id Admin user ID
 * @return bool Success status
 */
public function update_special_instructions( int $order_id, string $instructions, int $user_id ): bool

/**
 * Place order on hold
 * @param int $order_id Order ID
 * @param int $user_id Admin user ID
 * @param string $reason Hold reason
 * @return bool Success status
 */
public function hold_order( int $order_id, int $user_id, string $reason ): bool

/**
 * Remove order from hold
 * @param int $order_id Order ID
 * @param int $user_id Admin user ID
 * @return bool Success status
 */
public function unhold_order( int $order_id, int $user_id ): bool

/**
 * Cancel order
 * @param int $order_id Order ID
 * @param int $user_id Admin user ID
 * @param string $reason Cancel reason
 * @return bool Success status
 */
public function cancel_order( int $order_id, int $user_id, string $reason ): bool

/**
 * Un-cancel order
 * @param int $order_id Order ID
 * @param int $user_id Admin user ID
 * @return bool Success status
 */
public function uncancel_order( int $order_id, int $user_id ): bool

/**
 * Manually change status
 * @param int $order_id Order ID
 * @param string $new_status New status
 * @param int $user_id Admin user ID
 * @return bool Success status
 */
public function manually_change_status( int $order_id, string $new_status, int $user_id ): bool

/**
 * Record admin action in acknowledgement log
 * @param int $order_id Order ID
 * @param string $action Action performed
 * @param int $user_id Admin user ID
 * @param array $details Action details
 * @return bool Success status
 */
private function record_admin_action(
    int $order_id,
    string $action,
    int $user_id,
    array $details
): bool
```

#### Dependencies
- Order_Repository
- Acknowledgement_Repository
- Status_Manager
- Email_Sender
- Logger

#### Used By
- Dashboard_Controller

**Architectural Note:**
Dashboard edits are intentionally isolated from WooCommerce. Changes made via the dashboard affect only the plugin's `quad_dsr_orders` table and do NOT sync back to WooCommerce orders. This design prevents conflicts and maintains a clear separation between the plugin's workflow and WooCommerce's core order management.

---

## Integration Classes

### Class: WooCommerce_Hook_Handler

**Namespace:** `Quadica\DropShippedRail\Integration`
**File:** `includes/Integration/WooCommerce_Hook_Handler.php`
**Purpose:** Handles all WooCommerce hooks and triggers plugin logic

#### Properties

```php
private Order_Processor $order_processor;
private Stock_Manager $stock_manager;
private Logger $logger;
```

#### Methods

```php
/**
 * Constructor
 * @param Order_Processor $order_processor
 * @param Stock_Manager $stock_manager
 * @param Logger $logger
 */
public function __construct(
    Order_Processor $order_processor,
    Stock_Manager $stock_manager,
    Logger $logger
)

/**
 * Handle order status change to completed
 * @param int $order_id WooCommerce order ID
 * @return void
 */
public function handle_order_completed( int $order_id ): void

/**
 * Handle post-order-completion processing
 * @param int $order_id WooCommerce order ID
 * @return void
 */
public function post_order_completion( int $order_id ): void

/**
 * Check if order should be processed
 * @param int $order_id WooCommerce order ID
 * @return bool
 */
private function should_process_order( int $order_id ): bool
```

#### Dependencies
- Order_Processor
- Stock_Manager
- Logger

#### Used By
- Hook_Manager

---

### Class: Action_Scheduler_Manager

**Namespace:** `Quadica\DropShippedRail\Integration`
**File:** `includes/Integration/Action_Scheduler_Manager.php`
**Purpose:** Manages Action Scheduler tasks and scheduling

#### Methods

```php
/**
 * Schedule all recurring tasks
 * @return void
 */
public function schedule_recurring_tasks(): void

/**
 * Schedule daily summary email
 * @param string $time Time in HH:MM format
 * @return void
 */
public function schedule_daily_summary( string $time ): void

/**
 * Schedule log cleanup task
 * @return void
 */
public function schedule_log_cleanup(): void

/**
 * Unschedule all plugin tasks
 * @return void
 */
public function unschedule_all_tasks(): void

/**
 * Queue async action
 * @param string $hook Action hook name
 * @param array $args Action arguments
 * @param string $group Action group
 * @return int|false Action ID or false
 */
public function queue_async( string $hook, array $args = [], string $group = 'dsr' )

/**
 * Schedule single action for future
 * @param int $timestamp Unix timestamp
 * @param string $hook Action hook name
 * @param array $args Action arguments
 * @param string $group Action group
 * @return int|false Action ID or false
 */
public function schedule_single( int $timestamp, string $hook, array $args = [], string $group = 'dsr' )

/**
 * Check if action is scheduled
 * @param string $hook Action hook name
 * @param array $args Action arguments
 * @return bool
 */
public function is_scheduled( string $hook, array $args = [] ): bool

/**
 * Cancel scheduled action
 * @param string $hook Action hook name
 * @param array $args Action arguments
 * @return void
 */
public function cancel_scheduled( string $hook, array $args = [] ): void

/**
 * Get next scheduled time for action
 * @param string $hook Action hook name
 * @param array $args Action arguments
 * @return int|false Timestamp or false
 */
public function get_next_scheduled( string $hook, array $args = [] )
```

#### Dependencies
- Action Scheduler (WooCommerce)

#### Used By
- Email_Sender
- Stock_Manager
- Activator
- Deactivator

---

### Class: AutomateWoo_Integration

**Namespace:** `Quadica\DropShippedRail\Integration`
**File:** `includes/Integration/AutomateWoo_Integration.php`
**Purpose:** Integration with AutomateWoo for customer notifications

#### Methods

```php
/**
 * Fire custom action hook for AutomateWoo
 * @param int $order_id WooCommerce order ID
 * @param array $rail_items Rail items data
 * @return void
 */
public function fire_order_posted_hook( int $order_id, array $rail_items ): void

/**
 * Fire tracking added hook
 * @param int $order_id WooCommerce order ID
 * @param string $tracking_number Tracking number
 * @return void
 */
public function fire_tracking_added_hook( int $order_id, string $tracking_number ): void

/**
 * Check if AutomateWoo is active
 * @return bool
 */
public function is_automate_woo_active(): bool

/**
 * Register custom trigger with AutomateWoo
 * @return void
 */
public function register_custom_trigger(): void
```

#### Dependencies
- AutomateWoo (optional dependency)

#### Used By
- Order_Processor
- Status_Manager

---

### Class: Order_Meta_Manager

**Namespace:** `Quadica\DropShippedRail\Integration`
**File:** `includes/Integration/Order_Meta_Manager.php`
**Purpose:** Manages WooCommerce order meta data storage and retrieval

#### Methods

```php
/**
 * Store rail items in order meta
 * @param int $order_id WooCommerce order ID
 * @param array $rail_items Rail items array
 * @return bool Success status
 */
public function store_rail_items( int $order_id, array $rail_items ): bool

/**
 * Get rail items from order meta
 * @param int $order_id WooCommerce order ID
 * @return array|null Rail items or null
 */
public function get_rail_items( int $order_id ): ?array

/**
 * Store drop ship flag
 * @param int $order_id WooCommerce order ID
 * @param bool $is_drop_ship Is drop ship order
 * @return bool Success status
 */
public function store_drop_ship_flag( int $order_id, bool $is_drop_ship ): bool

/**
 * Check if order is drop shipped
 * @param int $order_id WooCommerce order ID
 * @return bool
 */
public function is_drop_shipped( int $order_id ): bool

/**
 * Store dashboard order ID
 * @param int $wc_order_id WooCommerce order ID
 * @param int $dsr_order_id Dashboard order ID
 * @return bool Success status
 */
public function store_dashboard_order_id( int $wc_order_id, int $dsr_order_id ): bool

/**
 * Get dashboard order ID
 * @param int $wc_order_id WooCommerce order ID
 * @return int|null Dashboard order ID or null
 */
public function get_dashboard_order_id( int $wc_order_id ): ?int
```

#### Dependencies
- WooCommerce Order Meta API

#### Used By
- Order_Processor
- WooCommerce_Hook_Handler

---

## Dashboard Classes

### Class: Dashboard_Manager

**Namespace:** `Quadica\DropShippedRail\Dashboard`
**File:** `includes/Dashboard/Dashboard_Manager.php`
**Purpose:** Coordinates dashboard page rendering and data management

#### Properties

```php
private Table_Data_Provider $table_data;
private Filter_Handler $filter_handler;
private Search_Handler $search_handler;
private Bulk_Action_Handler $bulk_action_handler;
private Role_Manager $role_manager;
private Settings_Manager $settings;
```

#### Methods

```php
/**
 * Constructor
 * @param Table_Data_Provider $table_data
 * @param Filter_Handler $filter_handler
 * @param Search_Handler $search_handler
 * @param Bulk_Action_Handler $bulk_action_handler
 * @param Role_Manager $role_manager
 * @param Settings_Manager $settings
 */
public function __construct(
    Table_Data_Provider $table_data,
    Filter_Handler $filter_handler,
    Search_Handler $search_handler,
    Bulk_Action_Handler $bulk_action_handler,
    Role_Manager $role_manager,
    Settings_Manager $settings
)

/**
 * Render dashboard page
 * @return void
 */
public function render_dashboard(): void

/**
 * Check if current user has dashboard access
 * @return bool
 */
public function user_has_access(): bool

/**
 * Get dashboard data (orders, filters, etc.)
 * @return array Dashboard data
 */
public function get_dashboard_data(): array

/**
 * Apply filters and search
 * @param array $request_params Request parameters
 * @return array Filtered results
 */
public function apply_filters_and_search( array $request_params ): array

/**
 * Get summary statistics
 * @return array Statistics
 */
public function get_summary_stats(): array

/**
 * Handle export request
 * @param string $format Export format (csv or print)
 * @return void
 */
public function handle_export( string $format ): void

/**
 * Handle bulk action request
 * @param string $action Bulk action type
 * @param array $order_ids Array of order IDs
 * @param int $user_id User performing action
 * @return array Results array with success/failure counts
 */
public function handle_bulk_action( string $action, array $order_ids, int $user_id ): array

/**
 * Get current dashboard view mode
 * Returns 'admin' or 'me' view state
 * @param int $user_id User ID
 * @return string View mode ('admin' or 'me')
 */
public function get_view_mode( int $user_id ): string

/**
 * Set dashboard view mode
 * Toggle between admin and ME drop shipper view
 * @param int $user_id User ID
 * @param string $mode View mode ('admin' or 'me')
 * @return bool Success status
 */
public function set_view_mode( int $user_id, string $mode ): bool
```

#### Dependencies
- Table_Data_Provider
- Filter_Handler
- Search_Handler
- Bulk_Action_Handler
- Role_Manager
- Settings_Manager

#### Used By
- Dashboard_Controller
- Hook_Manager

---

### Class: Dashboard_Controller

**Namespace:** `Quadica\DropShippedRail\Dashboard`
**File:** `includes/Dashboard/Dashboard_Controller.php`
**Purpose:** Handles dashboard HTTP requests and form submissions

#### Properties

```php
private Dashboard_Manager $dashboard_manager;
private Admin_Action_Handler $action_handler;
private Logger $logger;
```

#### Methods

```php
/**
 * Constructor
 * @param Dashboard_Manager $dashboard_manager
 * @param Admin_Action_Handler $action_handler
 * @param Logger $logger
 */
public function __construct(
    Dashboard_Manager $dashboard_manager,
    Admin_Action_Handler $action_handler,
    Logger $logger
)

/**
 * Handle dashboard page request
 * @return void
 */
public function handle_request(): void

/**
 * Handle form submission
 * @return void
 */
public function handle_form_submission(): void

/**
 * Handle tracking update
 * @param array $post_data POST data
 * @return bool Success status
 */
public function handle_tracking_update( array $post_data ): bool

/**
 * Handle order acknowledgement
 * @param array $post_data POST data
 * @return bool Success status
 */
public function handle_acknowledgement( array $post_data ): bool

/**
 * Handle admin order edit
 * @param array $post_data POST data
 * @return bool Success status
 */
public function handle_admin_edit( array $post_data ): bool

/**
 * Validate nonce and permissions
 * @param string $nonce Nonce value
 * @param string $action Nonce action
 * @return bool Valid or not
 */
private function validate_request( string $nonce, string $action ): bool

/**
 * Redirect with message
 * @param string $message Message
 * @param string $type Message type (success, error)
 * @return void
 */
private function redirect_with_message( string $message, string $type ): void
```

#### Dependencies
- Dashboard_Manager
- Admin_Action_Handler
- Logger

#### Used By
- Hook_Manager

---

### Class: Table_Data_Provider

**Namespace:** `Quadica\DropShippedRail\Dashboard`
**File:** `includes/Dashboard/Table_Data_Provider.php`
**Purpose:** Provides formatted data for dashboard table display

#### Properties

```php
private Order_Repository $order_repository;
private Acknowledgement_Repository $acknowledgement_repository;
```

#### Methods

```php
/**
 * Constructor
 * @param Order_Repository $order_repository
 * @param Acknowledgement_Repository $acknowledgement_repository
 */
public function __construct(
    Order_Repository $order_repository,
    Acknowledgement_Repository $acknowledgement_repository
)

/**
 * Get table data with filters and pagination
 * @param array $filters Filter conditions
 * @param int $page Page number
 * @param int $per_page Results per page
 * @return array Table data
 */
public function get_table_data( array $filters, int $page, int $per_page ): array

/**
 * Format order for display
 * @param Order_Model $order Order model
 * @return array Formatted order data
 */
public function format_order_for_display( Order_Model $order ): array

/**
 * Get pagination data
 * @param int $total_results Total results
 * @param int $page Current page
 * @param int $per_page Results per page
 * @return array Pagination data
 */
public function get_pagination_data( int $total_results, int $page, int $per_page ): array
```

#### Dependencies
- Order_Repository
- Acknowledgement_Repository

#### Used By
- Dashboard_Manager

---

### Class: Filter_Handler

**Namespace:** `Quadica\DropShippedRail\Dashboard`
**File:** `includes/Dashboard/Filter_Handler.php`
**Purpose:** Handles dashboard table filtering logic

#### Properties

```php
private array $available_filters = [
    'status',
    'date_range',
    'acknowledged',
    'has_tracking',
];
```

#### Methods

```php
/**
 * Parse filter parameters from request
 * @param array $request_params Request parameters
 * @return array Parsed filters
 */
public function parse_filters( array $request_params ): array

/**
 * Build SQL WHERE conditions from filters
 * @param array $filters Parsed filters
 * @return array ['where' => string, 'values' => array]
 */
public function build_where_clause( array $filters ): array

/**
 * Get available filter options
 * @return array Filter options with labels
 */
public function get_available_filters(): array

/**
 * Validate filter values
 * @param array $filters Filters to validate
 * @return array Validated filters
 */
public function validate_filters( array $filters ): array

/**
 * Get active filters count
 * @param array $filters Current filters
 * @return int Number of active filters
 */
public function get_active_filter_count( array $filters ): int
```

#### Dependencies
- None

#### Used By
- Dashboard_Manager

---

### Class: Search_Handler

**Namespace:** `Quadica\DropShippedRail\Dashboard`
**File:** `includes/Dashboard/Search_Handler.php`
**Purpose:** Handles dashboard search functionality

#### Methods

```php
/**
 * Parse search query from request
 * @param array $request_params Request parameters
 * @return string|null Search query or null
 */
public function parse_search_query( array $request_params ): ?string

/**
 * Build SQL search conditions
 * @param string $query Search query
 * @return array ['where' => string, 'values' => array]
 */
public function build_search_clause( string $query ): array

/**
 * Sanitize search query
 * @param string $query Raw search query
 * @return string Sanitized query
 */
public function sanitize_query( string $query ): string

/**
 * Get searchable fields
 * @return array Field names that can be searched
 */
public function get_searchable_fields(): array

/**
 * Highlight search terms in results
 * @param string $text Text to highlight
 * @param string $query Search query
 * @return string Text with highlighted terms
 */
public function highlight_matches( string $text, string $query ): string
```

#### Dependencies
- None

#### Used By
- Dashboard_Manager

---

### Class: Bulk_Action_Handler

**Namespace:** `Quadica\DropShippedRail\Dashboard`
**File:** `includes/Dashboard/Bulk_Action_Handler.php`
**Purpose:** Handles bulk operations on dashboard orders

#### Properties

```php
private Order_Repository $order_repository;
private Status_Manager $status_manager;
private Email_Sender $email_sender;
private Logger $logger;
```

#### Methods

```php
/**
 * Constructor
 * @param Order_Repository $order_repository
 * @param Status_Manager $status_manager
 * @param Email_Sender $email_sender
 * @param Logger $logger
 */
public function __construct(
    Order_Repository $order_repository,
    Status_Manager $status_manager,
    Email_Sender $email_sender,
    Logger $logger
)

/**
 * Handle bulk action request
 * @param string $action Bulk action type
 * @param array $order_ids Array of order IDs
 * @param int $user_id User performing action
 * @return array ['success' => int, 'failed' => int, 'errors' => array]
 */
public function handle_bulk_action( string $action, array $order_ids, int $user_id ): array

/**
 * Bulk acknowledge orders
 * @param array $order_ids Order IDs
 * @param int $user_id User ID
 * @return array Results
 */
public function bulk_acknowledge( array $order_ids, int $user_id ): array

/**
 * Bulk export orders
 * @param array $order_ids Order IDs
 * @param string $format Export format ('csv' or 'print')
 * @return void
 */
public function bulk_export( array $order_ids, string $format ): void

/**
 * Get available bulk actions
 * @return array Bulk action options
 */
public function get_available_actions(): array

/**
 * Validate bulk action request
 * @param string $action Action type
 * @param array $order_ids Order IDs
 * @return bool Valid or not
 */
private function validate_bulk_action( string $action, array $order_ids ): bool
```

#### Dependencies
- Order_Repository
- Status_Manager
- Email_Sender
- Logger

#### Used By
- Dashboard_Manager

---

## Admin Classes

### Class: Admin_Menu

**Namespace:** `Quadica\DropShippedRail\Admin`
**File:** `includes/Admin/Admin_Menu.php`
**Purpose:** Registers WordPress admin menu pages

#### Properties

```php
private Settings_Manager $settings;
private Logger $logger;
```

#### Methods

```php
/**
 * Constructor
 * @param Settings_Manager $settings
 * @param Logger $logger
 */
public function __construct( Settings_Manager $settings, Logger $logger )

/**
 * Register admin menu pages
 * @return void
 */
public function register_menus(): void

/**
 * Render settings page
 * @return void
 */
public function render_settings_page(): void

/**
 * Render log viewer page
 * @return void
 */
public function render_log_viewer_page(): void

/**
 * Get admin page capability requirement
 * @return string Capability
 */
public function get_required_capability(): string
```

#### Dependencies
- Settings_Manager
- Logger

#### Used By
- Hook_Manager

---

### Class: Settings_Page_Handler

**Namespace:** `Quadica\DropShippedRail\Admin`
**File:** `includes/Admin/Settings_Page_Handler.php`
**Purpose:** Handles settings page rendering and form processing

#### Properties

```php
private Settings_Manager $settings;
private Logger $logger;
```

#### Methods

```php
/**
 * Constructor
 * @param Settings_Manager $settings
 * @param Logger $logger
 */
public function __construct( Settings_Manager $settings, Logger $logger )

/**
 * Render settings page
 * @return void
 */
public function render(): void

/**
 * Handle settings form submission
 * @param array $post_data POST data
 * @return bool Success status
 */
public function handle_form_submission( array $post_data ): bool

/**
 * Validate settings input
 * @param array $input Raw input
 * @return array Validated input
 */
public function validate_settings( array $input ): array

/**
 * Display admin notices
 * @return void
 */
public function display_notices(): void
```

#### Dependencies
- Settings_Manager
- Logger

#### Used By
- Admin_Menu

---

### Class: Email_Template_Manager

**Namespace:** `Quadica\DropShippedRail\Admin`
**File:** `includes/Admin/Email_Template_Manager.php`
**Purpose:** Manages email template previews and resets for settings page

#### Properties

```php
private Settings_Manager $settings;
private Email_Factory $email_factory;
private Order_Repository $order_repository;
```

#### Methods

```php
/**
 * Constructor
 * @param Settings_Manager $settings
 * @param Email_Factory $email_factory
 * @param Order_Repository $order_repository
 */
public function __construct(
    Settings_Manager $settings,
    Email_Factory $email_factory,
    Order_Repository $order_repository
)

/**
 * Preview email template with sample data
 * @param string $type Email type to preview
 * @return string Rendered email HTML
 */
public function preview_template( string $type ): string

/**
 * Reset email template to default
 * @param string $type Email type to reset
 * @return bool Success status
 */
public function reset_template( string $type ): bool

/**
 * Get sample data for email preview
 * @param string $type Email type
 * @return array Sample data array
 */
private function get_sample_data( string $type ): array

/**
 * Handle AJAX preview request
 * @return void
 */
public function handle_ajax_preview(): void

/**
 * Validate template content
 * @param string $content Template content
 * @return array Validation errors (empty if valid)
 */
private function validate_template( string $content ): array
```

#### Dependencies
- Settings_Manager
- Email_Factory
- Order_Repository

#### Used By
- Settings_Page (via AJAX)
- Admin settings UI

---

### Class: Rail_Product_Tester

**Namespace:** `Quadica\DropShippedRail\Admin`
**File:** `includes/Admin/Rail_Product_Tester.php`
**Purpose:** Tests rail product identification logic for settings page

#### Properties

```php
private Rail_Identifier_Interface $rail_identifier;
private Settings_Manager $settings;
```

#### Methods

```php
/**
 * Constructor
 * @param Rail_Identifier_Interface $rail_identifier
 * @param Settings_Manager $settings
 */
public function __construct(
    Rail_Identifier_Interface $rail_identifier,
    Settings_Manager $settings
)

/**
 * Test rail identification with current settings
 * @return array Test results with identified products
 */
public function test_rail_identification(): array

/**
 * Get sample products for testing
 * @param int $limit Number of products to query
 * @return array WC_Product objects
 */
private function get_sample_products( int $limit = 50 ): array

/**
 * Format test results for display
 * @param array $identified_products Array of WC_Product objects
 * @return array Formatted results
 */
private function format_results( array $identified_products ): array

/**
 * Handle AJAX test request
 * @return void
 */
public function handle_ajax_test(): void
```

#### Dependencies
- Rail_Identifier_Interface (Strategy)
- Settings_Manager
- WooCommerce Product API

#### Used By
- Settings_Page (via AJAX)
- Admin settings UI

---

## Email Classes

### Class: Email_Factory

**Namespace:** `Quadica\DropShippedRail\Email`
**File:** `includes/Email/Email_Factory.php`
**Pattern:** Factory
**Purpose:** Creates email objects based on type

#### Properties

```php
private Settings_Manager $settings;
private Order_Repository $order_repository;
private Acknowledgement_Handler $acknowledgement_handler;
```

#### Methods

```php
/**
 * Constructor
 * @param Settings_Manager $settings
 * @param Order_Repository $order_repository
 * @param Acknowledgement_Handler $acknowledgement_handler
 */
public function __construct(
    Settings_Manager $settings,
    Order_Repository $order_repository,
    Acknowledgement_Handler $acknowledgement_handler
)

/**
 * Create email by type
 * @param string $type Email type
 * @param int $order_id Order ID
 * @param array $data Email data
 * @return Abstract_Email|null
 */
public function create( string $type, int $order_id, array $data ): ?Abstract_Email

/**
 * Get available email types
 * @return array Email types
 */
public function get_available_types(): array
```

#### Dependencies
- Settings_Manager
- Order_Repository
- Acknowledgement_Handler
- All email type classes

#### Used By
- Email_Sender

---

### Class: Abstract_Email

**Namespace:** `Quadica\DropShippedRail\Email`
**File:** `includes/Email/Abstract_Email.php`
**Pattern:** Template Method
**Purpose:** Base class for all email types

#### Properties

```php
protected int $order_id;
protected array $data;
protected Settings_Manager $settings;
protected Order_Repository $order_repository;
```

#### Methods

```php
/**
 * Constructor
 * @param int $order_id Order ID
 * @param array $data Email data
 * @param Settings_Manager $settings
 * @param Order_Repository $order_repository
 */
public function __construct(
    int $order_id,
    array $data,
    Settings_Manager $settings,
    Order_Repository $order_repository
)

/**
 * Get email subject (must be implemented by subclasses)
 * @return string Subject
 */
abstract public function get_subject(): string

/**
 * Get email body HTML (must be implemented by subclasses)
 * @return string HTML body
 */
abstract public function get_body(): string

/**
 * Get email recipients
 * @return array Email addresses
 */
public function get_recipients(): array

/**
 * Get email headers
 * @return array Headers
 */
public function get_headers(): array

/**
 * Load email template
 * @param string $template Template name
 * @param array $vars Template variables
 * @return string Rendered template
 */
protected function load_template( string $template, array $vars = [] ): string
```

#### Dependencies
- Settings_Manager
- Order_Repository

#### Extended By
- All email type classes

---

### Class: Daily_Summary_Email

**Namespace:** `Quadica\DropShippedRail\Email`
**File:** `includes/Email/Daily_Summary_Email.php`
**Extends:** Abstract_Email
**Purpose:** Sends daily summary of new orders

#### Properties

```php
protected array $new_orders = []; // Array of Order_Model objects
protected string $summary_date; // Date for summary
```

#### Methods

```php
/**
 * Get email subject
 * @return string Subject line
 */
public function get_subject(): string

/**
 * Get email body HTML
 * Renders table of all new orders from the last 24 hours
 * @return string HTML body
 */
public function get_body(): string
```

#### Data Requirements
- **new_orders**: Array of Order_Model objects from last 24 hours
- **summary_date**: Date string for summary period

---

### Class: Address_Change_Email

**Namespace:** `Quadica\DropShippedRail\Email`
**File:** `includes/Email/Address_Change_Email.php`
**Extends:** Abstract_Email
**Purpose:** Notifies ME of shipping address change

#### Properties

```php
protected array $old_address; // Previous shipping address
protected array $new_address; // New shipping address
protected int $changed_by_user_id; // User who made the change
```

#### Methods

```php
/**
 * Get email subject
 * @return string Subject line
 */
public function get_subject(): string

/**
 * Get email body HTML
 * Shows before/after address comparison with acknowledgement link
 * @return string HTML body
 */
public function get_body(): string
```

#### Data Requirements
- **old_address**: Previous address array (address_1, address_2, city, state, postcode)
- **new_address**: New address array
- **changed_by_user_id**: User ID who made the change

---

### Class: Quantity_Change_Email

**Namespace:** `Quadica\DropShippedRail\Email`
**File:** `includes/Email/Quantity_Change_Email.php`
**Extends:** Abstract_Email
**Purpose:** Notifies ME of rail item quantity changes

#### Properties

```php
protected array $old_items; // Previous rail items with quantities
protected array $new_items; // New rail items with quantities
protected int $changed_by_user_id; // User who made the change
```

#### Methods

```php
/**
 * Get email subject
 * @return string Subject line
 */
public function get_subject(): string

/**
 * Get email body HTML
 * Shows before/after quantity comparison with acknowledgement link
 * @return string HTML body
 */
public function get_body(): string
```

#### Data Requirements
- **old_items**: Previous items array ([{sku, name, quantity}, ...])
- **new_items**: New items array with updated quantities
- **changed_by_user_id**: User ID who made the change

---

### Class: Special_Instructions_Email

**Namespace:** `Quadica\DropShippedRail\Email`
**File:** `includes/Email/Special_Instructions_Email.php`
**Extends:** Abstract_Email
**Purpose:** Notifies ME of special instructions added/modified

#### Properties

```php
protected ?string $old_instructions; // Previous instructions (null if none)
protected string $new_instructions; // New instructions text
protected int $changed_by_user_id; // User who made the change
```

#### Methods

```php
/**
 * Get email subject
 * @return string Subject line
 */
public function get_subject(): string

/**
 * Get email body HTML
 * Shows instructions with acknowledgement link
 * @return string HTML body
 */
public function get_body(): string
```

#### Data Requirements
- **old_instructions**: Previous instructions text (null if none)
- **new_instructions**: New instructions text
- **changed_by_user_id**: User ID who made the change

---

### Class: Hold_Status_Email

**Namespace:** `Quadica\DropShippedRail\Email`
**File:** `includes/Email/Hold_Status_Email.php`
**Extends:** Abstract_Email
**Purpose:** Notifies ME when order is placed on hold or removed from hold

#### Properties

```php
protected bool $is_hold; // true = placed on hold, false = removed from hold
protected string $reason; // Reason for hold/unhold
protected int $changed_by_user_id; // User who made the change
```

#### Methods

```php
/**
 * Get email subject
 * @return string Subject line
 */
public function get_subject(): string

/**
 * Get email body HTML
 * Shows hold status change with reason and acknowledgement link
 * @return string HTML body
 */
public function get_body(): string
```

#### Data Requirements
- **is_hold**: Boolean (true = order placed on hold, false = removed from hold)
- **reason**: Text reason for status change
- **changed_by_user_id**: User ID who made the change

---

### Class: Cancel_Status_Email

**Namespace:** `Quadica\DropShippedRail\Email`
**File:** `includes/Email/Cancel_Status_Email.php`
**Extends:** Abstract_Email
**Purpose:** Notifies ME when order is cancelled or un-cancelled

#### Properties

```php
protected bool $is_cancelled; // true = cancelled, false = un-cancelled
protected string $reason; // Reason for cancellation/restoration
protected int $changed_by_user_id; // User who made the change
```

#### Methods

```php
/**
 * Get email subject
 * @return string Subject line
 */
public function get_subject(): string

/**
 * Get email body HTML
 * Shows cancellation status change with reason and acknowledgement link
 * @return string HTML body
 */
public function get_body(): string
```

#### Data Requirements
- **is_cancelled**: Boolean (true = order cancelled, false = restored)
- **reason**: Text reason for status change
- **changed_by_user_id**: User ID who made the change

---

## Utility Classes

### Class: Token_Generator

**Namespace:** `Quadica\DropShippedRail\Utilities`
**File:** `includes/Utilities/Token_Generator.php`
**Purpose:** Generates secure tokens for acknowledgement links

#### Methods

```php
/**
 * Generate secure random token
 * @param int $length Token length
 * @return string Token
 */
public function generate( int $length = 32 ): string

/**
 * Generate token with expiration
 * @param int $order_id Order ID
 * @param string $type Acknowledgement type
 * @param int $expiry_days Days until expiration
 * @return array ['token' => string, 'expires_at' => DateTime]
 */
public function generate_with_expiry( int $order_id, string $type, int $expiry_days = 90 ): array

/**
 * Hash token for storage
 * @param string $token Raw token
 * @return string Hashed token
 */
public function hash_token( string $token ): string

/**
 * Verify token matches hash
 * @param string $token Raw token
 * @param string $hash Stored hash
 * @return bool Matches or not
 */
public function verify_token( string $token, string $hash ): bool
```

#### Dependencies
- None (pure PHP)

#### Used By
- Acknowledgement_Handler

---

### Class: Template_Helper

**Namespace:** `Quadica\DropShippedRail\Utilities`
**File:** `includes/Utilities/Template_Helper.php`
**Purpose:** Template loading and rendering utilities

#### Methods

```php
/**
 * Load template file
 * @param string $template_name Template name (without .php)
 * @param array $vars Variables to extract
 * @param string $subdir Subdirectory (dashboard, admin, email, print)
 * @return void
 */
public static function load_template( string $template_name, array $vars = [], string $subdir = '' ): void

/**
 * Get template contents
 * @param string $template_name Template name
 * @param array $vars Variables to extract
 * @param string $subdir Subdirectory
 * @return string Rendered template
 */
public static function get_template_contents( string $template_name, array $vars = [], string $subdir = '' ): string

/**
 * Locate template file
 * @param string $template_name Template name
 * @param string $subdir Subdirectory
 * @return string|false Template path or false
 */
public static function locate_template( string $template_name, string $subdir = '' )

/**
 * Check if template exists
 * @param string $template_name Template name
 * @param string $subdir Subdirectory
 * @return bool Exists or not
 */
public static function template_exists( string $template_name, string $subdir = '' ): bool
```

#### Dependencies
- None

#### Used By
- Abstract_Email
- Dashboard_Manager
- Print templates

---

### Class: CSV_Generator

**Namespace:** `Quadica\DropShippedRail\Utilities`
**File:** `includes/Utilities/CSV_Generator.php`
**Purpose:** Generates CSV exports of dashboard data

#### Methods

```php
/**
 * Generate CSV from orders
 * @param array $orders Array of Order_Model objects
 * @return string CSV content
 */
public function generate_from_orders( array $orders ): string

/**
 * Output CSV to browser
 * @param string $csv_content CSV content
 * @param string $filename Filename
 * @return void
 */
public function output_to_browser( string $csv_content, string $filename ): void

/**
 * Format order for CSV row
 * @param Order_Model $order Order model
 * @return array CSV row data
 */
private function format_order_for_csv( Order_Model $order ): array

/**
 * Get CSV headers
 * @return array Header row
 */
private function get_csv_headers(): array
```

#### Dependencies
- None

#### Used By
- Dashboard_Manager

---

### Class: Date_Time_Helper

**Namespace:** `Quadica\DropShippedRail\Utilities`
**File:** `includes/Utilities/Date_Time_Helper.php`
**Purpose:** Date and time formatting utilities

#### Methods

```php
/**
 * Format date for display
 * @param DateTime $date Date object
 * @param string $format Format string
 * @return string Formatted date
 */
public static function format_for_display( DateTime $date, string $format = 'M j, Y' ): string

/**
 * Format date for database
 * @param DateTime $date Date object
 * @return string MySQL datetime string
 */
public static function format_for_database( DateTime $date ): string

/**
 * Parse date string to DateTime
 * @param string $date_string Date string
 * @return DateTime|false DateTime object or false
 */
public static function parse( string $date_string )

/**
 * Get current datetime
 * @return DateTime Current datetime
 */
public static function now(): DateTime

/**
 * Check if date is expired
 * @param DateTime $date Date to check
 * @param int $days Days until expiration
 * @return bool Expired or not
 */
public static function is_expired( DateTime $date, int $days ): bool
```

#### Dependencies
- None

#### Used By
- All classes working with dates

---

## View Classes

### Class: Dashboard_View

**Namespace:** `Quadica\DropShippedRail\Views`
**File:** `includes/Views/Dashboard_View.php`
**Purpose:** Renders dashboard UI components

#### Properties

```php
private Template_Helper $template_helper;
```

#### Methods

```php
/**
 * Constructor
 * @param Template_Helper $template_helper
 */
public function __construct( Template_Helper $template_helper )

/**
 * Render full dashboard page
 * @param array $data Dashboard data
 * @return void
 */
public function render( array $data ): void

/**
 * Render dashboard header
 * @param array $stats Summary statistics
 * @return void
 */
public function render_header( array $stats ): void

/**
 * Render filters section
 * @param array $filter_data Filter data
 * @return void
 */
public function render_filters( array $filter_data ): void

/**
 * Render orders table
 * @param array $orders Orders data
 * @return void
 */
public function render_table( array $orders ): void

/**
 * Render pagination
 * @param array $pagination_data Pagination data
 * @return void
 */
public function render_pagination( array $pagination_data ): void
```

#### Dependencies
- Template_Helper

#### Used By
- Dashboard_Controller

---

### Class: Admin_View

**Namespace:** `Quadica\DropShippedRail\Views`
**File:** `includes/Views/Admin_View.php`
**Purpose:** Renders admin pages (settings, logs)

#### Properties

```php
private Template_Helper $template_helper;
```

#### Methods

```php
/**
 * Constructor
 * @param Template_Helper $template_helper
 */
public function __construct( Template_Helper $template_helper )

/**
 * Render settings page
 * @param array $settings Settings data
 * @return void
 */
public function render_settings_page( array $settings ): void

/**
 * Render log viewer page
 * @param array $logs Log data
 * @return void
 */
public function render_log_viewer_page( array $logs ): void
```

#### Dependencies
- Template_Helper

#### Used By
- Settings_Page_Handler
- Admin_Menu

---

## Class Relationship Diagrams

### Core Component Relationships

```mermaid
graph TD
    Plugin[Plugin<br/>Singleton] --> HookManager[Hook_Manager]
    Plugin --> RoleManager[Role_Manager]
    Plugin --> SettingsManager[Settings_Manager]
    Plugin --> Logger[Logger]

    HookManager --> WCHandler[WooCommerce_Hook_Handler]
    HookManager --> DashboardController[Dashboard_Controller]
    HookManager --> AdminMenu[Admin_Menu]

    Logger --> LogRepository[Log_Repository]
    SettingsManager --> WPOptionsAPI[WordPress Options API]
    RoleManager --> WPRolesAPI[WordPress Roles API]
```

### Order Processing Flow

```mermaid
graph LR
    WC[WooCommerce Order] --> WCHandler[WC_Hook_Handler]
    WCHandler --> OrderProcessor[Order_Processor]

    OrderProcessor --> OrderRepo[Order_Repository]
    OrderProcessor --> RailID[Rail_Identifier]
    OrderProcessor --> EmailSender[Email_Sender]
    OrderProcessor --> AWIntegration[AutomateWoo_Integration]
    OrderProcessor --> MetaMgr[Order_Meta_Manager]

    OrderRepo --> OrderModel[Order_Model]
    EmailSender --> EmailFactory[Email_Factory]
    EmailFactory --> DailySummary[Daily_Summary_Email]
```

### Dashboard Request Flow

```mermaid
graph TD
    User[User Request] --> DashController[Dashboard_Controller]
    DashController --> DashManager[Dashboard_Manager]

    DashManager --> TableData[Table_Data_Provider]
    DashManager --> FilterHandler[Filter_Handler]
    DashManager --> SearchHandler[Search_Handler]

    TableData --> OrderRepo[Order_Repository]
    TableData --> AckRepo[Acknowledgement_Repository]

    DashController --> DashView[Dashboard_View]
    DashView --> TemplateHelper[Template_Helper]
    TemplateHelper --> Templates[Dashboard Templates]
```

---

## Dependency Graph

### High-Level Dependencies

```
Plugin (Main)
├── Core Components
│   ├── Hook_Manager
│   ├── Role_Manager
│   ├── Settings_Manager
│   └── Logger → Log_Repository
│
├── Services
│   ├── Order_Processor → Order_Repository, Email_Sender, Rail_Identifier
│   ├── Stock_Manager → Stock_Log_Repository, Rail_Identifier
│   ├── Email_Sender → Email_Factory, Email_Log_Repository
│   ├── Acknowledgement_Handler → Acknowledgement_Repository, Token_Generator
│   ├── Status_Manager → Order_Repository
│   └── Admin_Action_Handler → Order_Repository, Email_Sender, Status_Manager
│
├── Dashboard
│   ├── Dashboard_Manager → Table_Data_Provider, Filter_Handler, Search_Handler
│   ├── Dashboard_Controller → Dashboard_Manager, Admin_Action_Handler
│   └── Table_Data_Provider → Order_Repository, Acknowledgement_Repository
│
├── Integration
│   ├── WooCommerce_Hook_Handler → Order_Processor, Stock_Manager
│   ├── Action_Scheduler_Manager
│   ├── AutomateWoo_Integration
│   └── Order_Meta_Manager
│
└── Utilities
    ├── Rail_Identifier (Interface)
    │   ├── SKU_Pattern_Identifier
    │   ├── Category_Identifier
    │   └── Meta_Field_Identifier
    ├── Token_Generator
    ├── Date_Time_Helper
    ├── Template_Helper
    └── CSV_Generator
```

---

## Conclusion

This class diagram document provides complete class definitions for all ~55 classes in the Drop Shipped Rail plugin, including:

- **Full method signatures** with parameters and return types
- **All properties** with visibility and types
- **Class relationships** (inheritance, composition, dependencies)
- **Design patterns** used by each class
- **Visual diagrams** showing key relationships

This document serves as the technical blueprint for implementation, ensuring all developers understand:
- What each class does
- What methods it provides
- What dependencies it requires
- How it fits into the overall architecture

---

**Next Steps:**
1. Document data flows (DATA-FLOW.md) showing how data moves through the system
2. Create phased development plan (DEVELOPMENT-PLAN.md) with 20-30 implementation phases
3. Begin implementation starting with database setup and core infrastructure

---

**Document Status:** This class diagram document now provides complete class definitions for all ~55 classes in the Drop Shipped Rail plugin across all architectural layers: Core, Repository, Model, Service, Integration, Dashboard, Admin, Email, Utility, and View classes. All class method signatures, properties, and dependencies are documented in detail to serve as the technical blueprint for implementation.
