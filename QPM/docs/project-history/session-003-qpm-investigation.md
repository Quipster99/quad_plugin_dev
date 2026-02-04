# Session 003: QPM Plugin Investigation

- Date/Time: 2026-01-20
- Session Type(s): investigation
- Primary Focus Area(s): PO performance, candidate rebuild

## Overview

Investigation session for the Quadica Purchasing Management (QPM) plugin, focusing on performance when editing Purchase Order quantities.

---

## Investigation 1: PO Order Qty Change Performance

**User Observation:** Changing Order Qty on a PO takes a long time.

### What Happens When Order Qty Changes

#### 1. Field Storage
- **ACF Field:** `order_qty` (field key: `field_po_details_order_qty`)
- **Part of repeater:** `field_po_details_skus` in `group_po_details.json`
- **Normalized meta:** `_qpm_po_items`

#### 2. Save Hook Chain (acf/save_post)

| Priority | Service | Action |
|----------|---------|--------|
| 5 | ReceivingLogService | Cache old qty_received values |
| 6 | PurchaseOrderBacklogSyncService | Capture original order_qty values |
| 10 | ACF Framework | Persist skus repeater field |
| 12 | PurchaseOrderBacklogSyncService | Sync ACF to `_qpm_po_items` meta |
| 15 | PurchaseOrderAdmin | Calculate lead time (if candidate) |
| 20 | PurchaseOrderValidationService | Auto-delete if all qty = 0 |
| 20 | RequiredSkuManager | Stub (intentional no-op) |
| **26** | **PurchaseOrderBacklogSyncService** | **Compare qty and sync backlog** |
| 30 | PurchaseOrderStatusService | Update PO status field |

#### 3. The Critical Trigger (Priority 26)

When qty changes, `PurchaseOrderBacklogSyncService::sync_backlog_on_save()`:
1. Compares old vs new qty
2. Calls `RequiredSkuManager::reduce_requirement()` or `increase_requirement()`
3. Dispatches `do_action('qpm_required_sku_backlog_updated')`

#### 4. Cascade Effect

```
qpm_required_sku_backlog_updated
  ├── CatalogSeeder::maybe_seed_catalog()
  └── PurchaseOrderManager::handle_backlog_updated()
        └── rebuild_candidates()  ← EXPENSIVE
```

#### 5. What rebuild_candidates() Does

**For EACH SKU in backlog:**
1. `ReorderAssessmentService::assess()` - vendor mappings, lead times, reorder points
2. `CandidateRepository::upsert_candidate()`:
   - `get_posts()` to find existing candidate
   - `wp_insert_post()` or `wp_update_post()`
   - 8+ `update_post_meta()` calls
3. `purge_missing()`:
   - `get_posts('numberposts' => -1)` - **fetches ALL candidates (no LIMIT)**
   - `get_post_meta()` for each candidate
   - `wp_delete_post()` for inactive ones

### Performance Bottlenecks Identified

| Issue | Location | Impact |
|-------|----------|--------|
| Full rebuild on any change | `PurchaseOrderManager` | Not incremental |
| N+1 query pattern | `purge_missing()` | Fetches all, then queries each |
| No LIMIT clause | `purge_missing()` | `numberposts => -1` |
| No debouncing | Hook chain | Multiple changes = multiple rebuilds |
| Unindexed meta queries | `find_candidate_post()` | Slow lookups |

### Key Finding: Unnecessary Full Rebuild

The Required SKU adjustment is actually **efficient and surgical**:
- `PurchaseOrderBacklogSyncService::sync_backlog_on_save()` only adjusts the specific SKU(s) that changed
- `RequiredSkuManager::add_requirement()` / `reduce_requirement()` only update the one entry

**But then it throws away that precision:**
- Both methods call `dispatch_backlog_updated()` at the end
- This fires `do_action('qpm_required_sku_backlog_updated')`
- `PurchaseOrderManager::handle_backlog_updated()` listens and calls `rebuild_candidates($backlog)` with the ENTIRE backlog
- `rebuild_candidates()` iterates through ALL SKUs, re-assesses each, persists all candidates, and purges missing

**The inefficiency:** The event doesn't carry information about WHICH SKU changed, so the listener has no choice but to rebuild everything. The granular adjustment is discarded.

### Estimated Database Operations Per Qty Change

- **Baseline:** ~5 operations (meta updates, status)
- **If qty changes:** +1 RequiredSku update + event dispatch
- **Candidate rebuild:** 20-100+ operations depending on backlog size
  - 1 `get_posts()` per candidate
  - 8+ `update_post_meta()` per candidate
  - Full purge scan of all candidates

### Key Files

| File | Role |
|------|------|
| `Services/PurchaseOrderBacklogSyncService.php` | Qty comparison & backlog sync |
| `Services/PurchaseOrderManager.php` | Candidate rebuild orchestration |
| `Services/CandidateRepository.php` | Persistence & purge |
| `Services/RequiredSkuManager.php` | Backlog management |
| `Services/ReorderAssessmentService.php` | Assessment calculations |

---

## Questions Raised

1. How many candidates typically exist? (determines purge_missing impact)
2. How large is the Required SKU backlog? (determines rebuild scope)
3. Are there scenarios where rebuild could be skipped or deferred?

---

## Fix Implemented

### Changes Made

**1. RequiredSkuManager.php** - Pass specific SKU(s) in event dispatch:
- Modified `dispatch_backlog_updated()` to accept optional `$changed_skus` array
- Updated `add_requirement()` to pass `[$sku]`
- Updated `reduce_requirement()` to pass `[$sku]`
- Updated `clear_requirement()` to pass `[$sku]`
- Updated `sync_required_sku_admin_edit()` to pass `[$sku]`
- `sync_from_snapshot()` passes `[]` (empty = full rebuild for hourly job)

**2. PurchaseOrderManager.php** - Targeted rebuild for specific SKUs:
- Updated `handle_backlog_updated()` to accept second parameter `$changed_skus`
- When specific SKUs provided: calls new `rebuild_candidates_for_skus()` (targeted)
- When empty/no SKUs: calls existing `rebuild_candidates()` (full rebuild)
- Added `rebuild_candidates_for_skus()` method that:
  - Only processes SKUs in the target list
  - Runs assessment and upserts just those candidates
  - Deletes candidate if SKU no longer needs reorder
  - Does NOT call `purge_missing()` (preserves other candidates)
  - Updates candidate links only for affected SKUs

**3. CandidateRepository.php** - Delete single candidate:
- Added `delete_candidate_by_sku()` method for targeted cleanup

### What Still Does Full Rebuild

- Hourly scheduled job (`qpm_po_rebuild_candidates`) - calls `rebuild_from_backlog()` directly
- `sync_from_snapshot()` - passes empty array to signal full rebuild
- Any caller that doesn't pass specific SKUs

### Expected Performance Improvement

| Scenario | Before | After |
|----------|--------|-------|
| Change 1 SKU qty | Rebuild ALL candidates | Rebuild 1 candidate |
| Database operations | 20-100+ | ~10-15 |
| purge_missing() | Runs every time | Skipped for targeted |

---

## Investigation 2: Generate PO Flow Verification

**User Question:** When generating a PO from candidates, does the Required SKU get properly adjusted? And when editing PO qty afterward?

### Confirmed Behavior

**Generate PO (50 pcs):**
1. `PurchaseOrderWorkflow::generate_from_candidate()` creates PO
2. `PurchaseOrderManager::mark_candidate_generated()` called for each item
3. `RequiredSkuManager::clear_requirement($sku)` zeros Required SKU → 0
4. Candidate post moved to draft status with `_qpm_candidate_status='generated'`

**Edit PO qty from 50 → 25:**
1. `capture_original_quantities()` saves old_qty=50 before ACF save
2. `sync_backlog_on_save()` detects: new_qty=25 < old_qty=50
3. `add_requirement($sku, 25)` puts 25 back into Required SKUs
4. Targeted rebuild updates just that candidate (with fix applied)

**Edit PO qty from 25 → 40:**
1. `capture_original_quantities()` saves old_qty=25
2. `sync_backlog_on_save()` detects: new_qty=40 > old_qty=25
3. `reduce_requirement($sku, 15)` removes 15 from Required SKUs

### Key Files
- `Services/PurchaseOrderWorkflow.php` - PO generation from candidate
- `Services/PurchaseOrderManager.php` - mark_candidate_generated(), clear_requirement()
- `Services/PurchaseOrderBacklogSyncService.php` - qty change detection and backlog sync

### Conclusion
The logic is correct. Performance was the issue, now addressed by targeted rebuild fix.

## Next Steps

