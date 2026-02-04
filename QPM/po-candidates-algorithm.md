# PO Candidates Algorithm Review

This document details how each column value is determined for PO Candidate SKUs in the `quad_po_candidate` post type.

---

## TL;DR

| Column | Storage Location | Calculation Method |
|--------|------------------|-------------------|
| **WC Stock Status** | Candidate ACF field | WC stock quantity (display only) |
| **Currently On Order** | Candidate ACF field | Sum of outstanding qty from active POs |
| **Last PO Qty** | Candidate ACF field | Ordered qty from last matching PO |
| **Lead Time (Days)** | Candidate ACF field | Passed from candidate or vendor context |
| **Last PO Date** | Candidate ACF field | Date of last matching PO |
| **Low Stock Alert** | Product meta | Direct lookup: `stock_alert` |
| **Preferred Stock** | Product meta | Direct lookup: `preferred_stock` |
| **Order Increment** | Product meta | Direct lookup: `order_increment` |
| **Reorder Qty** | Candidate ACF field | From `required_quantity` during sync |
| **Required for Production** | N/A | **NOT IMPLEMENTED** |
| **Allocated to Production** | Calculated on-the-fly | OMS queries; used in Physical Bin Count |

---

## Process Flow Diagram
Install the VS Code `Markdown Preview Mermaid Support` plugin to view this flowchart in preview mode.

```mermaid
flowchart TB
    subgraph DataSources["Data Sources"]
        Orders[("WooCommerce Orders<br/>(Contributing Statuses)")]
        BOMs[("Order BOMs<br/>(quad_order_bom)")]
        Products[("Product Meta<br/>(stock_alert, preferred_stock,<br/>order_increment)")]
        WCStock[("WC Stock<br/>(_stock)")]
        POs[("Purchase Orders<br/>(quad_purchase_order)")]
        OMS[("OMS Tables<br/>(oms_batch_items,<br/>oms_assemblies)")]
    end

    subgraph RequiredSKURebuild["1. Required SKU Rebuild (Hourly)"]
        direction TB
        ScanOrders["Scan orders in<br/>contributing statuses"]
        ExtractBOMs["Extract BOM components<br/>for each order"]
        AggregateSKUs["Aggregate total qty<br/>needed per SKU"]
        StoreBacklog["Store in Required SKU<br/>backlog"]
    end

    subgraph POCandidateRebuild["2. PO Candidate Rebuild"]
        direction TB
        ReadBacklog["Read backlog from<br/>RequiredSkuManager"]
        ForEachSKU["For each SKU in backlog"]
        RunAssessment["Run ReorderAssessment"]
        CheckReorder{"Needs<br/>reorder?"}
        CreateCandidate["Create/Update<br/>PO Candidate"]
        Skip["Skip SKU"]
    end

    subgraph ReorderAssessment["3. Reorder Assessment Calculation"]
        direction TB

        subgraph Inputs["Gather Inputs"]
            GetLS["ls = stock_alert<br/>(from product)"]
            GetPL["pl = preferred_stock<br/>(from product)"]
            GetIN["in = order_increment<br/>(from product, min 1)"]
            GetSS["ss = Physical Bin Count<br/>(calculated)"]
            GetCO["co = Currently On Order<br/>(from active POs)"]
            GetOS["os = Backlog requirement<br/>(from Required SKU)"]
        end

        subgraph BinCount["Physical Bin Count (ss)"]
            WCStockVal["WC Stock"]
            AllocOrder["+ Allocated to Orders"]
            AllocInactive["+ In Inactive Orders"]
            AllocProd["+ Allocated to Production"]
            BinResult["= Physical Bin Count"]

            WCStockVal --> AllocOrder --> AllocInactive --> AllocProd --> BinResult
        end

        subgraph Conditions["Check Conditions"]
            Cond1["condition1:<br/>(ss + co - os) <= ls"]
            Cond2["condition2:<br/>(ss <= ls) OR (os > 0)"]
            BothTrue{"Both<br/>true?"}
        end

        subgraph Formula["Calculate Reorder Qty"]
            CalcRaw["reorder_raw =<br/>pl - (ss + co) + os"]
            RoundUp["recommended_qty =<br/>ceil(reorder_raw / in) * in"]
        end
    end

    subgraph Storage["4. Candidate Storage"]
        CandidatePost[("quad_po_candidate<br/>Post")]
        ACFFields["Sync to ACF Fields:<br/>- reorder_qty<br/>- wc_stock_status<br/>- currently_on_order<br/>- etc."]
    end

    subgraph ProductionBatch["Production Batch Process (OM System)"]
        BatchCreate["Batch Created"]
        CompDecrement["Component inventory<br/>DECREMENTED immediately"]
        WCUpdate["WooCommerce stock<br/>updated via API"]

        BatchCreate --> CompDecrement --> WCUpdate
    end

    %% Data flow connections
    Orders --> ScanOrders
    BOMs --> ExtractBOMs
    ScanOrders --> ExtractBOMs --> AggregateSKUs --> StoreBacklog

    StoreBacklog --> ReadBacklog
    ReadBacklog --> ForEachSKU --> RunAssessment

    Products --> GetLS
    Products --> GetPL
    Products --> GetIN
    WCStock --> GetSS
    POs --> GetCO
    StoreBacklog -.-> GetOS

    OMS --> AllocProd

    GetLS & GetPL & GetIN & GetSS & GetCO & GetOS --> Cond1
    Cond1 --> Cond2 --> BothTrue

    BothTrue -->|Yes| CalcRaw --> RoundUp
    BothTrue -->|No| Skip

    RoundUp --> CheckReorder
    CheckReorder -->|Yes| CreateCandidate --> CandidatePost --> ACFFields
    CheckReorder -->|No| Skip

    %% Production batch affects WC stock before PO candidates are calculated
    WCUpdate -.->|"Stock already<br/>reduced"| WCStock

    %% Styling
    classDef dataSource fill:#e1f5fe,stroke:#01579b,color:#000000
    classDef process fill:#f3e5f5,stroke:#4a148c,color:#000000
    classDef calculation fill:#fff3e0,stroke:#e65100,color:#000000
    classDef storage fill:#e8f5e9,stroke:#1b5e20,color:#000000
    classDef external fill:#fce4ec,stroke:#880e4f,color:#000000

    class Orders,BOMs,Products,WCStock,POs,OMS dataSource
    class ScanOrders,ExtractBOMs,AggregateSKUs,StoreBacklog,ReadBacklog,ForEachSKU,RunAssessment,CreateCandidate,Skip process
    class GetLS,GetPL,GetIN,GetSS,GetCO,GetOS,Cond1,Cond2,BothTrue,CalcRaw,RoundUp,WCStockVal,AllocOrder,AllocInactive,AllocProd,BinResult calculation
    class CandidatePost,ACFFields storage
    class BatchCreate,CompDecrement,WCUpdate external
```

### Diagram Legend

| Color | Meaning |
|-------|---------|
| Blue | Data sources (databases, post types) |
| Purple | Process steps (services, actions) |
| Orange | Calculations (formulas, conditions) |
| Green | Storage (final output) |
| Pink | External system (OM production batch) |

### Key Takeaways from the Diagram

1. **Two Rebuild Cycles:** The system has two separate rebuild processes:
   - **Required SKU Rebuild** (hourly) - aggregates component needs from orders
   - **PO Candidate Rebuild** - runs the reorder formula and creates candidates

2. **Multiple Data Sources:** The reorder calculation pulls from 6 different data sources

3. **Production Batch Integration:** The OM system's production batch process adjusts component inventory **before** PO candidates are calculated. When a batch is created, component stock is immediately decremented in both the OMS tables and WooCommerce, ensuring the PO Candidates algorithm sees accurate inventory levels

---

## Plain Language Descriptions

### WC Stock Status
The current quantity we have in stock according to WooCommerce. This is the number shown on the product's inventory tab in WooCommerce.

### Currently On Order
How many units of this SKU are already on purchase orders that haven't been fully received yet. This looks at all POs with status "Generated", "Pending", "Ordered", or "Partial" and adds up the quantities that are still outstanding (ordered minus received).

### Last PO Qty
The quantity that was ordered on the most recent purchase order for this SKU. Searches the last 20 published POs to find the most recent one containing this SKU. This helps you see what quantity was typically ordered last time.

### Lead Time (Days)
The expected number of days between placing an order with the vendor and receiving the goods. This value is calculated from historical receipt data - the system averages the actual time between PO creation and receipt for this SKU/vendor combination. If there's no receipt history, this field will be empty.

### Last PO Date
The date of the most recent purchase order that included this SKU. Helps identify how long ago we last ordered this item.

### Low Stock Alert
The threshold quantity that triggers a reorder recommendation. When stock drops to or below this level, the system flags the SKU as needing to be reordered. This value is set on the product itself and can be edited directly on this page.

### Preferred Stock
The target stock level we want to maintain for this SKU. When calculating how much to reorder, the system tries to bring stock back up to this level. This value is set on the product itself and can be edited directly on this page.

### Order Increment
The minimum order multiple for this SKU. For example, if set to 10, orders will be rounded up to the nearest 10 units (so a calculated need of 23 would become 30). This value is set on the product itself and can be edited directly on this page.

### Reorder Qty
The recommended quantity to order. The calculation works as follows:

1. **Start with the Preferred Stock level** - This is our target, where we want inventory to be
2. **Subtract current stock** - What we already have on hand (Physical Bin Count)
3. **Subtract what's already on order** - Units coming in from existing POs (Currently On Order)
4. **Add any backlog requirements** - Extra demand from customer orders that need this SKU (see below)

This gives us the raw quantity needed. The system then rounds this number up to the nearest Order Increment (e.g., if we need 23 units but the increment is 10, we order 30).

**What are "Backlog Requirements"?**

The backlog represents SKUs needed for customer orders that are currently in production. This data comes from the **Required SKU system**, which:

- Scans all customer orders in "contributing statuses" (e.g., Processing, In Production)
- Extracts the Bill of Materials (BOM) for each order
- Aggregates the total quantity of each component SKU needed across all active orders
- Runs an hourly rebuild to stay synchronized with order changes

For example, if there are 3 orders in production that each need 5 units of a particular LED, the backlog requirement for that LED would be 15 units. This ensures we order enough stock to fulfill those pending orders.

**Example:**
- Preferred Stock: 100 units
- Current Stock: 25 units
- Already On Order: 20 units
- Backlog Requirement: 15 units (from 3 customer orders needing this SKU)
- Order Increment: 10

Calculation: 100 - 25 - 20 + 15 = 70 units needed → rounds to 70 (already a multiple of 10)

### Required for Production
*Not currently implemented in the system.*

### Allocated to Production
The quantity of this SKU that is committed to production batches in the legacy Order Management system. This includes both direct assemblies (where the SKU is the finished product) and component usage (where the SKU is a part used in other assemblies). This value is not displayed as a column but is used internally when calculating the Physical Bin Count, which feeds into the reorder calculations.

---

## Technical Description of Column Calculations

### WC Stock Status

**Storage:** ACF field `field_candidates_wc_stock_status` on candidate post
**Meta Key:** `wc_stock_status`

**Data Source:**
- `context['wc_stock_quantity']` - actual WooCommerce stock quantity via `WC_Product::get_stock_quantity()`

**Fallback (defensive programming):**
- `metrics['ss']` - the Physical Bin Count (see below)
- This fallback exists for edge cases (legacy data, incomplete assessments) but is not used during normal operation since `ReorderAssessmentService::assess()` always populates the WC stock quantity.

**Note:** The WC Stock Status column displays the WooCommerce stock quantity for user reference. The reorder calculations use the Physical Bin Count (`metrics['ss']`) instead - see the Physical Bin Count Formula section below.

---

### Currently On Order

**Storage:** ACF field `field_candidates_currently_on_order` on candidate post
**Meta Key:** `currently_on_order`

**Calculation:** `ReorderAssessmentService::calculate_currently_on_order()`

**Logic:**
1. Query all `quad_purchase_order` posts with status in `['generated', 'pending', 'ordered', 'partial']`
2. For each PO, retrieve items from `_qpm_po_items` post meta
3. Match items by SKU (case-insensitive comparison)
4. For matching SKUs: `outstanding = ordered_quantity - received_quantity` (only if remaining > 0)
5. Return sum of all outstanding quantities across all active POs

**Stored in metrics as:** `metrics['co']`

---

### Last PO Qty

**Storage:** ACF field `field_candidates_last_po_qty` on candidate post
**Meta Key:** `last_po_qty`

**Calculation:** `PurchaseOrderManager::find_last_purchase_order_stats()`

**Logic:**
1. Query last 20 `quad_purchase_order` posts with `post_status = 'publish'`
2. Order by date descending
3. For each PO, check `_qpm_po_items` meta for matching SKU
4. Return the `quantity` from the first matching item found

**Note:** This query does NOT filter by `_qpm_po_status` (generated, pending, ordered, etc.) - it only checks WordPress post status. This is different from the "Currently On Order" calculation which filters by PO workflow status.

**Synced via:** `$summary['last_po_qty']` passed to `CandidateRepository::sync_fields()` (line 272)

---

### Lead Time (Days)

**Storage:** ACF field `field_candidates_lead_time_days` on candidate post
**Meta Key:** `lead_time_days`

**Data Sources:**

1. **During candidate sync:** Can be set from `candidate['lead_time_days']` or `context['lead_time_days']`

2. **On candidate save (overrides sync):** Recalculated via `PurchaseOrderAdmin::calculate_lead_time_on_candidate_save()`
   - Runs at priority 15 on `acf/save_post` (after ACF saves at priority 10)
   - Uses `HistoricalLeadTimeService::calculate_lead_time($sku, $vendor)`
   - Calculates average days from PO creation to receipt based on historical data
   - **If history exists:** Updates field with calculated average
   - **If no history:** Clears the field to empty string (removes stale data)

**Value Type:** Integer (number of days) or empty

**Note:** The save-time recalculation means any value set during sync may be overwritten when the candidate is saved in the admin UI. The field is cleared entirely when there's no receipt history for the SKU/vendor combination.

---

### Last PO Date

**Storage:** ACF field `field_candidates_last_po_date` on candidate post
**Meta Key:** `last_po_date`

**Calculation:** `PurchaseOrderManager::find_last_purchase_order_stats()`

**Logic:**
- Same query as Last PO Qty (last 20 published POs)
- Returns `get_the_date('Y-m-d', $po_post_id)` from the PO containing the matching SKU

**Format:** `Y-m-d` (e.g., 2024-01-15)

**Note:** Uses the same PO lookup as Last PO Qty - does NOT filter by `_qpm_po_status`.

**Synced via:** `$summary['last_po_date']` passed to `CandidateRepository::sync_fields()` (line 273)

---

### Low Stock Alert

**Storage:** Product post meta (NOT on candidate post)
**Meta Key:** `stock_alert` on product post

**Query:**
```php
get_post_meta($product_id, 'stock_alert', true);
```

**Usage:**
- Direct product meta lookup
- Used in ReorderAssessment as `metrics['ls']`
- Used in reorder condition: `condition1 = (ss + co - os) <= ls`
- Displayed via live adjustment column: `qpm_stock_alert`
- User-editable via AJAX handler `handle_save_product_threshold()`

---

### Preferred Stock

**Storage:** Product post meta (NOT on candidate post)
**Meta Key:** `preferred_stock` on product post

**Query:**
```php
get_post_meta($product_id, 'preferred_stock', true);
```

**Usage:**
- Direct product meta lookup
- Used in ReorderAssessment as `metrics['pl']`
- Used in reorder calculation: `reorder_qty = pl - (ss + co) + os`
- Displayed via live adjustment column: `qpm_preferred_stock`
- User-editable via AJAX handler

---

### Order Increment

**Storage:** Product post meta (NOT on candidate post)
**Meta Key:** `order_increment` on product post

**Query:**
```php
get_post_meta($product_id, 'order_increment', true);
```

**Usage:**
- Direct product meta lookup, default to 1 if empty or 0
- Used in ReorderAssessment as `metrics['in']`
- Applied to round reorder quantity: `ceil(reorder_qty / in) * in`
- Displayed via live adjustment column: `qpm_order_increment`
- User-editable via AJAX handler
- Minimum value enforced: 1

---

### Reorder Qty

**Storage:** ACF field `field_candidates_reorder_qty` on candidate post
**Meta Key:** `reorder_qty`

**Data Source:** Two-step lookup in `CandidateRepository::get_candidate_items()`:
1. Check ACF field: `get_field('reorder_qty', $post_id)`
2. Fallback to post meta: `get_post_meta($post_id, 'reorder_qty', true)`

**Calculation Flow:**

The Reorder Qty is the **output** of the reorder assessment formula, not a direct copy of the backlog. Here's the complete flow:

1. **Required SKU Rebuild** (`RequiredSkuRebuildService`):
   - Scans all orders in "contributing statuses"
   - Extracts BOM components for each order
   - Aggregates total quantity needed per SKU
   - Stores in Required SKU backlog as `required_quantity`

2. **PO Candidate Rebuild** (`PurchaseOrderManager::rebuild_candidates()`):
   - Reads the backlog from `RequiredSkuManager::get_backlog()`
   - For each SKU, passes backlog `required_quantity` to assessment as `os` (backlog requirement)

3. **Reorder Assessment** (`ReorderAssessmentService::assess()`):
   - Applies the reorder formula:
     ```
     reorder_raw = max(0, pl - (ss + co) + os)
     recommended_quantity = ceil(reorder_raw / in) * in
     ```
   - Returns `recommended_quantity` as the assessment result

4. **Candidate Storage** (`PurchaseOrderManager` line 176):
   - Sets `$candidate['required_quantity'] = $recommended` (the formula OUTPUT)
   - This is then synced to the ACF field via `CandidateRepository::sync_fields()`

**Key Point:** The stored Reorder Qty is the **calculated recommended order quantity**, not the raw backlog requirement. The backlog requirement (`os`) is just one input to the formula.

**User Edits:** Users can manually edit this field, which persists until the next candidate rebuild.

---

### Required for Production

**Status:** NOT IMPLEMENTED

This field does not appear to be implemented in the current codebase. Search for "required_for_production" returns no results.

---

### Allocated to Production

**Storage:** Calculated on-the-fly, NOT stored as ACF field

**Calculation:** `ReorderAssessmentService::get_production_allocation()`

**Logic:** Queries OMS integration tables (external to WordPress):

1. **Direct allocation (SKU as assembly):**
   ```sql
   SELECT SUM(build_qty - qty_received)
   FROM oms_batch_items
   WHERE assembly_sku = %s AND build_qty > qty_received
   ```

2. **Component allocation (SKU as component):**
   ```sql
   SELECT a.assembly_sku, a.component_quantity,
          SUM(bi.build_qty - bi.qty_received) as in_production
   FROM oms_assemblies a
   LEFT JOIN oms_batch_items bi
     ON a.assembly_sku = bi.assembly_sku
     AND bi.build_qty > bi.qty_received
   WHERE a.component_sku = %s
   GROUP BY a.assembly_sku, a.component_quantity
   ```
   - For each component: `total += in_production * component_qty`

**Used in:** Physical Bin Count Formula (see section above)

---

## Physical Bin Count Formula

The Physical Bin Count (`metrics['ss']`) represents the actual quantity of a SKU physically in the warehouse. This value is used in the reorder assessment calculations (not displayed as a column).

**Why it differs from WC Stock:** WooCommerce stock is reduced when orders are placed. The bin count adds back allocations to show what's physically on the shelf.

**Calculation:** `ReorderAssessmentService::get_physical_bin_count()`

**Formula:**
```
bin_count = wc_stock
          + allocated_to_order (ACTIVE_ORDER_STATUSES)
          + in_inactive_orders (INACTIVE_ORDER_STATUSES)
          + allocated_to_production (from OMS)
```

**Components:**

| Component | Description | Source |
|-----------|-------------|--------|
| `wc_stock` | WooCommerce stock quantity | `$product->get_stock_quantity()` |
| `allocated_to_order` | Qty allocated to active orders | Orders in ACTIVE_ORDER_STATUSES |
| `in_inactive_orders` | Qty in held/quoted orders | Orders in INACTIVE_ORDER_STATUSES |
| `allocated_to_production` | Qty committed to OMS batches | OMS `oms_batch_items` table |

**Order Status Groups:**
- **ACTIVE_ORDER_STATUSES:** `['wc-process', 'wc-processing', 'wc-hold', 'wc-declined', 'wc-failed', 'wc-in-production']`
- **INACTIVE_ORDER_STATUSES:** `['wc-on-hold', 'wc-delayed', 'wc-ywraq-new', 'wc-ywraq-pending', 'wc-ywraq-expired', 'wc-ywraq-accepted', 'wc-ywraq-rejected']`

---

## Reorder Assessment Formula

The complete reorder logic in `ReorderAssessmentService::assess()`:

### Metrics
| Symbol | Name | Source |
|--------|------|--------|
| `ls` | low_stock_alert | product meta: `stock_alert` |
| `pl` | preferred_stock | product meta: `preferred_stock` |
| `in` | order_increment | product meta: `order_increment` (min: 1) |
| `ss` | physical_bin_count | calculated (see Physical Bin Count Formula above) |
| `co` | currently_on_order | from active POs |
| `os` | required_quantity | backlog item |

### Conditions
```
condition1 = (ss + co - os) <= ls
condition2 = (ss <= ls) || (os > 0)
```

### Recommendation
```
IF condition1 AND condition2:
    reorder_raw = max(0, pl - (ss + co) + os)
    recommended_qty = ceil(reorder_raw / in) * in
    needs_reorder = (recommended_qty > 0)
ELSE:
    needs_reorder = false
```

---

## Key Meta Keys Reference

### On Product Posts (post_id = product ID)

| Meta Key | Purpose |
|----------|---------|
| `stock_alert` | Low Stock Alert threshold |
| `preferred_stock` | Target stock level |
| `order_increment` | Reorder rounding multiple |
| `vendor` | Product vendor |
| `vendor_part_no` | Product vendor SKU |
| `cost` | Product cost (for vendor price) |
| `_stock` | WooCommerce stock quantity |

### On PO Candidate Posts (post_id = candidate post)

| Meta Key | Purpose |
|----------|---------|
| `_qpm_candidate_sku` | Internal SKU |
| `_qpm_candidate_vendor` | Vendor identifier |
| `_qpm_candidate_generated_at` | Timestamp |
| `_qpm_candidate_priority` | Priority value |
| `_qpm_candidate_required_quantity` | Backlog quantity |
| `_qpm_candidate_items` | Full candidate item array |
| `_qpm_candidate_summary` | Summary with last_po_qty, last_po_date |
| `_qpm_candidate_assessment` | Full assessment object (metrics, context, conditions, notes) |

### On PO Posts (post_id = PO post)

| Meta Key | Purpose |
|----------|---------|
| `_qpm_po_status` | PO status (generated, pending, ordered, partial, received, completed) |
| `_qpm_po_items` | Array of items with sku, quantity, received fields |

---

## ACF Field Keys Mapping

From `CandidateRepository::FIELD_MAP`:

| Field Name | ACF Field Key |
|------------|---------------|
| `our_sku` | `field_candidates_our_sku` |
| `vendor_sku` | `field_candidates_vendor_sku` |
| `product_description` | `field_candidate_product_description` |
| `wc_stock_status` | `field_candidates_wc_stock_status` |
| `reorder_qty` | `field_candidates_reorder_qty` |
| `currently_on_order` | `field_candidates_currently_on_order` |
| `last_po_qty` | `field_candidates_last_po_qty` |
| `last_po_date` | `field_candidates_last_po_date` |
| `vendor` | `field_candidate_vendor` |
| `custom_vendor` | `field_candidates_custom_vendor` |
| `lead_time_days` | `field_candidates_lead_time_days` |
| `vendor_price` | `field_candidate_vendor_price` |
| `vendor_stock` | `field_candidates_vendor_stock` |
| `line_total` | `field_candidate_line_total` |
| `comments` | `field_candidates_comments` |
| `include_on_po` | `field_candidates_include_on_po` |

---

## Data Flow

1. **Candidate Generation:**
   - `ReorderAssessmentService::assess()` calculates all metrics and context
   - Returns `ReorderAssessment` object with metrics array, context array, and notes

2. **Candidate Persistence:**
   - `CandidateRepository::upsert_candidate()` receives candidate data with assessment
   - Stores raw data in post meta: `_qpm_candidate_items`, `_qpm_candidate_summary`, `_qpm_candidate_assessment`
   - Calls `sync_fields()` to map assessment data to ACF fields

3. **Admin Display:**
   - Hidden columns (to prevent overflow): wc_stock_status, currently_on_order, last_po_qty, last_po_date, custom_vendor, lead_time_days, vendor_stock, comments
   - Live adjustment columns: qpm_stock_alert, qpm_preferred_stock, qpm_order_increment
   - These fetch current product meta values in real-time via `get_post_meta($product_id, $meta_key, true)`

---

## Production Batch Component Inventory Management

### How the OM System Manages Component Inventory

When production batches are created in the legacy Order Management (OM) system, component inventory is adjusted **immediately at batch creation time**, not when orders are fulfilled. This ensures the PO Candidates algorithm always sees accurate inventory levels.

### The Production Batch Process

The batch creation process follows this sequence:

1. **User initiates batch creation** (`prod-generate.php`)
   - User clicks "Create Batch" button in the OM interface

2. **Assembly list generation** (`gen_asmlist.php`)
   - System analyzes what modules can be built with available components
   - For each buildable assembly, component inventory is **immediately decremented**:
     ```php
     // Component inventory decremented during batch generation
     $curstockarr[$stkidx]['on_hand'] -= $final_comp_qty;
     $curstockarr[$stkidx]['cur_stock'] -= $final_comp_qty;
     ```
   - Changes are committed to the `oms_currentstock` table

3. **WooCommerce stock synchronization** (`gen_batch.php`)
   - After batch data is committed, WooCommerce product stock is **immediately updated**:
     ```php
     $product = wc_get_product($product_id);
     $product->set_stock_quantity($current_stock);
     $product->save();
     ```

4. **Batch deletion handling** (`post_prod_batch.php`)
   - If a SKU is removed from a batch, component inventory is **restored** back to WooCommerce

### Key Files in the OM System

| File | Purpose | Location |
|------|---------|----------|
| `prod-generate.php` | Batch generation UI/controller | `/public/om/` |
| `gen_asmlist.php` | Assembly list generation with inventory decrement | `/public/om/` |
| `gen_batch.php` | Batch creation and WooCommerce stock update | `/public/om/` |
| `post_prod_batch.php` | Batch item deletion with inventory restoration | `/public/om/` |

### Implications for PO Candidates

Because the OM system adjusts component inventory at batch creation time:

1. **WooCommerce stock is always accurate** - Component quantities in WC reflect what's physically available, not what's theoretically on the shelf

2. **Physical Bin Count calculation is correct** - The bin count formula doesn't need to account for "components reserved for production" because they've already been decremented from stock

3. **Backlog requirements are accurate** - Orders in production batches have their component needs already satisfied (components were consumed at batch creation), so the backlog correctly reflects only unfulfilled component requirements

### Example Scenario

**Setup:**
- Order 283734: 10 SP-01-W5 modules (needs 10 LXML-PWC2 LEDs)
- Order 283812: 5 SP-01-W5 modules (needs 5 LXML-PWC2 LEDs)
- Starting LED inventory: 20 LXML-PWC2

**When production batch is created for Order 283734:**

| Step | Action | LED Stock |
|------|--------|-----------|
| 1 | Batch creation initiated | 20 |
| 2 | `gen_asmlist.php` decrements components | 10 |
| 3 | `gen_batch.php` updates WooCommerce | 10 (synced) |

**PO Candidates calculation now sees:**
- WC Stock: 10 LEDs (accurate - components already consumed)
- Backlog: 5 LEDs (only Order 283812, which isn't in a batch yet)

The system correctly shows 10 LEDs available and only counts component requirements for orders not yet in production batches.
