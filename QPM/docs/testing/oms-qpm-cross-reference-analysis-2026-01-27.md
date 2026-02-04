# OMS vs QPM Cross-Reference Analysis

**Date:** 2026-01-27
**Environment:** Live site (luxeonstar.com)
**Purpose:** Investigate why items with OMS outstanding quantities are missing from QPM PO Candidates

---

## Executive Summary

The OMS (Order Management System) and QPM (Quadica Purchasing Management) track different metrics:

| System | Measures | Source |
|--------|----------|--------|
| OMS | Items ordered but not yet received | Historical PO data |
| QPM | Items that need to be ordered | Current demand + stock assessment |

**Key Finding:** Items appearing in OMS outstanding POs may not appear in QPM candidates because QPM generates candidates based on **current order demand** and **stock level assessment**, not historical PO status.

---

## Data Summary

### OMS Statistics

| Metric | Count |
|--------|-------|
| Total POs | 3,027 |
| Outstanding POs | 24 |
| Received POs | 3,001 |
| Cancelled POs | 1 |
| Data Error ("Receoved") | 1 |

### QPM Statistics

| Metric | Count |
|--------|-------|
| PO Candidates (published) | 8 |
| Required SKUs with demand > 0 | 30+ |
| Purchase Orders | 14 |

---

## OMS Outstanding Items

Items with outstanding quantities on OMS Purchase Orders (status = "Outstanding"):

| SKU | Description | Ordered | Received | Outstanding | PO# | Vendor |
|-----|-------------|---------|----------|-------------|-----|--------|
| 141-180 | Polymer Optics 6° 15mm Optic | 5,200 | 0 | 5,200 | 50294 | WPG |
| SP-03A | (component) | 3,000 | 0 | 3,000 | 50316 | ADURA LED Solutions |
| L1C2-PCA1000000000 | PC Amber Luxeon C ES LEDs | 1,000 | 0 | 1,000 | 50297 | Future Electronics |
| SZ-04a | SABER 2 Z4 20mm Square Array | 400 | 0 | 400 | 50308 | JLCPCB |
| LINKA | LINK - LUXEON Z 20mm Star Base | 160 | 0 | 160 | 50320 | JLCPCB |
| 22N-1364 | CORSTAT Large Foldpack | 100 | 0 | 100 | 50304 | Conductive Containers |
| LXM5-PD01 | Red (627nm) LUXEON Rebel LED | 100 | 0 | 100 | 50325 | DigiKey |
| LXM5-PH01 | Red-Orange (617nm) LUXEON Rebel LED | 100 | 0 | 100 | 50325 | DigiKey |
| LXML-PWC1-0120 | Cool White (6500K) LUXEON Rebel LED | 100 | 0 | 100 | 50325 | DigiKey |
| 3021-D-E-700 | 700mA BuckPuck DC Driver | 25 | 0 | 25 | 50310 | Led Dynamics |
| A009-D-V-1400 | 1400mA Dimmable BuckBlock Driver | 10 | 0 | 10 | 50310 | Led Dynamics |
| 264 | Polymer Optics 12° 39mm Optic | 5 | 0 | 5 | 50323 | WPG |
| A-0200-14 | (unknown) | 2 | 0 | 2 | 50321 | (none) |
| Screen Machine | Solder Paste Screening Machine | 2 | 0 | 2 | 49845 | (none) |
| INK-VARNISH | Mutoh OEM UV-LED Varnish | 1 | 0 | 1 | 50309 | CSS |
| ink-yellow | Mutoh OEM UV-LED Yellow | 1 | 0 | 1 | 50305 | CSS |

**Total: 16 SKUs with 10,306 units outstanding**

---

## Cross-Reference Analysis

### Comparison: OMS Outstanding vs QPM

| SKU | OMS Outstanding | Required SKU Qty | In QPM Candidates? | Reason |
|-----|-----------------|------------------|-------------------|--------|
| 141-180 | 5,200 | 5,000 | ✅ YES | Matched |
| SP-03A | 3,000 | 54 | ❌ NO | Product is PRIVATE |
| L1C2-PCA1000000000 | 1,000 | 355 | ✅ YES | Matched |
| SZ-04a | 400 | 0 | ❌ NO | Zero demand |
| LINKA | 160 | 18 | ❌ NO | product_type = 'component' |
| LXM5-PH01 | 100 | 18 | ❌ NO | Product is PRIVATE |
| 22N-1364 | 100 | 0 | ❌ NO | Zero demand |
| LXM5-PD01 | 100 | 18 | ❌ NO | Product is PRIVATE |
| LXML-PWC1-0120 | 100 | 175 | ❌ NO | Product is PRIVATE |
| 3021-D-E-700 | 25 | 0 | ❌ NO | Zero demand |
| A009-D-V-1400 | 10 | 4 | ❌ NO | Assessment filtered |
| 264 | 5 | 0 | ❌ NO | Zero demand |
| Screen Machine | 2 | N/A | ❌ NO | No WC product |
| A-0200-14 | 2 | N/A | ❌ NO | No WC product |
| ink-yellow | 1 | 0 | ❌ NO | Zero demand |
| INK-VARNISH | 1 | 0 | ❌ NO | Zero demand |

---

## Why Items Are Missing from QPM Candidates

### 1. Product Status = PRIVATE (4 items)

**Affected SKUs:** SP-03A, LXM5-PD01, LXM5-PH01, LXML-PWC1-0120

**Issue:** The `ReorderAssessmentService` only queries products with `post_status = 'publish'`. Products set to "private" in WooCommerce are invisible to the assessment engine.

**Impact:** These items have Required SKU demand (18-175 units) but cannot become PO candidates.

**Recommendation:** Review why these products are private. If they should be orderable, change status to "publish" or modify the assessment query to include private products.

### 2. Zero Required Quantity (6 items)

**Affected SKUs:** SZ-04a, 22N-1364, 3021-D-E-700, 264, ink-yellow, INK-VARNISH

**Issue:** The Required SKU backlog shows `quantity = 0` for these items. QPM only generates candidates for items with current demand.

**Explanation:** OMS outstanding quantities represent historical orders not yet received. If current customer orders don't require these items, they won't appear in QPM candidates even though they're "on order" in OMS.

**This is expected behavior** - QPM manages current demand, not historical PO fulfillment.

### 3. No WooCommerce Product (2 items)

**Affected SKUs:** Screen Machine, A-0200-14

**Issue:** These SKUs exist in OMS but have no corresponding WooCommerce product record.

**Impact:** Cannot assess reorder needs without product data (stock levels, thresholds, etc.).

**Recommendation:** Create WooCommerce products for these items if they should be managed through QPM.

### 4. Product Type Filtering (1 item)

**Affected SKU:** LINKa (product_type = 'component')

**Issue:** The `ReorderAssessmentService` may filter certain product types based on business rules.

**Note:** Components used in LED module assembly may have different ordering workflows.

### 5. Assessment Conditions Not Met (1 item)

**Affected SKU:** A009-D-V-1400

**Details:**
- Required qty: 4
- Current stock: -1
- Product type: 'resold'
- Stock alert: 2
- Preferred stock: 5

**Issue:** The reorder assessment formula considers stock + currently_on_order vs thresholds. This item may not meet the conditions to trigger a candidate.

---

## QPM Candidate Generation Logic

The `ReorderAssessmentService` uses this formula to determine if a product needs reordering:

```
Condition 1: (stock + currently_on_order - required_qty) <= stock_alert
Condition 2: (stock <= stock_alert) OR (required_qty > 0)

If BOTH conditions are true:
  reorder_qty = preferred_stock - (stock + currently_on_order) + required_qty
  Round to order_increment
```

Items only become candidates if:
1. They have a **published** WooCommerce product
2. The product type is NOT 'led_module' or 'laser_cut' (assembled products)
3. The assessment conditions are met
4. The recommended reorder quantity is > 0

---

## Recommendations

### Immediate Actions

1. **Review PRIVATE products** - Determine if SP-03A, LXM5-PD01, LXM5-PH01, LXML-PWC1-0120 should be published or handled differently

2. **Create missing products** - Add WooCommerce products for Screen Machine and A-0200-14 if they should be managed through QPM

3. **Fix OMS data error** - Correct "Receoved" typo to "Received" in oms_po table

### System Considerations

1. **OMS vs QPM purpose clarification:**
   - OMS tracks historical PO fulfillment
   - QPM generates new PO candidates based on current demand
   - These are complementary, not redundant systems

2. **Consider adding OMS sync option:**
   - Could add a view showing OMS outstanding items alongside QPM candidates
   - Would help reconcile the two systems during transition

---

## Data Queries Used

### OMS Outstanding Items
```sql
SELECT poi.sku, SUM(poi.order_qty - poi.qty_received) as outstanding_qty
FROM oms_po_items poi
JOIN oms_po po ON poi.ponum = po.ponum
WHERE po.status = 'Outstanding' AND poi.order_qty > poi.qty_received
GROUP BY poi.sku
ORDER BY outstanding_qty DESC
```

### QPM Candidates
```sql
SELECT pm_sku.meta_value as sku, pm_qty.meta_value as required_qty
FROM lw_posts p
JOIN lw_postmeta pm_sku ON p.ID = pm_sku.post_id AND pm_sku.meta_key = 'our_sku'
LEFT JOIN lw_postmeta pm_qty ON p.ID = pm_qty.post_id AND pm_qty.meta_key = 'required_qty'
WHERE p.post_type = 'quad_po_candidate' AND p.post_status = 'publish'
```

### Required SKU Backlog
```sql
SELECT pm_sku.meta_value as sku, pm_qty.meta_value as required_qty
FROM lw_posts p
JOIN lw_postmeta pm_sku ON p.ID = pm_sku.post_id AND pm_sku.meta_key = 'sku'
LEFT JOIN lw_postmeta pm_qty ON p.ID = pm_qty.post_id AND pm_qty.meta_key = 'quantity'
WHERE p.post_type = 'quad_required_sku' AND p.post_status = 'publish'
AND CAST(pm_qty.meta_value AS SIGNED) > 0
```

---

**Document End**
