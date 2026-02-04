# Manual Test: BOM Modification Tracking (Phase 2)

## Purpose
Verify that DiffTracker correctly logs changes to Order BOMs when edited in the WordPress admin.

## Prerequisites
- WordPress admin access with `manage_woocommerce` capability (administrator or shop_manager)
- Plugin activated and working
- WooCommerce installed and active
- At least one product with `product_type` = `led_module`, `color_mixer`, or `special_order`

## Important Notes
**Why Manual Testing is Required:**
- Modification tracking uses `acf/save_post` hook which only fires during admin saves
- Programmatic `update_field()` calls (e.g., from WP-CLI) do NOT trigger the hook
- This is intentional - we only want to track human edits, not automated changes

**Where to Find Logs:**
- Modification Log field: visible in the Order BOM edit screen (bottom of page)
- Debug logs: `/path/to/wp-content/debug.log` (if WP_DEBUG is enabled)

---

## Test 1: Component Addition

### Steps:
1. Go to WooCommerce → Orders
2. Create a new order or find an existing one
3. Set order status to "Process" (this creates BOMs automatically)
4. Navigate to the Orders BOM list (should see BOMs for the order)
5. Click "Edit" on one of the BOMs
6. Scroll to "Non-LED Components" section
7. Click "Add Row"
8. Enter:
   - Component SKU: `TEST-ADD-001`
   - Quantity: `5`
   - Description: `Test Component Added`
9. Click "Update" button
10. Refresh the page
11. Scroll to "Modification Log" section

### Expected Result:
- New log entry appears with current date/time
- Log entry contains: `Component added: TEST-ADD-001 × 5`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 2: Component Quantity Change

### Steps:
1. In the same BOM from Test 1
2. Find the component `TEST-ADD-001`
3. Change quantity from `5` to `10`
4. Click "Update" button
5. Refresh the page
6. Check "Modification Log" section

### Expected Result:
- New log entry appears
- Log entry contains: `Component qty updated: TEST-ADD-001 (5 → 10)`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 3: Component Removal

### Steps:
1. In the same BOM
2. Find the component `TEST-ADD-001`
3. Click "Remove" button next to the row
4. Click "Update" button
5. Refresh the page
6. Check "Modification Log" section

### Expected Result:
- New log entry appears
- Log entry contains: `Component removed: TEST-ADD-001`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 4: LED Addition

### Steps:
1. In the same BOM
2. Scroll to "LEDs and Positions" section
3. Click "Add Row"
4. Enter:
   - LED SKU: `LED-TEST-001`
   - Position: `5`
   - Description: `Test LED`
5. Click "Update" button
6. Refresh the page
7. Check "Modification Log" section

### Expected Result:
- New log entry appears
- Log entry contains: `LED added: LED-TEST-001 @ 5`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 5: LED Change

### Steps:
1. In the same BOM
2. Find the LED at position `5`
3. Change LED SKU from `LED-TEST-001` to `LED-TEST-002`
4. Click "Update" button
5. Refresh the page
6. Check "Modification Log" section

### Expected Result:
- New log entry appears
- Log entry contains: `LED changed @ 5: LED-TEST-001 → LED-TEST-002`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 6: LED Removal

### Steps:
1. In the same BOM
2. Find the LED at position `5`
3. Click "Remove" button next to the row
4. Click "Update" button
5. Refresh the page
6. Check "Modification Log" section

### Expected Result:
- New log entry appears
- Log entry contains: `LED removed from position 5`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 7: Build Notes Update

### Steps:
1. In the same BOM
2. Scroll to "Build Notes" field
3. Add or change text in the field
4. Click "Update" button
5. Refresh the page
6. Check "Modification Log" section

### Expected Result:
- New log entry appears
- Log entry contains: `Build notes were edited.`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 8: Optional Components Update

### Steps:
1. In the same BOM
2. Find "Optional Components List" field
3. Add or change text in the field (e.g., "Wire, Solder, Screws")
4. Click "Update" button
5. Refresh the page
6. Check "Modification Log" section

### Expected Result:
- New log entry appears
- Log entry contains: `Optional components updated: Wire, Solder, Screws`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 9: Multiple Changes in Single Save

### Steps:
1. In the same BOM
2. Make multiple changes WITHOUT saving between them:
   - Add a component: `MULTI-001` qty `3`
   - Add an LED: `LED-MULTI-001` position `10`
   - Change build notes: "Multiple changes test"
3. Click "Update" button ONCE
4. Refresh the page
5. Check "Modification Log" section

### Expected Result:
- One new log entry appears
- Log entry contains ALL three changes:
  - `Component added: MULTI-001 × 3`
  - `LED added: LED-MULTI-001 @ 10`
  - `Build notes were edited.`

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Test 10: No Changes (No Log Entry)

### Steps:
1. In the same BOM
2. Do NOT make any changes
3. Click "Update" button
4. Refresh the page
5. Check "Modification Log" section

### Expected Result:
- NO new log entry appears
- The log remains unchanged from previous state

### Actual Result:
- [ ] PASS
- [ ] FAIL (describe issue):

---

## Troubleshooting

### If Tests Fail:

**Check Debug Logs:**
```bash
ssh to staging
tail -f /path/to/wp-content/debug.log | grep "DiffTracker"
```

Look for:
- `[DiffTracker] handle_save called for post X`
- `[DiffTracker] Proceeding with diff tracking`
- `[DiffTracker] Computed N diff messages`
- `[DiffTracker] Writing diff messages to modification_log`

**Common Issues:**

1. **No logs appear at all:**
   - Check if user has `manage_woocommerce` capability
   - Verify ACF is active and fields are loading
   - Check if `prime_session()` was called on page load

2. **Logs appear but are empty:**
   - Check if `_previous_*` meta keys exist: `wp post meta list <bom-id> | grep previous`
   - Verify baseline vs current values in debug logs

3. **Logs show incorrect diffs:**
   - Check debug logs for diff_components and diff_leds output
   - Verify ACF field values are being retrieved correctly

---

## Completion Criteria

All 10 tests must PASS for Phase 2 to be considered complete.

**Sign-off:**
- Tester Name: _________________
- Date: _________________
- Result: PASS / FAIL
- Notes:

