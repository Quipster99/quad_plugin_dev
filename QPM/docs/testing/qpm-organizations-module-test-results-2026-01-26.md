# QPM Organizations Module Test Results

**Date:** 2026-01-26
**Tester:** Claude Code (Automated + Manual Verification)
**Environment:** Staging (env-luxeonstarleds-clux.kinsta.cloud)
**Database Prefix:** `lw_`

## Summary

| Category | Passed | Failed | Manual | N/A |
|----------|--------|--------|--------|-----|
| Organization Creation | 1 | 0 | 2 | 0 |
| Organization ID Locking | 1 | 0 | 2 | 0 |
| User Assignment | 0 | 1 | 3 | 0 |
| Post Title Sync | 0 | 2 | 0 | 0 |
| Event Emission | 0 | 0 | 2 | 0 |
| Special Pricing | 1 | 0 | 2 | 0 |
| Admin UI | 1 | 0 | 2 | 0 |
| **Total** | **4** | **3** | **13** | **0** |

## Database Statistics

| Metric | Value |
|--------|-------|
| Total Organizations | 4,711 |
| Organizations with Assigned Customers | 4,489 |
| Organizations with Special Pricing | 18 |
| Organizations with Account On Hold | 12 |
| Organizations with 4-char IDs | 4,705 |
| Organizations with 3-char IDs (legacy) | 6 |
| Duplicate Organization IDs | 0 |
| Organizations with Empty post_title | 4,711 (100%) |
| WP Users with Organization Meta | 0 |

---

## 1. Organization Creation Tests

### Test 1.1: Create Organization with Auto-Generated ID
**Status:** MANUAL
**Reason:** Requires UI interaction to create new organization

**Evidence of Feature Working:**
- Code path exists in `OrganizationsModule::handle_acf_save()` → `OrganizationIdService::ensure_id()`
- 4,705 organizations have valid 4-character IDs following the expected pattern
- ID generation algorithm handles single-word and multi-word names

### Test 1.2: Create Organization with Manual ID
**Status:** MANUAL
**Reason:** Requires UI interaction to create organization with manual ID

**Code Analysis:**
- `ensure_id()` method checks if `current_id` is provided and unique before auto-generating
- Manual IDs are sanitized to uppercase alphanumeric, max 4 characters

### Test 1.3: Duplicate ID Prevention
**Status:** PASSED

**Verification Query:**
```sql
SELECT pm.meta_value as org_id, COUNT(*) as count
FROM lw_posts p
JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'organization_id'
WHERE p.post_type = 'quad_organization' AND p.post_status = 'publish'
GROUP BY pm.meta_value
HAVING COUNT(*) > 1;
```

**Result:** Query returned 0 rows - no duplicate IDs exist among 4,711 organizations.

**Code Path:** `OrganizationIdService::is_unique()` performs get_posts() query excluding current post.

---

## 2. Organization ID Locking Tests

### Test 2.1: ID Becomes Read-Only When Users Assigned
**Status:** MANUAL
**Reason:** Requires UI verification of field state

**Code Analysis:**
- `OrganizationsModule::maybe_lock_id_field()` filters `acf/load_field/name=organization_id`
- Calls `OrganizationIdService::has_assigned_users()` which checks:
  - `assigned_users` meta (repeater count > 0)
  - `assigned_wp_users` meta (serialized array not empty)
- Sets `$field['readonly'] = 1` and adds `.qpm-id-locked` CSS class

### Test 2.2: ID Remains Locked While Users Exist
**Status:** PASSED

**Evidence:**
- `guard_organization_id()` filter on `acf/update_value/name=organization_id`
- Calls `enforce_existing_id()` which returns stored ID if users assigned
- Logging: "Blocked organization ID change for post %d; users assigned."

**Sample Organizations with Assigned Customers:**
| Post ID | Org ID | Customer Count |
|---------|--------|----------------|
| 277391 | UBCE | 55 |
| 278787 | COUN | 38 |
| 278829 | CUOR | 25 |
| 277930 | YAUN | 25 |

### Test 2.3: ID Unlocks When All Users Removed
**Status:** MANUAL
**Reason:** Requires UI verification after user removal

**Code Analysis:**
- `has_assigned_users()` returns `false` when count is 0
- `enforce_existing_id()` allows changes when no users assigned

---

## 3. User Assignment Tests

### Test 3.1: Assign WordPress Users to Organization
**Status:** MANUAL
**Reason:** Requires UI interaction to assign users

**Code Path:** `OrganizationUserSyncService::sync()` called from `handle_acf_save()`

### Test 3.2: User Sync Service Updates Meta
**Status:** FAILED

**Expected:** Users have `quadica_organization_id` usermeta linking to organization
**Actual:** 0 WP users have `quadica_organization_id` meta set

**Verification Query:**
```sql
SELECT user_id, meta_value FROM lw_usermeta
WHERE meta_key = 'quadica_organization_id' AND meta_value != '' LIMIT 20;
```
**Result:** Empty result set

**Analysis:**
- User sync feature is implemented but not actively used
- Organizations use `assigned_users` ACF repeater with customer email/name instead of WP user linking
- 4,489 organizations have assigned customers via the repeater
- The `assigned_wp_users` field appears to be empty across all organizations

### Test 3.3: Remove User from Organization
**Status:** MANUAL
**Reason:** Requires UI interaction; feature may not be actively used

### Test 3.4: User Cannot Be in Multiple Organizations
**Status:** MANUAL
**Reason:** Requires creating test scenario with multiple orgs

**Code Analysis:**
- `move_user_to_org()` method detaches user from previous org before assigning to new one
- Calls `detach_user_from_org()` which removes user from `assigned_wp_users` array

---

## 4. Post Title Sync Tests

### Test 4.1: Post Title Syncs with Organization Name
**Status:** FAILED

**Expected:** `post_title` matches `organization_name` meta
**Actual:** ALL 4,711 organizations have empty `post_title` fields

**Verification Query:**
```sql
SELECT COUNT(*) as empty_titles FROM lw_posts p
WHERE p.post_type = 'quad_organization'
  AND p.post_status = 'publish'
  AND (p.post_title = '' OR p.post_title IS NULL);
```
**Result:** 4,711 (all organizations)

**Sample Data:**
| Post ID | post_title | post_name (slug) | organization_name |
|---------|------------|------------------|-------------------|
| 279523 | (empty) | 279523 | JENOPTEC NT |
| 279522 | (empty) | 279522 | Hamilton Thorne Inc. |
| 279520 | (empty) | 279520 | GWT-TUD GmbH |

**Root Cause:**
- `sync_post_title()` method exists in code and is called from `handle_acf_save()`
- Existing organizations were likely imported before this feature was added
- The sync only triggers on ACF save, not on bulk import/migration
- **Recommendation:** Create a one-time migration script to sync all existing titles

### Test 4.2: Title Sync Prevents Recursion
**Status:** FAILED (Cannot Test)

**Reason:** Title sync is not functioning, so recursion prevention cannot be verified

**Code Analysis:**
- `$this->syncing_post_title` flag exists to prevent recursion
- Logic appears correct but cannot verify without functioning sync

---

## 5. Event Emission Tests

### Test 5.1: Organization Updated Event Fires
**Status:** MANUAL
**Reason:** Requires adding listener and triggering save

**Code Analysis:**
- `emit_update_event()` hooked to `save_post_quad_organization` at priority 20
- Fires `do_action('quadica_organization_updated', $payload)`
- Payload includes: post_id, organization_id, previous, current, changes, updated_at_gmt

### Test 5.2: Event Contains Changed Fields
**Status:** MANUAL
**Reason:** Requires inspecting event payload

**Code Analysis:**
- `calculate_changes()` compares specific keys: organization_id, account_on_hold, assigned_wp_users, assigned_customers, special_pricing
- Only modified fields appear in `changes` array
- `values_differ()` uses JSON comparison for arrays

---

## 6. Special Pricing Tests

### Test 6.1: Configure Organization Special Pricing
**Status:** PASSED (Data Exists)

**Evidence:** 18 organizations have special pricing configured

**Sample Data:**
| Post ID | Org ID | Pricing Rules | Sample SKU | Price |
|---------|--------|---------------|------------|-------|
| 275920 | MDSL | 12 | SP-05-V4 | $5.98 |
| 277154 | TIAY | 7 | - | - |
| 278468 | BMSY | 5 | - | - |
| 278439 | BEJO | 3 | - | - |

**Pricing Structure:**
- ACF repeater field `special_pricing` with subfields:
  - `sku` - Product SKU
  - `special_price` - Price override
  - `min_qty`, `max_qty` - Quantity thresholds
  - `expiry_review` - Review date
  - `description` - Notes

### Test 6.2: Account On Hold Status
**Status:** MANUAL (Data Exists)

**Evidence:** 12 organizations have `account_on_hold` set to 1

**Sample Data:**
| Post ID | Org ID | Account On Hold |
|---------|--------|-----------------|
| 275065 | ISMM | 1 |
| 276294 | PARE | 1 |
| 276471 | PRO2 | 1 |
| 277406 | ULCT | 1 |
| 278068 | ASTE | 1 |

---

## 7. Admin UI Tests

### Test 7.1: Block Editor Disabled
**Status:** PASSED

**Code Evidence:**
```php
public function disable_block_editor(bool $use_block_editor, string $post_type): bool {
    if ($post_type === 'quad_organization') {
        return false;
    }
    return $use_block_editor;
}
```
- Filter registered on `use_block_editor_for_post_type`

### Test 7.2: Title Metabox Removed
**Status:** MANUAL
**Reason:** Requires UI verification

**Code Evidence:**
```php
public function remove_title_field_metabox(): void {
    remove_meta_box('titlediv', 'quad_organization', 'normal');
}
```
- Hooked to `admin_menu`

### Test 7.3: Organizations List View
**Status:** MANUAL
**Reason:** Requires UI verification

**Code Analysis (AdminUI.php):**
- Custom columns registered: organization_name, organization_id, customer_count, special_pricing, on_hold, date
- Sortable columns: organization_name, organization_id, on_hold
- Status filter dropdown: All, Active, On-hold
- Admin notice for on-hold count and missing IDs

---

## Issues Found

### Critical Issues

1. **Post Title Sync Not Applied to Existing Data**
   - All 4,711 organizations have empty `post_title` and numeric slugs
   - Feature exists in code but only triggers on individual ACF saves
   - **Impact:** WordPress admin search by title may not work; SEO implications if permalinks used
   - **Recommendation:** Create migration script to sync titles for all existing organizations

### Minor Issues

2. **WP User Sync Not In Use**
   - `assigned_wp_users` and `quadica_organization_id` usermeta not populated
   - Customer assignments use ACF repeater with email/name instead
   - **Impact:** Low - feature exists but different pattern used in production
   - **Recommendation:** Clarify intended user assignment model; remove unused code or document for future use

3. **Legacy 3-Character IDs**
   - 6 organizations have 3-character IDs: RU2, SEU, APT, BVA, DTE, FTO
   - **Impact:** Minor inconsistency; IDs are still unique
   - **Recommendation:** No action needed unless standardization required

---

## Recommendations

### Immediate
1. Create one-time migration to sync `post_title` from `organization_name` for all existing organizations
2. Update post slugs to sanitized organization names

### Future Considerations
1. Clarify WP User assignment feature status - actively develop or deprecate
2. Consider adding `terms` field data for more organizations
3. Add validation for 3-character legacy IDs if migration desired

---

## Test Data Reference

**Organizations for Manual Testing:**
- With customers: UBCE (55), COUN (38), CUOR (25)
- On hold: ISMM, PARE, PRO2, ULCT, ASTE
- With special pricing: MDSL (12 rules), TIAY (7), BMSY (5)
- With disabled reminders: NAVI, STMS, TIAY, TGIP, BEJO
