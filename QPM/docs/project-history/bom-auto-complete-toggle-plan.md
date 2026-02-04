# BOM Auto-Complete Toggle Plan

## Goal
Automatically set “Needs Review” to “No” (complete) on save when a BOM has valid components/LEDs, removing the need for manual toggle.

## Current State
- Completion status is synced on `acf/save_post` via `BOMCompletionHelper::sync_completion_meta()` (runs at priority 15).
- Canonical rule: incomplete if ACF `is_incomplete` is checked, or components==0 AND leds==0, or `_missing_parts` present.
- Manual toggle can remain “Yes” even when components/LEDs are present unless the canonical compute flips `_is_incomplete`.

## Proposed Changes
1) **Auto-clear Needs Review when BOM is populated**
   - On `acf/save_post` (priority 15), use the helper’s recompute result. If complete because components/LEDs > 0 and no `_missing_parts`, set `is_incomplete` meta and `_is_incomplete` to 0 and clear `_missing_parts`.
   - Do this with `update_post_meta` (not `update_field`) and guard with a static flag to avoid recursive `acf/save_post` loops. Skip when `_missing_parts` exists or content is empty.

2) **Guardrails**
   - If `_missing_parts` is set, do not auto-clear; respect missing parts until resolved.
   - If ACF `is_incomplete` is explicitly set to 1 and components are absent, keep it as-is.
   - If components/LEDs are zero, do not auto-clear.

3) **Fill missing descriptions on save**
   - On `acf/save_post`, for each non-LED/LED row lacking a description, populate it from the selected SKU/product record (same source as BOM autocomplete).
   - Lookup order: product short description → full description → title; set the description only when empty.

4) **Implementation Hook**
   - Extend `BOMCompletionHelper::sync_completion_meta()` to return the computed flags (components_count, leds_count, missing_parts, acf_flag).
   - In `BOMModule::sync_completion_status()`, after sync, if helper flags “complete via content,” update `is_incomplete`/_`is_incomplete` to 0 and clear `_missing_parts` using `update_post_meta` (static guard against recursion).
   - Add a save handler (same priority) to backfill missing component/LED descriptions using product data when description fields are empty.

5) **Notifications Alignment**
   - The existing recompute-before-send (Slack/Email creation handlers) will see `_is_incomplete = 0` and skip notifications once the auto-clear runs.

6) **Tests/Verification**
   - Smoke: save a BOM with components/LEDs and Needs Review checked → after save, field reads No, `_is_incomplete = 0`, no missing parts.
   - Negative: save a BOM with zero components → Needs Review stays Yes, `_is_incomplete = 1`.
   - Missing parts: when `_missing_parts` present, auto-clear should not run.
   - Description backfill: save with components/LEDs that have blank descriptions → descriptions populated from product data after save.

## Risks / Notes
- Ensure this runs only on `quad_order_bom`.
- Avoid overriding a deliberate “incomplete” when components are actually absent; tie auto-clear strictly to populated rows and no missing parts.
