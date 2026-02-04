# QPM Purchasing Module - Manual Test Procedures

**Version:** 1.0
**Created:** 2026-01-27
**Purpose:** End-user manual tests for Purchasing functionality using only the WordPress admin interface
**Environment:** Staging (https://env-luxeonstarleds-clux.kinsta.cloud/wp-admin/)

---

## Prerequisites

- Admin login credentials for the staging site
- Approximately 60-90 minutes to complete all tests
- Familiarity with basic WordPress admin navigation

---

## Navigation Reference

| Location | Path |
|----------|------|
| Vendors | QPM > Vendor Directory |
| Vendor SKU Mappings | QPM > Vendor SKU Mappings |
| PO Candidates | QPM > PO Candidates |
| Purchase Orders | QPM > Purchase Orders |
| Required SKUs | QPM > Required SKUs |
| Orders | WooCommerce > Orders |
| Products | Products > All Products |

---

## Section 1: Vendor Directory Tests

### Test 1.1: Create New Vendor

**Objective:** Verify new vendors can be created with all required fields

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Vendor Directory** | Vendor list displays |
| 2 | Click **"Add New"** button | New vendor form opens |
| 3 | Enter Vendor Name: **"Test Supplier Inc"** | Name field populated |
| 4 | Leave Vendor Slug blank (will auto-generate) | Field is empty |
| 5 | Enter Address: **"123 Test Street"** | Address populated |
| 6 | Enter City: **"Test City"** | City populated |
| 7 | Enter State/Province: **"TX"** | State populated |
| 8 | Enter Postal Code: **"12345"** | Postal code populated |
| 9 | Leave Country as default (**"United States"**) | Country shows default |
| 10 | Enter PO Contact Name: **"John Doe"** | Contact name populated |
| 11 | Enter PO Email: **"orders@testsupplier.com"** | Email populated |
| 12 | Select Payment Terms: **"Net 30"** | Terms selected |
| 13 | Enter Typical Ship Time: **"5"** | Ship time populated |
| 14 | Click **"Publish"** | Vendor saved |
| 15 | Check Vendor Slug field | Should auto-generate to "test-supplier-inc" |
| 16 | Navigate back to **QPM > Vendor Directory** | List displays |
| 17 | Verify new vendor appears in list | Vendor visible |

**Pass Criteria:**
- [X] Vendor created successfully
- [X] Vendor Slug auto-generated from name
- [X] All fields saved correctly
- [X] Vendor appears in list view

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 1.2: Edit Existing Vendor

**Objective:** Verify vendor details can be modified and saved

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Vendor Directory** | Vendor list displays |
| 2 | Click on **"Test Supplier Inc"** (from Test 1.1) | Edit screen opens |
| 3 | Change PO Contact Name to **"Jane Smith"** | Field updated |
| 4 | Change Payment Terms to **"Net 45"** | Terms updated |
| 5 | Click **"Update"** | Changes saved |
| 6 | Refresh the page (F5) | Page reloads |
| 7 | Verify PO Contact Name shows **"Jane Smith"** | Value persisted |
| 8 | Verify Payment Terms shows **"Net 45"** | Value persisted |

**Pass Criteria:**
- [X] Changes saved without error
- [X] All modified fields persist after refresh

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 1.3: Vendor Slug Uniqueness

**Objective:** Verify duplicate vendor slugs are prevented

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Vendor Directory** | Vendor list |
| 2 | Click **"Add New"** | New vendor form |
| 3 | Enter Vendor Name: **"Test Supplier Inc"** (same as Test 1.1) | Name entered |
| 4 | Leave Vendor Slug blank | Empty |
| 5 | Click **"Publish"** | Vendor saves |
| 6 | Check Vendor Slug field | Should be "test-supplier-inc-1" or similar |

**Pass Criteria:**
- [X] Duplicate names allowed but slugs made unique
- [X] Slug has number suffix to maintain uniqueness

**Result:** [X] PASS  [ ] FAIL

**Cleanup:** Delete the duplicate vendor created in this test.

**Notes:** ________________________________________________________________

---

## Section 2: Vendor SKU Mapping Tests

### Test 2.1: Create New Vendor SKU Mapping

**Objective:** Verify SKU mappings can be created linking internal SKUs to vendor part numbers

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Vendor SKU Mappings** | Mapping list displays |
| 2 | Note current total count: **__________** | Record count |
| 3 | Click **"Add New"** | New mapping form |
| 4 | Enter Our SKU: **"TEST-SKU-001"** | SKU entered |
| 5 | Select Vendor: **"Mouser"** | Vendor selected |
| 6 | Enter Vendor SKU: **"123-MOUSER-TEST"** | Vendor SKU entered |
| 7 | Click **"Publish"** | Mapping saved |
| 8 | Check that post title was auto-generated | Title shows mapping info |
| 9 | Navigate back to **QPM > Vendor SKU Mappings** | List displays |
| 10 | Verify new mapping appears in list | Mapping visible |
| 11 | Check count increased by 1: **__________** | Count correct |

**Pass Criteria:**
- [X] Mapping created successfully
- [X] All three required fields (Our SKU, Vendor, Vendor SKU) saved
- [X] Mapping appears in list view
- [X] Title auto-populated

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 2.2: Create Multiple Mappings for Same SKU

**Objective:** Verify one internal SKU can map to multiple vendors

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Vendor SKU Mappings** | Mapping list |
| 2 | Click **"Add New"** | New mapping form |
| 3 | Enter Our SKU: **"TEST-SKU-001"** (same as Test 2.1) | SKU entered |
| 4 | Select Vendor: **"DigiKey"** (different from Test 2.1) | Vendor selected |
| 5 | Enter Vendor SKU: **"456-DIGIKEY-TEST"** | Vendor SKU entered |
| 6 | Click **"Publish"** | Mapping saved |
| 7 | Navigate to list view | List displays |
| 8 | Filter or search for **"TEST-SKU-001"** | Results shown |
| 9 | Count mappings for this SKU | Should be 2 |

**Pass Criteria:**
- [X] Second mapping created for same internal SKU
- [X] Both mappings visible (Mouser and DigiKey)
- [X] No error about duplicate SKU

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 2.3: Vendor SKU Mapping Admin Columns

**Objective:** Verify list view shows key mapping information

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Vendor SKU Mappings** | List displays |
| 2 | Look for column headers | Should see: Title, Our SKU, Vendor, Vendor SKU, Date |
| 3 | Verify **"Our SKU"** column shows values | SKUs visible |
| 4 | Verify **"Vendor"** column shows vendor names | Vendors visible |
| 5 | Verify **"Vendor SKU"** column shows vendor part numbers | Part numbers visible |
| 6 | Click on **"Our SKU"** column header | Should sort by SKU |
| 7 | Click on **"Vendor"** column header | Should sort by vendor |

**Pass Criteria:**
- [X] All expected columns present
- [X] Column data displays correctly
- [X] Sorting works on relevant columns

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 3: PO Candidate Tests

### Test 3.1: View PO Candidates List

**Objective:** Verify PO Candidates list displays correctly with all key information

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > PO Candidates** | Candidates list displays |
| 2 | Note current candidate count: **__________** | Record count |
| 3 | Look for column headers | Should include: Our SKU, Vendor, Required Qty, Include On PO |
| 4 | Verify SKU values display in list | SKUs visible |
| 5 | Verify Vendor column shows vendor names | Vendors visible |
| 6 | Verify Required Qty shows numeric values | Quantities visible |
| 7 | Look for **"Include On PO"** indicator | Toggle/checkbox visible |
| 8 | Check for admin menu badge on "PO Candidates" | Badge shows count |

**Pass Criteria:**
- [X] Candidates list loads without error
- [X] All expected columns present
- [X] Data displays correctly in each column
- [X] Badge count matches visible candidates (if applicable)

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 3.2: Include On PO Toggle

**Objective:** Verify candidates can be toggled for inclusion on purchase orders

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > PO Candidates** | List displays |
| 2 | Find a candidate with **"Include On PO"** = No | Candidate found |
| 3 | Record the SKU: **__________** | For reference |
| 4 | Click on the candidate to edit | Edit screen opens |
| 5 | Find **"Include On PO"** toggle field | Field visible |
| 6 | Set toggle to **"Yes"** | Toggle enabled |
| 7 | Click **"Update"** | Candidate saved |
| 8 | Navigate back to list view | List displays |
| 9 | Check that candidate now shows Include On PO = Yes | Status updated |
| 10 | Return to edit and set back to **"No"** | Reset toggle |
| 11 | Click **"Update"** | Saved |

**Pass Criteria:**
- [X] Include On PO toggle visible and functional
- [X] Setting persists after save
- [X] List view reflects the change

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 3.3: Compare Vendors Button

**Objective:** Verify vendor comparison modal displays pricing/availability from configured vendors

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > PO Candidates** | List displays |
| 2 | Find a candidate that has vendor SKU mappings | Look for SKU with multiple vendors |
| 3 | Look for **"Compare Vendors"** or **"Select Vendor"** button | Button visible |
| 4 | Record the SKU: **__________** | For reference |
| 5 | Click the **"Compare Vendors"** button | Modal or popup opens |
| 6 | Verify modal shows vendor options | At least one vendor listed |
| 7 | Look for pricing information (if available) | Price data shown |
| 8 | Look for stock/availability info (if available) | Stock data shown |
| 9 | Note vendor options available: **__________** | Record vendors |
| 10 | Close the modal without selecting | Modal closes |

**Pass Criteria:**
- [X] Compare Vendors button visible on candidates with mappings
- [X] Modal opens showing vendor options
- [X] Vendor pricing/stock information displayed (if API configured)

**Result:** [X] PASS  [ ] FAIL  [ ] SKIPPED (no API configured)

**Notes:** ________________________________________________________________

---

### Test 3.4: Select Vendor from Comparison

**Objective:** Verify selecting a vendor updates the candidate record

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Continue from Test 3.3 or find candidate with Compare Vendors | Candidate ready |
| 2 | Note current vendor on candidate: **__________** | Record vendor |
| 3 | Click **"Compare Vendors"** button | Modal opens |
| 4 | Select a **different** vendor from the list | Vendor highlighted |
| 5 | Click **"Select"** or **"Confirm"** button | Modal closes |
| 6 | Check candidate's Vendor field | Should show new vendor |
| 7 | Check candidate's Vendor SKU field | Should update to new vendor's SKU |
| 8 | Open candidate for editing | Edit screen |
| 9 | Verify Vendor field persisted | Value saved |

**Pass Criteria:**
- [X] Vendor selection updates candidate record
- [X] Vendor SKU updates to match selected vendor's mapping
- [X] Changes persist after selection

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 3.5: Candidate Displays Product Description

**Objective:** Verify product description shows for candidates linked to WooCommerce products

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > PO Candidates** | List displays |
| 2 | Click on any candidate to edit | Edit screen opens |
| 3 | Look for **"Product Description"** field | Field visible |
| 4 | Check if description is populated | May be empty or have text |
| 5 | If empty, check if this SKU exists as a WooCommerce product | Cross-reference |

**Pass Criteria:**
- [X] Product Description field exists
- [X] Description populated for SKUs that are WooCommerce products

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 4: Purchase Order Tests

### Test 4.1: Create New Purchase Order Manually

**Objective:** Verify purchase orders can be created with all required fields

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Purchase Orders** | PO list displays |
| 2 | Note current PO count: **__________** | Record count |
| 3 | Click **"Add New"** | New PO form opens |
| 4 | Note the PO Number field (should be empty initially) | Empty or auto-filled |
| 5 | In **"Vendor"** field, start typing **"Mou"** | Autocomplete appears |
| 6 | Select **"Mouser"** from dropdown | Vendor selected |
| 7 | Verify address fields auto-populate | Address, City, etc. filled |
| 8 | Record auto-filled Address: **__________** | For verification |
| 9 | Scroll to **"SKUs"** section | Repeater visible |
| 10 | Click **"Add SKU"** button | New row appears |
| 11 | Enter SKU: **"TEST-PO-SKU"** | SKU entered |
| 12 | Enter Order Qty: **"10"** | Quantity entered |
| 13 | Enter Vendor Price: **"5.00"** | Price entered |
| 14 | Click **"Publish"** | PO saved |
| 15 | Check PO Number field | Should auto-fill with post ID |
| 16 | Record PO Number: **#__________** | For reference |
| 17 | Scroll to SKUs and check Line Total | Should show $50.00 (10 × $5.00) |

**Pass Criteria:**
- [X] PO created successfully
- [X] PO Number auto-filled with post ID
- [X] Vendor autocomplete works
- [X] Address auto-populates from vendor record
- [X] SKU repeater allows adding rows
- [X] Line Total calculates correctly (Qty × Price)

**Result:** [X] PASS  [] FAIL

**Notes:** Line total should update live instead of requiring a refresh

---

### Test 4.2: Vendor Autocomplete Functionality

**Objective:** Verify vendor search and selection works correctly

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Purchase Orders** | PO list |
| 2 | Click **"Add New"** | New PO form |
| 3 | Click in the **"Vendor"** field | Field focused |
| 4 | Type **"Di"** | Autocomplete dropdown appears |
| 5 | Look for vendors starting with "Di" | Results shown |
| 6 | Type more: **"Digi"** | Results narrow |
| 7 | Select **"DigiKey"** if available | Vendor selected |
| 8 | Verify vendor name populates the field | Field shows "DigiKey" |
| 9 | Clear the field and type **"xyz123"** | Type nonsense |
| 10 | Verify no results shown | Empty dropdown or no dropdown |

**Pass Criteria:**
- [X] Autocomplete activates after 2+ characters
- [X] Results filter as you type
- [X] Selecting vendor populates the field
- [X] Invalid searches show no results

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 4.3: Vendor Address Auto-Fill

**Objective:** Verify selecting a vendor populates all address fields

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Purchase Orders** | PO list |
| 2 | Click **"Add New"** | New PO form |
| 3 | Verify all address fields are initially empty | Fields empty |
| 4 | Type vendor name and select from autocomplete | Vendor selected |
| 5 | Check **"Vendor Address"** field | Populated from vendor record |
| 6 | Check **"City"** field | Populated |
| 7 | Check **"State/Province"** field | Populated |
| 8 | Check **"Postal Code"** field | Populated |
| 9 | Check **"Country"** field | Populated |
| 10 | Check **"Contact Name"** field | Populated if vendor has PO contact |
| 11 | Check **"Vendor Email"** field | Populated if vendor has PO email |
| 12 | Check **"Ship Via"** field | Populated if vendor has default shipping |
| 13 | Check **"Terms"** field | Populated if vendor has payment terms |

**Pass Criteria:**
- [X] Address fields auto-populate on vendor selection
- [X] Contact information populates if configured on vendor
- [X] Terms and shipping populate from vendor defaults
- [X] Fields can still be manually edited after auto-fill

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 4.4: SKU Repeater - Multiple Line Items

**Objective:** Verify multiple SKU rows can be added with correct calculations

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Open PO from Test 4.1 or create new PO | PO edit screen |
| 2 | Scroll to **"SKUs"** section | Repeater visible |
| 3 | Click **"Add SKU"** to add second row | Row 2 appears |
| 4 | Enter Row 2 - SKU: **"SKU-ROW-2"** | Entered |
| 5 | Enter Row 2 - Order Qty: **"20"** | Entered |
| 6 | Enter Row 2 - Vendor Price: **"2.50"** | Entered |
| 7 | Click **"Add SKU"** to add third row | Row 3 appears |
| 8 | Enter Row 3 - SKU: **"SKU-ROW-3"** | Entered |
| 9 | Enter Row 3 - Order Qty: **"100"** | Entered |
| 10 | Enter Row 3 - Vendor Price: **"1.00"** | Entered |
| 11 | Click **"Update"** to save | PO saved |
| 12 | Verify Line Totals: Row 1 = **$50.00**, Row 2 = **$50.00**, Row 3 = **$100.00** | Calculations correct |
| 13 | Verify all 3 rows persisted | Data saved |

**Pass Criteria:**
- [X] Multiple SKU rows can be added
- [X] Each row calculates Line Total correctly
- [X] All rows persist after save
- [X] Can reorder or delete rows if needed

**Result:** [ ] PASS  [X] FAIL

**Notes:** SKU autocomplete does not work reliably when defining a new PO after updating it.

---

### Test 4.5: Receiving - Partial Receipt

**Objective:** Verify partial receiving updates quantities correctly

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Open PO from Test 4.4 (with 3 SKU rows) | PO edit screen |
| 2 | Record PO Number: **#__________** | For reference |
| 3 | Note Row 1 - Order Qty: **10**, Qty Received: **0**, Outstanding: **10** | Initial state |
| 4 | Change Row 1 - Qty Received to **"5"** | Enter partial receipt |
| 5 | Click **"Update"** | PO saved |
| 6 | Check Row 1 - Outstanding Balance | Should show **5** (10 - 5) |
| 7 | Check **"Receiving Status"** field at top of PO | Should show partial/outstanding |
| 8 | Note Row 2 - Order Qty: **20**, Outstanding: **20** | Still fully outstanding |

**Pass Criteria:**
- [X] Qty Received can be edited
- [X] Outstanding Balance auto-calculates (Order Qty - Qty Received)
- [X] Receiving Status reflects partial receipt
- [X] Other rows unaffected

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 4.6: Receiving - Full Receipt

**Objective:** Verify full receiving updates PO status to complete

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Continue with PO from Test 4.5 | PO edit screen |
| 2 | Set Row 1 - Qty Received to **"10"** (full qty) | Full receipt |
| 3 | Set Row 2 - Qty Received to **"20"** (full qty) | Full receipt |
| 4 | Set Row 3 - Qty Received to **"100"** (full qty) | Full receipt |
| 5 | Click **"Update"** | PO saved |
| 6 | Check all Outstanding Balances | All should be **0** |
| 7 | Check **"Receiving Status"** field | Should show "Fully Received" or similar |

**Pass Criteria:**
- [X] All rows can be fully received
- [X] Outstanding Balance shows 0 for all rows
- [X] Receiving Status updates to indicate completion

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 4.7: PO Date Field

**Objective:** Verify PO Date can be set and persists

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Open any Purchase Order | Edit screen |
| 2 | Find **"PO Date"** field | Field visible |
| 3 | Click to open date picker | Date picker appears |
| 4 | Select today's date | Date selected |
| 5 | Click **"Update"** | PO saved |
| 6 | Refresh page | Page reloads |
| 7 | Verify date persisted | Same date shown |

**Pass Criteria:**
- [X] PO Date field has date picker
- [X] Date selection saves correctly
- [X] Date persists after refresh

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 4.8: PO Notes Fields

**Objective:** Verify notes fields (internal and vendor) save correctly

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Open any Purchase Order | Edit screen |
| 2 | Find **"Note To Vendor"** field | Textarea visible |
| 3 | Enter: **"Please ship ASAP - urgent order"** | Text entered |
| 4 | Find **"Internal Notes"** field | Textarea visible |
| 5 | Enter: **"Approved by manager on 1/27"** | Text entered |
| 6 | Click **"Update"** | PO saved |
| 7 | Refresh page | Page reloads |
| 8 | Verify both notes persisted | Text still present |

**Pass Criteria:**
- [X] Note To Vendor field accepts text
- [X] Internal Notes field accepts text
- [X] Both fields persist after save

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 5: Generate PO from Candidates Tests

### Test 5.1: Generate Single PO from Candidates

**Objective:** Verify a purchase order can be generated from selected candidates

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > PO Candidates** | List displays |
| 2 | Find a candidate with Required Qty > 0 | Candidate found |
| 3 | Record SKU: **__________**, Vendor: **__________** | For reference |
| 4 | Edit the candidate and set **"Include On PO"** = Yes | Toggle enabled |
| 5 | Click **"Update"** | Saved |
| 6 | Return to list view | List displays |
| 7 | Look for **"Generate Purchase Orders"** button or bulk action | Option found |
| 8 | Select the candidate (checkbox) | Selected |
| 9 | Choose **"Generate Purchase Orders"** from bulk actions | Action selected |
| 10 | Click **"Apply"** | Action triggered |
| 11 | Check for success message | Message appears |
| 12 | Navigate to **QPM > Purchase Orders** | PO list |
| 13 | Look for new PO with vendor from step 3 | PO created |
| 14 | Open the new PO | Edit screen |
| 15 | Verify SKU from step 3 appears in SKU rows | SKU present |

**Pass Criteria:**
- [X] Generate action available
- [X] PO created with correct vendor
- [X] SKU from candidate appears in PO
- [X] Candidate removed or marked as processed

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 5.2: Generate PO - Only Includes Selected Candidates

**Objective:** Verify only candidates with Include On PO = Yes are included

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > PO Candidates** | List displays |
| 2 | Find 2 candidates for the SAME vendor | Two candidates |
| 3 | Set Candidate A: **"Include On PO"** = Yes | Enabled |
| 4 | Set Candidate B: **"Include On PO"** = No | Disabled |
| 5 | Record Candidate A SKU: **__________** | For reference |
| 6 | Record Candidate B SKU: **__________** | For reference |
| 7 | Trigger PO generation for this vendor | Generate PO |
| 8 | Open the created PO | Edit screen |
| 9 | Check SKU rows | Only Candidate A's SKU should appear |
| 10 | Verify Candidate B's SKU is NOT on the PO | Not included |

**Pass Criteria:**
- [X] Only candidates with Include On PO = Yes are included
- [X] Candidates with Include On PO = No are excluded
- [X] Generated PO contains correct SKUs

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 6: Required SKU Tests

### Test 6.1: View Required SKUs List

**Objective:** Verify Required SKUs display correctly

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Required SKUs** | List displays |
| 2 | Note total count: **__________** | Record count |
| 3 | Look for column headers | Should see: Title/SKU, Quantity |
| 4 | Click on any Required SKU | Edit screen opens |
| 5 | Verify **"SKU"** field shows part number | SKU visible |
| 6 | Verify **"Quantity"** field shows numeric value | Quantity visible |
| 7 | Note if **"PO Candidate"** reference exists | May link to candidate |

**Pass Criteria:**
- [X] Required SKUs list loads
- [X] SKU and Quantity fields populated
- [X] Can edit individual records

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 6.2: Required SKU Updates from Order BOM

**Objective:** Verify Required SKUs update when orders with BOMs are created

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Required SKUs** | List displays |
| 2 | Search for a component SKU used in BOMs | Find SKU |
| 3 | Record current quantity: **__________** | Baseline |
| 4 | Navigate to **WooCommerce > Orders** | Orders list |
| 5 | Create new order with LED Module product | BOM will generate |
| 6 | Set order status to **"Processing"** | Status set |
| 7 | Click **"Create"** | Order saved |
| 8 | Wait a moment for BOM processing | BOM created |
| 9 | Return to **QPM > Required SKUs** | List displays |
| 10 | Find the same SKU from step 2 | Locate it |
| 11 | Check if quantity increased | Compare to step 3 |

**Pass Criteria:**
- [X] Required SKU quantity increases when new order adds demand
- [X] System correctly aggregates demand from BOMs

**Result:** [X] PASS  [ ] FAIL  [ ] SKIPPED (depends on BOM component tracking)

**Notes:** ________________________________________________________________

---

## Section 7: PO Deletion Protection Tests

### Test 7.1: Cannot Delete Partially Received PO

**Objective:** Verify POs with received quantities cannot be deleted

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Purchase Orders** | List displays |
| 2 | Find a PO with some Qty Received > 0 | Or use PO from Test 4.5 |
| 3 | In list view, hover over the PO | Action links appear |
| 4 | Look for **"Trash"** or **"Delete"** link | May be present |
| 5 | If present, click **"Trash"** | Attempt delete |
| 6 | Check for error message or warning | Should warn or prevent |

**Pass Criteria:**
- [X] System prevents or warns about deleting POs with received items
- [X] Partially received POs protected from accidental deletion

**Result:** [X] PASS  [ ] FAIL  [ ] N/A (no protection implemented)

**Notes:** ________________________________________________________________

---

### Test 7.2: Can Delete PO with No Receiving

**Objective:** Verify POs with zero received can be deleted

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Create a new PO with at least one SKU row | PO created |
| 2 | Ensure Qty Received = 0 for all rows | No receiving |
| 3 | Record PO Number: **#__________** | For reference |
| 4 | Navigate to **QPM > Purchase Orders** list | List view |
| 5 | Hover over the new PO | Action links appear |
| 6 | Click **"Trash"** | Delete attempted |
| 7 | Verify PO moved to Trash | Success |
| 8 | Click **"Trash"** link in filters | Trash view |
| 9 | Verify PO appears in Trash | In Trash |

**Pass Criteria:**
- [X] POs with no receiving can be trashed
- [X] No error when deleting unreceived POs

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 8: Admin Badge and Count Tests

### Test 8.1: PO Candidates Badge Accuracy

**Objective:** Verify admin menu badge shows correct candidate count

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to WordPress admin dashboard | Dashboard loads |
| 2 | Look at **QPM > PO Candidates** menu item | Note badge number |
| 3 | Record badge count: **__________** | For reference |
| 4 | Click **"PO Candidates"** | List view |
| 5 | Count candidates in list (may need to check pagination) | Count total |
| 6 | Compare badge to list count | Should match |

**Pass Criteria:**
- [X] Badge number reflects actual candidate count
- [X] Count is accurate

**Result:** [X] PASS  [ ] FAIL

**Notes:** Refreshing PO candidates required to ensure badge count matches. Badge has correct count before list...

---

### Test 8.2: Badge Updates on Candidate Change

**Objective:** Verify badge updates when candidates are added/removed

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Note current badge count on PO Candidates: **__________** | Record count |
| 2 | Navigate to **QPM > PO Candidates** | List view |
| 3 | Find any candidate and open for editing | Edit screen |
| 4 | Change status to Draft (if using status) or Trash it | Modify candidate |
| 5 | Refresh the admin page | Page reloads |
| 6 | Check badge count | Should decrease by 1 |
| 7 | If trashed, restore the candidate | Undo change |
| 8 | Refresh and verify badge count restored | Count back to original |

**Pass Criteria:**
- [X] Badge count updates when candidates change
- [X] Count reflects published candidates only

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Test Summary

**Test Date:** 2026-01-27
**Tester:** Chris
**Environment:** Staging (env-luxeonstarleds-clux.kinsta.cloud)

**Overall Result:** 26 PASS / 1 FAIL / 0 SKIP

| # | Test Name | Priority | Result | Notes |
|---|-----------|----------|--------|-------|
| **Section 1: Vendor Directory** | | | | |
| 1.1 | Create New Vendor | HIGH | [X] Pass | |
| 1.2 | Edit Existing Vendor | MEDIUM | [X] Pass | |
| 1.3 | Vendor Slug Uniqueness | LOW | [X] Pass | |
| **Section 2: Vendor SKU Mappings** | | | | |
| 2.1 | Create New Mapping | HIGH | [X] Pass | |
| 2.2 | Multiple Mappings Same SKU | MEDIUM | [X] Pass | |
| 2.3 | Mapping Admin Columns | LOW | [X] Pass | |
| **Section 3: PO Candidates** | | | | |
| 3.1 | View Candidates List | HIGH | [X] Pass | |
| 3.2 | Include On PO Toggle | HIGH | [X] Pass | |
| 3.3 | Compare Vendors Button | MEDIUM | [X] Pass | |
| 3.4 | Select Vendor from Comparison | MEDIUM | [X] Pass | |
| 3.5 | Product Description Display | LOW | [X] Pass | |
| **Section 4: Purchase Orders** | | | | |
| 4.1 | Create New PO Manually | HIGH | [X] Pass | Line total should update live |
| 4.2 | Vendor Autocomplete | HIGH | [X] Pass | |
| 4.3 | Vendor Address Auto-Fill | HIGH | [X] Pass | |
| 4.4 | SKU Repeater Multiple Items | HIGH | [X] **FAIL** | SKU autocomplete unreliable after update |
| 4.5 | Receiving - Partial Receipt | HIGH | [X] Pass | |
| 4.6 | Receiving - Full Receipt | HIGH | [X] Pass | |
| 4.7 | PO Date Field | MEDIUM | [X] Pass | |
| 4.8 | PO Notes Fields | LOW | [X] Pass | |
| **Section 5: Generate PO from Candidates** | | | | |
| 5.1 | Generate Single PO | HIGH | [X] Pass | |
| 5.2 | Only Include Selected Candidates | MEDIUM | [X] Pass | |
| **Section 6: Required SKUs** | | | | |
| 6.1 | View Required SKUs List | MEDIUM | [X] Pass | |
| 6.2 | Required SKU Updates from BOM | MEDIUM | [X] Pass | |
| **Section 7: Deletion Protection** | | | | |
| 7.1 | Cannot Delete Partially Received PO | MEDIUM | [X] Pass | |
| 7.2 | Can Delete Unreceived PO | MEDIUM | [X] Pass | |
| **Section 8: Badge/Count Tests** | | | | |
| 8.1 | PO Candidates Badge Accuracy | MEDIUM | [X] Pass | Refresh required for badge sync |
| 8.2 | Badge Updates on Change | LOW | [X] Pass | |

### Issues Found

| Test | Issue | Severity | Recommendation |
|------|-------|----------|----------------|
| 4.4 | SKU autocomplete does not work reliably when defining a new PO after updating it | Medium | Investigate ACF repeater field JS initialization |
| 4.1 | Line total does not update live when qty/price changes | Low | Add JS calculation on field change |
| 8.1 | Badge count requires page refresh to sync with list | Low | Consider AJAX badge refresh |