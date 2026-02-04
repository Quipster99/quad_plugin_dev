# Session 001: Bin Count Formula Fix - OM System Alignment

- Date/Time: 2026-01-16 14:49
- Session Type(s): bugfix
- Primary Focus Area(s): backend

## Overview

Fixed critical bin count calculation issues in the reorder assessment system. The system was displaying incorrect values in PO candidates due to a stale `_qpm_bin_count` meta override and was showing calculated bin counts instead of actual WooCommerce stock in the UI. Implemented the correct OM system formula to calculate physical bin counts.

## Changes Made

### Files Modified

- `/wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/ReorderAssessmentService.php`:
  - Removed `_qpm_bin_count` meta override that was causing stale values
  - Implemented OM system bin count formula: `bin_count = wc_stock + allocated_to_order + in_inactive_orders + allocated_to_production`
  - Added `wc_stock_quantity` to assessment context for proper UI display
  - Added order status constants matching OM system (active: `wc-process`, `wc-processing`, `wc-hold`, `wc-declined`, `wc-failed`, `wc-in-production`; inactive: `wc-on-hold`, `wc-delayed`, `wc-ywraq-*`)
  - Added `get_order_allocation()` method to sum quantities from orders with specified statuses
  - Added `get_production_allocation()` method to query `oms_batch_items` and `oms_assemblies` tables

- `/wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/CandidateRepository.php`:
  - Fixed `wc_stock_status` field to use `$context['wc_stock_quantity']` (actual WC stock) instead of `$metrics['ss']` (calculated bin count)
  - Added fallback to bin count if WC stock quantity is not available

### Tasks Addressed

- `docs/qom-prd.md` - Reorder assessment accuracy and inventory calculations
- Legacy OM system alignment - Bin count formula from `get_invrep_data.php`

### New Functionality Added

- **OM-aligned bin count calculation**: The `get_physical_bin_count()` method now calculates physical bin count by adding back allocations to WC stock:
  - WC stock (which already has allocations subtracted)
  - Plus allocated to active orders
  - Plus allocated to inactive orders (on-hold, delayed, quotes)
  - Plus allocated to production batches

- **Order allocation tracking**: New `get_order_allocation()` method queries WooCommerce orders by status and sums line item quantities for matching SKUs

- **Production allocation tracking**: New `get_production_allocation()` method queries:
  - `oms_batch_items` table for direct assembly allocations
  - `oms_assemblies` table for component allocations based on active production batches

### Problems & Bugs Fixed

- **Stale `_qpm_bin_count` override**: Previously the system checked for a `_qpm_bin_count` meta value and used it directly, bypassing calculation. This caused stale values to persist. Removed this override so the OM formula is always used.

- **Wrong WC Stock Status display**: The UI field `wc_stock_status` was showing the calculated bin count (with allocations added back) instead of the actual WooCommerce stock quantity. Fixed by passing `wc_stock_quantity` in the context and using it in `CandidateRepository::sync_fields()`.

### Git Commits

Key commits from this session (newest first):

- `1cf352f` - Remove diagnostic logging from bin count calculation
- `66d93b1` - Fix WC Stock Status to show actual WC stock, not bin count
- `538e0f6` - Remove _qpm_bin_count override - use calculated OM formula
- `8c78c9c` - Add diagnostic logging to bin count calculation
- `90dc02c` - Match OM system bin count formula: WC stock + allocations
- `f64c8aa` - Fix get_physical_bin_count to match OMS on_hand behavior

## Technical Decisions

- **Removed meta override in favor of calculation**: The `_qpm_bin_count` meta field was intended as an override but caused more problems than it solved by persisting stale values. Decision was made to always calculate using the OM formula.

- **Separated WC stock from bin count**: The UI needs to show actual WC stock (what WooCommerce reports), while the reorder logic needs the true physical bin count (with allocations added back). These are now tracked separately in the assessment context.

- **Order status categorization**: Adopted the exact status lists from the legacy OM system to ensure consistency in allocation calculations.

## Current State

The reorder assessment system now correctly:
1. Calculates physical bin count using the OM formula (WC stock + all allocations)
2. Displays actual WooCommerce stock quantity in the UI (not the calculated bin count)
3. Properly excludes products from PO candidates when they have sufficient inventory

Example verified:
- SKU LPD100-30B: Now correctly shows bin count of 140 (was incorrectly showing 61)
- SKU 10193: UI now shows WC stock of 41 (was incorrectly showing bin count of 91)

## Next Steps

### Immediate Tasks

- [ ] Monitor PO candidate generation to verify accuracy across more SKUs
- [ ] Validate production allocation calculations with active batches
- [ ] Consider adding unit tests for the OM formula calculation

### Known Issues

- None identified at this time

## Notes for Next Session

- The OM system formula adds allocations back to WC stock because WC stock already has allocations subtracted when orders are placed. This is counterintuitive but matches the legacy system behavior.
- The `oms_batch_items` and `oms_assemblies` tables are from the legacy Order Management system and are still in use for production tracking.
- Changes were deployed to both staging (34.71.83.227:25730) and live (34.71.83.227:19039) environments via SCP.
