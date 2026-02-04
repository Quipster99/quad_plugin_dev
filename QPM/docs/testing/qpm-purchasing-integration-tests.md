# QPM Purchasing Integration Tests

**Date:** 2026-01-27
**Version:** 1.0
**Purpose:** Comprehensive end-to-end integration tests for the complete purchasing workflow

## Overview

These tests verify the complete purchasing flow from order placement through PO generation:

1. **Order → BOM**: LED module orders create BOMs
2. **BOM → Required SKU**: BOM components flow to Required SKU backlog
3. **Required SKU → PO Candidate**: Reorder assessment creates candidates
4. **PO Candidate → PO**: Candidates with vendor/quantity become POs

## Prerequisites

1. WooCommerce active with orders enabled
2. QPM plugin active (`quadica-purchasing-management`)
3. SSH access to staging site
4. Products with `product_type` metadata (led_module, resold, etc.)
5. Products with stock management metadata (stock_alert, preferred_stock, order_increment)

## Test Files

### 1. test-purchasing-flow-e2e.php

**Location:** `wp-content/plugins/quadica-purchasing-management/tests/integration/test-purchasing-flow-e2e.php`

**Run:**
```bash
ssh -p 25730 luxeonstarleds@34.71.83.227 \
  'wp --path=/www/luxeonstarleds_546/public eval-file \
   /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/integration/test-purchasing-flow-e2e.php'
```

**Tests:**
| # | Test Name | Description |
|---|-----------|-------------|
| 1 | LED Module Order Creates BOM | Orders with led_module products generate BOMs |
| 2 | BOM Components to Required SKUs | BOM components appear in Required SKU backlog |
| 3 | Reorder Assessment Calculations | Metrics match product metadata |
| 4 | PO Candidate Data Integrity | Candidates have vendor, reorder_qty, etc. |
| 5 | Resold Product to Required SKU | Non-BOM products go directly to backlog |
| 6 | Currently On Order Calculation | ActivePOQuantityCache tracks PO quantities |
| 7 | Zero Demand Stock-Level Reorder | ASTA-20G case - low stock triggers reorder |
| 8 | Order Cancellation Cleanup | Cancelled orders remove BOMs |

### 2. test-reorder-calculation-verification.php

**Location:** `wp-content/plugins/quadica-purchasing-management/tests/integration/test-reorder-calculation-verification.php`

**Run:**
```bash
ssh -p 25730 luxeonstarleds@34.71.83.227 \
  'wp --path=/www/luxeonstarleds_546/public eval-file \
   /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/integration/test-reorder-calculation-verification.php'
```

**Tests:**
| # | Test Case | Description |
|---|-----------|-------------|
| 1 | SKU with Order Demand | Tests os > 0 condition (LXM3-PD01, LXZ1-5770) |
| 2 | SKU with Zero Demand | Tests stock-level reorder (ASTA-20G) |
| 3 | SKU with Active POs | Tests co > 0 from ActivePOQuantityCache |
| 4 | Edge Cases | Negative/zero metadata values |

## Reorder Formula

The system uses this formula to determine if reorder is needed:

```
Metrics:
  ls = stock_alert (low stock threshold)
  pl = preferred_stock (target stock level)
  in = order_increment (minimum order quantity)
  ss = physical bin count (WC stock + allocations)
  co = currently on order (from active POs)
  os = outstanding demand (from Required SKUs)

Conditions:
  condition1 = (ss + co - os) <= ls
  condition2 = (ss <= ls) || (os > 0)

Calculation:
  IF condition1 AND condition2:
    reorder_raw = max(0, pl - (ss + co) + os)
    recommended_qty = ceil(reorder_raw / in) * in
    needs_reorder = recommended_qty > 0
```

### Example: ASTA-20G (Zero Demand Reorder)

| Metric | Value | Source |
|--------|-------|--------|
| ls | 15 | Product meta: stock_alert |
| pl | 10 | Product meta: preferred_stock |
| in | 25 | Product meta: order_increment |
| ss | 2 | WC stock quantity |
| co | 0 | No active POs |
| os | 0 | No order demand |

**Calculation:**
- condition1: (2 + 0 - 0) <= 15 = 2 <= 15 = **TRUE**
- condition2: (2 <= 15) || (0 > 0) = TRUE || FALSE = **TRUE**
- reorder_raw: max(0, 10 - (2 + 0) + 0) = 8
- recommended_qty: ceil(8 / 25) * 25 = **25**

**Result:** needs_reorder = YES, quantity = 25

## Test Data Reference

### Products by Type

| Type | Example SKUs | Creates BOM |
|------|--------------|-------------|
| led_module | SR-08-M0090, SP-03-A5 | Yes |
| color_mixer | (varies) | Yes |
| special_order | JUMP-19435, CUBE-52284 | Yes |
| resold | 10193, 10194, LPD100-30B | No |

### SKUs with Known Reorder Needs

| SKU | Required Qty | Reorder Qty | Vendor |
|-----|-------------|-------------|--------|
| 141-180 | 5,000 | 5,500 | WPG |
| L1C2-PCA1000000000 | 355 | 255 | Future Electronics |
| LXM3-PD01 | 310 | (calculated) | Mouser |
| LXML-PWC2 | 251 | 284 | Future Electronics |
| LXZ1-5770 | 100 | 100 | DigiKey |
| ASTA-20G | 0 | 25 | Arctic Silver |

### Active PO Statuses

The `ActivePOQuantityCache` tracks quantities from POs with these statuses:
- `outstanding`
- `partially_received`
- `generated`

## Verification Queries

### Check Required SKU Quantities
```sql
SELECT p.post_title as sku, pm.meta_value as qty
FROM lw_posts p
JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = '_qpm_required_quantity'
WHERE p.post_type = 'quad_required_sku' AND p.post_status = 'publish'
AND CAST(pm.meta_value AS UNSIGNED) > 0
ORDER BY CAST(pm.meta_value AS UNSIGNED) DESC
LIMIT 20;
```

### Check PO Candidate Assessment Data
```sql
SELECT pm1.meta_value as sku, pm2.meta_value as reorder_qty,
       pm3.meta_value as assessment
FROM lw_posts p
JOIN lw_postmeta pm1 ON p.ID = pm1.post_id AND pm1.meta_key = 'our_sku'
LEFT JOIN lw_postmeta pm2 ON p.ID = pm2.post_id AND pm2.meta_key = 'reorder_qty'
LEFT JOIN lw_postmeta pm3 ON p.ID = pm3.post_id AND pm3.meta_key = '_qpm_candidate_assessment'
WHERE p.post_type = 'quad_po_candidate' AND p.post_status = 'publish'
ORDER BY p.ID DESC LIMIT 10;
```

### Check Active PO SKU Quantities
```sql
SELECT pm1.meta_value as po_number, pm2.meta_value as status, pm3.meta_value as skus
FROM lw_posts p
JOIN lw_postmeta pm1 ON p.ID = pm1.post_id AND pm1.meta_key = 'po'
JOIN lw_postmeta pm2 ON p.ID = pm2.post_id AND pm2.meta_key = 'status'
LEFT JOIN lw_postmeta pm3 ON p.ID = pm3.post_id AND pm3.meta_key = 'skus'
WHERE p.post_type = 'quad_purchase_order' AND p.post_status = 'publish'
AND pm2.meta_value IN ('outstanding', 'partially_received', 'generated')
ORDER BY p.ID DESC;
```

## Troubleshooting

### Issue: BOM Not Created for Order

**Symptoms:** Order in 'process' status but no quad_order_bom post created

**Check:**
1. Product has `product_type` in ['led_module', 'color_mixer', 'special_order']
2. Order status is 'process' (not 'processing')
3. BOM hooks are registered: `do_action('quadica_order_status_changed')`

### Issue: Required SKU Quantity Wrong

**Symptoms:** Required SKU quantity doesn't match expected from BOM

**Check:**
1. BOM components are populated (non_led_components, leds_and_positions)
2. `quadica_bom_modified` action is firing
3. RequiredSkuManager hooks are registered

### Issue: PO Candidate Missing for Low Stock Item

**Symptoms:** Product has low stock but no candidate created

**Check:**
1. SKU exists in Required SKU backlog (quad_required_sku CPT)
2. Product has stock_alert, preferred_stock metadata
3. `filter_zero_qty_candidates` function was removed (Session 15 fix)

### Issue: Currently On Order Not Updating

**Symptoms:** PO exists but co metric shows 0

**Check:**
1. PO status is in active list: `['outstanding', 'partially_received', 'generated']`
2. ActivePOQuantityCache is being refreshed
3. SKUs repeater on PO has `our_sku` field populated

## Success Criteria

- [ ] All 8 E2E tests pass
- [ ] Reorder formula calculations match expected values
- [ ] Zero-demand stock reorders work (ASTA-20G case)
- [ ] BOM components correctly populate Required SKUs
- [ ] PO Candidates have valid vendor and quantity data
- [ ] Order cancellation properly cleans up BOMs
