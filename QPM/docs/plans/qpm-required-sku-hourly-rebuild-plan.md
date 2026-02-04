# Required SKU Hourly Rebuild Plan

## Goal
Shift from purely event-driven Required SKU adjustments to an hourly rebuild that walks all demand-contributing orders, recalculates the Required SKU backlog from BOM data, and refreshes downstream purchasing artifacts.

## Background
- Required SKUs are currently updated incrementally via `StockMonitor` listeners (`quadica_boms_created`, `quadica_bom_modified`, `quadica_order_demand_changed`, `quadica_non_bom_items_processed`) and WooCommerce stock hooks. This misses orders where hooks did not fire or where BOMs were never created.
- Purchase order candidates are rebuilt hourly from the Required SKU backlog (`qpm_po_rebuild_candidates`), but the backlog itself is not rebuilt from source orders.
- BOM generation is gated to the `process` status in `OrderAutomation`; orders in other contributing statuses may have no BOM if they haven't reached `process` yet.

## Design Decisions

| Decision | Choice | Rationale |
|----------|--------|-----------|
| **BOM generation scope** | Only count existing BOMs; do NOT generate BOMs during rebuild | Keep generation gated to `process` status as per current workflow. Orders must reach `process` before BOMs are created. |
| **Historical window** | Rolling 180-day window | Bounds query size; older contributing orders are anomalies and logged for manual review |
| **Zeroing absent SKUs** | Simple zero - if SKU not in computed snapshot, set qty to 0 | Existing PO candidate processing already zeros SKUs when they're picked up into a PO. Rebuild is a backstop, not a replacement. |

## Requirements
- Hourly job iterates all orders in contributing statuses (inverse of `OrderAutomation::$non_contributing_statuses`) within the last 180 days
- Recompute Required SKU quantities from existing BOM data only (no BOM generation)
- Log any contributing orders older than 180 days as anomalies for manual review
- SKUs absent from the computed snapshot are zeroed (no special preservation)
- Preserve existing hook-driven deltas; the hourly job acts as a reconciliation/backstop
- Rebuilt backlog drives PO candidate regeneration so purchasing sees corrected demand

## Approach
- **Status source:** Reuse `OrderAutomation::$non_contributing_statuses` (or a shared helper) so contributing status logic stays centralized.
- **Order scan:** Use an hourly Action Scheduler/`wp_schedule_event` hook (new `qpm_required_sku_rebuild`) to fetch orders in contributing statuses within the last 180 days. Limit fields to essentials to keep memory bounded (ID, status, items). Log any contributing orders older than 180 days as anomalies.
- **BOM lookup (no generation):** For each contributing order item:
  - If a BOM exists, load its components via `BOMRepository`/`BOMService`
  - If no BOM exists, skip the item (BOM generation remains gated to `process` status via normal workflow)
- **Requirement recompute:** Derive SKU requirements from BOM components (quantity per parent × order item qty, ceiling) and from non-BOM items (treat item SKU as requirement) using the same normalization rules as `StockMonitor::extract_requirement_totals()`.
- **Backlog sync:** Add a set-based updater to `RequiredSkuManager` (e.g., `sync_from_snapshot(array $sku_totals)`), which:
  - Upserts records to match computed quantities
  - Zeros SKUs absent from the snapshot (simple zero, no preservation logic)
  - Fires `qpm_required_sku_backlog_updated` once after reconciliation
- **State alignment:** Refresh `StockMonitor` option cache from the recomputed order/BOM snapshot to keep pending-quantity dashboards aligned with the rebuilt backlog.
- **Downstream triggers:** After backlog sync, trigger PO candidate rebuild (reuse existing hook or call `PurchaseOrderManager::rebuild_from_backlog('required_sku_rebuild')`).

## Implementation Steps
1) **Shared status helper:** Expose a static helper in `OrderAutomation` (or a lightweight utility) that returns contributing statuses; update consumers to use it so hourly job and hook listeners stay consistent.
2) **Rebuild scheduler:** Register `qpm_required_sku_rebuild` via Action Scheduler if available (fallback to `wp_schedule_event('hourly')`), plus a WP-CLI command (`wp quadica purchasing required-skus rebuild`) to trigger manually for testing.
3) **Order walker + BOM lookup:** Build a `RequiredSkuRebuildService` that:
   - Queries contributing orders within the last 180 days
   - Logs any contributing orders older than 180 days as anomalies
   - Collects existing BOM data (no BOM generation)
   - Skips order items without BOMs
4) **Requirement aggregation:** Within the service, aggregate SKU quantities using the same calculations as `StockMonitor::calculate_component_quantity()` and SKU normalization.
5) **Backlog reconciliation:** Add set-based sync method in `RequiredSkuManager` to apply the aggregated totals (set exact qty, zero absent SKUs). Emit one `qpm_required_sku_backlog_updated` and a structured log summary (counts of updated/zeroed/created).
6) **State + PO refresh:** Rebuild `qpm_stock_monitor_state` from the order snapshot (orders + SKU rollups) so dashboards match, then call PO candidate rebuild. Cache a "last rebuilt at" option for debugging.
7) **Testing:** Add smoke test coverage: create orders with/without BOMs, run rebuild command, assert Required SKUs match BOM totals.

## Testing Plan
- **Automated:** Smoke test that creates orders in contributing status, runs the rebuild command, and asserts backlog quantities match BOM component totals.
- **Manual (staging):**
  1. Create order in `process` status (BOM generated via normal workflow)
  2. Verify Required SKU backlog reflects BOM components
  3. Run `wp quadica purchasing required-skus rebuild`
  4. Verify backlog unchanged (rebuild matches existing state)
  5. Manually adjust a Required SKU quantity to simulate drift
  6. Run rebuild again
  7. Verify backlog corrected to match BOM data
- **Performance sanity:** Time the rebuild on staging data set; ensure queries are paged to avoid memory spikes.

## Resolved Design Questions

| Question | Decision |
|----------|----------|
| BOM generation during rebuild? | **No** - Only count existing BOMs. Generation stays gated to `process` status. |
| Historical scan window? | **180 days** - Older contributing orders logged as anomalies for manual review. |
| Zero absent SKUs? | **Yes** - Simple zero. PO candidate processing already handles its own zeroing. |
