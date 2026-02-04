# QPM BOM Module Test Cases

**Date:** 2026-01-22
**Version:** 1.0
**Purpose:** Comprehensive test suite for Order BOM generation, completion tracking, template promotion, and notifications

## Prerequisites

- WP-CLI access to staging site via SSH
- Plugin `quadica-purchasing-management` activated
- ACF Pro plugin active
- Test orders in `wc-process` status (e.g., 283873, 283862, 283853)

## Test Data Setup

Find orders in Process status (BOM generation triggers on this status):
```bash
wp --path=PATH db query "SELECT ID, post_status FROM lw_posts WHERE post_type='shop_order' AND post_status='wc-process' ORDER BY ID DESC LIMIT 5"
```

Find existing Order BOMs:
```bash
wp --path=PATH db query "SELECT p.ID, pm.meta_value as sku FROM lw_posts p JOIN lw_postmeta pm ON p.ID=pm.post_id WHERE p.post_type='quad_order_bom' AND pm.meta_key='sku' AND p.post_status='publish' ORDER BY p.ID DESC LIMIT 10"
```

Find BOM Templates:
```bash
wp --path=PATH db query "SELECT p.ID, pm.meta_value as sku FROM lw_posts p JOIN lw_postmeta pm ON p.ID=pm.post_id WHERE p.post_type='quad_bom_template' AND pm.meta_key='sku' AND p.post_status='publish' LIMIT 10"
```

**Sample Test Data (from staging):**
- Orders in Process: 283873, 283862, 283858, 283853, 283849
- Order BOMs: 283880 (SM-01-K7), 283866 (020824-1), 283859 (SP-03-T1)
- BOM Templates: LINK-74356, LINK-95406, SP-03-L1L1A5, SZ-04-M6H6M6H6
- LED Module products: STAR-493845, NORD-17051, SZ-03-H9

---

## 1. BOM Generation Tests

### Test 1.1: Automatic BOM Generation on Order Status Change

**Objective:** Verify BOMs are automatically created when an order transitions to Process status

**Steps:**
1. Create a new order with an LED Module product (e.g., SKU: SP-01-W5)
2. Set order status to `on-hold`
3. Change order status to `process`
4. Navigate to Order BOMs list (QPM > Order BOMs)

**Expected Results:**
- New Order BOM created for the order
- BOM linked to correct order ID and order item ID
- BOM SKU matches product SKU
- If BOM template exists, component data is copied

### Test 1.2: BOM Generation with Template Copy

**Objective:** Verify BOM generation uses template when available

**Steps:**
1. Find a product SKU with an existing BOM template (e.g., SP-03-L1L1A5)
2. Create order with that product
3. Set order status to `process`
4. Open the generated Order BOM

**Expected Results:**
- Order BOM has `_is_incomplete` = 0 (complete)
- Non-LED components copied from template
- LEDs and positions copied from template
- Strategy recorded as `template_copy`

### Test 1.3: BOM Generation without Template (Placeholder)

**Objective:** Verify placeholder BOM is created when no template exists

**Steps:**
1. Create order with product that has no BOM template
2. Set order status to `process`
3. Open the generated Order BOM

**Expected Results:**
- Order BOM has `_is_incomplete` = 1 (incomplete)
- Strategy recorded as `placeholder`
- Non-LED components and LEDs arrays are empty
- Incomplete BOM badge count increases

### Test 1.4: BOM Generation Skipped for Non-Module Products

**Objective:** Verify BOM is NOT generated for products without LED Module type

**Steps:**
1. Find a product with `product_type` = 'LED' or 'LED Driver' (not 'LED Module')
2. Create order with that product
3. Set order status to `process`

**Expected Results:**
- No Order BOM created for that line item
- Order processes normally without BOM

### Test 1.5: Multiple Line Items Generate Multiple BOMs

**Objective:** Verify each eligible line item gets its own BOM

**Steps:**
1. Create order with 3 different LED Module products
2. Set order status to `process`

**Expected Results:**
- 3 separate Order BOMs created
- Each BOM linked to correct order_item_id
- Each BOM has correct SKU

---

## 2. BOM Completion Tests

### Test 2.1: Automatic Completion Status Calculation

**Objective:** Verify completion status is calculated from content

**Steps:**
1. Open an incomplete Order BOM (e.g., ID: find via query above)
2. Add at least 1 non-LED component (component_sku, qty)
3. Add at least 1 LED (led_sku, position)
4. Save the BOM

**Expected Results:**
- `_is_incomplete` meta changes from 1 to 0
- Incomplete BOM badge count decreases
- No manual toggle required

### Test 2.2: BOM Marked Incomplete When Missing Components

**Objective:** Verify BOM stays incomplete without components

**Steps:**
1. Open a BOM with components
2. Remove all non-LED components (set repeater to 0 rows)
3. Keep at least one LED
4. Save the BOM

**Expected Results:**
- `_is_incomplete` meta = 1
- BOM appears in incomplete filter

### Test 2.3: BOM Marked Incomplete When Missing LEDs

**Objective:** Verify BOM stays incomplete without LEDs

**Steps:**
1. Open a BOM with LEDs
2. Remove all LEDs (set repeater to 0 rows)
3. Keep at least one component
4. Save the BOM

**Expected Results:**
- `_is_incomplete` meta = 1
- BOM appears in incomplete filter

### Test 2.4: Empty BOM Marked Incomplete

**Objective:** Verify BOM with 0 components AND 0 LEDs is incomplete

**Steps:**
1. Open any Order BOM
2. Remove ALL non-LED components
3. Remove ALL LEDs
4. Save the BOM

**Expected Results:**
- `_is_incomplete` meta = 1
- Admin can clearly see BOM needs attention

---

## 3. Template Promotion Tests

### Test 3.1: Update Default BOM Toggle Creates Template

**Objective:** Verify "Update Default BOM" creates new template from Order BOM

**Steps:**
1. Open an Order BOM with components and LEDs (e.g., 283880 - SM-01-K7)
2. Toggle "Update Default BOM" to Yes
3. Save the BOM
4. Navigate to BOM Templates list

**Expected Results:**
- New BOM Template created (or existing one updated)
- Template SKU matches Order BOM SKU
- Template has copied components and LEDs
- Toggle auto-resets to No after save

### Test 3.2: Template Update Overwrites Existing

**Objective:** Verify updating existing template works correctly

**Steps:**
1. Open Order BOM for SKU with existing template
2. Modify some component quantities
3. Toggle "Update Default BOM" to Yes
4. Save
5. Open the BOM Template

**Expected Results:**
- Template updated with new values
- No duplicate template created

---

## 4. Notification Tests

### Test 4.1: Email Notification on Incomplete BOM Creation

**Objective:** Verify email sent when incomplete BOM is created

**Steps:**
1. Ensure email notifications enabled in QPM settings
2. Create order with product that has no template
3. Set order status to `process`
4. Check mail log or inbox

**Expected Results:**
- Email sent with BOM review alert
- Email contains order number and SKU
- Link to edit BOM included

### Test 4.2: Slack Notification on Incomplete BOM

**Objective:** Verify Slack alert for incomplete BOM creation

**Steps:**
1. Ensure Slack webhook configured
2. Create order with placeholder BOM trigger
3. Check Slack channel

**Expected Results:**
- Slack message posted
- Contains order number, SKU, customer name
- Action link to edit BOM

### Test 4.3: Notification Deduplication

**Objective:** Verify duplicate notifications are prevented

**Steps:**
1. Create order that generates incomplete BOM
2. Observe notification
3. Edit and save the BOM (without completing it)
4. Check for duplicate notification

**Expected Results:**
- Only one notification sent per BOM creation
- Re-saves don't trigger duplicate alerts

---

## 5. BOM Deletion Tests

### Test 5.1: BOM Deleted When Order Item Removed

**Objective:** Verify BOM is trashed when order line item is deleted

**Steps:**
1. Find order with generated BOM
2. Edit order in WooCommerce
3. Remove the line item that has a BOM
4. Save order

**Expected Results:**
- Associated Order BOM moved to trash
- No orphan BOMs remain

### Test 5.2: BOMs Preserved When Order Status Changes

**Objective:** Verify BOMs are NOT deleted when order changes status

**Steps:**
1. Find order in Process with BOMs
2. Change status to `on-hold`
3. Check Order BOMs

**Expected Results:**
- BOMs remain (not deleted)
- Demand tracking updated separately
- BOMs available if order returns to Process

---

## 6. Cache and Badge Tests

### Test 6.1: Incomplete BOM Badge Count Accuracy

**Objective:** Verify admin menu badge shows correct incomplete count

**Steps:**
1. Query actual incomplete count:
```bash
wp --path=PATH db query "SELECT COUNT(*) FROM lw_posts p JOIN lw_postmeta pm ON p.ID=pm.post_id WHERE p.post_type='quad_order_bom' AND p.post_status='publish' AND pm.meta_key='_is_incomplete' AND pm.meta_value='1'"
```
2. Check QPM menu in admin
3. Compare badge number with query result

**Expected Results:**
- Badge count matches database query
- Count updates when BOMs change status

### Test 6.2: Cache Invalidation on BOM Update

**Objective:** Verify badge cache updates when BOM completion changes

**Steps:**
1. Note current badge count
2. Complete an incomplete BOM
3. Refresh page
4. Check badge count

**Expected Results:**
- Badge count decreased by 1
- No manual cache clear required

---

## Verification Queries

```sql
-- Count incomplete Order BOMs
SELECT COUNT(*) as incomplete_count
FROM lw_posts p
JOIN lw_postmeta pm ON p.ID = pm.post_id
WHERE p.post_type = 'quad_order_bom'
  AND p.post_status = 'publish'
  AND pm.meta_key = '_is_incomplete'
  AND pm.meta_value = '1';

-- Find BOMs for specific order
SELECT p.ID, pm.meta_value as sku, pm2.meta_value as order_id
FROM lw_posts p
JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'sku'
JOIN lw_postmeta pm2 ON p.ID = pm2.post_id AND pm2.meta_key = '_order_id'
WHERE p.post_type = 'quad_order_bom'
  AND p.post_status = 'publish'
  AND pm2.meta_value = '283873';

-- Check BOM template exists for SKU
SELECT p.ID, pm.meta_value as sku
FROM lw_posts p
JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'sku'
WHERE p.post_type = 'quad_bom_template'
  AND p.post_status = 'publish'
  AND pm.meta_value = 'SP-03-T1';
```

---

## Success Criteria

- All BOM generation scenarios produce expected results
- Completion status automatically calculated from content (no manual toggle)
- Template promotion creates/updates templates correctly
- Notifications sent without duplicates
- Badge counts accurate and update on changes
- BOMs preserved when order status changes (not deleted)
