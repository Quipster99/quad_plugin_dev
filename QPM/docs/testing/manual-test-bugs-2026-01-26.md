# Manual Testing Bug Report - 2026-01-26

**Tester:** Chris
**Testing Context:** QPM Purchasing Module - Manual UI Tests
**Related Test Cases:** `docs/testing/qpm-purchasing-module-tests.md`

---

## Bug Summary

| ID | Title | Severity | Status | Test Case |
|----|-------|----------|--------|-----------|
| BUG-001 | No Order BOM created when adding item to existing Process order | High | Open | 1.1 |

---

## Bug Details

### BUG-001: No Order BOM created when adding item to existing Process order

**Severity:** High
**Test Case:** 1.1 - Create order with BOM, verify Required SKU creation
**Status:** Open

**Description:**
When adding a new line item to an existing WooCommerce order that already has status "Process", no Order BOM is generated for the new item.

**Steps to Reproduce:**
1. Open an existing order with status "Process"
2. Add a new line item (product with BOM components)
3. Save/Update the order
4. Check for Order BOM creation

**Expected Behavior:**
A new Order BOM (`quad_order_bom` post) should be created for the newly added line item, linked to the order via `_qpm_order_id` and `_qpm_item_id` meta.

**Actual Behavior:**
No Order BOM is created for the new line item.

**Screenshots/Evidence:**
-

**Additional Notes:**
- Recent commit 196a446 ("Fix BOM not created when adding items to existing Process orders") attempted to address this issue but only fixed the gating logic

**Root Cause Analysis:**
- Orders are created/modified using **Phone Orders for WooCommerce Pro** plugin
- Phone Orders fires its own hooks, NOT standard WooCommerce hooks:
  - `wpo_order_created` - when new order is created via Phone Orders
  - `wpo_order_updated` - when existing order is modified via Phone Orders
- `OrderAutomation.php` only listens to standard WooCommerce hooks:
  - `woocommerce_new_order`
  - `woocommerce_saved_order_items`
  - `woocommerce_order_status_changed`
  - `woocommerce_before_delete_order_item`
- **QPM has NO integration with Phone Orders hooks**

**Fix Required:**
Add hook registrations in `OrderAutomation::register_hooks()`:
```php
// Phone Orders for WooCommerce Pro integration
add_action('wpo_order_created', [$this, 'handle_phone_order_created'], 20, 2);
add_action('wpo_order_updated', [$this, 'handle_phone_order_updated'], 20, 2);
```

Hook signatures from Phone Orders plugin:
- `do_action('wpo_order_created', wc_get_order($order_id), $cart)`
- `do_action('wpo_order_updated', wc_get_order($order_id), $cart)`

**Implementation Notes:**
- `handle_phone_order_created`: Check if order status is "process", if so generate BOMs for all eligible items
- `handle_phone_order_updated`: Check if order status is "process", compare items to existing BOMs, generate BOMs for new items

**Source Files:**
- Phone Orders hooks defined in: `wp-content/plugins/phone-orders-for-woocommerce-pro/pro_version/classes/tabs/class-wc-phone-orders-add-order-page-pro.php`

---

<!-- Copy template below for additional bugs -->

<!--
### BUG-XXX: [Title]

**Severity:** Critical / High / Medium / Low
**Test Case:**
**Status:** Open

**Description:**


**Steps to Reproduce:**
1.
2.
3.

**Expected Behavior:**


**Actual Behavior:**


**Screenshots/Evidence:**
-

**Additional Notes:**
-

---
-->
