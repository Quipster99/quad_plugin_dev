# QPM PO Candidate Live Adjustment Columns Plan

## Goal
- Add three visually distinguished “live adjustment” columns to the PO Candidates list so buyers can view and edit the product-level thresholds used by reorder logic without leaving the list:
  - **Low Stock Alert** → product meta `stock_alert`.
  - **Preferred Stock Level** → product meta `preferred_stock`.
  - **Order Increment** → product meta `order_increment`.
- Changes must write back to WooCommerce product meta, mirror the legacy OM Generate Purchase Orders experience, and keep candidate calculations in sync.

## Current Behavior (Baseline)
- The PO Candidates list (CPT `quad_po_candidate`) is rendered via Admin Columns Pro/ACF; columns are filtered in `PurchaseOrderAdmin::filter_candidate_columns()` to reduce overflow. No columns expose product thresholds or inline editing.
- Candidate records are built from `ReorderAssessmentService`, which reads the product meta above to determine reorder and recommended quantities. Updating these values currently requires editing the underlying product elsewhere and refreshing candidates.
- Manual refresh (`admin_post_qpm_po_refresh`) rebuilds Required SKUs then candidates; no targeted refresh occurs when product meta changes.

## Legacy Reference
- The legacy OM `po-gen.php` UI surfaced Reorder Level, Preferred Stock, and Min Order/Increment as tinted, inline-editable fields when generating purchase orders. Reproduce that clarity (distinct background/outline and quick saves) while aligning with WP admin styles.

## Implementation Steps
1. **Confirm data + reference constraints**
   - Validate meta keys and types: `stock_alert` and `preferred_stock` as integers ≥ 0; `order_increment` as integer ≥ 1 (no zero). Align with existing tests and WooCommerce meta usage.
   - Capture a reference of the legacy OM Generate PO table (columns, labels, colors) to guide styling cues and placement.

2. **Inject columns with guarded ordering**
   - Add the three columns to the PO Candidates list via `manage_quad_po_candidate_posts_columns` at priority 15, and update `filter_candidate_columns()` to explicitly preserve these keys so the priority-20 filter cannot remove them.
   - Pre-fetch product IDs for all visible candidate SKUs in one query (collect `our_sku` values, resolve IDs via a single meta query) to avoid per-row `wc_get_product_id_by_sku()` overhead.
   - Render values with `manage_quad_po_candidate_posts_custom_column` using the prefetched map, falling back gracefully when missing.
   - Include semantic CSS classes per column to enable consistent highlighting and to coexist with Admin Columns Pro output.

3. **UX + styling for live edits**
   - Render number inputs inline on the list table (not the single candidate edit page), read-only when capability fails, when product missing, or when the candidate is already on a PO draft, with clear placeholders (e.g., “—” when no value) and tooltips describing each field’s effect on reorder logic.
   - Apply a light blue background (consistent across the three columns) plus a subtle outline to signal “live adjustment” without overpowering the rest of the table; keep contrast AA-compliant. Target widths 70–80px per column and, if needed, narrow/hide lower-priority columns to control horizontal overflow.
   - Add small status affordances (saving spinner/success check/error text) without disrupting existing vendor modal or ACP inline-editing behaviors.

4. **AJAX persistence + validation**
   - Enqueue a small admin script only on the PO Candidates list to handle inline saves, using the existing `qpm.ajax` helper where possible.
   - Add a nonce + capability guard (`manage_woocommerce`) and new `wp_ajax_*` handler that sanitizes/validates integers, ensures `order_increment` is at least 1, and updates product meta via WooCommerce setters (`WC_Product::update_meta_data()` + `save()`).
   - Return normalized values to the client; handle errors (product missing, invalid input) with inline messaging.

5. **Candidate sync after edits**
   - After a successful save, refresh the row UI with the saved values and trigger a short, client-side debounce (e.g., 5–10s idle) for a per-SKU recalculation only; no Action Scheduler involvement. Show a “recalculation pending” indicator until it completes.
   - Recalculate server-side for the edited SKU only (using `ReorderAssessmentService`), updating `_qpm_candidate_items` and the displayed reorder quantity when ready; do not rebuild unaffected SKUs or the entire candidate list.
   - Respect existing manual refresh flow; ensure we don’t double-run vendor lookups or other list-table hooks.

6. **Testing / validation**
   - Admin smoke: verify the three columns appear (styled) on PO Candidates, populate from product meta, and disable when product missing or user lacks permission.
   - Inline update: change each field, confirm saved meta via product edit/WP-CLI (`get_post_meta`) and that UI reflects normalized values.
   - Recalc behavior: confirm the debounced per-SKU recalculation updates reorder quantity using new thresholds and that no PHP/JS errors occur on the list page.
   - Regression: ensure vendor comparison modal, include-on-PO checkbox, and existing column filtering remain intact.
   - Rapid edits: simulate quick successive edits on the same SKU to ensure debouncing and save/recalc responses remain consistent.

## Open Questions
  - Confirm that “Order Increment” maps solely to `order_increment` (no separate minimum-order meta). Current plan assumes yes.
- Auto vs queued recalculation: plan now assumes a short client-side debounce with per-SKU recalculation (no Action Scheduler). Confirm acceptable.
- Highlight treatment: using light blue background + subtle outline unless a legacy OM exact match is requested (provide screenshot if you want a closer match).
- Audit logging: defaulting to inline feedback only; add logging only if specifically requested.
