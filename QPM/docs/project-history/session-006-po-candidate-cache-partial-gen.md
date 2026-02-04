# Session 006: PO Candidate Cache and Partial Generation Fixes

- Date/Time: 2026-01-21 10:51
- Session Type(s): bugfix, optimization
- Primary Focus Area(s): backend

## Overview

This session continued work on the Required SKU / PO Candidate synchronization system. Two major improvements were implemented: (1) a new `ActivePOQuantityCache` service that dramatically improves performance by caching PO quantities instead of querying the database repeatedly, and (2) a fix to `mark_candidate_generated()` that enables partial PO generation by reducing backlog by the generated quantity instead of clearing it entirely.

## Changes Made

### Files Modified

- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/ActivePOQuantityCache.php`: **NEW FILE** - Static cache service for active PO quantities
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/RequiredSkuRebuildService.php`: Updated to use `ActivePOQuantityCache` instead of inline queries
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/ReorderAssessmentService.php`: Updated to use `ActivePOQuantityCache::get_quantity_for_sku()` and `get_last_po_for_sku()`; removed unused `ACTIVE_PO_STATUSES` constant
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/PurchaseOrderBacklogSyncService.php`: Added cache clearing via `ActivePOQuantityCache::clear()` when PO items are modified
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/PurchaseOrderManager.php`: Changed `mark_candidate_generated()` to use `reduce_requirement()` instead of `clear_requirement()`

### Tasks Addressed

- `docs/plans/qpm-required-sku-hourly-rebuild-plan.md` - Performance optimization for PO quantity lookups during hourly rebuild
- Session 005 follow-up: Addressing performance implications of multiple PO quantity queries

### New Functionality Added

- **ActivePOQuantityCache Service**: A new static cache that builds a complete map of SKU-to-outstanding-quantity from all active POs in a single database query. Subsequent calls return cached data instantly.
  - `get_all_quantities()`: Returns the complete cache map
  - `get_quantity_for_sku(string $sku)`: Returns outstanding quantity for a specific SKU
  - `get_last_po_for_sku(string $sku)`: Returns last PO qty and date for a SKU
  - `clear()`: Invalidates cache (called when POs are modified)

- **Partial PO Generation Support**: The `mark_candidate_generated()` method now reduces backlog by the generated quantity rather than clearing it entirely. This allows users to generate a PO for less than the full candidate quantity, with the remainder staying in the backlog for future candidates.

### Problems & Bugs Fixed

1. **N+1 Query Problem in Reorder Assessment**: Previously, each call to `ReorderAssessmentService::calculate_currently_on_order()` queried all POs to find quantities for a single SKU. During candidate rebuilds with many SKUs, this resulted in hundreds of redundant queries. Now uses the cache for O(1) lookups.

2. **Partial Generation Cleared Entire Backlog**: When generating a PO from a candidate, the entire backlog was cleared regardless of whether the user reduced the quantity. Example: Backlog=35, user edits candidate to 15, generates PO - backlog became 0 instead of 20. Now correctly reduces by the generated amount.

### Git Commits

Key commits from this session (newest first):
- `8a6cb37` - Fix: Reduce backlog by generated qty, not clear entirely
- `101f41f` - Add ActivePOQuantityCache for efficient PO quantity lookups

## Technical Decisions

- **Static Cache Pattern**: Chose a static class with static properties for the cache because:
  1. PO quantities don't change during a single request (except when we explicitly modify them)
  2. Simpler than dependency injection for this cross-cutting concern
  3. `clear()` method provides explicit cache invalidation when POs are modified

- **Active Status Definition**: The cache uses statuses `['generated', 'pending', 'ordered', 'partial']` as "active" POs. These are POs that have been created but not yet fully received. `draft` status is NOT included because draft POs haven't been confirmed yet.

- **Reduce vs Clear**: Changed from `clear_requirement($sku)` which set quantity to 0, to `reduce_requirement($sku, $generated_qty)` which subtracts only what was generated. This aligns with the partial generation use case where users may intentionally order less than the full amount.

- **Field Name Cascade**: The cache uses `order_qty ?? quantity` and `qty_received ?? received` cascades to handle the inconsistent field naming in the codebase (carried over from session 005).

## Current State

### PO Quantity Cache Flow

1. **Cache Build (First Access)**:
   - Queries all `quad_purchase_order` posts with active status
   - For each PO, iterates through `_qpm_po_items`
   - Calculates outstanding = ordered - received for each SKU
   - Aggregates totals by SKU into static cache
   - Also tracks last PO info (qty, date) for each SKU

2. **Cache Usage**:
   - `RequiredSkuRebuildService::run_rebuild()` calls `get_all_quantities()` once
   - `ReorderAssessmentService::calculate_currently_on_order()` calls `get_quantity_for_sku()`
   - `ReorderAssessmentService::get_last_po_info()` calls `get_last_po_for_sku()`

3. **Cache Invalidation**:
   - `PurchaseOrderBacklogSyncService::sync_po_items_meta()` calls `clear()` after modifying PO items
   - Cache automatically rebuilds on next access

### Partial Generation Flow

1. User opens PO Candidate with reorder_qty=30
2. User edits quantity to 15 and generates PO
3. `PurchaseOrderWorkflow::process_candidate()` creates PO with qty=15
4. `mark_candidate_generated()` calls `reduce_requirement($sku, 15)`
5. Backlog changes from 30 to 15 (was changing to 0 before)
6. Next candidate sync creates candidate with qty=15 (the remainder)

### Performance Test Results

```
First call (builds cache): 11.48ms
Second call (from cache): 0ms
```

For a rebuild of 50 SKUs, this means:
- Before: 50+ queries to calculate PO quantities
- After: 1 query (cached for all 50 SKUs)

## Next Steps

### Immediate Tasks

- [ ] Manual testing: Edit candidate qty to less than backlog, generate PO, verify remainder creates new candidate
- [ ] Manual testing: Verify cache is cleared when editing PO quantities
- [ ] Monitor hourly rebuild performance improvement

### Known Issues

- **Candidate Qty vs Backlog Qty Disconnect**: When user edits candidate `reorder_qty`, it doesn't update the underlying backlog. The candidate qty comes from assessment formula, not directly from backlog. This means:
  - Backlog=35, Assessment calculates 30, User edits to 15, generates PO
  - Backlog becomes 35-15=20 (correct math)
  - New candidate shows 20 (from backlog), not 15 (what user expected)

  **Pending Decision**: Should editing the candidate qty also update the underlying backlog?

## Notes for Next Session

1. **Cache Scope**: The `ActivePOQuantityCache` is a static cache that persists for the entire PHP request. It's cleared when PO modifications happen via `sync_po_items_meta()`. If POs are modified through other code paths, those should also call `ActivePOQuantityCache::clear()`.

2. **Active Status List**: The constant `ACTIVE_STATUSES = ['generated', 'pending', 'ordered', 'partial']` is defined in `ActivePOQuantityCache`. If PO status values change, update this constant.

3. **Smoke Tests**: All smoke tests should continue to pass. The cache is transparent to existing functionality.

4. **Outstanding Architecture Question**: The system has two philosophies:
   - **Assessment-driven**: "Calculate what we SHOULD need based on current stock/orders"
   - **Backlog-driven**: "Mirror what's in the backlog"

   The partial generation fix moves toward backlog-driven for user-initiated actions. The candidate qty disconnect issue suggests we may need to decide which philosophy wins when they conflict.

## Related Documentation

- `docs/plans/qpm-required-sku-hourly-rebuild-plan.md` - Original plan for hourly rebuild feature
- `docs/project-history/session-005-po-candidate-sync-bugs.md` - Previous session with sync bug fixes
- `docs/project-history/session-004-po-qty-performance-optimization.md` - Earlier performance work
