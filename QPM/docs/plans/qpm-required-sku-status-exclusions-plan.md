# Required SKU Status Exclusions Update Plan

## Goal
Update the order status filtering logic in the QPM plugin to exclude additional order statuses from contributing to the Required SKU demand. This ensures that orders in certain terminal or speculative states do not inflate purchasing requirements.

## Background

### Current Implementation
The `OrderAutomation` class in [OrderAutomation.php:87-90](wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Automation/OrderAutomation.php#L87-L90) defines a `non_contributing_statuses` array that controls which order statuses are excluded from Required SKU demand calculations.

**Current non-contributing statuses:**
- `pending` - Order awaiting payment
- `cancelled` - Order has been cancelled

All other statuses (including `quote`, `completed`, `refunded`, `failed`) currently contribute to Required SKU demand.

### How Status Filtering Works
1. **OrderAutomation::should_emit_demand_change()** ([line 220](wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Automation/OrderAutomation.php#L220)) checks if a status transition should trigger a demand change event
2. **OrderAutomation::status_contributes_demand()** ([line 235](wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Automation/OrderAutomation.php#L235)) determines if a status contributes demand by checking against `non_contributing_statuses`
3. **OrderAutomation::emit_demand_change()** ([line 306](wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Automation/OrderAutomation.php#L306)) fires the `quadica_order_demand_changed` hook with contribution flags
4. **StockMonitor::handle_order_demand_changed()** ([line 153](wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/StockMonitor.php#L153)) listens to the hook and adds/reduces Required SKU quantities accordingly

### Ledger Marker (Now Obsolete)
The `_qpm_seen_in_ledger` marker was introduced specifically to handle the `completed` status case - it prevented historical completed orders from retroactively inflating Required SKU demand. With `completed` now excluded from contributing statuses, this marker system becomes dead code.

## Requested Changes

### 1. Add Status Exclusions

Add the following statuses to the non-contributing list:

| Status | Reason for Exclusion |
|--------|---------------------|
| `quote` | Quotes are potential orders that may or may not convert. Stock should not be ordered for speculative quotes. |
| `completed` | The order has been fulfilled and shipped. Required SKUs should not track demand for finished orders. |
| `refunded` | The order was shipped but subsequently refunded. Stock consideration is no longer relevant. |
| `failed` | Used by PayPal for failed payment transactions. The order was never actually paid for. |

### 2. Remove Ledger Marker System

Remove the now-obsolete ledger marker code:

**OrderAutomation.php removals:**
- `LEDGER_MARKER_META_KEY` constant (line 43)
- `set_ledger_marker()` method (lines 249-269)
- `order_has_ledger_marker()` method (lines 278-281)
- `get_ledger_marker_meta_key()` static method (lines 288-290)
- Ledger marker logic in `emit_demand_change()` (lines 312-331)
- `$has_ledger_marker` parameter from `quadica_order_demand_changed` hook (line 408)
- Related docblock references

**StockMonitor.php removals:**
- `$has_ledger_marker` parameter from `handle_order_demand_changed()` (line 161)
- Completed status + marker gate check (lines 174-182)
- Related docblock and logging references

**Test file removal:**
- `tests/smoke/test-ledger-marker.php` - No longer needed

## Implementation

### Phase 1: Update Non-Contributing Statuses

**File:** `wp-content/plugins/quadica-purchasing-management/includes/Modules/BOM/Automation/OrderAutomation.php`

**Before (lines 87-90):**
```php
private array $non_contributing_statuses = [
    'pending',
    'cancelled',
];
```

**After:**
```php
private array $non_contributing_statuses = [
    'pending',
    'cancelled',
    'quote',
    'completed',
    'refunded',
    'failed',
];
```

### Phase 2: Remove Ledger Marker from OrderAutomation.php

**Remove constant (line 43):**
```php
private const LEDGER_MARKER_META_KEY = '_qpm_seen_in_ledger';
```

**Remove methods:**
- `set_ledger_marker()` (lines 249-269)
- `order_has_ledger_marker()` (lines 278-281)
- `get_ledger_marker_meta_key()` (lines 288-290)

**Simplify emit_demand_change() (lines 306-422):**
- Remove `$had_marker_before` variable (line 312)
- Remove `$just_marked` variable and marker setting logic (lines 316-319)
- Remove `$has_ledger_marker` variable (line 331)
- Remove `$has_ledger_marker` from `do_action()` call (line 408)
- Update docblock to remove `@param bool $has_ledger_marker`
- Update logging to remove ledger marker reference

### Phase 3: Remove Ledger Marker from StockMonitor.php

**Update handle_order_demand_changed() signature (line 153-162):**

**Before:**
```php
public function handle_order_demand_changed(
    array $bom_records,
    array $non_bom_records,
    $order,
    bool $old_contributes,
    bool $new_contributes,
    string $old_status,
    string $new_status,
    bool $has_ledger_marker = false
): void {
```

**After:**
```php
public function handle_order_demand_changed(
    array $bom_records,
    array $non_bom_records,
    $order,
    bool $old_contributes,
    bool $new_contributes,
    string $old_status,
    string $new_status
): void {
```

**Remove completed + marker gate (lines 174-182):**
```php
// DELETE THIS BLOCK:
if ($new_status === 'completed' && !$has_ledger_marker) {
    $this->log(sprintf(
        'Order %d transitioning to completed but lacks ledger marker. Skipping demand add (historical order).',
        $order_id
    ));
    return;
}
```

**Update logging (line 277-285):** Remove `has_ledger_marker` reference from log message.

### Phase 4: Remove Test File

**Delete:** `wp-content/plugins/quadica-purchasing-management/tests/smoke/test-ledger-marker.php`

### Phase 5: Post-Deployment Rebuild

Run the rebuild command to reconcile Required SKU quantities with the new status exclusions:

```bash
# On staging after deployment
ssh quadica-staging "cd public && wp quadica purchasing required-skus rebuild"

# On production after deployment
ssh quadica-production "cd public && wp quadica purchasing required-skus rebuild"
```

## Impact Analysis

### Behavior Changes

1. **Orders in `quote` status:**
   - Will no longer contribute demand to Required SKUs
   - Converting a quote to another status (e.g., `on-hold`, `processing`) will add demand
   - Converting back to quote will remove demand

2. **Orders in `completed` status:**
   - Will no longer contribute demand to Required SKUs
   - This is a significant change from the current behavior where completed orders with a ledger marker DO contribute
   - Orders that transition from `completed` back to `process` (rare but possible) will have demand re-added

3. **Orders in `refunded` status:**
   - Will no longer contribute demand to Required SKUs
   - Refunding an order will automatically reduce the Required SKU quantities

4. **Orders in `failed` status:**
   - Will no longer contribute demand to Required SKUs
   - Failed payment orders will not create purchasing pressure

### Existing Orders
When this change is deployed:
- A rebuild command will be run to immediately reconcile Required SKU quantities
- This ensures quantities reflect the new status exclusion rules right away

### Order Meta Cleanup (Optional)
The `_qpm_seen_in_ledger` meta will remain on orders that had it set. This is harmless but can optionally be cleaned up later:
```sql
DELETE FROM wp_postmeta WHERE meta_key = '_qpm_seen_in_ledger';
-- Or for WooCommerce HPOS (if enabled):
DELETE FROM wp_wc_orders_meta WHERE meta_key = '_qpm_seen_in_ledger';
```

## Testing

### Pre-Deployment Verification
1. Identify current Required SKU quantities for a sample of SKUs
2. Note any orders in `quote`, `completed`, `refunded`, or `failed` status that may be contributing demand

### Test Scenarios

| Scenario | Expected Result |
|----------|-----------------|
| New order created with `quote` status | No Required SKU demand added |
| Quote converted to `on-hold` | Required SKU demand added |
| Order moved from `processing` to `completed` | Required SKU demand removed |
| Order moved from `completed` to `process` | Required SKU demand added |
| PayPal payment fails (`failed` status) | No Required SKU demand added |
| Order refunded | Required SKU demand removed |

### WP-CLI Verification
```bash
# Check Required SKU quantities before and after deployment
ssh quadica-staging "cd public && wp quadica purchasing required-skus list --format=table"

# Optionally rebuild Required SKUs for full reconciliation
ssh quadica-staging "cd public && wp quadica purchasing required-skus rebuild"
```

## Rollback Plan

If issues are discovered:

1. Revert the `non_contributing_statuses` array to original values
2. Restore ledger marker code (from git history)
3. Run rebuild command to reconcile Required SKU quantities:
```bash
wp quadica purchasing required-skus rebuild
```

## Files Changed Summary

| File | Changes |
|------|---------|
| `includes/Modules/BOM/Automation/OrderAutomation.php` | Update `$non_contributing_statuses`, remove ledger marker constant/methods/logic |
| `includes/Modules/Purchasing/Services/StockMonitor.php` | Remove `$has_ledger_marker` parameter and completed status gate |
| `tests/smoke/test-ledger-marker.php` | Delete file |

## Risks

| Risk | Mitigation |
|------|------------|
| Completed orders currently contributing demand will stop | Expected behavior per requirements |
| Large number of orders in excluded statuses could significantly reduce Required SKU quantities | Desired outcome; purchasing should reflect actual active demand |
| Third-party code may listen to `quadica_order_demand_changed` hook | Hook signature change (removed parameter) - unlikely external consumers exist |

## Notes

- This change aligns Required SKU demand with orders that actually require stock fulfillment
- The BOM preservation logic is unaffected; BOMs will still persist across all status changes
- The ledger marker was a transitional mechanism that is no longer needed with the new status exclusions
- Existing `_qpm_seen_in_ledger` meta on orders is harmless and can be cleaned up optionally
