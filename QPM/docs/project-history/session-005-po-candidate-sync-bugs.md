# Session 005: Required SKU / PO Candidate Synchronization Bug Fixes

- Date/Time: 2026-01-20 15:29
- Session Type(s): bugfix
- Primary Focus Area(s): backend

## Overview

This session fixed multiple interconnected bugs in the Required SKU / PO Candidate synchronization system. The core issue was that when a PO Candidate was added to a PO and the PO quantity was reduced, candidates were not being created or updated correctly. Root causes included field name mismatches, missing repository methods, the hourly rebuild ignoring active PO quantities, and over-complicated assessment-based logic that gated candidate creation.

## Changes Made

### Files Modified

- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/ReorderAssessmentService.php`: Fixed field name cascade in `calculate_currently_on_order()` to use `order_qty ?? quantity` and `qty_received ?? received`
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/PurchaseOrderManager.php`: Fixed field name cascade to use `order_qty ?? quantity ?? required_quantity`
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/CandidateRepository.php`: Added `update_po_fields()` method for targeted field updates; made `find_candidate_post()` public
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/PurchaseOrderBacklogSyncService.php`: Major refactor of `sync_candidates_for_skus()` method - simplified from complex assessment-based logic to simple backlog mirroring
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/RequiredSkuRebuildService.php`: Added `get_active_po_quantities()` method and Step 2.5 in `run_rebuild()` to subtract active PO quantities from SKU totals

### Tasks Addressed

- `docs/plans/qpm-required-sku-hourly-rebuild-plan.md` - The hourly rebuild was not accounting for items already on active POs, causing inflated Required SKU quantities. Fixed by adding Step 2.5 to subtract active PO quantities.

### New Functionality Added

- **Backlog-Based Candidate Sync**: Candidates now directly mirror the Required SKU backlog quantity. If backlog qty > 0, a candidate exists with that quantity. If backlog qty = 0, the candidate is deleted. This replaces the previous assessment-based approach that could incorrectly prevent candidate creation.

- **Active PO Subtraction in Hourly Rebuild**: The hourly Required SKU rebuild now includes Step 2.5 which queries all active PO quantities and subtracts them from the computed SKU totals before updating the backlog.

- **CandidateRepository::update_po_fields()**: New method for updating specific fields on a candidate (qty, vendor, etc.) without recreating the entire post.

### Problems & Bugs Fixed

1. **Field Name Mismatch in ReorderAssessmentService**: The `calculate_currently_on_order()` method was reading `item['quantity']` but the ACF sync service only preserves `order_qty`. Fixed by using a cascade: `order_qty ?? quantity`.

2. **Field Name Mismatch in PurchaseOrderManager**: Similar issue - added cascade `order_qty ?? quantity ?? required_quantity` to handle different field naming conventions across the codebase.

3. **Missing CandidateRepository::update_po_fields()**: The sync service was calling `update_po_fields()` which did not exist. Added the method with proper implementation.

4. **Hourly Rebuild Ignored Active POs**: When the hourly job recalculated Required SKU quantities from BOMs, it did not subtract items already on active POs. This caused the backlog to show inflated quantities. Fixed by adding PO quantity subtraction step.

5. **Candidate Not Deleted When Added to PO**: When a candidate was picked up into a PO, the candidate post remained. The backlog sync now deletes candidates when their backlog qty is 0.

6. **Candidate Not Created When PO Qty Reduced**: Reducing a PO qty (e.g., from 50 to 25) should create a candidate for the difference (25). The assessment-based logic was preventing this because it determined "no reorder needed" based on current stock levels. Fixed by switching to simple backlog mirroring.

7. **Over-Complicated Assessment Gating**: The original implementation ran full reorder assessments to decide if candidates should exist. This added unnecessary complexity and edge cases. Simplified to: backlog qty determines candidate existence, assessment only provides metadata.

### Git Commits

Key commits from this session (newest first):
- `38322b1` - Simplify candidate sync: mirror backlog directly, no assessment gating
- `bc4a291` - Create PO candidates immediately when PO qty is reduced
- `e9f8949` - Delete PO candidates when SKU is added to PO
- `6057aab` - Fix Required SKU / PO Candidate synchronization bugs

## Technical Decisions

- **Backlog Mirroring vs Assessment Gating**: Chose to simplify the candidate sync logic to directly mirror backlog quantities rather than using assessment results to gate candidate creation. The assessment now only provides metadata (vendor, price, description) but does not determine whether a candidate should exist. This eliminates edge cases where stock levels or other factors could incorrectly prevent candidate creation.

- **Field Name Cascade Pattern**: Rather than refactoring all code to use consistent field names, implemented fallback cascades (`order_qty ?? quantity ?? required_quantity`) to handle the different naming conventions that exist across the codebase. This provides backward compatibility while ensuring the correct value is read.

- **Public find_candidate_post()**: Made this method public so it can be used by other services to check for existing candidates before creating or updating.

## Current State

### PO Candidate Synchronization Flow

1. **When Candidate Added to PO**:
   - Candidate's backlog qty is moved to PO (via RequiredSkuManager)
   - Backlog qty for that SKU becomes 0
   - Candidate is deleted (backlog = 0 means no candidate)

2. **When PO Qty Reduced**:
   - Difference is added back to backlog (via RequiredSkuManager)
   - Backlog qty > 0 triggers candidate creation/update
   - Candidate appears with the backlog quantity

3. **Hourly Rebuild**:
   - Step 1: Collect all contributing orders with BOMs
   - Step 2: Compute required quantities from BOM data
   - Step 2.5 (NEW): Query active PO quantities and subtract from computed totals
   - Step 3: Sync computed totals to Required SKU backlog
   - Step 4: Trigger candidate rebuild for changed SKUs

### Candidate Sync Decision Logic (Simplified)

```
IF backlog_qty > 0:
    IF candidate exists:
        Update candidate quantity and metadata
    ELSE:
        Create new candidate
ELSE (backlog_qty = 0):
    IF candidate exists:
        Delete candidate
```

## Next Steps

### Immediate Tasks

- [ ] Manual testing: Create a PO with qty 50, reduce to 25, verify candidate appears with qty 25
- [ ] Manual testing: Add a candidate to a PO, verify candidate is deleted
- [ ] Manual testing: Run hourly rebuild, verify PO quantities are subtracted from Required SKUs
- [ ] Monitor for any edge cases where candidates are incorrectly created or deleted

### Known Issues

- **Field Name Inconsistency**: The codebase has inconsistent field naming (`quantity`, `order_qty`, `required_quantity`). The cascade pattern works but a future refactor to standardize names would improve maintainability.

## Notes for Next Session

1. **Smoke Tests Passed**: All 16 smoke tests passed after the changes, confirming no regressions in core functionality.

2. **Testing Required**: The fixes need manual testing on staging to verify the complete flow works as expected. Key scenarios:
   - Reduce PO qty and check candidate creation
   - Add candidate to PO and check candidate deletion
   - Run hourly rebuild and verify PO subtraction

3. **Assessment Still Used**: The reorder assessment is still called during candidate sync but only for metadata (vendor ID, suggested price, description). The assessment's reorder decision is ignored - only the backlog quantity matters for candidate existence.

4. **Active PO Query**: The new `get_active_po_quantities()` method in RequiredSkuRebuildService queries all POs with status 'draft' or 'sent' and aggregates quantities by SKU. This runs during the hourly rebuild only, not on every sync.

## Related Documentation

- `docs/plans/qpm-required-sku-hourly-rebuild-plan.md` - Plan document for the hourly rebuild feature
- `docs/project-history/session-003-qpm-investigation.md` - Previous investigation session
- `docs/project-history/session-004-po-qty-performance-optimization.md` - Previous session with performance optimizations
