# Vendor SKU Mapping – Vendor Dropdown Plan

## Goal
Ensure the vendor dropdown on the “Add New Vendor SKU Mapping” screen includes **all** vendors (not just DigiKey, Mouser, Future).

## Current Behavior
- In the admin list filter for Vendor SKU mappings (`quad_vendor_sku` CPT), the vendor options are hard-coded to `digikey`, `mouser`, `future` (`includes/Modules/Purchasing/Admin/VendorSkuMappingAdmin.php::add_vendor_filter`).
- The “Add New Vendor SKU Mapping” form uses an ACF field for `vendor` (select) tied to the mapping post type; its choices are likely the same hard-coded trio.
- Vendor master list exists as CPT `quad_vendor` (ACF group `group_vendor_list.json`).

## Proposed Changes
1) **Canonical vendor key and label**
   - Add/use `vendor_slug` on `quad_vendor` CPT as the stored key (matches existing mappings like `digikey`, `mouser`, `future`).
   - Use the Vendor Name field from the `quad_vendor` CPT for display (correct capitalization).

2) **Populate vendor_slug**
   - Add `vendor_slug` to the vendor ACF group if missing.
   - Backfill legacy vendors with slugs (`digikey`, `mouser`, `future`) and populate others as needed to ensure uniqueness.

3) **Dynamic vendor helper**
   - Create a helper that returns `[vendor_slug => vendor_name]` from published `quad_vendor` posts.
   - Skip vendors without a slug; optionally log/debug missing slugs. Provide a hardcoded trio fallback if the list is empty.

4) **Update ACF vendor field**
   - Hook `acf/load_field` for the vendor select on `quad_vendor_sku` to use the helper’s choices (labels from Vendor Name, keys from vendor_slug).
   - Ensure it runs in admin and during save for validation.

5) **Update admin list filter and formatting**
   - Replace hard-coded options in `VendorSkuMappingAdmin::add_vendor_filter` with the helper’s choices (preserve “All Vendors”).
   - Update `format_vendor_name()` to use helper lookup (vendor_slug → vendor_name) with fallback `ucfirst` when unknown.

6) **Compatibility**
   - Existing mappings with legacy slugs continue to resolve because slugs are preserved/backfilled to match legacy keys.
   - If any mapping uses an unknown slug, display fallback label but keep value intact.

7) **Tests/Verification**
   - Smoke: create a new vendor in `quad_vendor`, verify it appears in the vendor dropdown and can be saved; confirm admin filter includes it.
   - Verify existing mappings with legacy slugs still display correct names.

## Risks / Notes
- Ensure vendor_slug is unique; warn if duplicates.
- Handle empty vendor list gracefully (fallback to legacy trio or warn).
- Keep IDs stable by using vendor_slug; labels always from Vendor Name.***
