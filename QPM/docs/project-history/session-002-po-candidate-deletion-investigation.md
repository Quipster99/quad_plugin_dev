# Session 002: PO Candidate Deletion and Required SKU Investigation

- Date/Time: 2026-01-16 15:12
- Session Type(s): bugfix, investigation
- Primary Focus Area(s): backend

## Overview

This session addressed a PO candidate deletion issue where removed candidates were being trashed instead of permanently deleted, preventing re-addition. Also conducted an in-depth investigation into orphaned Required SKUs that are not being zeroed by the hourly rebuild process.

## Changes Made

### Files Modified

- `/wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/CandidateRepository.php`:
  - Changed `wp_trash_post($post_id)` to `wp_delete_post($post_id, true)` in `purge_missing()` method
  - Ensures PO candidates are permanently deleted instead of sent to WordPress Trash
  - Allows SKUs to be re-added as candidates after removal

- `/wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/RequiredSkuManager.php`:
  - Added debug logging in `sync_from_snapshot()` method (lines 317-327)
  - Logs SKUs containing "L1C1-PCA" or "L1C2-PCA" to trace zeroing logic
  - Deployed to staging only for investigation purposes

### Tasks Addressed

- `docs/qom-prd.md` - PO candidate management and lifecycle
- Bug fix for candidate deletion preventing re-addition
- Investigation of Required SKU rebuild logic

### New Functionality Added

- **Permanent candidate deletion**: PO candidates removed from the active list are now permanently deleted rather than trashed, allowing the same SKU to be re-added in future rebuild cycles

### Problems & Bugs Fixed

- **PO Candidate Trash Issue**: When `purge_missing()` removed PO candidates not present in the latest rebuild, they were sent to WordPress Trash using `wp_trash_post()`. This prevented the same SKU from being re-added later because the slug was still reserved. Fixed by using `wp_delete_post($post_id, true)` for permanent deletion.

### Git Commits

Key commits from this session (newest first):

- `eb11387` - Add debug logging for Required SKU rebuild zeroing
- `7e4f05e` - Permanently delete removed PO candidates instead of trashing

## Technical Decisions

- **Permanent deletion over trashing**: For PO candidates, permanent deletion is appropriate because:
  1. Candidates are transient data generated from the reorder assessment
  2. Trashed posts reserve their slug, blocking re-creation
  3. There is no business need to recover deleted candidates (they regenerate automatically)

- **Debug logging approach**: Added targeted logging for specific SKU patterns (L1C1-PCA, L1C2-PCA) rather than all SKUs to minimize log noise while capturing the problematic cases.

## Current State

### PO Candidate Deletion
- **Fixed and deployed to both staging and live**
- Candidates removed from the active list are now permanently deleted
- SKUs can be re-added as candidates in future rebuild cycles

### Required SKU Rebuild Investigation
- **Ongoing investigation**
- Orphaned Required SKUs (like L1C1-PCA1000000000) are not being zeroed despite having no demand source
- Debug logging deployed to staging to capture rebuild behavior

### Investigation Findings

#### Reorder Qty Source Analysis

**L1C2-PCA1000000000** (qty 355) - Legitimate:
- Component in assembly SOLO-243849 (1 per unit)
- Order #281296 (wc-process): 355 assemblies ordered
- Calculation: 355 assemblies x 1 component = 355 units required

**L1C1-PCA1000000000** (qty 8) - Orphaned:
- Not an assembly product
- Not a BOM component in any template
- No orders in contributing statuses
- No production batches
- Required SKU appears to be stale/orphaned data

#### Rebuild Process Traced

1. `RequiredSkuRebuildService::run_rebuild()` builds `sku_totals` from contributing orders
2. Calls `RequiredSkuManager::sync_from_snapshot($sku_totals)`
3. `sync_from_snapshot()` iterates backlog, zeros SKUs not in snapshot
4. Bug: Last rebuild returned `skus_zeroed: 0` when it should have zeroed L1C1-PCA1000000000

#### Debug Logging Added

Added to `RequiredSkuManager::sync_from_snapshot()` (lines 317-327):
```php
// Debug: Log SKUs being checked for zeroing
if (stripos($sku, 'L1C1-PCA') !== false || stripos($sku, 'L1C2-PCA') !== false) {
    error_log(sprintf(
        '[QPM Rebuild Debug] SKU=%s | backlog_key=%s | normalised=%s | in_snapshot=%s | qty=%d',
        $sku,
        $backlog_key,
        $normalised_sku,
        $in_snapshot ? 'YES' : 'NO',
        (int) ($record['required_quantity'] ?? 0)
    ));
}
```

## Next Steps

### Immediate Tasks

- [ ] Monitor staging debug log during next scheduled rebuild (hourly)
- [ ] Analyze debug output to understand why zeroing is not occurring
- [ ] Investigate potential causes:
  - SKU normalization mismatch between backlog and snapshot
  - `in_array()` strict comparison returning incorrect result
  - Another process recreating Required SKUs after zeroing
  - Backlog iteration not including the orphaned SKU

### Known Issues

- **Required SKU Rebuild Not Zeroing Orphaned SKUs**: The `sync_from_snapshot()` method should zero SKUs in the backlog that are not in the snapshot, but it returns `skus_zeroed: 0` when orphaned SKUs exist. Root cause not yet identified.

## Deployments

| Environment | CandidateRepository Fix | Debug Logging |
|-------------|------------------------|---------------|
| Staging (Chris branch) | Deployed | Deployed |
| Live | Deployed | NOT deployed |

## Notes for Next Session

- Debug logging is deployed ONLY to staging - do not deploy to live
- The hourly rebuild runs via Action Scheduler (`qpm_required_sku_rebuild`)
- Check `/www/luxeonstarleds_546/public/wp-content/debug.log` on staging for output
- The L1C1-PCA1000000000 SKU with qty 8 is the test case for verifying the fix
- Once root cause is identified, remove debug logging before merging to main
