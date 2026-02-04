# QPM BOM Module - Manual Test Procedures

**Version:** 2.0
**Updated:** 2026-01-26
**Purpose:** End-user manual tests for BOM functionality using only the WordPress admin interface
**Environment:** Staging (https://env-luxeonstarleds-clux.kinsta.cloud/wp-admin/)

---

## Prerequisites

- Admin login credentials for the staging site
- Access to email inbox configured for WordPress admin notifications
- Access to Slack channel (if Slack notifications are configured)
- Approximately 45-60 minutes to complete all tests

---

## Navigation Reference

| Location | Path |
|----------|------|
| Orders | WooCommerce > Orders |
| Order BOMs | QPM > Order BOMs |
| BOM Templates | QPM > BOM Templates |
| QPM Settings | QPM > Settings |
| Products | Products > All Products |

---

## Section 1: BOM Generation Tests

### Test 1.1: Automatic BOM Generation on Order Status Change

**Objective:** Verify BOMs are automatically created when an order transitions to "Processing" status

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Log in to WordPress admin | Dashboard loads |
| 2 | Navigate to **WooCommerce > Orders** | Orders list displays |
| 3 | Click **"Add order"** button | New order form opens |
| 4 | In the "Billing" section, enter a customer name or select existing customer | Customer info populated |
| 5 | Click **"Add item(s)"** dropdown, then **"Add product(s)"** | Product search modal appears |
| 6 | Search for an LED Module product (try "SP-01" or "STAR" or "NORD") | Product appears in results |
| 7 | Select the product and click **"Add"** | Product added as line item |
| 8 | In the "Order status" dropdown, select **"On hold"** | Status shows "On hold" |
| 9 | Click **"Create"** button to save the order | Order created, note the Order # |
| 10 | Record the Order Number: **#__________** | For later reference |
| 11 | Change the status dropdown to **"Processing"** | Status updated |
| 12 | Click **"Update"** to save | Order saved successfully |
| 13 | Navigate to **QPM > Order BOMs** | Order BOMs list displays |
| 14 | Look for a BOM with your order number in the list | New BOM should appear |
| 15 | Verify the BOM shows the correct SKU matching your product | SKU matches |

**Pass Criteria:**
- [X] New Order BOM created automatically when status changed to "Processing"
- [X] BOM displays correct order number
- [X] BOM displays correct product SKU

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 1.2: BOM Generation with Template Copy

**Objective:** Verify BOM is populated with data when a template exists for the product

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > BOM Templates** | Templates list displays |
| 2 | Find any template and note its SKU: **__________** | Record SKU |
| 3 | Click to open the template | Template edit screen opens |
| 4 | Scroll down and note if it has components and LEDs listed | Record: Has components? Y/N, Has LEDs? Y/N |
| 5 | Navigate to **WooCommerce > Orders** | Orders list displays |
| 6 | Click **"Add order"** | New order form |
| 7 | Click **"Add item(s)"** > **"Add product(s)"** | Product search modal |
| 8 | Search for the SKU you noted in step 2 | Product appears |
| 9 | Add the product to the order | Line item added |
| 10 | Set status to **"Processing"** | Status set |
| 11 | Click **"Create"** | Order saved |
| 12 | Record Order Number: **#__________** | For reference |
| 13 | Navigate to **QPM > Order BOMs** | BOMs list |
| 14 | Find and click on the BOM for your new order | BOM edit screen opens |
| 15 | Check if "Non-LED Components" section has data | Should match template |
| 16 | Check if "LEDs and Positions" section has data | Should match template |
| 17 | Look for completion status indicator | Should show as complete (not incomplete) |

**Pass Criteria:**
- [X] Order BOM was created with data copied from template
- [X] Non-LED Components match the template
- [X] LEDs and Positions match the template
- [X] BOM shows as complete (not flagged incomplete)

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 1.3: BOM Generation without Template (Placeholder)

**Objective:** Verify an incomplete/placeholder BOM is created when no template exists

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > BOM Templates** | Templates list |
| 2 | Note the admin menu badge count next to "Order BOMs": **__________** | Record current count |
| 3 | Navigate to **Products > All Products** | Products list |
| 4 | Find a product that does NOT have a BOM template (or create a new test product) | Product found/created |
| 5 | Note the product SKU: **__________** | Record SKU |
| 6 | Verify this SKU has no template by searching in BOM Templates | No template found |
| 7 | Navigate to **WooCommerce > Orders** | Orders list |
| 8 | Create a new order with this product (status = Processing) | Order created |
| 9 | Record Order Number: **#__________** | For reference |
| 10 | Navigate to **QPM > Order BOMs** | BOMs list |
| 11 | Check the admin menu badge count next to "Order BOMs" | Should increase by 1 |
| 12 | Find and click on the BOM for your new order | BOM edit screen |
| 13 | Check "Non-LED Components" section | Should be empty |
| 14 | Check "LEDs and Positions" section | Should be empty |
| 15 | Look for incomplete indicator (badge, flag, or message) | Should show incomplete |

**Pass Criteria:**
- [X] Order BOM created even without template
- [X] BOM has empty components and LEDs sections
- [X] BOM is flagged as incomplete
- [X] Incomplete badge count increased

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 1.4: BOM Generation Skipped for Non-Module Products

**Objective:** Verify BOM is NOT generated for products that aren't LED Modules

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **Products > All Products** | Products list |
| 2 | Use the product type filter or search to find an LED (not LED Module) or LED Driver | Product found |
| 3 | Note the product name/SKU: **__________** | Record for reference |
| 4 | Navigate to **WooCommerce > Orders** | Orders list |
| 5 | Create a new order with this non-module product | Order form |
| 6 | Set status to **"Processing"** | Status set |
| 7 | Click **"Create"** | Order saved |
| 8 | Record Order Number: **#__________** | For reference |
| 9 | Navigate to **QPM > Order BOMs** | BOMs list |
| 10 | Search or look for a BOM with your order number | Look carefully |

**Pass Criteria:**
- [X] No Order BOM was created for the non-module product
- [X] Order processed without error

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 1.5: Multiple Line Items Generate Multiple BOMs

**Objective:** Verify each LED Module line item gets its own separate BOM

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **WooCommerce > Orders** | Orders list |
| 2 | Click **"Add order"** | New order form |
| 3 | Add first LED Module product (search for "SP-01" or similar) | First line item added |
| 4 | Note SKU #1: **__________** | Record |
| 5 | Click **"Add item(s)"** > **"Add product(s)"** again | Product search |
| 6 | Add second different LED Module product | Second line item added |
| 7 | Note SKU #2: **__________** | Record |
| 8 | Add third different LED Module product | Third line item added |
| 9 | Note SKU #3: **__________** | Record |
| 10 | Set status to **"Processing"** | Status set |
| 11 | Click **"Create"** | Order saved |
| 12 | Record Order Number: **#__________** | For reference |
| 13 | Navigate to **QPM > Order BOMs** | BOMs list |
| 14 | Search or filter for your order number | Find BOMs |
| 15 | Count BOMs created for this order | Should be 3 |
| 16 | Verify each BOM has different SKU matching your line items | SKUs match |

**Pass Criteria:**
- [X] 3 separate Order BOMs created
- [X] Each BOM has correct SKU matching respective line item
- [X] All BOMs linked to same order number

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 2: BOM Completion Tests

### Test 2.1: Automatic Completion Status Calculation

**Objective:** Verify completion status updates automatically based on content

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Order BOMs** | BOMs list |
| 2 | Look for a BOM marked as incomplete (badge or indicator) | Find incomplete BOM |
| 3 | If none found, use the BOM created in Test 1.3 | Have incomplete BOM |
| 4 | Click to edit the incomplete BOM | BOM edit screen |
| 5 | Record BOM ID: **#__________** | For reference |
| 6 | Scroll to **"Non-LED Components"** section | Field visible |
| 7 | Click **"Add Row"** to add a component | New row appears |
| 8 | Enter a component SKU (e.g., "MCPCB-STAR-AL") | SKU entered |
| 9 | Enter a quantity (e.g., "1") | Qty entered |
| 10 | Scroll to **"LEDs and Positions"** section | Field visible |
| 11 | Click **"Add Row"** to add an LED | New row appears |
| 12 | Select or enter an LED SKU | LED entered |
| 13 | Enter a position number (e.g., "1") | Position entered |
| 14 | Click **"Update"** to save | BOM saves |
| 15 | Look at the completion status indicator | Should now show complete |
| 16 | Navigate to **QPM > Order BOMs** list | List view |
| 17 | Check if the BOM no longer shows incomplete indicator | Should be complete |

**Pass Criteria:**
- [X] Adding both components AND LEDs changes status to complete
- [X] No manual toggle required - status calculated automatically
- [X] Incomplete badge/count updates on save

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 2.2: BOM Marked Incomplete When Missing Components

**Objective:** Verify BOM stays incomplete if it has LEDs but no components

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Order BOMs** | BOMs list |
| 2 | Find a complete BOM (or use one from Test 2.1) | Select BOM |
| 3 | Click to edit the BOM | Edit screen |
| 4 | Scroll to **"Non-LED Components"** section | Field visible |
| 5 | Remove ALL component rows (click X or remove button on each) | All components removed |
| 6 | Verify at least one LED still exists in "LEDs and Positions" | LED present |
| 7 | Click **"Update"** to save | BOM saves |
| 8 | Check the completion status indicator | Should show incomplete |

**Pass Criteria:**
- [X] BOM with LEDs but NO components is marked incomplete
- [X] Status updates automatically on save

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 2.3: BOM Marked Incomplete When Missing LEDs

**Objective:** Verify BOM stays incomplete if it has components but no LEDs

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Continue with the BOM from Test 2.2 (or find another) | Have BOM open |
| 2 | Add at least one component back to "Non-LED Components" | Component added |
| 3 | Scroll to **"LEDs and Positions"** section | Field visible |
| 4 | Remove ALL LED rows | All LEDs removed |
| 5 | Click **"Update"** to save | BOM saves |
| 6 | Check the completion status indicator | Should show incomplete |

**Pass Criteria:**
- [X] BOM with components but NO LEDs is marked incomplete
- [X] Status updates automatically on save

**Result:** [XS] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 2.4: Empty BOM Marked Incomplete

**Objective:** Verify BOM with zero components AND zero LEDs is flagged incomplete

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Order BOMs** | BOMs list |
| 2 | Select any Order BOM to edit | Edit screen |
| 3 | Record BOM ID: **#__________** | For reference |
| 4 | Remove ALL rows from "Non-LED Components" | Empty section |
| 5 | Remove ALL rows from "LEDs and Positions" | Empty section |
| 6 | Click **"Update"** to save | BOM saves |
| 7 | Check completion status indicator on edit screen | Should show incomplete |
| 8 | Navigate to **QPM > Order BOMs** list | List view |
| 9 | Verify the BOM shows incomplete indicator in list | Badge/flag visible |
| 10 | Check admin menu badge count | Should reflect incomplete BOM |

**Pass Criteria:**
- [X] Empty BOM (0 components, 0 LEDs) is marked incomplete
- [X] Incomplete indicator visible in both edit screen and list view
- [X] Admin menu badge count reflects this BOM

**Result:** [X] PASS  [ ] FAIL

**Cleanup:** After testing, either add data back to the BOM or delete it.

**Notes:** ________________________________________________________________

---

## Section 3: Template Promotion Tests

### Test 3.1: Update Default BOM Toggle Creates Template

**Objective:** Verify "Update Default BOM" creates a new template from an Order BOM

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > BOM Templates** | Templates list |
| 2 | Count total templates displayed: **__________** | Record count |
| 3 | Navigate to **QPM > Order BOMs** | BOMs list |
| 4 | Find or create a complete BOM (has components AND LEDs) | BOM ready |
| 5 | Note the BOM's SKU: **__________** | Record SKU |
| 6 | Search for this SKU in BOM Templates to confirm no template exists | No template found |
| 7 | If template exists, choose a different BOM with unique SKU | Find unique SKU |
| 8 | Open the Order BOM for editing | Edit screen |
| 9 | Ensure it has at least 1 component and 1 LED | Add if needed |
| 10 | Look for **"Update Default BOM"** toggle or checkbox | Field found |
| 11 | Set the toggle to **"Yes"** or check the box | Toggle enabled |
| 12 | Click **"Update"** to save | BOM saves |
| 13 | Navigate to **QPM > BOM Templates** | Templates list |
| 14 | Search for the SKU you recorded in step 5 | Template should exist |
| 15 | Open the new template | Template edit screen |
| 16 | Verify components match the Order BOM | Data matches |
| 17 | Verify LEDs match the Order BOM | Data matches |
| 18 | Return to the Order BOM | BOM edit screen |
| 19 | Check if toggle reset to "No" | Should be off |

**Pass Criteria:**
- [X] New BOM Template created with matching SKU
- [X] Template components match source Order BOM
- [X] Template LEDs match source Order BOM
- [X] Toggle auto-resets to "No" after save

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 3.2: Template Update Overwrites Existing

**Objective:** Verify promoting an Order BOM updates existing template without creating duplicates

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > BOM Templates** | Templates list |
| 2 | Count total templates: **__________** | Record count |
| 3 | Find a template and note its SKU: **__________** | Record SKU |
| 4 | Open the template | Edit screen |
| 5 | Note a component quantity value: **__________** | Record value |
| 6 | Navigate to **QPM > Order BOMs** | BOMs list |
| 7 | Find an Order BOM with the same SKU as step 3 | BOM found |
| 8 | If none exists, create a new order with that product SKU | Generate BOM |
| 9 | Open the Order BOM | Edit screen |
| 10 | Change a component quantity to a DIFFERENT value: **__________** | New value |
| 11 | Set **"Update Default BOM"** to Yes | Toggle on |
| 12 | Click **"Update"** | BOM saves |
| 13 | Navigate to **QPM > BOM Templates** | Templates list |
| 14 | Count total templates | Should match step 2 (no new template) |
| 15 | Open the template for this SKU | Edit screen |
| 16 | Verify the component quantity shows your new value | Updated |

**Pass Criteria:**
- [X] Template count unchanged (no duplicate created)
- [X] Existing template updated with new values
- [X] Component quantity reflects the change

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 4: Notification Tests

### Test 4.1: Email Notification on Incomplete BOM Creation

**Objective:** Verify email alert is sent when an incomplete BOM is created

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Settings** | Settings page |
| 2 | Verify email notifications are enabled | Checkbox/toggle on |
| 3 | Note the admin email address: **__________** | Record email |
| 4 | Navigate to **WooCommerce > Orders** | Orders list |
| 5 | Create a new order | New order form |
| 6 | Add a product that has NO BOM template | Product added |
| 7 | Note the SKU: **__________** | Record |
| 8 | Set status to **"Processing"** | Status set |
| 9 | Click **"Create"** | Order saved |
| 10 | Record Order Number: **#__________** | For reference |
| 11 | Wait 2-3 minutes | Allow email to send |
| 12 | Check admin email inbox | Look for alert |
| 13 | Verify email contains order number | Order # present |
| 14 | Verify email contains product SKU | SKU present |
| 15 | Verify email has link to edit the BOM | Link works |

**Pass Criteria:**
- [X] Email notification received within 5 minutes
- [X] Email contains order number
- [X] Email contains product SKU
- [X] Email has working link to BOM

**Result:** [ ] PASS  [ ] FAIL  [X] SKIPPED (notifications not configured)

**Notes:** ________________________________________________________________

---

### Test 4.2: Slack Notification on Incomplete BOM

**Objective:** Verify Slack alert is sent when an incomplete BOM is created

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **QPM > Settings** | Settings page |
| 2 | Verify Slack webhook is configured | URL present |
| 3 | Note the Slack channel: **#__________** | Record channel |
| 4 | Create new order with product that has no template | Same as Test 4.1 |
| 5 | Set status to **"Processing"** and save | Order created |
| 6 | Record Order Number: **#__________** | For reference |
| 7 | Check the Slack channel | Look for message |
| 8 | Verify message contains order number | Order # present |
| 9 | Verify message contains SKU or customer info | Details present |
| 10 | Verify message has link to edit BOM | Link present |

**Pass Criteria:**
- [X] Slack notification posted to channel
- [X] Message contains order information
- [X] Message has link to BOM

**Result:** [X] PASS  [ ] FAIL  [ ] SKIPPED (Slack not configured)

**Notes:** ________________________________________________________________

---

### Test 4.3: Notification Deduplication

**Objective:** Verify duplicate notifications are not sent when BOM is re-saved

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Use the incomplete BOM from Test 4.1 or 4.2 | BOM exists |
| 2 | Note current email count or Slack message count | Baseline |
| 3 | Navigate to **QPM > Order BOMs** | BOMs list |
| 4 | Open the incomplete BOM | Edit screen |
| 5 | Make a minor change (adjust a field, then change back) | Trigger save |
| 6 | Click **"Update"** | BOM saves |
| 7 | Check email inbox | No new notification |
| 8 | Check Slack channel | No new notification |
| 9 | Repeat save 2-3 more times | Multiple saves |
| 10 | Verify only original notification exists | No duplicates |

**Pass Criteria:**
- [X] Only ONE notification sent per BOM creation event
- [X] Re-saving BOM does NOT trigger new notifications
- [X] No duplicate alerts in email or Slack

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 5: BOM Deletion Tests

### Test 5.1: BOM Deleted When Order Item Removed
SZ-05-W7
**Objective:** Verify BOM is trashed when its order line item is deleted

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **WooCommerce > Orders** | Orders list |
| 2 | Create a new order with an LED Module product | Order form |
| 3 | Set status to **"Processing"** | Status set |
| 4 | Click **"Create"** | Order saved |
| 5 | Record Order Number: **#__________** | For reference |
| 6 | Navigate to **QPM > Order BOMs** | BOMs list |
| 7 | Find the BOM for your order | BOM found |
| 8 | Record BOM ID: **#__________** | For reference |
| 9 | Return to **WooCommerce > Orders** | Orders list |
| 10 | Open the order you created | Edit screen |
| 11 | Hover over the line item | Remove button appears |
| 12 | Click the **"X"** or **"Remove"** button | Line item removed |
| 13 | Click **"Update"** to save order | Order saved |
| 14 | Navigate to **QPM > Order BOMs** | BOMs list |
| 15 | Search for the BOM ID from step 8 | Should not appear |
| 16 | Click on **"Trash"** link in Order BOMs | Trash view |
| 17 | Look for your BOM in the trash | Should be there |

**Pass Criteria:**
- [X] BOM moved to Trash when line item removed
- [X] BOM no longer in "Published" list
- [X] BOM appears in Trash

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 5.2: BOMs Preserved When Order Status Changes

**Objective:** Verify BOMs are NOT deleted when order changes to non-Processing status

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to **WooCommerce > Orders** | Orders list |
| 2 | Find an order in "Processing" status that has BOMs | Order found |
| 3 | If unsure, create new order with LED Module, set to Processing | BOM generated |
| 4 | Record Order Number: **#__________** | For reference |
| 5 | Navigate to **QPM > Order BOMs** | BOMs list |
| 6 | Search/filter for your order number | Find BOMs |
| 7 | Count BOMs for this order: **__________** | Record count |
| 8 | Note one BOM ID: **#__________** | For reference |
| 9 | Return to **WooCommerce > Orders** | Orders list |
| 10 | Open the order | Edit screen |
| 11 | Change status from "Processing" to **"On hold"** | Status changed |
| 12 | Click **"Update"** | Order saved |
| 13 | Navigate to **QPM > Order BOMs** | BOMs list |
| 14 | Search for your order number or BOM ID | Check for BOMs |
| 15 | Verify all BOMs still exist | Count matches step 7 |
| 16 | Verify BOMs are still "Published" (not Trashed) | Status correct |

**Pass Criteria:**
- [X] BOMs remain after order status change
- [X] BOMs are NOT deleted or trashed
- [X] BOM count unchanged

**Cleanup:** Change order back to "Processing" if needed.

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Section 6: Admin Interface Tests

### Test 6.1: Incomplete BOM Badge Count Accuracy

**Objective:** Verify admin menu badge shows correct count of incomplete BOMs

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Navigate to WordPress admin dashboard | Dashboard loads |
| 2 | Look at **QPM > Order BOMs** menu item | Note badge number |
| 3 | Record badge count: **__________** | For reference |
| 4 | Click on **Order BOMs** | List view |
| 5 | If available, click "Incomplete" filter or view | Filter applied |
| 6 | Count BOMs shown: **__________** | Count results |
| 7 | Compare badge count to list count | Should match |
| 8 | If no filter, scroll through and count incomplete indicators | Manual count |

**Pass Criteria:**
- [X] Badge number matches actual incomplete BOM count
- [X] Count is accurate

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

### Test 6.2: Badge Updates When BOM Completed

**Objective:** Verify badge count decreases when a BOM becomes complete

**Steps:**

| Step | Action | Expected Result |
|------|--------|-----------------|
| 1 | Note current badge count on Order BOMs menu: **__________** | Record count |
| 2 | Navigate to **QPM > Order BOMs** | BOMs list |
| 3 | Find an incomplete BOM | Incomplete BOM |
| 4 | Open it for editing | Edit screen |
| 5 | Add components if needed (at least 1) | Components added |
| 6 | Add LEDs if needed (at least 1) | LEDs added |
| 7 | Click **"Update"** | BOM saves |
| 8 | Refresh the page (F5 or browser refresh) | Page reloads |
| 9 | Check badge count on Order BOMs menu | Should be reduced |
| 10 | Expected new count: **__________** (original - 1) | Count decreased |

**Pass Criteria:**
- [X] Badge count decreased after completing a BOM
- [X] No manual cache clear required

**Result:** [X] PASS  [ ] FAIL

**Notes:** ________________________________________________________________

---

## Test Summary

| # | Test Name | Priority | Result | Notes |
|---|-----------|----------|--------|-------|
| 1.1 | Automatic BOM Generation | HIGH | [X] Pass [ ] Fail | |
| 1.2 | BOM Generation with Template | HIGH | [X] Pass [ ] Fail | |
| 1.3 | BOM Generation without Template | HIGH | [X] Pass [ ] Fail | |
| 1.4 | Non-Module Products Skip BOM | MEDIUM | [X] Pass [ ] Fail | |
| 1.5 | Multiple Line Items Multiple BOMs | HIGH | [X] Pass [ ] Fail | |
| 2.1 | Automatic Completion Status | HIGH | [X] Pass [ ] Fail | |
| 2.2 | Incomplete Without Components | MEDIUM | [X] Pass [ ] Fail | |
| 2.3 | Incomplete Without LEDs | MEDIUM | [X] Pass [ ] Fail | |
| 2.4 | Empty BOM Marked Incomplete | HIGH | [X] Pass [ ] Fail | |
| 3.1 | Toggle Creates Template | MEDIUM | [X] Pass [ ] Fail | |
| 3.2 | Template Update Overwrites | MEDIUM | [X] Pass [ ] Fail | |
| 4.1 | Email Notification | LOW | [ ] Pass [X] Fail [ ] Skip | |
| 4.2 | Slack Notification | LOW | [ ] Pass [X] Fail [ ] Skip | |
| 4.3 | Notification Deduplication | LOW | [X] Pass [ ] Fail | |
| 5.1 | BOM Deleted with Line Item | HIGH | [X] Pass [ ] Fail | |
| 5.2 | BOMs Preserved on Status Change | HIGH | [X] Pass [ ] Fail | |
| 6.1 | Badge Count Accuracy | MEDIUM | [ ] Pass [X] Fail | |
| 6.2 | Badge Updates on Complete | MEDIUM | [X] Pass [ ] Fail | |