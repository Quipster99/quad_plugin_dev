# BOM Notification Diff Plan

## Goal
Stop duplicate “BOMs Waiting Review” notifications when an order is toggled out of Process and back without changing products. Notifications should only fire when line items (product/variation/qty/custom SKU) change.

## Current Behavior (Observation)
- `OrderAutomation::build_removal_statuses()` treats every status except `process` as a removal target, so moving Process → Ready to Ship (`processing`) deletes BOM posts.
- Returning to Process regenerates BOMs with new IDs and triggers `quadica_boms_created`, causing Slack/email alerts. The new BOM links are dead because the posts are deleted again when status moves off Process.
- `handle_save_order_items()` always runs `process_order()` when status is Process, even if items are unchanged; no diffing exists.

## Approach
Add an order-item signature (versioned hash) to detect meaningful product changes and gate BOM generation/notifications on that signature. Also avoid removing BOMs on “Ready to Ship” transitions so regenerated BOMs aren’t required solely for status flips.

## Implementation Steps
1) **Signature design**
   - Build a deterministic, versioned signature of line items: product_id, variation_id, sku, quantity, custom SKU, Base Type, and LED Positions (normalized via existing `normalise_led_positions()` output to avoid formatting noise). Include a prefix, e.g., `v1:<md5>`.
   - Normalize order items, sort deterministically (e.g., by `order_item_id`, then `product_id`), and hash (e.g., `wp_json_encode` + `md5`) to ignore address or status changes.
   - Store on the order as `_qpm_order_item_signature`. Missing/empty signature is treated distinctly (triggers backfill/regeneration).

2) **Capture signature when BOMs are valid**
   - After successful `process_order()` (created/updated BOMs), write the current signature only if processing succeeded (created/modified lists not empty and no thrown errors).
   - Ensure writes happen for both new BOMs and modifications (`quadica_bom_modified` path), but only when the order is in Process.
   - **Lazy backfill (mandatory):** if an order is already in Process with existing BOMs but no signature, compute and store the signature without regenerating/alerting to avoid one-time spurious notifications.

3) **Gate BOM regeneration**
   - In `handle_order_status_changed` for transitions **to** Process, compute the current signature; if it matches the stored signature **and** BOMs already exist, skip `process_order()` (log debug when skipping).
   - In `handle_save_order_items`, compute signature before processing; if unchanged from stored and BOMs exist, skip processing/notifications (log debug).
   - If stored signature is missing/empty, run the lazy backfill if BOMs exist; otherwise allow regeneration. If signature changed or BOMs missing, proceed with generation and update the stored signature on success.
   - Scope of change detection: include qty so BOM component quantities stay in sync. If we later want qty-only changes ignored, adjust the signature inputs.

4) **Adjust removal list for Ready to Ship**
   - Update `build_removal_statuses()` to exclude `processing` (label “Ready to Ship”) so BOMs persist through Process → Ready to Ship → Process loops. Keep removals for cancel/refund/trash/on-hold/pending/quote and other non-production states; Completed still removes.
   - Verify with `wc_get_order_statuses()` (https://developer.woocommerce.com/docs/wc_get_order_statuses/).

5) **Testing**
   - Unit: signature builder deterministic output (including LED map normalization); unchanged signature skips processing with debug log; changed items trigger processing; versioned signature comparison works.
   - Integration/smoke on staging via WP-CLI:
     - Process → Ready to Ship → Process with no item edits: no new BOM IDs, no Slack/email.
     - Process → edit line item (qty or SKU) → Process: BOMs regenerate and single notification.
     - Process with existing BOMs but missing signature: first toggle computes signature without regen (if lazy backfill applied) or regenerates once (if not); confirm behavior per chosen path.
   - Confirm BOM links remain valid after Ready to Ship toggles.

## Risks / Notes
- Ensure signature respects custom SKU/Base Type so meaningful product edits still trigger notifications.
- If BOMs were manually deleted while signature unchanged, gating logic must allow regeneration (missing BOMs overrides match).
- Confirm dedup meta keys remain per-BOM; signature gating prevents creating new BOM IDs unnecessarily.
- Consider future signature changes: prefix with version to avoid mismatches when fields change.
- Signature data sources should mirror BOM payload sources: use the same accessors for Custom SKU/Base Type/LED Positions (WAPF meta) as `build_order_item_payload()` to keep inputs aligned.
