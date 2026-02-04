# Session 004: PO Qty Change Performance Optimization & Live Site Sync

- Date/Time: 2026-01-20 12:11
- Session Type(s): optimization|bugfix|sync
- Primary Focus Area(s): backend|performance

## Overview

This session completed performance optimizations for the QPM plugin's PO quantity change operations and synchronized significant live site changes to the repository. The root cause of slow PO qty edits was identified (unnecessary full candidate rebuilds) and two key optimizations were implemented: targeted single-SKU rebuilds and batch SKU restoration for PO/candidate deletions.

## Changes Made

### Files Modified

- `wp-content/plugins/quadica-purchasing-management/Services/RequiredSkuManager.php`: Added targeted `$changed_skus` parameter to `dispatch_backlog_updated()`, updated `add_requirement()`, `reduce_requirement()`, `clear_requirement()` to pass specific SKU, added new `add_requirements_batch()` method for batch operations
- `wp-content/plugins/quadica-purchasing-management/Services/PurchaseOrderManager.php`: Added `rebuild_candidates_for_skus()` for targeted rebuilds, updated `handle_backlog_updated()` to accept changed SKUs parameter, added `add_requirements_batch()` delegate method
- `wp-content/plugins/quadica-purchasing-management/Services/CandidateRepository.php`: Added `delete_candidate_by_sku()` method for targeted candidate cleanup
- `wp-content/plugins/quadica-purchasing-management/Admin/PurchaseOrderAdmin.php`: Added Delete PO button on PO details page, improved vendor field link to use vendor name, updated `restore_purchase_order_requirements()` and `restore_candidate_requirements()` to use batch restoration
- `wp-content/plugins/quadica-purchasing-management/Services/PurchaseOrderWorkflow.php`: Added vendor name resolution for email generation
- `wp-content/plugins/quadica-purchasing-management/PurchasingModule.php`: Registered OMS Purchase Order Sync service
- `wp-content/plugins/quadica-purchasing-management/Services/PurchaseOrderPrintService.php`: Updates synced from live site
- `wp-content/plugins/quadica-purchasing-management/Services/PurchaseOrderBacklogSyncService.php`: Updates synced from live site

### Files Added

- `wp-content/plugins/quadica-purchasing-management/Services/OmsPurchaseOrderSync.php`: New service that syncs QPM Purchase Orders to legacy Order Manager (OM) tables
- `wp-content/plugins/quadica-purchasing-management/scripts/sync-all-pos-to-oms.php`: WP-CLI script to sync all existing POs to OMS
- `wp-content/plugins/quadica-purchasing-management/tests/smoke/test-oms-sync.php`: Smoke test for OMS sync functionality

### Tasks Addressed

- Performance optimization for PO quantity changes (investigation documented in session-003)
- Live site to repository synchronization (113+ lines of changes discovered on live)
- Batch operation optimization for PO/candidate deletion operations

### New Functionality Added

- **Targeted Candidate Rebuild**: Single SKU changes now only rebuild that one candidate instead of all candidates. The `qpm_required_sku_backlog_updated` action now receives a second parameter with the list of changed SKUs.

- **Batch SKU Restoration**: When deleting a PO or candidate with multiple SKUs, requirements are now restored in a single batch operation with one rebuild, instead of triggering separate rebuilds per SKU.

- **OMS Purchase Order Sync**: New service (`OmsPurchaseOrderSync`) that synchronizes QPM Purchase Orders to the legacy Order Manager tables. Includes hooks for automatic sync on PO creation/update/deletion.

- **Delete PO Button**: PO details pages now have a Delete button for removing Purchase Orders directly from the edit screen.

- **Vendor Field Link Improvement**: Vendor field on POs now displays the vendor name as a clickable link instead of just the ID.

### Problems & Bugs Fixed

- **Slow PO Qty Changes**: Root cause was that every qty change triggered a full rebuild of ALL candidates even though only one SKU changed. Fixed by passing specific changed SKUs through the event system and implementing targeted rebuild.

- **Multiple Rebuilds on PO Deletion**: Deleting a PO with 5 SKUs previously triggered 5 separate candidate rebuilds. Fixed by implementing batch restoration that collects all SKUs and triggers a single rebuild.

- **Live Site Drift**: 113+ lines of changes existed on live site that weren't in repository. Synced all changes including the OMS sync feature, delete button, and vendor improvements.

### Git Commits

Key commits from this session (newest first):
- `9fb5ef4` - Add batch SKU restoration for efficient PO/candidate deletion
- `0d74b03` - Sync live site changes to repo: OMS sync, PO delete button, vendor improvements
- `615fa50` - Merge main: Optimize PO qty change to rebuild only affected candidate
- `01270b2` - Optimize PO qty change to rebuild only affected candidate

## Technical Decisions

- **Targeted vs Full Rebuild**: Chose to pass changed SKUs through the existing event system rather than creating a new event. This maintains backward compatibility - listeners that don't accept the second parameter still work, and empty/missing parameter triggers full rebuild (preserving hourly job behavior).

- **Batch Collection Pattern**: For PO deletion, collect all SKUs first, then call single batch method, rather than modifying the individual restore methods. This keeps the individual methods usable for single-SKU operations.

- **No Debouncing Implemented**: Considered debouncing multiple rapid changes but decided against it for this phase. The targeted rebuild already provides significant improvement, and debouncing adds complexity around determining when the "final" state is reached.

- **Live Site Sync Approach**: Chose to sync live files directly rather than cherry-picking changes. The OMS sync feature and delete button were production-tested and working, so bringing them into repo as-is was the safest approach.

## Current State

### Performance Characteristics

| Scenario | Before | After |
|----------|--------|-------|
| Change 1 SKU qty | Rebuild ALL candidates (20-100+ DB ops) | Rebuild 1 candidate (~10-15 DB ops) |
| Delete PO with 5 SKUs | 5 separate rebuilds | 1 batch rebuild |
| Hourly scheduled job | Full rebuild | Full rebuild (unchanged, intentional) |

### System Behavior

1. **PO Qty Edit Flow**: Edit triggers `PurchaseOrderBacklogSyncService` → detects qty delta → calls `RequiredSkuManager::add_requirement()` or `reduce_requirement()` with specific SKU → dispatches event with `[$sku]` → `PurchaseOrderManager::handle_backlog_updated()` calls `rebuild_candidates_for_skus()` → only that candidate is assessed and updated

2. **PO Deletion Flow**: Admin clicks Delete → `restore_purchase_order_requirements()` collects all SKUs from PO items → calls `add_requirements_batch($sku_quantities)` → single event dispatch → single targeted rebuild for all affected SKUs

3. **OMS Sync**: On PO save/update, `OmsPurchaseOrderSync` writes to legacy OM tables (`wp_om_purchase_orders`, `wp_om_purchase_order_products`) for backward compatibility with existing Order Manager reports

## Next Steps

### Immediate Tasks

- [ ] Test performance improvement on staging with real-world PO qty changes
- [ ] Verify OMS sync is working correctly on staging
- [ ] Consider adding database indexes on `_qpm_candidate_sku` meta key if candidate lookups are still slow

### Known Issues

- **purge_missing() Still Unbounded**: The `purge_missing()` method in `CandidateRepository` still uses `numberposts => -1`. This only runs during full rebuilds (hourly job), but could be optimized if the candidate count grows large.

- **No Index on Candidate SKU Meta**: The `find_candidate_post()` method queries by `_qpm_candidate_sku` meta key. Adding a database index would speed up targeted lookups.

## Notes for Next Session

1. **SSH Ports**: Live site is port 19039, staging is port 25730. Both use the same SSH key.

2. **OMS Sync Feature**: This is a NEW feature synced from live. It writes QPM PO data to legacy Order Manager tables. The mapping is:
   - QPM PO → `wp_om_purchase_orders` (header)
   - QPM PO items → `wp_om_purchase_order_products` (line items)

3. **Testing Optimization**: To test the performance improvement, compare the time for changing qty on a PO before vs after. Should see significant reduction especially when the Required SKU backlog has many entries.

4. **Batch Method Signature**: `add_requirements_batch()` accepts an associative array of `['sku' => qty, ...]` and internally collects all SKUs before dispatching a single event.

## Related Documentation

- `docs/project-history/session-003-qpm-investigation.md` - Detailed investigation of the performance issue
- `docs/qom-prd.md` - Project requirements document
- `docs/plans/qpm-required-sku-hourly-rebuild-plan.md` - Hourly rebuild plan (still uses full rebuild, as intended)
