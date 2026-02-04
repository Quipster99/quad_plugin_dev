# QPM Vendor Price-Break Plan

## Goal
- Use the candidate reorder/required quantity to pick the correct vendor unit price from each vendor’s quantity pricing, and surface that price in the Compare Vendors modal and stored candidate data.

## Current Behavior (baseline)
- `required_quantity` is sent back in the modal payload but only used for stock sufficiency and scoring.
- Price selection always takes the first/lowest tier from each API:
  - Digi-Key: first `StandardPricing` entry.
  - Mouser: first `PriceBreaks` entry.
  - Future: first `pricing` entry.
- The chosen `unit_price` is copied to candidate meta and displayed unchanged in the modal; no break selection based on quantity.

## Implementation Steps
1. **Confirm API break payloads**
   - Digi-Key v4: `ProductVariations[0].StandardPricing[]` includes `BreakQuantity`, `UnitPrice`.
   - Mouser: `PriceBreaks[]` includes `Quantity`, `Price`.
   - Future: `pricing[]` includes `quantity` (or `minimum_quantity`) and `unit_price` (verify keys in latest response samples).
   - Capture any vendor min-order/multiple fields (e.g., Digi-Key `MinimumOrderQuantity`, `StandardPackage`) for future validation.

2. **Normalize and store price breaks**
   - Extend each vendor normalizer to include a `price_breaks` array of `{qty, unit_price}` in the normalized offer.
   - Preserve current `unit_price` field but set it to the break-selected price (next step) so downstream code stays compatible.
   - Keep normalization single-offer-per-SKU; we only pick one offer per vendor per SKU.

3. **Select price based on required quantity**
   - Add a helper (e.g., `pick_price_for_quantity($breaks, $required_qty)`) used during normalization:
     - Sort breaks ascending by qty.
     - Choose the highest break where `qty <= required_qty`; if none, choose the lowest break (smallest MOQ).
     - Return both `unit_price` and the selected break qty.
   - If vendor returns no breaks, fall back to current single price fields.

4. **Propagate selected price to offers**
   - Set `unit_price` in each normalized offer to the selected break’s price.
   - Add metadata fields for clarity: `selected_break_qty` and (optionally) `price_source` (e.g., `standard_pricing`, `price_breaks`, `pricing`).
   - Ensure `quantity_available`, `lead_time_days`, `sku/part_number` stay unchanged.

5. **Update scoring + persistence**
   - Scoring already reads `unit_price`; no change needed once it reflects the break price.
   - `apply_vendor_offer` will persist the selected `unit_price` and compute `line_total` using the reorder quantity—this stays correct once the break price is set upstream.

6. **Modal display**
   - Keep displaying `unit_price` (now quantity-aware).
   - Optional UX (if desired): show the break quantity used (e.g., tooltip “Price at qty 250”). Only add after confirming copy requirements.

7. **Tests / validation**
   - Add unit tests per vendor client to assert:
     - Break selection picks the correct tier for quantities below, within, and above breaks.
     - Fallback when breaks are missing.
   - Add an integration/smoke test to fetch mock availability and confirm the modal payload `unit_price` matches the expected break for a given `required_qty`.

## Open Questions
- Should we enforce vendor MOQ/multiples when `required_quantity` is below the first break (e.g., bump order qty or just price at MOQ)?
- Do we need to surface the selected break quantity in the UI now, or keep UI unchanged and rely on the corrected number?
- Any vendor-specific quirks (e.g., Mouser shipping-tier price differences or currency) we must handle now?
