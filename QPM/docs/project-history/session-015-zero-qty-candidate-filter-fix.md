# Session 015: Zero-Qty PO Candidate Filter Fix
- Date/Time: 2026-01-27 13:39
- Session Type(s): bugfix
- Primary Focus Area(s): backend

## Overview
Investigated and fixed an issue where SKU ASTA-20G was not appearing in the PO Candidates admin list despite having low stock and meeting reorder criteria. The root cause was a filter function that excluded candidates with zero `required_qty`, even when they had positive `reorder_qty` values from stock-level assessments.

## Changes Made
### Files Modified
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Admin/PurchaseOrderAdmin.php`: Removed `filter_zero_qty_candidates()` function and its hook registration that was incorrectly filtering out valid stock-level reorder candidates
- `wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/ActivePOQuantityCache.php`: Synced live site to include `'generated'` in ACTIVE_STATUSES array (was already on staging)

### Tasks Addressed
- Bug fix for PO Candidates list filtering logic
- Live/staging synchronization for ActivePOQuantityCache.php

### New Functionality Added
- None (this was a bug fix removing incorrect filtering behavior)

### Problems & Bugs Fixed
- **ASTA-20G not appearing in PO Candidates**: The `filter_zero_qty_candidates()` function was filtering the admin list query to only show candidates where `required_qty > 0`. This excluded valid stock-level reorders that have no order demand (`required_qty: 0`) but should appear based on having a positive `reorder_qty` value.

**Investigation details:**
1. ASTA-20G exists in Required SKUs CPT (post ID 282629) with `required_quantity: 0`
2. Reorder assessment correctly evaluates it:
   - Metrics: ls=15, pl=10, in=25, ss=2, co=0, os=0
   - Both conditions pass (condition1: TRUE, condition2: TRUE)
   - needs_reorder: YES, recommended_quantity: 25
3. PO Candidate post DOES exist (post ID 283817) with `reorder_qty: 25` and `required_qty: 0`
4. The filter was incorrectly hiding this valid candidate from the admin list

### Git Commits
Key commits from this session (newest first):
- `39f1eff` - Remove zero-qty filter from PO Candidates list
- `a603d78` - Add 'generated' to active PO statuses for currently_on_order calculation

## Technical Decisions
- **Removed filter entirely rather than modifying it**: The filter checking `required_qty > 0` was fundamentally flawed for the PO Candidates use case. Stock-level reorders (items below stock alert thresholds) should appear regardless of order demand. The computed `reorder_qty` field already accounts for both demand-driven and stock-driven reorder needs.
- **Direct live deployment via SCP**: After fixing on staging via git push, the corrected file was uploaded directly to the live site (port 19039) to resolve the immediate production issue.

## Current State
The PO Candidates admin list now correctly displays all candidates that have either:
- Positive `required_qty` (order-driven demand)
- Positive `reorder_qty` (stock-level reorder recommendations)

Items like ASTA-20G that have no order demand but need restocking based on stock alert thresholds now appear correctly in the list.

All QPM plugin files are now synchronized between live (port 19039) and staging (port 25730), with the exception of one test file (`test-po-candidate-fields.php`) that only exists on staging.

## Next Steps
### Immediate Tasks
- [ ] Monitor PO Candidates list to ensure ASTA-20G and similar items appear correctly
- [ ] Verify badge count accuracy with the fixed filtering

### Known Issues
- None identified from this fix

## Notes for Next Session
The PO Candidates system uses two distinct quantity fields:
- `required_qty`: Original demand from Required SKUs CPT (order-driven)
- `reorder_qty`: Computed recommended quantity based on stock levels and safety stock

Both fields are important for determining reorder needs, but the admin list should show candidates with positive values in either field. The removal of the zero-qty filter ensures this behavior.

The investigation also confirmed that the ReorderAssessmentService is working correctly - it properly calculates reorder needs for items with zero order demand but low stock levels.
