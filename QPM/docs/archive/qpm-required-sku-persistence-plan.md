# Required SKU Persistence & Backlog Expansion Plan

## Goal
- Keep Order BOMs and Required SKUs persistent; never delete them as part of normal order flow.
- Maintain required quantities from orders until either (a) the SKU goes on a PO (then set qty to 0, keep the record) or (b) the order status becomes `cancelled` or `pending` (remove that order’s contribution, but keep the BOM and the Required SKU row).
- Expand Required SKUs to include **all** products of type LED, Component, and Resold, even if they are not on any orders; quantities should be 0 when no demand exists.
- Rebuild/populate the Required SKU backlog on every PO candidate refresh so new SKUs of those types are always present.

## Current State (inferred)
- `OrderAutomation::remove_boms_for_order()` deletes BOM posts when leaving `process` status (removal statuses include pending, on-hold, completed, cancelled, refunded, failed, trash, etc.). Hook `quadica_boms_removed` then triggers Required SKU decrements.
- `RequiredSkuManager::reduce_requirement()` deletes the Required SKU post when quantity reaches 0; `PurchaseOrderManager::mark_candidate_generated()` calls `remove_requirement()`, so PO generation deletes the Required SKU row.
- StockMonitor stores order/BOM state and syncs to Required SKUs, but removal logic is tied to BOM deletion/status transitions; backlog only contains SKUs seen on orders/non-BOM items.
- Candidate rebuild uses the Required SKU backlog snapshot; no catalog-wide seeding of LED/Component/Resold SKUs.

## Requirements (per manager)
- Demand contribution whitelist: all statuses contribute **except** `wc-cancelled` and `wc-pending`. If an order moves back from those to any other status (including `completed`), its demand must be re-added. `completed` still counts so items get reordered even if shipped before a PO exists.
- Completed orders contribute only if they have been processed through the new ledger after rollout (have a “seen in ledger” marker); historical completed orders that never hit the ledger are ignored.
- Order BOMs must **always persist**, including cancelled orders (to preserve custom BOM/customizations for potential reactivation).
- When a SKU goes onto a PO, set its Required SKU qty to **0** (do not delete the row).
- Required SKUs must always include every product whose type is LED, Component, or Resold, with qty from active orders or 0 if none.
- Rebuild/populate the Required SKU backlog on every PO candidate refresh so newly added SKUs of those types are captured.
- We do not manually edit Required SKUs; recalculations should follow order/BOM changes.
- Even when Required SKU qty is 0, the reorder assessment should still run (formula may recommend a reorder from other metrics).
- Product type meta (confirmed on staging via `product_type` meta): values present are `led`, `led_module`, `component`, `resold`, `color_mixer`, `special_order`, plus non-target values `laser_cut` and `none`. For Required SKU seeding, include `led`, `component`, and `resold` (exclude `led_module`).
## Proposed Approach
1) **Status + demand rules**
   - Gate order demand contributions by status: ignore `pending` and `cancelled`; include all other statuses (processing/process/completed/on-hold/failed/refunded/etc.). If an order moves back from pending/cancelled, rehydrate its demand. Keep completed contributing to Required SKUs until the SKU is placed on a PO.
   - Add a “seen in ledger” marker when an order first enters a contributing status post-rollout; only completed orders with this marker contribute. Historical completed orders without the marker are ignored.
   - Reference: WooCommerce `woocommerce_order_status_changed` hook and status docs (https://developer.woocommerce.com/docs/subscriptions/develop/status-hooks/ for pattern; core status list https://developer.woocommerce.com/docs/wc_get_order_statuses/).

2) **Preserve BOMs**
   - Change `OrderAutomation::should_remove_boms()`/`remove_boms_for_order()` to stop deleting BOM posts on status changes; instead, record status-driven demand changes without trashing BOMs. Ensure `quadica_boms_removed` is no longer fired for normal status shifts (or emits a “status-only” signal without deletions if downstream code still expects a hook).
   - Keep `handle_before_delete_order_item()` behavior (trashing BOM when the line item itself is deleted) unless it conflicts with persistence requirements.
   - No retention trim; BOMs persist even for cancelled/failed/refunded orders.

3) **Required SKU persistence model**
   - Introduce a “set qty” path that never deletes the CPT row: when qty reaches 0, keep the post with `_qpm_required_quantity = 0`, `quantity = 0`.
   - Update `RequiredSkuManager::reduce_requirement()` / `remove_requirement()` semantics to use the setter instead of deleting.
   - Adjust `WordPressRequiredSkuStore::delete()` callers (e.g., PO generation) to use qty=0 and optionally unlink candidate IDs to avoid stale assignments.
   - Update `PurchaseOrderManager::mark_candidate_generated()` (and any PO completion paths) to set qty=0 instead of deleting.
   - Keep zero-qty rows eligible for reorder assessment (candidates may still be created if the formula recommends it).

4) **Order/BOM demand recalculation**
   - Refactor StockMonitor demand sync to:
     - Keep ledger entries for orders across status changes; stamp contributing orders with the “seen in ledger” marker (timestamp/signature).
     - Recalculate Required SKU quantities by summing active orders (exclude pending/cancelled).
     - On status transitions to pending/cancelled, subtract that order’s contribution; on transition out, re-add.
     - When recalculating, include completed orders only if the marker exists (i.e., they were processed post-rollout).
   - Ensure BOM modifications and manual BOM edits still trigger recalcs without deleting BOMs.

5) **Catalog seeding of Required SKUs**
   - Add a catalog scanner to fetch all products whose product type meta matches LED/Component/Resold (confirm meta key/values—likely `product_type` with normalized values such as `led_module`, `component`, `resold`).
   - On every PO candidate rebuild (hook into `PurchaseOrderManager::rebuild_candidates` / `qpm_po_rebuild_candidates` / `qpm_required_sku_backlog_updated`), merge catalog SKUs into the Required SKU backlog:
     - Create missing Required SKU posts with qty from current demand (or 0 if none).
     - Leave existing metadata (notes, vendor links) intact while updating qty/candidate linkage safely.
   - Avoid duplicating entries; normalize SKUs case-insensitively.
   - Performance: paginate catalog queries; consider caching last-scan timestamp and doing full refresh daily via Action Scheduler plus incremental on rebuilds.

6) **Data sources & validation**
   - Product type values (staging, meta key `product_type`): `led`, `led_module`, `component`, `resold`, `color_mixer`, `special_order`, plus `laser_cut` and `none` (non-target). Use `led` + `component` + `resold` for Required SKU catalog seeding; keep BOM generation whitelist aligned with `led_module`, `color_mixer`, `special_order` (existing).
   - Ensure queries are batched/paginated to avoid memory spikes when loading the catalog (WC `wc_get_products` supports pagination per https://developer.woocommerce.com/2022/09/15/woocommerce-7-0-beta-1/ for `wc_get_products` args reference).

7) **Testing / verification**
- Status transitions: order in `processing/process/completed` → demand present; change to `cancelled` or `pending` → qty drops to 0 (row remains); change back → qty restored.
- PO generation: candidate → PO sets Required SKU qty to 0, row persists; deleting PO/candidate should not erase the Required SKU post.
- BOM persistence: status changes do not delete BOM posts; editing a BOM still updates Required SKUs.
- Catalog seeding: after rebuild, Required SKU list contains all LED/Component/Resold products, including SKUs never ordered (qty=0).
- Candidate rebuild trigger: running the rebuild job picks up new SKUs added to the catalog and maintains existing rows; reorder assessment still considers zero-qty rows.

## Risks / Open Questions
- Removing BOM deletions may affect any downstream cleanup that assumed `quadica_boms_removed`; ensure replacement hooks keep StockMonitor/other listeners in sync.
- Large catalog scans could be slow; may need pagination/limits and logging to avoid timeouts.
- Zero-qty Required SKUs should still enter reorder assessment; candidate creation is allowed if the formula recommends it (no blanket exclusion by qty=0).

## Phased Implementation
1) Required SKU persistence
   - Change RequiredSkuManager / WordPressRequiredSkuStore to set qty=0 instead of deleting rows; adjust PurchaseOrderManager to zero quantities on PO generation; keep candidate links tidy.
   - Ensure zero-qty rows stay in backlog and still flow to reorder assessment.
2) BOM preservation
   - Stop deleting BOMs on status changes; adjust OrderAutomation to suppress `quadica_boms_removed` deletions while still emitting status/demand change signals for downstream sync.
3) Ledger marker + status rules
   - Add “seen in ledger” marker when an order first enters a contributing status; exclude historical completed orders without the marker.
   - Recalc demand with status whitelist (all except pending/cancelled) and marker gate for completed.
4) Catalog seeding
   - Implement catalog scan for `product_type` in {led, component, resold}; add missing Required SKU rows with qty from current demand or 0.
   - Run on each candidate rebuild; paginate and consider a daily full refresh.
