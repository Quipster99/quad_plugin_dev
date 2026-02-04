# Session 013: Phone Orders BOM Integration Fix
- Date/Time: 2026-01-26 16:13
- Session Type(s): bugfix
- Primary Focus Area(s): backend

## Overview
This session focused on investigating and fixing a critical bug where BOM records were not being created when adding items to existing Process orders. The root cause was discovered to be the use of the Phone Orders for WooCommerce Pro plugin, which fires its own hooks that QPM was not listening to. The fix adds integration handlers for Phone Orders hooks.

## Changes Made
### Files Modified
- `/home/chris/Documents/Quadica Plugin Dev/QPM/wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Automation/OrderAutomation.php`: Added Phone Orders for WooCommerce Pro integration - two new hook registrations and handler methods
- `/home/chris/Documents/Quadica Plugin Dev/QPM/docs/testing/manual-test-bugs-2026-01-26.md`: Created new bug tracking document with root cause analysis

### Tasks Addressed
- `docs/testing/qpm-purchasing-module-tests.md` - Test Case 1.1: Create order with BOM, verify Required SKU creation - Bug investigation

### New Functionality Added
- **Phone Orders Hook Integration**: Added listeners for `wpo_order_created` and `wpo_order_updated` hooks fired by Phone Orders for WooCommerce Pro plugin
- **handle_phone_order_created()**: Handler for new orders created via Phone Orders admin interface. Checks if order is in 'process' status before generating BOMs.
- **handle_phone_order_updated()**: Handler for orders modified via Phone Orders. Uses existing signature comparison logic to detect actual line item changes before regenerating BOMs.

### Problems & Bugs Fixed
- **BUG-001: No Order BOM created when adding item to existing Process order**
  - **Initial hypothesis**: Missing `woocommerce_ajax_add_order_item_meta` hook
  - **Actual root cause**: Orders are created/modified using Phone Orders for WooCommerce Pro plugin which fires `wpo_order_created` and `wpo_order_updated` hooks instead of standard WooCommerce hooks
  - **Solution**: Added hook registrations in `register_hooks()` method and implemented two new handler methods that integrate with existing BOM generation flow

### Git Commits
Key commits from this session (newest first):
- `0ca92da` - Add Phone Orders for WooCommerce Pro integration for BOM generation
- `9b7b941` - Switch debug logging to WooCommerce logger
- `fc7018f` - Fix wrong hook name: woocommerce_save_order_items -> woocommerce_saved_order_items
- `2521221` - Fix debug logging to use uploads directory
- `1549ae6` - Add temporary debug logging for BOM generation investigation
- `196a446` - Fix BOM not created when adding items to existing Process orders

## Technical Decisions
- **Use existing signature comparison for updates**: The `handle_phone_order_updated()` method leverages the existing `should_skip_bom_processing()` logic to avoid regenerating BOMs when line items haven't actually changed. This prevents unnecessary BOM regeneration during order saves.
- **Maintain consistent hook priority**: Both Phone Orders hooks use priority 20, matching the existing WooCommerce hook registrations for consistency.
- **Temporary debug logging retained**: Debug logging using WooCommerce logger (`wc_get_logger()`) is still in place to verify the fix works in production. Should be removed once confirmed working.

## Current State
The OrderAutomation class now listens to four event sources for BOM generation:
1. Standard WooCommerce hooks (new orders, order items saved, status changes)
2. Order item deletion hook
3. **NEW: Phone Orders `wpo_order_created` hook** - Triggers BOM generation for new orders created via Phone Orders admin interface
4. **NEW: Phone Orders `wpo_order_updated` hook** - Triggers BOM generation for modified orders via Phone Orders admin interface

Both new handlers check if the order is in 'process' status before processing, maintaining the existing behavior where only orders released for production generate BOMs.

## Next Steps
### Immediate Tasks
- [ ] User to test the fix by adding items to existing Process orders via Phone Orders
- [ ] Verify BOMs are created correctly for new items
- [ ] Continue manual testing and document any additional bugs found
- [ ] Remove debug logging once fix is confirmed working (search for `debug_log` method calls)

### Known Issues
- **Debug logging in production**: Temporary debug logging statements remain in the codebase. These write to WooCommerce logs (`wc_get_logger()` with source 'qpm-bom-debug') and should be removed after confirming the fix works.

## Notes for Next Session
- Phone Orders for WooCommerce Pro plugin location: `wp-content/plugins/phone-orders-for-woocommerce-pro`
- Phone Orders hooks are defined in: `pro_version/classes/tabs/class-wc-phone-orders-add-order-page-pro.php`
- Hook signatures:
  - `do_action('wpo_order_created', wc_get_order($order_id), $cart)` - first param is WC_Order, second is cart array
  - `do_action('wpo_order_updated', wc_get_order($order_id), $cart)` - first param is WC_Order, second is cart array
- If additional Phone Orders hooks need to be integrated, check the plugin's `class-wc-phone-orders-add-order-page-pro.php` file for available actions
