# BOM Incomplete Notification Fix Plan

## Goal
Ensure Slack/Email “BOMs Waiting Review” alerts only fire for BOMs that truly require manual review (missing components/LEDs or explicitly flagged), and stop alerting when BOMs are completed in the admin.

## Current Problem
- Incomplete status is stored in two places: ACF field `is_incomplete` (admin UI) and meta `_is_incomplete` (used by notification filters).
- Admin edits toggle `is_incomplete`, but `_is_incomplete` is never synced on save, so a BOM created as incomplete keeps `_is_incomplete = 1` even after being marked complete. Notifications keep firing.
- Dedup is per BOM ID; regeneration/status churn can also retrigger alerts if `_is_incomplete` stays truthy.

## Proposed Fix

1) **Define canonical completeness rule**
   - Treat ACF `is_incomplete` as authoritative; compute `incomplete = (acf_is_incomplete == 1) || ((components == 0 && leds == 0)) || (has_missing_parts)`.
   - `_is_incomplete` is a cached copy of this computed value for filtering/queries; keep it in sync after every save.
   - When admin sets ACF `is_incomplete` to 0, force-clear `_is_incomplete` and `_missing_parts`.

2) **Sync meta on save_post (admin edits)**
   - Hook `save_post_quad_order_bom` after ACF saves (ACF typically runs at priority 10; hook at 20) to:
     - Read ACF `is_incomplete` (fallback to meta) and component/LED counts using the same normalizers used in generation.
     - Compute canonical incomplete (rule above).
     - Update `_is_incomplete`, `_previous_is_incomplete`, and `_missing_parts` accordingly (delete `_missing_parts` when complete).
     - Avoid autosave/revision.

3) **Align notification filters**
   - Add a helper (e.g., `quad_bom_is_incomplete( int $bom_id ): bool`) that applies the canonical rule and uses `_is_incomplete` as the cached source.
   - Update Email/Slack filters and manual transition handler to use this helper so alerts only fire when moving to genuinely incomplete.
   - When transitioning to complete, leave dedup meta as-is; when transitioning to incomplete, allow re-notify (meta is per-BOM; completion state should not block future alerts).

4) **Backfill existing BOMs**
   - Add a WP-CLI utility (idempotent, safe to re-run) to scan `quad_order_bom` posts in batches (e.g., 200 per chunk):
     - Recompute completeness per rule.
     - Sync `_is_incomplete`/`_previous_is_incomplete`/`_missing_parts`.
     - Log counts of changed BOMs for audit; include runtime and a dry-run option. Rollback path is re-running with corrected logic (idempotent).

5) **Tests**
   - Unit: helper that determines incomplete state given meta/ACF values; save_post sync logic sets/clears `_is_incomplete` correctly for complete vs incomplete cases; dedup re-alert after complete → incomplete transition.
   - Smoke (WP-CLI): create BOM with empty components → expect notification; simulate admin save setting complete (fire save_post) → expect no alert; toggle back to incomplete → alert fires again.

## Notes / Risks
 - Ensure component/LED counts use the same normalizers as generation to avoid false zeros.
 - Keep dedup meta untouched; behavior depends on accurate `_is_incomplete` gating; re-alert allowed when moving complete → incomplete.
 - Backfill should be idempotent and safe on staging before production; batch to avoid timeouts.
 - Clarify `_missing_parts` source: populated by automation when placeholder/missing components are recorded; cleared when admin marks complete or when components/LEDs are present and rule resolves to complete.
 - Regeneration/status churn: regeneration should recompute and store `_is_incomplete` via the helper to keep notifications aligned with actual completeness.
