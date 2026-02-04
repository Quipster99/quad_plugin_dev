# BOM Order Fields Plan

## Goal
Add three new order BOM fields — Billing Name, Shipping Name, and Company — populated from the order when an order BOM is created (or synced), replacing the single “Customer” field.

## Current State
- Order BOM ACF fields include `customer` (single string) populated via `BOMRepository::sync_order_context()` (order_id, customer, sku, sku_description).
- ACF group: `acf-json/group_bom_custom.json` (fields include `customer`).
- BOM creation paths: `OrderAutomation` → `BOMGenerator` → strategies → `BOMRepository::sync_order_context()`.
- Existing BOMs store order linkage via `_qpm_order_id` / `_order_id`.

## Proposed Changes
1) **ACF fields**
   - Add three new fields to the BOM custom group:
     - `billing_name` (text)
     - `shipping_name` (text)
     - `company` (text)
   - Deprecate `customer` for new writes; keep it populated for backward compatibility (optional) or mark as legacy.

2) **Data population on creation/sync**
   - Update `BOMRepository::sync_order_context()` to set:
     - Billing Name: concatenate billing first/last (trim extra spaces).
     - Shipping Name: concatenate shipping first/last; if both empty, fallback to billing name.
     - Company: prefer billing company; if empty, fallback to shipping company; if both empty, leave blank.
     - Optionally continue setting legacy `customer` to Billing Name for compatibility.

3) **Admin display**
   - Ensure new fields appear in the BOM edit screen (ACF layout consistent with existing fields).
   - Optional: hide or relabel legacy `customer` as “Legacy Customer (billing)” if needed.

4) **Backfill existing BOMs**
   - Add a WP-CLI utility (idempotent, batched) to populate new fields for existing BOMs:
     - Lookup order via `_qpm_order_id` (fallback `_order_id`).
     - Apply same population rules.
     - Log counts updated; support `--dry-run`.

5) **Tests**
   - Unit/functional: `sync_order_context()` sets expected values for various order data combinations (billing only, shipping only, company fallback).
   - Smoke (WP-CLI): create a test order → generate BOM → verify fields populated; backfill script updates legacy BOMs.

## Risks / Notes
- Ensure ACF JSON and PHP are aligned; keep ASCII keys.
- Handle missing orders gracefully in backfill (skip with warning).
- Avoid altering other BOM fields; keep change localized to context sync/backfill.
- Confirm no impact on notification logic; fields are informational only.
