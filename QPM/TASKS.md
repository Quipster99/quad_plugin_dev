# Tasks

- [✅] Investigate PO validation error when receiving SKU LXT-O-9 (PO 274809)
- [✅] Add logging instrumentation for fully received PO validation edge case
- [✅] Re-add missing test order SKUs back into Required SKU backlog
- [✅] Mirror Required SKU admin edits into candidate backlog meta
- [✅] Capitalize API vendor label and remove duplicate entry in candidate vendor column
- [✅] Fix vendor column duplicate text rendering (ACF auto-column conflict resolved)
- [✅] Investigate PO status automation not updating when qty received changes
- [✅] Display selected vendor name in Compare Vendors button text
- [✅] Sync Required SKU backlog when purchase order quantities change
- [✅] Stop Required SKU adjustments from purchase order receiving edits
- [✅] Default PO Candidate "Include On PO" flag to No
PO-278652
- [✅] Fix PO deletion when ACF clears all SKU rows (PO #278652 issue resolved)
- [✅] Implement Simple Country Pricing plugin for US-specific markup adjustments
- [✅] Normalize WAPF field group cart data to prevent YayCurrency fatal error
- [✅] Add admin settings page for Simple Country Pricing US markup control
- [✅] Override WAPF totals to apply US markup to option pricing
- [✅] Disable legacy DTM PBC cart pricing overrides while tax manager handles surcharges
- [✅] Draft DTM tax & WAPF sync implementation plan
- [✅] Fix DTM surcharge missing on US variation pricing (fallback to parent categories)
- [✅] Add DTM country console debug logging for troubleshooting
- [✅] Force Non-US product WAPF category selection to NonUS to bypass DTM options surcharge
- [✅] Investigate missing Select Vendor button on PO candidates list (vendor column not registered)
- [✅] Fix BOM validation to mark empty BOMs (0 components, 0 LEDs) as incomplete
- [✅] Remove "no vendor offers" admin banner from PO Candidates page
- [✅] Add Slack incoming webhook helper snippet for reusable notifications
