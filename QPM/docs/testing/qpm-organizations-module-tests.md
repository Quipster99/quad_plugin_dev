# QPM Organizations Module Test Cases

**Date:** 2026-01-22
**Version:** 1.0
**Purpose:** Test suite for Organization management, ID generation, user assignment, and special pricing

## Prerequisites

- WP-CLI access to staging site via SSH
- Plugin `quadica-purchasing-management` activated
- ACF Pro plugin active
- Existing organizations in system

## Test Data Setup

Find existing Organizations:
```bash
wp --path=PATH db query "SELECT p.ID, p.post_title, pm.meta_value as organization_id FROM lw_posts p LEFT JOIN lw_postmeta pm ON p.ID=pm.post_id AND pm.meta_key='organization_id' WHERE p.post_type='quad_organization' AND p.post_status='publish' ORDER BY p.ID DESC LIMIT 10"
```

**Sample Test Data (from staging):**
- Organizations: 279523 (JENT), 279522 (HAHO), 279520 (GTG2), 279519 (GWTG)
- Organization IDs follow 4-character code pattern

---

## 1. Organization Creation Tests

### Test 1.1: Create Organization with Auto-Generated ID

**Objective:** Verify organization ID is auto-generated from name

**Steps:**
1. Navigate to QPM > Organizations > Add New
2. Enter Organization Name: "Test Company ABC"
3. Leave Organization ID blank
4. Publish

**Expected Results:**
- Organization created
- Organization ID auto-generated (4-character code)
- Post title synced to Organization Name
- Post slug matches sanitized name

### Test 1.2: Create Organization with Manual ID

**Objective:** Verify manual organization ID is accepted

**Steps:**
1. Navigate to QPM > Organizations > Add New
2. Enter Organization Name: "Test Company XYZ"
3. Enter Organization ID: "TCXY"
4. Publish

**Expected Results:**
- Organization created with ID "TCXY"
- ID retained exactly as entered
- No auto-generation overrides manual entry

### Test 1.3: Duplicate ID Prevention

**Objective:** Verify duplicate organization IDs are prevented

**Steps:**
1. Note existing organization ID (e.g., "JENT")
2. Create new organization
3. Try to set same Organization ID
4. Save

**Expected Results:**
- Save prevented or ID modified to be unique
- Error message or auto-increment applied
- No duplicate IDs in system

---

## 2. Organization ID Locking Tests

### Test 2.1: ID Becomes Read-Only When Users Assigned

**Objective:** Verify ID locks when users are linked

**Steps:**
1. Find organization without assigned users
2. Verify Organization ID field is editable
3. Assign a WordPress user to the organization
4. Save
5. Reload edit page

**Expected Results:**
- Organization ID field becomes read-only
- Visual indicator shows locked state
- Instructions explain why locked

### Test 2.2: ID Remains Locked While Users Exist

**Objective:** Verify ID stays locked with active users

**Steps:**
1. Find organization with assigned users
2. Attempt to edit Organization ID field
3. Try various methods to change ID

**Expected Results:**
- ID cannot be changed via UI
- ID cannot be changed via direct meta update (guard in place)
- Must remove all users before ID can be changed

### Test 2.3: ID Unlocks When All Users Removed

**Objective:** Verify ID becomes editable again

**Steps:**
1. Find organization with assigned users
2. Remove all assigned WordPress users
3. Save
4. Reload edit page

**Expected Results:**
- Organization ID field becomes editable again
- Can now change the ID

---

## 3. User Assignment Tests

### Test 3.1: Assign WordPress Users to Organization

**Objective:** Verify user assignment works

**Steps:**
1. Edit an organization
2. Go to "Assigned WP Users" field
3. Select 2-3 WordPress users
4. Save

**Expected Results:**
- Users linked to organization
- User meta updated with organization reference
- Organization shows in user profile (if displayed)

### Test 3.2: User Sync Service Updates Meta

**Objective:** Verify user meta is synced correctly

**Steps:**
1. Assign user to organization
2. Check user meta:
```bash
wp --path=PATH user meta get USER_ID organization_id
```

**Expected Results:**
- User has `organization_id` meta matching organization
- Bidirectional link maintained

### Test 3.3: Remove User from Organization

**Objective:** Verify user removal cleans up meta

**Steps:**
1. Find organization with assigned users
2. Remove one user from assignment
3. Save
4. Check removed user's meta

**Expected Results:**
- User no longer listed in organization
- User's organization_id meta removed/cleared
- Other users still assigned

### Test 3.4: User Cannot Be in Multiple Organizations

**Objective:** Verify single organization per user constraint

**Steps:**
1. Assign user "A" to Organization "1"
2. Edit Organization "2"
3. Try to assign same user "A"
4. Save

**Expected Results:**
- Either: User removed from Org 1 and added to Org 2
- Or: Error preventing dual assignment
- No user in multiple organizations simultaneously

---

## 4. Post Title Sync Tests

### Test 4.1: Post Title Syncs with Organization Name

**Objective:** Verify post title matches organization name

**Steps:**
1. Edit organization
2. Change Organization Name to "New Company Name"
3. Save
4. Check post title in admin list

**Expected Results:**
- Post title updated to "New Company Name"
- Post slug updated to "new-company-name"
- Admin list shows correct name

### Test 4.2: Title Sync Prevents Recursion

**Objective:** Verify title sync doesn't cause infinite loops

**Steps:**
1. Edit organization with existing name
2. Make small change to name
3. Save multiple times rapidly

**Expected Results:**
- No PHP errors
- No timeout
- Title synced correctly once

---

## 5. Event Emission Tests

### Test 5.1: Organization Updated Event Fires

**Objective:** Verify update event emitted on changes

**Steps:**
1. Add logging listener:
```php
add_action('quadica_organization_updated', function($payload) {
    error_log('Org updated: ' . print_r($payload, true));
});
```
2. Edit organization and save
3. Check debug.log

**Expected Results:**
- Event fired with payload containing:
  - post_id
  - organization_id
  - previous values
  - current values
  - changes array

### Test 5.2: Event Contains Changed Fields

**Objective:** Verify event payload has change details

**Steps:**
1. Change multiple fields on organization
2. Check event payload

**Expected Results:**
- `changes` array contains only modified fields
- Each change shows previous and current value
- Unchanged fields not in changes array

---

## 6. Special Pricing Tests

### Test 6.1: Configure Organization Special Pricing

**Objective:** Verify special pricing can be set

**Steps:**
1. Edit organization
2. Navigate to Special Pricing section/field
3. Add pricing rule (product/category + discount)
4. Save

**Expected Results:**
- Pricing rule saved
- Displayed in organization edit screen
- Ready for pricing engine to consume

### Test 6.2: Account On Hold Status

**Objective:** Verify account on hold flag works

**Steps:**
1. Edit organization
2. Toggle "Account On Hold" to Yes
3. Save
4. Check frontend behavior (if applicable)

**Expected Results:**
- Account On Hold saved
- Can be used by other systems to block orders
- Visible in admin interface

---

## 7. Admin UI Tests

### Test 7.1: Block Editor Disabled

**Objective:** Verify classic editor used for organizations

**Steps:**
1. Edit any organization
2. Check editor type

**Expected Results:**
- Classic editor (not Gutenberg/Block)
- ACF fields display correctly
- No block editor toolbar

### Test 7.2: Title Metabox Removed

**Objective:** Verify title metabox hidden (name field used instead)

**Steps:**
1. Edit organization
2. Look for WordPress title field

**Expected Results:**
- Standard WordPress title metabox not visible
- Only ACF Organization Name field shown
- Cleaner UI without duplicate title fields

### Test 7.3: Organizations List View

**Objective:** Verify list view shows useful columns

**Steps:**
1. Navigate to QPM > Organizations
2. Review list columns

**Expected Results:**
- Organization ID visible
- Organization Name visible
- Assigned users count (if configured)
- Action links work

---

## Verification Queries

```sql
-- List all organizations with IDs
SELECT p.ID, p.post_title, pm.meta_value as org_id
FROM lw_posts p
LEFT JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'organization_id'
WHERE p.post_type = 'quad_organization'
  AND p.post_status = 'publish'
ORDER BY p.post_title;

-- Find organizations with assigned users
SELECT p.ID, p.post_title, pm.meta_value as org_id, pm2.meta_value as users
FROM lw_posts p
LEFT JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'organization_id'
LEFT JOIN lw_postmeta pm2 ON p.ID = pm2.post_id AND pm2.meta_key = 'assigned_wp_users'
WHERE p.post_type = 'quad_organization'
  AND p.post_status = 'publish'
  AND pm2.meta_value IS NOT NULL
  AND pm2.meta_value != ''
ORDER BY p.ID DESC
LIMIT 10;

-- Check user's organization assignment
SELECT user_id, meta_key, meta_value
FROM lw_usermeta
WHERE meta_key = 'organization_id'
LIMIT 10;

-- Find duplicate organization IDs (should return 0)
SELECT pm.meta_value as org_id, COUNT(*) as count
FROM lw_posts p
JOIN lw_postmeta pm ON p.ID = pm.post_id AND pm.meta_key = 'organization_id'
WHERE p.post_type = 'quad_organization'
  AND p.post_status = 'publish'
GROUP BY pm.meta_value
HAVING COUNT(*) > 1;
```

---

## WP-CLI Commands

```bash
# List organizations
wp --path=PATH post list --post_type=quad_organization --post_status=publish --fields=ID,post_title

# Get organization meta
wp --path=PATH post meta get ORGANIZATION_ID organization_id

# Check user's organization
wp --path=PATH user meta get USER_ID organization_id

# Find users in organization
wp --path=PATH user list --meta_key=organization_id --meta_value=JENT --fields=ID,user_login,user_email
```

---

## Success Criteria

- Organization IDs are unique and deterministic
- ID locking works correctly with user assignments
- User sync maintains bidirectional links
- Post titles sync with organization names
- Events fire with correct change payloads
- Admin UI is clean and functional
- No duplicate organization IDs exist
