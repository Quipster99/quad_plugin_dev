# QPM Purchasing Module Test Cases

**Date:** 2026-01-22
**Version:** 1.0
**Purpose:** Comprehensive test suite for Purchase Order management, PO Candidates, vendor integration, and stock tracking

## Prerequisites

- WP-CLI access to staging site via SSH
- Plugin `quadica-purchasing-management` activated
- ACF Pro plugin active
- Existing PO Candidates and Purchase Orders in system

## Test Data Setup

Find PO Candidates:
```bash
wp --path=PATH db query "SELECT p.ID, pm.meta_value as our_sku, pm2.meta_value as vendor FROM lw_posts p LEFT JOIN lw_postmeta pm ON p.ID=pm.post_id AND pm.meta_key='our_sku' LEFT JOIN lw_postmeta pm2 ON p.ID=pm2.post_id AND pm2.meta_key='vendor' WHERE p.post_type='quad_po_candidate' AND p.post_status='publish' ORDER BY p.ID DESC LIMIT 10"
```

Find Purchase Orders:
```bash
wp --path=PATH db query "SELECT p.ID, pm.meta_value as po_number, pm2.meta_value as vendor FROM lw_posts p LEFT JOIN lw_postmeta pm ON p.ID=pm.post_id AND pm.meta_key='po' LEFT JOIN lw_postmeta pm2 ON p.ID=pm2.post_id AND pm2.meta_key='vendor' WHERE p.post_type='quad_purchase_order' AND p.post_status='publish' ORDER BY p.ID DESC LIMIT 10"
```

Find Vendor SKU Mappings:
```bash
wp --path=PATH db query "SELECT p.ID, pm.meta_value as our_sku, pm2.meta_value as vendor FROM lw_posts p LEFT JOIN lw_postmeta pm ON p.ID=pm.post_id AND pm.meta_key='our_sku' LEFT JOIN lw_postmeta pm2 ON p.ID=pm2.post_id AND pm2.meta_key='vendor' WHERE p.post_type='quad_vendor_sku' AND p.post_status='publish' ORDER BY p.ID DESC LIMIT 10"
```

**Sample Test Data (from staging):**
- PO Candidates: 283902 (ASTA-20G), 283857 (LXZ1-5770), 283774 (L1C2-PCA1000000000)
- Purchase Orders: 283893 (WPG), 283879 (Mouser), 283844 (DDM Novastar)
- Vendor SKU Mappings: LXZ1-5770→mouser, LXZ1-5770→digikey, LXML-PWC2→mouser

---

## 1. Required SKU Backlog Tests

### Test 1.1: Required SKU Created from BOM Components

**Objective:** Verify Required SKUs are created when order with BOM enters contributing status

**Steps:**
1. Create order with LED Module product (triggers BOM)
2. Set order status to `process`
3. Navigate to QPM > Required SKUs
4. Search for component SKUs from the BOM

**Expected Results:**
- Required SKU entries exist for each BOM component
- Quantity matches BOM requirement × order quantity
- Source tracked (order_id reference)

### Test 1.2: Required SKU Quantity Aggregation

**Objective:** Verify quantities aggregate across multiple orders

**Steps:**
1. Find component SKU used in multiple orders
2. Check Required SKU quantity
3. Create new order using same component
4. Check Required SKU quantity again

**Expected Results:**
- Required SKU quantity increases by new order's requirement
- Single Required SKU post per unique SKU

### Test 1.3: Required SKU Reduced on Order Completion

**Objective:** Verify demand removed when order ships

**Steps:**
1. Note Required SKU quantity for a component
2. Find order using that component
3. Change order status to `completed`
4. Check Required SKU quantity

**Expected Results:**
- Required SKU quantity decreased by order's requirement
- If quantity reaches 0, post may be preserved but qty=0

---

## 2. PO Candidate Tests

### Test 2.1: Candidate Generation from Required SKUs

**Objective:** Verify PO Candidates are created from Required SKU backlog

**Steps:**
1. Trigger candidate rebuild:
```bash
wp --path=PATH eval "do_action('qpm_po_rebuild_candidates');"
```
2. Navigate to QPM > PO Candidates
3. Verify candidates match Required SKU backlog

**Expected Results:**
- Candidates exist for SKUs needing reorder
- Required Qty populated from backlog
- Vendor assigned (if mapping exists)

### Test 2.2: Vendor SKU Mapping Applied to Candidates

**Objective:** Verify candidates use vendor SKU when mapping exists

**Steps:**
1. Find candidate for SKU with vendor mapping (e.g., LXZ1-5770)
2. Check vendor_sku field

**Expected Results:**
- Vendor SKU populated from quad_vendor_sku mapping
- Vendor name populated
- Used for vendor API lookups

### Test 2.3: Include On PO Default to No

**Objective:** Verify new candidates default to "Include On PO = No"

**Steps:**
1. Trigger full candidate rebuild
2. Check newly created candidate
3. Verify `include_on_po` field

**Expected Results:**
- `include_on_po` = 0 (No) by default
- Requires manual approval before PO generation

### Test 2.4: Candidate Quantity Sync with Backlog

**Objective:** Verify candidate quantity updates when backlog changes

**Steps:**
1. Note candidate quantity for a SKU
2. Create order that adds demand for that SKU
3. Check candidate quantity

**Expected Results:**
- Candidate `required_qty` increased
- No duplicate candidate created

### Test 2.5: Candidate Deletion When No Longer Needed

**Objective:** Verify candidates removed when demand is satisfied

**Steps:**
1. Find candidate with low required_qty
2. Complete orders or reduce backlog to 0 for that SKU
3. Trigger candidate rebuild
4. Check for candidate

**Expected Results:**
- Candidate deleted (or required_qty = 0)
- Not visible in candidate list

---

## 3. Purchase Order Tests

### Test 3.1: PO Number Auto-Fill

**Objective:** Verify PO number auto-fills with post ID

**Steps:**
1. Create new Purchase Order (QPM > Purchase Orders > Add New)
2. Fill in vendor and at least one SKU
3. Publish

**Expected Results:**
- PO number field auto-populated with post ID
- Cannot be changed after save (or can be manually set)

### Test 3.2: Vendor Autocomplete on PO Edit

**Objective:** Verify vendor name autocomplete works

**Steps:**
1. Edit a Purchase Order
2. Click in Vendor field
3. Type partial vendor name (e.g., "Mou")

**Expected Results:**
- Autocomplete dropdown appears
- Shows matching vendors (Mouser, etc.)
- Selecting vendor fills address fields

### Test 3.3: Vendor Address Auto-Fill

**Objective:** Verify selecting vendor populates address details

**Steps:**
1. Create new PO
2. Type vendor name and select from autocomplete
3. Check address fields

**Expected Results:**
- Vendor Address populated
- City, State, Postal Code, Country populated
- Contact Name and Email populated (if configured)

### Test 3.4: SKU Repeater Functionality

**Objective:** Verify SKU repeater works for multiple items

**Steps:**
1. Edit Purchase Order
2. Add 3 SKU rows
3. Fill in SKU, Order Qty, Vendor Price for each
4. Save

**Expected Results:**
- All 3 rows saved
- Line Total calculated (Qty × Price)
- Outstanding Balance = Order Qty (initially)

### Test 3.5: Receiving Tracking

**Objective:** Verify receiving updates outstanding balance

**Steps:**
1. Find PO with Outstanding Balance > 0
2. Edit PO
3. Update Qty Received for a SKU
4. Save

**Expected Results:**
- Outstanding Balance = Order Qty - Qty Received
- Receiving status message updates
- When fully received, status shows "Fully Received"

### Test 3.6: PO Status Automation

**Objective:** Verify PO status updates based on receiving

**Steps:**
1. Create PO with multiple SKUs
2. Partially receive one SKU
3. Fully receive all SKUs

**Expected Results:**
- Initially: Status = "Outstanding"
- After partial: Status = "Outstanding" (still has balance)
- After full: Status = "Fully Received"

---

## 4. Vendor SKU Mapping Tests

### Test 4.1: Create Vendor SKU Mapping

**Objective:** Verify mapping creation works

**Steps:**
1. Navigate to QPM > Vendor SKU Mappings
2. Add New
3. Enter Our SKU (e.g., "TEST-SKU-001")
4. Select Vendor (e.g., "digikey")
5. Enter Vendor SKU (e.g., "1234-DK")
6. Publish

**Expected Results:**
- Mapping saved
- Our SKU, Vendor, Vendor SKU all recorded
- Title auto-set or shows mapping info

### Test 4.2: Mapping Used in Candidate Generation

**Objective:** Verify mappings apply to PO candidates

**Steps:**
1. Create Required SKU for SKU with mapping
2. Trigger candidate rebuild
3. Check candidate vendor fields

**Expected Results:**
- Vendor field shows mapped vendor
- Vendor SKU field shows mapped vendor SKU

### Test 4.3: Multiple Vendors for Same SKU

**Objective:** Verify multiple vendor mappings supported

**Steps:**
1. Create mapping: SKU-X → Mouser → ABC123
2. Create mapping: SKU-X → Digikey → DEF456
3. Query mappings for SKU-X

**Expected Results:**
- Both mappings exist
- Compare Vendors feature can show both options

---

## 5. Vendor API Integration Tests

### Test 5.1: Compare Vendors Button

**Objective:** Verify vendor comparison modal works

**Steps:**
1. Navigate to PO Candidates list
2. Find candidate with vendor mappings
3. Click "Compare Vendors" button

**Expected Results:**
- Modal opens
- Shows pricing/availability from configured vendors
- Can select preferred vendor

### Test 5.2: Vendor Selection Updates Candidate

**Objective:** Verify selecting vendor from comparison updates candidate

**Steps:**
1. Open Compare Vendors modal
2. Select a vendor from the comparison
3. Confirm selection

**Expected Results:**
- Candidate vendor field updated
- Vendor SKU field updated
- Vendor price updated (if available)

---

## 6. Stock Monitoring Tests

### Test 6.1: Stock Level Detection

**Objective:** Verify stock monitor tracks WooCommerce inventory

**Steps:**
1. Find product with stock management enabled
2. Check corresponding Required SKU or Candidate
3. Verify WC Stock Status field

**Expected Results:**
- Stock status reflects WooCommerce stock
- "In Stock" / "Out of Stock" / quantity shown

### Test 6.2: Reorder Assessment

**Objective:** Verify reorder assessment determines candidate eligibility

**Steps:**
1. Trigger candidate rebuild
2. Check logs for reorder assessment output:
```bash
wp --path=PATH eval "do_action('qpm_po_rebuild_candidates');" --debug
```

**Expected Results:**
- Assessment shows needs_reorder decision
- Factors in: required qty, stock level, reorder point
- Only creates candidates when reorder needed

---

## 7. OMS Sync Tests

### Test 7.1: QPM PO Syncs to Legacy OMS Tables

**Objective:** Verify Purchase Orders sync to oms_po and oms_po_items

**Steps:**
1. Create new Purchase Order in QPM
2. Query OMS tables:
```bash
wp --path=PATH db query "SELECT * FROM oms_po ORDER BY po_id DESC LIMIT 5"
```

**Expected Results:**
- Matching record in oms_po table
- PO items in oms_po_items table
- Sync maintains data integrity

---

## Verification Queries

```sql
-- Count PO Candidates
SELECT COUNT(*) as candidate_count
FROM lw_posts
WHERE post_type = 'quad_po_candidate'
  AND post_status = 'publish';

-- Find Required SKUs with high demand
SELECT p.ID, pm.meta_value as sku, pm2.meta_value as quantity
FROM lw_posts p
JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'sku'
JOIN lw_postmeta pm2 ON p.ID = pm2.post_id AND pm2.meta_key = 'quantity'
WHERE p.post_type = 'quad_required_sku'
  AND p.post_status = 'publish'
ORDER BY CAST(pm2.meta_value AS SIGNED) DESC
LIMIT 10;

-- Check PO receiving status
SELECT
  p.ID,
  pm.meta_value as po_number,
  pm2.meta_value as vendor,
  pm3.meta_value as receiving_status
FROM lw_posts p
LEFT JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'po'
LEFT JOIN lw_postmeta pm2 ON p.ID = pm2.post_id AND pm2.meta_key = 'vendor'
LEFT JOIN lw_postmeta pm3 ON p.ID = pm3.post_id AND pm3.meta_key = '_receiving_status'
WHERE p.post_type = 'quad_purchase_order'
  AND p.post_status = 'publish'
ORDER BY p.ID DESC
LIMIT 10;

-- Find vendor mappings for SKU
SELECT p.ID, pm.meta_value as vendor, pm2.meta_value as vendor_sku
FROM lw_posts p
JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'vendor'
JOIN lw_postmeta pm2 ON p.ID = pm2.post_id AND pm2.meta_key = 'vendor_sku'
JOIN lw_postmeta pm3 ON p.ID = pm3.post_id AND pm3.meta_key = 'our_sku'
WHERE p.post_type = 'quad_vendor_sku'
  AND p.post_status = 'publish'
  AND pm3.meta_value = 'LXZ1-5770';
```

---

## WP-CLI Commands

```bash
# Rebuild PO candidates manually
wp --path=PATH eval "do_action('qpm_po_rebuild_candidates');"

# Check required SKU backlog
wp --path=PATH quadica purchasing required-skus list

# Rebuild required SKUs from orders
wp --path=PATH quadica purchasing required-skus rebuild

# List purchase orders
wp --path=PATH quadica purchasing po list
```

---

## Success Criteria

- Required SKU backlog accurately reflects order demand
- PO Candidates generated with correct quantities and vendor info
- Purchase Orders can be created, edited, and tracked
- Vendor SKU mappings apply correctly
- Receiving updates track outstanding balances
- OMS sync maintains data integrity with legacy system
- Badge counts accurate for candidates
