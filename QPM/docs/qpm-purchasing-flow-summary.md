# QPM Purchasing Flow Summary

**Created:** 2026-01-21
**Last Updated:** 2026-01-21
**Purpose:** Architecture overview of the Required SKU → PO Candidate → Purchase Order flow

---

## Data Flow Diagram (Simple)

```
WooCommerce Orders (with BOMs)
         ↓
    [Hourly Rebuild]
         ↓
Required SKUs (quad_required_sku CPT)
         ↓
    [Assessment + Gating]
         ↓
PO Candidates (quad_po_candidate CPT)
         ↓
    [Manual Generation]
         ↓
Purchase Orders (quad_purchase_order CPT)
```

---

## Detailed Flow Diagram (Mermaid)

```mermaid
flowchart TB
    subgraph SOURCES["Data Sources"]
        WC_ORDERS["WooCommerce Orders<br/>(with BOMs)"]
        ADMIN_EDIT_REQ["Admin: Edit Required SKU"]
        ADMIN_EDIT_PO["Admin: Edit PO Quantities"]
    end

    subgraph HOURLY["Hourly Scheduled Jobs"]
        REBUILD_TRIGGER["qpm_required_sku_rebuild<br/>(Action Scheduler)"]
        CANDIDATE_TRIGGER["qpm_po_rebuild_candidates<br/>(Action Scheduler)"]
    end

    subgraph REBUILD_SERVICE["RequiredSkuRebuildService"]
        SCAN_ORDERS["Scan 180 days of orders"]
        EXTRACT_BOMS["Extract BOM components"]
        AGGREGATE["Aggregate SKU quantities"]
        SUBTRACT_PO["Subtract active PO quantities<br/>(via ActivePOQuantityCache)"]
        SYNC_SNAPSHOT["sync_from_snapshot()"]
    end

    subgraph REQUIRED_SKUS["Required SKUs (quad_required_sku CPT)"]
        REQ_SKU_STORE["WordPressRequiredSkuStore"]
        REQ_SKU_MANAGER["RequiredSkuManager"]
        BACKLOG[("Backlog Data<br/>SKU + Quantity")]
    end

    subgraph BACKLOG_SYNC["PurchaseOrderBacklogSyncService"]
        CAPTURE["capture_original_quantities()<br/>(priority 6)"]
        SYNC_META["sync_po_items_meta()<br/>(priority 12)"]
        SYNC_BACKLOG["sync_backlog_on_save()<br/>(priority 26)"]
        DIRECT_CANDIDATE_SYNC["sync_candidates_for_skus()<br/>(BYPASSES GATING)"]
    end

    subgraph ASSESSMENT["Candidate Generation"]
        ASSESS_SERVICE["ReorderAssessmentService"]
        GATING{"Gating Conditions<br/>condition1 AND condition2?"}
        CALC_QTY["Calculate recommended qty"]
        PO_MANAGER["PurchaseOrderManager"]
    end

    subgraph CANDIDATES["PO Candidates (quad_po_candidate CPT)"]
        CANDIDATE_REPO["CandidateRepository"]
        CANDIDATE_DATA[("Candidate Data<br/>SKU + Vendor + Qty")]
    end

    subgraph PO_GENERATION["PO Generation"]
        BUYER_ACTION["Buyer: Generate PO"]
        PO_WORKFLOW["PurchaseOrderWorkflow"]
        MARK_GENERATED["mark_candidate_generated()<br/>reduces backlog"]
    end

    subgraph PURCHASE_ORDERS["Purchase Orders (quad_purchase_order CPT)"]
        PO_DATA[("PO Data<br/>Items + Status")]
    end

    %% Hourly rebuild flow
    REBUILD_TRIGGER --> SCAN_ORDERS
    SCAN_ORDERS --> EXTRACT_BOMS
    EXTRACT_BOMS --> AGGREGATE
    AGGREGATE --> SUBTRACT_PO
    SUBTRACT_PO --> SYNC_SNAPSHOT
    SYNC_SNAPSHOT --> REQ_SKU_MANAGER
    WC_ORDERS -.->|"source data"| SCAN_ORDERS

    %% Required SKU storage
    REQ_SKU_MANAGER --> REQ_SKU_STORE
    REQ_SKU_STORE --> BACKLOG

    %% Backlog update event
    REQ_SKU_MANAGER -->|"fires hook"| BACKLOG_UPDATED{{"qpm_required_sku_backlog_updated"}}

    %% Admin edit Required SKU
    ADMIN_EDIT_REQ -->|"acf/save_post (pri 20)"| REQ_SKU_MANAGER

    %% Candidate rebuild from event
    BACKLOG_UPDATED --> PO_MANAGER
    CANDIDATE_TRIGGER --> PO_MANAGER
    PO_MANAGER --> ASSESS_SERVICE
    ASSESS_SERVICE --> GATING
    GATING -->|"Yes"| CALC_QTY
    GATING -->|"No"| SKIP["Skip/Delete Candidate"]
    CALC_QTY --> CANDIDATE_REPO
    CANDIDATE_REPO --> CANDIDATE_DATA

    %% PO Generation flow
    BUYER_ACTION --> PO_WORKFLOW
    PO_WORKFLOW --> PO_DATA
    PO_WORKFLOW --> MARK_GENERATED
    MARK_GENERATED -->|"reduce_requirement()"| REQ_SKU_MANAGER
    CANDIDATE_DATA -.->|"source"| PO_WORKFLOW

    %% PO Edit flow (the problematic path)
    ADMIN_EDIT_PO -->|"acf/save_post"| CAPTURE
    CAPTURE --> SYNC_META
    SYNC_META --> SYNC_BACKLOG
    SYNC_BACKLOG -->|"qty decreased"| ADD_REQ["add_requirement()"]
    SYNC_BACKLOG -->|"qty increased"| REDUCE_REQ["reduce_requirement()"]
    ADD_REQ --> REQ_SKU_MANAGER
    REDUCE_REQ --> REQ_SKU_MANAGER
    SYNC_BACKLOG --> DIRECT_CANDIDATE_SYNC
    DIRECT_CANDIDATE_SYNC -->|"IGNORES GATING"| CANDIDATE_REPO

    %% Styling
    classDef trigger fill:#f9f,stroke:#333,stroke-width:2px
    classDef problem fill:#faa,stroke:#900,stroke-width:2px
    classDef data fill:#aff,stroke:#333,stroke-width:1px
    classDef process fill:#ffa,stroke:#333,stroke-width:1px

    class REBUILD_TRIGGER,CANDIDATE_TRIGGER,BACKLOG_UPDATED trigger
    class DIRECT_CANDIDATE_SYNC problem
    class BACKLOG,CANDIDATE_DATA,PO_DATA data
    class GATING process
```

### Flow Diagram Key

| Color | Meaning |
|-------|---------|
| Pink | Scheduled triggers / Event hooks |
| Red | Problematic code path (bypasses gating) |
| Cyan | Data storage |
| Yellow | Decision points |

### Critical Paths Illustrated

1. **Normal Hourly Flow (Top → Bottom):**
   - Orders scanned → Backlog updated → Event fired → Assessment runs → Gating applied → Candidate created

2. **PO Edit Flow (Right side - PROBLEM):**
   - PO edited → Backlog adjusted → `sync_candidates_for_skus()` runs
   - This path **bypasses assessment gating** and creates candidates directly from backlog qty

3. **Double Update Issue:**
   - PO edit triggers both:
     - `qpm_required_sku_backlog_updated` → `PurchaseOrderManager` (uses gating)
     - `sync_candidates_for_skus()` direct call (ignores gating)

---

## Stage 1: Required SKUs

### What They Are
A backlog of component SKUs needed based on unfulfilled orders. Stored as WordPress custom post type `quad_required_sku`.

### How They're Created

1. **Hourly Rebuild** (`RequiredSkuRebuildService`)
   - Scans orders from last 180 days in "contributing" statuses
   - Extracts BOM components from order items
   - Aggregates quantities by SKU
   - Subtracts quantities already on active POs (via `ActivePOQuantityCache`)
   - Calls `sync_from_snapshot()` to reconcile

2. **Manual Admin Edit**
   - Hook: `acf/save_post` at priority 20
   - Mirrors ACF field edits back to backlog metadata

3. **PO Quantity Adjustment**
   - When buyer decreases PO order qty, difference restored to backlog
   - Hook: `acf/save_post` at priority 26

### Key Meta Fields
| Field | Description |
|-------|-------------|
| `_qpm_sku` | Normalized SKU string |
| `_qpm_required_quantity` | Integer quantity needed |
| `_qpm_po_candidate_id` | Link to associated PO Candidate |

### Key Files
| File | Purpose |
|------|---------|
| `RequiredSkuRebuildService.php` | Hourly reconciliation |
| `RequiredSkuManager.php` | Backlog ledger operations |
| `WordPressRequiredSkuStore.php` | WordPress persistence |

---

## Stage 2: PO Candidates

### What They Are
Recommendations for what to order, with vendor/pricing info. Stored as WordPress custom post type `quad_po_candidate`.

### How They're Created

1. **Trigger:** `qpm_required_sku_backlog_updated` hook fires
2. **For each Required SKU with qty > 0:**
   - `ReorderAssessmentService` evaluates gating conditions
   - Calculates recommended order quantity
3. **Only SKUs passing BOTH gating conditions become candidates**

### Gating Logic

**Condition 1 - Inventory Pressure:**
```
(bin_count + on_order - outstanding) <= stock_alert
```

**Condition 2 - Needs Replenishment:**
```
(bin_count <= stock_alert) OR (outstanding > 0)
```

### Recommended Quantity Formula
```
raw = max(0, preferred_stock - (bin_count + on_order) + outstanding)
recommended = round_to_increment(raw, order_increment)
```

### Assessment Metrics
| Metric | Code | Description |
|--------|------|-------------|
| Stock Alert | `ls` | Minimum stock threshold (product meta) |
| Preferred Stock | `pl` | Target stock level (product meta) |
| Order Increment | `in` | Quantity rounding unit |
| Safety Stock | `ss` | Bin count (WC stock + allocations) |
| Currently On Order | `co` | Outstanding qty on active POs |
| Outstanding SKU | `os` | Backlog quantity |

### Key Meta Fields
| Field | Description |
|-------|-------------|
| `_qpm_candidate_sku` | Normalized SKU |
| `_qpm_candidate_vendor` | Supplier name |
| `_qpm_candidate_required_quantity` | Recommended reorder qty |
| `_qpm_candidate_assessment` | Full assessment results |

### Key Files
| File | Purpose |
|------|---------|
| `ReorderAssessmentService.php` | Evaluation logic |
| `PurchaseOrderManager.php` | Candidate orchestration |
| `CandidateRepository.php` | Persistence layer |

---

## Stage 3: Purchase Orders

### What They Are
Actual orders to send to vendors. Stored as WordPress custom post type `quad_purchase_order`.

### How They're Created

1. Buyer manually selects candidate(s) in admin UI
2. `PurchaseOrderWorkflow::generate_from_candidate()` creates PO post
3. `mark_candidate_generated()` reduces backlog by generated qty
4. Supports **partial generation** (order less than full candidate qty)

### Status Lifecycle
```
generated → pending → ordered → partial → complete
                                    ↘ cancelled
```

### Backlog Adjustment on PO Edit
```
If new_qty < old_qty:
    backlog += (old_qty - new_qty)  // Restore difference

If new_qty > old_qty:
    backlog -= (new_qty - old_qty)  // Reduce for increase
```

### Key Meta Fields
| Field | Description |
|-------|-------------|
| `_qpm_po_items` | Array of ordered SKU rows |
| `_qpm_po_vendor` | Vendor name |
| `_qpm_po_status` | Current status |
| `_qpm_po_candidate` | Link to source candidate |

### Key Files
| File | Purpose |
|------|---------|
| `PurchaseOrderWorkflow.php` | PO generation |
| `PurchaseOrderBacklogSyncService.php` | PO edit → backlog sync |

---

## Hook & Trigger Map

| Hook | Frequency | Handler | Effect |
|------|-----------|---------|--------|
| `qpm_required_sku_rebuild` | Hourly | `RequiredSkuRebuildService::run_rebuild()` | Full backlog reconciliation |
| `qpm_po_rebuild_candidates` | Hourly | `PurchaseOrderManager::rebuild_from_backlog()` | Full candidate rebuild |
| `qpm_required_sku_backlog_updated` | On change | `PurchaseOrderManager::handle_backlog_updated()` | Targeted candidate rebuild |
| `acf/save_post` (pri 6) | PO save | `capture_original_quantities()` | Cache original state |
| `acf/save_post` (pri 12) | PO save | `sync_po_items_meta()` | Sync ACF → meta |
| `acf/save_post` (pri 26) | PO save | `sync_backlog_on_save()` | Adjust backlog |
| `acf/save_post` (pri 20) | Req SKU save | `sync_required_sku_admin_edit()` | Update backlog from UI |

---

## Key Services

| Service | Responsibility |
|---------|----------------|
| `RequiredSkuManager` | Central ledger for backlog operations |
| `RequiredSkuRebuildService` | Hourly reconciliation against orders |
| `ReorderAssessmentService` | Evaluates SKUs for reorder eligibility |
| `PurchaseOrderManager` | Orchestrates candidate generation |
| `PurchaseOrderBacklogSyncService` | Syncs PO edits back to backlog |
| `PurchaseOrderWorkflow` | Generates POs from candidates |
| `CandidateRepository` | Candidate post persistence |
| `ActivePOQuantityCache` | Caches outstanding PO quantities |
| `OrderAllocationCache` | Caches order & production allocations for bin count |
| `StockMonitor` | Tracks BOM/order events |

---

## Fixes Applied (2026-01-21)

### Fixed: PO Quantity Double-Counting

**Problem:** PO quantities were being subtracted twice:
1. In `RequiredSkuRebuildService` when building the backlog (Step 2.5)
2. In `ReorderAssessmentService` via the `co` metric in gating formulas

**Impact:**
- Gating conditions were too restrictive (blocking valid reorders)
- Recommended quantities were lower than intended
- Example: With 50 units needed and 20 on PO, backlog showed 30, then assessment subtracted 20 again

**Fix:** Removed PO subtraction from `RequiredSkuRebuildService`. The backlog now represents **true demand from orders**. The assessment formula correctly handles "what's already on order" via the `co` metric.

**Commit:** `0da1613` - Fix: Remove double-counting of PO quantities in backlog

---

### Fixed: N+1 Query Performance in Bin Count Calculation

**Problem:** `ReorderAssessmentService::get_physical_bin_count()` ran 3 expensive queries **per SKU**:
- `get_order_allocation()` for active orders - loaded ALL order objects
- `get_order_allocation()` for inactive orders - loaded ALL order objects
- `get_production_allocation()` - 2 queries per SKU

With 50 SKUs and 1000 orders, this caused 100,000+ order item iterations.

**Fix:** New `OrderAllocationCache` class:
- Computes ALL SKU allocations in 3 total SQL queries (one-time)
- Uses direct SQL instead of loading WC_Order objects
- Serves individual lookups from memory (O(1))
- Request-scoped (automatically fresh each request)

**Commit:** `792f50c` - Perf: Add OrderAllocationCache to eliminate N+1 queries

**Performance Results:**
| Metric | Before | After |
|--------|--------|-------|
| First assessment | ~500ms+ | 15ms |
| Subsequent assessments | ~500ms+ each | 1-3ms each |
| 50 SKU rebuild | ~25 seconds | ~200ms |

---

### Fixed: PO Generation Cleared Backlog Instead of Reducing

**Problem:** `PurchaseOrderWorkflow::cleanup_required_skus()` called `clear_requirement_for_sku()` which zeroed the entire backlog, regardless of ordered quantity.

**Impact:**
- Backlog went to 0 even when ordering less than full demand
- Hourly rebuild restored full demand, re-inflating backlog
- Editing PO qty added difference to already-restored backlog (double-counting)

**Example (before fix):**
```
Backlog=79, order 10 → Backlog=0 (wrong)
Hourly rebuild runs → Backlog=79 (restored)
Edit PO from 10 to 5 → Backlog=79+5=84 (inflated!)
```

**Fix:** Renamed to `reduce_required_skus()` which:
- Builds SKU => quantity map from PO line items
- Calls `mark_candidate_generated()` to reduce by actual ordered amount
- Preserves remaining requirement for future candidates

**Commit:** `5d483a2` - Fix: PO generation reduces backlog by ordered qty, not clears entirely

**Example (after fix):**
```
Backlog=79, order 10 → Backlog=69 (correct)
Edit PO from 10 to 5 → Backlog=69+5=74 (correct)
```

**Before:**
```
Backlog = orders_need - on_PO    (reduced)
Assessment: condition1 = (ss + co - os) <= ls
            where co = on_PO (subtracted again!)
```

**After:**
```
Backlog = orders_need            (true demand)
Assessment: condition1 = (ss + co - os) <= ls
            where co = on_PO (only subtraction)
```

---

## Known Performance Issues

| Area | Issue | Impact | Status |
|------|-------|--------|--------|
| ~~Bin Count Queries~~ | ~~N+1 queries loading all orders per SKU~~ | ~~Major slowdown~~ | **FIXED** (OrderAllocationCache) |
| Hourly Rebuild | Scans 180 days of orders every hour | Slow with large order history | Open |
| Assessment Loop | Runs for every Required SKU with qty > 0 | N assessments = N product meta lookups | Open |
| Candidate Rebuild | Triggered on every backlog change | Cascades if PO edits trigger backlog updates | Open |
| ACF Hook Chain | 3 hooks at priorities 6, 12, 26 on every PO save | Multiple passes over same data | Open |
| No Batching | Candidate upserts are one-by-one | Many DB writes during rebuild | Open |

---

## Known Reliability Issues

| Area | Issue | Risk |
|------|-------|------|
| Event Cascades | Backlog change → candidate rebuild → more changes | Potential infinite loops |
| Dual Data Sources | ACF fields + `_qpm_*` meta store same data | Sync issues |
| Static Cache | `ActivePOQuantityCache` persists for entire request | Stale data if PO modified mid-request |
| Field Name Inconsistency | `order_qty` vs `quantity`, `qty_received` vs `received` | Code must handle both |
| No Transaction Boundaries | Multi-step operations not wrapped in DB transactions | Partial failures |

---

## File Locations

All services located in:
```
wp-content/plugins/quadica-purchasing-management/includes/Modules/Purchasing/Services/
```

| File | Lines | Purpose |
|------|-------|---------|
| `RequiredSkuRebuildService.php` | ~300 | Hourly backlog reconciliation |
| `RequiredSkuManager.php` | ~200 | Backlog ledger operations |
| `WordPressRequiredSkuStore.php` | ~150 | WordPress persistence |
| `ReorderAssessmentService.php` | ~250 | Reorder evaluation logic |
| `PurchaseOrderManager.php` | ~400 | Candidate orchestration |
| `PurchaseOrderBacklogSyncService.php` | ~350 | PO edit → backlog sync |
| `PurchaseOrderWorkflow.php` | ~200 | PO generation |
| `CandidateRepository.php` | ~300 | Candidate persistence |
| `ActivePOQuantityCache.php` | ~100 | PO quantity caching |
| `OrderAllocationCache.php` | ~250 | Order & production allocation caching |
