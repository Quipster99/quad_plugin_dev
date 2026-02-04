# QPM Purchasing Module - Proposed Fixes

**Created:** 2026-01-27
**Based On:** Automated tests (2026-01-26), Manual tests (2026-01-27), Live site investigation
**Status:** Partially Implemented (Session 15)

---

## Executive Summary

Testing of the QPM Purchasing Module identified **9 issues** across automated testing, manual testing, and live site investigation. One critical deployment issue was discovered where code on the Chris branch has not been deployed to production.

| Priority | Count | Category |
|----------|-------|----------|
| Critical | 1 | Deployment gap - LED module filtering |
| High | 1 | UI functionality - SKU autocomplete |
| Medium | 4 | Data quality, UX improvements |
| Low | 3 | Minor UX polish |

---

## Critical Priority

### FIX-001: Deploy LED Module Filtering to Production

**Source:** Live site investigation (Session 15)
**Severity:** Critical
**Affects:** PO Candidates on production site

**Problem:**
LED modules (finished/assembled products) are appearing as PO Candidates on the live site. These should never be purchase candidates because they are assembled in-house, not purchased from vendors.

**Root Cause:**
The `ReorderAssessmentService` on the **live site is missing the LED module filter** that exists in the Chris branch:

```php
// This code exists in Chris branch but NOT on live
if (OrderAutomation::product_type_needs_bom($product)) {
    $notes[] = 'assembled_product';
    return new ReorderAssessment(false, 0, $metrics, $conditions, $context, $notes);
}
```

**Evidence:**
- Live site has 6 LED modules as PO Candidates: SZ-01-U9, SZ-01-S8, SZ-01-R9, SP-03-V4, SP-03-L1, SP-03-A5
- All have `product_type = 'led_module'`
- Chris branch commit `36424af` adds the filter
- Chris branch commit `3e1d800` also adds `laser_cut` filtering

**Fix:**
1. Deploy Chris branch to production
2. After deployment, the hourly rebuild will stop creating new LED module candidates
3. Existing LED module candidates can be manually deleted or will be cleaned up by the system

**Files Changed:**
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/ReorderAssessmentService.php`

**Verification:**
- After deployment, create a test order with LED module
- Verify LED module SKU does NOT appear in PO Candidates
- Verify only component SKUs from the BOM appear

---

## High Priority

### FIX-002: SKU Autocomplete Unreliable After PO Update

**Source:** Manual Test 4.4
**Severity:** High
**Affects:** Purchase Order editing workflow
**Status:** ✅ IMPLEMENTED (Session 15)

**Problem:**
When editing an existing Purchase Order and adding new SKU rows, the SKU autocomplete field does not work reliably. Users must refresh the page to get autocomplete functionality.

**Symptoms:**
- Autocomplete works on initial PO creation
- After clicking "Update" and adding more rows, autocomplete fails
- Page refresh restores functionality

**Likely Cause:**
ACF repeater field JavaScript event handlers are not being re-initialized when new rows are added dynamically after the initial page load.

**Proposed Fix:**
1. Investigate ACF's JavaScript hooks for repeater field row addition
2. Re-initialize autocomplete bindings when new rows are added
3. May require custom JavaScript in `assets/js/admin-purchase-orders.js`

**Files to Investigate:**
- `wp-content/plugins/quadica-purchasing-management/assets/js/admin-purchase-orders.js`
- ACF Pro repeater field JS initialization

**Verification:**
- Create new PO, add SKU row with autocomplete
- Click Update
- Add another SKU row
- Verify autocomplete works without page refresh

---

## Medium Priority

### FIX-003: Line Total Does Not Update Live

**Source:** Manual Test 4.1
**Severity:** Medium
**Affects:** Purchase Order data entry UX
**Status:** ✅ ALREADY IMPLEMENTED - Code exists in `po-details.js` lines 60-75, 196-201

**Problem:**
When entering Order Qty and Vendor Price in a PO SKU row, the Line Total field does not update automatically. Users must save and refresh to see the calculated total.

**Expected Behavior:**
Line Total should calculate in real-time: `Order Qty × Vendor Price`

**Proposed Fix:**
Add JavaScript event listeners on qty and price fields to calculate and display line total on change.

```javascript
// Pseudo-code
$('.sku-repeater').on('change', '.order-qty, .vendor-price', function() {
    const row = $(this).closest('.repeater-row');
    const qty = parseFloat(row.find('.order-qty').val()) || 0;
    const price = parseFloat(row.find('.vendor-price').val()) || 0;
    row.find('.line-total').val((qty * price).toFixed(2));
});
```

**Files to Modify:**
- `wp-content/plugins/quadica-purchasing-management/assets/js/admin-purchase-orders.js`

---

### FIX-004: Zero-Quantity Candidates Retained

**Source:** Automated Test 2.5
**Severity:** Medium
**Affects:** PO Candidates list clarity
**Status:** ✅ IMPLEMENTED (Session 15) - Hidden from default list view with dropdown filter to show all

**Problem:**
PO Candidates with `required_qty = 0` are retained in the system instead of being auto-deleted. This clutters the candidates list with items that don't need ordering.

**Evidence:**
- Candidate 283769 (3023-D-N-1000) has qty = 0
- Candidate 283902 (ASTA-20G) has qty = 0

**Options:**
1. **Auto-delete:** Remove candidates when qty reaches 0
2. **Filter from UI:** Hide zero-qty candidates from default list view
3. **Keep as-is:** Document that zero-qty candidates are retained for historical tracking

**Recommended Fix:**
Add admin column filter to exclude zero-qty candidates by default, with option to show all.

**Files to Modify:**
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Admin/CandidateListTable.php`

---

### FIX-005: Badge Count Requires Page Refresh

**Source:** Manual Test 8.1
**Severity:** Medium
**Affects:** Admin navigation UX
**Status:** ✅ IMPLEMENTED (Session 15) - Badge count now excludes zero-qty candidates, matching list view

**Problem:**
The PO Candidates menu badge count does not always match the actual list count until the page is refreshed.

**Proposed Fix:**
1. Ensure badge count query matches list query exactly
2. Consider AJAX refresh of badge on candidate list page load
3. Invalidate badge cache when candidates are modified

**Files to Investigate:**
- Badge registration in `PurchasingModule.php`
- Candidate count query logic

---

### FIX-006: Required SKU Source Tracking Not Populated

**Source:** Automated Test 1.1
**Severity:** Medium
**Affects:** Audit trail / traceability

**Problem:**
Required SKU records have `source_type` and `source_id` fields that are always NULL. This prevents tracing a Required SKU back to the originating order.

**Evidence:**
```sql
SELECT source_type, source_id FROM quad_required_sku
-- All records return NULL for both fields
```

**Decision Required:**
Is source tracking a desired feature? If yes:

**Proposed Fix:**
1. Populate `source_type = 'order'` and `source_id = order_id` when creating Required SKUs from BOMs
2. For catalog-seeded entries, use `source_type = 'catalog_seeder'`

**Files to Modify:**
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/RequiredSkuRebuildService.php`
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/CatalogSeeder.php`

---

## Low Priority

### FIX-007: OMS Sync Not Implemented

**Source:** Automated Test 7.1
**Severity:** Low (if intentional)
**Affects:** Legacy system integration

**Problem:**
QPM Purchase Orders do not sync to the legacy OMS tables (`oms_po`, `oms_po_items`). The systems use completely different PO numbering:
- QPM: WordPress post IDs (283554+)
- OMS: Separate auto-increment (47179-50323)

**Decision Required:**
Is OMS sync a requirement? Options:

1. **No sync needed:** Document that QPM replaces OMS for new POs
2. **One-way sync:** Write QPM POs to OMS tables for legacy reporting
3. **Full integration:** Bi-directional sync (complex)

**Recommendation:**
If OMS is being deprecated, document the transition plan. No code fix needed.

---

### FIX-008: OMS Status Typo

**Source:** Automated Tests - OMS Statistics
**Severity:** Low
**Affects:** Legacy OMS data quality

**Problem:**
One OMS record has status "Receoved" instead of "Received".

**Fix:**
```sql
UPDATE oms_po SET status = 'Received' WHERE status = 'Receoved';
```

**Note:** This is legacy data cleanup, not a QPM code issue.

---

### FIX-009: Receiving Status Meta Not Populated

**Source:** Automated Test 3.6
**Severity:** Low
**Affects:** PO status visibility

**Problem:**
All POs have `_receiving_status = NULL` even after receiving is recorded.

**Investigation Needed:**
Check if receiving status automation is:
1. Not implemented
2. Implemented but not triggering
3. Using a different meta key

**Files to Investigate:**
- PO save hooks
- Receiving calculation logic

---

## Implementation Plan

### Phase 1: Critical (Deploy Immediately)

| Fix | Effort | Action |
|-----|--------|--------|
| FIX-001 | Low | Deploy Chris branch to production |

### Phase 2: High Priority (Next Sprint)

| Fix | Effort | Action |
|-----|--------|--------|
| FIX-002 | Medium | Investigate ACF repeater JS, implement re-initialization |

### Phase 3: Medium Priority (Backlog)

| Fix | Effort | Action |
|-----|--------|--------|
| FIX-003 | Low | Add live calculation JS |
| FIX-004 | Low | Add zero-qty filter to admin |
| FIX-005 | Low | Fix badge count caching |
| FIX-006 | Medium | Implement source tracking (if approved) |

### Phase 4: Low Priority (As Time Permits)

| Fix | Effort | Action |
|-----|--------|--------|
| FIX-007 | N/A | Document OMS transition (no code) |
| FIX-008 | Trivial | Run SQL fix on legacy data |
| FIX-009 | Low | Investigate and implement status automation |

---

## Test Coverage Summary

| Test Type | Total | Pass | Fail | Skip |
|-----------|-------|------|------|------|
| Automated (Jan 26) | 22 | 10 | 2 | 10 |
| Manual (Jan 27) | 27 | 26 | 1 | 0 |
| **Combined** | **49** | **36** | **3** | **10** |

**Pass Rate:** 92% (excluding skipped)

---

## Appendix: Files Referenced

| File | Fixes |
|------|-------|
| `ReorderAssessmentService.php` | FIX-001 |
| `admin-purchase-orders.js` | FIX-002, FIX-003 |
| `CandidateListTable.php` | FIX-004 |
| `PurchasingModule.php` | FIX-005 |
| `RequiredSkuRebuildService.php` | FIX-006 |
| `CatalogSeeder.php` | FIX-006 |

---

**Document End**
