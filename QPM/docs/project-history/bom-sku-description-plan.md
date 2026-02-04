# BOM SKU Description Field Plan

## Goal
Add a Description field under the Order BOM SKU field, automatically populated with the product’s description (same behavior as component/LED description auto-fill).

## Current State
- Order BOM ACF group (`group_bom_custom.json`) has `sku` and `sku_description` (currently set to product name via `BOMRepository::sync_order_context()`).
- Component/LED rows already auto-fill their description inputs via the BOM autocomplete JS.
- Template copy workflow copies ACF fields; order BOM creation sets SKU/description via `sync_order_context()`.

## Proposed Changes
1) **ACF**
   - Add a new text/textarea field `sku_long_description` (label “Description”) directly under the `sku` field in the Order BOM group.
   - Width 100% (or align with SKU field styling).
   - Make it read/write (admin can edit).

2) **Population on creation/sync**
   - Update `BOMRepository::sync_order_context()` to set:
     - `sku_long_description` from product short description; fallback to product title or full description if short is empty.
     - Keep existing `sku_description` behavior (product name) for backward compatibility.
   - Template promotion/copy: ensure this field is copied between order BOM ↔ template (add to copy maps if needed).

3) **Admin auto-fill (manual edits)**
   - In BOM autocomplete JS, when selecting a SKU (top-level BOM SKU field), set the new description field with the `description` value from the AJAX result (same pattern used for component/LED description fields).
   - Ensure selector targets the top-level SKU/Description fields (not the repeaters).

4) **Backfill existing BOMs**
   - Add a WP-CLI script to populate `sku_long_description` for existing order BOMs by looking up the linked product (via SKU) and using short description → full description → title.
   - Support `DRY_RUN` flag; batch to avoid timeouts.

5) **Tests / Verification**
   - Smoke: create an order BOM via template copy; verify SKU Description is populated with product short description and no incomplete flag is set.
   - Manual: select a SKU in the BOM admin screen and confirm the Description auto-fills from the search result.
   - Backfill dry run shows counts; live run populates missing descriptions.

## Risks / Notes
- Ensure the new field is included in template copy/promotion maps if templates should carry it.
- Avoid overwriting admin edits on subsequent syncs unless intended (consider only setting when empty).
- Keep ASCII; avoid double HTML escaping of descriptions (use plain text).***
